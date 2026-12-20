<?php
declare(strict_types=1);

/*
 * Clubs, leagues and who may see or change what.
 *
 * Every page works inside ONE current league. The current league is remembered in the session, but the
 * session is never trusted on its own: it is checked against the member's real memberships on every
 * request, so a removed member loses access immediately, and a forged id gets nothing.
 *
 * Admin rights come from admin_roles (platform, club, league) and are decided in ONE place: can() below.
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
    $acting = acting_league();
    if ($acting !== null) {
        return $acting;      // admin pages work inside the league being administered
    }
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

/*
 * ------------------------------------------------------------------ admin roles (Phase 3)
 *
 * A role attaches to one node of the tree  platform > club > league  and covers that node and everything
 * beneath it. can() answers every "may this person do that here?" question, so the rules live in one place.
 */

/** Lowest level of role that may do each action (matrix in the scoping document, Section 5). */
function permission_levels(): array
{
    return [
        'club.create' => 'platform', 'club.disable' => 'platform', 'club.set_cap' => 'platform',
        'club.delete' => 'platform', 'league.delete' => 'platform',
        'admin.appoint_platform' => 'platform', 'admin.appoint_club' => 'platform', 'site.theme' => 'platform', 'platform.settings' => 'platform',
        'league.create' => 'club', 'league.archive' => 'club', 'admin.appoint_league' => 'club',
        'club.settings' => 'club', 'club.brand' => 'club', 'season.reopen' => 'club',
        'league.manage' => 'league', 'members.manage' => 'league', 'email.view' => 'league',
        'league.theme' => 'league', 'season.close' => 'league', 'season.export' => 'league', 'audit.view' => 'league', 'admin.revoke' => 'league',
    ];
}

function scope_platform(): array
{
    return ['type' => 'platform', 'id' => 0, 'club_id' => 0];
}

function scope_club(int $clubId): array
{
    return ['type' => 'club', 'id' => $clubId, 'club_id' => $clubId];
}

function scope_league(int $leagueId): array
{
    static $clubOf = [];
    if (!isset($clubOf[$leagueId])) {
        $clubOf[$leagueId] = (int)db_value('SELECT club_id FROM leagues WHERE id = ?', [$leagueId]);
    }
    return ['type' => 'league', 'id' => $leagueId, 'club_id' => $clubOf[$leagueId]];
}

/** A person's roles, cached for the request. $forget = true after changing them. */
function roles_for_user(int $userId, bool $forget = false): array
{
    static $cache = [];
    if ($forget) {
        unset($cache[$userId]);
    }
    if (!isset($cache[$userId])) {
        $cache[$userId] = db_all('SELECT role, scope_id FROM admin_roles WHERE user_id = ?', [$userId]);
    }
    return $cache[$userId];
}

function user_has_any_role(array $user): bool
{
    return count(roles_for_user((int)$user['id'])) > 0;
}

function user_is_platform_admin(array $user): bool
{
    foreach (roles_for_user((int)$user['id']) as $r) {
        if ($r['role'] === 'platform') {
            return true;
        }
    }
    return false;
}

/** Does any of these roles cover this node (platform > club > league)? */
function roles_cover(array $roles, array $node): bool
{
    foreach ($roles as $r) {
        if ($r['role'] === 'platform') {
            return true;
        }
        if ($r['role'] === 'club' && $node['type'] !== 'platform' && (int)$r['scope_id'] === (int)$node['club_id']) {
            return true;
        }
        if ($r['role'] === 'league' && $node['type'] === 'league' && (int)$r['scope_id'] === (int)$node['id']) {
            return true;
        }
    }
    return false;
}

/**
 * May $user do $action in $scope? Unknown actions are refused. The scope is raised to the level the
 * action needs: a league-level action in a league needs a role covering that league; a club-level action
 * in a league needs a role covering its club; a platform-level action needs the platform role.
 */
function can(array $user, string $action, array $scope): bool
{
    $level = permission_levels()[$action] ?? null;
    if ($level === null || (int)($user['is_active'] ?? 1) !== 1) {
        return false;
    }
    if ($level === 'platform' || $scope['type'] === 'platform') {
        $node = scope_platform();
    } elseif ($level === 'club') {
        $node = scope_club((int)$scope['club_id']);
    } else {
        $node = $scope;
    }
    return roles_cover(roles_for_user((int)$user['id']), $node);
}

