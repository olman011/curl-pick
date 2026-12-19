<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

/*
 * Themes, at three levels. The look a page gets is decided in src/branding.php:
 * league theme (if the club allows it), then club theme, then club brand colour, then the platform default.
 */
$admin = require_login();
begin_admin_scope($admin);
if (!user_is_admin($admin)) {
    deny_admin();
}
$themes = themes_available();
$offered = themes_offered();
$league = current_league();
$clubId = (int)(get_int('club') ?? 0) ?: ($league ? (int)$league['club_id'] : 0);
$club = $clubId ? club_find($clubId) : null;
$isPlatform = user_is_platform_admin($admin);
$canClub = $club && can($admin, 'club.brand', scope_club($clubId));
$leagueInClub = $league && $club && (int)$league['club_id'] === $clubId;
$allowed = $club ? club_allows_league_themes($clubId) : false;
$canLeague = $leagueInClub && $allowed && can($admin, 'league.theme', scope_league((int)$league['id']));

/** Remove a theme-type setting so the level falls back to the next one. */
$clear = static function (string $name, string $type, int $id): void {
    db_run('DELETE FROM settings WHERE scope_type = ? AND scope_id = ? AND name = ?', [$type, $id, $name]);
    settings_scoped_all(true);
};

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $choice = (string)($_POST['theme'] ?? '');
    if ($action === 'league_theme' && $canLeague) {
        if ($choice === '') {
            $clear('theme', 'league', (int)$league['id']);
        } elseif (in_array($choice, $offered, true)) {
            scoped_setting_set('theme', $choice, 'league', (int)$league['id']);
        } else {
            flash('Pick one of the listed themes.', 'error');
            redirect('/admin/theme.php');
        }
        audit('theme.change', 'league', (int)$league['id'], 'league', (int)$league['id'], ['theme' => $choice ?: null]);
        flash($choice === '' ? 'This league now uses the club look.' : 'League theme set to ' . $themes[$choice]['label'] . '.');
    } elseif ($action === 'club_theme' && $canClub) {
        if ($choice === '') {
            $clear('theme', 'club', $clubId);
        } elseif (in_array($choice, $offered, true)) {
            scoped_setting_set('theme', $choice, 'club', $clubId);
        } else {
            flash('Pick one of the listed themes.', 'error');
            redirect('/admin/theme.php?club=' . $clubId);
        }
        audit('theme.change', 'club', $clubId, 'club', $clubId, ['theme' => $choice ?: null]);
        flash($choice === '' ? 'The club now uses its brand colour (or the platform default).' : 'Club theme set to ' . $themes[$choice]['label'] . '.');
    } elseif ($action === 'club_policy' && $canClub) {
        $on = !empty($_POST['league_theme_allowed']) ? '1' : '0';
        scoped_setting_set('league_theme_allowed', $on, 'club', $clubId);
        audit('theme.policy', 'club', $clubId, 'club', $clubId, ['league_theme_allowed' => $on === '1']);
        flash($on === '1' ? 'League admins in this club can now choose their own theme.' : 'League themes are switched off. Leagues use the club look.');
    } elseif ($action === 'platform_theme' && $isPlatform) {
        if (!isset($themes[$choice])) {
            flash('Pick one of the listed themes.', 'error');
        } else {
            scoped_setting_set('theme', $choice, 'platform', 0);
            audit('theme.change', 'platform', 0, null, null, ['theme' => $choice]);
            flash('Platform default theme is now ' . $themes[$choice]['label'] . '. Clubs without their own choice or colour see it.');
        }
    } elseif ($action === 'offered' && $isPlatform) {
        $picked = array_values(array_intersect(array_keys($themes), (array)($_POST['offer'] ?? [])));
        if (!in_array('classic', $picked, true)) {
            $picked[] = 'classic';
        }
        scoped_setting_set('themes_offered', count($picked) === count($themes) ? '' : implode(',', $picked), 'platform', 0);
        audit('theme.offered', 'platform', 0, null, null, ['offered' => $picked]);
        flash('Saved which themes clubs and leagues may choose from.');
    } else {
        flash('You cannot change that.', 'error');
    }
    redirect('/admin/theme.php' . ($clubId ? '?club=' . $clubId : ''));
}

$platformNow = scoped_setting_get('theme', 'classic', [['platform', 0]]);
$clubNow = $clubId ? (club_settings($clubId)['theme'] ?? '') : '';
$leagueNow = $league ? (settings_scoped_all()['league'][(int)$league['id']]['theme'] ?? '') : '';

