# Curl Pick decision log

One entry per decision. Add new ones at the bottom; never rewrite an old one. If a decision is reversed, add a new entry that says so and points back.
Source for entries 1-12: the Multi-Club Platform Scoping Document, section 2, approved November 2026.

| # | Decision | What it means for the build | Status |
|---|----------|-----------------------------|--------|
| 1 | One account across all clubs | users stays global (one email, one account). Where someone plays is stored as league memberships. Admins only ever see the slice of users inside their scope. | Approved |
| 2 | Every league belongs to a club; today’s league, the Metro League, moves under St. Paul Curling Club | There are no club-less leagues. The migration creates the club and attaches the Metro League, its seasons, and its members to it. | Approved |
| 3 | Admin email access follows the leagues an admin administers; club admins see every league in their club, and you see all | Email addresses appear only in member lists inside the admin’s scope, and each view or export is logged (Section 5). | Approved |
| 4 | Admins may use holiday themes, and league admins too when their club allows it | Theme choice moves from one site-wide setting to club and league level, and coexists with club branding (Section 9). | Approved |
| 5 | Prepare for clubs in other time zones, including Canada, but do not launch in Canada yet | Each league gets its own time zone. Times are stored in UTC and shown in league-local time (Section 8). A Canadian go-live waits for the privacy items in Phase 6. | Approved |
| 6 | Three admin levels: platform, club, league. No group admins | A league admin can administer several leagues, as appointed by the club admin. League groups are dropped from the design. | Approved |
| 7 | The platform is named Curl Pick; your company is The Hogline | The site name changes to Curl Pick. The existing league is named the Metro League. | Approved |
| 8 | One invite adds a person to one league | Simpler invites and a simpler audit trail. Joining several leagues takes one invite each. | Approved |
| 9 | Past picks stay in historical standings; archived leagues do not count toward the cap | Each season’s final leaderboard is kept permanently. Detailed weekly picks are trimmed after a retention window (Section 7). | Approved |
| 10 | One domain for now; 12-hour times by default with a 24-hour option per club; English only | Clubs share one web address and a league switcher. Time format is a club setting. | Approved |
| 11 | Weekly pick detail is kept for the current season plus the one before it | A nightly job trims older pick rows after each season’s final leaderboard is saved. The window is a setting, starting at one prior season (Section 7). | Approved |
| 12 | The header shows the club logo and club name, the league appears in the switcher, and “Curl Pick” sits in the footer | Members see their own club first, and the platform name stays visible without competing with it (Section 9). | Approved |
| 13 | Phase 0 changes no app code; backups and tests live in `ops/` and `tests/` | Nothing in Phase 0 can break the live site. | Approved |
| 14 | Backups are dumped nightly at 03:15, kept 14 days (plus 8 weekly Sunday dumps) and copied off the machine; offsite copies are GPG-encrypted | Database dumps contain every member's email and password hash. | Proposed, confirm in setup |
| 15 | Phase 1 stores every instant in UTC; the app runs in two modes behind a `time_utc` setting until the data is migrated | The new code can be deployed first with no visible change; one script converts the data and flips the switch in a single transaction, and can roll back. | Approved |
| 16 | Daylight-saving rules for typed local times: a nonexistent time moves to the same wall time after the jump; a repeated time means the first occurrence; the admin is told in both cases | Deterministic and tested every year of the calendar (`tests/tz_test.php`). | Approved |
| 17 | Settings are saved per scope (platform, club, league) and looked up league, then club, then platform | Phase 1 adds the columns and lookup chain with only the platform scope in use; Phase 2 fills in the rest. | Approved |
| 18 | Phase 2 adds `clubs`, `leagues` and `league_members`; seasons and invites belong to a league; teams, weeks, games and picks are scoped through their season | A season, week, team or invite id from another league is "not found". The current league is held in the session but re-checked against real memberships on every request. | Approved |
| 19 | Membership status is `active` or `removed`; removing never deletes picks, and people who played a season stay in that season's results | Implements decision 9 for leavers. Rejoining by invite restores the same membership. | Approved |
| 20 | Time zone is stored on the league, the 12/24-hour clock on the club; the settings chain is league, club, platform | One club shares a clock style; each league can sit in its own zone (decisions 5 and 10). | Approved |
| 21 | Until Phase 3, an account marked admin runs the leagues it belongs to (`can_admin_league()`); account-wide actions (promote, disable, delete) are refused for anyone in more than one league | A league admin can never reach, or escalate someone into, another league. Phase 3 replaces the function with roles. | Approved |
| 22 | The Phase 2 migration is a separate self-contained script in three steps (schema, data, finish); the first two are compatible with the old code | The site keeps working while you prepare; rolling back is easy until "finish". | Approved |
| 23 | A club's league cap counts active leagues only; the default cap is 10 | Archived leagues free a place (decision 9). | Approved |
| 24 | Each league has its own active season; activating one never deactivates another league's | Needed for independent leagues. | Approved |
| 25 | Roles live in `admin_roles` (platform, club, league). A role covers its node and everything below it. One function, `can($user, $action, $scope)`, answers every permission question | Replaces `can_admin_league()`; a single place to read and test the Section 5 matrix. | Approved |
| 26 | Admin rights no longer depend on playing in a league. Admin pages work on an "acting league" chosen from the leagues your roles cover, kept separate from the league you play in and re-checked on every request | A club admin who does not play can still administer. | Approved |
| 27 | Delegation: grant only at or below your own scope; platform appoints club admins; a club admin appoints league admins by choosing a member of the club (no free-text email); league admins appoint nobody; anyone covering a node can revoke on it; no self-revoke; the last platform admin cannot be removed | Matches the scoping document and avoids probing for accounts elsewhere. | Approved |
| 28 | Account actions (reset link, remove, disable, delete) are refused against anyone holding a role your roles do not cover, and against yourself | Stops a league admin acting on a club or platform admin. | Approved |
| 29 | Emails are visible only for members of leagues in the admin's scope. Every member-list view and every CSV export is written to the audit log (platform admins too) | Section 5 email visibility rule. | Approved |
| 30 | `audit_log` is append-only. Entries fail open (an error in logging never blocks the action; it goes to the PHP error log). Platform admins see all, club roles see their club and its leagues, league roles see their league; IP addresses show only to platform admins; email addresses are never written into the log | Privacy and accountability. | Approved |
| 31 | `users.is_admin` stays as a mirror of "holds any role" for one release, so rolling back the code needs no data change | Rollback aid from the scoping document. | Approved |
| 32 | The site-wide theme is platform-admin only until Phase 5 brings per-club and per-league themes. Clock style (per club) needs a club role | A theme change affects everyone. | Approved |
| 33 | Migration (`bin/migrate_phase3_roles.php`): `--platform-admin=EMAIL` becomes platform admin and club admin of every club; other admins become league admins of the leagues they belong to; admins in no league are reported, not guessed | Section 13 of the scoping document. Safe to re-run. | Approved |

## How to add an entry
Date, what was decided, why, and what it changes. Two or three lines is plenty.
