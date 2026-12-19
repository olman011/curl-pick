<?php
declare(strict_types=1);

/*
 * Phase 3: roles and the audit log.
 *
 *   php bin/migrate_phase3_roles.php --schema                         dry run of step 1 (every step is a dry run unless --apply)
 *   php bin/migrate_phase3_roles.php --schema --apply                 step 1: create admin_roles and audit_log
 *   php bin/migrate_phase3_roles.php --platform-admin=EMAIL           step 2 dry run: who gets which role
 *   php bin/migrate_phase3_roles.php --platform-admin=EMAIL --apply   step 2: turn today's admins into roles
 *   php bin/migrate_phase3_roles.php --status                         where things stand; changes nothing
 *
 * Step 2 gives EMAIL the platform role and a club role for every club (you, as platform admin and
 * St. Paul club admin). Every other current admin becomes a league admin of each league they belong to,
 * which is exactly what they could administer before.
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
$doSchema = in_array('--schema', $args, true);
$status = in_array('--status', $args, true);
$adminEmail = '';
foreach ($args as $a) {
    if (strpos($a, '--platform-admin=') === 0) {
        $adminEmail = strtolower(trim(substr($a, 17)));
    }
}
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
$what = $status ? 'STATUS' : ($doSchema ? 'step 1: schema' : 'step 2: roles');
echo "== Phase 3 roles migration ($what): $mode ==\nDatabase: {$d['name']}\n";

foreach (['users', 'clubs', 'leagues', 'league_members'] as $t) {
    if (!table_exists($t)) {
        fwrite(STDERR, "The Phase 2 migration has not been run on this database ($t is missing). Nothing was changed.\n"); exit(1);
    }
}

if ($status) {
    foreach (['admin_roles', 'audit_log'] as $t) {
        echo sprintf("  table %-12s %s\n", $t, table_exists($t) ? 'present' : 'MISSING');
    }
    if (table_exists('admin_roles')) {
        foreach (q("SELECT r.role, r.scope_id, u.name, u.email FROM admin_roles r JOIN users u ON u.id = r.user_id ORDER BY FIELD(r.role,'platform','club','league'), r.scope_id, u.name") as $r) {
            echo sprintf("  %-8s scope %-3d %s <%s>\n", $r['role'], $r['scope_id'], $r['name'], $r['email']);
        }
    }
    echo '  accounts marked admin in the old column: ' . (int)v('SELECT COUNT(*) FROM users WHERE is_admin = 1') . "\n";
    exit(0);
}

if ($doSchema) {
    if (!table_exists('admin_roles')) {
        ddl('create admin_roles', "CREATE TABLE admin_roles (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          user_id INT UNSIGNED NOT NULL,
          role ENUM('platform','club','league') NOT NULL,
          scope_id INT UNSIGNED NOT NULL DEFAULT 0,
          granted_by INT UNSIGNED NULL,
          granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_roles_user_node (user_id, role, scope_id),
          KEY idx_roles_node (role, scope_id),
          CONSTRAINT fk_roles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
          CONSTRAINT fk_roles_granter FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    if (!table_exists('audit_log')) {
        ddl('create audit_log', "CREATE TABLE audit_log (
          id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          actor_user_id INT UNSIGNED NULL,
          actor_name VARCHAR(80) NOT NULL DEFAULT '',
          action VARCHAR(60) NOT NULL,
          scope_type ENUM('platform','club','league') NOT NULL,
          scope_id INT UNSIGNED NOT NULL DEFAULT 0,
          target_type VARCHAR(30) NULL,
          target_id INT UNSIGNED NULL,
          details TEXT NULL,
          ip VARCHAR(45) NOT NULL DEFAULT '',
          KEY idx_audit_scope (scope_type, scope_id, created_at),
          KEY idx_audit_action (action, created_at),
          KEY idx_audit_actor (actor_user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    echo $apply ? "Step 1 done. The old code keeps working; nothing has been granted yet.\n"
                : "Dry run: nothing changed. Add --apply to do it.\n";
    exit(0);
}

// ---------------------------------------------------------------- step 2
foreach (['admin_roles', 'audit_log'] as $t) {
    if (!table_exists($t)) {
        fwrite(STDERR, "Run --schema --apply first ($t is missing).\n"); exit(1);
    }
}
if ($adminEmail === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Say which account becomes the platform admin: --platform-admin=you@example.com\n"); exit(1);
}
$boss = q('SELECT id, name, is_admin FROM users WHERE email = ?', [$adminEmail]);
if (!$boss) {
    fwrite(STDERR, "No account has the email $adminEmail. Nothing was changed.\n"); exit(1);
}
$boss = $boss[0];

$pdo->beginTransaction();
try {
    $added = 0;
    $grant = static function (int $userId, string $role, int $scope) use (&$added, $boss): bool {
        $n = x('INSERT IGNORE INTO admin_roles (user_id, role, scope_id, granted_by) VALUES (?, ?, ?, ?)', [$userId, $role, $scope, (int)$boss['id']]);
        $added += $n;
        return $n > 0;
    };
    echo "  platform admin: {$boss['name']} <$adminEmail>" . ((int)$boss['is_admin'] === 1 ? '' : '  (this account was not an admin before)') . "\n";
    $grant((int)$boss['id'], 'platform', 0);
    foreach (q('SELECT id, name FROM clubs ORDER BY id') as $c) {
        $grant((int)$boss['id'], 'club', (int)$c['id']);
        echo "  club admin of {$c['name']}: {$boss['name']}\n";
    }
    x('UPDATE users SET is_admin = 1 WHERE id = ?', [(int)$boss['id']]);
    foreach (q('SELECT id, name FROM users WHERE is_admin = 1 AND id <> ? ORDER BY name', [(int)$boss['id']]) as $u) {
        $leagues = q("SELECT l.id, l.name FROM league_members m JOIN leagues l ON l.id = m.league_id WHERE m.user_id = ? AND m.status = 'active' ORDER BY l.id", [(int)$u['id']]);
        if (!$leagues) {
            echo "  {$u['name']} was an admin but belongs to no league: no role granted (grant one from Admin > Admins)\n";
        }
        foreach ($leagues as $l) {
            $grant((int)$u['id'], 'league', (int)$l['id']);
            echo "  league admin of {$l['name']}: {$u['name']}\n";
        }
    }
    $roles = (int)v('SELECT COUNT(*) FROM admin_roles');
    echo "  roles now in the table: $roles (new this run: $added)\n";
    $hasPlatform = (int)v("SELECT COUNT(*) FROM admin_roles WHERE role = 'platform'");
    if ($hasPlatform < 1) {
        throw new RuntimeException('Checks failed: no platform admin.');
    }
    if ($apply) {
        if ($added > 0) {
            x("INSERT INTO audit_log (actor_user_id, actor_name, action, scope_type, scope_id, details, ip) VALUES (?, ?, 'migration.roles', 'platform', 0, ?, 'cli')",
              [(int)$boss['id'], (string)$boss['name'], json_encode(['roles_added' => $added])]);
        }
        $pdo->commit();
        echo "Step 2 done. Safe to run again at any time.\n";
    } else {
        $pdo->rollBack();
        echo "Dry run: everything above was rolled back. Add --apply to do it.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'FAILED, nothing changed: ' . $e->getMessage() . "\n"); exit(1);
}
