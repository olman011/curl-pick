"""Runs the whole suite in stages, proving the Phase 1 migration end to end. Called by tests/run.sh.
  1. legacy mode          the site as it is today (old local-time storage)
  2. migration dry run    must change nothing
  3. migration for real   deadlines must display identically; all times converted
  4. utc mode             the same checks, now on UTC storage
  5. rollback             every value must return to exactly what it was
  6. legacy mode again    proves the way back works
"""
import os, subprocess, sys

APP, MYSQL, DB = os.environ["TEST_APP"], os.environ["TEST_MYSQL"], os.environ["TEST_DB"]
HERE = os.path.dirname(os.path.abspath(__file__))
failures = []

def check(name, ok, detail=""):
    print(("  ok    " if ok else "  FAIL  ") + name + (f"  {detail}" if not ok and detail else ""))
    if not ok: failures.append(name)

def sql(q, utc=False):
    pre = "SET time_zone='+00:00'; " if utc else ""
    return subprocess.run(MYSQL.split() + ["-N", DB, "-e", pre + q], capture_output=True, text=True, check=True).stdout.strip()

def migrate(*flags):
    r = subprocess.run(["php", "bin/migrate_phase1_utc.php", "--skip-clock-check", *flags], cwd=APP, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr

def snapshot():
    """Every DATETIME value in the database, keyed by (table, id, column)."""
    cols = sql("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND DATA_TYPE='datetime' AND TABLE_NAME<>'time_migration_backup'")
    snap = {}
    for line in cols.splitlines():
        t, c = line.split("\t")
        for row in sql(f"SELECT id, IFNULL(`{c}`,'NULL') FROM `{t}`").splitlines():
            i, v = row.split("\t"); snap[(t, i, c)] = v
    return snap

def run_checks(mode, label):
    print(f"\n=== {label} ===")
    env = dict(os.environ, TIME_MODE=mode)
    r = subprocess.run([sys.executable, "-I", os.path.join(HERE, "run_tests.py")], env=env)
    check(f"{label}: integration tests", r.returncode == 0)

before = snapshot()
print(f"Legacy data: {len(before)} datetime values in {len(set(k[0] for k in before))} tables")
run_checks("legacy", "1. legacy mode (today's behaviour)")
before = snapshot()   # the integration tests add and remove rows; take the reference after them

print("\n=== 2. migration dry run ===")
rc, out = migrate()
print(out)
check("dry run exits cleanly", rc == 0)
check("dry run says nothing was changed", "Dry run only" in out)
check("dry run really changed nothing", snapshot() == before)
check("dry run lists the daylight-saving gap time", "2026-03-08 02:30:00" in out)
check("dry run reports the deadline check", "Deadline check:" in out)
check("flag still off after dry run", sql("SELECT COUNT(*) FROM settings WHERE name='time_utc' AND value='1'") == "0")

print("\n=== 3. migration for real ===")
rc, out = migrate("--apply")
print(out)
check("apply exits cleanly", rc == 0 and "DONE" in out)
check("flag is on", sql("SELECT value FROM settings WHERE name='time_utc'") == "1")
check("league zone saved as America/Chicago", sql("SELECT value FROM settings WHERE name='timezone'") == "America/Chicago")
check("winter 8:45 PM deadline is now 02:45 UTC", sql("SELECT lock_at FROM weeks WHERE game_date='2025-12-14' AND week_number>=1000") == "2025-12-15 02:45:00", sql("SELECT lock_at FROM weeks WHERE game_date='2025-12-14'"))
check("summer 8:45 PM deadline is now 01:45 UTC", sql("SELECT lock_at FROM weeks WHERE game_date='2026-06-14' AND week_number>=1000") == "2026-06-15 01:45:00", sql("SELECT lock_at FROM weeks WHERE game_date='2026-06-14'"))
check("repeated fall-back 1:30 AM became the first occurrence (06:30 UTC)", sql("SELECT lock_at FROM weeks WHERE week_number=101") == "2026-11-01 06:30:00")
check("nonexistent 2:30 AM became 3:30 AM CDT (08:30 UTC)", sql("SELECT lock_at FROM weeks WHERE week_number=100") == "2026-03-08 08:30:00")
check("picks.updated_at not bumped to 'now' by the ON UPDATE rule (all seeded picks are from November)",
      sql("SELECT COUNT(*) FROM picks p JOIN users u ON u.id=p.user_id WHERE u.email LIKE 'legacy%' AND p.updated_at >= '2026-12-01'", utc=True) == "0")
check("every original value is in the backup table", int(sql("SELECT COUNT(*) FROM time_migration_backup")) >= len([k for k, v in before.items() if v != "NULL"]))
rc2, out2 = migrate("--apply")
check("running it twice is refused", "Already migrated" in out2)

run_checks("utc", "4. utc mode")

print("\n=== 5. rollback ===")
rc, out = migrate("--rollback")
check("rollback dry run changes nothing and exits cleanly", rc == 0 and "Dry run only" in out)
rc, out = migrate("--rollback", "--apply")
print(out)
check("rollback applies", rc == 0 and "DONE" in out)
after = snapshot()
# The one deliberate difference: the nonexistent 2:30 AM was moved to 3:30 AM and cannot come back.
diff = {k: (before[k], after.get(k)) for k in before if before[k] != after.get(k) and k[2] != 'last_login_at'}   # logins during the tests move last_login_at on purpose
expected = {k for k in diff if k[0] == "weeks" and k[2] == "lock_at" and diff[k][0] == "2026-03-08 02:30:00"}
check(f"rollback restores every value ({len(before) - len(diff)} of {len(before)} values identical; logins excluded)", set(diff) == expected and len(expected) == 1, str(list(diff.items())[:3]))
check("flag is off again", sql("SELECT value FROM settings WHERE name='time_utc'") == "0")

run_checks("legacy", "6. legacy mode again, after rollback")

print("\n" + ("ALL STAGES PASSED" if not failures else f"{len(failures)} FAILED: " + "; ".join(failures)))
sys.exit(1 if failures else 0)
