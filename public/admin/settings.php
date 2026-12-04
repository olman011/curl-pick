<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

require_admin();

// Common zones first (the ones clubs are likely to need), then everything else.
$common = [
    'America/Chicago' => 'Central (Chicago, Winnipeg)', 'America/New_York' => 'Eastern (New York)',
    'America/Toronto' => 'Eastern (Toronto)', 'America/Denver' => 'Mountain (Denver)',
    'America/Edmonton' => 'Mountain (Edmonton)', 'America/Phoenix' => 'Arizona (no daylight time)',
    'America/Regina' => 'Saskatchewan (no daylight time)', 'America/Los_Angeles' => 'Pacific (Los Angeles)',
    'America/Vancouver' => 'Pacific (Vancouver)', 'America/Anchorage' => 'Alaska',
    'America/Halifax' => 'Atlantic (Halifax)', 'America/St_Johns' => 'Newfoundland (UTC-3:30)',
];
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
        try {
            scoped_setting_set('timezone', $zone);
            scoped_setting_set('time_format', $format);
            flash('Saved. Every pick deadline keeps its exact moment; it now displays in ' . $zone . '.');
        } catch (Throwable $e) {
            flash('Could not save - has db/MIGRATION_phase1_settings.sql been run?', 'error');
        }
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
      <?php foreach ($common as $id => $label): ?>
        <option value="<?= h($id) ?>" <?= $id === $current ? 'selected' : '' ?>><?= h($label) ?> &mdash; <?= h($id) ?></option>
      <?php endforeach; ?>
      <?php if (!isset($common[$current])): ?><option value="<?= h($current) ?>" selected><?= h($current) ?></option><?php endif; ?>
      <optgroup label="All other zones">
        <?php foreach (DateTimeZone::listIdentifiers() as $id): if (isset($common[$id]) || $id === $current) continue; ?>
          <option value="<?= h($id) ?>"><?= h($id) ?></option>
        <?php endforeach; ?>
      </optgroup>
    </select>
  </label>
  <p class="muted">Admins enter pick-lock times in this zone, and every page names it. Changing it does not move any
    deadline in time; it only changes how the deadline is displayed.</p>
  <label class="field">Time format
    <select name="time_format" <?= $utc ? '' : 'disabled' ?>>
      <option value="12" <?= !time_is_24h() ? 'selected' : '' ?>>12-hour (8:45 PM)</option>
      <option value="24" <?= time_is_24h() ? 'selected' : '' ?>>24-hour (20:45)</option>
    </select>
  </label>
  <button type="submit" <?= $utc ? '' : 'disabled' ?>>Save</button>
</form>
<?php layout_footer();
