<?php
declare(strict_types=1);

/*
 * Phase 5: club branding and themes.
 *
 * What a page looks like is decided here, in this order:
 *   1. the league's own theme (only if its club allows league themes),
 *   2. the club's theme,
 *   3. the club's brand colour (a palette derived from one colour, on the Classic base),
 *   4. the platform default theme.
 * The club logo is separate: it replaces the stone in the header whichever of these wins.
 *
 * Nothing here ever outputs a raw value an admin typed. A colour is parsed to three numbers and every
 * derived colour is computed and printed by this file, so a club can never inject CSS.
 * Settings used (all in the scoped settings table): platform theme, themes_offered;
 * club theme, brand_color, logo, league_theme_allowed; league theme.
 */

const BRAND_MIN_CONTRAST = 4.5;           // WCAG AA for normal text: white header text on the brand colour
const BRAND_LOGO_MAX_BYTES = 1048576;     // 1 MB
const BRAND_LOGO_MAX_SIDE = 4000;         // refuse absurd dimensions before decoding
const BRAND_LOGO_MIN_SIDE = 32;
const BRAND_LOGO_BOX_W = 480;             // stored size: fits inside this box, never enlarged
const BRAND_LOGO_BOX_H = 240;

function brand_hex_valid(string $hex): bool
{
    return preg_match('/^#[0-9a-fA-F]{6}$/', $hex) === 1;
}

/** @return array{0:int,1:int,2:int} */
function brand_rgb(string $hex): array
{
    return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
}

function brand_hex(array $rgb): string
{
    return sprintf('#%02x%02x%02x', max(0, min(255, (int)round($rgb[0]))), max(0, min(255, (int)round($rgb[1]))), max(0, min(255, (int)round($rgb[2]))));
}

function brand_luminance(string $hex): float
{
    $lin = static function (int $c): float {
        $s = $c / 255;
        return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
    };
    [$r, $g, $b] = brand_rgb($hex);
    return 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
}

