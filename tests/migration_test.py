"""Phase 2 migration test: build a database exactly as Phase 1 leaves it, fill it with a season of data, run the
migration script stage by stage, then run the NEW app against the result and check the St. Paul experience."""
import http.cookiejar, os, re, subprocess, sys, time, urllib.error, urllib.parse, urllib.request, tempfile, shutil

APP, MYSQL, PASSW, DBUSER, HERE = os.environ["TEST_APP"], os.environ["TEST_MYSQL"], os.environ["TEST_PASS"], os.environ["TEST_DBUSER"], os.environ["HERE"]
DB = "hogline_mig"; PORT = 8097; PASS = FAIL = 0

def check(name, ok, detail=""):
    global PASS, FAIL
    if ok: PASS += 1; print(f"  ok    {name}")
    else:  FAIL += 1; print(f"  FAIL  {name} {detail}")

def admin_sql(q, db=None):
    args = MYSQL.split() + (["-N", db] if db else ["-N"])
    return subprocess.run(args + ["-e", q], capture_output=True, text=True, check=True).stdout.strip()
def sql(q): return admin_sql("SET time_zone='+00:00'; " + q, DB)
def sql_fails(q):
    return subprocess.run(MYSQL.split() + ["-N", DB, "-e", q], capture_output=True, text=True).returncode != 0

work = tempfile.mkdtemp()
cfg = os.path.join(work, "config.php")
open(cfg, "w").write(f"<?php return ['db'=>['host'=>'127.0.0.1','port'=>3306,'name'=>'{DB}','user'=>'{DBUSER}','pass'=>'{PASSW}'],"
                     f"'app'=>['name'=>'Old Name','base_url'=>'http://127.0.0.1:{PORT}','timezone'=>'America/Chicago','default_lock_time'=>'19:30','games_per_week'=>6]];")
