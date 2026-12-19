<?php
declare(strict_types=1);

/*
 * Tries to send one test email with the site's own mail settings and prints exactly what went wrong.
 *   sudo -u www-data php bin/test_mail.php you@example.com
 * Prints the host, port and encryption in use (never the password).
 */
if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}
require __DIR__ . '/../src/bootstrap.php';

$to = (string)($argv[1] ?? '');
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    exit("Usage: php bin/test_mail.php you@example.com\n");
}
echo 'PHP ' . PHP_VERSION . ', OpenSSL ' . (defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : 'not loaded') . "\n";
echo 'Mail configured: ' . (mail_is_configured() ? 'yes' : 'NO (host, username or password missing, or mail.enabled is false)') . "\n";
echo 'Host ' . config('mail.host') . ', port ' . config('mail.port') . ', encryption ' . (config('mail.encryption') ?? 'tls') . ', user ' . config('mail.username') . "\n";
$r = send_mail($to, 'Test', 'Test email from ' . platform_name(), "If you can read this, outgoing email works.\n");
echo $r['ok'] ? "SENT. Check the inbox (and spam) of $to.\n" : 'FAILED: ' . $r['error'] . "\n";
