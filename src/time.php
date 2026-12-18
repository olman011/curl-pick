<?php
declare(strict_types=1);

/*
 * Time handling.
 *
 * Two modes, chosen by the platform setting `time_utc`:
 *   legacy (not set / 0)  Times are stored as Central-style local strings, exactly as before Phase 1.
 *   utc    (1)            Every stored instant is UTC, the database session runs in UTC, and the
 *                         app converts to the league's IANA time zone when it shows or accepts a time.
 * The code works in both, so it can be deployed first and bin/migrate_phase1_utc.php flips the
 * switch afterwards, in one transaction.
 *
 * Daylight-saving rules for a local time an admin types (applied by local_to_db):
 *   - A time that does not exist (clocks spring forward, e.g. 2:30 AM) becomes the same wall time
 *     after the jump (3:30 AM), and the admin is told.
 *   - A time that happens twice (clocks fall back, e.g. 1:30 AM) means its FIRST occurrence
 *     (still daylight time), and the admin is told.
 *   Game dates (DATE columns) are local calendar dates and are never converted.
 */

function time_is_utc(): bool
{
    static $utc = null;
    if ($utc === null) {
        $utc = scoped_setting_get('time_utc', '0', [['platform', 0]]) === '1';
    }
    return $utc;
}

/** Called once from bootstrap, after the database connection exists. */
function time_boot(): void
{
    if (time_is_utc()) {
        db()->exec("SET time_zone = '+00:00'");
        date_default_timezone_set('UTC');
    }
}

function tz_is_valid(string $name): bool
{
    return $name !== '' && in_array($name, DateTimeZone::listIdentifiers(), true);
}

/** Zones clubs are most likely to need, shown first in every zone dropdown. */
function common_timezones(): array
{
    return [
        'America/Chicago' => 'Central (Chicago, Winnipeg)', 'America/New_York' => 'Eastern (New York)',
        'America/Toronto' => 'Eastern (Toronto)', 'America/Denver' => 'Mountain (Denver)',
        'America/Edmonton' => 'Mountain (Edmonton)', 'America/Phoenix' => 'Arizona (no daylight time)',
        'America/Regina' => 'Saskatchewan (no daylight time)', 'America/Los_Angeles' => 'Pacific (Los Angeles)',
        'America/Vancouver' => 'Pacific (Vancouver)', 'America/Anchorage' => 'Alaska',
        'America/Halifax' => 'Atlantic (Halifax)', 'America/St_Johns' => 'Newfoundland (UTC-3:30)',
    ];
}

/** The <option> list for a time zone dropdown: common zones first, then every other zone. */
function timezone_options_html(string $selected): string
{
    $common = common_timezones();
    $out = '';
    foreach ($common as $id => $label) {
        $out .= '<option value="' . h($id) . '"' . ($id === $selected ? ' selected' : '') . '>' . h($label) . ' &mdash; ' . h($id) . '</option>';
    }
    if ($selected !== '' && !isset($common[$selected])) {
        $out .= '<option value="' . h($selected) . '" selected>' . h($selected) . '</option>';
    }
    $out .= '<optgroup label="All other zones">';
    foreach (DateTimeZone::listIdentifiers() as $id) {
        if (!isset($common[$id]) && $id !== $selected) {
            $out .= '<option value="' . h($id) . '">' . h($id) . '</option>';
        }
    }
    return $out . '</optgroup>';
}

/** The IANA zone name members see: the current league's own zone; the platform value when there is no league (signed out, scripts). */
function league_timezone_name(): string
{
    $config = (string)config('app.timezone');
    if (!time_is_utc()) {
        return $config;   // legacy mode: the config zone is the single source of truth
    }
    $leagueZone = function_exists('current_league') ? (string)(current_league()['timezone'] ?? '') : '';
    if (tz_is_valid($leagueZone)) {
        return $leagueZone;
    }
    $saved = scoped_setting_get('timezone', $config);
    return tz_is_valid((string)$saved) ? (string)$saved : $config;
}

function league_timezone(): DateTimeZone
{
    return new DateTimeZone(league_timezone_name());
}

/** 12- or 24-hour clock: a club-wide choice, so every league in a club looks the same. */
function time_is_24h(): bool
{
    $club = function_exists('current_league') ? current_league() : null;
    if ($club !== null) {
        return ($club['club_time_format'] ?? '12') === '24';
    }
    return scoped_setting_get('time_format', '12') === '24';
}

