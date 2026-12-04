# Phase 0 install guide (do these in order)

Nothing here touches app code. About an hour, most of it waiting on DNS and the first backup.
Everything runs as `ole`; `sudo` is only for the system files marked below.

## 0. Add the files
Copy the `ops/`, `tests/` and `docs/` folders into the repo (`/var/www/html/thehogline/curl-pick/`), then:
```
cd /var/www/html/thehogline/curl-pick
chmod +x ops/*.sh tests/run.sh
git add ops tests docs && git commit -m "Phase 0: backups, tests, staging runbook, decision log" && git push
```
These folders sit beside `public/`, not inside it, so the web server never serves them.

## 1. Settings file (holds no passwords: the DB password is read from `config/config.php`)
```
sudo mkdir -p /etc/hogline /var/backups/hogline
sudo chown ole:ole /var/backups/hogline && sudo chmod 700 /var/backups/hogline
sudo cp ops/ops.env.example /etc/hogline/ops.env && sudo chown root:ole /etc/hogline/ops.env && sudo chmod 640 /etc/hogline/ops.env
sudo nano /etc/hogline/ops.env
```
Check `APP_DIR`. Leave `GPG_RECIPIENT` and `OFFSITE_CMD` empty for now.

## 2. First backup
```
sudo apt install -y mariadb-client gnupg      # if mysqldump is missing
ops/backup.sh && ls -la /var/backups/hogline && ops/check-backup.sh
```
## 3. Encryption (before anything leaves the machine)
```
gpg --quick-gen-key "hogline-backups" default default never     # blank passphrase is fine for the server key
gpg --armor --export-secret-keys hogline-backups > /tmp/hogline-backup-key.asc
```
**Store that key file in your password manager (or on a USB stick), then delete it from /tmp.** If the PC dies, the encrypted backups are unreadable without it. Then set `GPG_RECIPIENT=hogline-backups` in ops.env and rerun step 2.

## 4. Offsite copy (your FTP share)
Put the FTP password in a locked file only you and root can read. Type it yourself; it never goes in git or ops.env:
```
sudo install -m 600 -o ole -g ole /dev/null /etc/hogline/ftp.netrc
nano /etc/hogline/ftp.netrc
```
with one line: `machine 192.168.0.1 login olman011 password YOUR-PASSWORD`. Then add to `/etc/hogline/ops.env`:
```
OFFSITE_CMD='/var/www/html/thehogline/curl-pick/ops/offsite-ftp.sh'
FTP_URL='ftp://192.168.0.1:21/G/CurlPick/'
FTP_NETRC=/etc/hogline/ftp.netrc
```
Run `ops/backup.sh` and confirm the files appear in `G/CurlPick`. The uploader checks each file's size after sending and remembers what it has sent.
Notes: plain FTP sends the password unencrypted, which is acceptable on your home network but not over the internet. Set `GPG_RECIPIENT` (step 3) so the dumps on the share are unreadable even to someone who finds them. The share is tidied automatically after each successful upload: nightly backups are kept 30 days and Sunday backups 26 weeks (change `REMOTE_KEEP_DAILY` / `REMOTE_KEEP_WEEKLY` in ops.env), and it never prunes below 3 backups or after a failed upload. Preview what it would delete with `PRUNE_DRY=1 ops/prune-ftp.sh`. Also, if the router and the web server are the same box or on the same power, the share isn't truly "off-site"; consider a monthly copy to a USB drive or cloud bucket too.

## 5. Nightly schedule
```
sudo cp ops/hogline-backup.service ops/hogline-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now hogline-backup.timer
systemctl list-timers | grep hogline
sudo cp ops/logrotate-hogline /etc/logrotate.d/hogline
```
(Edit the paths in `hogline-backup.service` if your folder differs.)

## 6. Restore drill (the real acceptance test)
```
ops/restore-drill.sh                 # loads the newest backup into a scratch DB and compares every table
```
Needs the staging DB user from `docs/STAGING.md` step 2 (or a MySQL user with rights on `hogline_drill`). Then build the staging site and refresh it from a backup per `docs/STAGING.md`. **Repeat the drill every quarter and after any big change**; a backup you have never restored is a hope, not a backup.

## 7. Tests (one command)
```
TEST_MYSQL="sudo mysql" ./tests/run.sh                      # ~10 seconds
LOAD_USERS=150 TEST_MYSQL="sudo mysql" ./tests/run.sh       # same, plus the lock-time rush simulation
```
It copies the app to a temp folder with a throwaway database, so it never touches live data. To also load-test the real staging stack, temporarily turn off its basic-auth password, run `php tests/seed_loadtest.php 100` in the staging folder, then `python3 tests/load.py --base https://staging.thehogline.com --users 100`, and turn the password back on. The script refuses to target the live site. Pass criteria: no errors and 95% of requests under 2 seconds.

## 8. Cache check
```
ops/check-cache.sh https://pick.thehogline.com
```
Expect "PASSED". Pages should say `no-store`; stylesheets and images may be cached.

## 9. Keep-it-running checklist (the real risk is one home PC)
- [ ] **UPS** (about $60-100) so a power blip doesn't corrupt the database or drop the site mid-lock-time.
- [ ] **Disk health:** `sudo apt install smartmontools`, then `sudo smartctl -H /dev/sda` (your drive name) monthly; enable the `smartd` service for emails.
- [ ] **Uptime monitor:** free UptimeRobot check on `https://pick.thehogline.com/login.php`, alerting your phone.
- [ ] **Backup staleness alert:** the systemd service runs `check-backup.sh` after each backup; if it fails, `systemctl --failed` shows it. Add an uptime-style ping or mail later.
- [ ] **Auto-restart:** `sudo systemctl enable apache2 mariadb` so the site returns after a reboot.
- [ ] **Auto security updates:** `sudo apt install unattended-upgrades`.
- [ ] **Cloudflare cache rule:** bypass cache for `*.php` paths if the cache check ever fails.

## Optional app fix (separate from Phase 0)
`docs/leaderboard-warning-fix.patch` removes a PHP warning on the leaderboard when no week is fully scored yet (the tests found it). Apply with `patch -p0 public/leaderboard.php < docs/leaderboard-warning-fix.patch`, or ask me to push it.
