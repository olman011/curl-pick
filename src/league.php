<?php
declare(strict_types=1);

/*
 * Everything below works inside the CURRENT league (see src/access.php). A season, week, team or game id
 * that belongs to another league is simply "not found", so a guessed or stale id never leaks anything.
 */

/** Hidden seasons are left out unless asked for (the admin Seasons page asks for them). */
function seasons_all(bool $includeHidden = false): array
{
    $hidden = $includeHidden ? '' : 'AND is_hidden = 0';
    return db_all("SELECT * FROM seasons WHERE league_id = ? $hidden ORDER BY created_at DESC, id DESC", [current_league_id()]);
}

function season_find(int $id): ?array
{
    return db_one('SELECT * FROM seasons WHERE id = ? AND league_id = ?', [$id, current_league_id()]);
}

function season_active(?int $leagueId = null): ?array
{
    return db_one('SELECT * FROM seasons WHERE is_active = 1 AND league_id = ? LIMIT 1', [$leagueId ?? current_league_id()]);
}

/** Resolves a season for display: the given id if valid, else the active season. */
function season_resolve(?int $seasonId): ?array
{
    if ($seasonId) {
        $season = season_find($seasonId);
        // A hidden season is only viewable by admins; everyone else gets the active one.
        if ($season && (int)$season['is_hidden'] === 1) {
            $viewer = current_user();
            if (!$viewer || !can($viewer, 'league.manage', scope_league(current_league_id()))) {
                return season_active();
            }
        }
        return $season;
    }
    return season_active();
}

