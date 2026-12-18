<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

/*
 * Clubs and leagues. Until Phase 3 introduces platform and club admin roles, any admin account can use this page.
 * A league creator is added to the new league as a member, so they can run it.
 */
$admin = require_platform_admin();
if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'club') {
        $name = trim((string)($_POST['name'] ?? ''));
        $zone = trim((string)($_POST['timezone'] ?? 'America/Chicago'));
        $cap = max(1, min(100, (int)($_POST['league_cap'] ?? 10)));
        $slug = slugify((string)($_POST['slug'] ?? '') ?: $name);
        if ($name === '') {
            flash('Club name is required.', 'error');
        } elseif (!tz_is_valid($zone)) {
            flash('Choose a valid time zone.', 'error');
        } elseif (db_one('SELECT id FROM clubs WHERE slug = ?', [$slug])) {
            flash('A club with that short name already exists.', 'error');
        } else {
            db_run('INSERT INTO clubs (name, slug, league_cap, default_timezone) VALUES (?, ?, ?, ?)', [$name, $slug, $cap, $zone]);
            flash('Club created. Add its first league below.');
        }
    } elseif ($action === 'league') {
        $club = club_find((int)post_int('club_id'));
        $name = trim((string)($_POST['name'] ?? ''));
        $slug = slugify((string)($_POST['slug'] ?? '') ?: $name);
        if (!$club) {
            flash('Choose a club.', 'error');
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
                league_add_member((int)$admin['id'], $newId);
                $pdo->commit();
                flash('League created, and you were added to it. Switch to it from the header to set it up.');
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
        }
    } elseif ($action === 'archive' || $action === 'restore') {
        $league = league_find((int)post_int('league_id'));
        if ($league) {
            if ($action === 'restore' && club_active_league_count((int)$league['club_id']) >= (int)$league['club_league_cap']) {
                flash('That club is at its league limit, so this one cannot be restored yet.', 'error');
            } else {
                db_run('UPDATE leagues SET status = ? WHERE id = ?', [$action === 'archive' ? 'archived' : 'active', $league['id']]);
                flash($action === 'archive' ? 'League archived. Its members can no longer enter it; nothing was deleted.' : 'League restored.');
            }
        }
    } elseif ($action === 'cap') {
        $club = club_find((int)post_int('club_id'));
        $cap = (int)($_POST['league_cap'] ?? 0);
        if ($club && $cap >= 1 && $cap <= 100) {
            db_run('UPDATE clubs SET league_cap = ? WHERE id = ?', [$cap, $club['id']]);
            flash('League limit updated.');
        }
    }
    redirect('/admin/leagues.php');
}

$clubs = db_all('SELECT * FROM clubs ORDER BY name');
$leagues = db_all(
    "SELECT l.*, (SELECT COUNT(*) FROM league_members m WHERE m.league_id = l.id AND m.status = 'active') AS members
     FROM leagues l ORDER BY l.name"
);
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
    <form method="post" class="row" style="margin-top:6px">
      <?= csrf_field() ?>
      <input type="hidden" name="club_id" value="<?= (int)$club['id'] ?>">
      <label class="field" style="margin:0">League limit <input type="number" name="league_cap" min="1" max="100" value="<?= (int)$club['league_cap'] ?>"></label>
      <button class="btn-small btn-secondary" type="submit" name="action" value="cap">Save limit</button>
    </form>
  </div>
<?php endforeach; ?>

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
<p class="center"><a href="/admin/index.php">Back to admin</a></p>
<?php layout_footer();
