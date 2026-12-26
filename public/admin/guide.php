<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

// The quick start guide for people who run a club or a league. Written for the screens as they are; every step has a
// button to the page where it is done. Club admins get both sections (a club admin can run a league too).
$admin = require_login();
begin_admin_scope($admin);
if (!user_is_admin($admin)) {
    deny_admin();
}
$isClubAdmin = (bool)administered_clubs($admin);

/** One numbered step: a title, a body (trusted HTML written here), and buttons to the pages involved. */
$n = 0;
$step = static function (string $title, string $body, array $links = []) use (&$n): void {
    $n++;
    echo '<div class="card"><span class="step-n">' . $n . '</span><strong>' . $title . '</strong><div class="guide-body">' . $body . '</div>';
    if ($links) {
        echo '<div class="guide-links">';
        foreach ($links as $url => $label) {
            echo '<a class="btn btn-small btn-secondary" href="' . h($url) . '">Open ' . h($label) . '</a> ';
        }
        echo '</div>';
    }
    echo '</div>';
};

layout_header('Quick start guide');
?>
<h1>Quick start guide</h1>
<p class="sub">For the people who run a club or a league.</p>

<div class="card">
  <strong>How it fits together</strong>
  <p>A <strong>club</strong> has one or more <strong>leagues</strong>. Each league has its own members and runs one <strong>season</strong> at a time. A season is a run of <strong>weeks</strong>, and each week has a few <strong>games</strong>. Members pick the winner of every game before the week's deadline, and the leaderboard does the rest.</p>
  <p>The <strong>club admin</strong> looks after the club: its leagues, its look and who runs each league. The <strong>league admin</strong> runs one league week to week. A club admin can do everything a league admin can, so a small club often has only one admin.</p>
  <p class="muted" style="margin-bottom:0">
    <?php if ($isClubAdmin): ?><a href="#club">Club admin steps</a> &middot; <?php endif; ?><a href="#league">League admin steps</a> &middot; <a href="/admin/index.php">Back to Admin</a>
  </p>
</div>

<?php if ($isClubAdmin): ?>
<h2 id="club">Club admin</h2>
<p class="sub">Do these once, when your club is new.</p>
<?php
$n = 0;
$step('See what is left', '<p>The <strong>Onboarding checklist</strong> shows what a club still needs before it can go live, and has a button on each item that takes you to the right page. Come back to it as you go.</p>',
    ['/admin/onboarding.php' => 'Onboarding checklist']);
$step('Check your club settings', '<p>Under <strong>Clubs &amp; leagues</strong>, find <strong>Club settings</strong>. Set the club name, the default time zone for new leagues, and whether times show on a 12-hour or 24-hour clock. A league can use a different time zone later.</p>',
    ['/admin/leagues.php' => 'Clubs & leagues']);
$step('Add your leagues', '<p>On the same page, use <strong>Add league</strong> for each league in your club (a Monday men&rsquo;s league and a Thursday mixed league, say). Every league has its own members, seasons and schedule.</p><p>Your club has a limit on how many active leagues it can have, shown on that page. Only the platform admin can raise it. You can <strong>Archive</strong> a league that is finished and restore it later.</p>',
    ['/admin/leagues.php' => 'Clubs & leagues']);
$step('Make it look like your club', '<p><strong>Logo &amp; brand colour:</strong> upload a logo (PNG, JPEG or WebP, up to 1 MB; a transparent PNG works best) and choose a main colour. If your logo is dark and hard to see on the header colour, tick <strong>Put the logo on a white background</strong>.</p><p><strong>Themes:</strong> pick a club theme (seasonal looks such as Thanksgiving or Hanukkah, or Dark). Tick <strong>Let league admins in this club choose their own theme</strong> only if you want each league to look different.</p>',
    ['/admin/branding.php' => 'Logo & brand colour', '/admin/theme.php' => 'Themes']);
$step('Appoint a league admin for each league', '<p>Under <strong>Admins &amp; roles</strong>, use <strong>Appoint a league admin</strong>: choose the person, then the league, then <strong>Make league admin</strong>.</p><p>They need an account first and must belong to one of your leagues. Send them the league&rsquo;s invite link (see League admin step 5 below), and once they have joined they show up in the list. You can also run a league yourself; a separate league admin is optional.</p>',
    ['/admin/admins.php' => 'Admins & roles']);
$step('Keep an eye on things', '<p>The <strong>Audit log</strong> records who changed what and when. The Onboarding checklist keeps telling you what is missing.</p><p>Some things only the platform admin can do: create or disable a club, raise the league limit, and appoint club admins. If you need one of those, ask them.</p>',
    ['/admin/audit.php' => 'Audit log']);
?>
<?php endif; ?>

<h2 id="league">League admin</h2>
<p class="sub">If you run more than one league, choose which one on the <a href="/admin/index.php">Admin home</a> (the <strong>Manage</strong> button). Every page below works on the league you chose there, and its name is shown on the page.</p>

