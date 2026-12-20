<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

// Platform-wide: the public home page's contact inbox and the demo league.
$admin = require_platform_admin();

if (is_post()) {
    csrf_check();
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'settings') {
        $inbox = trim((string)($_POST['contact_inbox'] ?? ''));
        if ($inbox !== '' && !filter_var($inbox, FILTER_VALIDATE_EMAIL)) {
            flash('Enter a valid email address for the contact inbox, or leave it empty.', 'error');
        } else {
            scoped_setting_set('contact_inbox', $inbox, 'platform', 0);
            $wantDemo = !empty($_POST['demo_enabled']);
            if ($wantDemo && !demo_schema_ready()) {
                flash('Run php bin/migrate_phase7.php --apply first; the demo needs its database changes.', 'error');
            } else {
                scoped_setting_set('demo_enabled', $wantDemo ? '1' : '0', 'platform', 0);
                if ($wantDemo) {
                    demo_maintain();
                }
                audit('publicsite.settings', 'platform', 0, null, null, ['demo' => $wantDemo, 'inbox_set' => $inbox !== '']);
                flash('Saved.');
            }
        }
    } elseif ($do === 'reset_demo') {
        demo_reset();
        audit('demo.reset', 'platform', 0, null, null, []);
        flash('The demo was cleared and rebuilt. Any guests who were trying it were signed out.');
    } elseif ($do === 'delete_request' && table_present('contact_requests')) {
        db_run('DELETE FROM contact_requests WHERE id = ?', [(int)($_POST['id'] ?? 0)]);
        flash('Deleted.');
    }
    redirect('/admin/publicsite.php');
}

$requests = table_present('contact_requests') ? db_all('SELECT * FROM contact_requests ORDER BY id DESC LIMIT 100') : [];
$league = demo_league();
layout_header('Public site');
?>
<h1>Public site</h1>
<p class="sub">The home page everyone sees at <a href="/" target="_blank" rel="noopener">/</a>, and the demo league.</p>

<?php if (!demo_schema_ready()): ?>
<div class="flash flash-error">The database has not had the Phase 7 changes yet. Run <code>php bin/migrate_phase7.php --apply</code>; until then the home page works but the demo and the contact form do not.</div>
<?php endif; ?>

<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="do" value="settings">
  <label class="field">Where contact-form messages are emailed
    <input type="email" name="contact_inbox" value="<?= h(platform_setting('contact_inbox')) ?>" placeholder="empty = the first platform admin's email" autocomplete="off">
  </label>
  <p class="muted">Every message is also kept below, so nothing is lost if email is down. Email is only sent where the site's mail settings are filled in.</p>
  <label style="display:flex;gap:8px;align-items:flex-start;margin:10px 0">
    <input type="checkbox" name="demo_enabled" value="1" <?= demo_enabled() ? 'checked' : '' ?>>
    <span>Offer the demo league on the home page. Visitors get a throwaway guest account in a separate Demo Club, deleted after <?= (int)DEMO_GUEST_HOURS ?> hours.</span>
  </label>
  <button type="submit">Save</button>
</form>

<h2>Demo league</h2>
<div class="card">
  <?php if ($league): ?>
    <p><?= h($league['name']) ?> in <?= h((string)demo_club()['name']) ?>. Guests right now: <strong><?= demo_guest_count() ?></strong> (limit <?= (int)DEMO_MAX_GUESTS ?>). Guests who are over <?= (int)DEMO_GUEST_HOURS ?> hours old are removed each night.</p>
    <form method="post" onsubmit="return confirm('Clear the demo and rebuild it? Guests trying it right now will be signed out.')">
      <?= csrf_field() ?><input type="hidden" name="do" value="reset_demo">
      <button type="submit" class="btn-secondary btn-small">Clear and rebuild the demo</button>
    </form>
  <?php else: ?>
    <p class="muted">The demo is created the first time it is switched on.</p>
  <?php endif; ?>
</div>

<h2>Messages from the home page</h2>
<?php if (!$requests): ?>
  <div class="card muted">Nothing yet.</div>
<?php endif; ?>
<?php foreach ($requests as $r): ?>
  <div class="card">
    <strong><?= h($r['name']) ?></strong><?= $r['club'] !== '' ? ' &middot; ' . h($r['club']) : '' ?>
    &middot; <a href="mailto:<?= h($r['email']) ?>"><?= h($r['email']) ?></a>
    <div class="muted"><?= h(fmt_datetime($r['created_at'])) ?> &middot; <?= (int)$r['emailed'] === 1 ? 'emailed to you' : 'not emailed' ?></div>
    <p style="white-space:pre-wrap"><?= h($r['message']) ?></p>
    <form method="post" onsubmit="return confirm('Delete this message?')">
      <?= csrf_field() ?><input type="hidden" name="do" value="delete_request"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
      <button type="submit" class="btn-secondary btn-small">Delete</button>
    </form>
  </div>
<?php endforeach; ?>
<p class="muted">Messages are deleted automatically after 90 days.</p>
<p><a href="/admin/index.php">&larr; Admin</a></p>
<?php layout_footer();
