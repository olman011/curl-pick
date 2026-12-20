<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';
demo_block_guest();         // the demo's guest accounts cannot use this page

$code = trim((string)($_REQUEST['code'] ?? ''));
$invite = $code !== '' ? find_usable_invite($code) : null;
$inviteLeague = $invite ? league_find((int)$invite['league_id']) : null;
if (!league_is_open($inviteLeague)) {
    $invite = null;          // the league (or its club) has been closed since the invite was made
}
$viewer = current_user();

/** Spend one use of an invite. False if someone else used the last one a moment ago. */
function invite_consume(int $inviteId): bool
{
    return db_run('UPDATE invites SET used_count = used_count + 1 WHERE id = ? AND used_count < max_uses', [$inviteId])->rowCount() === 1;
}

if (is_post() && $invite && $viewer) {
    // A signed-in person joining another league with the same account. One invite = one league.
    csrf_check();
    $leagueId = (int)$invite['league_id'];
    if (user_is_member((int)$viewer['id'], $leagueId)) {
        set_current_league($leagueId);
        flash('You are already in ' . $inviteLeague['name'] . '.');
        redirect('/index.php');
    }
    db()->beginTransaction();
    try {
        if (!invite_consume((int)$invite['id'])) {
            db()->rollBack();
            flash('That invite has just been used up. Ask for a fresh one.', 'error');
            redirect('/signup.php?code=' . urlencode($code));
        }
        league_add_member((int)$viewer['id'], $leagueId);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }
    set_current_league($leagueId);
    unset($_SESSION['pending_invite']);
    flash('Welcome to ' . $inviteLeague['name'] . '! Get your picks in.');
    redirect('/index.php');
}

if (is_post() && $invite && !$viewer) {
    csrf_check();
    if (!throttle_signup_allowed()) {
        flash('Too many sign-up attempts from this connection. Please wait a while and try again.', 'error');
        redirect('/signup.php?code=' . urlencode($code));
    }
    $name = trim((string)($_POST['name'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['password_confirm'] ?? '');

    $error = null;
    if ($name === '') {
        $error = 'Please enter your name.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (db_one('SELECT id FROM users WHERE email = ?', [$email])) {
        $error = 'That email already has an account. Use "Sign in to join" below to add this league to it.';
    } else {
        $error = password_problem($password, $confirm);
    }

    if ($error !== null) {
        flash($error, 'error');
    } else {
        db()->beginTransaction();
        try {
            if (!invite_consume((int)$invite['id'])) {
                db()->rollBack();
                flash('That invite has just been used up. Ask for a fresh one.', 'error');
                redirect('/signup.php?code=' . urlencode($code));
            }
            $userId = create_user($name, $email, $password);
            league_add_member($userId, (int)$invite['league_id']);
            db()->commit();
        } catch (Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
        login_user(['id' => $userId]);
        set_current_league((int)$invite['league_id']);
        flash('Welcome to ' . $inviteLeague['name'] . '! Get your picks in.');
        redirect('/index.php');
    }
    redirect('/signup.php?code=' . urlencode($code));
}

layout_header($viewer ? 'Join a league' : 'Create your account', false);
?>
<h1><?= $viewer ? 'Join a league' : 'Create your account' ?></h1>
<?php if (!$invite): ?>
  <div class="card">
    <p>This invite link is invalid, expired, or already used.</p>
    <p class="muted">Ask the league admin for a fresh invite link or QR code.</p>
    <a class="btn btn-secondary" href="/login.php">Back to sign in</a>
  </div>
<?php elseif ($viewer): ?>
  <?php $already = user_is_member((int)$viewer['id'], (int)$invite['league_id']); ?>
  <div class="card">
    <p>You are signed in as <strong><?= h($viewer['name']) ?></strong>.</p>
    <?php if ($already): ?>
      <p>You are already a member of <strong><?= h($inviteLeague['name']) ?></strong> (<?= h($inviteLeague['club_name']) ?>).</p>
      <a class="btn" href="/index.php">Go to my picks</a>
    <?php else: ?>
      <p>Join <strong><?= h($inviteLeague['name']) ?></strong> at <?= h($inviteLeague['club_name']) ?> with this account? Your other leagues are not affected.</p>
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="code" value="<?= h($code) ?>">
        <button type="submit">Join <?= h($inviteLeague['name']) ?></button>
      </form>
    <?php endif; ?>
  </div>
<?php else: ?>
  <p class="sub">You are invited to <strong><?= h($inviteLeague['name']) ?></strong> at <?= h($inviteLeague['club_name']) ?><?= $invite['label'] ? ' (' . h($invite['label']) . ')' : '' ?>. Pick a password you will remember.</p>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <input type="hidden" name="code" value="<?= h($code) ?>">
    <label class="field">Name
      <input type="text" name="name" required autocomplete="name" value="<?= h((string)($_POST['name'] ?? '')) ?>">
    </label>
    <label class="field">Email
      <input type="email" name="email" required autocomplete="email" autocapitalize="none" value="<?= h((string)($_POST['email'] ?? '')) ?>">
    </label>
    <label class="field">Password
      <input type="password" name="password" required minlength="8" autocomplete="new-password">
    </label>
    <label class="field">Confirm password
      <input type="password" name="password_confirm" required minlength="8" autocomplete="new-password">
    </label>
    <p class="muted">We keep your name, email and picks to run the league. <a href="/privacy.php" target="_blank" rel="noopener">Privacy notice</a></p>
    <button type="submit">Create account</button>
  </form>
  <p class="center">Already have an account? <a href="/login.php?invite=<?= h(urlencode($code)) ?>">Sign in to join</a></p>
<?php endif; ?>
<?php layout_footer();
