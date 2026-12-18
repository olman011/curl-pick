<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

require_login();
if (!is_post()) {
    redirect('/index.php');
}
csrf_check();

$target = post_int('league_id') ?? 0;
if (!set_current_league($target)) {
    // Not a league this person belongs to (or it is closed): change nothing.
    flash('You are not a member of that league.', 'error');
    redirect('/index.php');
}

// Go back to the same kind of page, but never to a local id (week, season...) from the other league,
// and never to an admin page (admin rights are per league).
$back = (string)($_POST['back'] ?? '/index.php');
$ok = preg_match('#^/[A-Za-z0-9_./-]*$#', $back) && strpos($back, '//') === false && strpos($back, '/admin/') !== 0;
redirect($ok ? $back : '/index.php');
