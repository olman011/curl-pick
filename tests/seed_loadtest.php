<?php
// Adds fake members (loadtest1@example.test ... password "loadtest-pass") to a STAGING or TEST database only.
//
//   php tests/seed_loadtest.php 100            100 members, all in the first league (the original quick test)
//   php tests/seed_loadtest.php 3000 30 20     the scoping-doc scale: 3000 members across 30 NEW leagues in a
//                                              "Load Test Club", each with 20 weeks of finished games and picks,
//                                              plus one open week to pick in (about 480,000 picks)
//
// Run it from the app folder. It refuses any database whose name does not contain "staging" or "test".
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
if (PHP_SAPI !== 'cli') exit('CLI only.');
$name = (string)db_value('SELECT DATABASE()');
if (!preg_match('/(staging|test)/i', $name)) exit("Refusing: database '$name' doesn't look like staging/test.\n");
$n = max(1, (int)($argv[1] ?? 100));
$leagues = max(1, (int)($argv[2] ?? 1));
$weeks = max(0, (int)($argv[3] ?? 0));
$hash = password_hash('loadtest-pass', PASSWORD_DEFAULT);

if ($leagues === 1 && $weeks === 0) {
    for ($i = 1; $i <= $n; $i++) {
        db_run('INSERT IGNORE INTO users (name, email, password_hash) VALUES (?, ?, ?)', ["Load Tester $i", "loadtest$i@example.test", $hash]);
    }
    // Everyone joins the first league (the one the demo season lives in).
    db_run("INSERT IGNORE INTO league_members (user_id, league_id) SELECT id, (SELECT MIN(id) FROM leagues) FROM users WHERE email LIKE 'loadtest%@example.test'");
    echo "Seeded $n load-test members in $name.\n";
    exit(0);
}

// ---- scale mode
if (db_one("SELECT id FROM clubs WHERE slug = 'load-test'")) {
    exit("The load-test club already exists in $name. Restore a fresh copy of the database, then seed again.\n");
}
$t0 = microtime(true);
$utc = time_is_utc();
$stamp = static fn(int $ts): string => $utc ? gmdate('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s', $ts);
db_run("INSERT INTO clubs (name, slug, league_cap) VALUES ('Load Test Club', 'load-test', ?)", [$leagues + 5]);
$clubId = (int)db()->lastInsertId();
$teamNames = ['Anderson', 'Bergman', 'Carlson', 'Dahl', 'Erickson', 'Fredrickson', 'Gustafson', 'Halvorson', 'Iverson',
              'Johnson', 'Knutson', 'Larson', 'Monson', 'Nelson', 'Olson', 'Peterson', 'Quarnstrom', 'Rasmussen'];
$leagueIds = [];
db()->beginTransaction();
for ($l = 1; $l <= $leagues; $l++) {
    db_run('INSERT INTO leagues (club_id, name, slug) VALUES (?, ?, ?)', [$clubId, "Load League $l", "load-$l"]);
    $lid = (int)db()->lastInsertId();
    $leagueIds[] = $lid;
    db_run("INSERT INTO seasons (league_id, name, is_active) VALUES (?, 'Load Season', 1)", [$lid]);
    $sid = (int)db()->lastInsertId();
    $teamIds = [];
    foreach ($teamNames as $tn) {
        db_run('INSERT INTO teams (season_id, name) VALUES (?, ?)', [$sid, $tn]);
        $teamIds[] = (int)db()->lastInsertId();
    }
    // $weeks finished weeks in the past, then one open week two days from now.
    for ($w = 1; $w <= $weeks + 1; $w++) {
        $open = $w === $weeks + 1;
        $ts = $open ? time() + 2 * 86400 : time() - ($weeks + 1 - $w) * 7 * 86400;
        db_run('INSERT INTO weeks (season_id, week_number, game_date, lock_at) VALUES (?, ?, ?, ?)', [$sid, $w, gmdate('Y-m-d', $ts), $stamp($ts)]);
        $wid = (int)db()->lastInsertId();
        $rot = $teamIds;
        for ($i = 0; $i < $w % 18; $i++) { array_push($rot, array_shift($rot)); }
        for ($slot = 1; $slot <= 8; $slot++) {
            db_run(
                'INSERT INTO games (week_id, slot, location, home_team_id, away_team_id, home_score, away_score, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$wid, $slot, 'Sheet ' . $slot, $rot[($slot - 1) * 2], $rot[($slot - 1) * 2 + 1],
                 $open ? null : random_int(3, 10), $open ? null : random_int(3, 10), $open ? 'scheduled' : 'final']
            );
        }
    }
}
for ($i = 1; $i <= $n; $i++) {
    db_run('INSERT IGNORE INTO users (name, email, password_hash) VALUES (?, ?, ?)', ["Load Tester $i", "loadtest$i@example.test", $hash]);
    db_run(
        "INSERT IGNORE INTO league_members (user_id, league_id) SELECT id, ? FROM users WHERE email = ?",
        [$leagueIds[($i - 1) % $leagues], "loadtest$i@example.test"]
    );
}
db()->commit();
$in = implode(',', $leagueIds);
$lockNow = $utc ? 'UTC_TIMESTAMP()' : 'NOW()';
db_run(
    "INSERT INTO picks (user_id, game_id, picked_team_id)
     SELECT m.user_id, g.id, IF(RAND() < 0.5, g.home_team_id, g.away_team_id)
     FROM league_members m
     JOIN seasons s ON s.league_id = m.league_id AND s.name = 'Load Season'
     JOIN weeks w ON w.season_id = s.id AND w.lock_at < $lockNow
     JOIN games g ON g.week_id = w.id
     WHERE m.league_id IN ($in)"
);
$picks = (int)db_value("SELECT COUNT(*) FROM picks p JOIN games g ON g.id = p.game_id JOIN weeks w ON w.id = g.week_id JOIN seasons s ON s.id = w.season_id WHERE s.league_id IN ($in)");
// Statistics are half-updated right after a bulk load; refresh them like the nightly job does. (LOAD_SKIP_ANALYZE=1
// leaves them as they fall, to reproduce what a fresh restore looks like.)
if (!getenv('LOAD_SKIP_ANALYZE')) {
    db_all('ANALYZE TABLE picks, games, weeks, seasons, users, league_members');
}
printf("Seeded %d members across %d leagues, %d finished weeks each, %s picks, in %.1fs (%s).\n", $n, $leagues, $weeks, number_format($picks), microtime(true) - $t0, $name);
