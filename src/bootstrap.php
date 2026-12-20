<?php
declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';

$configFile = APP_ROOT . '/config/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('Missing config/config.php - copy config/config.example.php and edit it.');
}

/** @var array $config */
$config = require $configFile;

date_default_timezone_set($config['app']['timezone']);

require APP_ROOT . '/src/db.php';
require APP_ROOT . '/src/settings.php';
require APP_ROOT . '/src/time.php';
require APP_ROOT . '/src/helpers.php';
require APP_ROOT . '/src/auth.php';
require APP_ROOT . '/src/access.php';
require APP_ROOT . '/src/league.php';
require APP_ROOT . '/src/mailer.php';
require APP_ROOT . '/src/themes.php';
require APP_ROOT . '/src/branding.php';
require APP_ROOT . '/src/ratelimit.php';
require APP_ROOT . '/src/privacy.php';
require APP_ROOT . '/src/retention.php';
require APP_ROOT . '/src/ops_checks.php';
require APP_ROOT . '/src/demo.php';

if (PHP_SAPI !== 'cli' && !defined('APP_NO_SESSION') && session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('hogline');
    session_start();
}

db_init($config['db']);
time_boot();
