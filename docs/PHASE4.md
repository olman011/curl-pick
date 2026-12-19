# Phase 4: club management, closing seasons, archive and delete

**What changes for members:** nothing they will notice. Past seasons look the same, but once a season is closed the final leaderboard and team standings are stored permanently, so they stay even when old weekly picks are trimmed later.

## What is new for admins
- **Close season** (Admin > Seasons): league admins and up. Saves the final leaderboard (rank, correct picks, weeks counted, perfect weeks, medal) and team standings. If games have no final score you are warned and can tick "close anyway". A closed season's scores, teams and weeks are frozen. A **club admin** can **Reopen** it (the saved results are deleted and recalculated from the picks).
- **Download results / picks (CSV)** on the same page, per season. Names only, no emails. Every download is in the audit log. Do this before any trimming of old picks.
- **Club settings** (Admin > Clubs & leagues > Club settings): club admins edit the club name, default time zone for new leagues, and the 12/24-hour clock for every league in the club.
- **Disable / enable a club** (platform admin): a disabled club's members are shut out of all its leagues, and its admins cannot add leagues. Nothing is deleted.
- **Archive a league** now requires every one of its seasons to be closed. Archived leagues do not count toward the club's league limit.
- **Permanent delete** (platform admin only): an archived league, or a disabled club with no active leagues. You must type the exact name. It removes everything inside, including its admin roles, and is written to the audit log first.
- **Invite the first admin of a club by email** (Admin > Admins & roles, platform admin): if the email has no account yet, a single-use link is created (valid 7 days). It is emailed if mail is configured and shown to you once so you can send it yourself. The person creates their account from the link and becomes the club admin.
- A deleted account appears as **Former member** in closed-season results.

## Install order: staging first, then live (quiet window, no game in 24 hours)
Phase 4 only **adds** columns and tables, so the Phase 3 code keeps working until you copy the new code. **Run the migration before copying the code.** Run each command on its own.

1. Backup (live): `ops/backup.sh`. For staging, refresh it from live first, as before.
2. Unpack into a scratch folder:
   ```
   rm -rf /tmp/phase4 && unzip -q ~/phase4.zip -d /tmp/phase4
   ```
3. Migration, staging first. Dry run, then real:
   ```
   sudo -u www-data php /tmp/phase4/bin/migrate_phase4_archives.php --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
   ```
   sudo -u www-data php /tmp/phase4/bin/migrate_phase4_archives.php --apply --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
4. Copy the code: `cd /var/www/html/thehogline/curl-pick-staging && unzip -o ~/phase4.zip`
5. Tests: `TEST_MYSQL="sudo mariadb" ./tests/run.sh` (expect 41 / 66 / 91 / 90 / 63 / 50).
6. Smoke test on staging: Seasons page (Close season on a past season, check the leaderboard looks the same, download the CSVs, Reopen it), Clubs & leagues (Club settings), and Admins & roles.
7. Live: the same with `/var/www/html/thehogline/curl-pick`.

## Rollback
Put the Phase 3 code back. The new columns and tables are ignored by it. If you had closed a season, its results simply recalculate from the picks again.

## Things to know
- Closing a season is the moment to export the picks. A trimming job comes in Phase 6; until then nothing deletes picks.
- Perfect-week badges on a closed season's page come from the picks, so they disappear once old picks are trimmed. The totals, ranks, medals and perfect-week counts are saved.
