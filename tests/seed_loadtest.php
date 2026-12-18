<?php
// Adds N fake members (loadtest1@example.test ... password "loadtest-pass") to a STAGING or TEST database only.
// Usage (from the app folder): php tests/seed_loadtest.php 100
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
if (PHP_SAPI !== 'cli') exit('CLI only.');
$name = (string)db_value('SELECT DATABASE()');
if (!preg_match('/(staging|test)/i', $name)) exit("Refusing: database '$name' doesn't look like staging/test.\n");
$n = max(1, (int)($argv[1] ?? 100));
$hash = password_hash('loadtest-pass', PASSWORD_DEFAULT);
for ($i = 1; $i <= $n; $i++) {
    db_run('INSERT IGNORE INTO users (name, email, password_hash) VALUES (?, ?, ?)', ["Load Tester $i", "loadtest$i@example.test", $hash]);
}
// Everyone joins the first league (the one the demo season lives in).
db_run(
    "INSERT IGNORE INTO league_members (user_id, league_id) SELECT id, (SELECT MIN(id) FROM leagues) FROM users WHERE email LIKE 'loadtest%@example.test'"
);
echo "Seeded $n load-test members in $name.\n";
