<?php 
declare(strict_types=1);

function layout_header(string $title, bool $chrome = true): void
{
    $user = current_user();
    $league = $user ? current_league() : null;
    // The header shows the club; the footer says Curl Pick. Signed-out pages show the platform name.
    $appName = $league ? (string)$league['club_name'] : platform_name();
    $adminMode = $user && acting_league() !== null;
    $myLeagues = ($chrome && $user) ? ($adminMode ? administered_leagues($user) : leagues_for_user((int)$user['id'])) : [];
    $branding = branding_for($league);
    $previewing = theme_preview_key() !== null;
    $themeKey = $previewing ? theme_active_key() : $branding['theme'];
    $theme = themes_available()[$themeKey];
    $palette = $previewing ? null : $branding['palette'];
    $themeColor = $palette ? $palette['--navy'] : $theme['theme_color'];
    $logo = $branding['logo'];
    $logoChip = $branding['logo_chip'];
    ?>
<!doctype html>
<html lang="en" data-theme="<?= h($themeKey) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="<?= h($themeColor) ?>">
<title><?= h($title) ?> &middot; <?= h($appName) ?></title>
<link rel="icon" type="image/svg+xml" href="/assets/rock.svg">
<link rel="stylesheet" href="<?= h(asset_url('/assets/app.css')) ?>">
<?php if ($theme['css'] !== null): ?>
<link rel="stylesheet" href="<?= h(asset_url('/assets/themes/' . $theme['css'])) ?>">
<?php endif; ?>
<?php if ($palette): ?>
<style><?= brand_css($palette) ?></style>
<?php endif; ?>
</head>
<body>
<header class="topbar">
  <a class="brand" href="/">
    <?php if ($logo): ?>
    <img class="brand-logo<?= $logoChip ? ' chip' : '' ?>" src="<?= h($logo) ?>" alt="" height="30">
    <?php else: ?>
    <img class="brand-icon" src="/assets/rock.svg" alt="" width="30" height="19">
    <?php endif; ?>
    <?= h($appName) ?>
  </a>
  <?php if ($chrome && $user): ?>
    <a class="topbar-user" href="/profile.php"><?= h($user['name']) ?></a>
  <?php endif; ?>
</header>

<?php if ($chrome && $user && $league): ?>
  <?php if (count($myLeagues) > 1): ?>
  <form method="post" action="/switch.php" class="league-switch">
    <?= csrf_field() ?>
    <?php if ($adminMode): ?><input type="hidden" name="admin" value="1"><?php endif; ?>
    <input type="hidden" name="back" value="<?= h((string)strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?')) ?>">
    <label><?= $adminMode ? 'Administering' : 'League' ?>
      <select name="league_id" onchange="this.form.submit()">
        <?php foreach ($myLeagues as $l): ?>
          <option value="<?= (int)$l['id'] ?>"<?= (int)$l['id'] === (int)$league['id'] ? ' selected' : '' ?>><?= h($l['club_name'] . ' - ' . $l['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <noscript><button type="submit" class="btn-small">Go</button></noscript>
  </form>
  <?php else: ?>
  <div class="league-label"><?= $adminMode ? 'Administering: ' : '' ?><?= h($league['name']) ?></div>
  <?php endif; ?>
<?php endif; ?>

<?php if ($chrome && $user): ?>
<nav class="tabs">
  <a href="/index.php">Picks</a>
  <a href="/results.php">Results</a>
  <a href="/leaderboard.php">Leaders</a>
  <a href="/standings.php">Standings</a>
  <?php if (user_is_admin($user)): ?><a href="/admin/index.php">Admin</a><?php endif; ?>
</nav>
<?php endif; ?>

<main class="wrap">
<?php if ($previewing): ?>
  <div class="flash flash-ok">Previewing the <?= h($theme['label']) ?> theme &mdash; only you can see this.
    <a href="/admin/theme.php">Back to themes</a> &middot; <a href="?theme_preview=off">Stop previewing</a></div>
<?php endif; ?>
<?php if ($user && user_is_demo_guest($user)): ?>
  <div class="demo-banner"><strong>Demo.</strong> You are <?= h($user['name']) ?>, a temporary guest in a pretend league. Nothing here is real, and your guest account and picks are deleted after <?= (int)DEMO_GUEST_HOURS ?> hours. <a href="/logout.php">Leave the demo</a> &middot; <a href="/#contact">Want this for your club?</a></div>
<?php endif; ?>
<?php foreach (take_flashes() as $flash): ?>
  <div class="flash flash-<?= h($flash['type']) ?>"><?= h($flash['message']) ?></div>
<?php endforeach; ?>
<?php
}

function layout_footer(): void
{
    ?>
</main>
<footer class="foot"><?php if (current_league()): ?>Picks lock at <?= h(fmt_clock(league_default_lock_time())) ?> game day &middot; times shown in <?= h(league_timezone_label()) ?> &middot; <?php endif; ?><?= h(platform_name()) ?> &middot; <a href="/privacy.php">Privacy</a></footer>
</body>
</html>
<?php
}

/** Signed in but not in any league (removed, or the league was archived): say so plainly. */
function layout_no_league(): void
{
    layout_header('No league', false);
    ?>
<h1>You are not in a league</h1>
<div class="card">
  <p>Your account is not a member of any active league right now.</p>
  <p class="muted">Ask a league admin for an invite link, then open it while signed in to join.</p>
  <?php if (user_is_admin(current_user())): ?><a class="btn" href="/admin/index.php">Admin</a> <?php endif; ?><a class="btn btn-secondary" href="/profile.php">Your profile</a> <a class="btn btn-secondary" href="/logout.php">Sign out</a>
</div>
<?php
    layout_footer();
    exit;
}
