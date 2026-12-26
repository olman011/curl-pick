<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

/* Try the demo: no account, no password. A button makes a throwaway guest account in the Demo Club (see src/demo.php). */
define('APP_BASIC_THEME', true);            // always the Classic look (see branding_for)
$viewer = current_user();
if ($viewer && user_is_demo_guest($viewer)) {
    redirect('/index.php');
}

if (is_post()) {
    csrf_check();
    if ($viewer) {
        flash('You are already signed in. Sign out first if you want to try the demo.', 'error');
        redirect('/index.php');
    }
    $problem = demo_start_problem();
    if ($problem !== '') {
        flash($problem, 'error');
        redirect('/demo.php');
    }
    $uid = demo_create_guest();
    $guest = $uid ? db_one('SELECT * FROM users WHERE id = ?', [$uid]) : null;
    if (!$guest) {
        flash('The demo could not start just now. Please try again in a moment.', 'error');
        redirect('/demo.php');
    }
    login_user($guest);
    $league = demo_league();
    if ($league) {
        $_SESSION['league_id'] = (int)$league['id'];
    }
    flash('Welcome! Pick a winner for each game below, then look at Results and Leaders to see how it works.');
    redirect('/index.php');
}

layout_header('Try the demo', false);
$ready = demo_enabled();
?>
<h1>Try the demo</h1>
<p class="sub">See how picking works, with no account and nothing to sign up for.</p>
<div class="card">
  <?php if ($viewer): ?>
    <p>You are signed in as a member, so the demo is not needed. <a href="/index.php">Back to your picks</a>.</p>
  <?php elseif (!$ready): ?>
    <p>The demo is not available right now. <a href="/">Back to the home page</a>.</p>
  <?php else: ?>
    <p>You will join a pretend league called <strong>Demo League</strong> with a dozen made-up players. Pick the winner of each game for this week, then open <strong>Results</strong> and <strong>Leaders</strong> to see earlier weeks and the standings.</p>
    <ul>
      <li>Nothing here is real, and nothing you do affects any club.</li>
      <li>You get a temporary guest name. It, and everything you pick, is deleted after <?= (int)DEMO_GUEST_HOURS ?> hours.</li>
      <li>We do not ask for your name or email.</li>
    </ul>
    <form method="post">
      <?= csrf_field() ?>
      <button type="submit">Start the demo</button>
    </form>
  <?php endif; ?>
</div>
<p class="center"><a href="/">&larr; About Curl Pick</a></p>
<?php layout_footer();
