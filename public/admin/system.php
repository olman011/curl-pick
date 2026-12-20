<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

// Platform admin only: is this installation healthy and fully set up? Read-only.
$admin = require_platform_admin();
$checks = system_checks();
$bad = count(array_filter($checks, static fn($c) => $c['status'] === 'bad'));
$warn = count(array_filter($checks, static fn($c) => $c['status'] === 'warn'));
$mark = ['ok' => '&#10003;', 'warn' => '&#9888;', 'bad' => '&#10007;', 'info' => '&middot;'];

layout_header('System check');
?>
<h1>System check</h1>
<p class="sub"><?= $bad ? "$bad problem" . ($bad === 1 ? '' : 's') . ' to fix' : 'No problems' ?><?= $warn ? ", $warn thing" . ($warn === 1 ? '' : 's') . ' to look at' : '' ?>.
  Backups and disk health are checked on the server by <code>ops/check-health.sh</code>; this page covers what the web app can see.</p>
<div class="card">
  <table>
    <?php foreach ($checks as $c): ?>
      <tr>
        <td style="width:2em;text-align:center"><?= $mark[$c['status']] ?></td>
        <td><strong><?= h($c['label']) ?></strong><br><span class="muted"><?= h($c['detail']) ?></span></td>
      </tr>
    <?php endforeach; ?>
  </table>
</div>
<p class="center"><a href="/admin/index.php">Back to Admin</a></p>
<?php layout_footer();
