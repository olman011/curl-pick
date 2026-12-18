# Phase 2: clubs, leagues, membership and the league switcher

**What changes for members of the Metro League:** the header now shows **St. Paul Curling Club**, the league name sits under it, and the footer says **Curl Pick**. Picks, results, the leaderboard and standings are the same people, teams and numbers as before. Times use the zone and 12/24-hour setting that the Metro League already had.
**What is new:** the site can hold many clubs, and each club many leagues. Every league has its own members, seasons, teams, weeks, invites and time zone. A person has one account and can belong to several leagues; if they do, a league switcher appears in the header (with one league there is no switcher).

## What the code does now
- **Everything is scoped to the current league.** Seasons, weeks, teams, games, picks, leaderboards, invites and member lists are all looked up through the league you are working in. A week, season, team, invite or user id that belongs to another league simply is not found, however it reaches the server (URL, form field, stale page).
- **The current league is checked on every request.** It is remembered in your session, but re-verified against your real memberships each time, so a removed member or an archived league loses access immediately.
- **One invite = one league.** Someone with no account creates one and joins only that league. Someone who already has an account (signed in, or "Sign in to join" from the invite page) gets a "Join this league?" confirmation. Using the invite of a league you are already in spends nothing. Each invite use is counted in a way that two people cannot both take the last use.
- **Each league has its own active season.** Activating a season in one league never touches another's.
- **Time zone is per league; 12/24-hour clock is per club.** Both are edited on Admin > Time zone & format.
- **Members who leave** keep their place in the results of seasons they played (decision 9). They stop appearing in the current member list and cannot enter the league.
- **Clubs and leagues page** (Admin > Clubs & leagues): create clubs and leagues, archive/restore leagues, set each club's league limit (default 10; archived leagues do not count).

### Admin rights until Phase 3 (read this)
Roles do not exist yet. For now an account marked **admin** can run the leagues **it is a member of**, and nothing else; this is checked in one function (`can_admin_league()` in `src/access.php`) that Phase 3 replaces. Because of that, a few safeguards are in place:
- A league admin cannot make someone an admin who also belongs to another league, and cannot disable or delete an account that belongs to other leagues. They can **Remove from league** instead.
- Any admin can open **Clubs & leagues** (platform level). Phase 3 narrows this to platform admins.
- The site theme is still one setting for the whole site until Phase 5.

## How the migration is built to be safe
The new code cannot run on the old database, and the old code must keep working while you prepare. So the migration is a **separate, self-contained script** (`bin/migrate_phase2_leagues.php`) that reads your `config.php` and does not use the app's code. It runs in three steps, and every step is a **dry run unless you add `--apply`**:

| Step | Command | What it does | Old code still works afterwards? |
|------|---------|--------------|-----|
| 1 | `--schema` | Adds the `clubs`, `leagues`, `league_members` tables and an empty (nullable) `league_id` on seasons and invites. | Yes |
| 2 | *(no flag)* | Creates **St. Paul Curling Club** and **Metro League**, carrying over your time zone, clock format, games per week and default lock time; puts every season and invite in it; makes every user a member. One transaction, with checks before it commits. Safe to run again. | Yes |
| 3 | `--finish` | Makes `league_id` mandatory, adds the links, and makes season names unique **per league** instead of site-wide. | **No** (see rollback below) |

`--status` shows where things stand at any time and changes nothing. The script refuses to run if the Phase 1 time migration has not been applied.

## Install order: staging first, then live
Run each command separately and wait for it to finish. Replace `~` paths if you put the zip somewhere else.

