<?php
declare(strict_types=1);

/*
 * Send one plain-text alert email through the app's own mail settings. Used by ops/check-health.sh.
 *
 *   php bin/alert.php you@example.com "Subject" "Body text"
 *
 * Exit 0 sent, 2 mail is not configured, 1 it failed. Never prints the mail password.
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}
require __DIR__ . '/../src/bootstrap.php';

[$to, $subject, $body] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];
if (!filter_var($to, FILTER_VALIDATE_EMAIL) || $subject === '' || $body === '') {
    fwrite(STDERR, "Usage: php bin/alert.php address \"Subject\" \"Body\"\n");
    exit(1);
}
if (!mail_is_configured()) {
    fwrite(STDERR, "Mail is not configured (no 'mail' block in config/config.php).\n");
    exit(2);
}
$r = send_mail($to, 'Server alert', $subject, $body);
if (!$r['ok']) {
    fwrite(STDERR, 'Alert email failed: ' . (string)($r['error'] ?? 'unknown error') . "\n");
    exit(1);
}
echo "Alert sent.\n";
