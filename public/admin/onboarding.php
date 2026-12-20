<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

// What is left before a club can go live. Club admins see their own clubs; the platform admin sees every club.
$admin = require_login();
begin_admin_scope($admin);
$clubs = administered_clubs($admin);
if (!$clubs) {
    deny_admin();
}
$clubId = get_int('club') ?: (int)$clubs[0]['id'];
$club = null;
foreach ($clubs as $c) {
    if ((int)$c['id'] === $clubId) {
        $club = $c;
    }
}
if (!$club) {
    deny_admin();      // a club that is not yours is simply not available
}
$report = club_onboarding((int)$club['id']);
$mark = ['done' => '&#10003;', 'todo' => '&#9675;', 'blocker' => '&#9888;', 'info' => '&middot;'];

layout_header('Onboarding checklist');
?>
<h1>Onboarding checklist</h1>
<p class="sub"><?= h($club['name']) ?>
  <?php if (count($clubs) > 1): ?>&middot;
    <?php foreach ($clubs as $c): if ((int)$c['id'] === (int)$club['id']) { continue; } ?>
      <a href="/admin/onboarding.php?club=<?= (int)$c['id'] ?>"><?= h($c['name']) ?></a>
    <?php endforeach; ?>
  <?php endif; ?></p>

<div class="card" style="border-left:4px solid <?= $report['blockers'] ? '#b91c1c' : ($report['ready'] ? '#15803d' : '#b45309') ?>">
  <?php if ($report['blockers']): ?>
    <strong>Not ready: do not go live yet.</strong> <?= (int)$report['blockers'] ?> item<?= $report['blockers'] === 1 ? '' : 's' ?> must be fixed first.
  <?php elseif ($report['ready']): ?>
    <strong>Ready.</strong> Everything required is done.
  <?php else: ?>
    <strong><?= (int)$report['todo'] ?> required item<?= $report['todo'] === 1 ? '' : 's' ?> left.</strong>
  <?php endif; ?>
</div>

<?php $group = null; foreach ($report['items'] as $i): ?>
  <?php if ($i['group'] !== $group): if ($group !== null) { echo '</table></div>'; } $group = $i['group']; ?>
    <h2><?= h($group) ?></h2><div class="card"><table>
  <?php endif; ?>
  <tr>
    <td style="width:2em;text-align:center"><?= $mark[$i['status']] ?></td>
    <td><strong><?= h($i['label']) ?></strong><?= $i['status'] === 'todo' && !$i['required'] ? ' <span class="muted">(optional)</span>' : '' ?>
      <?php if ($i['hint'] !== ''): ?><br><span class="muted"><?= h($i['hint']) ?></span><?php endif; ?></td>
  </tr>
<?php endforeach; if ($group !== null) { echo '</table></div>'; } ?>
<p class="muted">This list reads the live data each time you open it; nothing needs ticking. Backups and monitoring are checked on the server (<code>docs/ONBOARDING.md</code>).</p>
<p class="center"><a href="/admin/index.php">Back to Admin</a></p>
<?php layout_footer();
