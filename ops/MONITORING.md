# Monitoring (installed with Phase 6)

Two layers, because they catch different failures.

**1. A check on this machine, every 5 minutes** (`ops/check-health.sh`). It asks Apache for `health.php` the way the public would, checks that no disk is more than 85% full, and that last night's backup is fresh. If something is wrong it emails you once (through the site's own mail settings), repeats every 6 hours while it lasts, and emails again when it recovers. It also *notes* (without alerting) when security updates or a reboot are waiting.
```
sudo nano /etc/hogline/ops.env         # set ALERT_EMAIL=you@example.com (see Settings below)
sudo cp ops/hogline-health.service ops/hogline-health.timer /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now hogline-health.timer
ops/check-health.sh                   # should print OK
systemctl list-timers | grep hogline  # health, backup and retention should all be listed
```
Edit the paths in the `.service` file if your folder differs. A failing run shows up in `systemctl --failed` and `journalctl -u hogline-health`.

**2. A check from outside**, because a script on a machine that is off, or on a connection that is down, cannot tell you so. Pick one:
- An uptime monitor (UptimeRobot, Better Stack, Freshping...): add an HTTPS check on `https://pick.thehogline.com/health.php`, every 5 minutes, alert by email and phone. It must see `{"status":"ok"}` and a 200.
- Or a "dead man's switch" (healthchecks.io): create a check, copy its ping URL into `HEALTHCHECK_PING_URL` in `ops.env`. The health script pings it on every good run, and the service alerts you when the pings stop (power cut, internet down, machine off) or when the script reports a failure.
Do both if you like.

**What `health.php` tells the world:** only `ok` or `down`. No version numbers, no counts, no cookie.

## Routine updates (about 10 minutes a month)
- `sudo apt update && sudo apt upgrade`, then reboot if `/var/run/reboot-required` exists (the health script mentions it). Turn on automatic security updates once: `sudo apt install unattended-upgrades && sudo dpkg-reconfigure -plow unattended-upgrades`.
- After PHP or MariaDB are upgraded: open Admin > System check, run `ops/check-health.sh`, and make sure the nightly backup still works (`ops/backup.sh`). The Ubuntu upgrade earlier changed `mysqldump` to `mariadb-dump`; this is the kind of thing a monthly look catches.
- Cloudflare publishes its address ranges at https://www.cloudflare.com/ips/. They change rarely (the page listed its last change as September 2023 when I looked on 2026-12-19). The site has them built in so it can tell who is really visiting; if Admin > System check ever says requests come from Cloudflare without a visitor address, compare the list with `RL_CLOUDFLARE_RANGES` in `src/ratelimit.php`.
- Monthly restore drill: `ops/restore-drill.sh`.

## Log rotation
`ops/logrotate-hogline` rotates the backup logs. Apache and the systemd journal rotate themselves. The retention and health jobs write to the journal (`journalctl -u hogline-retention`).


## Settings
The optional lines (ALERT_EMAIL, HEALTHCHECK_PING_URL, DISK_MAX, HEALTH_LOCAL_URL) are at the bottom of `ops/ops.env.example`. Copy the ones you want into `/etc/hogline/ops.env`.

## After restoring a database
A restore loads thousands of rows in one go, and for a while afterwards MariaDB's table statistics are half-updated. Most pages are fine, but in that state it can choose a poor plan for the leaderboard (measured: 1.3 s per view at 480,000 picks, against 15 ms normally; see `docs/LOADTEST.md`). The pages now pin their join order, and the nightly job refreshes the statistics, but after **any** restore (staging refresh, restore drill, real recovery) run this once so you never see it:
```
sudo -u www-data php bin/retention.php --apply        # refreshes statistics (and sweeps expired links; trimming stays off unless you enabled it)
```
or directly: `sudo mariadb picks -e "ANALYZE TABLE picks, games, weeks, seasons, users, league_members"` (use your database name).
