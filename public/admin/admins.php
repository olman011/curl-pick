<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

/*
 * Who administers what. Delegation rules (scoping document, Section 5):
 *  - you can grant a role only at or below your own scope, never above it;
 *  - the platform admin appoints club admins; a club admin appoints league admins in their club;
 *    league admins cannot appoint anyone;
 *  - anyone with scope at or above a node can revoke roles on it; the last platform admin cannot be removed.
 * League admins are chosen from people who already play in the club (never by typing an email address),
 * so this page cannot be used to find out who has an account elsewhere.
 */
$admin = require_login();
begin_admin_scope($admin);
if (!user_is_admin($admin)) {
    deny_admin();
}
$adminId = (int)$admin['id'];
$isPlatform = user_is_platform_admin($admin);

/** The node a role sits on, as a scope for can() and the audit log. */
function role_node(string $role, int $scopeId): array
{
    return $role === 'platform' ? scope_platform() : ($role === 'club' ? scope_club($scopeId) : scope_league($scopeId));
}

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'revoke') {
        $userId = (int)(post_int('user_id') ?? 0);
        $role = (string)($_POST['role'] ?? '');
        $scopeId = (int)(post_int('scope_id') ?? 0);
        $row = in_array($role, ['platform', 'club', 'league'], true)
            ? db_one('SELECT user_id FROM admin_roles WHERE user_id = ? AND role = ? AND scope_id = ?', [$userId, $role, $scopeId]) : null;
        $node = role_node($role, $scopeId);
        if (!$row || !can($admin, 'admin.revoke', $node)) {
            flash('You cannot change that role.', 'error');
        } elseif ($userId === $adminId) {
            flash('You cannot remove your own role. Ask another admin to do it.', 'error');
        } elseif ($role === 'platform' && platform_admin_count() <= 1) {
            flash('The last platform admin cannot be removed.', 'error');
        } else {
            $target = db_one('SELECT name FROM users WHERE id = ?', [$userId]);
            revoke_role($userId, $role, $scopeId);
            audit('role.revoke', $node['type'], (int)$node['id'], 'user', $userId, ['role' => $role, 'who' => $target['name'] ?? '']);
            flash('Role removed.');
        }
    } elseif ($action === 'appoint_league') {
        $leagueId = (int)(post_int('league_id') ?? 0);
        $userId = (int)(post_int('user_id') ?? 0);
        $league = $leagueId ? league_find($leagueId) : null;
        $ok = $league && can($admin, 'admin.appoint_league', scope_league($leagueId));
        // The person must already play somewhere in this club.
        $member = $ok && db_value(
            "SELECT COUNT(*) FROM league_members m JOIN leagues l ON l.id = m.league_id JOIN users u ON u.id = m.user_id
             WHERE m.user_id = ? AND l.club_id = ? AND m.status = 'active' AND u.is_active = 1",
            [$userId, (int)$league['club_id']]
        );
        if (!$ok || !$member) {
            flash('You cannot appoint that person to that league.', 'error');
        } elseif (grant_role($userId, 'league', $leagueId, $adminId)) {
            $t = db_one('SELECT name FROM users WHERE id = ?', [$userId]);
            audit('role.grant', 'league', $leagueId, 'user', $userId, ['role' => 'league', 'who' => $t['name'] ?? '']);
            flash(($t['name'] ?? 'They') . ' is now an admin of ' . $league['name'] . '.');
        } else {
            flash('They already are an admin of that league.', 'error');
        }
    } elseif ($action === 'appoint_club' || $action === 'appoint_platform') {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $role = $action === 'appoint_club' ? 'club' : 'platform';
        $clubId = $role === 'club' ? (int)(post_int('club_id') ?? 0) : 0;
        $node = $role === 'club' ? scope_club($clubId) : scope_platform();
        $target = db_one('SELECT id, name FROM users WHERE email = ? AND is_active = 1', [$email]);
        if (!can($admin, $role === 'club' ? 'admin.appoint_club' : 'admin.appoint_platform', $node) || ($role === 'club' && !club_find($clubId))) {
            flash('You cannot appoint that role.', 'error');
        } elseif (!$target && $role === 'club' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // No account yet: make a single-use link that creates the account and grants the role.
            $token = bin2hex(random_bytes(24));
            db_run('UPDATE club_admin_invites SET used_at = UTC_TIMESTAMP() WHERE club_id = ? AND email = ? AND used_at IS NULL', [$clubId, $email]);
            db_run('INSERT INTO club_admin_invites (club_id, email, token_hash, created_by, expires_at) VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY))',
                   [$clubId, $email, hash('sha256', $token), $adminId]);
            $url = base_url('/claim.php?token=' . $token);
            $club = club_find($clubId);
            $sent = send_mail($email, '', 'You are invited to run ' . $club['name'] . ' on ' . platform_name(),
                "You have been invited to be the admin of " . $club['name'] . " on " . platform_name() . ".\n\nOpen this link to create your account and accept (valid for 7 days):\n$url\n");
            audit('club.admin_invite', 'club', $clubId, 'club', $clubId, ['emailed' => !empty($sent['ok'])]);
            $_SESSION['claim_link'] = ['url' => $url, 'email' => $email, 'club' => $club['name'], 'emailed' => !empty($sent['ok'])];
            flash('Invitation created for ' . $email . '.');
        } elseif (!$target) {
            flash('No active account has that email address. They need to sign up first.', 'error');
        } elseif (grant_role((int)$target['id'], $role, $clubId, $adminId)) {
            audit('role.grant', $node['type'], (int)$node['id'], 'user', (int)$target['id'], ['role' => $role, 'who' => $target['name']]);
            flash($target['name'] . ' is now ' . ($role === 'club' ? 'a club admin.' : 'a platform admin.'));
        } else {
            flash('They already hold that role.', 'error');
        }
    }
    redirect('/admin/admins.php');
}

