<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

$admin = require_admin();
$clubScope = scope_league(current_league_id());
$canClubSettings = can($admin, 'club.settings', $clubScope);

$utc = time_is_utc();

if (is_post()) {
    csrf_check();
    $zone = trim((string)($_POST['timezone'] ?? ''));
    $format = ($_POST['time_format'] ?? '12') === '24' ? '24' : '12';
    if (!$utc) {
        flash('Time zones can be changed after the time migration has been run (see docs/PHASE1.md).', 'error');
    } elseif (!tz_is_valid($zone)) {
        flash('Choose a time zone from the list.', 'error');
    } else {
        $lock = trim((string)($_POST['default_lock_time'] ?? ''));
        $games = (int)($_POST['games_per_week'] ?? 0);
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $lock) || $games < 1 || $games > 30) {
            flash('Enter the usual lock time as HH:MM and 1 to 30 games per week.', 'error');
            redirect('/admin/settings.php');
        }
        // The zone, usual lock time and games per week belong to this league; the 12/24-hour clock to the whole club.
        db_run('UPDATE leagues SET timezone = ?, default_lock_time = ?, games_per_week = ? WHERE id = ?', [$zone, $lock, $games, current_league_id()]);
        if ($canClubSettings && $format !== current_league()['club_time_format']) {
            db_run('UPDATE clubs SET time_format = ? WHERE id = ?', [$format, (int)current_league()['club_id']]);
            audit('club.time_format', 'club', (int)current_league()['club_id'], 'club', (int)current_league()['club_id'], ['time_format' => $format]);
        }
        audit('league.settings', 'league', current_league_id(), 'league', current_league_id(), ['timezone' => $zone, 'lock' => $lock, 'games' => $games]);
        flash('Saved. Every pick deadline keeps its exact moment; it now displays in ' . $zone . '.');
    }
    redirect('/admin/settings.php');
}

$current = league_timezone_name();
$nowLocal = new DateTimeImmutable('now', league_timezone());
layout_header('Settings');
?>
<h1>Time &amp; display</h1>
<p class="sub">Currently <?= h($nowLocal->format(time_is_24h() ? 'D M j, H:i' : 'D M j, g:i A') . ' ' . tz_abbrev($nowLocal)) ?>
  &middot; <?= $utc ? 'times are stored in UTC' : 'times are still stored in the old local format' ?>.</p>

<?php if (!$utc): ?>
  <div class="card">The time migration hasn't been run yet, so the time zone can't be changed here. Your site uses
    <strong><?= h($current) ?></strong> from the config file. See <code>docs/PHASE1.md</code>.</div>
<?php endif; ?>

<form method="post" class="card">
  <?= csrf_field() ?>
  <label class="field">League time zone
    <select name="timezone" <?= $utc ? '' : 'disabled' ?>>
      <?= timezone_options_html($current) ?>
    </select>
  </label>
  <p class="muted">Admins enter pick-lock times in this zone, and every page names it. Changing it does not move any
    deadline in time; it only changes how the deadline is displayed.</p>
  <label class="field">Usual pick lock time (in the league's zone)
    <input type="time" name="default_lock_time" value="<?= h(league_default_lock_time()) ?>" required>
  </label>
  <label class="field">Games per week
    <input type="number" name="games_per_week" min="1" max="30" value="<?= (int)league_games_per_week() ?>" required>
  </label>
  <p class="muted">The lock time is what new weeks start with and what the footer shows; each week can still have its own.</p>
  <label class="field">Time format
    <select name="time_format" <?= $utc && $canClubSettings ? '' : 'disabled' ?>>
      <option value="12" <?= !time_is_24h() ? 'selected' : '' ?>>12-hour (8:45 PM)</option>
      <option value="24" <?= time_is_24h() ? 'selected' : '' ?>>24-hour (20:45)</option>
    </select>
  </label>
  <?php if (!$canClubSettings): ?><p class="muted">The clock style applies to every league in the club, so only a club admin can change it.</p><?php endif; ?>
  <button type="submit" <?= $utc ? '' : 'disabled' ?>>Save</button>
</form>
<?php layout_footer();
