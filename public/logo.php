<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

/* Serves a club's logo. Logos live outside the web root and are only ever read through this script,
   so an uploaded file can never be run as code. The file name comes from the database, never from the URL. */
session_write_close();
$clubId = (int)($_GET['c'] ?? 0);
$name = $clubId > 0 ? (club_settings($clubId)['logo'] ?? '') : '';
$path = brand_logo_dir() . '/' . $name;
if (!preg_match('/^[0-9a-f]{32}\.png$/', $name) || !is_file($path)) {
    http_response_code(404);
    exit;
}
header_remove('Pragma');
header_remove('Expires');
header('Content-Type: image/png');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'");
header('Cache-Control: public, max-age=86400');
header('Content-Length: ' . filesize($path));
readfile($path);