$clubs = administered_clubs($admin);
$leagues = administered_leagues($admin, true);
// A league admin sees the club names of their own leagues; a club admin their club's.
$clubNames = [];
foreach ($leagues as $l) {
    $clubNames[(int)$l['club_id']] = $l['club_name'];
}
foreach ($clubs as $c) {
    $clubNames[(int)$c['id']] = $c['name'];
}
asort($clubNames);
$byClub = [];
foreach ($leagues as $l) {
    $byClub[(int)$l['club_id']][] = $l;
}
$adminClubIds = array_map(static fn($c) => (int)$c['id'], $clubs);

/** Holders of a role at a node, by name. */
function role_holders(string $role, int $scopeId): array
{
    return db_all(
        'SELECT u.id, u.name, g.name AS granted_by_name FROM admin_roles r JOIN users u ON u.id = r.user_id
         LEFT JOIN users g ON g.id = r.granted_by WHERE r.role = ? AND r.scope_id = ? ORDER BY u.name',
        [$role, $scopeId]
    );
}

function revoke_form(array $holder, string $role, int $scopeId, array $admin): void
{
    if ((int)$holder['id'] === (int)$admin['id'] || !can($admin, 'admin.revoke', role_node($role, $scopeId))) {
        return;
    }
    ?>
    <form method="post" style="display:inline">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="revoke">
      <input type="hidden" name="user_id" value="<?= (int)$holder['id'] ?>">
      <input type="hidden" name="role" value="<?= h($role) ?>">
      <input type="hidden" name="scope_id" value="<?= $scopeId ?>">
      <button class="btn-small btn-danger" type="submit" onclick="return confirm(<?= h(json_encode('Remove this role from ' . $holder['name'] . '?')) ?>)">Remove</button>
    </form>
    <?php
}

layout_header('Admins & roles');
$claim = $_SESSION['claim_link'] ?? null;
unset($_SESSION['claim_link']);
?>
<h1>Admins &amp; roles</h1>
<?php if ($claim): ?>
  <div class="card">
    <strong>Invitation for <?= h($claim['email']) ?> to administer <?= h($claim['club']) ?></strong>
    <p class="muted"><?= $claim['emailed'] ? 'We emailed this link to them.' : 'Email is not set up, so send them this link yourself.' ?> It works once, for 7 days, and is shown only now:</p>
    <p><input type="text" readonly value="<?= h($claim['url']) ?>" style="width:100%" onclick="this.select()"></p>
  </div>
