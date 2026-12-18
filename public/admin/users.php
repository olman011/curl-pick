<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

$admin = require_admin();
$issuedLink = null;

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $userId = post_int('user_id');

    $leagueId = current_league_id();
    $selfOrOutside = !$userId || $userId === (int)$admin['id'] || !user_in_current_league($userId);
    // Account-wide changes (admin flag, disable, delete) would also hit this person's other leagues,
    // so they are only allowed for someone who plays in this league and nowhere else.
    $shared = $userId && user_other_league_count($userId, $leagueId) > 0;

    if ($action === 'toggle_admin' && !$selfOrOutside) {
        $isAdminNow = (int)db_value('SELECT is_admin FROM users WHERE id = ?', [$userId]) === 1;
        if (!$isAdminNow && $shared) {
            flash('That person is also in another league, so they cannot be made an admin from here.', 'error');
        } else {
            db_run('UPDATE users SET is_admin = 1 - is_admin WHERE id = ?', [$userId]);
            flash('Member updated.');
        }
    } elseif ($action === 'toggle_active' && !$selfOrOutside) {
        if ($shared) {
            flash('That account is in other leagues too. Use "Remove from league" instead.', 'error');
        } else {
            db_run('UPDATE users SET is_active = 1 - is_active WHERE id = ?', [$userId]);
            flash('Member updated.');
        }
    } elseif ($action === 'remove' && !$selfOrOutside) {
        // They keep their account and their past picks in this league's history; they just stop being a member.
        league_remove_member($userId, $leagueId);
        flash('Removed from this league.');
    } elseif ($action === 'delete' && !$selfOrOutside) {
        // Picks and reset requests cascade away with the user; invites they created
        // just lose their "created by" link (see the foreign keys in schema.sql).
        $target = db_one('SELECT name FROM users WHERE id = ?', [$userId]);
        if ($target && $shared) {
            flash('That account is in other leagues too, so it cannot be deleted from here. Use "Remove from league".', 'error');
        } elseif ($target) {
            db_run('DELETE FROM users WHERE id = ?', [$userId]);
            flash($target['name'] . ' was deleted.');
        }
    } elseif ($action === 'issue_reset' && $userId && user_in_current_league($userId)) {
        $token = create_password_reset($userId, true);
        $resetUrl = base_url('/reset.php?token=' . $token);
        $_SESSION['issued_reset'] = ['user_id' => $userId, 'url' => $resetUrl];

        $target = db_one('SELECT name, email FROM users WHERE id = ?', [$userId]);
        if ($target && mail_is_configured()) {
            $appName = platform_name();
            $result = send_mail(
                $target['email'],
                $target['name'],
                "Reset your $appName password",
                "Hi {$target['name']},\n\n"
                    . "Use the link below to set a new password. It's valid for 3 days and works once.\n\n"
                    . "$resetUrl\n\n"
                    . "If you didn't request this, you can ignore this email.\n\n"
                    . $appName
            );
            if ($result['ok']) {
                flash('Reset link emailed to ' . $target['email'] . '.');
            } else {
                flash('Could not email the link automatically (' . $result['error'] . '). Use the copyable link below instead.', 'error');
            }
        } else {
            flash('Reset link created. Email is not configured, so copy the link below and send it manually.');
        }
        redirect('/admin/users.php');
    }
    redirect('/admin/users.php');
}

if (!empty($_SESSION['issued_reset'])) {
    $issuedLink = $_SESSION['issued_reset'];
    unset($_SESSION['issued_reset']);
}

$pending = db_all(
    'SELECT pr.id, pr.requested_at, u.id AS user_id, u.name, u.email
     FROM password_resets pr JOIN users u ON u.id = pr.user_id
     WHERE pr.used_at IS NULL AND pr.issued_at IS NULL
       AND u.id IN (SELECT user_id FROM league_members WHERE league_id = ? AND status = \'active\')
     ORDER BY pr.requested_at',
    [current_league_id()]
);
$users = db_all(
    "SELECT u.*, (SELECT COUNT(*) FROM league_members o WHERE o.user_id = u.id AND o.league_id <> ? AND o.status = 'active') AS other_leagues
     FROM users u JOIN league_members m ON m.user_id = u.id AND m.league_id = ? AND m.status = 'active'
     ORDER BY u.name",
    [current_league_id(), current_league_id()]
);

layout_header('Members');
?>
<h1>Members</h1>

<?php if ($issuedLink): ?>
  <div class="card">
    <strong>One-time reset link (valid 3 days)</strong>
    <p class="muted" style="margin:4px 0 8px">Also shown here as a backup, whether or not the email above went out.</p>
    <p class="mono"><?= h($issuedLink['url']) ?></p>
    <button class="btn-small btn-secondary" type="button" onclick="navigator.clipboard.writeText('<?= h($issuedLink['url']) ?>')">Copy link</button>
  </div>
<?php endif; ?>

<?php if ($pending): ?>
  <h2>Reset requests needing manual help</h2>
  <p class="sub">These members requested a reset, but the automatic email either failed or isn't configured - issue a link and send it yourself.</p>
  <?php foreach ($pending as $row): ?>
    <form method="post" class="card">
      <?= csrf_field() ?>
      <input type="hidden" name="user_id" value="<?= (int)$row['user_id'] ?>">
      <strong><?= h($row['name']) ?></strong>
      <div class="muted"><?= h($row['email']) ?> &middot; asked <?= h(fmt_datetime($row['requested_at'])) ?></div>
      <button class="btn-small" style="margin-top:10px" type="submit" name="action" value="issue_reset">Issue reset link</button>
    </form>
  <?php endforeach; ?>
<?php endif; ?>

<h2>Members of <?= h(current_league()['name']) ?></h2>
<?php foreach ($users as $row): ?>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>">
    <strong><?= h($row['name']) ?></strong><?= (int)$row['is_admin'] === 1 ? ' &middot; admin' : '' ?><?= (int)$row['is_active'] === 1 ? '' : ' &middot; disabled' ?>
    <div class="muted"><?= h($row['email']) ?> &middot; joined <?= h(fmt_date($row['created_at'])) ?></div>
    <div class="row" style="margin-top:10px">
      <button class="btn-small btn-secondary" type="submit" name="action" value="issue_reset">Reset link</button>
      <?php if ((int)$row['id'] !== (int)$admin['id']): ?>
        <button class="btn-small btn-secondary" type="submit" name="action" value="toggle_admin"><?= (int)$row['is_admin'] === 1 ? 'Remove admin' : 'Make admin' ?></button>
        <?php if ((int)$row['other_leagues'] === 0): ?>
        <button class="btn-small btn-danger" type="submit" name="action" value="toggle_active"><?= (int)$row['is_active'] === 1 ? 'Disable' : 'Enable' ?></button>
        <?php endif; ?>
        <button class="btn-small btn-danger" type="submit" name="action" value="remove"
                onclick="return confirm(<?= h(json_encode('Remove ' . $row['name'] . ' from this league? They keep their account and past results; they can rejoin with an invite.')) ?>)">Remove from league</button>
        <?php if ((int)$row['other_leagues'] === 0): ?>
        <button class="btn-small btn-danger" type="submit" name="action" value="delete"
                onclick="return confirm(<?= h(json_encode('Permanently delete ' . $row['name'] . '? All of their picks will be erased, which changes past pick counts and results. This cannot be undone. (Disable is the reversible option.)')) ?>)">Delete</button>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </form>
<?php endforeach; ?>
<p class="center"><a href="/admin/index.php">Back to admin</a></p>
<?php layout_footer();
