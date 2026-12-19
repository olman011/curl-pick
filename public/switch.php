<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

require_login();
if (!is_post()) {
    redirect('/index.php');
}
csrf_check();

$target = post_int('league_id') ?? 0;
$adminSwitch = ($_POST['admin'] ?? '') === '1';

// Two separate choices: the league you PLAY in (memberships) and the league you ADMINISTER (your roles).
if ($adminSwitch) {
    if (!set_admin_league($target)) {
        flash('You do not administer that league.', 'error');
        redirect('/admin/index.php');
    }
} elseif (!set_current_league($target)) {
    // Not a league this person belongs to (or it is closed): change nothing.
    flash('You are not a member of that league.', 'error');
    redirect('/index.php');
}

// Go back to the same kind of page, but never with a local id (week, season...) from the other league.
// Playing never lands on an admin page (admin rights are per league); administering stays in the admin area.
$back = (string)($_POST['back'] ?? '/index.php');
$ok = preg_match('#^/[A-Za-z0-9_./-]*$#', $back) && strpos($back, '//') === false;
if ($adminSwitch) {
    $ok = $ok && strpos($back, '/admin/') === 0;
} else {
    $ok = $ok && strpos($back, '/admin/') !== 0;
}
redirect($ok ? $back : ($adminSwitch ? '/admin/index.php' : '/index.php'));
