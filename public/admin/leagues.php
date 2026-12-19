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
            if ($action === 'restore' && club_active_league_count((int)$league['club_id']) >= (int)$league['club_league_cap']) {
                flash('That club is at its league limit, so this one cannot be restored yet.', 'error');
            } else {
                db_run('UPDATE leagues SET status = ? WHERE id = ?', [$action === 'archive' ? 'archived' : 'active', $league['id']]);
                audit($action === 'archive' ? 'league.archive' : 'league.restore', 'league', (int)$league['id'], 'league', (int)$league['id'], ['name' => $league['name']]);
                flash($action === 'archive' ? 'League archived. Its members can no longer enter it; nothing was deleted.' : 'League restored.');
            }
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
    <strong><?= h($club['name']) ?></strong>
    <div class="muted"><?= club_active_league_count((int)$club['id']) ?> of <?= (int)$club['league_cap'] ?> active leagues &middot; default zone <?= h($club['default_timezone']) ?></div>
    <?php foreach ($mine as $l): ?>
      <form method="post" class="row" style="margin-top:8px">
        <?= csrf_field() ?>
        <input type="hidden" name="league_id" value="<?= (int)$l['id'] ?>">
        <span><?= h($l['name']) ?> &middot; <?= (int)$l['members'] ?> members<?= $l['status'] === 'archived' ? ' &middot; archived' : '' ?></span>
        <button class="btn-small btn-secondary" type="submit" name="action" value="<?= $l['status'] === 'archived' ? 'restore' : 'archive' ?>"><?= $l['status'] === 'archived' ? 'Restore' : 'Archive' ?></button>
      </form>
    <?php endforeach; ?>
    <form method="post" class="row" style="margin-top:10px">
      <?= csrf_field() ?>
      <input type="hidden" name="club_id" value="<?= (int)$club['id'] ?>">
      <input type="text" name="name" placeholder="New league name" required>
      <button class="btn-small" type="submit" name="action" value="league">Add league</button>
    </form>
    <?php if ($isPlatform): ?>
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
