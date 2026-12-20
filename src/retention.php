<?php
declare(strict_types=1);

/*
 * Phase 6: retention. Weekly pick detail is kept for each league's current season plus a number of prior ones
 * (a platform setting, starting at one). Older seasons lose their pick rows, but only once they are CLOSED with
 * their final leaderboard saved, so the archive that members see never depends on the picks that were trimmed.
 *
 * Platform settings: retention_enabled ('1' = the nightly job may delete; anything else = report only),
 * retention_prior_seasons (0 to 10, default 1), retention_last_run, retention_last_summary.
 */

function retention_enabled(): bool
{
    return platform_setting('retention_enabled') === '1';
}

function retention_prior_seasons(): int
{
    $v = platform_setting('retention_prior_seasons', '1');
    return ctype_digit($v) ? max(0, min(10, (int)$v)) : 1;
}

/**
 * What the trim would do, league by league. Each entry: league_id, league, season_id, season, state, picks, reason.
 *   state 'ready'   closed, results saved, outside the window, picks still there
 *   state 'waiting' outside the window but not closed (or no saved results), so nothing is touched
 * Seasons already trimmed are left out. The current (active) season and the newest N others are never listed.
 */
function retention_plan(?int $prior = null): array
{
    $prior ??= retention_prior_seasons();
    $plan = [];
    if (!column_present('seasons', 'picks_trimmed_at')) {
        return $plan;          // the Phase 6 migration has not run yet: nothing can be trimmed or marked
    }
    foreach (db_all('SELECT id, name FROM leagues ORDER BY id') as $league) {
        $seasons = db_all(
            'SELECT s.id, s.name, s.is_active, s.closed_at, s.picks_trimmed_at,
                    (SELECT COUNT(*) FROM season_results r WHERE r.season_id = s.id) AS saved_rows
             FROM seasons s WHERE s.league_id = ? ORDER BY s.created_at DESC, s.id DESC',
            [$league['id']]
        );
        foreach ($seasons as $i => $s) {
            if ($i < 1 + $prior || (int)$s['is_active'] === 1 || $s['picks_trimmed_at'] !== null) {
                continue;
            }
            $picks = retention_pick_count((int)$s['id']);
            if ($picks === 0) {
                continue;                              // nothing left to trim
            }
            $reason = '';
            if ($s['closed_at'] === null) {
                $reason = 'the season is not closed, so its final results are not saved yet';
            } elseif ((int)$s['saved_rows'] === 0) {
                $reason = 'the season has no saved final leaderboard';
            }
            $plan[] = [
                'league_id' => (int)$league['id'], 'league' => $league['name'], 'season_id' => (int)$s['id'],
                'season' => $s['name'], 'picks' => $picks, 'state' => $reason === '' ? 'ready' : 'waiting', 'reason' => $reason,
            ];
        }
    }
    return $plan;
}

function retention_pick_count(int $seasonId): int
{
    return (int)db_value(
        'SELECT STRAIGHT_JOIN COUNT(*) FROM weeks w JOIN games g ON g.week_id = w.id JOIN picks p ON p.game_id = g.id WHERE w.season_id = ?',
        [$seasonId]
    );
}

/** Delete one season's pick rows in small batches and mark the season as trimmed. Returns rows deleted. */
function retention_trim_season(int $seasonId, int $batch = 5000): int
{
    $total = 0;
    do {
        $ids = array_column(db_all(
            'SELECT STRAIGHT_JOIN p.id FROM weeks w JOIN games g ON g.week_id = w.id JOIN picks p ON p.game_id = g.id
             WHERE w.season_id = ? LIMIT ' . (int)$batch,
            [$seasonId]
        ), 'id');
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $total += db_run("DELETE FROM picks WHERE id IN ($in)", $ids)->rowCount();
        }
    } while (count($ids) === $batch);
    db_run('UPDATE seasons SET picks_trimmed_at = NOW() WHERE id = ?', [$seasonId]);
    return $total;
}

/** Housekeeping for short-lived rows: old reset links, old club-admin invitations, old throttle counters. */
function retention_sweep_misc(bool $apply): array
{
    $counts = [
        'password_resets' => (int)db_value('SELECT COUNT(*) FROM password_resets WHERE COALESCE(used_at, expires_at, requested_at) < DATE_SUB(NOW(), INTERVAL 30 DAY)'),
        'club_admin_invites' => (int)db_value('SELECT COUNT(*) FROM club_admin_invites WHERE COALESCE(used_at, expires_at) < DATE_SUB(NOW(), INTERVAL 30 DAY)'),
        'rate_limits' => table_present('rate_limits')
            ? (int)db_value('SELECT COUNT(*) FROM rate_limits WHERE window_start < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)') : 0,
    ];
    if ($apply) {
        db_run('DELETE FROM password_resets WHERE COALESCE(used_at, expires_at, requested_at) < DATE_SUB(NOW(), INTERVAL 30 DAY)');
        db_run('DELETE FROM club_admin_invites WHERE COALESCE(used_at, expires_at) < DATE_SUB(NOW(), INTERVAL 30 DAY)');
        rate_limit_sweep(86400);
    }
    return $counts;
}

