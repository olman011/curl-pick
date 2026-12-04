<?php
declare(strict_types=1);
// Daylight-saving and time-zone unit tests. No database needed.  Run: php tests/tz_test.php
$tmp = sys_get_temp_dir() . '/tz_test_' . getmypid();
mkdir($tmp . '/config', 0777, true);
file_put_contents($tmp . '/config/config.php', "<?php return ['app' => ['timezone' => 'America/Chicago']];");
define('APP_ROOT', $tmp);
register_shutdown_function(static function () use ($tmp) { @unlink($tmp . '/config/config.php'); @rmdir($tmp . '/config'); @rmdir($tmp); });
$GLOBALS['__settings'] = [];
function scoped_setting_get(string $name, ?string $default = null, ?array $chain = null): ?string { return $GLOBALS['__settings'][$name] ?? $default; }
require __DIR__ . '/../src/time.php';
require __DIR__ . '/../src/helpers.php';

$pass = $fail = 0;
function t(string $name, $got, $want): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok    $name\n"; }
    else { $fail++; echo "  FAIL  $name\n        got  " . var_export($got, true) . "\n        want " . var_export($want, true) . "\n"; }
}
function setup(string $zone, string $format = '12'): void {
    $GLOBALS['__settings'] = ['time_utc' => '1', 'timezone' => $zone, 'time_format' => $format];
    // time_is_utc caches in a static; tests always run in utc mode, so that is fine.
}
function store(string $local, ?string &$issue = null): string { return local_to_db($local, $issue); }
function show(string $stored): string { return fmt_datetime($stored); }

echo "Central: ordinary weeks, winter and summer\n";
setup('America/Chicago');
t('8:45 PM in winter is 02:45 UTC next day', store('2026-12-02 20:45:00'), '2026-12-03 02:45:00');
t('8:45 PM in summer is 01:45 UTC next day', store('2026-07-15 20:45:00'), '2026-07-16 01:45:00');
t('winter deadline displays as typed, zone named', show('2026-12-03 02:45:00'), 'Wed Dec 2, 8:45 PM CT');
t('summer deadline displays as typed, zone named', show('2026-07-16 01:45:00'), 'Wed Jul 15, 8:45 PM CT');
t('lock input shows local HH:MM', lock_time_for_input('2026-07-16 01:45:00'), '20:45');

echo "Central: spring forward (Sun 2026-03-08, 2:00 AM jumps to 3:00 AM)\n";
t('1:59 AM exists, still CST', store('2026-03-08 01:59:00', $i), '2026-03-08 07:59:00'); t('  no issue', $i, null);
t('2:30 AM does not exist -> 3:30 AM CDT', store('2026-03-08 02:30:00', $i), '2026-03-08 08:30:00'); t('  flagged as gap', $i, 'gap');
t('3:00 AM is fine', store('2026-03-08 03:00:00', $i), '2026-03-08 08:00:00'); t('  no issue', $i, null);
t('a Sunday 8:45 PM game lock after the change is CDT', store('2026-03-08 20:45:00'), '2026-03-09 01:45:00');
t('the Saturday before it is CST', store('2026-03-07 20:45:00'), '2026-03-08 02:45:00');

echo "Central: fall back (Sun 2026-11-01, 2:00 AM falls to 1:00 AM)\n";
t('1:30 AM happens twice -> first (CDT)', store('2026-11-01 01:30:00', $i), '2026-11-01 06:30:00'); t('  flagged as ambiguous', $i, 'ambiguous');
t('both occurrences display as 1:30 AM', [show('2026-11-01 06:30:00'), show('2026-11-01 07:30:00')], ['Sun Nov 1, 1:30 AM CT', 'Sun Nov 1, 1:30 AM CT']);
t('12:59 AM is unambiguous', store('2026-11-01 00:59:00', $i), '2026-11-01 05:59:00'); t('  no issue', $i, null);
t('2:00 AM is unambiguous CST', store('2026-11-01 02:00:00', $i), '2026-11-01 08:00:00'); t('  no issue', $i, null);
t('Sunday 8:45 PM after fall back is CST', store('2026-11-01 20:45:00'), '2026-11-02 02:45:00');

