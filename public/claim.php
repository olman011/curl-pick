<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';
demo_block_guest();         // the demo's guest accounts cannot use this page

/* Accept an invitation to be the admin of a club. The link is single-use and tied to one email address. */
$token = trim((string)($_REQUEST['token'] ?? ''));
$invite = preg_match('/^[0-9a-f]{48}$/', $token)
    ? db_one('SELECT * FROM club_admin_invites WHERE token_hash = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP()', [hash('sha256', $token)])
    : null;
$club = $invite ? club_find((int)$invite['club_id']) : null;
if ($club && $club['status'] !== 'active') {
    $invite = null;
}
$viewer = current_user();
$existing = $invite ? db_one('SELECT id FROM users WHERE email = ?', [$invite['email']]) : null;

/** Spend the invitation and grant the role. False if someone used it a moment ago. */
function claim_finish(array $invite, int $userId): bool
{
    if (db_run('UPDATE club_admin_invites SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL', [$invite['id']])->rowCount() !== 1) {
        return false;
    }
    grant_role($userId, 'club', (int)$invite['club_id'], $invite['created_by'] !== null ? (int)$invite['created_by'] : null);
    $name = (string)db_value('SELECT name FROM users WHERE id = ?', [$userId]);
    audit('role.grant', 'club', (int)$invite['club_id'], 'user', $userId, ['role' => 'club', 'who' => $name, 'via' => 'invitation']);
    return true;
}

if (is_post() && $invite) {
    csrf_check();
    if ($viewer && strtolower($viewer['email']) === $invite['email']) {
        claim_finish($invite, (int)$viewer['id']);
        flash('You are now an admin of ' . $club['name'] . '.');
        redirect('/admin/index.php');
    } elseif (!$viewer && !$existing) {
        $name = trim((string)($_POST['name'] ?? ''));
        $problem = $name === '' ? 'Please enter your name.' : password_problem((string)($_POST['password'] ?? ''), (string)($_POST['password_confirm'] ?? ''));
        if ($problem) {
            flash($problem, 'error');
            redirect('/claim.php?token=' . urlencode($token));
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $userId = create_user($name, $invite['email'], (string)$_POST['password']);
            if (!claim_finish($invite, $userId)) {
                $pdo->rollBack();
                flash('That invitation has just been used.', 'error');
                redirect('/login.php');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        login_user(['id' => $userId]);
        flash('Welcome! You are now an admin of ' . $club['name'] . '. Create its first league under Clubs & leagues.');
        redirect('/admin/index.php');
    }
    redirect('/claim.php?token=' . urlencode($token));
}

layout_header('Club admin invitation', false);
?>
<h1>Club admin invitation</h1>
<?php if (!$invite): ?>
  <div class="card"><p>This invitation is invalid, expired, or already used.</p><a class="btn btn-secondary" href="/login.php">Back to sign in</a></div>
<?php elseif ($viewer && strtolower($viewer['email']) === $invite['email']): ?>
  <form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="token" value="<?= h($token) ?>">
    <p>Become an admin of <strong><?= h($club['name']) ?></strong>?</p>
    <button type="submit">Accept</button>
  </form>
<?php elseif ($viewer): ?>
  <div class="card"><p>This invitation is for a different email address than the account you are signed in with. Sign out and open the link again.</p></div>
<?php elseif ($existing): ?>
  <div class="card"><p>There is already an account for <strong><?= h($invite['email']) ?></strong>. Sign in with it, then open this link again.</p><a class="btn" href="/login.php">Sign in</a></div>
<?php else: ?>
  <p class="sub">You are invited to run <strong><?= h($club['name']) ?></strong>. Create your account for <strong><?= h($invite['email']) ?></strong>.</p>
  <form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="token" value="<?= h($token) ?>">
    <label class="field">Name <input type="text" name="name" required autocomplete="name"></label>
    <label class="field">Password <input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
    <label class="field">Confirm password <input type="password" name="password_confirm" required minlength="8" autocomplete="new-password"></label>
    <button type="submit">Create account and accept</button>
  </form>
<?php endif; ?>
<?php layout_footer();
