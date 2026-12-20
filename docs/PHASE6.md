# Phase 6: onboarding hardening

Phase 6 is the last step before a second club joins. It adds the privacy basics, throttles password guessing, removes old pick detail on a schedule, watches the server, and gives you a checklist for each new club.

## What changes

**For members**
- A **privacy notice** (`/privacy.php`, linked in the footer and on the sign-up form).
- On **My account**: *Download my data* (one JSON file with their account, leagues, picks and results) and *Delete my account*. Both ask for the password again. Deleting removes the account, picks and memberships, and replaces the person's name in saved season results with "Former member".
- Too many wrong passwords in a short time locks that sign-in for up to 15 minutes. Password-reset requests and sign-ups are limited too. Nothing changes for anyone who types their password correctly.

**For admins**
- **Admin > Privacy & retention** (platform admin): the privacy contact address, the date a legal review was recorded, how many prior seasons keep their weekly picks, and the on/off switch for deleting old picks. It also previews exactly which seasons the next nightly run would trim.
- **Admin > System check** (platform admin): PHP and database health, whether the Phase 6 migration has run, whether the throttle can see real visitor addresses behind Cloudflare, mail, disk space, when the nightly job last ran.
- **Admin > Onboarding checklist** (club admins for their clubs, platform admin for all): what is left before a club can go live, worked out from the live data. A club with a Canadian time zone shows **do not go live** until the privacy review date is recorded.
- A closed season whose pick detail has been trimmed says so on the Seasons page and cannot be reopened (the saved results could not be rebuilt).

**On the server**
- `bin/retention.php`: the nightly job that removes old pick detail (only for closed seasons with saved results, and only if you switch it on) and sweeps expired reset links.
- `public/health.php` and `ops/check-health.sh`: a health check every 5 minutes with email alerts.

## Install: staging first, then live in a quiet window

The migration is additive (one small table and one nullable column), and the Phase 5 code ignores both, so going back is always possible.

1. **Backup (live only):** `ops/backup.sh`
2. **Copy the files:** `cd /var/www/html/thehogline/curl-pick-staging && unzip -o ~/phase6.zip`
3. **Migrate** (do this straight after step 2; the site keeps working in between, but throttling and trimming are idle until it runs):
   ```
   php bin/migrate_phase6.php
   php bin/migrate_phase6.php --apply
   php bin/migrate_phase6.php --status
   ```
   The first command is a dry run. `--status` should show nothing MISSING.
4. **Tests:** `TEST_MYSQL="sudo mariadb" ./tests/run.sh` (expect 41 / 66 / 91 / 90 / 63 / 15 / 77 / 32 / 145 / 15 / 70).
5. **Smoke test on staging**
   - Sign in with a wrong password 7 times: the 7th attempt (even with the right password) should say to wait. The same browser or Wi-Fi stays blocked for up to 15 minutes; a phone on mobile data (a different address) signs in fine.
   - My account: download your data and open the file; check the privacy link in the footer.
   - Admin > System check: **Visitor address** should say *read from the Cloudflare header* and show your real address. If it says requests come from Cloudflare *without* a visitor address, tell me before going live: it means everybody would share one throttle.
   - Admin > Privacy & retention: set the privacy contact, save.
   - Admin > Onboarding checklist: open it for St. Paul.
6. **Nightly retention timer** (live; staging is optional):
   ```
   sudo cp ops/hogline-retention.service ops/hogline-retention.timer /etc/systemd/system/
   sudo systemctl daemon-reload && sudo systemctl enable --now hogline-retention.timer
   sudo -u www-data php bin/retention.php
   sudo -u www-data php bin/retention.php --apply
   ```
   The first run is a dry run; the second only sweeps expired links, because trimming is still off. Edit the paths in the `.service` file if your folder differs.
