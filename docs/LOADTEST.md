# Load test

The scoping doc's scale: 30 leagues, 3,000 members, 20 weeks of picks, about 480,000 picks. The test seeds that much data, then signs members in, and has them view and save picks and look at leaderboards and results, many at once.

## Running it
Only ever on a test or staging database. The seeder refuses any database name without "staging" or "test" in it.

Everything at once, on a development machine (builds a throwaway database, runs every suite, then the load test):
```
LOAD_USERS=3000 LOAD_LEAGUES=30 LOAD_WEEKS=20 ./tests/run.sh
```
On staging, from the staging app folder (this adds a "Load Test Club" with 30 leagues; it does not touch real members):
```
php tests/seed_loadtest.php 3000 30 20
python3 tests/load.py --base https://staging.thehogline.com --users 500 --concurrency 40
```
Staging is behind Basic auth: use `--base` with the address your tool can reach, or run the test from the server itself against `http://127.0.0.1` with a Host header setup you already use. Remove the load-test club afterwards, or refresh staging from a backup. The test passes if there are no errors and every request type has a p95 under 2 seconds.

## What it found
- A leaderboard page view first took about 2 s once the database was big. The "who is listed" lookup was written as one query with a UNION inside `IN (...)`, which MariaDB runs once per user. It is now two plain lookups and one fetch by id.
- Right after a bulk load (or a restore), MariaDB's table statistics are half-updated and it can pick a plan that reads every pick on the platform (1.3 s per call instead of 15 ms). The picks queries now name their join order (weeks, then games, then picks), so they no longer depend on the statistics, and the seeder and the nightly retention job run `ANALYZE TABLE`.
- Cost per page now depends on the size of one league and its weeks, not on the size of the platform.

## Numbers (3000 members, 480,000 picks, straight after seeding)
Measured in a 2-core sandbox with PHP's built-in server (8 workers) and the database on the same machine, 40 members at a time:

| Request | p50 | p95 | max |
|---|---|---|---|
| Sign-in page | 0.37 s | 0.74 s | 1.17 s |
| Sign in | 0.54 s | 0.90 s | 1.41 s |
| Picks page | 0.40 s | 0.77 s | 1.27 s |
| Save picks | 0.40 s | 0.77 s | 1.23 s |
| Leaderboard | 0.73 s | 1.14 s | 1.63 s |
| Results | 0.38 s | 0.78 s | 1.35 s |

3,000 members, no errors, 227 s for the whole run. That is far heavier than real use: all 3,000 members hit the site in a few minutes, where real members spread out over days. Treat the numbers as indicative: a sandbox is not your server, and Apache is not PHP's built-in server. Run it on staging for numbers that mean something for your machine.

## After a restore
Run `sudo -u www-data php bin/retention.php --apply` (or `ANALYZE TABLE picks, games, weeks, seasons, users, league_members`) once. See ops/MONITORING.md.
