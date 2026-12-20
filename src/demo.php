<?php
declare(strict_types=1);

/*
 * The demo league (Phase 7).
 *
 * A visitor with no account presses "Try the demo" and gets a throwaway GUEST account in a separate Demo Club: a
 * pretend league with made-up members, a few finished weeks and one open week. They can pick, look at results and
 * see where they rank. Nothing about it is real, and nothing in it can reach a real club:
 *
 *   - guests belong to the Demo Club's league only, so every league-scoped page shows only that league;
 *   - guests hold no admin role, so no admin page opens for them;
 *   - guests cannot reach profile, data export, invitation or sign-up pages (demo_block_guest);
 *   - other guests never appear on a guest's leaderboard (demo_visibility_sql);
 *   - guest accounts are deleted 24 hours after they were made (demo_sweep), taking their picks with them.
 *
 * The demo stays alive on its own: the open week is finished off and a new one opened whenever its deadline is
 * close (demo_maintain), lazily when a guest arrives and nightly from the retention job.
 *
 * Everything here tolerates the Phase 7 migration not having been run yet: the demo simply reports "not ready".
 */

const DEMO_CLUB_SLUG = 'demo-club';
const DEMO_GUEST_HOURS = 24;
const DEMO_MAX_GUESTS = 300;            // live guest accounts at once; beyond this the demo says it is busy
const DEMO_GUESTS_PER_IP = 8;           // guest accounts one address may start per hour
const DEMO_WEEKS_KEPT = 7;              // finished weeks plus the open one
const DEMO_OPEN_AHEAD_DAYS = 3;         // a newly opened week locks this far ahead
const DEMO_ROLL_WITHIN_HOURS = 12;      // an open week this close to locking is finished and a new one opened
const DEMO_TEAMS = ['Granite Hogs', 'Broom Brigade', 'Hammer Time', 'House Rules', 'Button Pushers', 'Stone Cold', 'Sweep Dreams', 'Skip Happens'];
const DEMO_MEMBERS = ['Alex Rivera', 'Sam Okafor', 'Jordan Lindqvist', 'Casey Tran', 'Morgan Ellis', 'Riley Nakamura', 'Taylor Brandt',
                      'Jamie Castillo', 'Avery Holm', 'Quinn Abara', 'Drew Petrov', 'Robin Sato'];

function demo_schema_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        $ready = column_present('users', 'demo_kind') && column_present('clubs', 'is_demo');
    }
    return $ready;
}

/** Switched on by the platform admin (Admin > Public site). Off until then, even once the migration has run. */
function demo_enabled(): bool
{
    return demo_schema_ready() && platform_setting('demo_enabled', '0') === '1';
}

function demo_club(): ?array
{
    return demo_schema_ready() ? db_one('SELECT * FROM clubs WHERE is_demo = 1 ORDER BY id LIMIT 1') : null;
}

function demo_league(): ?array
{
    $club = demo_club();
    return $club ? db_one('SELECT * FROM leagues WHERE club_id = ? ORDER BY id LIMIT 1', [$club['id']]) : null;
}

function user_is_demo_guest(?array $user): bool
{
    return $user !== null && ($user['demo_kind'] ?? null) === 'guest';
}

/** Pages a guest must not use (profile, data export, invitations, sign-up): say so and go back to the picks. */
function demo_block_guest(): void
{
    if (user_is_demo_guest(current_user())) {
        flash('That is not available in the demo.', 'error');
        redirect('/index.php');
    }
}

/**
 * SQL that keeps other guests off a guest's leaderboard: [" AND (...)", params]. Everyone else sees no difference.
 * Empty before the migration has run.
 */
function demo_visibility_sql(string $alias): array
{
    if (!demo_schema_ready()) {
        return ['', []];
    }
    return [" AND ($alias.demo_kind IS NULL OR $alias.demo_kind = 'seed' OR $alias.id = ?)", [(int)($_SESSION['user_id'] ?? 0)]];
}

/** "Now plus an offset" in the form weeks.lock_at is stored in. */
function demo_stored(string $modify = 'now'): string
{
    return (new DateTimeImmutable('now', stored_timezone()))->modify($modify)->format('Y-m-d H:i:s');
}

