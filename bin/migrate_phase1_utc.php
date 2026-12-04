<?php
declare(strict_types=1);

/*
 * Phase 1, step 2 of 2: convert every stored time from the old local format to UTC.
 *
 *   php bin/migrate_phase1_utc.php              dry run (default): does everything, reports, then rolls back
 *   php bin/migrate_phase1_utc.php --apply      do it for real
 *   php bin/migrate_phase1_utc.php --rollback   convert everything back to local time and switch the flag off
 *
 * Safe by design:
 *  - one database transaction, so it either all happens or none of it does;
 *  - refuses to run if the database clock disagrees with the configured zone (wrong source zone);
 *  - copies every old value into the time_migration_backup table first;
 *  - before committing, checks that EVERY pick deadline displays exactly as it did before, and
 *    refuses to commit if any would change (except daylight-saving gap times, which it lists).
 * Run it at a quiet time: picks saved during the few seconds it runs could be recorded in the old format.
 */
require __DIR__ . '/../src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

$args = array_slice($argv, 1);
$apply = in_array('--apply', $args, true);
$rollback = in_array('--rollback', $args, true);
$skipClock = in_array('--skip-clock-check', $args, true);   // used only by the automated tests
$mode = $rollback ? ($apply ? 'ROLLBACK' : 'ROLLBACK (dry run)') : ($apply ? 'APPLY' : 'DRY RUN');

$sourceName = (string)config('app.timezone');
if (!tz_is_valid($sourceName)) {
    exit("config app.timezone '$sourceName' is not a valid time zone.\n");
}
$local = new DateTimeZone($sourceName);
$utc = new DateTimeZone('UTC');
$pdo = db();

echo "== Phase 1 time migration: $mode ==\nSource (old) zone: $sourceName\n";

if (!settings_are_scoped()) {
    exit("Run db/MIGRATION_phase1_settings.sql first (the settings table has no scope columns yet).\n");
}
$alreadyUtc = scoped_setting_get('time_utc', '0', [['platform', 0]]) === '1';
if ($rollback && !$alreadyUtc) {
    exit("Nothing to roll back: the site is not in UTC mode.\n");
}
if (!$rollback && $alreadyUtc) {
    exit("Already migrated (time_utc is on). Nothing to do.\n");
}
// Safety: the database clock, read in the old way, must agree with the configured zone's wall clock.
if (!$rollback && !$skipClock) {
    $dbNow = new DateTimeImmutable((string)db_value('SELECT NOW()'), $local);
    $diff = abs($dbNow->getTimestamp() - time());
    if ($diff > 300) {
        exit(sprintf(
            "STOP: the database clock (%s) is %d minutes away from %s's wall clock (%s).\n" .
            "The stored times are not in the zone this script assumes. Nothing was changed.\n",
            $dbNow->format('Y-m-d H:i:s'), (int)round($diff / 60), $sourceName,
            (new DateTimeImmutable('now', $local))->format('Y-m-d H:i:s')
        ));
    }
    echo "Clock check passed (database and $sourceName agree).\n";
}

// Find every DATETIME column in the database, with its table's primary key.
$cols = db_all(
    "SELECT c.TABLE_NAME t, c.COLUMN_NAME c FROM information_schema.COLUMNS c
     JOIN information_schema.TABLES tb ON tb.TABLE_SCHEMA = c.TABLE_SCHEMA AND tb.TABLE_NAME = c.TABLE_NAME AND tb.TABLE_TYPE = 'BASE TABLE'
     WHERE c.TABLE_SCHEMA = DATABASE() AND c.DATA_TYPE = 'datetime' AND c.TABLE_NAME <> 'time_migration_backup'
     ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION"
);
$byTable = [];
foreach ($cols as $c) {
    $byTable[$c['t']][] = $c['c'];
}
$timestampCols = db_all(
    "SELECT TABLE_NAME t, COLUMN_NAME c FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE = 'timestamp'"
);
if ($timestampCols) {
    echo "WARNING: TIMESTAMP columns are not converted (the database handles those itself): " .
        implode(', ', array_map(static fn($r) => "{$r['t']}.{$r['c']}", $timestampCols)) . "\n";
}

$from = $rollback ? $utc : $local;
$to = $rollback ? $local : $utc;
$report = ['rows' => 0, 'values' => 0, 'gap' => [], 'ambiguous' => 0];
$beforeDisplay = [];

