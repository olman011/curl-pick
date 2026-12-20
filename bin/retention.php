<?php
declare(strict_types=1);

/*
 * Nightly retention job (Phase 6).
 *
 *   php bin/retention.php            report what would happen; changes nothing
 *   php bin/retention.php --apply    do it
 *
 * Removes the weekly pick detail of seasons that are outside the keep window (the current season plus a number of
 * prior ones; Admin > Privacy & retention) AND closed with their final results saved. It deletes nothing unless
 * trimming is switched on in that same screen, so a first --apply is safe: it only sweeps expired reset links and
 * old throttle counters. Run it by hand a few times with no flag before switching trimming on.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}
require __DIR__ . '/../src/bootstrap.php';

$apply = in_array('--apply', array_slice($argv, 1), true);
echo '== Retention ' . ($apply ? '(apply)' : '(dry run)') . ' ' . gmdate('Y-m-d H:i') . " UTC ==\n";
try {
    $r = retention_run($apply);
} catch (Throwable $e) {
    fwrite(STDERR, 'Retention failed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo implode("\n", $r['lines']) . "\n";
if (!$apply) {
    echo "Dry run: nothing changed. Add --apply to run it for real.\n";
}
