# Phase 5: branding and themes

**What changes for members:** a club can have its own logo in the header and its own colour. Clubs can also choose a holiday theme, and (if the club allows it) so can each league. A club without any of these looks exactly as before.

## How the look is chosen
1. The league's own theme, only if its club allows league themes.
2. The club's theme.
3. The club's brand colour (a palette on the Classic base).
4. The platform default theme (today: whatever Site theme was set to).

The **logo** is separate: it replaces the stone icon in the header whichever of the above applies, sitting directly on the header colour (right for transparent PNGs). If a dark logo is hard to read, tick **Put the logo on a white background** on the Branding page. The platform name, Curl Pick, stays in the footer.

## For admins
- **Admin > Logo & brand colour** (club admins and platform admins). Logo: PNG, JPEG or WebP, up to 1 MB, at least 32 pixels; transparent PNGs work best; SVG is not accepted. Every upload is re-encoded by the server. Colour: pick one colour with a live preview. If white header text on it would be hard to read (under 4.5:1), the colour is darkened automatically and the preview and saved value show the darkened colour.
- **Admin > Themes** (every admin):
  - *This league* (league admins, only after the club allows it): choose a theme or "Use the club look".
  - *The club* (club admins): choose a theme, or none; and tick **Let league admins in this club choose their own theme**.
  - *Platform default* and *Themes clubs and leagues may choose* (platform admin only). A theme taken off the list stops applying to clubs and leagues that picked it; they fall back to the next level.
  - **Preview** works for anyone who may choose a theme for the league they are administering; only you see it.
- Logo, colour, theme and permission changes are all in the audit log.
- Deleting a club deletes its logo file.

## Install: staging first, then live (any time; nothing here touches picks or deadlines)
There is **no database migration**. The only server step is a folder the web server can write logos into, and a check that PHP has its image library.

1. Backup (live): `ops/backup.sh`. For staging, refresh from live first as before.
2. Unzip over staging: `cd /var/www/html/thehogline/curl-pick-staging && unzip -o ~/phase5.zip`
3. Make the logo folder writable by the web server:
   ```
   sudo chgrp -R www-data storage && sudo chmod -R 2775 storage
   ```
4. Check PHP has the image library (GD). Apache's PHP is the one that matters:
   ```
   php -m | grep -i '^gd$'
   ```
   If it prints nothing: `sudo apt install php-gd` then `sudo systemctl restart apache2`. (The Branding page also warns if GD is missing.)
5. Tests: `TEST_MYSQL="sudo mariadb" ./tests/run.sh` (expect 41 / 66 / 91 / 90 / 63 / 15 / 77 / 50).
6. Smoke test on staging: Admin > Logo & brand colour (upload a logo, try a very light colour such as #ffee00 and watch it darken), Admin > Themes (club theme, allow league themes, preview), then look at the picks page as a member.
7. Live: the same with `/var/www/html/thehogline/curl-pick`.

## Rollback
Put the Phase 4 code back. Saved logos, colours and themes sit harmlessly in the settings table. Note that the old code reads only the platform theme, so the platform default theme applies to everyone again.

## Things to know
- The St. Paul club has no theme or colour yet, so it keeps using the platform default (currently the Christmas theme) until you choose otherwise. Choosing a club theme or colour for St. Paul **replaces** the platform default for that club.
- Logos are served by `logo.php` and may be cached by Cloudflare for a day. A replaced logo gets a new URL, so it shows up immediately.