/**
 * The whole nightly job. $apply false = report only. Deleting also needs retention_enabled unless $force.
 * Returns ['lines' => [...], 'deleted' => int, 'trimmed' => int, 'waiting' => int, 'mode' => string].
 */
function retention_run(bool $apply, bool $force = false): array
{
    $prior = retention_prior_seasons();
    $mayDelete = $apply && ($force || retention_enabled());
    $lines = [];
    $lines[] = 'Keeping each league\'s current season plus ' . $prior . ' prior season' . ($prior === 1 ? '' : 's') . '.';
    if ($apply && !$mayDelete) {
        $lines[] = 'Trimming is switched off (Admin > Privacy & retention), so nothing will be deleted.';
    }
    $deleted = $trimmed = $waiting = $listed = 0;
    foreach (retention_plan($prior) as $p) {
        $what = $p['league'] . ' / ' . $p['season'];
        if ($p['state'] === 'waiting') {
            $waiting++;
            $lines[] = "  skipped  $what ({$p['picks']} picks): {$p['reason']}";
            continue;
        }
        $listed++;
        if (!$mayDelete) {
            $lines[] = "  would trim  $what: {$p['picks']} picks";
            continue;
        }
        $n = retention_trim_season($p['season_id']);
        $deleted += $n;
        $trimmed++;
        $lines[] = "  trimmed  $what: $n picks deleted";
        // A system entry (no signed-in actor) so the league's audit log shows when and what.
        audit('season.trim', 'league', $p['league_id'], 'season', $p['season_id'], ['picks_deleted' => $n]);
    }
    if ($listed === 0) {
        $lines[] = '  nothing to trim.';
    }
    // Expired reset links and the like are always swept on a real run, whether or not pick trimming is switched on.
    $misc = retention_sweep_misc($apply);
    $lines[] = ($apply ? '  swept ' : '  would sweep ') . "{$misc['password_resets']} old reset link(s), {$misc['club_admin_invites']} old club-admin invitation(s), {$misc['rate_limits']} old throttle counter(s).";

    // The demo league (Phase 7): remove day-old guest accounts, keep the open week current, trim old interest-form messages.
    $guests = demo_sweep($apply);
    $msgs = retention_sweep_contact($apply);
    $lines[] = ($apply ? '  removed ' : '  would remove ') . "$guests expired demo guest account(s), $msgs old home-page message(s).";
    if ($apply && demo_enabled()) {
        $did = demo_maintain();
        if ($did !== '') {
            $lines[] = '  demo league: ' . $did . '.';
        }
    }

    if ($apply) {
        $lines[] = '  ' . retention_analyze() . '.';
        $summary = $mayDelete
            ? "trimmed $trimmed season(s), $deleted pick(s)" . ($waiting ? ", $waiting waiting" : '')
            : 'trimming off; report only';
        scoped_setting_set('retention_last_run', gmdate('Y-m-d H:i:s'), 'platform', 0);
        scoped_setting_set('retention_last_summary', substr($summary, 0, 200), 'platform', 0);
    }
    return ['lines' => $lines, 'deleted' => $deleted, 'trimmed' => $trimmed, 'waiting' => $waiting,
            'mode' => $mayDelete ? 'applied' : ($apply ? 'off' : 'dry run')];
}

/**
 * Refresh the optimizer's statistics for the tables the leaderboards read. Cheap (it samples pages), and it keeps the
 * database from drifting into a bad plan after a restore, a bulk load or a big trim (see docs/LOADTEST.md).
 */
function retention_analyze(): string
{
    try {
        db_all('ANALYZE TABLE picks, games, weeks, seasons, users, league_members');
        return 'refreshed table statistics';
    } catch (Throwable $e) {
        error_log('ANALYZE TABLE failed: ' . $e->getMessage());
        return 'could not refresh table statistics (see the error log)';
    }
}

/** For the Seasons page: 'trimmed', 'due' (will go in the next run) or '' (kept). */
function retention_season_state(array $season): string
{
    if (!empty($season['picks_trimmed_at'])) {
        return 'trimmed';
    }
    static $dueIds = null;
    if ($dueIds === null) {
        $dueIds = [];
        if (retention_enabled()) {
            foreach (retention_plan() as $p) {
                if ($p['state'] === 'ready') {
                    $dueIds[$p['season_id']] = true;
                }
            }
        }
    }
    return isset($dueIds[(int)$season['id']]) ? 'due' : '';
}

/** Interest-form messages from the home page are kept for 90 days. */
function retention_sweep_contact(bool $apply): int
{
    if (!table_present('contact_requests')) {
        return 0;
    }
    $where = 'created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)';
    return $apply ? db_run("DELETE FROM contact_requests WHERE $where")->rowCount() : (int)db_value("SELECT COUNT(*) FROM contact_requests WHERE $where");
}
