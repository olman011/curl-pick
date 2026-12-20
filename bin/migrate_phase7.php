<?php
declare(strict_types=1);

/*
 * Phase 7: the public landing page and the demo league.
 *
 *   php bin/migrate_phase7.php                dry run (a dry run unless --apply)
 *   php bin/migrate_phase7.php --apply        add the new columns and table
 *   php bin/migrate_phase7.php --status       where things stand; changes nothing
 *
 * Purely additive: users.demo_kind (marks the made-up demo members and the throwaway guest accounts),
 * clubs.is_demo (marks the Demo Club), and the contact_requests table (interest forms from the landing page).
 * The Phase 6 code ignores all three, so going back is always possible. Safe to run again.
 *
 * SELF-CONTAINED ON PURPOSE, like the earlier scripts: it reads config/config.php itself and can run
 * BEFORE the new code is copied over.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$status = in_array('--status', $args, true);
$configPath = __DIR__ . '/../config/config.php';
foreach ($args as $a) {
    if (strpos($a, '--config=') === 0) {
        $configPath = substr($a, 9);
    }
}
if (!is_file($configPath)) {
    fwrite(STDERR, "Cannot find $configPath\n"); exit(1);
}
$config = require $configPath;
$d = $config['db'];
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $d['host'], $d['port'] ?? 3306, $d['name']),
    $d['user'],
    $d['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

function q(string $sql, array $p = []): array
{
    global $pdo;
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->fetchAll();
}
function v(string $sql, array $p = [])
{
    $r = q($sql, $p);
    return $r ? array_values($r[0])[0] : null;
}
function x(string $sql, array $p = []): int
{
    global $pdo;
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st->rowCount();
}
function table_exists(string $t): bool
{
    return (int)v('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]) > 0;
}
function column_info(string $t, string $c): ?array
{
    $r = q('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c]);
    return $r ? $r[0] : null;
}
function index_exists(string $t, string $i): bool
{
    return (int)v('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?', [$t, $i]) > 0;
}
function fk_exists(string $t, string $n): bool
{
    return (int)v("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'", [$t, $n]) > 0;
}
/** Run (or, in a dry run, just print) one structural statement. */
function ddl(string $label, string $sql): void
{
    global $pdo, $apply;
    echo ($apply ? '  doing: ' : '  would do: ') . $label . "\n";
    if ($apply) {
        $pdo->exec($sql);
    }
}

$mode = $status ? 'read-only' : ($apply ? 'APPLY' : 'DRY RUN');
echo "== Phase 7 migration: $mode ==\nDatabase: {$d['name']}\n";

foreach (['users', 'clubs', 'leagues', 'seasons', 'season_results', 'audit_log', 'rate_limits'] as $t) {
    if (!table_exists($t)) {
        fwrite(STDERR, "The earlier phases have not been applied to this database ($t is missing). Nothing was changed.\n"); exit(1);
    }
}

$has = static fn(string $t, string $c): bool => column_info($t, $c) !== null;
if ($status) {
    echo '  users.demo_kind:            ' . ($has('users', 'demo_kind') ? 'present' : 'MISSING') . "\n";
    echo '  clubs.is_demo:              ' . ($has('clubs', 'is_demo') ? 'present' : 'MISSING') . "\n";
    echo '  table contact_requests:     ' . (table_exists('contact_requests') ? 'present' : 'MISSING') . "\n";
    exit(0);
}

if (!$has('users', 'demo_kind')) {
    ddl('add users.demo_kind', "ALTER TABLE users ADD COLUMN demo_kind ENUM('seed','guest') NULL DEFAULT NULL AFTER last_login_at");
}
if (!index_exists('users', 'idx_users_demo')) {
    ddl('add index users.idx_users_demo', 'ALTER TABLE users ADD KEY idx_users_demo (demo_kind, created_at)');
}
if (!$has('clubs', 'is_demo')) {
    ddl('add clubs.is_demo', 'ALTER TABLE clubs ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0 AFTER time_format');
}
if (!table_exists('contact_requests')) {
    ddl('create contact_requests', "CREATE TABLE contact_requests (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      name VARCHAR(120) NOT NULL,
      club VARCHAR(160) NOT NULL DEFAULT '',
      email VARCHAR(190) NOT NULL,
      message TEXT NOT NULL,
      emailed TINYINT(1) NOT NULL DEFAULT 0,
      KEY idx_contact_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
echo $apply ? "Done. The Phase 6 code keeps working; nothing existing was changed. Safe to run again.\n"
            : "Dry run: nothing changed. Add --apply to do it.\n";