/**
 * May $actor act on the ACCOUNT of $targetId (reset link, disable, delete, remove from a league)?
 * Not if that person holds a role the actor's own roles do not cover, so nobody can lock out or take
 * over an admin above them. Roles at the same node count as covered ("at or above").
 */
function can_manage_user(array $actor, int $targetId): bool
{
    if ($targetId === (int)$actor['id']) {
        return false;
    }
    $mine = roles_for_user((int)$actor['id']);
    foreach (roles_for_user($targetId) as $r) {
        $node = $r['role'] === 'platform' ? scope_platform()
            : ($r['role'] === 'club' ? scope_club((int)$r['scope_id']) : scope_league((int)$r['scope_id']));
        if (!roles_cover($mine, $node)) {
            return false;
        }
    }
    return true;
}

function leagues_select_sql(): string
{
    return "SELECT l.*, c.name AS club_name, c.slug AS club_slug, c.time_format AS club_time_format,
                   c.status AS club_status, c.league_cap AS club_league_cap
            FROM leagues l JOIN clubs c ON c.id = l.club_id";
}

/** Clubs this person may administer (club role, or everything for the platform role). */
function administered_clubs(array $user): array
{
    if (user_is_platform_admin($user)) {
        return db_all('SELECT * FROM clubs ORDER BY name');
    }
    return db_all(
        "SELECT c.* FROM clubs c JOIN admin_roles r ON r.role = 'club' AND r.scope_id = c.id AND r.user_id = ? ORDER BY c.name",
        [(int)$user['id']]
    );
}

/**
 * Leagues this person may administer: every league for the platform role, every league of their clubs for a
 * club role, and the named leagues for league roles. Archived leagues and disabled clubs only on request.
 */
function administered_leagues(array $user, bool $includeClosed = false): array
{
    $uid = (int)$user['id'];
    $open = $includeClosed ? '' : " AND l.status = 'active' AND c.status = 'active'";
    if (user_is_platform_admin($user)) {
        return db_all(leagues_select_sql() . " WHERE 1 = 1$open ORDER BY c.name, l.name");
    }
    return db_all(
        leagues_select_sql() . " WHERE (
            l.club_id IN (SELECT scope_id FROM admin_roles WHERE user_id = ? AND role = 'club')
            OR l.id IN (SELECT scope_id FROM admin_roles WHERE user_id = ? AND role = 'league')
         )$open ORDER BY c.name, l.name",
        [$uid, $uid]
    );
}

/*
 * The league an ADMIN page works in. It is kept apart from the league a person PLAYS in (so an admin who
 * is not a player can still administer), is chosen from the leagues their roles cover, and is re-checked
 * on every request. While set, current_league() returns it, so every scoped query follows automatically.
 */
function acting_league(?array $set = null, bool $clear = false): ?array
{
    static $acting = null;
    if ($clear) {
        $acting = null;
    } elseif ($set !== null) {
        $acting = $set;
    }
    return $acting;
}

/** Pick the league an admin page works in and make it current for this request. Null if they administer none. */
function begin_admin_scope(array $user): ?array
{
    acting_league(null, true);
    $playing = current_league();                 // before acting is set: their playing league
    $cands = administered_leagues($user);
    if (!$cands) {
        return null;
    }
    $byId = [];
    foreach ($cands as $c) {
        $byId[(int)$c['id']] = $c;
    }
    $pick = null;
    foreach ([(int)($_SESSION['admin_league_id'] ?? 0), (int)($playing['id'] ?? 0)] as $id) {
        if ($id && isset($byId[$id])) {
            $pick = $byId[$id];
            break;
        }
    }
    $pick ??= $cands[0];
    $_SESSION['admin_league_id'] = (int)$pick['id'];
    acting_league($pick);
    return $pick;
}

/** Choose the league to administer. Only from the leagues this person's roles cover. */
function set_admin_league(int $leagueId): bool
{
    $user = current_user();
    if (!$user) {
        return false;
    }
    foreach (administered_leagues($user) as $l) {
        if ((int)$l['id'] === $leagueId) {
            $_SESSION['admin_league_id'] = $leagueId;
            return true;
        }
    }
    return false;
}

