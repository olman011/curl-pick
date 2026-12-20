<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

$admin = require_admin();
$scope = scope_league(current_league_id());

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add') {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            flash('Season name is required.', 'error');
        } elseif (db_one('SELECT id FROM seasons WHERE name = ? AND league_id = ?', [$name, current_league_id()])) {
            flash('A season named "' . $name . '" already exists.', 'error');
        } else {
            db_run('INSERT INTO seasons (league_id, name) VALUES (?, ?)', [current_league_id(), $name]);
            $newId = (int)db()->lastInsertId();
            // First season ever created becomes active automatically.
            if (!season_active()) {
                season_activate($newId);
            }
            flash('Season created.');
        }
    } elseif ($action === 'activate') {
        $id = post_int('season_id');
        if ($id && season_find($id)) {
            season_activate($id);
            flash('Active season switched. Picks, standings, and the leaderboard now use this season.');
        }
    } elseif ($action === 'rename') {
        $id = post_int('season_id');
        $name = trim((string)($_POST['name'] ?? ''));
        if ($id && $name !== '' && season_find($id)) {
            if (db_one('SELECT id FROM seasons WHERE name = ? AND league_id = ? AND id <> ?', [$name, current_league_id(), $id])) {
                flash('A season named "' . $name . '" already exists.', 'error');
            } else {
                db_run('UPDATE seasons SET name = ? WHERE id = ? AND league_id = ?', [$name, $id, current_league_id()]);
                flash('Season renamed.');
            }
        }
    } elseif ($action === 'set_drop_weeks') {
        $id = post_int('season_id');
        $drop = post_int('drop_weeks');
        if ($id && $drop !== null && $drop >= 0 && season_find($id)) {
            db_run('UPDATE seasons SET drop_weeks = ? WHERE id = ? AND league_id = ?', [$drop, $id, current_league_id()]);
            flash('Drop-weeks updated.');
        } else {
            flash('Enter a whole number of 0 or more.', 'error');
        }
    } elseif ($action === 'hide' || $action === 'unhide') {
        $id = post_int('season_id');
        $season = $id ? season_find($id) : null;
        if ($season && $action === 'hide' && (int)$season['is_active'] === 1) {
            flash('Cannot hide the active season. Activate a different one first.', 'error');
        } elseif ($season) {
            db_run('UPDATE seasons SET is_hidden = ? WHERE id = ? AND league_id = ?', [$action === 'hide' ? 1 : 0, $id, current_league_id()]);
            flash($action === 'hide' ? 'Season hidden from members.' : 'Season is visible again.');
        }
    } elseif ($action === 'close') {
        $id = (int)(post_int('season_id') ?? 0);
        $err = can($admin, 'season.close', $scope) ? season_close($id, (int)$admin['id'], !empty($_POST['force'])) : 'You cannot close seasons.';
        if ($err) {
            flash($err, 'error');
        } else {
            $sn = season_find($id);
            audit('season.close', 'league', current_league_id(), 'season', $id, ['season' => $sn['name'] ?? '']);
            flash('Season closed. Its final leaderboard and team standings are saved permanently.');
        }
    } elseif ($action === 'reopen') {
        $id = (int)(post_int('season_id') ?? 0);
        $sn = $id ? season_find($id) : null;
        if ($sn && !empty($sn['picks_trimmed_at'])) {
            flash('This season cannot be reopened: its weekly pick detail was removed, so the results could not be rebuilt.', 'error');
        } elseif ($sn && can($admin, 'season.reopen', $scope) && season_reopen($id)) {
            audit('season.reopen', 'league', current_league_id(), 'season', $id, ['season' => $sn['name']]);
            flash('Season reopened. Its results are calculated from the picks again.');
        } else {
            flash('Only a club admin can reopen a closed season.', 'error');
        }
    } elseif ($action === 'delete') {
        $id = post_int('season_id');
        $season = $id ? season_find($id) : null;
        if ($season && (int)$season['is_active'] === 1) {
            flash('Cannot delete the active season. Activate a different one first.', 'error');
        } elseif ($season) {
            db_run('DELETE FROM seasons WHERE id = ? AND league_id = ?', [$id, current_league_id()]);
            flash('Season and all its teams, weeks, games, and picks were deleted.');
        }
    }
    redirect('/admin/seasons.php');
}

$seasons = seasons_all(true);
layout_header('Seasons');
?>
<h1>Seasons</h1>
<p class="sub">Picks, live standings, and the leaderboard always use the active season. Past seasons stay visible as a read-only archive. <strong>Close season</strong> saves the final leaderboard and team standings permanently, so they stay even after old weekly picks are trimmed. Download the CSVs first if you want the detail.</p>

<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="add">
  <label class="field">New season name
    <input type="text" name="name" placeholder="e.g. Winter 2027" required>
  </label>
  <button type="submit">Create season</button>
</form>