/** Makes the given season the only active one in its league. The league's other seasons are deactivated. */
function season_activate(int $id): void
{
    $season = season_find($id);          // must belong to the current league
    if (!$season) {
        throw new RuntimeException('Season not found in this league.');
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Only this league's seasons: another league's active season is untouched.
        db_run('UPDATE seasons SET is_active = 0 WHERE league_id = ?', [(int)$season['league_id']]);
        // The active season can never be hidden, so activating also unhides.
        db_run('UPDATE seasons SET is_active = 1, is_hidden = 0 WHERE id = ?', [$id]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** A closed season is frozen: its final results live in season_results, and its scores can no longer change. */
function season_is_closed(array $season): bool
{
    return !empty($season['closed_at']);
}

/** Games of a season that have no final score yet (a postponed or unplayed game). */
function season_unscored_games(int $seasonId): int
{
    return (int)db_value(
        "SELECT COUNT(*) FROM games g JOIN weeks w ON w.id = g.week_id
         WHERE w.season_id = ? AND (g.status <> 'final' OR g.home_score IS NULL OR g.away_score IS NULL)",
        [$seasonId]
    );
}

/**
 * Freeze a season's final leaderboard and team standings. Returns null on success, or a message saying why not.
 * Written in one transaction; the leaderboard is calculated from the live picks one last time, then stored.
 */
function season_close(int $seasonId, ?int $actorId, bool $force = false): ?string
{
    $season = season_find($seasonId);
    if (!$season) {
        return 'Season not found in this league.';
    }
    if (season_is_closed($season)) {
        return 'This season is already closed.';
    }
    $unscored = season_unscored_games($seasonId);
    if ($unscored > 0 && !$force) {
        return "$unscored game(s) in this season have no final score yet. Score them, or tick \"close anyway\".";
    }
    $board = season_leaderboard($seasonId);         // live calculation: closed_at is still empty
    $teams = standings($seasonId);
    $perfect = [];
    foreach (perfect_weeks($seasonId) as $userIds) {
        foreach ($userIds as $uid) {
            $perfect[$uid] = ($perfect[$uid] ?? 0) + 1;
        }
    }
    $medalsOn = season_medals_unlocked($seasonId);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        db_run('DELETE FROM season_results WHERE season_id = ?', [$seasonId]);
        db_run('DELETE FROM season_team_results WHERE season_id = ?', [$seasonId]);
        $pos = 0; $tier = 0; $rank = 0; $prev = null;
        foreach ($board as $row) {
            $pos++;
            if ($row['correct'] !== $prev) {
                $rank = $pos;
                $tier++;
            }
            $prev = $row['correct'];
            db_run(
                'INSERT INTO season_results (season_id, user_id, member_name, position, rank_no, correct, weeks_counted, perfect_weeks, medal)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$seasonId, (int)$row['id'], (string)$row['name'], $pos, $rank, (int)$row['correct'], (int)$row['weeks_played'],
                 $perfect[(int)$row['id']] ?? 0, ($medalsOn && $tier <= 3) ? $tier : 0]
            );
        }
        $pos = 0;
        foreach ($teams as $t) {
            $pos++;
            db_run(
                'INSERT INTO season_team_results (season_id, team_name, position, played, wins, losses) VALUES (?, ?, ?, ?, ?, ?)',
                [$seasonId, (string)$t['name'], $pos, (int)$t['played'], (int)$t['wins'], (int)$t['losses']]
            );
        }
        db_run('UPDATE seasons SET closed_at = UTC_TIMESTAMP(), closed_by = ? WHERE id = ?', [$actorId, $seasonId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return null;
}

/** Undo a close: the frozen results are deleted and the season is live again (recalculated from picks). */
function season_reopen(int $seasonId): bool
{
    $season = season_find($seasonId);
    if (!$season || !season_is_closed($season)) {
        return false;
    }
    if (!empty($season['picks_trimmed_at'])) {
        return false;      // the picks are gone, so the saved results could never be rebuilt
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        db_run('DELETE FROM season_results WHERE season_id = ?', [$seasonId]);
        db_run('DELETE FROM season_team_results WHERE season_id = ?', [$seasonId]);
        db_run('UPDATE seasons SET closed_at = NULL, closed_by = NULL WHERE id = ?', [$seasonId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return true;
}

/** The frozen leaderboard of a closed season, in the same shape the live one has. */
function season_leaderboard_frozen(int $seasonId): array
{
    $rows = db_all('SELECT * FROM season_results WHERE season_id = ? ORDER BY position', [$seasonId]);
    return array_map(static fn($r) => [
        'id' => (int)($r['user_id'] ?? 0),
        'name' => $r['user_id'] === null ? 'Former member' : $r['member_name'],
        'correct' => (int)$r['correct'],
        'weeks_played' => (int)$r['weeks_counted'],
        'perfect_weeks' => (int)$r['perfect_weeks'],
        'medal' => (int)$r['medal'],
        'rank_no' => (int)$r['rank_no'],
    ], $rows);
}

function standings_frozen(int $seasonId): array
{
    $rows = db_all('SELECT * FROM season_team_results WHERE season_id = ? ORDER BY position', [$seasonId]);
    return array_map(static function ($r) {
        $played = (int)$r['played'];
        return ['id' => 0, 'name' => $r['team_name'], 'played' => $played, 'wins' => (int)$r['wins'], 'losses' => (int)$r['losses'],
                'win_pct' => $played > 0 ? (int)$r['wins'] / $played : 0.0];
    }, $rows);
}

/** Most recent week in a season, for archive views that have no "current" concept. */
function season_latest_week(int $seasonId): ?array
{
    return db_one('SELECT * FROM weeks WHERE season_id = ? ORDER BY week_number DESC LIMIT 1', [$seasonId]);
}

function teams_all(bool $activeOnly = false, ?int $seasonId = null): array
{
    $seasonId ??= (int)(season_active()['id'] ?? 0);
    if (!season_find($seasonId)) {
        return [];
    }
    $sql = 'SELECT * FROM teams WHERE season_id = ?';
    if ($activeOnly) {
        $sql .= ' AND is_active = 1';
    }
    return db_all($sql . ' ORDER BY name', [$seasonId]);
}

function weeks_all(bool $publishedOnly = false, ?int $seasonId = null): array
{
    $seasonId ??= (int)(season_active()['id'] ?? 0);
    if (!season_find($seasonId)) {
        return [];
    }
    $sql = 'SELECT * FROM weeks WHERE season_id = ?';
    if ($publishedOnly) {
        $sql .= ' AND is_published = 1';
    }
    return db_all($sql . ' ORDER BY week_number', [$seasonId]);
}

function week_find(int $id): ?array
{
    return db_one(
        'SELECT w.* FROM weeks w JOIN seasons s ON s.id = w.season_id WHERE w.id = ? AND s.league_id = ?',
        [$id, current_league_id()]
    );
}

/** The week members should be looking at: the next one still open, else the most recent. Active season only. */
function week_current(): ?array
{
    $season = season_active();
    if (!$season) {
        return null;
    }
    $week = db_one(
        'SELECT * FROM weeks WHERE season_id = ? AND is_published = 1 AND lock_at > NOW() ORDER BY lock_at LIMIT 1',
        [$season['id']]
    );
    if ($week) {
        return $week;
    }
    return db_one(
        'SELECT * FROM weeks WHERE season_id = ? AND is_published = 1 ORDER BY lock_at DESC LIMIT 1',
        [$season['id']]
    );
}

function week_is_locked(array $week): bool
{
    return strtotime($week['lock_at']) <= time();
}

function week_games(int $weekId): array
{
    if (!week_find($weekId)) {
        return [];            // not a week of the current league
    }
    return db_all(
        'SELECT g.*, ht.name AS home_name, at.name AS away_name
         FROM games g
         JOIN teams ht ON ht.id = g.home_team_id
         JOIN teams at ON at.id = g.away_team_id
         WHERE g.week_id = ?
         ORDER BY g.slot',
        [$weekId]
    );
}

/** @return array<int,array{home:int,away:int}> game_id => pick counts for each side */
function week_pick_counts(int $weekId): array
{
    if (!week_find($weekId)) {
        return [];
    }
    $rows = db_all(
        'SELECT g.id AS game_id,
                SUM(p.picked_team_id = g.home_team_id) AS home_count,
                SUM(p.picked_team_id = g.away_team_id) AS away_count
         FROM games g
         LEFT JOIN picks p ON p.game_id = g.id
         WHERE g.week_id = ?
         GROUP BY g.id',
        [$weekId]
    );
    $counts = [];
    foreach ($rows as $row) {
        $counts[(int)$row['game_id']] = ['home' => (int)$row['home_count'], 'away' => (int)$row['away_count']];
    }
    return $counts;
}

/** True once every game in a week has been scored (and the week has at least one game). */
function week_all_games_final(int $weekId): bool
{
    $counts = db_one(
        "SELECT COUNT(*) AS total, SUM(status = 'final') AS done FROM games WHERE week_id = ?",
        [$weekId]
    );
    return $counts && (int)$counts['total'] > 0 && (int)$counts['total'] === (int)$counts['done'];
}

/**
 * Medals (standings and leaderboard alike) stay hidden until early results even out
 * a little - specifically, until the given week number is fully scored. Change
 * $afterWeek if you want the reveal to happen sooner or later.
 */
function season_medals_unlocked(int $seasonId, int $afterWeek = 3): bool
{
    $week = db_one('SELECT id FROM weeks WHERE season_id = ? AND week_number = ?', [$seasonId, $afterWeek]);
    return $week !== null && week_all_games_final((int)$week['id']);
}

/** True if the given winner had fewer picks than the team they beat. */
function beat_the_odds(?int $winnerId, int $homeTeamId, int $awayTeamId, array $counts): bool
{
    if ($winnerId === null) {
        return false;
    }
    $winnerCount = $winnerId === $homeTeamId ? ($counts['home'] ?? 0) : ($counts['away'] ?? 0);
    $loserCount = $winnerId === $homeTeamId ? ($counts['away'] ?? 0) : ($counts['home'] ?? 0);
    return $winnerCount < $loserCount;
}

function week_bye_teams(int $weekId): array
{
    $week = week_find($weekId);
    if (!$week) {
        return [];
    }
    return db_all(
        'SELECT t.* FROM teams t
         WHERE t.season_id = :season
           AND t.is_active = 1
           AND t.id NOT IN (
             SELECT home_team_id FROM games WHERE week_id = :w
             UNION SELECT away_team_id FROM games WHERE week_id = :w2
           )
         ORDER BY t.name',
        ['season' => $week['season_id'], 'w' => $weekId, 'w2' => $weekId]
    );
}

/** @return array<int,int> game_id => picked_team_id */
function user_picks_for_week(int $userId, int $weekId): array
{
    $rows = db_all(
        'SELECT p.game_id, p.picked_team_id
         FROM picks p JOIN games g ON g.id = p.game_id
         WHERE p.user_id = ? AND g.week_id = ?',
        [$userId, $weekId]
    );
    $picks = [];
    foreach ($rows as $row) {
        $picks[(int)$row['game_id']] = (int)$row['picked_team_id'];
    }
    return $picks;
}

function game_winner_id(array $game): ?int
{
    if ($game['status'] !== 'final' || $game['home_score'] === null || $game['away_score'] === null) {
        return null;
    }
    if ((int)$game['home_score'] === (int)$game['away_score']) {
        return null; // tie: nobody scores a point
    }
    return (int)$game['home_score'] > (int)$game['away_score']
        ? (int)$game['home_team_id']
        : (int)$game['away_team_id'];
}

function weekly_leaderboard(int $weekId): array
{
    if (!week_find($weekId)) {
        return [];
    }
    [$hideSql, $hideParams] = demo_visibility_sql('u');       // another guest's picks are not shown to a demo guest
    return db_all(
        "SELECT STRAIGHT_JOIN u.id, u.name,
                SUM(CASE WHEN g.status = 'final'
                         AND g.home_score <> g.away_score
                         AND p.picked_team_id = IF(g.home_score > g.away_score, g.home_team_id, g.away_team_id)
                    THEN 1 ELSE 0 END) AS correct,
                COUNT(p.id) AS picks_made
         FROM games g
         JOIN picks p ON p.game_id = g.id
         JOIN users u ON u.id = p.user_id
         WHERE g.week_id = ? AND u.is_active = 1$hideSql
         GROUP BY u.id, u.name
         ORDER BY correct DESC, u.name",
        array_merge([$weekId], $hideParams)
    );
}

/**
 * Weeks where every game has a decided winner, oldest first. A postponed game
 * (unscored, or entered as 0-0) keeps its week out of this list until it's scored.
 * @return array<int,int> week_id => number of games that week
 */
function fully_decided_weeks(int $seasonId): array
{
    $rows = db_all(
        "SELECT g.week_id, COUNT(*) AS total,
                SUM(g.status = 'final' AND g.home_score <> g.away_score) AS decided
         FROM games g JOIN weeks w ON w.id = g.week_id
         WHERE w.season_id = ?
         GROUP BY g.week_id, w.week_number
         ORDER BY w.week_number",
        [$seasonId]
    );
    $weeks = [];
    foreach ($rows as $row) {
        if ((int)$row['total'] > 0 && (int)$row['total'] === (int)$row['decided']) {
            $weeks[(int)$row['week_id']] = (int)$row['total'];
        }
    }
    return $weeks;
}

/**
 * Perfect weeks in a season: every winner picked correctly, in a week that is fully
 * decided (see fully_decided_weeks).
 * @return array<int,array<int,int>> week_id => user_ids who had a perfect week
 */
function perfect_weeks(int $seasonId): array
{
    if (!season_find($seasonId)) {
        return [];
    }
    $complete = fully_decided_weeks($seasonId);
    if (!$complete) {
        return [];
    }

    $rows = db_all(
        "SELECT STRAIGHT_JOIN p.user_id, g.week_id,
                SUM(p.picked_team_id = IF(g.home_score > g.away_score, g.home_team_id, g.away_team_id)) AS correct
         FROM weeks w
         JOIN games g ON g.week_id = w.id
         JOIN picks p ON p.game_id = g.id
         WHERE w.season_id = ? AND g.status = 'final' AND g.home_score <> g.away_score
         GROUP BY p.user_id, g.week_id",
        [$seasonId]
    );
    $perfect = [];
    foreach ($rows as $row) {
        $weekId = (int)$row['week_id'];
        if (isset($complete[$weekId]) && (int)$row['correct'] === $complete[$weekId]) {
            $perfect[$weekId][] = (int)$row['user_id'];
        }
    }
    return $perfect;
}

/** Count of weeks in a season that have at least one final game. */
function season_graded_week_count(int $seasonId): int
{
    return (int)db_value(
        'SELECT COUNT(DISTINCT w.id) FROM weeks w JOIN games g ON g.week_id = w.id
         WHERE w.season_id = ? AND g.status = "final"',
        [$seasonId]
    );
}

/**
 * Season-wide leaderboard, scoped to one season (defaults to the active one).
 * Each user's lowest-scoring weeks are dropped per the season's drop_weeks setting
 * (a week with no picks submitted counts as 0 correct, so it's eligible to be
 * dropped same as a bad week - the season's admin can adjust the drop count).
 */
function season_leaderboard(?int $seasonId = null): array
{
    $season = $seasonId ? season_find($seasonId) : season_active();
    if (!$season) {
        return [];
    }
    $seasonId = (int)$season['id'];
    if (season_is_closed($season)) {
        return season_leaderboard_frozen($seasonId);
    }
    $dropWeeks = (int)$season['drop_weeks'];

    $gradedWeekIds = array_column(
        db_all(
            'SELECT DISTINCT w.id FROM weeks w JOIN games g ON g.week_id = w.id
             WHERE w.season_id = ? AND g.status = "final"',
            [$seasonId]
        ),
        'id'
    );

    // Who is listed: the league's current members, plus anyone who made picks in this season (a person who
    // has since left keeps their place in that season's history).
    // Two plain lookups and one fetch by id, deliberately not one query with UNION inside IN (...): the optimizer
    // turns that into a per-user dependent subquery (2 s a page view at 480,000 picks, against 15 ms). STRAIGHT_JOIN
    // keeps the picks lookup walking this season's weeks, then their games, then the picks on those games, which a
    // restore or bulk load (half-updated statistics) can otherwise flip into a scan of every pick on the platform.
    // See docs/LOADTEST.md.
    $ids = array_column(db_all(
        "SELECT user_id FROM league_members WHERE league_id = ? AND status = 'active'",
        [(int)$season['league_id']]
    ), 'user_id');
    $ids = array_merge($ids, array_column(db_all(
        "SELECT DISTINCT STRAIGHT_JOIN p.user_id FROM weeks w JOIN games g ON g.week_id = w.id JOIN picks p ON p.game_id = g.id
         WHERE w.season_id = ?",
        [$seasonId]
    ), 'user_id'));
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $users = [];
    if ($ids) {
        [$hideSql, $hideParams] = demo_visibility_sql('users');
        $users = db_all(
            'SELECT id, name FROM users WHERE is_active = 1 AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' . $hideSql . ' ORDER BY name',
            array_merge($ids, $hideParams)
        );
    }
    if (!$gradedWeekIds) {
        // No graded weeks yet - everyone starts at zero, nothing to drop.
        return array_map(static fn($u) => ['id' => (int)$u['id'], 'name' => $u['name'], 'correct' => 0, 'weeks_played' => 0], $users);
    }

    $placeholders = implode(',', array_fill(0, count($gradedWeekIds), '?'));
    $userIds = array_map(static fn($u) => (int)$u['id'], $users);
    $userPlaceholders = $userIds ? implode(',', array_fill(0, count($userIds), '?')) : 'NULL';
    $rows = db_all(
        "SELECT u.id AS user_id, w.id AS week_id,
                SUM(CASE WHEN p.picked_team_id = IF(g.home_score > g.away_score, g.home_team_id, g.away_team_id)
                    THEN 1 ELSE 0 END) AS correct
         FROM users u
         CROSS JOIN weeks w
         JOIN games g ON g.week_id = w.id AND g.status = 'final' AND g.home_score <> g.away_score
         LEFT JOIN picks p ON p.game_id = g.id AND p.user_id = u.id
         WHERE u.id IN ($userPlaceholders) AND w.id IN ($placeholders)
         GROUP BY u.id, w.id",
        array_merge($userIds, $gradedWeekIds)
    );

    // Per user, the list of correct-pick counts for every graded week (0 for a week
    // they didn't play, since that's just as droppable as a bad week).
    $byUser = [];
    foreach ($users as $u) {
        $byUser[(int)$u['id']] = array_fill_keys($gradedWeekIds, 0);
    }
    foreach ($rows as $row) {
        $byUser[(int)$row['user_id']][(int)$row['week_id']] = (int)$row['correct'];
    }

    $totalWeeks = count($gradedWeekIds);
    // Always count at least one week, even if the admin sets drop_weeks too high.
    $effectiveDrop = min($dropWeeks, max(0, $totalWeeks - 1));

    $result = [];
    foreach ($users as $u) {
        $weekScores = array_values($byUser[(int)$u['id']]);
        sort($weekScores);
        $counted = array_slice($weekScores, $effectiveDrop);
        $result[] = [
            'id' => (int)$u['id'],
            'name' => $u['name'],
            'correct' => array_sum($counted),
            'weeks_played' => count($counted),
        ];
    }

    usort($result, static fn($a, $b) => $b['correct'] <=> $a['correct'] ?: strcmp($a['name'], $b['name']));
    return $result;
}

/**
 * Trailing win streak per team, as of their most recent finished game this season.
 * A loss or tie resets the streak to 0; teams with no finished games aren't included.
 * @return array<int,int> team_id => current win streak
 */
function team_win_streaks(int $seasonId): array
{
    if (!season_find($seasonId)) {
        return [];
    }
    $rows = db_all(
        "SELECT r.team_id, r.win
         FROM weeks w
         JOIN games g ON g.week_id = w.id AND g.status = 'final'
            AND g.home_score IS NOT NULL AND g.away_score IS NOT NULL
         JOIN (
            SELECT id AS game_id, home_team_id AS team_id, (home_score > away_score) AS win
            FROM games WHERE status = 'final'
            UNION ALL
            SELECT id, away_team_id, (away_score > home_score)
            FROM games WHERE status = 'final'
         ) r ON r.game_id = g.id
         WHERE w.season_id = ?
         ORDER BY r.team_id, w.week_number",
        [$seasonId]
    );
    $streaks = [];
    foreach ($rows as $row) {
        $teamId = (int)$row['team_id'];
        $streaks[$teamId] = $row['win'] ? (($streaks[$teamId] ?? 0) + 1) : 0;
    }
    return $streaks;
}

/**
 * Team standings, scoped to one season (defaults to the active one). This league
 * doesn't play ties, and a final score of 0-0 means the game didn't actually happen
 * (teams couldn't make it) rather than a real result, so both are excluded from
 * every team's win percentage - same as a game that hasn't been scored at all.
 */
function standings(?int $seasonId = null): array
{
    $seasonId ??= (int)(season_active()['id'] ?? 0);
    $season = season_find($seasonId);
    if (!$season) {
        return [];
    }
    if (season_is_closed($season)) {
        return standings_frozen($seasonId);
    }
    $rows = db_all(
        "SELECT t.id, t.name,
                COUNT(r.game_id) AS played,
                SUM(r.win) AS wins,
                SUM(r.loss) AS losses
         FROM teams t
         LEFT JOIN (
            SELECT g.id AS game_id, g.home_team_id AS team_id,
                   g.home_score > g.away_score AS win,
                   g.home_score < g.away_score AS loss
            FROM games g
            WHERE g.status = 'final' AND g.home_score IS NOT NULL AND g.away_score IS NOT NULL
              AND NOT (g.home_score = 0 AND g.away_score = 0)
            UNION ALL
            SELECT g.id, g.away_team_id,
                   g.away_score > g.home_score,
                   g.away_score < g.home_score
            FROM games g
            WHERE g.status = 'final' AND g.home_score IS NOT NULL AND g.away_score IS NOT NULL
              AND NOT (g.home_score = 0 AND g.away_score = 0)
         ) r ON r.team_id = t.id
         WHERE t.season_id = ? AND t.is_active = 1
         GROUP BY t.id, t.name",
        [$seasonId]
    );
    foreach ($rows as &$row) {
        $row['played'] = (int)$row['played'];
        $row['wins'] = (int)$row['wins'];
        $row['losses'] = (int)$row['losses'];
        $row['win_pct'] = $row['played'] > 0 ? $row['wins'] / $row['played'] : 0.0;
    }
    unset($row);
    usort($rows, static fn($a, $b) => $b['win_pct'] <=> $a['win_pct'] ?: strcmp($a['name'], $b['name']));
    return $rows;
}

function week_results_summary(int $weekId): array
{
    $games = week_games($weekId);
    foreach ($games as &$game) {
        $game['winner_id'] = game_winner_id($game);
    }
    return $games;
}