def migrate(*flags):
    r = subprocess.run(["php", "bin/migrate_phase2_leagues.php", *flags, f"--config={cfg}"], cwd=APP, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr

admin_sql(f"DROP DATABASE IF EXISTS {DB}; CREATE DATABASE {DB} CHARACTER SET utf8mb4; GRANT ALL ON {DB}.* TO '{DBUSER}'@'127.0.0.1'; GRANT ALL ON {DB}.* TO '{DBUSER}'@'localhost';")
admin_sql(f"SOURCE {HERE}/fixtures/schema_phase1.sql", DB)
h = subprocess.run(["php", "-r", "echo password_hash('testpass123', PASSWORD_DEFAULT);"], capture_output=True, text=True).stdout
sql(f"INSERT INTO users (email,name,password_hash,is_admin) VALUES ('boss@example.com','Boss','{h}',1),('dana@example.com','Dana Curler','{h}',0),('sam@example.com','Sam Sweep','{h}',0)")
sql("INSERT INTO seasons (name,is_active) VALUES ('2025-26',0),('2026-27',1)")
sql("INSERT INTO teams (season_id,name) SELECT id,'Anderson' FROM seasons WHERE name='2026-27' UNION ALL SELECT id,'Bergman' FROM seasons WHERE name='2026-27' UNION ALL SELECT id,'Old Rink' FROM seasons WHERE name='2025-26'")
sql("INSERT INTO weeks (season_id,week_number,game_date,lock_at,is_published) SELECT id,1,CURDATE(),DATE_SUB(NOW(),INTERVAL 2 DAY),1 FROM seasons WHERE name='2026-27'")
sql("INSERT INTO weeks (season_id,week_number,game_date,lock_at,is_published) SELECT id,2,CURDATE(),DATE_ADD(NOW(),INTERVAL 2 DAY),1 FROM seasons WHERE name='2026-27'")
sql("INSERT INTO games (week_id,slot,home_team_id,away_team_id,home_score,away_score,status) SELECT w.id,1,(SELECT id FROM teams WHERE name='Anderson'),(SELECT id FROM teams WHERE name='Bergman'),7,3,'final' FROM weeks w WHERE week_number=1")
sql("INSERT INTO games (week_id,slot,home_team_id,away_team_id) SELECT w.id,1,(SELECT id FROM teams WHERE name='Anderson'),(SELECT id FROM teams WHERE name='Bergman') FROM weeks w WHERE week_number=2")
sql("INSERT INTO picks (user_id,game_id,picked_team_id) SELECT u.id,g.id,g.home_team_id FROM users u JOIN games g WHERE u.email='dana@example.com'")
sql("INSERT INTO invites (code,label,max_uses) VALUES ('c0c0c0c0c0c0c0c0c0c0c0c0c0c0c0c0','Tuesday',5)")
sql("REPLACE INTO settings (scope_type,scope_id,name,value) VALUES ('platform',0,'timezone','America/Toronto'),('platform',0,'time_format','24')")
N_USERS = int(sql("SELECT COUNT(*) FROM users")); N_PICKS = int(sql("SELECT COUNT(*) FROM picks"))

print("step 1: schema")
rc, out = migrate("--schema"); check("dry run changes nothing", rc == 0 and sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='clubs'") == "0", out)
rc, out = migrate("--schema", "--apply"); check("schema step applies", rc == 0 and "Step 1 done" in out, out)
check("tables exist", sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('clubs','leagues','league_members')") == "3")
check("the old site still works at this point: old-style inserts without a league are accepted",
      not sql_fails("INSERT INTO invites (code,max_uses) VALUES ('d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0',1); INSERT INTO seasons (name) VALUES ('Old code season')"))
rc, out = migrate("--schema", "--apply"); check("running it twice is harmless", rc == 0, out)
rc, out = migrate(); check("data step refuses to run before... nothing is lost: dry run works", rc == 0 and "DRY RUN" in out, out)

print("step 2: data")
check("dry run rolled everything back", sql("SELECT COUNT(*) FROM clubs") == "0" and sql("SELECT COUNT(*) FROM league_members") == "0")
rc, out = migrate("--apply"); check("data step applies", rc == 0 and "Step 2 done" in out, out)
check("St. Paul Curling Club and Metro League exist", sql("SELECT CONCAT(c.name,'/',l.name) FROM leagues l JOIN clubs c ON c.id=l.club_id") == "St. Paul Curling Club/Metro League")
check("the platform time zone and 24-hour choice carried over", sql("SELECT CONCAT(l.timezone,'|',c.time_format,'|',l.games_per_week,'|',l.default_lock_time) FROM leagues l JOIN clubs c ON c.id=l.club_id") == "America/Toronto|24|6|19:30")
check("every season is in the league", sql("SELECT COUNT(*) FROM seasons WHERE league_id IS NULL") == "0")
check("every invite is in the league", sql("SELECT COUNT(*) FROM invites WHERE league_id IS NULL") == "0")
check("every user is a member", sql("SELECT COUNT(*) FROM league_members WHERE status='active'") == str(N_USERS))
check("no picks lost", sql("SELECT COUNT(*) FROM picks") == str(N_PICKS))
sql("INSERT INTO invites (code,max_uses) VALUES ('e0e0e0e0e0e0e0e0e0e0e0e0e0e0e0e0',1)")
sql("INSERT INTO users (email,name,password_hash) VALUES ('late@example.com','Late Joiner','x')")
rc, out = migrate("--apply"); check("running again picks up rows created in between and adds no duplicates", rc == 0 and sql("SELECT COUNT(*) FROM clubs") == "1" and sql("SELECT COUNT(*) FROM leagues") == "1" and sql("SELECT COUNT(*) FROM invites WHERE league_id IS NULL") == "0" and sql("SELECT COUNT(*) FROM league_members") == str(N_USERS + 1), out)

print("step 3: finish")
rc, out = migrate("--finish"); check("dry run changes nothing", rc == 0 and sql("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='seasons' AND COLUMN_NAME='league_id'") == "YES", out)
rc, out = migrate("--finish", "--apply"); check("finish applies", rc == 0 and "Step 3 done" in out, out)
check("league_id is now required", sql("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='seasons' AND COLUMN_NAME='league_id'") == "NO")
check("a season cannot be created without a league", sql_fails("INSERT INTO seasons (name) VALUES ('nope')"))
check("season names are unique inside a league", sql_fails("INSERT INTO seasons (league_id,name) SELECT id,'2026-27' FROM leagues WHERE slug='metro'"))
METRO = sql("SELECT id FROM leagues WHERE slug='metro'")
sql("INSERT INTO clubs (name,slug) VALUES ('Other','other')"); OTHER = sql("SELECT id FROM clubs WHERE slug='other'")
sql(f"INSERT INTO leagues (club_id,name,slug) VALUES ({OTHER},'Other League','o')"); OL = sql("SELECT id FROM leagues WHERE slug='o'")
check("the same season name is fine in another league", not sql_fails(f"INSERT INTO seasons (league_id,name) VALUES ({OL},'2026-27')"))
sql(f"DELETE FROM clubs WHERE id={OTHER}")
rc, out = migrate("--finish", "--apply"); check("finish can be run again", rc == 0, out)
rc, out = migrate("--status"); check("status report works", rc == 0 and "St. Paul Curling Club / Metro League" in out, out)
check("a second dry run of step 2 reports nothing new", "created club" not in migrate()[1])

print("phase 3: roles")
def migrate3(*flags):
    r = subprocess.run(["php", "bin/migrate_phase3_roles.php", *flags, f"--config={cfg}"], cwd=APP, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr
sql("INSERT INTO users (email,name,password_hash,is_admin) VALUES ('second@example.com','Second Admin','%s',1),('lost@example.com','Admin Nowhere','%s',1)" % (h, h))
sql("INSERT INTO league_members (user_id, league_id) SELECT u.id, l.id FROM users u JOIN leagues l WHERE u.email='second@example.com'")
rc, out = migrate3("--schema"); check("phase 3 schema dry run changes nothing", rc == 0 and sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admin_roles'") == "0", out)
rc, out = migrate3("--schema", "--apply"); check("phase 3 schema applies", rc == 0 and sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('admin_roles','audit_log')") == "2", out)
rc, out = migrate3("--platform-admin=nobody@example.com", "--apply"); check("an unknown platform admin email is refused", rc != 0 and sql("SELECT COUNT(*) FROM admin_roles") == "0", out)
rc, out = migrate3("--platform-admin=boss@example.com"); check("roles dry run changes nothing", rc == 0 and sql("SELECT COUNT(*) FROM admin_roles") == "0", out)
rc, out = migrate3("--platform-admin=boss@example.com", "--apply"); check("roles apply", rc == 0, out)
check("the named account is platform admin and admin of the club", sql("SELECT GROUP_CONCAT(role ORDER BY role) FROM admin_roles r JOIN users u ON u.id=r.user_id WHERE u.email='boss@example.com'") == "platform,club", sql("SELECT GROUP_CONCAT(CONCAT(user_id,role,scope_id)) FROM admin_roles")+out)
check("the other admin becomes admin of Metro League", sql("SELECT GROUP_CONCAT(CONCAT(r.role,':',l.name)) FROM admin_roles r JOIN users u ON u.id=r.user_id JOIN leagues l ON l.id=r.scope_id WHERE u.email='second@example.com'") == "league:Metro League")
check("the migration is in the audit log", sql("SELECT COUNT(*) FROM audit_log WHERE action='migration.roles'") == "1")
n = sql("SELECT COUNT(*) FROM admin_roles")
rc, out = migrate3("--platform-admin=boss@example.com", "--apply"); check("running it again adds nothing", rc == 0 and sql("SELECT COUNT(*) FROM admin_roles") == n, out)
rc, out = migrate3("--status"); check("status lists the roles", rc == 0 and "boss@example.com" in out, out)

print("phase 4: archives")
def migrate4(*flags, config=None):
    r = subprocess.run(["php", "bin/migrate_phase4_archives.php", *flags, f"--config={config or cfg}"], cwd=APP, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr
has4 = lambda: sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('season_results','season_team_results','club_admin_invites')")
rc, out = migrate4(); check("phase 4 dry run changes nothing", rc == 0 and has4() == "0" and "DRY RUN" in out, out)
rc, out = migrate4("--apply"); check("phase 4 applies", rc == 0 and has4() == "3" and sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='seasons' AND COLUMN_NAME='closed_at'") == "1", out)
rc, out = migrate4("--apply"); check("and is safe to run again", rc == 0 and "would" not in out and "doing" not in out, out)
rc, out = migrate4("--status"); check("status works", rc == 0 and "closed seasons: 0" in out, out)
check("existing seasons are open", sql("SELECT COUNT(*) FROM seasons WHERE closed_at IS NOT NULL") == "0")
# the same script on a database built from the frozen Phase 3 schema
admin_sql(f"DROP DATABASE IF EXISTS {DB}p3; CREATE DATABASE {DB}p3 CHARACTER SET utf8mb4; GRANT ALL ON {DB}p3.* TO '{DBUSER}'@'127.0.0.1'; GRANT ALL ON {DB}p3.* TO '{DBUSER}'@'localhost';")
admin_sql(f"SOURCE {HERE}/fixtures/schema_phase3.sql", DB + "p3")
cfg3 = os.path.join(work, "config_p3.php")
open(cfg3, "w").write(open(cfg).read().replace(f"'name'=>'{DB}'", f"'name'=>'{DB}p3'"))
rc, out = migrate4("--apply", config=cfg3)
check("it also upgrades a database built from the Phase 3 schema", rc == 0 and admin_sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('season_results','season_team_results','club_admin_invites')", DB + "p3") == "3", out)
admin_sql(f"DROP DATABASE IF EXISTS {DB}p3")

print("phase 6: throttling and retention")
def migrate6(*flags, config=None):
    r = subprocess.run(["php", "bin/migrate_phase6.php", *flags, f"--config={config or cfg}"], cwd=APP, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr
has6 = lambda db=None: admin_sql("SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rate_limits') + (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='seasons' AND COLUMN_NAME='picks_trimmed_at')", db or DB)
rc, out = migrate6(); check("phase 6 dry run changes nothing", rc == 0 and has6() == "0" and "DRY RUN" in out, out)
rc, out = migrate6("--status"); check("status shows both pieces missing", rc == 0 and out.count("MISSING") == 2, out)
rc, out = migrate6("--apply"); check("phase 6 applies", rc == 0 and has6() == "2", out)
rc, out = migrate6("--apply"); check("and is safe to run again", rc == 0 and "would" not in out and "doing" not in out, out)
rc, out = migrate6("--status"); check("status shows both present", rc == 0 and "MISSING" not in out and "already trimmed:    0" in out, out)
check("existing seasons are untrimmed", sql("SELECT COUNT(*) FROM seasons WHERE picks_trimmed_at IS NOT NULL") == "0")
admin_sql(f"DROP DATABASE IF EXISTS {DB}p5; CREATE DATABASE {DB}p5 CHARACTER SET utf8mb4; GRANT ALL ON {DB}p5.* TO '{DBUSER}'@'127.0.0.1'; GRANT ALL ON {DB}p5.* TO '{DBUSER}'@'localhost';")
admin_sql(f"SOURCE {HERE}/fixtures/schema_phase5.sql", DB + "p5")
cfg5 = os.path.join(work, "config_p5.php")
open(cfg5, "w").write(open(cfg).read().replace(f"'name'=>'{DB}'", f"'name'=>'{DB}p5'"))
check("a database built from the frozen Phase 5 schema lacks both", has6(DB + "p5") == "0")
rc, out = migrate6("--apply", config=cfg5)
check("it upgrades a database built from the Phase 5 schema", rc == 0 and has6(DB + "p5") == "2", out)
admin_sql(f"DROP DATABASE IF EXISTS {DB}p5")
# the fresh-install schema and the migration produce the same columns
cols = lambda db: admin_sql("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rate_limits'", db)
admin_sql(f"DROP DATABASE IF EXISTS {DB}f; CREATE DATABASE {DB}f CHARACTER SET utf8mb4")
admin_sql(f"SOURCE {HERE}/../db/schema.sql", DB + "f")
check("rate_limits has the same columns from schema.sql and from the migration", cols(DB + "f") == cols(DB) and cols(DB) != "")
check("seasons has picks_trimmed_at in schema.sql too", admin_sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='seasons' AND COLUMN_NAME='picks_trimmed_at'", DB + "f") == "1")
has7 = lambda db=None: admin_sql("SELECT (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='demo_kind') + (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='clubs' AND COLUMN_NAME='is_demo') + (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='contact_requests')", db or DB)
def migrate7(*flags, config=None):
    r = subprocess.run(["php", "bin/migrate_phase7.php", *flags, f"--config={config or cfg}"], cwd=APP, capture_output=True, text=True)
    return r.returncode, r.stdout + r.stderr
print("phase 7: home page and demo")
check("before: none of the Phase 7 pieces exist", has7() == "0")
rc, out = migrate7(); check("phase 7 dry run changes nothing", rc == 0 and has7() == "0" and "DRY RUN" in out and out.count("would do") == 4, out)
rc, out = migrate7("--status"); check("status shows all three missing", rc == 0 and out.count("MISSING") == 3, out)
admin_sql(f"DROP DATABASE IF EXISTS {DB}p6; CREATE DATABASE {DB}p6 CHARACTER SET utf8mb4; GRANT ALL ON {DB}p6.* TO '{DBUSER}'@'127.0.0.1'; GRANT ALL ON {DB}p6.* TO '{DBUSER}'@'localhost';")
admin_sql(f"SOURCE {HERE}/fixtures/schema_phase6.sql", DB + "p6")
cfg6 = os.path.join(work, "config_p6.php")
open(cfg6, "w").write(open(cfg).read().replace(f"'name'=>'{DB}'", f"'name'=>'{DB}p6'"))
check("a database built from the frozen Phase 6 schema lacks all three", has7(DB + "p6") == "0")
rc, out = migrate7("--apply", config=cfg6)
check("it upgrades a database built from the Phase 6 schema", rc == 0 and has7(DB + "p6") == "3", out)
admin_sql(f"DROP DATABASE IF EXISTS {DB}p6")
rc, out = migrate7("--apply"); check("phase 7 applies to the Phase 6 database", rc == 0 and has7() == "3", out)
rc, out = migrate7("--apply"); check("and is safe to run again", rc == 0 and "would" not in out and "doing" not in out, out)
rc, out = migrate7("--status"); check("status shows all present", rc == 0 and "MISSING" not in out, out)
colsets = lambda db: admin_sql("SELECT GROUP_CONCAT(CONCAT(TABLE_NAME,'.',COLUMN_NAME,':',COLUMN_TYPE,':',IS_NULLABLE) ORDER BY TABLE_NAME, ORDINAL_POSITION) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND ((TABLE_NAME='users' AND COLUMN_NAME='demo_kind') OR (TABLE_NAME='clubs' AND COLUMN_NAME='is_demo') OR TABLE_NAME='contact_requests')", db)
check("the new columns and table match schema.sql", colsets(DB + "f") == colsets(DB) and colsets(DB) != "")
check("users.demo_kind starts empty for everyone", sql("SELECT COUNT(*) FROM users WHERE demo_kind IS NOT NULL") == "0")
admin_sql("DROP TABLE contact_requests; ALTER TABLE users DROP INDEX idx_users_demo, DROP COLUMN demo_kind; ALTER TABLE clubs DROP COLUMN is_demo", DB)    # back, to test the new code before the migration
check("fixture: the Phase 7 pieces are gone again", has7() == "0")
admin_sql(f"DROP DATABASE IF EXISTS {DB}f")

print("the new app on the migrated database")
shutil.copytree(os.path.join(APP, "public"), os.path.join(work, "app/public")); shutil.copytree(os.path.join(APP, "src"), os.path.join(work, "app/src")); os.makedirs(os.path.join(work, "app/config"))
shutil.copy(cfg, os.path.join(work, "app/config/config.php"))
srv = subprocess.Popen(["php", "-S", f"127.0.0.1:{PORT}"], cwd=os.path.join(work, "app/public"), env={**os.environ, "PHP_CLI_SERVER_WORKERS": "4"}, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
BASE = f"http://127.0.0.1:{PORT}"
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None
jar = http.cookiejar.CookieJar(); op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), NoRedirect)
def req(path, data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    try: r = op.open(urllib.request.Request(BASE + path, data=body), timeout=20)
    except urllib.error.HTTPError as e: r = e
    return (r.status if hasattr(r, "status") else r.code), r.read().decode("utf8", "replace")
try:
    for _ in range(40):
        try: req("/login.php"); break
        except Exception: time.sleep(0.25)
    tok = re.search(r'name="_csrf" value="([0-9a-f]+)"', req("/login.php")[1]).group(1)
    s, _ = req("/login.php", {"_csrf": tok, "email": "dana@example.com", "password": "testpass123"})
    check("an existing member signs in as before", s == 302)
    s, html = req("/index.php")
    check("the header shows the club, and there is no switcher with one league", s == 200 and "St. Paul Curling Club" in html and "Metro League" in html and "league-switch" not in html)
    check("this week's games and the member's picks are there", "Anderson" in html and "Bergman" in html)
    check("their time zone and 24-hour clock are used", re.search(r"Open until [A-Za-z]{3} [A-Za-z]{3} \d+, \d\d:\d\d ET", html) is not None, re.findall(r"Open until[^<]*", html))
    check("footer says Curl Pick", "Curl Pick" in html)
    for p in ["/results.php", "/leaderboard.php", "/standings.php"]:
        s, html = req(p); check(f"{p} loads with the same people and teams", s == 200 and not re.search(r"(Warning|Notice|Fatal error)", html) and ("Dana Curler" in html or "Anderson" in html), s)
    s, html = req("/leaderboard.php"); check("the leaderboard lists every member", "Sam Sweep" in html and "Dana Curler" in html)
    s, html = req("/results.php?season=" + sql("SELECT id FROM seasons WHERE name='2025-26'"))
    check("the older season is still viewable", s == 200 and "2025-26" in html)
    s, html = req("/privacy.php"); check("the privacy notice loads", s == 200 and "Privacy notice" in html and "Former member" in html)
    s, html = req("/health.php"); check("the health check answers", s == 200 and '"status":"ok"' in html)
    jar.clear()
    s, html = req("/"); check("before the Phase 7 migration the home page shows (without the demo or the form)", s == 200 and "How a week works" in html and "Try the demo" not in html and "Contact details will be added" in html and not re.search(r"(Warning|Notice|Fatal error)", html), s)
    s, html = req("/demo.php"); check("and the demo says it is not available", s == 200 and "not available right now" in html and not re.search(r"(Warning|Notice|Fatal error)", html))
    s, _ = req("/index.php"); check("/index.php still sends visitors to sign in", s == 302)
    tok = re.search(r'name="_csrf" value="([0-9a-f]+)"', req("/login.php")[1]).group(1)
    s, _ = req("/login.php", {"_csrf": tok, "email": "boss@example.com", "password": "testpass123"})
    s, html = req("/admin/publicsite.php"); check("the Public site page explains the migration is needed", s == 200 and "migrate_phase7.php --apply" in html and not re.search(r"(Warning|Notice|Fatal error)", html), s)
    jar.clear()
    tok = re.search(r'name="_csrf" value="([0-9a-f]+)"', req("/login.php")[1]).group(1)
    req("/login.php", {"_csrf": tok, "email": "dana@example.com", "password": "testpass123"})
    # New files copied BEFORE the migration ran: nothing may break while the table and column are missing.
    admin_sql("DROP TABLE rate_limits; ALTER TABLE seasons DROP COLUMN picks_trimmed_at", DB)
    check("fixture: the Phase 6 pieces are gone", has6() == "0")
    jar.clear()
    tok = re.search(r'name="_csrf" value="([0-9a-f]+)"', req("/login.php")[1]).group(1)
    s, _ = req("/login.php", {"_csrf": tok, "email": "dana@example.com", "password": "wrong"})
    s2, html = req("/login.php")
    check("before the migration a wrong password still just fails (the throttle steps aside)", s == 302 and "incorrect" in html and not re.search(r"(Warning|Notice|Fatal error)", html))
    tok = re.search(r'name="_csrf" value="([0-9a-f]+)"', req("/login.php")[1]).group(1)
    s, _ = req("/login.php", {"_csrf": tok, "email": "dana@example.com", "password": "testpass123"})
    check("and a right one signs in", s == 302 and req("/index.php")[0] == 200)
    s, html = req("/results.php?season=" + sql("SELECT id FROM seasons WHERE name='2025-26'"))
    check("past seasons still open without the new column", s == 200 and not re.search(r"(Warning|Notice|Fatal error)", html))
    jar.clear()
    tok = re.search(r'name="_csrf" value="([0-9a-f]+)"', req("/login.php")[1]).group(1)
    s, _ = req("/login.php", {"_csrf": tok, "email": "boss@example.com", "password": "testpass123"})
    s, html = req("/admin/privacy.php")
    check("the privacy settings page opens and explains nothing can be trimmed yet", s == 200 and not re.search(r"(Warning|Notice|Fatal error)", html), s)
    s, html = req("/admin/system.php")
    check("the system check says to run the migration", s == 200 and "run php bin/migrate_phase6.php --apply" in html)
    check("the health check still answers", req("/health.php")[0] == 200)
    rc, out = migrate6("--apply"); check("running the migration afterwards puts everything right", rc == 0 and has6() == "2", out)
    rc, out = migrate7("--apply"); check("then the Phase 7 migration", rc == 0 and has7() == "3", out)
    jar.clear()
    s, html = req("/"); check("the home page works after it", s == 200 and 'action="/contact.php"' in html and not re.search(r"(Warning|Notice|Fatal error)", html))
    tok = re.search(r'name="_csrf" value="([0-9a-f]+)"', html).group(1)
    s, _ = req("/contact.php", {"_csrf": tok, "name": "Mig Tester", "club": "Old Club", "email": "mig@example.com", "message": "hello", "website": ""})
    check("the contact form stores a message", s == 302 and sql("SELECT COUNT(*) FROM contact_requests WHERE email='mig@example.com'") == "1")
    admin_sql("REPLACE INTO settings (scope_type, scope_id, name, value) VALUES ('platform', 0, 'demo_enabled', '1')", DB)
    tok = re.search(r'name="_csrf" value="([0-9a-f]+)"', req("/demo.php")[1]).group(1)
    s, _ = req("/demo.php", {"_csrf": tok})
    s2, html = req("/index.php")
    check("the demo starts on a migrated database and shows its games", s == 302 and s2 == 200 and "Granite Hogs" in html and "Demo." in html and not re.search(r"(Warning|Notice|Fatal error)", html))
    s, html = req("/leaderboard.php"); check("its leaderboard lists the made-up members", s == 200 and "Alex Rivera" in html)
finally:
    srv.terminate()
    err = srv.stderr.read().decode() if srv.stderr else ""
    if re.search(r"PHP (Warning|Notice|Fatal|Deprecated)", err): FAIL += 1; print("  FAIL  PHP warnings in server log:\n" + err[:600])
    admin_sql(f"DROP DATABASE IF EXISTS {DB};"); shutil.rmtree(work, ignore_errors=True)
print(f"\n{PASS} passed, {FAIL} failed")
sys.exit(1 if FAIL else 0)
