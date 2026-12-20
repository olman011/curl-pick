<?php
declare(strict_types=1);

// Uptime check: answers 200 {"status":"ok"} when the site can reach its database, 503 otherwise. It reveals nothing
// else and sets no cookie. Point an uptime monitor (and ops/check-health.sh) at it.
const APP_NO_SESSION = true;
header('Content-Type: application/json');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
try {
    require __DIR__ . '/../src/bootstrap.php';
    db_value('SELECT 1 FROM users LIMIT 1');
    echo '{"status":"ok"}';
} catch (Throwable $e) {
    http_response_code(503);
    error_log('health check failed: ' . $e->getMessage());
    echo '{"status":"down"}';
}
