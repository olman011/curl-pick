<?php
declare(strict_types=1);

/*
 * Scope-aware settings.
 *
 * Every setting lives at a scope: 'platform' (id 0) today, and from Phase 2 'club' and 'league'
 * with their ids. A lookup walks a chain from the most specific scope to the platform, so a
 * league's own choice beats its club's, which beats the platform default.
 *
 * Phase 2 added the league and club scopes to the chain. Time zone and clock format are stored on the league and
 * club rows themselves; the settings table is for everything else (themes arrive per club in Phase 5).
 */

/** The scopes to search, most specific first: the current league, then its club, then the platform. */
function setting_scope_chain(): array
{
    $chain = [];
    $league = function_exists('current_league') ? current_league() : null;
    if ($league) {
        $chain[] = ['league', (int)$league['id']];
        $chain[] = ['club', (int)$league['club_id']];
    }
    $chain[] = ['platform', 0];
    return $chain;
}

/**
 * Every setting row, as [scope_type][scope_id][name] => value. Quietly empty if the table is
 * missing; falls back to the old two-column layout if the Phase 1 migration hasn't run yet.
 */
function settings_scoped_all(bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        try {
            foreach (db_all('SELECT scope_type, scope_id, name, value FROM settings') as $row) {
                $cache[$row['scope_type']][(int)$row['scope_id']][$row['name']] = $row['value'];
            }
        } catch (Throwable $e) {
            try {
                foreach (db_all('SELECT name, value FROM settings') as $row) {
                    $cache['platform'][0][$row['name']] = $row['value'];
                }
            } catch (Throwable $e2) {
                // No settings table yet: behave as if nothing is set so the site keeps working.
            }
        }
    }
    return $cache;
}

/** True once the settings table has the scope columns (db/MIGRATION_phase1_settings.sql has run). */
function settings_are_scoped(): bool
{
    static $scoped = null;
    if ($scoped === null) {
        try {
            $scoped = db_value(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'settings' AND COLUMN_NAME = 'scope_type'"
            ) > 0;
        } catch (Throwable $e) {
            $scoped = false;
        }
    }
    return $scoped;
}

/** Look a setting up through the scope chain; $default if no scope sets it. */
function scoped_setting_get(string $name, ?string $default = null, ?array $chain = null): ?string
{
    $all = settings_scoped_all();
    foreach ($chain ?? setting_scope_chain() as [$type, $id]) {
        if (isset($all[$type][$id][$name])) {
            return $all[$type][$id][$name];
        }
    }
    return $default;
}

/** Save a setting at exactly one scope. Throws if the settings table is missing. */
function scoped_setting_set(string $name, string $value, string $scopeType = 'platform', int $scopeId = 0): void
{
    if (settings_are_scoped()) {
        db_run(
            'REPLACE INTO settings (scope_type, scope_id, name, value) VALUES (?, ?, ?, ?)',
            [$scopeType, $scopeId, $name, $value]
        );
    } elseif ($scopeType === 'platform') {
        db_run('REPLACE INTO settings (name, value) VALUES (?, ?)', [$name, $value]);
    } else {
        throw new RuntimeException('Run db/MIGRATION_phase1_settings.sql before saving club or league settings.');
    }
    settings_scoped_all(true);
}
