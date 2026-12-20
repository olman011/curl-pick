<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

$app = platform_name();
$contact = privacy_contact();
$prior = retention_prior_seasons();
$viewer = current_user();
$isPlatformAdmin = $viewer && user_is_platform_admin($viewer);
$reviewed = privacy_reviewed_on();
$contactHtml = $contact !== '' ? '<a href="mailto:' . h($contact) . '">' . h($contact) . '</a>' : 'your league admin';

layout_header('Privacy notice', (bool)$viewer);
?>
<h1>Privacy notice</h1>
<p class="sub"><?= h($app) ?> &middot; last updated <?= h(PRIVACY_NOTICE_UPDATED) ?></p>

<?php if ($isPlatformAdmin && ($contact === '' || $reviewed === '')): ?>
  <div class="card" style="border-left:4px solid #b45309">
    <strong>Only you can see this box.</strong>
    <?php if ($contact === ''): ?>No privacy contact address is set, so the notice tells people to ask their league admin. <?php endif; ?>
    <?php if ($reviewed === ''): ?>This notice has not been recorded as legally reviewed. It is a plain-language description of what the site does, not legal advice; have it reviewed before a Canadian club goes live. <?php endif; ?>
    <a href="/admin/privacy.php">Privacy &amp; retention settings</a>
  </div>
<?php endif; ?>

<div class="card">
  <h2>Who we are</h2>
  <p><?= h($app) ?> is a weekly pick'em game for curling leagues, run by The Hogline. Each curling club's own administrators run their leagues on it. Questions about your information: <?= $contactHtml ?>.</p>

  <h2>What we keep about you</h2>
  <ul>
    <li><strong>Your name and email address</strong>, which you give when you create your account.</li>
    <li><strong>Your password</strong>, stored only as a one-way scramble (a hash). Nobody, including us, can read it.</li>
    <li><strong>Which leagues you belong to</strong> and when you joined.</li>
    <li><strong>Your picks</strong> for each game, and when you made or changed them.</li>
    <li><strong>When you last signed in.</strong></li>
    <li><strong>Admin activity.</strong> If you are an administrator, a log records what you changed, when, and from which internet address.</li>
  </ul>
  <p>We do not collect your phone number, street address, date of birth, payment details or location. We do not use advertising or analytics trackers, and we do not sell or share your information.</p>

  <h2>Visitors who are not members</h2>
  <ul>
    <li><strong>The home page contact form.</strong> If you write to us through it, we keep the name, club, email address and message you send, so we can reply. Messages are deleted after 90 days.</li>
    <li><strong>The demo.</strong> Trying the demo creates a temporary guest account with a made-up name, in a pretend league. We do not ask for your name or email. The guest account and its picks are deleted after 24 hours.</li>
  </ul>

  <h2>Cookies and technical data</h2>
  <p>One cookie keeps you signed in. It is needed for the site to work and ends when you close your browser. To slow down password guessing, the site counts failed sign-ins and password-reset requests for a short time; those counters hold only scrambled values, not your email or address. The site is delivered through Cloudflare, which handles the web traffic on our behalf, and password-reset emails are sent through an email provider.</p>

  <h2>Who can see what</h2>
  <ul>
    <li><strong>Other members</strong> of your league see your name, your results and the leaderboard. They do not see your email address.</li>
    <li><strong>Administrators</strong> of a league you belong to can see your email address, and every time they view or export email addresses it is recorded. Administrators of a club see members of that club's leagues only.</li>
    <li><strong>The platform administrator</strong> can see everything, as needed to run the site and help members, and that is recorded too.</li>
  </ul>

  <h2>How long we keep it</h2>
  <ul>
    <li>Your account stays until you delete it (see below).</li>
    <?php if (retention_enabled()): ?>
    <li>Detailed weekly picks are kept for a league's current season and the <?= $prior === 1 ? 'one' : (int)$prior ?> season<?= $prior === 1 ? '' : 's' ?> before it. Older ones are removed once that season's final results have been saved.</li>
    <?php else: ?>
    <li>Detailed weekly picks are kept for as long as your account exists. When older seasons begin to be trimmed, only the picks are removed; each season's final results are kept (see the next point).</li>
    <?php endif; ?>
    <li>A season's <strong>final leaderboard and standings are kept permanently</strong> so past seasons can still be looked up. They show your name and your final numbers. If you delete your account, your name in those saved results is replaced with "Former member".</li>
    <li>Short-lived items such as used or expired password-reset links are removed after about a month.</li>
    <li>Backups of the database are made nightly and kept for a limited time, so a deleted account can remain in an older backup until that backup is removed. We do not restore a deleted account from a backup.</li>
  </ul>

  <h2>Your choices</h2>
  <ul>
    <li><strong>See your information:</strong> sign in, open <a href="/profile.php">My account</a> and choose "Download my data".</li>
    <li><strong>Correct it:</strong> change your name and password in My account. To change your email address, ask <?= $contactHtml ?>.</li>
    <li><strong>Delete it:</strong> "Delete my account" in My account removes your account, your picks and your league memberships, and replaces your name in saved season results with "Former member". If you run a league or club, hand that role over first.</li>
    <li>If you cannot sign in, or you would rather ask a person, write to <?= $contactHtml ?>.</li>
  </ul>

  <h2>Where it is stored</h2>
  <p>On a server in the United States. If you are in Canada or elsewhere, your information is stored and handled there, not in your own country.</p>

  <h2>Changes</h2>
  <p>If this notice changes in a way that matters, the date at the top changes with it.</p>
</div>
<p class="center"><a href="<?= $viewer ? '/profile.php' : '/login.php' ?>"><?= $viewer ? 'Back to My account' : 'Back to sign in' ?></a></p>
<?php layout_footer();
