<?php
declare(strict_types=1);

/*
 * Phase 6: rate limiting and pick-detail retention.
 *
 *   php bin/migrate_phase6.php                dry run (a dry run unless --apply)
 *   php bin/migrate_phase6.php --apply        add the new table and column
 *   php bin/migrate_phase6.php --status       where things stand; changes nothing
 *
 * Purely additive: the rate_limits table (counters for sign-in and password-reset throttling) and a nullable
 * seasons.picks_trimmed_at (set when the retention job removes a closed season's pick detail). The Phase 5 code
 * ignores both, so going back is always possible. Safe to run again.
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
echo "== Phase 6 migration: $mode ==\nDatabase: {$d['name']}\n";

foreach (['users', 'clubs', 'leagues', 'seasons', 'season_results', 'audit_log'] as $t) {
    if (!table_exists($t)) {
        fwrite(STDERR, "The earlier phases have not been applied to this database ($t is missing). Nothing was changed.\n"); exit(1);
    }
}

$has = static fn(string $t, string $c): bool => column_info($t, $c) !== null;
if ($status) {
    echo '  table rate_limits:          ' . (table_exists('rate_limits') ? 'present' : 'MISSING') . "\n";
    echo '  seasons.picks_trimmed_at:   ' . ($has('seasons', 'picks_trimmed_at') ? 'present' : 'MISSING') . "\n";
    if ($has('seasons', 'picks_trimmed_at')) {
        echo '  seasons already trimmed:    ' . (int)v('SELECT COUNT(*) FROM seasons WHERE picks_trimmed_at IS NOT NULL') . "\n";
    }
    exit(0);
}

if (!table_exists('rate_limits')) {
    ddl('create rate_limits', "CREATE TABLE rate_limits (
      bucket VARCHAR(40) NOT NULL,
      key_hash CHAR(64) NOT NULL,
      window_start DATETIME NOT NULL,
      hits INT UNSIGNED NOT NULL DEFAULT 1,
      PRIMARY KEY (bucket, key_hash),
      KEY idx_rate_window (window_start)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
if (!$has('seasons', 'picks_trimmed_at')) {
    ddl('add seasons.picks_trimmed_at', 'ALTER TABLE seasons ADD COLUMN picks_trimmed_at DATETIME NULL DEFAULT NULL AFTER closed_by');
}
echo $apply ? "Done. The Phase 5 code keeps working; nothing existing was changed. Safe to run again.\n"
            : "Dry run: nothing changed. Add --apply to do it.\n";
