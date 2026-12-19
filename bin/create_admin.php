<?php
declare(strict_types=1);

// Usage: php bin/create_admin.php "Ole" ole@example.com "password"
require __DIR__ . '/../src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

$name = $argv[1] ?? null;
$email = $argv[2] ?? null;
$password = $argv[3] ?? null;

if (!$name || !$email || !$password) {
    exit("Usage: php bin/create_admin.php \"Name\" email@example.com \"password\"\n");
}

// Optional 4th argument: the league id to add them to (default: the first league).
$leagueId = (int)($argv[4] ?? db_value('SELECT MIN(id) FROM leagues'));
if (!$leagueId || !db_one('SELECT id FROM leagues WHERE id = ?', [$leagueId])) {
    exit("No such league. Run the Phase 2 migration (or create a league) first.\n");
}

$existing = db_one('SELECT id FROM users WHERE email = ?', [strtolower($email)]);
if ($existing) {
    db_run(
        'UPDATE users SET name = ?, password_hash = ?, is_admin = 1, is_active = 1 WHERE id = ?',
        [$name, password_hash($password, PASSWORD_DEFAULT), $existing['id']]
    );
    $id = (int)$existing['id'];
    $verb = 'Updated existing user';
} else {
    $id = create_user($name, $email, $password, true);
    $verb = 'Created user';
}
// The person who sets a site up is its platform admin, and admin of every club.
grant_role($id, 'platform', 0, null);
foreach (db_all('SELECT id FROM clubs') as $club) {
    grant_role($id, 'club', (int)$club['id'], null);
}
league_add_member($id, $leagueId);
echo "$verb #$id: platform admin, admin of every club, and a member of league #$leagueId.\n";
exit;
