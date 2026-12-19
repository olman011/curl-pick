<?php
declare(strict_types=1);

/*
 * Phase 4: closed seasons (permanent results) and club admin invitations.
 *
 *   php bin/migrate_phase4_archives.php                dry run (a dry run unless --apply)
 *   php bin/migrate_phase4_archives.php --apply        add the new columns and tables
 *   php bin/migrate_phase4_archives.php --status       where things stand; changes nothing
 *
 * Purely additive: a nullable seasons.closed_at / closed_by, the season_results and season_team_results
 * tables, and club_admin_invites. The Phase 3 code ignores all of it, so going back is always possible.
 * Safe to run again.
 *
 * SELF-CONTAINED ON PURPOSE, like the Phase 2 script: it reads config/config.php itself and can run
 * BEFORE the new code is copied over. The old code ignores the new tables, and users.is_admin is left as
 * it is, so going back to the old code is always possible.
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
echo "== Phase 4 archives migration: $mode ==\nDatabase: {$d['name']}\n";

foreach (['users', 'clubs', 'leagues', 'seasons', 'admin_roles', 'audit_log'] as $t) {
    if (!table_exists($t)) {
        fwrite(STDERR, "The earlier phases have not been applied to this database ($t is missing). Nothing was changed.\n"); exit(1);
    }
}

$has = static fn(string $t, string $c): bool => column_info($t, $c) !== null;
if ($status) {
    echo '  seasons.closed_at: ' . ($has('seasons', 'closed_at') ? 'present' : 'MISSING') . "\n";
    foreach (['season_results', 'season_team_results', 'club_admin_invites'] as $t) {
        echo sprintf("  table %-20s %s\n", $t, table_exists($t) ? 'present' : 'MISSING');
    }
    if ($has('seasons', 'closed_at')) {
        echo '  closed seasons: ' . (int)v('SELECT COUNT(*) FROM seasons WHERE closed_at IS NOT NULL') . "\n";
    }
    exit(0);
}

if (!$has('seasons', 'closed_at')) {
    ddl('add seasons.closed_at and closed_by', 'ALTER TABLE seasons ADD COLUMN closed_at DATETIME NULL DEFAULT NULL AFTER is_hidden, ADD COLUMN closed_by INT UNSIGNED NULL DEFAULT NULL AFTER closed_at');
}
if (!table_exists('season_results')) {
    ddl('create season_results', "CREATE TABLE season_results (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      season_id INT UNSIGNED NOT NULL,
      user_id INT UNSIGNED NULL,
      member_name VARCHAR(120) NOT NULL,
      position INT UNSIGNED NOT NULL,
      rank_no INT UNSIGNED NOT NULL,
      correct INT UNSIGNED NOT NULL DEFAULT 0,
      weeks_counted INT UNSIGNED NOT NULL DEFAULT 0,
      perfect_weeks INT UNSIGNED NOT NULL DEFAULT 0,
      medal TINYINT UNSIGNED NOT NULL DEFAULT 0,
      KEY idx_results_season (season_id, position),
      CONSTRAINT fk_results_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE,
      CONSTRAINT fk_results_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
if (!table_exists('season_team_results')) {
    ddl('create season_team_results', "CREATE TABLE season_team_results (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      season_id INT UNSIGNED NOT NULL,
      team_name VARCHAR(120) NOT NULL,
      position INT UNSIGNED NOT NULL,
      played INT UNSIGNED NOT NULL DEFAULT 0,
      wins INT UNSIGNED NOT NULL DEFAULT 0,
      losses INT UNSIGNED NOT NULL DEFAULT 0,
      KEY idx_team_results_season (season_id, position),
      CONSTRAINT fk_team_results_season FOREIGN KEY (season_id) REFERENCES seasons(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
if (!table_exists('club_admin_invites')) {
    ddl('create club_admin_invites', "CREATE TABLE club_admin_invites (
      id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
      club_id INT UNSIGNED NOT NULL,
      email VARCHAR(190) NOT NULL,
      token_hash CHAR(64) NOT NULL,
      created_by INT UNSIGNED NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      expires_at DATETIME NOT NULL,
      used_at DATETIME NULL,
      UNIQUE KEY uq_cai_token (token_hash),
      KEY idx_cai_club (club_id),
      CONSTRAINT fk_cai_club FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE,
      CONSTRAINT fk_cai_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
echo $apply ? "Done. The Phase 3 code keeps working; nothing existing was changed. Safe to run again.\n"
            : "Dry run: nothing changed. Add --apply to do it.\n";
