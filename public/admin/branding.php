<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

/* A club's logo and main colour. Club admins and platform admins. The club is the one being administered
   (or ?club=ID for a club with no league yet). */
$admin = require_club_admin();
$clubId = (int)(get_int('club') ?? 0);
if ($clubId === 0) {
    $cur = current_league();
    $clubId = $cur ? (int)$cur['club_id'] : 0;
}
if ($clubId === 0) {
    $first = administered_clubs($admin)[0] ?? null;
    $clubId = $first ? (int)$first['id'] : 0;
}
$club = $clubId ? club_find($clubId) : null;
if (!$club || !can($admin, 'club.brand', scope_club($clubId))) {
    deny_admin();
}

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'logo') {
        $err = brand_store_logo($_FILES['logo'] ?? [], $clubId);
        if ($err) {
            flash($err, 'error');
        } else {
            audit('branding.logo', 'club', $clubId, 'club', $clubId, ['action' => 'upload']);
            flash('Logo saved. It now shows in the header for everyone in the club.');
        }
    } elseif ($action === 'logo_chip') {
        $on = !empty($_POST['logo_chip']) ? '1' : '0';
        scoped_setting_set('logo_chip', $on, 'club', $clubId);
        audit('branding.logo', 'club', $clubId, 'club', $clubId, ['white_background' => $on === '1']);
        flash($on === '1' ? 'The logo now sits on a white background.' : 'The logo now sits directly on the header colour.');
    } elseif ($action === 'logo_remove') {
        brand_remove_logo($clubId);
        audit('branding.logo', 'club', $clubId, 'club', $clubId, ['action' => 'remove']);
        flash('Logo removed. The stone icon is back.');
    } elseif ($action === 'color') {
        $hex = strtolower(trim((string)($_POST['brand_color'] ?? '')));
        if (!brand_hex_valid($hex)) {
            flash('Choose a colour like #1857a4.', 'error');
        } else {
            $fit = brand_fit_color($hex);
            scoped_setting_set('brand_color', $fit['color'], 'club', $clubId);
            audit('branding.color', 'club', $clubId, 'club', $clubId, ['asked' => $hex, 'saved' => $fit['color'], 'adjusted' => $fit['adjusted']]);
            flash($fit['adjusted']
                ? "That colour was too light for white header text, so it was darkened to {$fit['color']} (contrast {$fit['ratio']}:1)."
                : "Brand colour saved ({$fit['ratio']}:1 contrast with white text).");
        }
    } elseif ($action === 'color_remove') {
        db_run("DELETE FROM settings WHERE scope_type = 'club' AND scope_id = ? AND name = 'brand_color'", [$clubId]);
        settings_scoped_all(true);
        audit('branding.color', 'club', $clubId, 'club', $clubId, ['saved' => null]);
        flash('Brand colour removed.');
    }
    redirect('/admin/branding.php?club=' . $clubId);
}

$settings = club_settings($clubId);
$logo = club_logo_url($clubId);
$color = brand_hex_valid($settings['brand_color'] ?? '') ? $settings['brand_color'] : '';
$themeNote = ($settings['theme'] ?? '') !== '' ? 'This club has a theme chosen, and a chosen theme replaces the brand colour. Remove the club theme on the Themes page to see the colour.' : '';
layout_header('Branding');
?>
<h1>Branding</h1>
<p class="sub"><?= h($club['name']) ?>. The logo shows in the header for everyone in the club. The colour sets the header, tab bar and page tint.</p>

