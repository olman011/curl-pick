# Staging site runbook

Staging is a second, complete copy of the app on its own database, behind a password, that never sends email. You rehearse every migration there first. It is rebuilt from a real backup, which doubles as the restore drill.

## One-time setup (about 20 minutes)
1. **Code.** `git clone https://github.com/olman011/curl-pick.git /var/www/html/thehogline/curl-pick-staging` (as `ole`, no sudo), then `sudo chgrp -R www-data` on it like the live folder.
2. **Database + user** (replace the password; keep it different from live):
   ```
   sudo mysql -e "CREATE DATABASE hogline_staging CHARACTER SET utf8mb4;
     CREATE USER 'hogline_staging'@'localhost' IDENTIFIED BY 'PICK-A-LONG-PASSWORD';
     GRANT ALL ON hogline_staging.* TO 'hogline_staging'@'localhost';
     GRANT ALL ON hogline_drill.*   TO 'hogline_staging'@'localhost';"
   ```
3. **Config.** `cp config/config.example.php config/config.php` and set the db name/user/password above and `base_url` to `https://staging.thehogline.com`. **Leave the mail settings empty** so staging cannot email real members.
4. **Apache.** Create the password file, then install the vhost:
   ```
   sudo htpasswd -c /etc/apache2/hogline-staging.htpasswd ole
   sudo cp ops/staging-apache.conf /etc/apache2/sites-available/curlpick-staging.conf
   sudo a2enmod headers && sudo a2ensite curlpick-staging
   sudo apache2ctl configtest && sudo systemctl reload apache2
   ```
5. **Cloudflare.** Add `staging` as a DNS record the same way `pick` is set up. In Cloudflare, add a Cache Rule "bypass cache" for `staging.thehogline.com/*`.

## Refreshing staging from a real backup (also the restore drill)
```
cd /var/www/html/thehogline/curl-pick
ops/restore.sh "$(ls -t /var/backups/hogline/hogline-*.sql.* | grep -v sha256 | head -1)" \
    hogline_staging /var/www/html/thehogline/curl-pick-staging/config/config.php
```
Then sign in to staging with your normal admin login and click through the picks page, leaderboard and admin pages. That is the acceptance test for Phase 0: **staging shows last night's real data.**

## Rules
- Never point staging at the live database. `restore.sh` refuses to overwrite the live database by name.
- Staging holds real member emails. Keep the password on, keep it unindexed, and don't share the URL.
- Test every migration on staging first, then run the same file on live right after a manual `ops/backup.sh`.
