<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

// Read-only. Entries are never edited or deleted from the app.
$admin = require_login();
begin_admin_scope($admin);
if (!user_is_admin($admin)) {
    deny_admin();
}

[$visible, $visibleParams] = audit_visibility_sql($admin);
$perPage = 50;
$page = max(1, (int)(get_int('page') ?? 1));
$action = trim((string)($_GET['action'] ?? ''));

$where = $visible;
$params = $visibleParams;
if ($action !== '') {
    $where .= ' AND action = ?';
    $params[] = $action;
}
$total = (int)db_value("SELECT COUNT(*) FROM audit_log WHERE $where", $params);
$rows = db_all(
    "SELECT * FROM audit_log WHERE $where ORDER BY id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage),
    $params
);
$actions = db_all("SELECT DISTINCT action FROM audit_log WHERE $visible ORDER BY action", $visibleParams);

function scope_label(string $type, int $id): string
{
    if ($type === 'platform') {
        return 'Platform';
    }
    if ($type === 'club') {
        return 'Club: ' . (db_value('SELECT name FROM clubs WHERE id = ?', [$id]) ?: '#' . $id);
    }
    $r = db_one('SELECT l.name, c.name AS club FROM leagues l JOIN clubs c ON c.id = l.club_id WHERE l.id = ?', [$id]);
    return $r ? $r['club'] . ' / ' . $r['name'] : 'League #' . $id;
}

layout_header('Audit log');
?>
<h1>Audit log</h1>
<p class="sub">Who did what, where and when, within your scope. This list cannot be edited. <?= $total ?> entr<?= $total === 1 ? 'y' : 'ies' ?>.</p>
<form method="get" class="card">
  <label class="field">Show
    <select name="action" onchange="this.form.submit()">
      <option value="">Everything</option>
      <?php foreach ($actions as $a): ?><option value="<?= h($a['action']) ?>"<?= $a['action'] === $action ? ' selected' : '' ?>><?= h($a['action']) ?></option><?php endforeach; ?>
    </select>
  </label>
  <noscript><button type="submit" class="btn-small">Filter</button></noscript>
</form>
<?php foreach ($rows as $r):
    $d = $r['details'] ? (json_decode($r['details'], true) ?: []) : [];
    unset($d['client_ip_header']);
    $bits = [];
    foreach ($d as $k => $v) {
        $bits[] = $k . ': ' . (is_scalar($v) ? (string)$v : json_encode($v));
    }
?>
  <div class="card">
    <strong><?= h($r['action']) ?></strong>
    <span class="muted"> &middot; <?= h(fmt_datetime($r['created_at'])) ?></span>
    <div><?= h($r['actor_name'] !== '' ? $r['actor_name'] : 'system') ?> &middot; <?= h(scope_label($r['scope_type'], (int)$r['scope_id'])) ?></div>
    <?php if ($bits): ?><div class="muted"><?= h(implode(' · ', $bits)) ?></div><?php endif; ?>
    <?php if (user_is_platform_admin($admin)): ?><div class="muted">from <?= h($r['ip']) ?></div><?php endif; ?>
  </div>
<?php endforeach; ?>
<?php if (!$rows): ?><div class="card muted">Nothing recorded yet.</div><?php endif; ?>
<div class="row">
  <?php if ($page > 1): ?><a class="btn btn-small btn-secondary" href="?page=<?= $page - 1 ?>&amp;action=<?= h(urlencode($action)) ?>">Newer</a><?php endif; ?>
  <?php if ($page * $perPage < $total): ?><a class="btn btn-small btn-secondary" href="?page=<?= $page + 1 ?>&amp;action=<?= h(urlencode($action)) ?>">Older</a><?php endif; ?>
</div>
<p class="center"><a href="/admin/index.php">Back to admin</a></p>
<?php layout_footer();