/** The zone stored values are written in: UTC after migration, the config zone before. */
function stored_timezone(): DateTimeZone
{
    return time_is_utc() ? new DateTimeZone('UTC') : new DateTimeZone((string)config('app.timezone'));
}

/** Short zone label: CT / CST-style North American names collapse to CT, ET, MT, PT, AT, NT. */
function tz_abbrev(DateTimeInterface $dt): string
{
    $t = $dt->format('T');
    if (preg_match('/^([A-Z])[SD]T$/', $t, $m)) {
        return $m[1] . 'T';            // CST/CDT -> CT, EST/EDT -> ET, ...
    }
    if ($t === 'UTC') {
        return 'UTC';
    }
    return $t;                          // GMT, BST, +03, ...
}

/** A stored database datetime as a DateTimeImmutable in the league's zone. */
function db_to_local(string $stored): DateTimeImmutable
{
    $dt = new DateTimeImmutable($stored, stored_timezone());
    return $dt->setTimezone(league_timezone());
}

/**
 * A league-local wall time -> the string to store. Pass $issue to learn about daylight-saving edges:
 * it is set to 'gap' or 'ambiguous' (see the rules at the top of this file), else left null.
 */
function local_to_db(string $localDatetime, ?string &$issue = null): string
{
    $issue = null;
    $tz = league_timezone();
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $localDatetime, $tz);
    if ($dt === false) {
        throw new InvalidArgumentException("Not a valid date and time: $localDatetime");
    }
    $issue = local_time_issue($localDatetime, $tz);
    return $dt->setTimezone(stored_timezone())->format('Y-m-d H:i:s');
}

/** 'gap' if that wall time never happens in $tz, 'ambiguous' if it happens twice, else null. */
function local_time_issue(string $localDatetime, DateTimeZone $tz): ?string
{
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $localDatetime, $tz);
    if ($dt === false) {
        return null;
    }
    if ($dt->format('Y-m-d H:i:s') !== $localDatetime) {
        return 'gap';
    }
    $utc = new DateTimeZone('UTC');
    foreach ([-7200, -3600, -1800, 1800, 3600, 7200] as $delta) {
        $other = $dt->setTimezone($utc)->modify(($delta > 0 ? '+' : '') . $delta . ' seconds')->setTimezone($tz);
        if ($other->format('Y-m-d H:i:s') === $localDatetime && $other->getTimestamp() !== $dt->getTimestamp()) {
            return 'ambiguous';
        }
    }
    return null;
}

/** Validate a game date (YYYY-MM-DD) and lock time (HH:MM) and return the stored lock_at. */
function lock_at_from_local(string $date, string $time, ?string &$issue = null): string
{
    $date = trim($date);
    $time = trim($time);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time)) {
        throw new InvalidArgumentException('Enter the date as YYYY-MM-DD and the time as HH:MM.');
    }
    if (strlen($time) === 5) {
        $time .= ':00';
    }
    return local_to_db("$date $time", $issue);
}

/** A friendly sentence for a daylight-saving edge, or '' if there is none. */
function lock_issue_message(?string $issue): string
{
    return match ($issue) {
        'gap' => 'That local time does not exist on that date (clocks spring forward), so the lock was set to the same time after the change.',
        'ambiguous' => 'That local time happens twice on that date (clocks fall back), so the first one was used.',
        default => '',
    };
}

/** The HH:MM to show in a time input for a stored lock_at. */
function lock_time_for_input(string $storedLockAt): string
{
    return db_to_local($storedLockAt)->format('H:i');
}

/** "8:45 PM" or "20:45" for a plain HH:MM, following the 12/24-hour setting. */
function fmt_clock(string $hhmm): string
{
    $dt = DateTimeImmutable::createFromFormat('!H:i', substr($hhmm, 0, 5));
    if ($dt === false) {
        return $hhmm;
    }
    return $dt->format(time_is_24h() ? 'H:i' : 'g:i A');
}

/** "America/Chicago (CT)" for the footer and settings page. */
function league_timezone_label(): string
{
    $tz = league_timezone();
    return league_timezone_name() . ' (' . tz_abbrev(new DateTimeImmutable('now', $tz)) . ')';
}