/** Radio cards for a list of theme keys. $none = label of the "no choice here" option, or null for no such option. */
$cards = static function (string $name, array $keys, string $current, ?string $none) use ($themes): void {
    if ($none !== null) { ?>
    <label class="card" style="display:block;cursor:pointer">
      <input type="radio" name="<?= h($name) ?>" value="" <?= $current === '' ? 'checked' : '' ?> style="margin:0 8px 0 0"><strong><?= h($none) ?></strong>
    </label>
    <?php }
    foreach ($keys as $key) { $t = $themes[$key]; ?>
    <label class="card" style="display:block;cursor:pointer">
      <div style="display:flex;align-items:center;gap:10px">
        <input type="radio" name="<?= h($name) ?>" value="<?= h($key) ?>" <?= $key === $current ? 'checked' : '' ?> style="margin:0">
        <strong><?= h($t['label']) ?></strong>
        <?= $key === $current ? '<span class="tag tag-open">chosen</span>' : '' ?>
        <span style="margin-left:auto;display:flex;gap:4px">
          <?php foreach ($t['swatches'] as $color): ?><span style="width:18px;height:18px;border-radius:50%;background:<?= h($color) ?>;border:1px solid rgba(0,0,0,.2)"></span><?php endforeach; ?>
        </span>
      </div>
      <p class="sub" style="margin:8px 0 0"><?= h($t['description']) ?></p>
      <p style="margin:8px 0 0;font-size:14px"><a href="/index.php?theme_preview=<?= h($key) ?>">Preview this theme</a></p>
    </label>
    <?php }
};

layout_header('Themes');
?>
<h1>Themes</h1>
<p class="sub">The look is chosen in this order: the league's theme (if its club allows that), then the club's theme, then the club's brand colour, then the platform default. Preview shows a theme only to you.</p>

<?php if ($leagueInClub): ?>
<h2><?= h($league['name']) ?> (this league)</h2>
<?php if ($canLeague): ?>
<form method="post">
  <?= csrf_field() ?><input type="hidden" name="action" value="league_theme">
  <?php $cards('theme', $offered, $leagueNow, 'Use the club look'); ?>
  <button type="submit">Save league theme</button>
</form>
<?php elseif (!$allowed): ?>
<p class="muted">The club has not allowed league admins to choose their own theme.<?= $canClub ? ' You can switch that on below.' : '' ?></p>
<?php endif; ?>
<?php endif; ?>

<?php if ($club && $canClub): ?>
<h2><?= h($club['name']) ?> (the club)</h2>
<form method="post">
  <?= csrf_field() ?><input type="hidden" name="action" value="club_theme">
  <?php $cards('theme', $offered, $clubNow, 'No club theme (use the brand colour, or the platform default)'); ?>
  <button type="submit">Save club theme</button>
</form>
<form method="post" class="card" style="margin-top:12px">
  <?= csrf_field() ?><input type="hidden" name="action" value="club_policy">
  <label><input type="checkbox" name="league_theme_allowed" value="1" <?= $allowed ? 'checked' : '' ?>> Let league admins in this club choose their own theme</label>
  <p><button class="btn-small" type="submit">Save</button></p>
</form>
<p><a href="/admin/branding.php?club=<?= (int)$clubId ?>">Logo and brand colour for this club</a></p>
<?php endif; ?>

<?php if ($isPlatform): ?>
<h2>Platform default</h2>
<p class="sub">Used by the sign-in pages and by any club with no theme and no brand colour.</p>
<form method="post">
  <?= csrf_field() ?><input type="hidden" name="action" value="platform_theme">
  <?php $cards('theme', array_keys($themes), $platformNow, null); ?>
  <button type="submit">Use as the platform default</button>
</form>
<h2>Themes clubs and leagues may choose</h2>
<form method="post" class="card">
  <?= csrf_field() ?><input type="hidden" name="action" value="offered">
  <?php foreach ($themes as $key => $t): ?>
    <label style="display:block;margin:4px 0"><input type="checkbox" name="offer[]" value="<?= h($key) ?>" <?= in_array($key, $offered, true) ? 'checked' : '' ?> <?= $key === 'classic' ? 'disabled checked' : '' ?>> <?= h($t['label']) ?></label>
  <?php endforeach; ?>
  <p class="muted">Classic is always offered. A club or league that already chose a theme you remove goes back to the next level down.</p>
  <button class="btn-small" type="submit">Save</button>
</form>
<?php endif; ?>
<p class="center"><a href="/admin/index.php">Back to admin</a></p>
<?php layout_footer();
