<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$wasGuest = user_is_demo_guest(current_user());
logout_user();
redirect($wasGuest ? '/' : '/login.php');       // someone leaving the demo goes back to the home page, not a sign-in form
