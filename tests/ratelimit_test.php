<?php
declare(strict_types=1);
// Unit tests for who-is-the-visitor logic (no database, no server). Run through tests/run.sh or: php tests/ratelimit_test.php
$config = ['app' => []];
require __DIR__ . '/../src/ratelimit.php';

$pass = $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $name\n"; } else { $fail++; echo "  FAIL  $name $detail\n"; }
}
function addr(string $remote, ?string $header = null): array
{
    $s = ['REMOTE_ADDR' => $remote];
    if ($header !== null) { $s['HTTP_CF_CONNECTING_IP'] = $header; }
    return client_address($s);
}

echo "address ranges\n";
check('v4 /20 inside', ip_in_cidr('173.245.50.1', '173.245.48.0/20'));
check('v4 /20 just outside', !ip_in_cidr('173.245.64.1', '173.245.48.0/20'));
check('v4 /13 inside', ip_in_cidr('104.23.255.255', '104.16.0.0/13'));
check('v4 /13 outside', !ip_in_cidr('104.24.0.1', '104.16.0.0/13'));
check('v4 /15 inside', ip_in_cidr('162.159.1.1', '162.158.0.0/15'));
check('v6 /32 inside', ip_in_cidr('2606:4700:1::1', '2606:4700::/32'));
check('v6 /32 outside', !ip_in_cidr('2606:4701::1', '2606:4700::/32'));
check('v6 /29 inside', ip_in_cidr('2a06:98c7::1', '2a06:98c0::/29'));
check('v6 /29 outside', !ip_in_cidr('2a06:98c8::1', '2a06:98c0::/29'));
check('a v4 address is never inside a v6 range', !ip_in_cidr('1.2.3.4', '2606:4700::/32'));
check('garbage is never inside', !ip_in_cidr('not-an-ip', '10.0.0.0/8'));
$allOk = true;
foreach (array_merge(RL_CLOUDFLARE_RANGES, RL_LOCAL_RANGES) as $cidr) {
    $allOk = $allOk && ip_in_cidr(explode('/', $cidr)[0], $cidr);
}
check('every listed range parses and contains its own start', $allOk);

echo "who is the visitor\n";
$a = addr('127.0.0.1', '203.0.113.9');
check('the server itself with a visitor header: the visitor', $a === ['ip' => '203.0.113.9', 'via' => 'proxy'], json_encode($a));
$a = addr('127.0.0.1');
check('the server itself with no header: local (not throttled)', $a['via'] === 'local', json_encode($a));
$a = addr('::1');
check('IPv6 loopback with no header: local', $a['via'] === 'local', json_encode($a));
$a = addr('::ffff:127.0.0.1');
check('IPv4-in-IPv6 loopback: local', $a['via'] === 'local', json_encode($a));
$a = addr('104.16.1.1', '198.51.100.7');
check('Cloudflare edge with a visitor header: the visitor', $a === ['ip' => '198.51.100.7', 'via' => 'proxy'], json_encode($a));
$a = addr('2606:4700::1234', '2001:db8::5');
check('Cloudflare IPv6 edge with an IPv6 visitor', $a === ['ip' => '2001:db8::5', 'via' => 'proxy'], json_encode($a));
$a = addr('104.16.1.1');
check('Cloudflare edge with NO header: the edge itself, throttled as one (and flagged on the system page)', $a === ['ip' => '104.16.1.1', 'via' => 'direct'], json_encode($a));
$a = addr('8.8.8.8', '1.2.3.4');
check('a stranger claiming to be someone else is not believed', $a === ['ip' => '8.8.8.8', 'via' => 'direct'], json_encode($a));
$a = addr('8.8.8.8');
check('a stranger with no header: their own address', $a === ['ip' => '8.8.8.8', 'via' => 'direct'], json_encode($a));
$a = addr('192.168.1.20', '203.0.113.9');
check('a proxy on the local network is trusted', $a === ['ip' => '203.0.113.9', 'via' => 'proxy'], json_encode($a));
$a = addr('192.168.1.20');
check('a LAN device with no header: its own address, throttled', $a === ['ip' => '192.168.1.20', 'via' => 'direct'], json_encode($a));
$a = addr('127.0.0.1', 'garbage');
check('a malformed header is ignored', $a['via'] === 'local', json_encode($a));
$a = addr('127.0.0.1', "1.2.3.4, 5.6.7.8");
check('a list in the header is ignored, not guessed at', $a['via'] === 'local', json_encode($a));
$a = addr('', '1.2.3.4');
check('no connection address at all: unknown, throttled together', $a === ['ip' => 'unknown', 'via' => 'direct'], json_encode($a));
$config['app']['trusted_proxies'] = ['203.0.113.0/24'];
$a = addr('203.0.113.5', '198.51.100.7');
check('a proxy added in config is trusted', $a === ['ip' => '198.51.100.7', 'via' => 'proxy'], json_encode($a));
$config['app']['trusted_proxies'] = [];

echo "keys\n";
check('keys are fixed-length hashes', strlen(rate_key('a@b.c', '1.2.3.4')) === 64);
check('keys ignore case and spaces', rate_key(' A@B.c ') === rate_key('a@b.c'));
check('different inputs give different keys', rate_key('a') !== rate_key('b'));
check('no address appears in a key', strpos(rate_key('a@b.c'), '@') === false);
check('wait text rounds up', rate_wait_text(61) === 'about 2 minutes' && rate_wait_text(5) === 'about a minute');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
