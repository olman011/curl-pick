# Bringing a new club onto Curl Pick

The in-app **Admin > Onboarding checklist** shows what is done and what is left for a club, read from the live data. This page is the human side: the steps around it, in order. About an hour of your time for the first club, most of it waiting for the club's admin to reply.

## Once, before the first outside club
- [ ] **Phase 6 is live** and the nightly retention and health timers are running (`systemctl list-timers | grep hogline`).
- [ ] **An outside uptime monitor** is watching `https://pick.thehogline.com/health.php`, and it emails or texts you.
- [ ] **Backups are fresh:** `ops/check-backup.sh` prints OK, and the last restore drill was in the past month (`ops/restore-drill.sh`).
- [ ] **Privacy contact** is set (Admin > Privacy & retention) and goes to a mailbox you read.
- [ ] **Password-reset email works** (Admin > System check says Email is configured; try "Forgot your password" on your own account).
- [ ] **Read the privacy notice** (`/privacy.php`) as a stranger would. Does it match what you will tell the club?
- [ ] **Throttle sees real visitors:** Admin > System check, "Visitor address", says *read from the Cloudflare header*.
- [ ] Every finished season of St. Paul is **closed** (so its final results are saved) before you ever switch trimming on.

## For a club in the United States
1. **Create the club** (Admin > Clubs & leagues). Name, short web name, time zone, 12- or 24-hour clock, and a league cap (the default is 10).
2. **Invite the club admin by email.** You are shown a one-time link once, and it is emailed if mail is set up. It works for 7 days. If they do not claim it in time, send another.
3. **Let the club admin do the rest.** They create their league(s), appoint league admins, set the logo and colour, build the first season (teams, then schedule or CSV import) and create invite links or QR codes.
4. **Open the Onboarding checklist** for the club and go through it together. Nothing red should remain. "Optional" items (a separate league admin, a logo) are their choice.
5. **Dry run before real play:** the club admin makes a test invite for themselves, joins, makes picks, and checks the results page after you or they enter a score.
6. **Tell the club** what is kept and for how long (the privacy notice says), who can see members' emails (league admins of their own leagues, every view logged), and how to leave (My account > Delete my account).

## For a club in Canada
Everything above, plus:
- [ ] **A privacy review is done and recorded.** Have a lawyer or privacy adviser read the notice and the way the site handles data, including Quebec's rules if any member is there. Then enter the date in Admin > Privacy & retention. Until you do, the club's checklist says **do not go live**.
- [ ] A named **privacy contact** exists (Quebec expects one).
- [ ] The club knows the data is stored in the United States. Do not promise Canadian data residency.
- [ ] English only. If a club needs French, that is a separate piece of work.
- [ ] Set the league time zone correctly (America/Toronto, America/Winnipeg, America/Regina has no daylight saving time, America/Vancouver, America/Halifax, America/St_Johns is UTC-3:30) and check one deadline displays as the club expects.
- [ ] Canadian Thanksgiving is in October: a club theme can be chosen per club (Admin > Themes).

## After go-live
- [ ] Watch the first deadline night: Admin > System check, and your monitor.
- [ ] After the first season: the club admin **closes it** (Admin > Seasons), downloads the picks CSV if they want it, and trimming takes over from there (Admin > Privacy & retention).
- [ ] Monthly: restore drill, and `ops/check-health.sh` notes about waiting security updates and reboots.
- [ ] If you pass about ten clubs, or a club asks for uptime commitments, or the home connection becomes a problem: time to move to a rented server (scoping document, section 11).