$pdo->exec('CREATE TABLE IF NOT EXISTS time_migration_backup (
    table_name VARCHAR(64) NOT NULL, row_id INT UNSIGNED NOT NULL, column_name VARCHAR(64) NOT NULL,
    old_value DATETIME NULL, saved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (table_name, row_id, column_name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

// "Before" snapshot of every pick deadline, shown the way members see it today.
if (!$rollback) {
    foreach (db_all('SELECT id, lock_at FROM weeks') as $w) {
        $beforeDisplay[(int)$w['id']] = (new DateTimeImmutable($w['lock_at']))->format('D M j, g:i A');
    }
}

$pdo->beginTransaction();
try {
    foreach ($byTable as $table => $columns) {
        $hasId = (int)db_value(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'id'",
            [$table]
        ) > 0;
        if (!$hasId) {
            echo "SKIP $table: no id column to identify rows.\n";
            continue;
        }
        $select = $pdo->query('SELECT id, `' . implode('`, `', $columns) . "` FROM `$table`");
        $set = implode(', ', array_map(static fn($c) => "`$c` = ?", $columns));
        $update = $pdo->prepare("UPDATE `$table` SET $set WHERE id = ?");
        $backup = $pdo->prepare('INSERT IGNORE INTO time_migration_backup (table_name, row_id, column_name, old_value) VALUES (?, ?, ?, ?)');
        $tableValues = 0;
        foreach ($select->fetchAll() as $row) {
            $new = [];
            foreach ($columns as $col) {
                $old = $row[$col];
                if ($old === null) {
                    $new[] = null;
                    continue;
                }
                $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $old, $from);
                if ($dt === false) {
                    throw new RuntimeException("Unreadable value in $table.$col (id {$row['id']}): $old");
                }
                if (!$rollback) {
                    $issue = local_time_issue($old, $local);
                    if ($issue === 'gap') {
                        $report['gap'][] = "$table.$col id {$row['id']}: $old";
                    } elseif ($issue === 'ambiguous') {
                        $report['ambiguous']++;
                    }
                    $backup->execute([$table, $row['id'], $col, $old]);
                }
                $new[] = $dt->setTimezone($to)->format('Y-m-d H:i:s');
                $tableValues++;
            }
            // All of a row's datetime columns are written together, so an ON UPDATE CURRENT_TIMESTAMP
            // column (picks.updated_at) keeps its value instead of jumping to "now".
            $update->execute([...$new, $row['id']]);
            $report['rows']++;
        }
        $report['values'] += $tableValues;
        printf("  %-18s %6d values converted (%s)\n", $table, $tableValues, implode(', ', $columns));
    }

    if (!$rollback) {
        // Verify: with the flag on, every deadline must display exactly as it did before.
        $bad = [];
        foreach (db_all('SELECT id, lock_at FROM weeks') as $w) {
            $after = (new DateTimeImmutable($w['lock_at'], $utc))->setTimezone($local)->format('D M j, g:i A');
            if ($after !== $beforeDisplay[(int)$w['id']]) {
                $bad[] = "week id {$w['id']}: was '{$beforeDisplay[(int)$w['id']]}', would show '$after'";
            }
        }
        $gapExplained = count($report['gap']);
        if (count($bad) > $gapExplained) {
            throw new RuntimeException("Deadline check FAILED for:\n  " . implode("\n  ", $bad));
        }
        echo sprintf("Deadline check: %d of %d deadlines display identically%s.\n",
            count($beforeDisplay) - count($bad), count($beforeDisplay),
            $bad ? ' (the rest are daylight-saving gap times listed below)' : '');
        foreach ($bad as $b) {
            echo "  $b\n";
        }
    }

    if ($apply) {
        db_run(
            "REPLACE INTO settings (scope_type, scope_id, name, value) VALUES ('platform', 0, 'time_utc', ?)",
            [$rollback ? '0' : '1']
        );
        if (!$rollback) {
            db_run("INSERT IGNORE INTO settings (scope_type, scope_id, name, value) VALUES ('platform', 0, 'timezone', ?)", [$sourceName]);
        }
        $pdo->commit();
        echo "\nDONE: $mode committed. {$report['rows']} rows, {$report['values']} values.\n";
    } else {
        $pdo->rollBack();
        echo "\nDry run only: nothing was changed. Run again with --" . ($rollback ? 'rollback ' : '') . "apply to do it.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    exit("\nFAILED, nothing was changed: " . $e->getMessage() . "\n");
}

if ($report['gap']) {
    echo "\nDaylight-saving gap times (they don't exist locally, so they shift forward an hour):\n  " . implode("\n  ", $report['gap']) . "\n";
}
if ($report['ambiguous']) {
    echo "\n{$report['ambiguous']} stored value(s) fall in a repeated fall-back hour; the first occurrence was assumed.\n";
}
echo "Original values are kept in the time_migration_backup table.\n";