/** The demo league's usual deadline (8:45 pm Central) on the day $modify from now, in stored form. */
function demo_lock_at(string $modify): string
{
    $tz = new DateTimeZone('America/Chicago');
    $day = (new DateTimeImmutable('now', $tz))->modify($modify)->format('Y-m-d');
    return (new DateTimeImmutable($day . ' 20:45:00', $tz))->setTimezone(stored_timezone())->format('Y-m-d H:i:s');
}

function demo_game_date(string $stored): string
{
    return (new DateTimeImmutable($stored, stored_timezone()))->setTimezone(new DateTimeZone('America/Chicago'))->format('Y-m-d');
}

/** Deterministic pseudo-random number for a label, so the made-up results are the same wherever they are made. */
function demo_hash(string $label): int
{
    return (int)sprintf('%u', crc32($label));
}

/** Run $fn while holding the demo's lock, so two visitors arriving together do not both rebuild it. */
function demo_locked(callable $fn)
{
    $got = (int)db_value("SELECT GET_LOCK('curlpick_demo', 10)") === 1;
    if (!$got) {
        return null;
    }
    try {
        return $fn();
    } finally {
        db_value("SELECT RELEASE_LOCK('curlpick_demo')");
    }
}

/** Create the club, league, season, teams and made-up members if they are not there yet. */
function demo_ensure_content(): ?array
{
    if (!demo_schema_ready()) {
        return null;
    }
    $league = demo_league();
    if ($league && db_one('SELECT id FROM seasons WHERE league_id = ? AND is_active = 1', [$league['id']])) {
        return $league;
    }
    return demo_locked(static function () {
        $club = demo_club();
        if (!$club) {
            db_run("INSERT INTO clubs (name, slug, status, league_cap, default_timezone, time_format, is_demo)
                    VALUES ('Demo Curling Club', ?, 'active', 1, 'America/Chicago', '12', 1)", [DEMO_CLUB_SLUG]);
            $club = db_one('SELECT * FROM clubs WHERE id = ?', [(int)db()->lastInsertId()]);
        }
        $league = db_one('SELECT * FROM leagues WHERE club_id = ? ORDER BY id LIMIT 1', [$club['id']]);
        if (!$league) {
            db_run("INSERT INTO leagues (club_id, name, slug, timezone, status, games_per_week, default_lock_time)
                    VALUES (?, 'Demo League', 'demo-league', 'America/Chicago', 'active', 4, '20:45')", [$club['id']]);
            $league = db_one('SELECT * FROM leagues WHERE id = ?', [(int)db()->lastInsertId()]);
        }
        $season = db_one('SELECT * FROM seasons WHERE league_id = ? AND is_active = 1', [$league['id']]);
        if (!$season) {
            db_run("INSERT INTO seasons (league_id, name, is_active, drop_weeks) VALUES (?, 'Demo Season', 1, 0)", [$league['id']]);
            $seasonId = (int)db()->lastInsertId();
            foreach (DEMO_TEAMS as $t) {
                db_run('INSERT INTO teams (season_id, name) VALUES (?, ?)', [$seasonId, $t]);
            }
        }
        foreach (DEMO_MEMBERS as $i => $name) {
            $email = 'demo-member-' . ($i + 1) . '@demo.invalid';
            $u = db_one('SELECT id FROM users WHERE email = ?', [$email]);
            if (!$u) {
                db_run("INSERT INTO users (name, email, password_hash, demo_kind) VALUES (?, ?, '!', 'seed')", [$name, $email]);
                $uid = (int)db()->lastInsertId();
            } else {
                $uid = (int)$u['id'];
            }
            db_run("INSERT IGNORE INTO league_members (user_id, league_id, status) VALUES (?, ?, 'active')", [$uid, $league['id']]);
        }
        return $league;
    });
}

/** The made-up members' picks for one week: each picks every game, by a fixed pseudo-random rule. */
function demo_seed_picks(int $weekId): void
{
    $members = db_all("SELECT id FROM users WHERE demo_kind = 'seed'");
    foreach (db_all('SELECT id, home_team_id, away_team_id FROM games WHERE week_id = ?', [$weekId]) as $g) {
        foreach ($members as $m) {
            $home = (demo_hash('pick-' . $m['id'] . '-' . $g['id']) % 100) < 55;      // slightly home-leaning, like real picking
            db_run('INSERT IGNORE INTO picks (user_id, game_id, picked_team_id) VALUES (?, ?, ?)',
                [$m['id'], $g['id'], $home ? $g['home_team_id'] : $g['away_team_id']]);
        }
    }
}

/** Open a week locking $lockModify from now, with four games between the eight teams (pairings rotate by week). */
function demo_open_week(int $seasonId, int $weekNumber, string $lockModify, bool $finished): int
{
    $lock = demo_lock_at($lockModify);
    db_run('INSERT INTO weeks (season_id, week_number, game_date, lock_at, is_published) VALUES (?, ?, ?, ?, 1)',
        [$seasonId, $weekNumber, demo_game_date($lock), $lock]);
    $weekId = (int)db()->lastInsertId();
    $teams = array_column(db_all('SELECT id FROM teams WHERE season_id = ? ORDER BY id', [$seasonId]), 'id');
    // Rotate the pairing each week: team i meets team (i + 1 + shift) so the match-ups are not the same every time.
    $shift = $weekNumber % 3;
    $order = $teams;
    for ($r = 0; $r < $shift; $r++) {
        array_push($order, array_shift($order));
    }
    for ($slot = 1; $slot <= 4; $slot++) {
        $home = (int)$order[($slot - 1) * 2];
        $away = (int)$order[($slot - 1) * 2 + 1];
        if (($weekNumber + $slot) % 2 === 0) {
            [$home, $away] = [$away, $home];
        }
        db_run('INSERT INTO games (week_id, slot, location, home_team_id, away_team_id) VALUES (?, ?, ?, ?, ?)',
            [$weekId, $slot, 'Sheet ' . $slot, $home, $away]);
    }
    demo_seed_picks($weekId);
    if ($finished) {
        demo_finish_week($weekId);
    }
    return $weekId;
}

/** Give every game of a week a final score (never a tie). */
function demo_finish_week(int $weekId): void
{
    foreach (db_all('SELECT id FROM games WHERE week_id = ?', [$weekId]) as $g) {
        $h = 2 + demo_hash('home-' . $g['id']) % 9;
        $a = 2 + demo_hash('away-' . $g['id']) % 9;
        if ($h === $a) {
            $a++;
        }
        db_run("UPDATE games SET home_score = ?, away_score = ?, status = 'final' WHERE id = ?", [$h, $a, $g['id']]);
    }
}

/**
 * Keep the demo alive: build it if missing, finish the open week and open the next when its deadline is close,
 * and drop the oldest weeks. Returns a short description of what it did ('' if nothing needed doing).
 */
function demo_maintain(): string
{
    $league = demo_ensure_content();
    if (!$league) {
        return '';
    }
    $season = db_one('SELECT * FROM seasons WHERE league_id = ? AND is_active = 1', [$league['id']]);
    if (!$season) {
        return '';
    }
    $done = demo_locked(static function () use ($season) {
        $did = [];
        $sid = (int)$season['id'];
        $weeks = (int)db_value('SELECT COUNT(*) FROM weeks WHERE season_id = ?', [$sid]);
        if ($weeks === 0) {
            for ($k = DEMO_WEEKS_KEPT - 1; $k >= 1; $k--) {
                demo_open_week($sid, DEMO_WEEKS_KEPT - $k, "-{$k} weeks", true);
            }
            demo_open_week($sid, DEMO_WEEKS_KEPT, '+' . DEMO_OPEN_AHEAD_DAYS . ' days', false);
            return ['built the demo season'];
        }
        $cut = demo_stored('+' . DEMO_ROLL_WITHIN_HOURS . ' hours');
        $open = db_one('SELECT * FROM weeks WHERE season_id = ? AND lock_at > ? ORDER BY lock_at LIMIT 1', [$sid, $cut]);
        if (!$open) {
            // Finish every week that has not been finished, then open the next one.
            foreach (db_all("SELECT DISTINCT w.id FROM weeks w JOIN games g ON g.week_id = w.id WHERE w.season_id = ? AND g.status = 'scheduled'", [$sid]) as $w) {
                demo_finish_week((int)$w['id']);
            }
            $next = 1 + (int)db_value('SELECT MAX(week_number) FROM weeks WHERE season_id = ?', [$sid]);
            demo_open_week($sid, $next, '+' . DEMO_OPEN_AHEAD_DAYS . ' days', false);
            $did[] = "opened week $next";
        }
        $extra = db_all('SELECT id FROM weeks WHERE season_id = ? ORDER BY week_number DESC LIMIT 1000 OFFSET ' . DEMO_WEEKS_KEPT, [$sid]);
        foreach ($extra as $w) {
            db_run('DELETE FROM weeks WHERE id = ?', [$w['id']]);       // games and picks go with it
        }
        if ($extra) {
            $did[] = 'dropped ' . count($extra) . ' old week(s)';
        }
        return $did;
    });
    return is_array($done) ? implode(', ', $done) : '';
}

function demo_guest_count(): int
{
    return demo_schema_ready() ? (int)db_value("SELECT COUNT(*) FROM users WHERE demo_kind = 'guest'") : 0;
}

/** Delete guest accounts older than a day (their membership and picks go with them). Returns how many. */
function demo_sweep(bool $apply = true): int
{
    if (!demo_schema_ready()) {
        return 0;
    }
    $sql = "demo_kind = 'guest' AND created_at < DATE_SUB(NOW(), INTERVAL " . DEMO_GUEST_HOURS . ' HOUR)';
    if (!$apply) {
        return (int)db_value("SELECT COUNT(*) FROM users WHERE $sql");
    }
    return db_run("DELETE FROM users WHERE $sql")->rowCount();
}

/** Delete the whole demo and rebuild it. For the Public site admin page. */
function demo_reset(): void
{
    if (!demo_schema_ready()) {
        return;
    }
    demo_locked(static function () {
        db_run("DELETE FROM users WHERE demo_kind IS NOT NULL");
        db_run('DELETE FROM clubs WHERE is_demo = 1');                  // leagues, seasons, weeks, games, picks cascade
    });
    demo_maintain();
}

/**
 * Make a guest account, put it in the Demo League, fill in its earlier weeks at random so the leaderboard and
 * results pages have something to show, and return its user id. Null if the demo is not available.
 */
function demo_create_guest(): ?int
{
    $league = demo_ensure_content();
    if (!$league) {
        return null;
    }
    demo_maintain();
    $name = 'Guest ' . random_int(1000, 9999);
    $email = 'guest-' . bin2hex(random_bytes(8)) . '@demo.invalid';
    db_run("INSERT INTO users (name, email, password_hash, demo_kind) VALUES (?, ?, '!', 'guest')", [$name, $email]);
    $uid = (int)db()->lastInsertId();
    db_run("INSERT INTO league_members (user_id, league_id, status) VALUES (?, ?, 'active')", [$uid, $league['id']]);
    // Earlier (finished) weeks: random picks, so the guest shows up on the leaderboard with a record.
    $games = db_all(
        "SELECT g.id, g.home_team_id, g.away_team_id FROM games g
         JOIN weeks w ON w.id = g.week_id JOIN seasons s ON s.id = w.season_id
         WHERE s.league_id = ? AND s.is_active = 1 AND g.status = 'final'",
        [$league['id']]
    );
    foreach ($games as $g) {
        db_run('INSERT INTO picks (user_id, game_id, picked_team_id) VALUES (?, ?, ?)',
            [$uid, $g['id'], random_int(0, 1) ? $g['home_team_id'] : $g['away_team_id']]);
    }
    return $uid;
}

/** Whether this visitor may start another guest account now: '' if so, else a sentence explaining why not. */
function demo_start_problem(): string
{
    if (!demo_enabled()) {
        return 'The demo is not switched on right now.';
    }
    if (demo_guest_count() >= DEMO_MAX_GUESTS) {
        return 'The demo is busy right now. Please try again in a little while.';
    }
    if (rate_limit_hit('demo_ip', rate_key(client_address()['ip']), 3600) > DEMO_GUESTS_PER_IP) {
        return 'You have started the demo several times in the last hour. Please try again a little later.';
    }
    return '';
}
