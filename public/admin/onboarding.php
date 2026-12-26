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

/** The "go do it" control for a checklist item, or '' if this person may not use that page. */
$goTo = static function (?array $link) use ($admin, $club): string {
    if (!$link) {
        return '';
    }
    $label = 'Open ' . $link['label'];
    switch ($link['level']) {
        case 'platform':
            return can($admin, 'platform.settings', scope_platform())
                ? '<a class="btn btn-small btn-secondary" href="' . h($link['url']) . '">' . h($label) . '</a>' : '';
        case 'club':
            return can($admin, 'club.settings', scope_club((int)$club['id']))
                ? '<a class="btn btn-small btn-secondary" href="' . h($link['url']) . '">' . h($label) . '</a>' : '';
        case 'league':
            $lid = (int)$link['league'];
            if (!can($admin, 'league.manage', scope_league($lid))) {
                return '';
            }
            // The admin pages work on one league at a time; this switches to that league first, then opens the page.
            return '<form method="post" action="/switch.php" style="margin:0">' . csrf_field()
                . '<input type="hidden" name="admin" value="1"><input type="hidden" name="league_id" value="' . $lid . '">'
                . '<input type="hidden" name="back" value="' . h($link['url']) . '">'
                . '<button class="btn-small btn-secondary" type="submit">' . h($label) . '</button></form>';
    }
    return '';
};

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

<p class="muted">New to running a club or league? Read the <a href="/admin/guide.php">Quick start guide</a>.</p>
<?php $group = null; foreach ($report['items'] as $i): ?>
  <?php if ($i['group'] !== $group): if ($group !== null) { echo '</table></div>'; } $group = $i['group']; ?>
    <h2><?= h($group) ?></h2><div class="card"><table>
  <?php endif; ?>
  <tr>
    <td style="width:2em;text-align:center"><?= $mark[$i['status']] ?></td>
    <td><strong><?= h($i['label']) ?></strong><?= $i['status'] === 'todo' && !$i['required'] ? ' <span class="muted">(optional)</span>' : '' ?>
      <?php if ($i['hint'] !== ''): ?><br><span class="muted"><?= h($i['hint']) ?></span><?php endif; ?>
      <?php $go = $i['status'] === 'done' ? '' : $goTo($i['link'] ?? null); if ($go !== ''): ?><div style="margin-top:6px"><?= $go ?></div><?php endif; ?></td>
  </tr>
<?php endforeach; if ($group !== null) { echo '</table></div>'; } ?>
<p class="muted">This list reads the live data each time you open it; nothing needs ticking. Backups and monitoring are checked on the server (<code>docs/ONBOARDING.md</code>).</p>
<p class="center"><a href="/admin/index.php">Back to Admin</a></p>
<?php layout_footer();
