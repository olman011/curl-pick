<?php
declare(strict_types=1);

/*
 * Phase 6: throttling for sign-in, password-reset requests, sign-up and password re-checks.
 *
 * Counters live in the rate_limits table (fixed windows). The key is stored as a hash, so no email address or IP
 * address sits in that table. If the table is missing (the Phase 6 migration has not run yet) or the database hiccups,
 * the throttle steps aside and logs the reason rather than locking everyone out.
 *
 * WHO IS THE VISITOR? Behind Cloudflare, REMOTE_ADDR is a Cloudflare address, and the real visitor is in the
 * CF-Connecting-IP header. That header is only believed when the connection itself comes from Cloudflare, from this
 * server, or from the local network (a tunnel or reverse proxy on the same machine); anyone else could write it
 * themselves. A request from the server itself that carries no such header (the uptime check, the test suite) is
 * not throttled at all.
 */

/** Cloudflare's published ranges (https://www.cloudflare.com/ips/). They change rarely; config 'app' => ['trusted_proxies' => [...]] adds more. */
const RL_CLOUDFLARE_RANGES = [
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
    '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
    '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
];

/** This machine and the local network: a proxy here is ours, so its forwarded header can be believed. */
const RL_LOCAL_RANGES = [
    '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '169.254.0.0/16',
    '::1/128', 'fc00::/7', 'fe80::/10',
];

function ip_normalize(string $ip): string
{
    $ip = trim($ip);
    if (stripos($ip, '::ffff:') === 0 && strpos($ip, '.') !== false) {
        $ip = substr($ip, 7);                       // an IPv4 address in IPv6 clothing
    }
    return $ip;
}

function ip_in_cidr(string $ip, string $cidr): bool
{
    [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
    $a = @inet_pton($ip);
    $b = @inet_pton((string)$net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) {
        return false;
    }
    $bits = $bits === null ? strlen($a) * 8 : (int)$bits;
    $bytes = intdiv($bits, 8);
    $rem = $bits % 8;
    if ($bytes > 0 && substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
        return false;
    }
    if ($rem === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $rem)) & 0xFF;
    return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
}

function ip_in_ranges(string $ip, array $ranges): bool
{
    foreach ($ranges as $cidr) {
        if (ip_in_cidr($ip, (string)$cidr)) {
            return true;
        }
    }
    return false;
}

/**
 * Who is on the other end?  ['ip' => string, 'via' => 'proxy'|'direct'|'local']
 *  proxy  = the real visitor, taken from CF-Connecting-IP on a connection from a trusted proxy
 *  direct = the connection's own address
 *  local  = this server talking to itself with no visitor address (not throttled)
 * $server is only a parameter so the tests can try many cases; the app calls it with no arguments.
 */
function client_address(?array $server = null): array
{
    static $cached = null;
    if ($server === null && $cached !== null) {
        return $cached;
    }
    $s = $server ?? $_SERVER;
    $remote = ip_normalize((string)($s['REMOTE_ADDR'] ?? ''));
    if ($remote === '' || @inet_pton($remote) === false) {
        $out = ['ip' => 'unknown', 'via' => 'direct'];
    } else {
        global $config;
        $extra = (array)($config['app']['trusted_proxies'] ?? []);
        $trusted = ip_in_ranges($remote, RL_LOCAL_RANGES) || ip_in_ranges($remote, RL_CLOUDFLARE_RANGES) || ip_in_ranges($remote, $extra);
        $header = ip_normalize((string)($s['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($trusted && $header !== '' && filter_var($header, FILTER_VALIDATE_IP)) {
            $out = ['ip' => $header, 'via' => 'proxy'];
        } elseif (ip_in_cidr($remote, '127.0.0.0/8') || $remote === '::1') {
            $out = ['ip' => $remote, 'via' => 'local'];
        } else {
            $out = ['ip' => $remote, 'via' => 'direct'];
        }
    }
    if ($server === null) {
        $cached = $out;
    }
    return $out;
}

function rate_limit_exempt(): bool
{
    return PHP_SAPI === 'cli' || client_address()['via'] === 'local';
}

function rate_key(string ...$parts): string
{
    return hash('sha256', implode('|', array_map(static fn($p) => strtolower(trim($p)), $parts)));
}

/** Count one event in a fixed window and return how many events the window now holds. 0 if the throttle is off or unavailable. */
function rate_limit_hit(string $bucket, string $key, int $windowSeconds): int
{
    if (rate_limit_exempt()) {
        return 0;
    }
    try {
        db_run(
            'INSERT INTO rate_limits (bucket, key_hash, window_start, hits) VALUES (?, ?, UTC_TIMESTAMP(), 1)
             ON DUPLICATE KEY UPDATE
               hits = IF(window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND), 1, hits + 1),
               window_start = IF(window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND), UTC_TIMESTAMP(), window_start)',
            [$bucket, $key, $windowSeconds, $windowSeconds]
        );
        return (int)db_value('SELECT hits FROM rate_limits WHERE bucket = ? AND key_hash = ?', [$bucket, $key]);
    } catch (Throwable $e) {
        error_log('rate limit unavailable: ' . $e->getMessage());
        return 0;
    }
}

/**
 * Seconds until this counter frees up if it already holds $max events in its window, else 0. Does not count anything.
 */
