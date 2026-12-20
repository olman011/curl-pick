<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

// An invite link followed by someone who already has an account: remember it across the sign-in.
$inviteCode = trim((string)($_GET['invite'] ?? ''));
if (preg_match('/^[a-f0-9]{32}$/', $inviteCode)) {
    $_SESSION['pending_invite'] = $inviteCode;
}
if (current_user()) {
    redirect(!empty($_SESSION['pending_invite']) ? '/signup.php?code=' . urlencode((string)$_SESSION['pending_invite']) : '/index.php');
}

if (is_post()) {
    csrf_check();
    $emailTried = (string)($_POST['email'] ?? '');
    $wait = throttle_login_wait($emailTried);
    if ($wait > 0) {
        // Too many wrong passwords lately. Say so without checking this attempt, so a correct guess does not get through.
        flash('Too many unsuccessful sign-in attempts. Please wait ' . rate_wait_text($wait) . ' and try again. If you have forgotten your password, use the link below.', 'error');
        redirect('/login.php');
    }
    $user = attempt_login($emailTried, (string)($_POST['password'] ?? ''));
    if ($user) {
        throttle_login_ok($emailTried);
        $pending = (string)($_SESSION['pending_invite'] ?? '');
        login_user($user);
        unset($_SESSION['pending_invite']);
        redirect(preg_match('/^[a-f0-9]{32}$/', $pending) ? '/signup.php?code=' . urlencode($pending) : '/index.php');
    }
    throttle_login_failed($emailTried);
    flash('Email or password is incorrect.', 'error');
    redirect('/login.php');
}

layout_header('Sign in', false);
?>
<h1>Sign in</h1>
<?php if (($_GET['deleted'] ?? '') === '1'): ?><div class="card">Your account has been deleted. Thank you for playing.</div><?php endif; ?>
<p class="sub">Members only. Ask the league admin for an invite link if you do not have an account.</p>
<form method="post" class="card">
  <?= csrf_field() ?>
  <label class="field">Email
    <input type="email" name="email" required autocomplete="email" autocapitalize="none">
  </label>
  <label class="field">Password
    <input type="password" name="password" required autocomplete="current-password">
  </label>
  <button type="submit">Sign in</button>
</form>
<p class="center"><a href="/forgot.php">Forgot your password?</a></p>
<?php layout_footer();
