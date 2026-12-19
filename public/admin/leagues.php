<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

/*
 * Clubs and leagues. Platform admins create clubs and set each club's league limit; club admins (and platform
 * admins) create and archive leagues inside the clubs they administer. League admins do not reach this page.
 */
$admin = require_club_admin();
if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'club') {
        $name = trim((string)($_POST['name'] ?? ''));
        $zone = trim((string)($_POST['timezone'] ?? 'America/Chicago'));
        $cap = max(1, min(100, (int)($_POST['league_cap'] ?? 10)));
        $slug = slugify((string)($_POST['slug'] ?? '') ?: $name);
        if (!can($admin, 'club.create', scope_platform())) {
            flash('Only a platform admin can create clubs.', 'error');
        } elseif ($name === '') {
            flash('Club name is required.', 'error');
        } elseif (!tz_is_valid($zone)) {
            flash('Choose a valid time zone.', 'error');
        } elseif (db_one('SELECT id FROM clubs WHERE slug = ?', [$slug])) {
            flash('A club with that short name already exists.', 'error');
        } else {
            db_run('INSERT INTO clubs (name, slug, league_cap, default_timezone) VALUES (?, ?, ?, ?)', [$name, $slug, $cap, $zone]);
            $newClub = (int)db()->lastInsertId();
            audit('club.create', 'club', $newClub, 'club', $newClub, ['name' => $name, 'league_cap' => $cap, 'timezone' => $zone]);
            flash('Club created. Add its first league below, and appoint a club admin under Admins & roles.');
        }
    } elseif ($action === 'league') {
        $club = club_find((int)post_int('club_id'));
        $name = trim((string)($_POST['name'] ?? ''));
        $slug = slugify((string)($_POST['slug'] ?? '') ?: $name);
        if (!$club || !can($admin, 'league.create', scope_club((int)$club['id']))) {
            flash('Choose one of your clubs.', 'error');
        } elseif ($club['status'] !== 'active') {
            flash('This club is disabled. Ask a platform admin to enable it first.', 'error');
        } elseif ($name === '') {
            flash('League name is required.', 'error');
        } elseif (club_active_league_count((int)$club['id']) >= (int)$club['league_cap']) {
            flash($club['name'] . ' is at its limit of ' . (int)$club['league_cap'] . ' active leagues. Archive one first or raise the limit.', 'error');
        } elseif (db_one('SELECT id FROM leagues WHERE club_id = ? AND slug = ?', [$club['id'], $slug])) {
            flash('That club already has a league with that short name.', 'error');
        } else {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                db_run(
                    'INSERT INTO leagues (club_id, name, slug, timezone, games_per_week, default_lock_time) VALUES (?, ?, ?, ?, ?, ?)',
                    [$club['id'], $name, $slug, $club['default_timezone'], 8, '20:45']
                );
                $newId = (int)$pdo->lastInsertId();
                $pdo->commit();
                audit('league.create', 'league', $newId, 'league', $newId, ['name' => $name, 'club' => $club['name']]);
                flash('League created. Use "Manage" on the Admin page to set it up.');
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
    } elseif ($action === 'archive' || $action === 'restore') {
        $league = league_find((int)post_int('league_id'));
        if (!$league || !can($admin, 'league.archive', scope_league((int)$league['id']))) {
            flash('You cannot change that league.', 'error');
        } else {
            $open = $action === 'archive' ? (int)db_value('SELECT COUNT(*) FROM seasons WHERE league_id = ? AND closed_at IS NULL', [$league['id']]) : 0;
            if ($open > 0) {
                flash('Close every season of this league first (Admin > Seasons > Close season), so its final results are saved. ' . $open . ' season' . ($open === 1 ? ' is' : 's are') . ' still open.', 'error');
            } elseif ($action === 'restore' && club_active_league_count((int)$league['club_id']) >= (int)$league['club_league_cap']) {
                flash('That club is at its league limit, so this one cannot be restored yet.', 'error');
            } else {
                db_run('UPDATE leagues SET status = ? WHERE id = ?', [$action === 'archive' ? 'archived' : 'active', $league['id']]);
                audit($action === 'archive' ? 'league.archive' : 'league.restore', 'league', (int)$league['id'], 'league', (int)$league['id'], ['name' => $league['name']]);
                flash($action === 'archive' ? 'League archived. Its members can no longer enter it; nothing was deleted.' : 'League restored.');
            }
        }
    } elseif ($action === 'club_settings') {
        $club = club_find((int)post_int('club_id'));
        $name = trim((string)($_POST['name'] ?? ''));
        $zone = trim((string)($_POST['timezone'] ?? ''));
        $fmt = ($_POST['time_format'] ?? '12') === '24' ? '24' : '12';
        if (!$club || !can($admin, 'club.settings', scope_club((int)$club['id']))) {
            flash('You cannot change that club.', 'error');
        } elseif ($club['status'] !== 'active' && !user_is_platform_admin($admin)) {
            flash('This club is disabled.', 'error');
        } elseif ($name === '' || !tz_is_valid($zone)) {
            flash('Enter a club name and choose a valid time zone.', 'error');
        } else {
            db_run('UPDATE clubs SET name = ?, default_timezone = ?, time_format = ? WHERE id = ?', [$name, $zone, $fmt, $club['id']]);
            audit('club.settings', 'club', (int)$club['id'], 'club', (int)$club['id'], ['name' => $name, 'timezone' => $zone, 'time_format' => $fmt]);
            flash('Club settings saved. The default zone applies to leagues created from now on; existing leagues keep theirs.');
        }
    } elseif ($action === 'club_disable' || $action === 'club_enable') {
        $club = club_find((int)post_int('club_id'));
        if (!$club || !can($admin, 'club.disable', scope_club((int)$club['id']))) {
            flash('Only a platform admin can disable or enable a club.', 'error');
        } else {
            $to = $action === 'club_disable' ? 'disabled' : 'active';
            db_run('UPDATE clubs SET status = ? WHERE id = ?', [$to, $club['id']]);
            audit($action === 'club_disable' ? 'club.disable' : 'club.enable', 'club', (int)$club['id'], 'club', (int)$club['id'], ['name' => $club['name']]);
            flash($to === 'disabled' ? 'Club disabled. Its members cannot enter any of its leagues; nothing was deleted.' : 'Club enabled.');
        }
    } elseif ($action === 'delete_league') {
        $league = league_find((int)post_int('league_id'));
        $typed = trim((string)($_POST['confirm_name'] ?? ''));
        if (!$league || !can($admin, 'league.delete', scope_league((int)$league['id']))) {
            flash('Only a platform admin can permanently delete a league.', 'error');
        } elseif ($league['status'] !== 'archived') {
            flash('Archive the league first. Only archived leagues can be deleted.', 'error');
        } elseif ($typed !== $league['name']) {
            flash('The name you typed does not match, so nothing was deleted.', 'error');
        } else {
            $lid = (int)$league['id'];
            audit('league.delete', 'club', (int)$league['club_id'], 'league', $lid, ['name' => $league['name'], 'club' => $league['club_name']]);
            $pdo = db();
            $pdo->beginTransaction();
            try {
                db_run("DELETE FROM admin_roles WHERE role = 'league' AND scope_id = ?", [$lid]);
                db_run("DELETE FROM settings WHERE scope_type = 'league' AND scope_id = ?", [$lid]);
                db_run('DELETE FROM leagues WHERE id = ?', [$lid]);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            flash('League "' . $league['name'] . '" and everything in it was permanently deleted.');
        }
    } elseif ($action === 'delete_club') {
        $club = club_find((int)post_int('club_id'));
        $typed = trim((string)($_POST['confirm_name'] ?? ''));
        if (!$club || !can($admin, 'club.delete', scope_platform())) {
            flash('Only a platform admin can permanently delete a club.', 'error');
        } elseif ($club['status'] !== 'disabled') {
            flash('Disable the club first. Only disabled clubs can be deleted.', 'error');
        } elseif (club_active_league_count((int)$club['id']) > 0) {
            flash('Archive or delete every league in the club first.', 'error');
        } elseif ($typed !== $club['name']) {
            flash('The name you typed does not match, so nothing was deleted.', 'error');
        } else {
            $cid = (int)$club['id'];
            $logoFile = (string)(club_settings($cid)['logo'] ?? '');
            audit('club.delete', 'platform', 0, 'club', $cid, ['name' => $club['name']]);
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $ids = array_map('intval', array_column(db_all('SELECT id FROM leagues WHERE club_id = ?', [$cid]), 'id'));
                foreach ($ids as $lid) {
                    db_run("DELETE FROM admin_roles WHERE role = 'league' AND scope_id = ?", [$lid]);
                    db_run("DELETE FROM settings WHERE scope_type = 'league' AND scope_id = ?", [$lid]);
                }
                db_run("DELETE FROM admin_roles WHERE role = 'club' AND scope_id = ?", [$cid]);
                db_run("DELETE FROM settings WHERE scope_type = 'club' AND scope_id = ?", [$cid]);
                db_run('DELETE FROM clubs WHERE id = ?', [$cid]);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            brand_delete_logo_file($logoFile);
            settings_scoped_all(true);
            flash('Club "' . $club['name'] . '" and everything in it was permanently deleted.');
        }
    } elseif ($action === 'cap') {
        $club = club_find((int)post_int('club_id'));
        $cap = (int)($_POST['league_cap'] ?? 0);
        if (!$club || !can($admin, 'club.set_cap', scope_club((int)$club['id']))) {
            flash('Only a platform admin can change the league limit.', 'error');
        } elseif ($cap >= 1 && $cap <= 100) {
            db_run('UPDATE clubs SET league_cap = ? WHERE id = ?', [$cap, $club['id']]);
            audit('club.set_cap', 'club', (int)$club['id'], 'club', (int)$club['id'], ['league_cap' => $cap]);
            flash('League limit updated.');
        }
    }
    redirect('/admin/leagues.php');
}

$clubs = administered_clubs($admin);
$clubIds = array_map(static fn($c) => (int)$c['id'], $clubs);
$leagues = $clubIds ? db_all(
    "SELECT l.*, (SELECT COUNT(*) FROM league_members m WHERE m.league_id = l.id AND m.status = 'active') AS members
     FROM leagues l WHERE l.club_id IN (" . implode(',', $clubIds) . ") ORDER BY l.name"
) : [];
$isPlatform = user_is_platform_admin($admin);
$byClub = [];
foreach ($leagues as $l) {
    $byClub[(int)$l['club_id']][] = $l;
}
layout_header('Clubs & leagues');
?>
<h1>Clubs &amp; leagues</h1>
<p class="sub">Each league has its own members, seasons and invites. A club's league limit counts active leagues only.</p>

<?php foreach ($clubs as $club): $mine = $byClub[(int)$club['id']] ?? []; ?>
  <div class="card">
    <strong><?= h($club['name']) ?></strong><?= $club['status'] === 'disabled' ? ' &middot; <span class="tag tag-miss">disabled</span>' : '' ?>
    <div class="muted"><?= club_active_league_count((int)$club['id']) ?> of <?= (int)$club['league_cap'] ?> active leagues &middot; default zone <?= h($club['default_timezone']) ?></div>
    <?php foreach ($mine as $l): ?>
      <form method="post" class="row" style="margin-top:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="league_id" value="<?= (int)$l['id'] ?>">
        <span><?= h($l['name']) ?> &middot; <?= (int)$l['members'] ?> members<?= $l['status'] === 'archived' ? ' &middot; archived' : '' ?></span>
        <button class="btn-small btn-secondary" type="submit" name="action" value="<?= $l['status'] === 'archived' ? 'restore' : 'archive' ?>"><?= $l['status'] === 'archived' ? 'Restore' : 'Archive' ?></button>
      </form>
      <?php if ($isPlatform && $l['status'] === 'archived'): ?>
      <form method="post" class="row" style="margin:2px 0 0 18px" onsubmit="return confirm('Permanently delete this league and ALL its seasons, teams, games, picks, members and invites? This cannot be undone.')">
        <?= csrf_field() ?>
        <input type="hidden" name="league_id" value="<?= (int)$l['id'] ?>">
        <input type="text" name="confirm_name" placeholder="Type the league name to delete it" size="30">
        <button class="btn-small btn-danger" type="submit" name="action" value="delete_league">Delete forever</button>
      </form>
      <?php endif; ?>
    <?php endforeach; ?>
    <form method="post" class="row" style="margin-top:10px">
      <?= csrf_field() ?>
      <input type="hidden" name="club_id" value="<?= (int)$club['id'] ?>">
      <input type="text" name="name" placeholder="New league name" required>
      <button class="btn-small" type="submit" name="action" value="league">Add league</button>
    </form>
    <p style="margin:8px 0 0"><a href="/admin/branding.php?club=<?= (int)$club['id'] ?>">Logo &amp; brand colour</a> &middot; <a href="/admin/theme.php?club=<?= (int)$club['id'] ?>">Themes</a></p>
    <details style="margin-top:10px"><summary>Club settings</summary>
    <form method="post" class="card" style="margin-top:6px">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="club_settings">
      <input type="hidden" name="club_id" value="<?= (int)$club['id'] ?>">
      <label class="field">Club name <input type="text" name="name" value="<?= h($club['name']) ?>" required></label>
      <label class="field">Default time zone for new leagues
        <select name="timezone"><?= timezone_options_html($club['default_timezone']) ?></select>
      </label>
      <label class="field">Clock for every league in the club
        <select name="time_format"><option value="12"<?= $club['time_format'] === '12' ? ' selected' : '' ?>>12-hour (8:45 PM)</option><option value="24"<?= $club['time_format'] === '24' ? ' selected' : '' ?>>24-hour (20:45)</option></select>
      </label>
      <button type="submit">Save club settings</button>
    </form></details>
    <?php if ($isPlatform): ?>
    <form method="post" class="row" style="margin-top:6px">
      <?= csrf_field() ?>
      <input type="hidden" name="club_id" value="<?= (int)$club['id'] ?>">
      <?php if ($club['status'] === 'active'): ?>
        <button class="btn-small btn-secondary" type="submit" name="action" value="club_disable" onclick="return confirm('Disable this club? Its members will be shut out of all its leagues until you enable it again.')">Disable club</button>
      <?php else: ?>
        <button class="btn-small" type="submit" name="action" value="club_enable">Enable club</button>
        <input type="text" name="confirm_name" placeholder="Type the club name to delete it" size="30">
        <button class="btn-small btn-danger" type="submit" name="action" value="delete_club" onclick="return confirm('Permanently delete this club? This cannot be undone.')">Delete club forever</button>
      <?php endif; ?>
    </form>
    <form method="post" class="row" style="margin-top:6px">
      <?= csrf_field() ?>
      <input type="hidden" name="club_id" value="<?= (int)$club['id'] ?>">
      <label class="field" style="margin:0">League limit <input type="number" name="league_cap" min="1" max="100" value="<?= (int)$club['league_cap'] ?>"></label>
      <button class="btn-small btn-secondary" type="submit" name="action" value="cap">Save limit</button>
    </form>
    <?php endif; ?>
  </div>
<?php endforeach; ?>

<?php if ($isPlatform): ?>
<h2>New club</h2>
<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="club">
  <label class="field">Club name <input type="text" name="name" required></label>
  <label class="field">Default time zone
    <select name="timezone"><?= timezone_options_html('America/Chicago') ?></select>
  </label>
  <label class="field">League limit <input type="number" name="league_cap" min="1" max="100" value="10"></label>
  <button type="submit">Create club</button>
</form>
<?php endif; ?>
<p class="center"><a href="/admin/index.php">Back to admin</a></p>
<?php layout_footer();