echo "Round trip: every week of a year, 8:45 PM local always displays as 8:45 PM\n";
$bad = 0;
for ($d = new DateTimeImmutable('2026-01-01'); $d < new DateTimeImmutable('2027-01-01'); $d = $d->modify('+1 day')) {
    $stored = store($d->format('Y-m-d') . ' 20:45:00');
    if (!str_contains(show($stored), '8:45 PM CT') || lock_time_for_input($stored) !== '20:45') { $bad++; }
}
t('365 days round-trip cleanly', $bad, 0);

echo "Other zones the platform must support\n";
setup('America/Toronto');
t('Toronto winter 8:45 PM = 01:45 UTC', store('2026-12-02 20:45:00'), '2026-12-03 01:45:00');
t('Toronto displays ET', show('2026-12-03 01:45:00'), 'Wed Dec 2, 8:45 PM ET');
setup('America/Regina');
t('Regina has no daylight time: summer 8:45 PM = 02:45 UTC', store('2026-07-15 20:45:00'), '2026-07-16 02:45:00');
t('Regina winter 8:45 PM = 02:45 UTC (same offset all year)', store('2026-12-02 20:45:00'), '2026-12-03 02:45:00');
t('Regina has no gap on the US spring-forward Sunday', (function () { store('2026-03-08 02:30:00', $i); return $i; })(), null);
setup('America/Vancouver');   // BC's rules have been changing, so check the round trip rather than a fixed offset
$stored = store('2026-12-02 20:45:00');
t('Vancouver 8:45 PM round-trips', [str_contains(show($stored), '8:45 PM'), lock_time_for_input($stored)], [true, '20:45']);
t('Vancouver offset matches the tz database', $stored, (new DateTimeImmutable('2026-12-02 20:45:00', new DateTimeZone('America/Vancouver')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
setup('America/Halifax');
t('Halifax displays AT', show('2026-12-03 00:45:00'), 'Wed Dec 2, 8:45 PM AT');
setup('America/St_Johns');
t('St. John\'s is UTC-3:30 in winter: 8:45 PM = 00:15 UTC', store('2026-12-02 20:45:00'), '2026-12-03 00:15:00');
t('St. John\'s displays NT', show('2026-12-03 00:15:00'), 'Wed Dec 2, 8:45 PM NT');
t('St. John\'s summer (UTC-2:30): 8:45 PM = 23:15 UTC', store('2026-07-15 20:45:00'), '2026-07-15 23:15:00');

echo "Display options\n";
setup('America/Chicago', '24');
t('24-hour display', show('2026-12-03 02:45:00'), 'Wed Dec 2, 20:45 CT');
t('24-hour clock label', fmt_clock('20:45'), '20:45');
setup('America/Chicago');
t('12-hour clock label', fmt_clock('20:45'), '8:45 PM');
t('a joined-at datetime shows the LOCAL date (10 PM Dec 2 Central is Dec 3 UTC)', fmt_date('2026-12-03 04:00:00'), 'Wed Dec 2, 2026');
t('a plain game date is never shifted', fmt_date('2026-12-02'), 'Wed Dec 2, 2026');

echo "Input checks\n";
$threw = false; try { lock_at_from_local('12/02/2026', '8:45pm'); } catch (InvalidArgumentException $e) { $threw = true; }
t('rejects a badly formatted date/time', $threw, true);
t('accepts HH:MM without seconds', lock_at_from_local('2026-12-02', '20:45'), '2026-12-03 02:45:00');
t('zone validation', [tz_is_valid('America/Winnipeg'), tz_is_valid('Mars/Base'), tz_is_valid('')], [true, false, false]);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