function rate_limit_blocked_for(string $bucket, string $key, int $max, int $windowSeconds): int
{
    if (rate_limit_exempt()) {
        return 0;
    }
    try {
        $row = db_one(
            'SELECT hits, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), DATE_ADD(window_start, INTERVAL ? SECOND)) AS left_s
             FROM rate_limits WHERE bucket = ? AND key_hash = ?',
            [$windowSeconds, $bucket, $key]
        );
    } catch (Throwable $e) {
        error_log('rate limit unavailable: ' . $e->getMessage());
        return 0;
    }
    if (!$row || (int)$row['hits'] < $max || (int)$row['left_s'] <= 0) {
        return 0;
    }
    return (int)$row['left_s'];
}

function rate_limit_clear(string $bucket, string $key): void
{
    if (rate_limit_exempt()) {
        return;
    }
    try {
        db_run('DELETE FROM rate_limits WHERE bucket = ? AND key_hash = ?', [$bucket, $key]);
    } catch (Throwable $e) {
        error_log('rate limit unavailable: ' . $e->getMessage());
    }
}

/** Remove counters whose window ended long ago. Returns how many rows went. */
function rate_limit_sweep(int $olderThanSeconds = 86400): int
{
    try {
        return db_run('DELETE FROM rate_limits WHERE window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)', [$olderThanSeconds])->rowCount();
    } catch (Throwable $e) {
        return 0;
    }
}

function rate_wait_text(int $seconds): string
{
    $m = (int)ceil($seconds / 60);
    return $m <= 1 ? 'about a minute' : "about $m minutes";
}

/* ---- the limits, in one place ---------------------------------------------------------------------------- */

const RL_LOGIN_WINDOW = 900;         // 15 minutes
const RL_LOGIN_PAIR_MAX = 6;         // wrong passwords for one email from one address
const RL_LOGIN_IP_MAX = 30;          // wrong passwords from one address, any email
const RL_LOGIN_EMAIL_MAX = 40;       // wrong passwords for one email from anywhere (an hour's window; see below)
const RL_LOGIN_EMAIL_WINDOW = 3600;
const RL_RESET_IP_MAX = 10;          // reset requests per address per hour
const RL_RESET_EMAIL_MAX = 3;        // reset requests per email per hour
const RL_RESET_WINDOW = 3600;
const RL_SIGNUP_IP_MAX = 12;         // account-creation attempts per address per hour
const RL_SIGNUP_WINDOW = 3600;
const RL_REAUTH_MAX = 8;             // wrong "current password" entries per signed-in account per 15 minutes

/** Seconds the person must wait before another sign-in attempt, or 0 if they may try. */
function throttle_login_wait(string $email): int
{
    $ip = client_address()['ip'];
    $e = strtolower(trim($email));
    return max(
        rate_limit_blocked_for('login_pair', rate_key($ip, $e), RL_LOGIN_PAIR_MAX, RL_LOGIN_WINDOW),
        rate_limit_blocked_for('login_ip', rate_key($ip), RL_LOGIN_IP_MAX, RL_LOGIN_WINDOW),
        rate_limit_blocked_for('login_email', rate_key($e), RL_LOGIN_EMAIL_MAX, RL_LOGIN_EMAIL_WINDOW)
    );
}

function throttle_login_failed(string $email): void
{
    $ip = client_address()['ip'];
    $e = strtolower(trim($email));
    rate_limit_hit('login_pair', rate_key($ip, $e), RL_LOGIN_WINDOW);
    rate_limit_hit('login_ip', rate_key($ip), RL_LOGIN_WINDOW);
    rate_limit_hit('login_email', rate_key($e), RL_LOGIN_EMAIL_WINDOW);
}

/** A good sign-in forgets that address's misses for that email. The per-address and per-email totals keep counting. */
function throttle_login_ok(string $email): void
{
    rate_limit_clear('login_pair', rate_key(client_address()['ip'], strtolower(trim($email))));
}

/** Count a password-reset request. False means "over the limit: do nothing, but answer the same as always". */
function throttle_reset_allowed(string $email): bool
{
    $ip = client_address()['ip'];
    $byIp = rate_limit_hit('reset_ip', rate_key($ip), RL_RESET_WINDOW);
    $byEmail = rate_limit_hit('reset_email', rate_key(strtolower(trim($email))), RL_RESET_WINDOW);
    return $byIp <= RL_RESET_IP_MAX && $byEmail <= RL_RESET_EMAIL_MAX;
}

/** Count an account-creation attempt. False = over the limit. */
function throttle_signup_allowed(): bool
{
    return rate_limit_hit('signup_ip', rate_key(client_address()['ip']), RL_SIGNUP_WINDOW) <= RL_SIGNUP_IP_MAX;
}

function throttle_reauth_wait(int $userId): int
{
    return rate_limit_blocked_for('reauth_user', rate_key((string)$userId), RL_REAUTH_MAX, RL_LOGIN_WINDOW);
}

function throttle_reauth_failed(int $userId): void
{
    rate_limit_hit('reauth_user', rate_key((string)$userId), RL_LOGIN_WINDOW);
}

function throttle_reauth_ok(int $userId): void
{
    rate_limit_clear('reauth_user', rate_key((string)$userId));
}
