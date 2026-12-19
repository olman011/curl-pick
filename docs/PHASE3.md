# Phase 3: roles, delegation, scoped dashboards, email visibility and the audit log

**What changes for you:** the Admin area now follows roles instead of one "admin" switch. You become the **platform admin** and a **club admin** of St. Paul Curling Club. The other St. Paul admins become **Metro League admins**. Players see no difference.

## The three roles
A role covers its own node and everything below it: platform > club > league.

| | Platform | Club | League |
|---|---|---|---|
| Create/disable clubs, set the league limit, appoint club admins | yes | | |
| Site-wide theme (until Phase 5) | yes | | |
| Create/archive leagues, appoint league admins, club clock style | yes | yes | |
| Seasons, teams, schedule, scores, imports, invites, members, reset links, see member emails, audit log for the scope | yes | yes | yes |

- **Delegation:** you can grant only at or below your own scope. League admins appoint nobody. A club admin appoints league admins by picking a member of the club. Anyone with scope over a node can remove roles on it. You cannot remove your own role, and the last platform admin cannot be removed.
- **Acting league:** an admin who does not play in a league still administers the leagues their role covers. The header switcher in admin pages ("Administering") picks which one. It is separate from the league you play in.
- **Accounts:** you cannot reset, remove, disable or delete someone who holds a role above yours, or yourself.
- **Emails:** shown only for members of leagues you cover. Every view of the member list and every CSV export is recorded, including by platform admins.
- **Audit log** (Admin > Audit log): role changes, club/league creation and archiving, member removal, reset links, email views/exports, theme and settings changes. Platform admins see everything (with IP addresses); club roles see their club; league roles see their league.

## Install order: staging first, then live (quiet window, no game in 24 hours)
The migration is a separate script that does not use the app code. Both steps are dry runs unless you add `--apply`. Run each command on its own.

1. Backup (live only, before touching it): `ops/backup.sh`. For staging, refresh it from live as in Phase 2.
2. Unpack into a scratch folder:
   ```
   rm -rf /tmp/phase3 && unzip -q ~/phase3.zip -d /tmp/phase3
   ```
3. Step 1, tables (the old code keeps working). Use the staging config first:
   ```
   sudo -u www-data php /tmp/phase3/bin/migrate_phase3_roles.php --schema --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
   ```
   sudo -u www-data php /tmp/phase3/bin/migrate_phase3_roles.php --schema --apply --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
4. Step 2, roles (dry run shows who gets what; replace the email with YOUR login email):
   ```
   sudo -u www-data php /tmp/phase3/bin/migrate_phase3_roles.php --platform-admin=YOU@EXAMPLE.COM --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
   ```
   sudo -u www-data php /tmp/phase3/bin/migrate_phase3_roles.php --platform-admin=YOU@EXAMPLE.COM --apply --config=/var/www/html/thehogline/curl-pick-staging/config/config.php
   ```
5. Copy the code over staging: `cd /var/www/html/thehogline/curl-pick-staging && unzip -o ~/phase3.zip`
6. Run the tests on staging: `TEST_MYSQL="sudo mariadb" ./tests/run.sh` (expect 41 / 66 / 91 / 90 / 44 passed).
7. Smoke test on staging: sign in, open Admin, Admins & roles, Audit log, Users (emails), Clubs & leagues; sign in as another old admin and confirm they only see Metro League.
8. Live: the same, with `/var/www/html/thehogline/curl-pick` and its config; re-run step 2 after the unzip.

## Rollback
Put the previous code back. `users.is_admin` is kept in step with the roles (a role granted here sets it; removing the last role clears it), so the old code sees the right admins. The new tables are harmless to leave in place.

## Things to know
- Admins who belong to no league are listed by the migration and get no role; grant one from Admin > Admins & roles.
- The first admin of a brand-new club is appointed by the email of an existing account (inviting a brand-new club admin by email is Phase 4).
- The site theme (currently Christmas) can now be changed only by a platform admin.