<div class="card">
  <h2 style="margin-top:0">Logo</h2>
  <?php if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')): ?>
    <p class="flash flash-error">This server's PHP has no image library (GD), so logos cannot be uploaded yet. The server owner needs to install the PHP GD package and restart the web server.</p>
  <?php endif; ?>
  <?php if ($logo): ?><p><img src="<?= h($logo) ?>" alt="Current logo" style="max-height:60px;background:#fff;border:1px solid #d7e2ef;border-radius:6px;padding:4px"></p><?php else: ?><p class="muted">No logo yet, so the stone icon is used.</p><?php endif; ?>
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?><input type="hidden" name="action" value="logo">
    <label class="field">PNG, JPEG or WebP, up to 1 MB, at least 32 pixels. A transparent PNG works best. (SVG is not accepted.)
      <input type="file" name="logo" accept="image/png,image/jpeg,image/webp" required>
    </label>
    <button type="submit"><?= $logo ? 'Replace logo' : 'Upload logo' ?></button>
  </form>
  <?php if ($logo): ?>
  <form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="action" value="logo_chip">
    <label><input type="checkbox" name="logo_chip" value="1" <?= ($settings['logo_chip'] ?? '0') === '1' ? 'checked' : '' ?> onchange="this.form.submit()"> Put the logo on a white background (for dark logos that are hard to read on the header colour)</label>
    <noscript><button class="btn-small" type="submit">Save</button></noscript>
  </form>
  <form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="action" value="logo_remove"><button class="btn-small btn-secondary" type="submit">Remove logo</button></form>
  <?php endif; ?>
</div>

<div class="card">
  <h2 style="margin-top:0">Main colour</h2>
  <?php if ($themeNote): ?><p class="muted"><?= h($themeNote) ?></p><?php endif; ?>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="color">
    <label class="field">Colour
      <input type="color" id="bc" name="brand_color" value="<?= h($color ?: '#1857a4') ?>">
    </label>
    <div id="bp" style="border:1px solid #d7e2ef;border-radius:8px;overflow:hidden;margin:8px 0">
      <div id="bp-top" style="padding:10px 12px;color:#fff;font-weight:700">Header: <?= h($club['name']) ?></div>
      <div id="bp-tabs" style="padding:8px 12px;color:#fff;font-size:14px">Picks &nbsp; Results &nbsp; Leaders &nbsp; Standings</div>
      <div id="bp-page" style="padding:10px 12px">Page background and <a href="#" id="bp-link" onclick="return false">links</a></div>
    </div>
    <p id="bp-note" class="muted"></p>
    <button type="submit">Save colour</button>
  </form>
  <?php if ($color): ?>
  <form method="post" style="margin-top:8px"><?= csrf_field() ?><input type="hidden" name="action" value="color_remove"><button class="btn-small btn-secondary" type="submit">Remove colour</button></form>
  <?php endif; ?>
</div>
<p class="center"><a href="/admin/theme.php">Themes</a> &middot; <a href="/admin/index.php">Back to admin</a></p>
<script>
/* Same maths as brand_fit_color() / brand_palette() in src/branding.php; the server decides in the end. */
(function () {
  function rgb(h) { return [parseInt(h.substr(1, 2), 16), parseInt(h.substr(3, 2), 16), parseInt(h.substr(5, 2), 16)]; }
  function hex(a) { return '#' + a.map(function (v) { v = Math.max(0, Math.min(255, Math.round(v))); return (v < 16 ? '0' : '') + v.toString(16); }).join(''); }
  function lum(h) { var c = rgb(h).map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; }
  function ratio(a, b) { var x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); }
  function mix(a, b, t) { var x = rgb(a), y = rgb(b); return hex([x[0] + (y[0] - x[0]) * t, x[1] + (y[1] - x[1]) * t, x[2] + (y[2] - x[2]) * t]); }
  function fit(h) {
    var c = h;
    for (var i = 0; i < 60; i++) {
      if (ratio(c, '#ffffff') >= 4.5 && ratio(c, mix(c, '#ffffff', 0.95)) >= 4.5) break;
      c = mix(c, '#000000', 0.04);
    }
    return c;
  }
  var input = document.getElementById('bc');
  function draw() {
    var asked = input.value.toLowerCase(), c = fit(asked);
    document.getElementById('bp-top').style.background = c;
    document.getElementById('bp-tabs').style.background = mix(c, '#000000', 0.22);
    document.getElementById('bp-page').style.background = mix(c, '#ffffff', 0.95);
    document.getElementById('bp-link').style.color = c;
    document.getElementById('bp-note').textContent = c === asked
      ? 'Contrast with white text: ' + ratio(c, '#ffffff').toFixed(1) + ':1. Good.'
      : 'That colour is too light for white header text, so it will be darkened to ' + c + ' (' + ratio(c, '#ffffff').toFixed(1) + ':1).';
  }
  input.addEventListener('input', draw); draw();
})();
</script>
<?php layout_footer();