### A. Staging (rehearsal, about 30 minutes)
1. Refresh staging from a fresh backup of live (same as Phase 1):
   ```
   cd /var/www/html/thehogline/curl-pick
   ops/backup.sh
   ```
   ```
   ops/restore.sh "$(ls -t /var/backups/hogline/hogline-*.sql.* | grep -v sha256 | head -1)" hogline_staging /var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
2. Unpack the zip into a scratch folder (this is where you will run the migration from):
   ```
   rm -rf /tmp/phase2 && unzip -q ~/phase2.zip -d /tmp/phase2
   ```
3. Step 1, dry run then real. (`sudo -u www-data` because that account can read the config file.)
   ```
   sudo -u www-data php /tmp/phase2/bin/migrate_phase2_leagues.php --schema --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
   ```
   sudo -u www-data php /tmp/phase2/bin/migrate_phase2_leagues.php --schema --apply --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
4. Step 2, dry run then real:
   ```
   sudo -u www-data php /tmp/phase2/bin/migrate_phase2_leagues.php --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
   ```
   sudo -u www-data php /tmp/phase2/bin/migrate_phase2_leagues.php --apply --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
   You should see the club and league created, your seasons/invites attached, and "members added" equal to your member count.
5. Put the new code in the **staging** folder:
   ```
   cd /var/www/html/thehogline/curl-pick-staging
   unzip -o ~/phase2.zip
   ```
   ```
   rm -f tests/run_suite.py tests/seed_legacy_times.php
   ```
6. Run the migration's step 2 again (picks up anything created in between; harmless if nothing was) and look at the status:
   ```
   php bin/migrate_phase2_leagues.php --apply
   ```
   ```
   php bin/migrate_phase2_leagues.php --status
   ```
   (If you get "permission denied" on `config.php`, prefix the commands with `sudo -u www-data`.)
7. Click through staging as yourself and as an ordinary member (see the checklist below).
8. Run the automated tests on the server:
   ```
   TEST_MYSQL="sudo mysql" ./tests/run.sh
   ```
   Expect four blocks ending "0 failed" (unit, integration, isolation, migration).
9. Finish, dry run then real:
   ```
   php bin/migrate_phase2_leagues.php --finish
   ```
   ```
   php bin/migrate_phase2_leagues.php --finish --apply
   ```
10. Click through once more.

### Click-through checklist (staging)
- Sign in as yourself: header says **St. Paul Curling Club**, league **Metro League** below it, footer ends with **Curl Pick**. No switcher.
- Picks, Results, Leaders and Standings show the same teams and people as the live site; the current and past seasons are there.
- Admin pages all open: Seasons, Weeks & schedule, Teams, Invites, Members (shows every Metro member), Time zone & format.
- **Second test league, end to end:** Admin > Clubs & leagues > **New club** "Test Club", then **Add league** "Test League". Use the switcher to go to Test League. Create a season, add 4 teams, a week with a game, publish it. Create an invite and open it in a private browser window: create a test account. That account must see only Test League (no Metro teams or names). Switch back to Metro League: nothing from the test league appears.
- Open an invite link for Test League while signed in as yourself: you get a **Join** confirmation; after joining, the switcher appears.
- Delete nothing on live yet. When done with staging, leave the test club in place or archive its league.

### B. Live (quiet window; the old site keeps working until step 5)
Only do this after staging has been clean for a day or two. Pick a time with no game in the next 24 hours.
1. Backup, and check it:
   ```
   cd /var/www/html/thehogline/curl-pick
   ops/backup.sh
   ```
   ```
   ops/check-backup.sh
   ```
2. Scratch copy of the zip (as above) if you haven't already:
   ```
   rm -rf /tmp/phase2 && unzip -q ~/phase2.zip -d /tmp/phase2
   ```
3. Steps 1 and 2 against the **live** config (dry run first each time, then add `--apply`):
   ```
   sudo -u www-data php /tmp/phase2/bin/migrate_phase2_leagues.php --schema --config=/var/www/html/thehogline/curl-pick/config/config.php
   ```
   ```
   sudo -u www-data php /tmp/phase2/bin/migrate_phase2_leagues.php --schema --apply --config=/var/www/html/thehogline/curl-pick/config/config.php
   ```
   ```
   sudo -u www-data php /tmp/phase2/bin/migrate_phase2_leagues.php --config=/var/www/html/thehogline/curl-pick/config/config.php
   ```
   ```
   sudo -u www-data php /tmp/phase2/bin/migrate_phase2_leagues.php --apply --config=/var/www/html/thehogline/curl-pick/config/config.php
   ```
   Check that the dry run names the database `picks`.
4. Check the live site still works exactly as before (it is still on the old code).
5. Deploy the new code into the **live** folder, then tidy:
   ```
   cd /var/www/html/thehogline/curl-pick
   unzip -o ~/phase2.zip
   ```
   ```
   rm -f tests/run_suite.py tests/seed_legacy_times.php
   ```
6. Step 2 again, then the status:
   ```
   php bin/migrate_phase2_leagues.php --apply
   ```
   ```
   php bin/migrate_phase2_leagues.php --status
   ```
7. Smoke test on https://pick.thehogline.com: sign in, look at Picks/Results/Leaders/Standings, open Admin. If anything looks wrong, use **Rollback** below (still possible at this point).
8. When happy (a day later is fine), finish:
   ```
   php bin/migrate_phase2_leagues.php --finish --apply
   ```
9. Commit to git from your own folder (no `sudo`): `git add -A && git commit -m "Phase 2: clubs, leagues, membership" && git push`.

### Rollback
- **Before step "finish":** put the old code back (`git checkout .` in the folder, or unzip the previous package). The old code ignores the new tables and columns. The data you added stays harmlessly in place, and you can try again later.
- **After "finish":** the old code can no longer save seasons or invites (they now need a league). Restore the backup you took in step 1 (`ops/restore.sh`, as in the Phase 0 guide) **and** put the old code back. This is why finish waits until you are happy.

## Tests (all in `tests/run.sh`)
| Block | Checks |
|-------|--------|
| Unit | Daylight-saving and time zone rules (41). |
| Integration | The single-league St. Paul experience: sign-in, CSRF, member vs admin access, picks and locks, time handling (66). |
| Isolation | Two clubs, three leagues. A member of one league cannot read, save or guess their way into another through any page or id; admins cannot touch other leagues' weeks, teams, seasons, invites or members; removed members and archived leagues are shut out immediately; invites add people only to their league; league limit; per-league time zone and per-club clock (86). |
| Migration | Builds a database exactly as Phase 1 leaves it, runs all three steps, and runs the new app on the result (34). |
The load test (`LOAD_USERS=150 TEST_MYSQL="sudo mysql" ./tests/run.sh`) still passes with no errors after the extra league checks.

## What is deliberately not here yet
Roles and delegation (Phase 3), club management and season-close archives (Phase 4), logos and themes per club (Phase 5), privacy export/delete, retention and rate limiting (Phase 6).
