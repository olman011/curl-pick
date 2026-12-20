<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';
demo_block_guest();         // the demo's guest accounts cannot use this page

// "Download my data": the signed-in person's own information as one JSON file. POST only, with the password
// re-checked, so a borrowed or left-open session cannot quietly walk away with an account's details.
$user = require_login();
if (!is_post()) {
    redirect('/profile.php');
}
csrf_check();
if (($problem = reauth_problem($user, (string)($_POST['current_password'] ?? ''))) !== null) {
    flash($problem, 'error');
    redirect('/profile.php');
}
$data = member_export((int)$user['id']);
audit('account.export', 'platform', 0, 'user', (int)$user['id']);

$file = 'my-data-' . preg_replace('/[^a-z0-9]+/', '-', strtolower(platform_name())) . '-' . gmdate('Y-m-d') . '.json';
header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $file . '"');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
