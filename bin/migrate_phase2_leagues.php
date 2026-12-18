<?php
declare(strict_types=1);

/*
 * Phase 2: move the single-league site onto clubs and leagues.
 *
 *   php bin/migrate_phase2_leagues.php --schema            dry run of step 1 (default is always a dry run)
 *   php bin/migrate_phase2_leagues.php --schema --apply    step 1: add the new tables and nullable columns
 *   php bin/migrate_phase2_leagues.php --apply             step 2: create St. Paul Curling Club / Metro League
 *                                                          and attach every existing row to it (safe to repeat)
 *   php bin/migrate_phase2_leagues.php --finish --apply    step 3: make league_id mandatory, add the links,
 *                                                          and make season names unique per league
 *   php bin/migrate_phase2_leagues.php --status            show where things stand, change nothing
 *
 * SELF-CONTAINED ON PURPOSE: this file reads config/config.php and talks to the database itself. It does not
 * load the application code, so it works against the old (pre-Phase-2) site and can run BEFORE the new code
 * is copied over. Steps 1 and 2 only add things, so the old code keeps working while they are in place.
 *
 * Everything in step 2 is idempotent and runs in one transaction. Step 3 changes table structure
 * (MySQL commits those one by one), so it skips anything already done and can simply be re-run.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$doSchema = in_array('--schema', $args, true);
$doFinish = in_array('--finish', $args, true);
$status = in_array('--status', $args, true);
$configPath = __DIR__ . '/../config/config.php';
foreach ($args as $a) {
    if (strpos($a, '--config=') === 0) {
        $configPath = substr($a, 9);
    }
}
if (!is_file($configPath)) {
    exit("Cannot find $configPath\n");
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
$what = $status ? 'STATUS' : ($doSchema ? 'step 1: schema' : ($doFinish ? 'step 3: finish' : 'step 2: data'));
echo "== Phase 2 league migration ($what): $mode ==\nDatabase: {$d['name']}\n";

// ---------------------------------------------------------------- status
if ($status) {
    foreach (['clubs', 'leagues', 'league_members'] as $t) {
        echo sprintf("  table %-15s %s\n", $t, table_exists($t) ? 'present' : 'MISSING');
    }
    foreach (['seasons', 'invites'] as $t) {
        $c = column_info($t, 'league_id');
        $nulls = $c ? (int)v("SELECT COUNT(*) FROM `$t` WHERE league_id IS NULL") : null;
        echo sprintf("  %-9s league_id: %s\n", $t, $c ? ('present, ' . ($c['IS_NULLABLE'] === 'YES' ? 'nullable' : 'NOT NULL') . ", $nulls row(s) without a league") : 'MISSING');
    }
    if (table_exists('leagues')) {
        foreach (q('SELECT l.id, l.name, c.name AS club, (SELECT COUNT(*) FROM league_members m WHERE m.league_id = l.id) AS members FROM leagues l JOIN clubs c ON c.id = l.club_id ORDER BY l.id') as $r) {
            echo "  league #{$r['id']}: {$r['club']} / {$r['name']} ({$r['members']} members)\n";
        }
    }
    exit(0);
}

// Phase 2 expects the Phase 1 time migration to be done (times stored in UTC).
function utc_mode_on(): bool
{
    try {
        return v("SELECT value FROM settings WHERE scope_type = 'platform' AND scope_id = 0 AND name = 'time_utc'") === '1';
    } catch (Throwable $e) {
        return false;
    }
}
if (!$status && !in_array('--skip-utc-check', $args, true) && !utc_mode_on()) {
    exit("STOP: the Phase 1 time migration has not been applied on this database (time_utc is not on).\nFinish Phase 1 first (docs/PHASE1.md). Nothing was changed.\n");
}

// ---------------------------------------------------------------- step 1
if ($doSchema) {
    if (!table_exists('users') || !table_exists('seasons') || !table_exists('invites')) {
        exit("This does not look like a Hog Line database (users/seasons/invites missing). Nothing changed.\n");
    }
    if (!table_exists('clubs')) {
        ddl('create clubs', "CREATE TABLE clubs (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          name VARCHAR(120) NOT NULL,
          slug VARCHAR(60) NOT NULL,
          status ENUM('active','disabled') NOT NULL DEFAULT 'active',
          league_cap INT UNSIGNED NOT NULL DEFAULT 10,
          default_timezone VARCHAR(64) NOT NULL DEFAULT 'America/Chicago',
          time_format ENUM('12','24') NOT NULL DEFAULT '12',
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_clubs_slug (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    if (!table_exists('leagues')) {
        // With --apply off, clubs may not exist yet, so the dry run only reports.
        ddl('create leagues', "CREATE TABLE leagues (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          club_id INT UNSIGNED NOT NULL,
          name VARCHAR(120) NOT NULL,
          slug VARCHAR(60) NOT NULL,
          timezone VARCHAR(64) NOT NULL DEFAULT 'America/Chicago',
          status ENUM('active','archived') NOT NULL DEFAULT 'active',
          games_per_week TINYINT UNSIGNED NOT NULL DEFAULT 8,
          default_lock_time CHAR(5) NOT NULL DEFAULT '20:45',
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_leagues_club_slug (club_id, slug),
          CONSTRAINT fk_leagues_club FOREIGN KEY (club_id) REFERENCES clubs(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    if (!table_exists('league_members')) {
        ddl('create league_members', "CREATE TABLE league_members (
          id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
          user_id INT UNSIGNED NOT NULL,
          league_id INT UNSIGNED NOT NULL,
          joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          status ENUM('active','removed') NOT NULL DEFAULT 'active',
          UNIQUE KEY uq_members_user_league (user_id, league_id),
          KEY idx_members_league_user (league_id, user_id),
          CONSTRAINT fk_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
          CONSTRAINT fk_members_league FOREIGN KEY (league_id) REFERENCES leagues(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    foreach (['seasons', 'invites'] as $t) {
        if (!column_info($t, 'league_id')) {
            ddl("add $t.league_id (nullable for now)", "ALTER TABLE `$t` ADD COLUMN league_id INT UNSIGNED NULL AFTER id");
        }
    }
    echo $apply ? "Step 1 done. The old code keeps working; nothing has been moved yet.\n"
                : "Dry run: nothing changed. Add --apply to do it.\n";
    exit(0);
}

// ---------------------------------------------------------------- step 3
if ($doFinish) {
    foreach (['clubs', 'leagues', 'league_members'] as $t) {
        if (!table_exists($t)) {
            exit("Run --schema --apply first ($t is missing).\n");
        }
    }
    foreach (['seasons', 'invites'] as $t) {
        if (!column_info($t, 'league_id')) {
            exit("Run --schema --apply first ($t.league_id is missing).\n");
        }
    }
    // Sweep up anything created by old code since step 2.
    $default = q('SELECT id FROM leagues ORDER BY id LIMIT 1');
    if (!$default) {
        exit("No league exists yet. Run --apply (step 2) first.\n");
    }
    $defId = (int)$default[0]['id'];
    foreach (['seasons', 'invites'] as $t) {
        $n = (int)v("SELECT COUNT(*) FROM `$t` WHERE league_id IS NULL");
        if ($n) {
            echo "  $n $t row(s) without a league: attaching to league #$defId\n";
            if ($apply) {
                x("UPDATE `$t` SET league_id = ? WHERE league_id IS NULL", [$defId]);
            }
        }
    }
    $missing = (int)v("SELECT COUNT(*) FROM users u WHERE NOT EXISTS (SELECT 1 FROM league_members m WHERE m.user_id = u.id)");
    if ($missing) {
        echo "  $missing user(s) with no membership: adding them to league #$defId\n";
        if ($apply) {
            x("INSERT IGNORE INTO league_members (user_id, league_id) SELECT id, ? FROM users u WHERE NOT EXISTS (SELECT 1 FROM league_members m WHERE m.user_id = u.id)", [$defId]);
        }
    }
    foreach (['seasons', 'invites'] as $t) {
        $c = column_info($t, 'league_id');
        if ($c['IS_NULLABLE'] === 'YES') {
            if (!$apply) {
                echo "  would do: make $t.league_id NOT NULL\n";
            } else {
                ddl("make $t.league_id NOT NULL", "ALTER TABLE `$t` MODIFY league_id INT UNSIGNED NOT NULL");
            }
        }
    }
    if (!fk_exists('seasons', 'fk_seasons_league')) {
        ddl('seasons -> leagues link', 'ALTER TABLE seasons ADD CONSTRAINT fk_seasons_league FOREIGN KEY (league_id) REFERENCES leagues(id) ON DELETE CASCADE');
    }
    if (!fk_exists('invites', 'fk_invites_league')) {
        ddl('invites -> leagues link', 'ALTER TABLE invites ADD CONSTRAINT fk_invites_league FOREIGN KEY (league_id) REFERENCES leagues(id) ON DELETE CASCADE');
    }
    if (!index_exists('invites', 'idx_invites_league')) {
        ddl('index invites.league_id', 'ALTER TABLE invites ADD KEY idx_invites_league (league_id)');
    }
    if (!index_exists('seasons', 'uq_seasons_league_name')) {
        ddl('season names unique per league (add)', 'ALTER TABLE seasons ADD UNIQUE KEY uq_seasons_league_name (league_id, name)');
    }
    if (!index_exists('seasons', 'idx_seasons_league_active')) {
        ddl('index seasons (league, active)', 'ALTER TABLE seasons ADD KEY idx_seasons_league_active (league_id, is_active)');
    }
    if (index_exists('seasons', 'uq_seasons_name')) {
        ddl('season names unique per league (drop the old site-wide rule)', 'ALTER TABLE seasons DROP INDEX uq_seasons_name');
    }
    echo $apply ? "Step 3 done. Phase 2 migration complete.\n" : "Dry run: nothing changed. Add --apply to do it.\n";
    exit(0);
}

// ---------------------------------------------------------------- step 2
foreach (['clubs', 'leagues', 'league_members'] as $t) {
    if (!table_exists($t)) {
        exit("Run --schema --apply first ($t is missing).\n");
    }
}
foreach (['seasons', 'invites'] as $t) {
    if (!column_info($t, 'league_id')) {
        exit("Run --schema --apply first ($t.league_id is missing).\n");
    }
}

// Existing values to carry over: the platform time zone/format (Phase 1) or the config file.
$tz = (string)($config['app']['timezone'] ?? 'America/Chicago');
$fmt = '12';
if (table_exists('settings')) {
    try {
        foreach (q("SELECT name, value FROM settings WHERE scope_type = 'platform' AND scope_id = 0 AND name IN ('timezone','time_format')") as $r) {
            if ($r['name'] === 'timezone' && in_array($r['value'], DateTimeZone::listIdentifiers(), true)) {
                $tz = $r['value'];
            }
            if ($r['name'] === 'time_format' && $r['value'] === '24') {
                $fmt = '24';
            }
        }
    } catch (Throwable $e) {
        // Old two-column settings table: read it the old way.
        foreach (q("SELECT name, value FROM settings WHERE name IN ('timezone','time_format')") as $r) {
            if ($r['name'] === 'timezone' && in_array($r['value'], DateTimeZone::listIdentifiers(), true)) {
                $tz = $r['value'];
            }
            if ($r['name'] === 'time_format' && $r['value'] === '24') {
                $fmt = '24';
            }
        }
    }
}
$gpw = max(1, min(60, (int)($config['app']['games_per_week'] ?? 8)));
$lock = preg_match('/^\d{2}:\d{2}$/', (string)($config['app']['default_lock_time'] ?? '')) ? $config['app']['default_lock_time'] : '20:45';

$pdo->beginTransaction();
try {
    $clubId = v("SELECT id FROM clubs WHERE slug = 'st-paul'");
    if (!$clubId) {
        x("INSERT INTO clubs (name, slug, default_timezone, time_format) VALUES ('St. Paul Curling Club', 'st-paul', ?, ?)", [$tz, $fmt]);
        $clubId = (int)$pdo->lastInsertId();
        echo "  created club #$clubId St. Paul Curling Club (zone $tz, $fmt-hour clock)\n";
    } else {
        echo "  club st-paul already exists (#$clubId)\n";
    }
    $leagueId = v("SELECT id FROM leagues WHERE club_id = ? AND slug = 'metro'", [$clubId]);
    if (!$leagueId) {
        x("INSERT INTO leagues (club_id, name, slug, timezone, games_per_week, default_lock_time) VALUES (?, 'Metro League', 'metro', ?, ?, ?)", [$clubId, $tz, $gpw, $lock]);
        $leagueId = (int)$pdo->lastInsertId();
        echo "  created league #$leagueId Metro League ($gpw games per week, lock $lock)\n";
    } else {
        echo "  league metro already exists (#$leagueId)\n";
    }
    foreach (['seasons', 'invites'] as $t) {
        $n = x("UPDATE `$t` SET league_id = ? WHERE league_id IS NULL", [$leagueId]);
        echo "  $t attached to the league: $n\n";
    }
    $n = x('INSERT IGNORE INTO league_members (user_id, league_id) SELECT id, ? FROM users', [$leagueId]);
    echo "  members added: $n\n";

    // Checks before anything is committed.
    $bad = (int)v('SELECT COUNT(*) FROM seasons WHERE league_id IS NULL') + (int)v('SELECT COUNT(*) FROM invites WHERE league_id IS NULL');
    $users = (int)v('SELECT COUNT(*) FROM users');
    $members = (int)v('SELECT COUNT(*) FROM league_members WHERE league_id = ?', [$leagueId]);
    $actives = (int)v('SELECT COUNT(*) FROM seasons WHERE league_id = ? AND is_active = 1', [$leagueId]);
    echo sprintf("  check: rows without a league %d, users %d, members %d, active seasons %d\n", $bad, $users, $members, $actives);
    if ($bad || $members < $users || $actives > 1) {
        throw new RuntimeException('Checks failed; rolling back.');
    }
    if ($apply) {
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
    exit('FAILED, nothing changed: ' . $e->getMessage() . "\n");
}
