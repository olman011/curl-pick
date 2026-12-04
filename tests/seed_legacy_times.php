<?php
declare(strict_types=1);
// TEST DATA ONLY: fills a legacy-format (Central, pre-UTC) test database with awkward times so the
// migration can be proven on them. Refuses to run on anything but a *_test / *staging* database.
require __DIR__ . '/../src/bootstrap.php';
if (PHP_SAPI !== 'cli') exit('CLI only.');
$dbName = (string)db_value('SELECT DATABASE()');
if (!preg_match('/test/i', $dbName)) exit("Refusing: '$dbName' is not a test database.\n");
if (time_is_utc()) exit("Expected a legacy-mode database.\n");

mt_srand(42);
db_run("INSERT INTO seasons (name, is_active, created_at) VALUES ('DST Test', 0, '2025-09-01 09:15:00')");
$sid = (int)db()->lastInsertId();
// Ordinary weekly deadlines across a year, including both daylight-saving changeovers.
$n = 0;
for ($d = new DateTimeImmutable('2025-10-05'); $d < new DateTimeImmutable('2026-12-31'); $d = $d->modify('+1 week')) {
    $n++;
    $wn = 1000 + $n;   // clear of the demo season's week numbers
    db_run('INSERT INTO weeks (season_id, week_number, game_date, lock_at) VALUES (?, ?, ?, ?)',
        [$sid, $wn, $d->format('Y-m-d'), $d->format('Y-m-d') . ' 20:45:00']);
}
// The awkward ones: a time that does not exist, one that happens twice, and the evenings around them.
foreach ([[100, '2026-03-08', '02:30:00'], [101, '2026-11-01', '01:30:00'], [102, '2026-03-08', '20:45:00'], [103, '2026-11-01', '20:45:00']] as [$wn, $date, $time]) {
    db_run('INSERT INTO weeks (season_id, week_number, game_date, lock_at) VALUES (?, ?, ?, ?)', [$sid, $wn, $date, "$date $time"]);
}
// Members with join and login times, and picks whose updated_at differs from created_at.
$hash = (string)db_value("SELECT password_hash FROM users WHERE email = 'admin@example.com'");
for ($i = 1; $i <= 40; $i++) {
    $created = sprintf('2026-%02d-%02d %02d:%02d:%02d', mt_rand(1, 11), mt_rand(1, 28), mt_rand(0, 23), mt_rand(0, 59), mt_rand(0, 59));
    db_run('INSERT INTO users (name, email, password_hash, created_at, last_login_at) VALUES (?, ?, ?, ?, ?)',
        ["Legacy Member $i", "legacy$i@example.test", $hash, $created, $i % 3 ? $created : null]);
}
$games = db_all('SELECT id, home_team_id FROM games');
$users = db_all("SELECT id FROM users WHERE email LIKE 'legacy%'");
foreach ($users as $u) {
    foreach ($games as $g) {
        $c = sprintf('2026-11-%02d %02d:%02d:%02d', mt_rand(1, 28), mt_rand(0, 23), mt_rand(0, 59), mt_rand(0, 59));
        $up = (new DateTimeImmutable($c))->modify('+' . mt_rand(1, 3600) . ' seconds')->format('Y-m-d H:i:s');
        db_run('INSERT INTO picks (user_id, game_id, picked_team_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', [$u['id'], $g['id'], $g['home_team_id'], $c, $up]);
    }
}
db_run("INSERT INTO invites (code, label, max_uses, expires_at, created_at) VALUES (REPEAT('a', 32), 'legacy', 5, '2026-12-25 23:59:00', '2026-11-20 08:00:00')");
$uid = (int)$users[0]['id'];
db_run("INSERT INTO password_resets (user_id, token_hash, requested_at, issued_at, expires_at, used_at) VALUES (?, REPEAT('b', 64), '2026-11-02 21:00:00', '2026-11-02 21:05:00', '2026-11-05 21:05:00', '2026-11-03 07:30:00')", [$uid]);
echo "Seeded legacy times: " . db_value('SELECT COUNT(*) FROM weeks') . " weeks, " . db_value('SELECT COUNT(*) FROM users') . " users, " . db_value('SELECT COUNT(*) FROM picks') . " picks.\n";