function brand_contrast(string $a, string $b): float
{
    $la = brand_luminance($a);
    $lb = brand_luminance($b);
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

/** Blend $a toward $b: ratio 0 = $a, 1 = $b. */
function brand_mix(string $a, string $b, float $ratio): string
{
    $x = brand_rgb($a);
    $y = brand_rgb($b);
    return brand_hex([$x[0] + ($y[0] - $x[0]) * $ratio, $x[1] + ($y[1] - $x[1]) * $ratio, $x[2] + ($y[2] - $x[2]) * $ratio]);
}

/**
 * The club's colour, darkened just enough that white text on it (the header, the buttons) meets 4.5:1 and
 * the colour itself reads as text on the page tint. A colour that already passes is returned unchanged.
 *
 * @return array{color:string,adjusted:bool,ratio:float}
 */
function brand_fit_color(string $hex): array
{
    $hex = strtolower($hex);
    $color = $hex;
    for ($i = 0; $i < 60; $i++) {
        $tint = brand_mix($color, '#ffffff', 0.95);
        if (brand_contrast($color, '#ffffff') >= BRAND_MIN_CONTRAST && brand_contrast($color, $tint) >= BRAND_MIN_CONTRAST) {
            break;
        }
        $color = brand_mix($color, '#000000', 0.04);   // 4% darker each round
    }
    return ['color' => $color, 'adjusted' => $color !== $hex, 'ratio' => round(brand_contrast($color, '#ffffff'), 2)];
}

/**
 * The page palette for one main colour: the CSS variables app.css reads, already contrast-safe.
 *
 * @return array<string,string>
 */
function brand_palette(string $hex): array
{
    $main = brand_fit_color($hex)['color'];
    return [
        '--navy' => $main,
        '--navy-soft' => brand_mix($main, '#000000', 0.22),
        '--ice' => brand_mix($main, '#ffffff', 0.95),
        '--line' => brand_mix($main, '#ffffff', 0.84),
        '--topbar-soft' => '#ffffff',
        '--tabs-text' => '#ffffff',
    ];
}

/** A :root block for a palette. Only values made by brand_palette() ever reach it. */
function brand_css(array $palette): string
{
    $out = '';
    foreach ($palette as $name => $value) {
        if (preg_match('/^--[a-z-]+$/', $name) && brand_hex_valid($value)) {
            $out .= $name . ':' . $value . ';';
        }
    }
    return ':root{' . $out . '}';
}

/** Theme keys clubs and leagues may choose from: the platform's allowed list, or every theme if none is set. */
function themes_offered(): array
{
    $all = array_keys(themes_available());
    $saved = scoped_setting_get('themes_offered', null, [['platform', 0]]);
    if ($saved === null || trim($saved) === '') {
        return $all;
    }
    $picked = array_values(array_intersect($all, array_map('trim', explode(',', $saved))));
    return $picked ?: ['classic'];
}

/** The club's settings row as name => value. */
function club_settings(int $clubId): array
{
    return settings_scoped_all()['club'][$clubId] ?? [];
}

function club_allows_league_themes(int $clubId): bool
{
    return (club_settings($clubId)['league_theme_allowed'] ?? '0') === '1';
}

/** URL of a club's logo, or null. The file itself is served by logo.php, never directly. */
function club_logo_url(int $clubId): ?string
{
    $file = club_settings($clubId)['logo'] ?? '';
    return preg_match('/^[0-9a-f]{32}\.png$/', $file) ? '/logo.php?c=' . $clubId . '&v=' . substr($file, 0, 8) : null;
}

function brand_logo_dir(): string
{
    return APP_ROOT . '/storage/logos';
}

/**
 * Decide the look for a league (or for nobody: the signed-out pages).
 *
 * @return array{theme:string,palette:?array,logo:?string,logo_chip:bool,source:string,color:?string}
 */
function branding_for(?array $league): array
{
    $themes = themes_available();
    $offered = themes_offered();
    $platform = scoped_setting_get('theme', 'classic', [['platform', 0]]);
    $out = ['theme' => isset($themes[$platform]) ? $platform : 'classic', 'palette' => null, 'logo' => null, 'logo_chip' => false, 'source' => 'platform', 'color' => null];
    // The home page, the demo start page and everything a demo guest sees always use the Classic look, whatever
    // seasonal theme the platform has chosen: it is the product's own face, not a club's.
    if (defined('APP_BASIC_THEME') || user_is_demo_guest(current_user())) {
        $out['theme'] = 'classic';
        return $out;
    }
    if (!$league) {
        return $out;
    }
    $clubId = (int)$league['club_id'];
    $club = club_settings($clubId);
    $out['logo'] = club_logo_url($clubId);
    $out['logo_chip'] = ($club['logo_chip'] ?? '0') === '1';

    $leagueTheme = settings_scoped_all()['league'][(int)$league['id']]['theme'] ?? '';
    if ($leagueTheme !== '' && club_allows_league_themes($clubId) && in_array($leagueTheme, $offered, true)) {
        return ['theme' => $leagueTheme, 'source' => 'league'] + $out;
    }
    $clubTheme = $club['theme'] ?? '';
    if ($clubTheme !== '' && in_array($clubTheme, $offered, true)) {
        return ['theme' => $clubTheme, 'source' => 'club'] + $out;
    }
    $color = $club['brand_color'] ?? '';
    if (brand_hex_valid($color)) {
        $palette = brand_palette($color);
        return ['theme' => 'classic', 'palette' => $palette, 'source' => 'brand', 'color' => $palette['--navy']] + $out;
    }
    return $out;
}

/**
 * Store an uploaded logo: validate, decode, shrink, and re-encode as a fresh PNG under a random name.
 * Re-encoding proves it is a real image and drops every byte of metadata. Returns an error message, or
 * null on success (the new file name is saved in the club's settings).
 */
function brand_store_logo(array $file, int $clubId): ?string
{
    if (!function_exists('imagecreatefromstring') || !function_exists('imagepng')) {
        return 'This server has no image library (PHP GD), so logos cannot be uploaded.';
    }
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) {
        return 'Choose an image file first.';
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return 'That file is too large (the limit is 1 MB).';
    }
    if ($err !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file((string)$file['tmp_name'])) {
        return 'The upload did not complete. Please try again.';
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > BRAND_LOGO_MAX_BYTES) {
        return 'That file is too large (the limit is 1 MB).';
    }
    $raw = (string)file_get_contents((string)$file['tmp_name']);
    $info = @getimagesizefromstring($raw);
    if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
        return 'Only PNG, JPEG or WebP images are accepted (SVG is not allowed).';
    }
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < BRAND_LOGO_MIN_SIDE || $h < BRAND_LOGO_MIN_SIDE) {
        return 'The image is too small. Use at least ' . BRAND_LOGO_MIN_SIDE . ' pixels on each side.';
    }
    if ($w > BRAND_LOGO_MAX_SIDE || $h > BRAND_LOGO_MAX_SIDE || $w * $h > 16000000) {
        return 'The image has too many pixels. Keep each side under ' . BRAND_LOGO_MAX_SIDE . ' pixels.';
    }
    $src = @imagecreatefromstring($raw);
    if (!$src) {
        return 'That file could not be read as an image.';
    }
    $scale = min(1.0, BRAND_LOGO_BOX_W / $w, BRAND_LOGO_BOX_H / $h);
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

    $dir = brand_logo_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        return 'The logo folder is not writable by the web server. See docs/PHASE5.md (one command fixes it).';
    }
    $name = bin2hex(random_bytes(16)) . '.png';
    if (!imagepng($dst, $dir . '/' . $name, 6)) {
        return 'The logo could not be saved.';
    }
    @chmod($dir . '/' . $name, 0640);
    $old = club_settings($clubId)['logo'] ?? '';
    scoped_setting_set('logo', $name, 'club', $clubId);
    brand_delete_logo_file($old);
    return null;
}

function brand_delete_logo_file(string $name): void
{
    if (preg_match('/^[0-9a-f]{32}\.png$/', $name)) {
        @unlink(brand_logo_dir() . '/' . $name);
    }
}

/** Remove a club's logo setting and file. */
function brand_remove_logo(int $clubId): void
{
    $old = club_settings($clubId)['logo'] ?? '';
    db_run("DELETE FROM settings WHERE scope_type = 'club' AND scope_id = ? AND name = 'logo'", [$clubId]);
    settings_scoped_all(true);
    brand_delete_logo_file($old);
}
