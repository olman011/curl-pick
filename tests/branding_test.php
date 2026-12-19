<?php
declare(strict_types=1);
/* Unit tests for the colour maths in src/branding.php: whatever colour is asked for, the saved one is safe. */
require __DIR__ . '/../src/branding.php';

$pass = $fail = 0;
function ok(string $name, bool $cond, string $info = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  ok    $name\n"; } else { $fail++; echo "  FAIL  $name $info\n"; }
}

ok('hex validation accepts #rrggbb only', brand_hex_valid('#1857a4') && brand_hex_valid('#ABCDEF') && !brand_hex_valid('1857a4') && !brand_hex_valid('#fff') && !brand_hex_valid('#12345g') && !brand_hex_valid("#123456\n; } body{") && !brand_hex_valid('red'));
ok('contrast of black on white is 21:1', abs(brand_contrast('#000000', '#ffffff') - 21.0) < 0.01);
ok('a dark colour is left alone', !brand_fit_color('#1857a4')['adjusted'] && brand_fit_color('#1857a4')['color'] === '#1857a4');
foreach (['#ffffff', '#ffee00', '#f0f0f0', '#ffff00', '#00ffff', '#cccccc', '#ff9999', '#a0e0a0'] as $light) {
    $f = brand_fit_color($light);
    ok("light colour $light is darkened to a safe one ({$f['color']})", $f['adjusted'] && brand_contrast($f['color'], '#ffffff') >= 4.5);
}
$bad = 0;
mt_srand(7);
for ($i = 0; $i < 3000; $i++) {
    $hex = sprintf('#%02x%02x%02x', mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
    $f = brand_fit_color($hex);
    $p = brand_palette($hex);
    $tint = $p['--ice'];
    if (brand_contrast($f['color'], '#ffffff') < 4.5 || brand_contrast($p['--navy'], $tint) < 4.5 || brand_contrast($p['--navy-soft'], '#ffffff') < 4.5 || !brand_hex_valid($f['color'])) {
        $bad++;
    }
}
ok('3000 random colours: header, tab bar and links always meet 4.5:1', $bad === 0, "($bad failed)");
$css = brand_css(brand_palette('#2255aa'));
ok('the palette prints as a plain :root block', preg_match('/^:root\{(--[a-z-]+:#[0-9a-f]{6};)+\}$/', $css) === 1, $css);
ok('brand_css refuses anything that is not a name and a hex colour', brand_css(['--navy' => 'red;}body{display:none', 'x' => '#112233', '--ok' => '#112233']) === ':root{--ok:#112233;}');
ok('black stays black', brand_fit_color('#000000')['color'] === '#000000');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