<h3>Set up a season (once per season)</h3>
<?php
$n = 0;
$step('Check the league settings', '<p>Under <strong>Time zone &amp; format</strong>, set the league&rsquo;s time zone, the usual time picks lock each week (for example 8:45 pm), how many games a week there are, and the clock format.</p>',
    ['/admin/settings.php' => 'Time zone & format']);
$step('Create the season', '<p>On <strong>Seasons</strong>, type a name (such as &ldquo;Winter 2027&rdquo;) and press <strong>Create season</strong>. The first season you create becomes the active one automatically. For later ones, press <strong>Make active</strong> when you are ready: picks, standings and the leaderboard always use the active season.</p><p>On the same page you can set <strong>Drop worst</strong>: the number of each player&rsquo;s weakest weeks left out of their season total.</p>',
    ['/admin/seasons.php' => 'Seasons']);
$step('Add the teams', '<p>On <strong>Teams</strong>, add each team for the season. Teams belong to a season, so a new season needs its teams entered again. (If you import a schedule in the next step, it adds any team it has not seen, so you can skip this.)</p>',
    ['/admin/teams.php' => 'Teams']);
$step('Build the schedule', '<p><strong>The quick way:</strong> <strong>Import season (CSV)</strong> creates all the weeks and games from a spreadsheet. The columns are <code>week_number</code>, <code>game_date</code> (YYYY-MM-DD), <code>home_team</code> and <code>away_team</code>, plus optional <code>lock_time</code> (HH:MM, 24-hour) and <code>location</code>. The page shows the exact format. If any row has a problem, nothing is imported, so you can fix the file and try again.</p><p><strong>One week at a time:</strong> on <strong>Weeks &amp; schedule</strong>, enter the week number, game date and lock time and press <strong>Create week</strong>, then add that week&rsquo;s matchups on the page that opens.</p><p>Each week has a <strong>Visible to members</strong> tick box if you want to prepare a week before showing it.</p>',
    ['/admin/import.php' => 'Import season (CSV)', '/admin/schedule.php' => 'Weeks & schedule']);
$step('Invite your members', '<p>On <strong>Invites &amp; QR codes</strong>, press <strong>Create invite</strong>. Set how many people can use it and when it expires. Then copy the link to send it, or let people scan the QR code. One multi-use link can cover the whole league. People who already have an account just join; everyone else signs up through the link. You can revoke a link at any time.</p>',
    ['/admin/invites.php' => 'Invites & QR codes']);
$step('Look at it as a member', '<p>Open the site&rsquo;s home page to see this week&rsquo;s picks the way your members will.</p>',
    ['/index.php' => 'the picks page']);
?>

<h3>Every week</h3>
<?php
$n = 0;
$step('Members pick', '<p>Members choose a winner for every game on the picks page. Picks lock by themselves at the week&rsquo;s lock time and cannot be changed after that. If a matchup changes, fix it on the week&rsquo;s page <em>before</em> the lock time.</p>',
    ['/admin/schedule.php' => 'Weeks & schedule']);
$step('Enter the scores', '<p>After the games, open <strong>Weeks &amp; schedule</strong>, press <strong>Edit games &amp; scores</strong> for the week, and enter each game&rsquo;s final score under <strong>Scores</strong>, then <strong>Save scores</strong>. Results, the weekly leaderboard and the season leaderboard update straight away.</p><p>If a game has not been played yet, leave its score blank (or 0&ndash;0). It will not count until you enter the real score.</p>',
    ['/admin/schedule.php' => 'Weeks & schedule']);
$step('Help members when they get stuck', '<p>On <strong>Members</strong>, you can issue a password reset link for someone, and you will see any reset requests that need your help. You can also disable or remove a member.</p>',
    ['/admin/users.php' => 'Members']);
?>

<h3>At the end of the season</h3>
<?php
$n = 0;
$step('Close the season', '<p>On <strong>Seasons</strong>, press <strong>Close season</strong>. The final leaderboard and team standings are saved permanently and scores can no longer be changed. If some games were never scored, you will be asked to confirm with <strong>close anyway</strong>.</p><p>Download the <strong>results</strong> (and the picks, if you want them) as CSV files from the same page. Past seasons stay available to read as an archive.</p>',
    ['/admin/seasons.php' => 'Seasons']);
$step('Start the next season', '<p>Go back to the first steps: create the season, add the teams, build the schedule, and make it active. Your members stay in the league, so there is no need to invite them again.</p>',
    ['/admin/seasons.php' => 'Seasons']);
?>

<div class="card">
  <strong>Stuck?</strong>
  <p style="margin-bottom:0">Ask your club admin. Club admins ask the platform admin.</p>
</div>
<p class="center"><a href="/admin/index.php">Back to Admin</a></p>
<?php layout_footer();