7. **Health check timer and alerts** (live):
   ```
   sudo nano /etc/hogline/ops.env          # add ALERT_EMAIL=you@example.com (see ops.env.example)
   sudo cp ops/hogline-health.service ops/hogline-health.timer /etc/systemd/system/
   sudo systemctl daemon-reload && sudo systemctl enable --now hogline-health.timer
   ops/check-health.sh
   ```
   It should print `OK`. If it reports the site did not answer, Apache may redirect plain http to https on this machine; the script follows that automatically, and `HEALTH_LOCAL_URL` in `ops.env` overrides it. Then add an **outside** monitor (UptimeRobot, Better Stack or similar, free tiers are fine) on `https://pick.thehogline.com/health.php`; that is the only check that notices the whole machine, power or internet being down. See `ops/MONITORING.md`.
8. **Live:** repeat steps 1 to 5 on `/var/www/html/thehogline/curl-pick`, then commit:
   ```
   git status
   git add -A && git commit -m "Phase 6: privacy, rate limiting, retention, monitoring, onboarding" && git push
   ```
   Never add `config/config.php`.

## Switching on trimming (when you are ready; not part of the install)
Trimming is **off** until you tick it. Before you do:
1. Close every finished season you want kept (Admin > Seasons > Close season). Only closed seasons with saved results are ever trimmed.
2. Download the picks CSV for any season you want to keep in full. The Seasons page says "The weekly picks go in the next nightly cleanup" once a season is due.
3. Admin > Privacy & retention: check the number of prior seasons, tick the box, save. The table on that page shows what will go.
4. Run `sudo -u www-data php bin/retention.php` (a dry run) to see it, then let the nightly timer do it, or run `--apply` yourself.

Trimming removes only the pick rows. Final leaderboards, standings, teams, weeks and games stay. It cannot be undone except from a backup.

## What the throttle does (and does not)
| Event | Limit | Window |
|---|---|---|
| Wrong password for one email from one address | 6 | 15 min |
| Wrong passwords from one address, any email | 30 | 15 min |
| Wrong passwords for one email from anywhere | 40 | 1 hour |
| Password-reset requests per email | 3 | 1 hour |
| Password-reset requests per address | 10 | 1 hour |
| Sign-up attempts per address | 12 | 1 hour |
| Wrong "current password" on My account | 8 | 15 min |

- Over a limit, sign-in says to wait and does not even try the password. A reset request over its limit gets the **same answer as always** but sends nothing, so it cannot be used to find out which emails have accounts.
- Counters are stored as hashes, so no email or address sits in the table. They are swept after a day.
- "Which address?" behind Cloudflare comes from the `CF-Connecting-IP` header, believed only when the connection itself comes from Cloudflare, this machine or your local network. A request from the server itself with no such header (the health check, the test suite) is not throttled. If you ever put a different proxy in front, add its address range under `'app' => ['trusted_proxies' => ['x.x.x.x/nn']]` in `config/config.php`. Cloudflare's own ranges are built in (copied from cloudflare.com/ips on 2026-12-19; they change rarely).
- If the `rate_limits` table is missing or the database hiccups, the throttle steps aside and writes a line to the PHP error log. It never locks everyone out.

## Things to know
- The privacy notice is a plain description of what the site really does. It is **not legal advice**. It says backups are kept "for a limited time" without a number: check that your offsite copies are pruned the way you expect (ops/README.md, step 4) and put the real figure in if you want one. Have a lawyer or privacy adviser read it before a Canadian club goes live, then record the date under Privacy & retention.
- It also promises that expired links are removed after about a month. That is true only while the nightly timer is running.
- Deleting an account is permanent. The person's saved results keep their rank and numbers, so nobody else's position moves.
- An admin who tries to delete their own account is told to hand their role over first, so a league is never left with nobody in charge.
- The audit log is append-only apart from one exception: when an account is deleted, the person's name is removed from log entries about them (decision 54).

## Rollback
Put the Phase 5 code back. Leave the table and column in place; they do no harm. If trimming has already removed picks from a season, those picks come back only from a backup; the saved results are unaffected.


## Load test and statistics
`docs/LOADTEST.md` has the 3000-member load test and what it found. One habit comes out of it: after restoring a database (a staging refresh, a restore drill, real recovery), run `sudo -u www-data php bin/retention.php --apply` or `ANALYZE TABLE` once. The nightly retention job does this too.
