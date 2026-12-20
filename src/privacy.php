<?php
declare(strict_types=1);

/*
 * Phase 6: what the platform knows about a person, and how they get it back or have it removed.
 *
 *   member_export()    everything tied to one account, as plain data (the "Download my data" file)
 *   account_erase()    delete an account and scrub the person's name from the places that outlive it
 *   privacy_*()        the platform-level privacy settings (contact address, review date)
 *
 * Platform settings used here (all at the platform scope): privacy_contact, privacy_reviewed_on.
 */

const PRIVACY_NOTICE_UPDATED = '2026-12-19';

function platform_setting(string $name, string $default = ''): string
{
    return (string)scoped_setting_get($name, $default, [['platform', 0]]);
}

/** Where people send privacy questions. Empty until the platform admin sets one. */
function privacy_contact(): string
{
    $v = trim(platform_setting('privacy_contact'));
    return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : '';
}

/** The date a legal review of the privacy notice was recorded (YYYY-MM-DD), or '' if none has been. */
function privacy_reviewed_on(): string
{
    $v = trim(platform_setting('privacy_reviewed_on'));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
}

/** Zones that belong to Canada, used to flag a league that would put Canadian members on the platform. */
function canadian_timezones(): array
{
    static $zones = null;
    if ($zones === null) {
        $zones = DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, 'CA');
    }
    return $zones;
}

function timezone_is_canadian(string $zone): bool
{
    return in_array($zone, canadian_timezones(), true);
}

/**
 * A signed-in person confirming their password before something sensitive (changing it, downloading their data,
 * deleting the account). Wrong entries are counted so a stolen session cannot be used to guess the password.
 * Returns a message to show, or null when the password is right.
 */
function reauth_problem(array $user, string $password): ?string
{
    $wait = throttle_reauth_wait((int)$user['id']);
    if ($wait > 0) {
        return 'Too many wrong passwords. Please wait ' . rate_wait_text($wait) . ' and try again.';
    }
    if (!password_verify($password, (string)$user['password_hash'])) {
        throttle_reauth_failed((int)$user['id']);
        return 'Current password is incorrect.';
    }
    throttle_reauth_ok((int)$user['id']);
    return null;
}

/** A stored date-time as an ISO 8601 UTC string for the export, if times are stored in UTC. */
function export_time(?string $dt): ?string
{
    if ($dt === null || $dt === '') {
        return null;
    }
    return time_is_utc() ? str_replace(' ', 'T', $dt) . 'Z' : $dt;
}