<?php endif; ?>
<p class="sub">Platform admins appoint club admins. Club admins appoint league admins for the leagues in their club. League admins cannot appoint anyone. A role covers its own club or league and everything below it.</p>

<?php if ($isPlatform): ?>
  <div class="card">
    <strong>Platform admins</strong>
    <?php foreach (role_holders('platform', 0) as $h): ?>
      <div class="row" style="margin-top:8px"><span><?= h($h['name']) ?></span><?php revoke_form($h, 'platform', 0, $admin); ?></div>
    <?php endforeach; ?>
    <form method="post" class="row" style="margin-top:10px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="appoint_platform">
      <input type="email" name="email" placeholder="Email of an existing account" required>
      <button class="btn-small" type="submit">Make platform admin</button>
    </form>
  </div>
<?php endif; ?>

<?php foreach ($clubNames as $clubId => $clubName): $inScopeClub = $isPlatform || in_array($clubId, $adminClubIds, true); ?>
  <div class="card">
    <strong><?= h($clubName) ?></strong>
    <?php if ($inScopeClub): ?>
      <div class="muted" style="margin-top:6px">Club admins</div>
      <?php foreach (role_holders('club', $clubId) as $h): ?>
        <div class="row" style="margin-top:6px"><span><?= h($h['name']) ?></span><?php revoke_form($h, 'club', $clubId, $admin); ?></div>
      <?php endforeach; ?>
      <?php if (can($admin, 'admin.appoint_club', scope_club($clubId))): ?>
        <form method="post" class="row" style="margin-top:8px">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="appoint_club">
          <input type="hidden" name="club_id" value="<?= $clubId ?>">
          <input type="email" name="email" placeholder="Their email address" required>
          <button class="btn-small" type="submit">Make club admin</button>
        </form>
        <p class="muted" style="margin:4px 0 0">If they already have an account they become a club admin right away. If not, they get a link (valid 7 days) to create one.</p>
      <?php endif; ?>
    <?php endif; ?>

    <?php foreach ($byClub[$clubId] ?? [] as $l): ?>
      <div class="muted" style="margin-top:12px">League admins &middot; <?= h($l['name']) ?><?= $l['status'] === 'archived' ? ' (archived)' : '' ?></div>
      <?php foreach (role_holders('league', (int)$l['id']) as $h): ?>
        <div class="row" style="margin-top:6px"><span><?= h($h['name']) ?></span><?php revoke_form($h, 'league', (int)$l['id'], $admin); ?></div>
      <?php endforeach; ?>
    <?php endforeach; ?>

    <?php if ($inScopeClub && ($byClub[$clubId] ?? [])): ?>
      <?php
        $candidates = db_all(
            "SELECT DISTINCT u.id, u.name FROM users u
             JOIN league_members m ON m.user_id = u.id AND m.status = 'active'
             JOIN leagues l ON l.id = m.league_id
             WHERE l.club_id = ? AND u.is_active = 1 ORDER BY u.name",
            [$clubId]
        );
      ?>
      <form method="post" style="margin-top:14px">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="appoint_league">
        <label class="field">Appoint a league admin
          <select name="user_id" required>
            <option value="">Choose a member of <?= h($clubName) ?>&hellip;</option>
            <?php foreach ($candidates as $c): ?><option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label class="field">For league
          <select name="league_id" required>
            <?php foreach ($byClub[$clubId] as $l): if ($l['status'] !== 'active') continue; ?><option value="<?= (int)$l['id'] ?>"><?= h($l['name']) ?></option><?php endforeach; ?>
          </select>
        </label>
        <button class="btn-small" type="submit">Make league admin</button>
      </form>
    <?php elseif (!$inScopeClub): ?>
      <p class="muted" style="margin-top:10px">Only a club admin can appoint league admins.</p>
    <?php endif; ?>
  </div>
<?php endforeach; ?>
<p class="center"><a href="/admin/index.php">Back to admin</a></p>
<?php layout_footer();
