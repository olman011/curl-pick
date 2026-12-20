<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

// Platform-wide: who people write to about their data, and how long old pick detail is kept.
$admin = require_platform_admin();

if (is_post()) {
    csrf_check();
    $contact = trim((string)($_POST['privacy_contact'] ?? ''));
    $reviewed = trim((string)($_POST['privacy_reviewed_on'] ?? ''));
    $prior = (string)($_POST['retention_prior_seasons'] ?? '1');
    $enabled = !empty($_POST['retention_enabled']);
    if ($contact !== '' && !filter_var($contact, FILTER_VALIDATE_EMAIL)) {
        flash('Enter a valid email address for the privacy contact, or leave it empty.', 'error');
    } elseif ($reviewed !== '' && !(preg_match('/^\d{4}-\d{2}-\d{2}$/', $reviewed) && strtotime($reviewed) !== false)) {
        flash('Enter the review date as YYYY-MM-DD, or leave it empty.', 'error');
    } elseif (!ctype_digit($prior) || (int)$prior > 10) {
        flash('Prior seasons to keep must be a number from 0 to 10.', 'error');
    } else {
        scoped_setting_set('privacy_contact', $contact, 'platform', 0);
        scoped_setting_set('privacy_reviewed_on', $reviewed, 'platform', 0);
        scoped_setting_set('retention_prior_seasons', (string)(int)$prior, 'platform', 0);
        scoped_setting_set('retention_enabled', $enabled ? '1' : '0', 'platform', 0);
        audit('privacy.settings', 'platform', 0, null, null, [
            'contact_set' => $contact !== '', 'reviewed_on' => $reviewed, 'prior_seasons' => (int)$prior, 'trimming' => $enabled,
        ]);
        flash('Saved.');
    }
    redirect('/admin/privacy.php');
}

$plan = retention_plan();
$last = platform_setting('retention_last_run');
layout_header('Privacy & retention');
?>
<h1>Privacy &amp; retention</h1>
<p class="sub">Platform settings. <a href="/privacy.php">View the privacy notice</a></p>

<form method="post" class="card">
  <?= csrf_field() ?>
  <label class="field">Privacy contact (an address people can write to about their data)
    <input type="email" name="privacy_contact" value="<?= h(privacy_contact()) ?>" autocomplete="off">
  </label>
  <p class="muted">Shown in the privacy notice. Until it is set, the notice tells people to ask their league admin. Canada's Quebec law expects a named contact.</p>

  <label class="field">Privacy notice legally reviewed on (YYYY-MM-DD)
    <input type="text" name="privacy_reviewed_on" value="<?= h(privacy_reviewed_on()) ?>" placeholder="e.g. 2027-01-15" inputmode="numeric" autocomplete="off">
  </label>
  <p class="muted">Leave empty until a lawyer or privacy adviser has looked at the notice. Onboarding checklists show a warning for any club with a Canadian time zone while this is empty. This is a record you keep; it changes nothing else on the site.</p>

  <h2>Old pick detail</h2>
  <label class="field">Prior seasons to keep (besides the current one)
    <input type="number" name="retention_prior_seasons" min="0" max="10" value="<?= (int)retention_prior_seasons() ?>">
  </label>
  <label style="display:flex;gap:8px;align-items:flex-start;margin:10px 0">
    <input type="checkbox" name="retention_enabled" value="1" <?= retention_enabled() ? 'checked' : '' ?>>
    <span>Let the nightly job delete weekly picks of older seasons. Only seasons that are <strong>closed</strong> with their final results saved are touched, and only the picks: final leaderboards and standings are kept. This cannot be undone, so download the picks CSV for any season you want to keep in full first.</span>
  </label>
  <button type="submit">Save</button>
</form>

<div class="card">
  <strong>What the next run would do</strong>
  <?php if (!$plan): ?>
    <p class="muted">Nothing: every season is inside the keep window, already trimmed, or has no picks.</p>
  <?php else: ?>
    <table class="table">
      <tr><th>League</th><th>Season</th><th>Picks</th><th>Status</th></tr>
      <?php foreach ($plan as $p): ?>
        <tr>
          <td><?= h($p['league']) ?></td><td><?= h($p['season']) ?></td><td><?= (int)$p['picks'] ?></td>
          <td><?= $p['state'] === 'ready'
              ? (retention_enabled() ? 'will be trimmed' : 'ready (trimming is off)')
              : 'waiting: ' . h($p['reason']) ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>
  <p class="muted">Last nightly run: <?= $last !== '' ? h($last . ' UTC, ' . platform_setting('retention_last_summary')) : 'it has not run yet. Set up the timer (docs/PHASE6.md).' ?></p>
</div>
<?php layout_footer();