/** Everything tied to one account. Contains no one else's personal details. */
function member_export(int $userId): array
{
    $u = db_one('SELECT id, name, email, is_active, created_at, last_login_at FROM users WHERE id = ?', [$userId]);
    if (!$u) {
        throw new RuntimeException('No such account.');
    }
    $out = [
        'about' => 'A copy of the information ' . platform_name() . ' holds about this account. '
            . (time_is_utc() ? 'All times are UTC (Z).' : 'Times are in the server\'s local time.'),
        'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'account' => [
            'name' => $u['name'],
            'email' => $u['email'],
            'active' => (bool)$u['is_active'],
            'created_at' => export_time($u['created_at']),
            'last_sign_in_at' => export_time($u['last_login_at']),
            'password' => 'Stored only as a one-way hash; it cannot be read back, so it is not included.',
        ],
    ];

    $out['leagues'] = array_map(static fn($r) => [
        'club' => $r['club'], 'league' => $r['league'], 'membership' => $r['status'], 'joined_at' => export_time($r['joined_at']),
    ], db_all(
        'SELECT c.name AS club, l.name AS league, m.status, m.joined_at
         FROM league_members m JOIN leagues l ON l.id = m.league_id JOIN clubs c ON c.id = l.club_id
         WHERE m.user_id = ? ORDER BY c.name, l.name',
        [$userId]
    ));

    $out['admin_roles'] = array_map(static fn($r) => [
        'role' => $r['role'],
        'applies_to' => $r['role'] === 'platform' ? platform_name() : ($r['scope_name'] ?? '(removed)'),
        'granted_at' => export_time($r['granted_at']),
    ], db_all(
        "SELECT r.role, r.granted_at,
                CASE r.role WHEN 'club' THEN (SELECT name FROM clubs WHERE id = r.scope_id)
                            WHEN 'league' THEN (SELECT name FROM leagues WHERE id = r.scope_id) ELSE NULL END AS scope_name
         FROM admin_roles r WHERE r.user_id = ? ORDER BY r.role, r.scope_id",
        [$userId]
    ));

    $out['picks'] = array_map(static fn($r) => [
        'club' => $r['club'], 'league' => $r['league'], 'season' => $r['season'], 'week' => (int)$r['week_number'],
        'game_date' => $r['game_date'], 'game' => $r['home'] . ' vs ' . $r['away'], 'your_pick' => $r['picked'],
        'result' => $r['status'] === 'final' ? ($r['home_score'] . '-' . $r['away_score']) : 'not final',
        'picked_at' => export_time($r['created_at']), 'changed_at' => export_time($r['updated_at']),
    ], db_all(
        'SELECT c.name AS club, l.name AS league, s.name AS season, w.week_number, w.game_date,
                th.name AS home, ta.name AS away, tp.name AS picked, g.status, g.home_score, g.away_score,
                p.created_at, p.updated_at
         FROM picks p
         JOIN games g ON g.id = p.game_id JOIN weeks w ON w.id = g.week_id JOIN seasons s ON s.id = w.season_id
         JOIN leagues l ON l.id = s.league_id JOIN clubs c ON c.id = l.club_id
         JOIN teams th ON th.id = g.home_team_id JOIN teams ta ON ta.id = g.away_team_id JOIN teams tp ON tp.id = p.picked_team_id
         WHERE p.user_id = ? ORDER BY c.name, l.name, s.created_at, w.week_number, g.slot',
        [$userId]
    ));

    $out['season_results'] = array_map(static fn($r) => [
        'club' => $r['club'], 'league' => $r['league'], 'season' => $r['season'], 'rank' => (int)$r['rank_no'],
        'correct_picks' => (int)$r['correct'], 'weeks_counted' => (int)$r['weeks_counted'],
        'perfect_weeks' => (int)$r['perfect_weeks'], 'medal' => (int)$r['medal'],
    ], db_all(
        'SELECT c.name AS club, l.name AS league, s.name AS season, r.rank_no, r.correct, r.weeks_counted, r.perfect_weeks, r.medal
         FROM season_results r JOIN seasons s ON s.id = r.season_id JOIN leagues l ON l.id = s.league_id JOIN clubs c ON c.id = l.club_id
         WHERE r.user_id = ? ORDER BY c.name, l.name, s.created_at',
        [$userId]
    ));

    // What this person did as an administrator (never the contents of other people's records).
    $out['actions_you_took'] = array_map(static fn($r) => [
        'when' => export_time($r['created_at']), 'action' => $r['action'], 'scope' => $r['scope_type'],
    ], db_all('SELECT created_at, action, scope_type FROM audit_log WHERE actor_user_id = ? ORDER BY id DESC LIMIT 2000', [$userId]));

    return $out;
}

/**
 * Reasons an account cannot be deleted right now. A person who runs a league or club must hand it over first,
 * so a league is never left with nobody in charge.
 */
function account_erase_blockers(int $userId): array
{
    $reasons = [];
    foreach (roles_for_user($userId, true) as $r) {
        $reasons[] = $r['role'] === 'platform' ? 'a platform admin role'
            : ($r['role'] === 'club' ? 'a club admin role' : 'a league admin role');
    }
    return array_values(array_unique($reasons));
}

/**
 * Delete an account for good. The database removes the person's picks, memberships, roles and reset links; this
 * also scrubs their name from the records that are kept on purpose:
 *   - saved season results show "Former member" (the row and its numbers stay, so rankings do not shift);
 *   - the audit log keeps what happened, but the actor's name and any names stored with entries about them go;
 *   - any club-admin invitation sent to their email address is removed.
 * Everything happens in one transaction: either all of it or none.
 */
function account_erase(int $userId): void
{
    $u = db_one('SELECT id, email FROM users WHERE id = ?', [$userId]);
    if (!$u) {
        return;
    }
    $pdo = db();
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        db_run("UPDATE season_results SET member_name = 'Former member' WHERE user_id = ?", [$userId]);
        db_run("UPDATE audit_log SET actor_name = 'Former member' WHERE actor_user_id = ?", [$userId]);
        foreach (db_all("SELECT id, details FROM audit_log WHERE target_type = 'user' AND target_id = ? AND details IS NOT NULL", [$userId]) as $row) {
            $d = json_decode((string)$row['details'], true);
            if (!is_array($d)) {
                continue;
            }
            $changed = false;
            foreach (['who', 'name', 'email'] as $k) {
                if (array_key_exists($k, $d)) {
                    unset($d[$k]);
                    $changed = true;
                }
            }
            if ($changed) {
                db_run('UPDATE audit_log SET details = ? WHERE id = ?', [$d ? json_encode($d, JSON_UNESCAPED_UNICODE) : null, $row['id']]);
            }
        }
        db_run('DELETE FROM club_admin_invites WHERE email = ?', [$u['email']]);
        db_run('DELETE FROM users WHERE id = ?', [$userId]);
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
