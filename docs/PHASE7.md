# Phase 7: a public home page and a demo league

Two additions for clubs that are only looking: a **home page** anyone can read, and a **demo league** they can try with no account.

## What changes

**For visitors who are not signed in**
- The front door (`/`) is now a short home page: what Curl Pick is, how a week works, what a club gets, a **Try the demo** button (once you switch the demo on) and an **Interested for your club?** form. Members still go straight to their picks. Opening `/index.php` directly while signed out still goes to the sign-in page, as before.
- **Try the demo** (`/demo.php`): a button makes a temporary guest account in a separate **Demo Curling Club** with a pretend **Demo League**: twelve made-up players, eight made-up teams, six finished weeks and one open week. The guest picks the open week and can look at Results and Leaders. Their earlier weeks are filled in at random, so the leaderboard has something to show. Guests see themselves and the made-up players, never each other.
- Everything a guest does is deleted after 24 hours. A yellow bar on every page says it is a demo and offers "Leave the demo" and "Want this for your club?".

**For you (platform admin)**
- **Admin > Public site**: the email address the contact form writes to (empty = the first platform admin), the switch that offers the demo, a button to clear and rebuild the demo, and the messages people sent (also kept if email is down; deleted after 90 days).
- The nightly retention job also removes expired guest accounts, keeps the demo's open week current (finishes the old one with made-up scores and opens the next), and removes messages older than 90 days.

## What a guest cannot do
They belong to the Demo League only, and have no admin role. They cannot open My account, download data, use an invitation link or sign-up page, or any admin page, cannot switch into another league, and cannot pick in one. Other guests never appear on their leaderboards. The made-up accounts and guest accounts have an unusable password, so nobody can sign in to them. A guest session is limited to 8 new guest accounts per address per hour, and 300 guests at once (the demo says it is busy beyond that).

## Install: staging first, then live in a quiet window

The migration is additive (two columns and one small table); the Phase 6 code ignores them, so going back is always possible.

1. **Backup (live only):** `ops/backup.sh`
2. **Copy the files:** `cd /var/www/html/thehogline/curl-pick-staging && unzip -o ~/phase7.zip`
3. **Migrate:**
   ```
   php bin/migrate_phase7.php            # dry run
   php bin/migrate_phase7.php --apply
   php bin/migrate_phase7.php --status
   ```
4. **Tests (staging only):** `TEST_MYSQL="sudo mariadb" ./tests/run.sh 2>&1 | grep -E "passed|FAIL"`. Expect 41 / 66 / 91 / 90 / 63 / 15 / 77 / 32 / 145 / 136 / 15 / 90.
5. **Look at it:**
   - Open the site's front page in a private window: the home page shows, with no demo button yet.
   - Sign in as platform admin, open **Admin > Public site**, enter the inbox address, tick the demo box, Save.
   - In a private window press **Try the demo**, pick a few games, open Results and Leaders, then **Leave the demo**.
   - Send a test message through the form and check it appears under Admin > Public site (and in your inbox on live; staging has no mail on purpose).
6. **Live:** repeat steps 1 to 3 and 5 on `/var/www/html/thehogline/curl-pick`. No new timer is needed; the existing nightly retention job does the upkeep.
7. **Commit:** `git status`, then `git add -A && git commit -m "Phase 7: public home page and demo league" && git push` (never add `config/config.php`).

## Notes
- The demo is **off** until you tick the box. Unticking it hides the button but leaves the data; **Clear and rebuild** wipes it.
- The staging site is behind Basic auth, so the public pages can only be tried there by someone who has that password. They are fully public on live.
- The privacy notice now mentions the contact form and the demo guests (updated 2026-12-20). It is still not legal advice.
- Everything works without the migration, with the form and demo simply absent (the home page says "Contact details will be added here soon").
- Tests: `tests/phase7.py` (136 checks) and the Phase 7 part of `tests/migration_test.py` (now 90).

- The home page, the demo start page and every page a demo guest sees always use the Classic theme, whatever seasonal theme the platform has chosen (the sign-in page and real clubs still follow the platform and club themes).

- The onboarding checklist now has an "Open ..." button on every item that still needs doing, going to the page where it is done (for a league, it first switches your admin view to that league). Buttons only appear for people allowed to use that page.

- **Quick start guide** (Admin > Quick start guide, `/admin/guide.php`): a step-by-step page for club admins and league admins, with a button to the page for each step. Club admins and the platform admin see both sections; league admins see the league section. It is linked from the Admin home and the Onboarding checklist. The guide describes the screens as they are today, so when a screen changes, update the guide too. A test checks that the guide names the expected buttons and headings and that every page it links to opens; it cannot tell you that the real screens still have those buttons.
