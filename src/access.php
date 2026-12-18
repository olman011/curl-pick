<?php
declare(strict_types=1);

/*
 * Clubs, leagues and who may see or change what.
 *
 * Every page works inside ONE current league. The current league is remembered in the session, but the
 * session is never trusted on its own: it is checked against the member's real memberships on every
 * request, so a removed member loses access immediately, and a forged id gets nothing.
 *
 * Phase 3 replaces can_admin_league() with real roles; every admin page already goes through it.
 */

function platform_name(): string
{
    return 'Curl Pick';
}

function league_find(int $id): ?array
{
    return db_one(
        'SELECT l.*, c.name AS club_name, c.slug AS club_slug, c.time_format AS club_time_format,
                c.status AS club_status, c.league_cap AS club_league_cap
         FROM leagues l JOIN clubs c ON c.id = l.club_id WHERE l.id = ?',
        [$id]
    );
}

function club_find(int $id): ?array
{
    return db_one('SELECT * FROM clubs WHERE id = ?', [$id]);
}

/** A league a person may enter: it and its club are both switched on. */
function league_is_open(?array $league): bool
{
    return $league !== null && $league['status'] === 'active' && $league['club_status'] === 'active';
}

/** The leagues this user actively belongs to, club-then-league order. */
function leagues_for_user(int $userId): array
{
    return db_all(
        "SELECT l.*, c.name AS club_name, c.slug AS club_slug, c.time_format AS club_time_format,
                c.status AS club_status, c.league_cap AS club_league_cap
         FROM league_members m
         JOIN leagues l ON l.id = m.league_id
         JOIN clubs c ON c.id = l.club_id
         WHERE m.user_id = ? AND m.status = 'active' AND l.status = 'active' AND c.status = 'active'
         ORDER BY c.name, l.name",
        [$userId]
    );
}

function user_is_member(int $userId, int $leagueId): bool
{
    return (bool)db_value(
        "SELECT COUNT(*) FROM league_members m
         JOIN leagues l ON l.id = m.league_id JOIN clubs c ON c.id = l.club_id
         WHERE m.user_id = ? AND m.league_id = ? AND m.status = 'active'
           AND l.status = 'active' AND c.status = 'active'",
        [$userId, $leagueId]
    );
}

/**
 * The league this request works in, or null (signed out, or a member of nothing).
 * Falls back to the member's first league if the remembered one is gone.
 */
function current_league(): ?array
{
    static $resolved = false;
    static $league = null;
    $user = current_user();
    if (!$user) {
        return null;
    }
    if ($resolved && $league !== null && (int)($_SESSION['user_id'] ?? 0) === (int)$user['id']
        && (int)$league['id'] === (int)($_SESSION['league_id'] ?? 0)) {
        return $league;
    }
    $mine = leagues_for_user((int)$user['id']);
    $byId = [];
    foreach ($mine as $row) {
        $byId[(int)$row['id']] = $row;
    }
    $wanted = (int)($_SESSION['league_id'] ?? 0);
    if (isset($byId[$wanted])) {
        $league = $byId[$wanted];
    } elseif ($mine) {
        $league = $mine[0];
        $_SESSION['league_id'] = (int)$league['id'];
    } else {
        $league = null;
        unset($_SESSION['league_id']);
    }
    $resolved = true;
    return $league;
}

function current_league_id(): int
{
    return (int)(current_league()['id'] ?? 0);
}

/** Switch league. Only to one the user is really a member of. */
function set_current_league(int $leagueId): bool
{
    $user = current_user();
    if (!$user || !user_is_member((int)$user['id'], $leagueId)) {
        return false;
    }
    $_SESSION['league_id'] = $leagueId;
    return true;
}

/** Everyone signed in lands somewhere sensible: members need a league, others see a short notice. */
function require_league(): array
{
    $user = require_login();
    $league = current_league();
    if (!$league) {
        layout_no_league();
    }
    return $league;
}

/**
 * May this user run this league? Until Phase 3 adds roles, an admin account can run the leagues it is a
 * member of, and only those.
 */
function can_admin_league(array $user, int $leagueId): bool
{
    return (int)$user['is_admin'] === 1 && user_is_member((int)$user['id'], $leagueId);
}

/** Platform-level tasks (creating clubs and leagues). Until Phase 3 this is any admin account. */
function can_admin_platform(array $user): bool
{
    return (int)$user['is_admin'] === 1;
}

/** Admin pages: signed in, in a league, and an admin of it. Returns the user. */
function require_league_admin(): array
{
    $user = require_login();
    $league = current_league();
    if (!$league || !can_admin_league($user, (int)$league['id'])) {
        http_response_code(403);
        exit('Admins only.');
    }
    return $user;
}

function require_platform_admin(): array
{
    $user = require_login();
    if (!can_admin_platform($user)) {
        http_response_code(403);
        exit('Admins only.');
    }
    return $user;
}

/** Is this user a member of the current league (for scoping admin actions on a user id)? */
function user_in_current_league(int $userId): bool
{
    return $userId > 0 && (bool)db_value(
        "SELECT COUNT(*) FROM league_members WHERE user_id = ? AND league_id = ? AND status = 'active'",
        [$userId, current_league_id()]
    );
}

/** In how many OTHER open leagues is this person an active member? */
function user_other_league_count(int $userId, int $leagueId): int
{
    return (int)db_value(
        "SELECT COUNT(*) FROM league_members WHERE user_id = ? AND league_id <> ? AND status = 'active'",
        [$userId, $leagueId]
    );
}

/** Add (or restore) a membership. Safe to call twice. */
function league_add_member(int $userId, int $leagueId): void
{
    db_run(
        "INSERT INTO league_members (user_id, league_id, status) VALUES (?, ?, 'active')
         ON DUPLICATE KEY UPDATE status = 'active'",
        [$userId, $leagueId]
    );
}

function league_remove_member(int $userId, int $leagueId): void
{
    db_run("UPDATE league_members SET status = 'removed' WHERE user_id = ? AND league_id = ?", [$userId, $leagueId]);
}

/** How many leagues count against a club's cap: archived ones do not. */
function club_active_league_count(int $clubId): int
{
    return (int)db_value("SELECT COUNT(*) FROM leagues WHERE club_id = ? AND status = 'active'", [$clubId]);
}

function slugify(string $text): string
{
    $s = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $text) ?? '', '-'));
    return $s !== '' ? substr($s, 0, 60) : 'league';
}

/** Lock time a new week starts with: the current league's default, else the install's config value. */
function league_default_lock_time(): string
{
    $t = (string)(current_league()['default_lock_time'] ?? '');
    return preg_match('/^\d{2}:\d{2}$/', $t) ? $t : (string)config('app.default_lock_time');
}

function league_games_per_week(): int
{
    $n = (int)(current_league()['games_per_week'] ?? 0);
    return $n > 0 ? $n : (int)config('app.games_per_week');
}
