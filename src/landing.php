<?php
declare(strict_types=1);

/** The public home page, shown at "/" to anyone who is not signed in. */
function landing_page(): void
{
    define('APP_BASIC_THEME', true);        // always the Classic look (see branding_for)
    $demo = demo_enabled();
    $canContact = table_present('contact_requests');
    layout_header('Weekly pick\'em for curling leagues', false);
    ?>
<section class="hero">
  <h1>Curl Pick</h1>
  <p class="hero-line">A weekly pick&rsquo;em game for curling leagues. Members pick the winner of each game, and the leaderboard does the rest.</p>
  <div class="hero-actions">
    <?php if ($demo): ?><a class="btn" href="/demo.php">Try the demo</a><?php endif; ?>
    <a class="btn btn-secondary" href="/login.php">Member sign in</a>
  </div>
  <?php if ($demo): ?><p class="muted center">The demo needs no account. Pick a few games and see how it works.</p><?php endif; ?>
</section>

<h2 class="section-h">How a week works</h2>
<div class="steps">
  <div class="card"><span class="step-n">1</span><strong>The schedule goes up.</strong><p>An organizer enters or imports the week&rsquo;s games and sets the pick deadline.</p></div>
  <div class="card"><span class="step-n">2</span><strong>Members pick.</strong><p>On a phone or a computer, each member chooses a winner for every game before the deadline. Picks can be changed until then.</p></div>
  <div class="card"><span class="step-n">3</span><strong>Scores go in.</strong><p>The organizer enters final scores. Results, the weekly leaderboard and the season standings update right away.</p></div>
</div>

<h2 class="section-h">What your club gets</h2>
<div class="features">
  <div class="card"><strong>Weekly and season leaderboards</strong><p>See who won the week and who leads the season, with an option to drop each member&rsquo;s worst weeks.</p></div>
  <div class="card"><strong>Results with upsets</strong><p>Every finished game shows the winner and which picks were right, and marks the games where the underdog won.</p></div>
  <div class="card"><strong>Your club&rsquo;s own look</strong><p>Upload your logo, choose your colors or a seasonal theme, and the whole site wears them.</p></div>
  <div class="card"><strong>Several leagues in one club</strong><p>Run a Monday men&rsquo;s league and a Thursday mixed league side by side, each with its own members, seasons and time zone.</p></div>
  <div class="card"><strong>Seasons that close</strong><p>When a season ends, the final standings are saved for good and past seasons stay available to read.</p></div>
  <div class="card"><strong>Simple to run</strong><p>Invite members with a link, import a schedule, and give a few volunteers admin access for just their league or club.</p></div>
  <div class="card"><strong>Respects members&rsquo; data</strong><p>Members can download or delete their own data, and old weekly pick detail can be cleared out after a season is closed. <a href="/privacy.php">Read the privacy notice</a>.</p></div>
</div>

<h2 class="section-h" id="contact">Interested for your club?</h2>
<?php if ($canContact): ?>
<form method="post" action="/contact.php" class="card">
  <?= csrf_field() ?>
  <p class="muted">Tell us a little about your club and we will get back to you by email.</p>
  <label class="field">Your name
    <input type="text" name="name" required maxlength="120" autocomplete="name">
  </label>
  <label class="field">Club or league
    <input type="text" name="club" maxlength="160" autocomplete="organization">
  </label>
  <label class="field">Email
    <input type="email" name="email" required maxlength="190" autocomplete="email" autocapitalize="none">
  </label>
  <label class="field">Message
    <textarea name="message" rows="4" required maxlength="2000"></textarea>
  </label>
  <div class="hp" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
  <button type="submit">Send</button>
</form>
<?php else: ?>
<div class="card"><p>Contact details will be added here soon.</p></div>
<?php endif; ?>
<p class="center muted">Already a member? <a href="/login.php">Sign in</a></p>
<?php
    layout_footer();
}
