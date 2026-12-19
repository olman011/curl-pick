<?php
declare(strict_types=1);

/**
 * Site themes. To add one: drop a stylesheet in public/assets/themes/ that overrides
 * the :root variables from app.css (and anything else it wants to restyle), then add
 * an entry here. 'css' is the file name inside /assets/themes/ (null = app.css alone).
 *
 * @return array<string,array{label:string,description:string,css:?string,theme_color:string,swatches:list<string>}>
 */
function themes_available(): array
{
    return [
        'classic' => [
            'label' => 'Classic',
            'description' => 'The original blue, white and red look.',
            'css' => null,
            'theme_color' => '#1857a4',
            'swatches' => ['#1857a4', '#123f7a', '#c62b34', '#ffffff'],
        ],
        'dark' => [
            'label' => 'Dark',
            'description' => 'Near-black surfaces with soft light text and bright blue accents. Easy on the eyes after dark.',
            'css' => 'dark.css',
            'theme_color' => '#14213d',
            'swatches' => ['#14213d', '#2a56b8', '#c62b34', '#171d2b'],
        ],
        'thanksgiving' => [
            'label' => 'Thanksgiving',
            'description' => 'Harvest orange, rust and gold on warm cream, with a woven-band header, drifting leaves and a turkey.',
            'css' => 'thanksgiving.css',
            'theme_color' => '#9a4a14',
            'swatches' => ['#9a4a14', '#6e3410', '#e0a526', '#fbf6ec'],
        ],
        'hanukkah' => [
            'label' => 'Hanukkah',
            'description' => 'Royal blue and white with a tallit-stripe header, rising golden sparks and a curling house with nine lights and a Star of David.',
            'css' => 'hanukkah.css',
            'theme_color' => '#1d44b0',
            'swatches' => ['#1d44b0', '#11296f', '#e0a526', '#ffffff'],
        ],
        'christmas' => [
            'label' => 'Christmas',
            'description' => 'Evergreen and red with a candy-cane header, light snowfall and a festive curling house.',
            'css' => 'christmas.css',
            'theme_color' => '#1f5a37',
            'swatches' => ['#1f5a37', '#163f27', '#c1272d', '#ffffff'],
        ],
        'newyear' => [
            'label' => "New Year's",
            'description' => 'Midnight indigo with a shimmering gold stripe, falling confetti and a curling house that strikes midnight.',
            'css' => 'newyear.css',
            'theme_color' => '#232a6b',
            'swatches' => ['#232a6b', '#161b4a', '#d4af37', '#ffffff'],
        ],
        'winter' => [
            'label' => 'Winter',
            'description' => 'Icy steel blue with snowflakes drifting down the header, icicles hanging along its edge and a snowflake-ringed curling house.',
            'css' => 'winter.css',
            'theme_color' => '#2c5f7c',
            'swatches' => ['#2c5f7c', '#1d4259', '#a9d6ec', '#f2f8fc'],
        ],
        'valentines' => [
            'label' => "Valentine's Day",
            'description' => 'Raspberry and blush with a garland of hearts along the header, hearts floating up and a curling house ringed with hearts.',
            'css' => 'valentines.css',
            'theme_color' => '#a3174f',
            'swatches' => ['#a3174f', '#72103a', '#ff9ab8', '#fff5f8'],
        ],
        'mardigras' => [
            'label' => 'Mardi Gras',
            'description' => 'Purple, green and gold with a string of beads along the header, tossed beads drifting down and a curling house in carnival colors.',
            'css' => 'mardigras.css',
            'theme_color' => '#5b2a86',
            'swatches' => ['#5b2a86', '#3e1a5e', '#2e9e5b', '#f2c14e'],
        ],
        'stpatricks' => [
            'label' => "St. Patrick's Day",
            'description' => 'Shamrock green and gold with a rainbow stripe, falling shamrocks and gold coins, and a curling house with a shamrock at its heart.',
            'css' => 'stpatricks.css',
            'theme_color' => '#178238',
            'swatches' => ['#178238', '#0f5a26', '#e0a526', '#f4faf0'],
        ],
        'easter' => [
            'label' => 'Easter',
            'description' => 'Soft orchid and buttercream with a little meadow of grass and eggs along the header, pastel eggs drifting down and a curling house ringed with eggs.',
            'css' => 'easter.css',
            'theme_color' => '#8460b0',
            'swatches' => ['#8460b0', '#62448a', '#b7ecd2', '#fff0a8'],
        ],
        'oktoberfest' => [
            'label' => 'Oktoberfest',
            'description' => 'Bavarian blue and cream with the traditional diamond-pattern stripe, golden bubbles rising like a fresh pour and a curling house ringed with diamonds.',
            'css' => 'oktoberfest.css',
            'theme_color' => '#0a6fb5',
            'swatches' => ['#0a6fb5', '#064d82', '#e8a317', '#fbf9f1'],
        ],
    ];
}

/** All platform-level settings as name => value (the theme code only needs these). */
function settings_all(bool $refresh = false): array
{
    return settings_scoped_all($refresh)['platform'][0] ?? [];
}

function setting_get(string $name, ?string $default = null): ?string
{
    return settings_all()[$name] ?? $default;
}

/** Throws if the settings table is missing - callers that can recover should catch it. */
function setting_set(string $name, string $value): void
{
    scoped_setting_set($name, $value);
}

/** The theme members see: the saved choice, falling back to classic if it's unknown. */
function theme_saved_key(): string
{
    $saved = setting_get('theme', 'classic');
    return isset(themes_available()[$saved]) ? $saved : 'classic';
}

/**
 * A theme an admin is trying out. Remembered in their session so they can click around
 * every page; it never changes what members see. ?theme_preview=off ends it.
 */
function theme_preview_key(): ?string
{
    $viewer = current_user();
    // Anyone who may choose a theme for the league being looked at can try one out (see themes_choosable).
    $leagueId = function_exists('current_league_id') ? (int)(current_league_id() ?? 0) : 0;
    if (!$viewer || !(user_is_platform_admin($viewer) || ($leagueId > 0 && can($viewer, 'league.theme', scope_league($leagueId))))) {
        return null;
    }
    if (isset($_GET['theme_preview'])) {
        $want = (string)$_GET['theme_preview'];
        if (isset(themes_available()[$want])) {
            $_SESSION['theme_preview'] = $want;
        } else {
            unset($_SESSION['theme_preview']);
        }
    }
    $key = $_SESSION['theme_preview'] ?? null;
    return (is_string($key) && isset(themes_available()[$key])) ? $key : null;
}

/** The theme key in force on this page: a preview if one is running, else the resolved branding. */
function theme_active_key(): string
{
    return theme_preview_key() ?? branding_for(current_user() ? current_league() : null)['theme'];
}

/** Stylesheet URL with its modified time attached, so a changed file is never served stale from a cache. */
function asset_url(string $path): string
{
    $file = APP_ROOT . '/public' . $path;
    return $path . '?v=' . (is_file($file) ? (string)filemtime($file) : '1');
}