<?php foreach ($seasons as $season):
  $teamCount = (int)db_value('SELECT COUNT(*) FROM teams WHERE season_id = ?', [$season['id']]);
  $weekCount = (int)db_value('SELECT COUNT(*) FROM weeks WHERE season_id = ?', [$season['id']]);
  $isActive = (int)$season['is_active'] === 1;
  $isHidden = (int)$season['is_hidden'] === 1;
  $isClosed = season_is_closed($season);
  $unscored = $isClosed ? 0 : season_unscored_games((int)$season['id']);
?>
  <div class="card">
    <strong><?= h($season['name']) ?></strong><?= $isActive ? ' &middot; <span class="tag tag-open">active</span>' : '' ?><?= $isHidden ? ' &middot; <span class="tag tag-miss">hidden</span>' : '' ?><?= $isClosed ? ' &middot; <span class="tag tag-miss">closed</span>' : '' ?>
    <div class="muted"><?= $teamCount ?> teams &middot; <?= $weekCount ?> weeks</div>

    <form method="post" class="row" style="margin-top:10px;align-items:center">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="set_drop_weeks">
      <input type="hidden" name="season_id" value="<?= (int)$season['id'] ?>">
      <label class="field" style="margin:0">Drop worst
        <input type="number" name="drop_weeks" min="0" max="20" value="<?= (int)$season['drop_weeks'] ?>" style="width:70px">
      </label>
      <span class="muted">week(s) per player from the season leaderboard</span>
      <button class="btn-small btn-secondary" type="submit">Save</button>
    </form>

    <div class="row" style="margin-top:10px">
      <?php if ($isClosed): ?>
        <span class="muted">Closed <?= h(fmt_datetime($season['closed_at'])) ?>. Results are frozen.</span>
        <?php if (can($admin, 'season.reopen', $scope) && empty($season['picks_trimmed_at'])): ?>
        <form method="post" onsubmit="return confirm('Reopen this season? The saved final results are deleted and recalculated from the picks.')">
          <?= csrf_field() ?><input type="hidden" name="action" value="reopen"><input type="hidden" name="season_id" value="<?= (int)$season['id'] ?>">
          <button class="btn-small btn-secondary" type="submit">Reopen</button>
        </form>
        <?php endif; ?>
      <?php else: ?>
        <form method="post" onsubmit="return confirm('Close &quot;<?= h($season['name']) ?>&quot;? The final leaderboard and team standings are saved permanently and scores can no longer be changed.')">
          <?= csrf_field() ?><input type="hidden" name="action" value="close"><input type="hidden" name="season_id" value="<?= (int)$season['id'] ?>">
          <button class="btn-small" type="submit">Close season</button>
          <?php if ($unscored > 0): ?><label class="muted"><input type="checkbox" name="force" value="1"> close anyway (<?= $unscored ?> game<?= $unscored === 1 ? '' : 's' ?> unscored)</label><?php endif; ?>
        </form>
      <?php endif; ?>
      <a class="btn btn-small btn-secondary" href="/admin/export.php?season=<?= (int)$season['id'] ?>&amp;what=results">Download results (CSV)</a>
      <?php $keep = retention_season_state($season); ?>
      <?php if ($keep === 'trimmed'): ?>
        <span class="muted">Weekly pick detail was removed <?= h(fmt_datetime($season['picks_trimmed_at'])) ?>; the results are kept.</span>
      <?php else: ?>
        <a class="btn btn-small btn-secondary" href="/admin/export.php?season=<?= (int)$season['id'] ?>&amp;what=picks">Download picks (CSV)</a>
        <?php if ($keep === 'due'): ?><span class="muted">The weekly picks go in the next nightly cleanup. Download them now if you want to keep them.</span><?php endif; ?>
      <?php endif; ?>
    </div>
    <div class="row" style="margin-top:10px">
      <?php if (!$isActive): ?>
        <form method="post" onsubmit="return confirm('Make &quot;<?= h($season['name']) ?>&quot; the active season? Picks and live stats will switch to it immediately.')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="activate">
          <input type="hidden" name="season_id" value="<?= (int)$season['id'] ?>">
          <button class="btn-small" type="submit">Make active</button>
        </form>
        <a class="btn btn-small btn-secondary" href="/standings.php?season=<?= (int)$season['id'] ?>">View archive</a>
        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="<?= $isHidden ? 'unhide' : 'hide' ?>">
          <input type="hidden" name="season_id" value="<?= (int)$season['id'] ?>">
          <button class="btn-small btn-secondary" type="submit"><?= $isHidden ? 'Unhide' : 'Hide from members' ?></button>
        </form>
        <form method="post" onsubmit="return confirm('Delete &quot;<?= h($season['name']) ?>&quot; and ALL its teams, weeks, games, and picks? This cannot be undone.')">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="season_id" value="<?= (int)$season['id'] ?>">
          <button class="btn-small btn-danger" type="submit">Delete</button>
        </form>
      <?php else: ?>
        <a class="btn btn-small btn-secondary" href="/admin/teams.php">Manage teams</a>
        <a class="btn btn-small btn-secondary" href="/admin/schedule.php">Manage schedule</a>
      <?php endif; ?>
    </div>
  </div>
<?php endforeach; ?>
<p class="center"><a href="/admin/index.php">Back to admin</a></p>
<?php layout_footer();
