<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

// Any role will do here; a club admin whose club has no leagues yet still lands on this page.
$admin = require_login();
$league = begin_admin_scope($admin);
if (!user_is_admin($admin)) {
    deny_admin();
}

// Everything at or below the person's own level: clubs they administer, and the leagues in them.
$clubs = administered_clubs($admin);
$leagues = administered_leagues($admin, true);
$leagueStats = [];
if ($leagues) {
    $ids = array_map(static fn($l) => (int)$l['id'], $leagues);
    $in = implode(',', array_fill(0, count($ids), '?'));
    foreach (db_all(
        "SELECT l.id,
                (SELECT COUNT(*) FROM league_members m WHERE m.league_id = l.id AND m.status = 'active') AS members,
                (SELECT s.name FROM seasons s WHERE s.league_id = l.id AND s.is_active = 1 LIMIT 1) AS season,
                (SELECT COUNT(*) FROM admin_roles r WHERE r.role = 'league' AND r.scope_id = l.id) AS admins
         FROM leagues l WHERE l.id IN ($in)",
        $ids
    ) as $r) {
        $leagueStats[(int)$r['id']] = $r;
    }
}
$byClub = [];
foreach ($leagues as $l) {
    $byClub[(int)$l['club_id']][] = $l;
}
// A league admin sees only the club names of their own leagues.
$clubNames = [];
foreach ($leagues as $l) {
    $clubNames[(int)$l['club_id']] = $l['club_name'];
}
foreach ($clubs as $c) {
    $clubNames[(int)$c['id']] = $c['name'];
}
asort($clubNames);

$leagueId = $league ? (int)$league['id'] : 0;
$canLeague = $league && can($admin, 'league.manage', scope_league($leagueId));
$pendingResetUsers = $pendingResets = 0;
$season = null;
if ($canLeague) {
    $pendingResetUsers = db_all(
        "SELECT u.name FROM password_resets pr JOIN users u ON u.id = pr.user_id
         WHERE pr.used_at IS NULL AND pr.issued_at IS NULL
           AND u.id IN (SELECT user_id FROM league_members WHERE league_id = ? AND status = 'active')
         ORDER BY pr.requested_at",
        [$leagueId]
    );
    $pendingResets = count($pendingResetUsers);
    $memberCount = (int)db_value("SELECT COUNT(*) FROM users u JOIN league_members m ON m.user_id = u.id AND m.league_id = ? AND m.status = 'active' WHERE u.is_active = 1", [$leagueId]);
    $season = season_active();
    $teamCount = $season ? (int)db_value('SELECT COUNT(*) FROM teams WHERE season_id = ? AND is_active = 1', [$season['id']]) : 0;
    $weekCount = $season ? (int)db_value('SELECT COUNT(*) FROM weeks WHERE season_id = ?', [$season['id']]) : 0;
}

layout_header('Admin');
?>
<h1>Admin</h1>
<p class="sub">Everything at or below your own level. Your roles:
  <?= h(implode(', ', array_map(static function ($r) {
      return $r['role'] === 'platform' ? 'platform admin'
          : ($r['role'] === 'club' ? 'club admin (' . (db_value('SELECT name FROM clubs WHERE id = ?', [$r['scope_id']]) ?: '?') . ')'
          : 'league admin (' . (db_value('SELECT name FROM leagues WHERE id = ?', [$r['scope_id']]) ?: '?') . ')');
  }, roles_for_user((int)$admin['id'])))) ?>.</p>

<?php foreach ($clubNames as $clubId => $clubName): $mine = $byClub[$clubId] ?? []; ?>
  <div class="card">
    <strong><?= h($clubName) ?></strong>
    <?php foreach ($mine as $l): $st = $leagueStats[(int)$l['id']] ?? []; ?>
      <form method="post" action="/switch.php" class="row" style="margin-top:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="admin" value="1">
        <input type="hidden" name="league_id" value="<?= (int)$l['id'] ?>">
        <input type="hidden" name="back" value="/admin/index.php">
        <span><?= h($l['name']) ?><?= $l['status'] === 'archived' ? ' &middot; archived' : '' ?><br>
          <span class="muted"><?= (int)($st['members'] ?? 0) ?> members &middot; <?= $st['season'] ? h($st['season']) : 'no active season' ?> &middot; <?= (int)($st['admins'] ?? 0) ?> league admin<?= (int)($st['admins'] ?? 0) === 1 ? '' : 's' ?></span></span>
        <?php if ($l['status'] === 'active' && (int)$l['id'] !== $leagueId): ?>
          <button class="btn-small btn-secondary" type="submit">Manage</button>
        <?php elseif ((int)$l['id'] === $leagueId): ?>
          <span class="muted">managing</span>
        <?php endif; ?>
      </form>
    <?php endforeach; ?>
    <?php if (!$mine): ?><div class="muted" style="margin-top:6px">No leagues yet.</div><?php endif; ?>
  </div>
<?php endforeach; ?>

<?php if ($canLeague): ?>
  <h2><?= h($league['name']) ?></h2>
  <p class="sub">
    <?= $season ? 'Active season: ' . h($season['name']) : '<span style="color:#b3271e">No active season yet &mdash; create one to get started.</span>' ?>
  </p>
  <p class="sub"><?= $memberCount ?> members &middot; <?= $teamCount ?> teams &middot; <?= $weekCount ?> weeks</p>
  <?php if ($pendingResets > 0): ?>
    <div class="card">
      <strong><?= $pendingResets ?> password reset request<?= $pendingResets === 1 ? '' : 's' ?></strong>
      <div class="muted"><?= h(implode(', ', array_column($pendingResetUsers, 'name'))) ?></div>
      <a class="btn btn-small" style="margin-top:10px;display:inline-block" href="/admin/users.php">Review &amp; issue link<?= $pendingResets === 1 ? '' : 's' ?></a>
    </div>
  <?php endif; ?>
  <div class="list-links">
    <a href="/admin/seasons.php">Seasons</a>
    <a href="/admin/schedule.php">Weeks &amp; schedule</a>
    <a href="/admin/import.php">Import season (CSV)</a>
    <a href="/admin/teams.php">Teams</a>
    <a href="/admin/invites.php">Invites &amp; QR codes</a>
    <a href="/admin/users.php">Members</a>
    <a href="/admin/settings.php">Time zone &amp; format</a>
  </div>
<?php endif; ?>

<h2>Across your scope</h2>
<div class="list-links">
  <a href="/admin/guide.php">Quick start guide</a>
  <a href="/admin/admins.php">Admins &amp; roles</a>
  <a href="/admin/audit.php">Audit log</a>
  <?php if (administered_clubs($admin)): ?><a href="/admin/leagues.php">Clubs &amp; leagues</a><?php endif; ?>
  <?php if (administered_clubs($admin)): ?><a href="/admin/branding.php">Logo &amp; brand colour</a><?php endif; ?>
  <a href="/admin/theme.php">Themes</a>
  <?php if (administered_clubs($admin)): ?><a href="/admin/onboarding.php">Onboarding checklist</a><?php endif; ?>
  <?php if (user_is_platform_admin($admin)): ?><a href="/admin/privacy.php">Privacy &amp; retention</a><a href="/admin/publicsite.php">Public site</a><a href="/admin/system.php">System check</a><?php endif; ?>
</div>
<?php layout_footer();
