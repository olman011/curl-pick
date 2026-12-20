<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';
demo_block_guest();         // the demo's guest accounts cannot use this page

$user = require_login();

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'profile') {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            flash('Name cannot be empty.', 'error');
        } else {
            db_run('UPDATE users SET name = ? WHERE id = ?', [$name, $user['id']]);
            flash('Profile updated.');
        }
    } elseif ($action === 'password') {
        $current = (string)($_POST['current_password'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        $confirm = (string)($_POST['password_confirm'] ?? '');
        if (($problem = reauth_problem($user, $current)) !== null) {
            flash($problem, 'error');
        } elseif (($problem = password_problem($password, $confirm)) !== null) {
            flash($problem, 'error');
        } else {
            db_run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            flash('Password changed.');
        }
    } elseif ($action === 'delete_account') {
        $blockers = account_erase_blockers((int)$user['id']);
        if (($problem = reauth_problem($user, (string)($_POST['current_password'] ?? ''))) !== null) {
            flash($problem, 'error');
        } elseif ($blockers) {
            flash('You still hold ' . implode(' and ', $blockers) . '. Ask the admin above you to remove it first, so your league is not left without an administrator.', 'error');
        } elseif (trim((string)($_POST['confirm_word'] ?? '')) !== 'DELETE') {
            flash('Type DELETE in capital letters to confirm.', 'error');
        } else {
            audit('account.delete_self', 'platform', 0, 'user', (int)$user['id']);
            account_erase((int)$user['id']);
            logout_user();
            redirect('/login.php?deleted=1');
        }
    }
    redirect('/profile.php');
}

layout_header('My account');
?>
<h1>My account</h1>
<p class="sub"><?= h($user['email']) ?><?= user_is_admin($user) ? ' &middot; admin' : '' ?></p>

<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="profile">
  <label class="field">Display name
    <input type="text" name="name" required value="<?= h($user['name']) ?>">
  </label>
  <button type="submit">Save name</button>
</form>

<form method="post" class="card">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="password">
  <label class="field">Current password
    <input type="password" name="current_password" required autocomplete="current-password">
  </label>
  <label class="field">New password
    <input type="password" name="password" required minlength="8" autocomplete="new-password">
  </label>
  <label class="field">Confirm new password
    <input type="password" name="password_confirm" required minlength="8" autocomplete="new-password">
  </label>
  <button type="submit">Change password</button>
</form>

<h2>Your data</h2>
<form method="post" action="/export_me.php" class="card">
  <?= csrf_field() ?>
  <p>Download a copy of what <?= h(platform_name()) ?> holds about you: your account, leagues, picks and results, as one file.</p>
  <label class="field">Your password
    <input type="password" name="current_password" required autocomplete="current-password">
  </label>
  <button type="submit">Download my data</button>
  <p class="muted"><a href="/privacy.php">Read the privacy notice</a></p>
</form>

<?php $blockers = account_erase_blockers((int)$user['id']); ?>
<form method="post" class="card" onsubmit="return confirm('Permanently delete your account? This cannot be undone.')">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="delete_account">
  <strong>Delete my account</strong>
  <p>This removes your account, your picks and your place in every league. Past seasons keep their final results, with your name replaced by "Former member". It cannot be undone.</p>
  <?php if ($blockers): ?>
    <p class="muted">You cannot delete your account yet: you still hold <?= h(implode(' and ', $blockers)) ?>. Ask the admin above you to remove it first.</p>
  <?php else: ?>
    <label class="field">Your password
      <input type="password" name="current_password" required autocomplete="current-password">
    </label>
    <label class="field">Type DELETE to confirm
      <input type="text" name="confirm_word" required autocomplete="off" autocapitalize="characters">
    </label>
    <button type="submit" class="btn-danger">Delete my account</button>
  <?php endif; ?>
</form>

<a class="btn btn-secondary" href="/logout.php">Sign out</a>
<?php layout_footer();