function deny_admin(): void
{
    http_response_code(403);
    exit('Admins only.');
}

/** Pages for any admin: signed in and holding a role that covers at least one active league. Returns the user. */
function require_league_admin(): array
{
    $user = require_login();
    $league = begin_admin_scope($user);
    if (!$league || !can($user, 'league.manage', scope_league((int)$league['id']))) {
        deny_admin();
    }
    return $user;
}

/** Pages for club-level admins (club role or platform role). Works even if the club has no leagues yet. */
function require_club_admin(): array
{
    $user = require_login();
    begin_admin_scope($user);
    if (!administered_clubs($user)) {
        deny_admin();
    }
    return $user;
}

function require_platform_admin(): array
{
    $user = require_login();
    begin_admin_scope($user);
    if (!user_is_platform_admin($user)) {
        deny_admin();
    }
    return $user;
}

/** One person holding any role may see the admin area. */
function user_is_admin(array $user): bool
{
    return user_has_any_role($user);
}

/*
 * ------------------------------------------------------------------ audit log
 */

/** Real address of the visitor as far as this server can tell. */
function audit_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return substr($ip !== '' ? $ip : 'cli', 0, 45);
}

/**
 * Record who did what where. $details must never contain email addresses or passwords.
 * A failure to write is logged to the server log and never blocks the action itself.
 */
function audit(string $action, string $scopeType, int $scopeId, ?string $targetType = null, ?int $targetId = null, array $details = []): void
{
    try {
        $actor = function_exists('current_user') ? current_user() : null;
        $cf = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) {
            $details['client_ip_header'] = $cf;      // behind Cloudflare the real visitor; unverified
        }
        db_run(
            'INSERT INTO audit_log (actor_user_id, actor_name, action, scope_type, scope_id, target_type, target_id, details, ip)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$actor['id'] ?? null, $actor['name'] ?? 'system', $action, $scopeType, $scopeId, $targetType, $targetId,
             $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null, audit_ip()]
        );
    } catch (Throwable $e) {
        error_log('audit log write failed: ' . $e->getMessage());
    }
}

/** Keep the old users.is_admin column in step with the roles, so the previous release still works if rolled back. */
function sync_legacy_admin_flag(int $userId): void
{
    db_run('UPDATE users SET is_admin = (SELECT COUNT(*) > 0 FROM admin_roles WHERE user_id = ?) WHERE id = ?', [$userId, $userId]);
}

function grant_role(int $userId, string $role, int $scopeId, ?int $grantedBy): bool
{
    $n = db_run('INSERT IGNORE INTO admin_roles (user_id, role, scope_id, granted_by) VALUES (?, ?, ?, ?)', [$userId, $role, $scopeId, $grantedBy])->rowCount();
    roles_for_user($userId, true);
    sync_legacy_admin_flag($userId);
    return $n > 0;
}

function revoke_role(int $userId, string $role, int $scopeId): void
{
    db_run('DELETE FROM admin_roles WHERE user_id = ? AND role = ? AND scope_id = ?', [$userId, $role, $scopeId]);
    roles_for_user($userId, true);
    sync_legacy_admin_flag($userId);
}

function platform_admin_count(): int
{
    return (int)db_value("SELECT COUNT(*) FROM admin_roles r JOIN users u ON u.id = r.user_id WHERE r.role = 'platform' AND u.is_active = 1");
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

/**
 * SQL (and parameters) limiting the audit log to what this person may see: everything for the platform
 * role; a club's own entries and those of its leagues for a club role; a league's entries for a league role.
 */
function audit_visibility_sql(array $user): array
{
    if (user_is_platform_admin($user)) {
        return ['1 = 1', []];
    }
    $uid = (int)$user['id'];
    return [
        "((scope_type = 'club' AND scope_id IN (SELECT scope_id FROM admin_roles WHERE user_id = ? AND role = 'club'))
          OR (scope_type = 'league' AND (
                scope_id IN (SELECT scope_id FROM admin_roles WHERE user_id = ? AND role = 'league')
                OR scope_id IN (SELECT l.id FROM leagues l JOIN admin_roles r ON r.role = 'club' AND r.scope_id = l.club_id AND r.user_id = ?))))",
        [$uid, $uid, $uid],
    ];
}
