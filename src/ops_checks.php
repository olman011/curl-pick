<?php
declare(strict_types=1);

/*
 * Phase 6: two read-only reports.
 *   system_checks()        is this installation healthy and set up? (platform admin, Admin > System check)
 *   club_onboarding($id)   what is left before a club can go live? (Admin > Onboarding checklist)
 * Neither changes anything.
 */

/** [['label' =>, 'status' => 'ok'|'warn'|'bad'|'info', 'detail' =>], ...] */
function system_checks(): array
{
    $rows = [];
    $add = static function (string $label, string $status, string $detail) use (&$rows): void {
        $rows[] = ['label' => $label, 'status' => $status, 'detail' => $detail];
    };

    $add('PHP', version_compare(PHP_VERSION, '8.0.0', '>=') ? 'ok' : 'bad', PHP_VERSION);
    foreach (['pdo_mysql' => 'database', 'mbstring' => 'text handling', 'gd' => 'club logo uploads', 'openssl' => 'sending email'] as $ext => $why) {
        $add("PHP extension $ext", extension_loaded($ext) ? 'ok' : ($ext === 'gd' || $ext === 'openssl' ? 'warn' : 'bad'),
            extension_loaded($ext) ? 'loaded' : "missing ($why)");
    }

    try {
        $size = (float)db_value('SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()');
        $add('Database', 'ok', 'connected, ' . number_format($size / 1048576, 1) . ' MB');
    } catch (Throwable $e) {
        $add('Database', 'bad', 'cannot read its size');
    }
    $add('Rate-limit table (Phase 6 migration)', table_present('rate_limits') ? 'ok' : 'bad',
        table_present('rate_limits') ? 'present' : 'missing: run php bin/migrate_phase6.php --apply');
    $add('Season trimming column (Phase 6 migration)', column_present('seasons', 'picks_trimmed_at') ? 'ok' : 'bad',
        column_present('seasons', 'picks_trimmed_at') ? 'present' : 'missing: run php bin/migrate_phase6.php --apply');
    $add('Times stored in UTC', time_is_utc() ? 'ok' : 'warn', time_is_utc() ? 'yes' : 'not yet (Phase 1 migration)');

    // Where visitors appear to come from: this decides whether the sign-in throttle works per person or not at all.
    $addr = client_address();
    $remote = ip_normalize((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($addr['via'] === 'proxy') {
        $add('Visitor address', 'ok', 'You appear as ' . $addr['ip'] . ' (read from the Cloudflare header). Sign-in throttling works per person.');
    } elseif ($remote !== '' && ip_in_ranges($remote, RL_CLOUDFLARE_RANGES)) {
        $add('Visitor address', 'bad', 'Requests come from Cloudflare but carry no visitor address, so everyone would share one throttle. Check that Cloudflare is not stripping CF-Connecting-IP.');
    } elseif ($addr['via'] === 'local') {
        $add('Visitor address', 'warn', 'This request came from the server itself, so it is not throttled. Open this page through the public address to check the real path.');
    } else {
        $add('Visitor address', 'warn', 'You appear as ' . $addr['ip'] . ' (a direct connection, not through Cloudflare). Throttling still works per address.');
    }

    $logos = brand_logo_dir();
    $add('Logo folder writable', is_dir($logos) && is_writable($logos) ? 'ok' : 'warn',
        is_dir($logos) && is_writable($logos) ? 'yes' : 'no: sudo chgrp -R www-data storage && sudo chmod -R 2775 storage');
    $add('Email (password resets)', mail_is_configured() ? 'ok' : 'warn',
        mail_is_configured() ? 'configured' : 'not configured: members need an admin to send reset links');
    $base = (string)config('app.base_url');
    $add('Site address', strpos($base, 'https://') === 0 ? 'ok' : 'warn', $base . (strpos($base, 'https://') === 0 ? '' : ' (not https)'));

    $free = @disk_free_space(APP_ROOT);
    $total = @disk_total_space(APP_ROOT);
    if ($free !== false && $total) {
        $usedPct = (int)round(100 * (1 - $free / $total));
        $add('Disk space', $usedPct >= 90 ? 'bad' : ($usedPct >= 80 ? 'warn' : 'ok'), $usedPct . '% used, ' . number_format($free / 1073741824, 1) . ' GB free');
    }

    $last = platform_setting('retention_last_run');
    if ($last === '') {
        $add('Nightly retention job', 'warn', 'has never run (set up the timer, see docs/PHASE6.md)');
    } else {
        $ageH = (int)floor((time() - (int)strtotime($last . ' UTC')) / 3600);
        $add('Nightly retention job', $ageH > 36 ? 'warn' : 'ok', "last ran $last UTC ($ageH h ago): " . platform_setting('retention_last_summary'));
    }
    $add('Old-pick trimming', 'info', retention_enabled() ? 'ON, keeping the current season plus ' . retention_prior_seasons() : 'off (nothing is deleted)');

    $add('Privacy contact', privacy_contact() !== '' ? 'ok' : 'warn', privacy_contact() !== '' ? privacy_contact() : 'not set (Admin > Privacy & retention)');
    $add('Privacy notice legally reviewed', privacy_reviewed_on() !== '' ? 'ok' : 'warn', privacy_reviewed_on() !== '' ? privacy_reviewed_on() : 'not recorded');

    $add('Clubs, leagues, members', 'info',
        (int)db_value('SELECT COUNT(*) FROM clubs') . ' clubs, ' . (int)db_value("SELECT COUNT(*) FROM leagues WHERE status = 'active'") . ' active leagues, '
        . (int)db_value('SELECT COUNT(*) FROM users WHERE is_active = 1') . ' accounts');
    return $rows;
}

function table_present(string $t): bool
{
    try {
        return (int)db_value('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]) > 0;
    } catch (Throwable $e) {
        return false;
    }
}

function column_present(string $t, string $c): bool
{
    try {
        return (int)db_value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$t, $c]) > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * What is left before a club can go live.
 * Returns ['items' => [[group, label, status, required, hint]...], 'ready' => bool, 'blockers' => int, 'todo' => int].
 *   status: 'done' | 'todo' | 'blocker' (do not go live until fixed) | 'info'
 */
function club_onboarding(int $clubId): array
{
    $club = db_one('SELECT * FROM clubs WHERE id = ?', [$clubId]);
    if (!$club) {
        return ['items' => [], 'ready' => false, 'blockers' => 0, 'todo' => 0];
    }
    $items = [];
    // $link says where the task is done: ['url' => page, 'label' => button text, 'level' => 'platform'|'club'|'league',
    // 'club' => id, 'league' => id]. The checklist page shows it only to someone allowed to use that page.
    $add = static function (string $group, string $label, string $status, bool $required, string $hint = '', ?array $link = null) use (&$items): void {
        $items[] = ['group' => $group, 'label' => $label, 'status' => $status, 'required' => $required, 'hint' => $hint, 'link' => $link];
    };
    $toClub = static fn(string $url, string $label): array => ['url' => $url, 'label' => $label, 'level' => 'club', 'club' => $clubId];
    $toPlatform = static fn(string $url, string $label): array => ['url' => $url, 'label' => $label, 'level' => 'platform'];

    // --- the club itself
    $add('Club', 'Club created', 'done', true, $club['name']);
    $admins = (int)db_value("SELECT COUNT(*) FROM admin_roles WHERE role = 'club' AND scope_id = ?", [$clubId]);
    $pending = (int)db_value('SELECT COUNT(*) FROM club_admin_invites WHERE club_id = ? AND used_at IS NULL AND expires_at > NOW()', [$clubId]);
    if ($admins > 0) {
        $add('Club', 'A club admin is in place', 'done', true, $admins . ' club admin' . ($admins === 1 ? '' : 's'));
    } else {
        $add('Club', 'A club admin is in place', 'todo', true, $pending > 0
            ? 'An invitation has been sent and is waiting to be claimed.'
            : 'No club admin yet. Appoint one under Admins & roles.', $toPlatform('/admin/admins.php', 'Admins & roles'));
    }
    $add('Club', 'Time zone and clock chosen', 'info', false,
        $club['default_timezone'] . ', ' . ($club['time_format'] === '24' ? '24-hour' : '12-hour') . ' clock. Each league can use its own zone.');
    if ($club['status'] !== 'active') {
        $add('Club', 'Club is enabled', 'todo', true, 'The club is disabled, so nobody can sign in to its leagues.', $toPlatform('/admin/leagues.php', 'Clubs & leagues'));
    }

    // --- leagues
    $leagues = db_all("SELECT * FROM leagues WHERE club_id = ? AND status = 'active' ORDER BY name", [$clubId]);
    $active = count($leagues);
    $add('Leagues', 'At least one active league', $active > 0 ? 'done' : 'todo', true,
        $active . ' of ' . (int)$club['league_cap'] . ' allowed' . ($active === 0 ? '. A club admin creates one under Clubs & leagues.' : ''),
        $toClub('/admin/leagues.php', 'Clubs & leagues'));
    $canadian = timezone_is_canadian((string)$club['default_timezone']);
    foreach ($leagues as $l) {
        $canadian = $canadian || timezone_is_canadian((string)$l['timezone']);
        $lid = (int)$l['id'];
        $name = $l['name'];
        $leagueAdmins = (int)db_value("SELECT COUNT(*) FROM admin_roles WHERE role = 'league' AND scope_id = ?", [$lid]);
        $toLeague = static fn(string $url, string $label): array => ['url' => $url, 'label' => $label, 'level' => 'league', 'league' => $lid, 'name' => $name];
        $add('Leagues', "$name: a league admin for day-to-day running", $leagueAdmins > 0 ? 'done' : 'todo', false,
            $leagueAdmins > 0 ? '' : 'Optional: the club admin can run it, but a separate league admin is usual.', $toLeague('/admin/admins.php', 'Admins & roles'));
        $season = db_one('SELECT id, name FROM seasons WHERE league_id = ? AND is_active = 1 LIMIT 1', [$lid]);
        if (!$season) {
            $add('Leagues', "$name: season set up", 'todo', true, 'No active season. Create one under Seasons.', $toLeague('/admin/seasons.php', 'Seasons'));
        } else {
            $teams = (int)db_value('SELECT COUNT(*) FROM teams WHERE season_id = ? AND is_active = 1', [$season['id']]);
            $weeks = (int)db_value('SELECT COUNT(*) FROM weeks WHERE season_id = ?', [$season['id']]);
            $games = (int)db_value('SELECT COUNT(*) FROM games g JOIN weeks w ON w.id = g.week_id WHERE w.season_id = ?', [$season['id']]);
            $ok = $teams >= 2 && $weeks >= 1 && $games >= 1;
            $add('Leagues', "$name: season set up", $ok ? 'done' : 'todo', true,
                $season['name'] . ': ' . $teams . ' teams, ' . $weeks . ' weeks, ' . $games . ' games'
                . ($ok ? '' : '. Add teams, then import or build the schedule.'),
                $ok ? null : ($teams < 2 ? $toLeague('/admin/teams.php', 'Teams') : $toLeague('/admin/schedule.php', 'Weeks & schedule')));
        }
        $members = (int)db_value("SELECT COUNT(*) FROM league_members WHERE league_id = ? AND status = 'active'", [$lid]);
        $add('Leagues', "$name: members have joined", $members > 0 ? 'done' : 'todo', true,
            $members . ' member' . ($members === 1 ? '' : 's') . ($members === 0 ? '. Create an invite link or QR code.' : ''),
            $members === 0 ? $toLeague('/admin/invites.php', 'Invites & QR codes') : null);
    }

    // --- how it looks
    $settings = club_settings($clubId);
    $branded = !empty($settings['logo']) || !empty($settings['brand_color']) || !empty($settings['theme']);
    $add('Look', 'Logo, colour or theme chosen', $branded ? 'done' : 'todo', false, $branded ? '' : 'Optional: otherwise the club uses the default look.',
        $branded ? null : $toClub('/admin/branding.php?club=' . $clubId, 'Logo & brand colour'));

    // --- the platform, as it applies to a new club
    $add('Platform', 'Privacy contact address set', privacy_contact() !== '' ? 'done' : 'todo', true,
        privacy_contact() !== '' ? '' : 'Platform admin: Admin > Privacy & retention.',
        privacy_contact() !== '' ? null : $toPlatform('/admin/privacy.php', 'Privacy & retention'));
    $add('Platform', 'Password-reset email works', mail_is_configured() ? 'done' : 'todo', true,
        mail_is_configured() ? '' : 'Mail is not configured, so members would depend on an admin to send reset links.');
    $lastRun = platform_setting('retention_last_run');
    $add('Platform', 'Nightly retention job is running', $lastRun !== '' && time() - (int)strtotime($lastRun . ' UTC') < 172800 ? 'done' : 'todo', false,
        'It trims old pick detail and expired links. See docs/PHASE6.md.');
    if ($canadian) {
        $add('Platform', 'Privacy notice legally reviewed (Canadian club)', privacy_reviewed_on() !== '' ? 'done' : 'blocker', true,
            privacy_reviewed_on() !== '' ? 'Reviewed ' . privacy_reviewed_on() . '.'
                : 'DO NOT GO LIVE: this club uses a Canadian time zone. Have the privacy notice reviewed first, then record the date under Admin > Privacy & retention.',
                privacy_reviewed_on() !== '' ? null : $toPlatform('/admin/privacy.php', 'Privacy & retention'));
    }

    $blockers = $todo = 0;
    foreach ($items as $i) {
        if ($i['status'] === 'blocker') {
            $blockers++;
        } elseif ($i['status'] === 'todo' && $i['required']) {
            $todo++;
        }
    }
    return ['items' => $items, 'ready' => $blockers === 0 && $todo === 0, 'blockers' => $blockers, 'todo' => $todo];
}
