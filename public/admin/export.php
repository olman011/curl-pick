<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

/* Season results or picks as CSV, for the admins of the current league. Names only: no email addresses. */
$admin = require_admin();
$season = season_find((int)(get_int('season') ?? 0));
if (!$season || !can($admin, 'season.export', scope_league(current_league_id()))) {
    http_response_code(404);
    exit('Not found.');
}
$what = ($_GET['what'] ?? 'results') === 'picks' ? 'picks' : 'results';
$safe = static fn(string $v): string => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;   // spreadsheet formula guard
$file = preg_replace('/[^a-z0-9]+/i', '-', $season['name']) . '-' . $what . '.csv';
audit('season.export', 'league', current_league_id(), 'season', (int)$season['id'], ['what' => $what, 'season' => $season['name']]);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . trim($file, '-') . '"');
$out = fopen('php://output', 'w');
if ($what === 'results') {
    fputcsv($out, ['Rank', 'Member', 'Correct', 'Weeks counted', 'Perfect weeks', 'Medal']);
    $medals = [0 => '', 1 => 'gold', 2 => 'silver', 3 => 'bronze'];
    if (season_is_closed($season)) {
        foreach (season_leaderboard_frozen((int)$season['id']) as $r) {
            fputcsv($out, [$r['rank_no'], $safe($r['name']), $r['correct'], $r['weeks_played'], $r['perfect_weeks'], $medals[$r['medal']] ?? '']);
        }
    } else {
        $pos = 0; $rank = 0; $prev = null;
        foreach (season_leaderboard((int)$season['id']) as $r) {
            $pos++;
            if ($r['correct'] !== $prev) { $rank = $pos; }
            $prev = $r['correct'];
            fputcsv($out, [$rank, $safe($r['name']), $r['correct'], $r['weeks_played'], '', '']);
        }
    }
} else {
    fputcsv($out, ['Week', 'Game date', 'Home team', 'Away team', 'Final score', 'Member', 'Picked']);
    $rows = db_all(
        "SELECT STRAIGHT_JOIN w.week_number, w.game_date, ht.name AS home, at.name AS away, g.home_score, g.away_score, g.status,
                u.name AS member, pt.name AS picked
         FROM weeks w JOIN games g ON g.week_id = w.id JOIN picks p ON p.game_id = g.id
         JOIN teams ht ON ht.id = g.home_team_id JOIN teams at ON at.id = g.away_team_id
         JOIN users u ON u.id = p.user_id JOIN teams pt ON pt.id = p.picked_team_id
         WHERE w.season_id = ? ORDER BY w.week_number, g.id, u.name",
        [(int)$season['id']]
    );
    foreach ($rows as $r) {
        $score = $r['status'] === 'final' ? $r['home_score'] . '-' . $r['away_score'] : '';
        fputcsv($out, [$r['week_number'], $r['game_date'], $safe($r['home']), $safe($r['away']), $score, $safe($r['member']), $safe($r['picked'])]);
    }
}
fclose($out);
