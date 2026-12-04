# Phase 1: time and settings groundwork

**What changes for members:** almost nothing. Deadlines show the same moment as today, now with the zone named ("Thu Dec 3, 8:45 PM CT"), and the footer shows the lock time in 12-hour form.
**What changes underneath:** every stored time becomes UTC; the league has a time zone; settings can be saved per scope (platform now, club and league in Phase 2).

## How it is built to be safe
- The new code works in **both** modes. Deploying it changes nothing until you flip the switch. The switch (`time_utc`) is flipped by the migration script, in the same database transaction as the data conversion, so it is all-or-nothing.
- The migration script has a **dry run** (the default), a real run (`--apply`), and a **rollback** (`--rollback --apply`).
- Before committing, the script checks that **every pick deadline displays exactly as before** and refuses to commit if any would change. It also refuses to run if the database clock disagrees with your configured zone.
- Every original value is saved in a `time_migration_backup` table, and you take a normal backup first.

## Daylight-saving rules (also in `docs/DECISIONS.md`)
- A time that **does not exist** (clocks spring forward; 2:30 AM on the second Sunday of March) becomes the same wall time after the jump (3:30 AM), and the admin sees a notice.
- A time that **happens twice** (clocks fall back; 1:30 AM on the first Sunday of November) means the first one, and the admin sees a notice.
- Game dates are calendar dates and never shift.

## Install order: staging first, then live
Run each command separately and wait for it to finish.

### A. Staging (rehearsal, about 20 minutes)
1. Refresh staging from a fresh backup of live, so it mirrors live exactly:
   ```
   cd /var/www/html/thehogline/curl-pick
   ops/backup.sh
   ops/restore.sh "$(ls -t /var/backups/hogline/hogline-*.sql.* | grep -v sha256 | head -1)" hogline_staging /var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
2. Put the Phase 1 code in the **staging** folder (never the live folder yet):
   ```
   cd /var/www/html/thehogline/curl-pick-staging
   git pull
   ```
   (or unzip `phase1.zip` over it).
3. Settings table migration, on the staging database only:
   ```
   sudo mysql hogline_staging < db/MIGRATION_phase1_settings.sql
   ```
4. Open staging and click around. It is still in the old mode: nothing should look different except the zone name after times.
5. Dry run of the time migration (changes nothing):
   ```
   php bin/migrate_phase1_utc.php
   ```
   Read the report. You want `Deadline check: N of N deadlines display identically`, and no surprises in the daylight-saving lines.
6. For real, on staging:
   ```
   php bin/migrate_phase1_utc.php --apply
   ```
7. Click through staging again: picks, results, leaderboard, standings, and each admin screen. **Compare the pick deadlines with the live site.** They must match. Open Admin > Time zone & format, and try changing the zone and back.
8. Optional but reassuring: `php bin/migrate_phase1_utc.php --rollback --apply`, check staging still looks right, then `--apply` again.

### B. Live (pick a quiet time, not the evening before a deadline)
1. Take a backup: `ops/backup.sh`
2. Settings migration (safe with the old code running): `sudo mysql picks < db/MIGRATION_phase1_settings.sql`
3. Deploy the code: `git pull` in the live folder. Check the site: it should look the same, with zone names after times.
4. Take another backup: `ops/backup.sh`
5. Dry run, then for real:
   ```
   php bin/migrate_phase1_utc.php
   php bin/migrate_phase1_utc.php --apply
   ```
6. Smoke test: log in, picks page, results, leaderboard, standings, each admin page, and check the deadline matches what you had before.
7. If anything is wrong: `php bin/migrate_phase1_utc.php --rollback --apply` puts everything back in local time, or restore the backup from step 4.

## Tests
`TEST_MYSQL="sudo mysql" ./tests/run.sh` now also proves the migration end to end: it builds a throwaway site with the old storage format and awkward times (both daylight-saving Sundays, 40 members, about 1,000 picks), runs the checks, migrates, runs them again, rolls back, and confirms every value came back identical. The daylight-saving unit tests (`php tests/tz_test.php`) cover Central, Eastern, Saskatchewan (no daylight time), Pacific, Atlantic, and Newfoundland (UTC-3:30).

## What is not in Phase 1
Per-league and per-club zones (the setting is platform-wide until Phase 2 adds leagues), the club 12/24-hour option (platform-wide for now), and any change to who can see what. The settings table and `setting_scope_chain()` in `src/settings.php` are where Phase 2 plugs in.
