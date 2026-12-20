<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require APP_ROOT . '/src/layout.php';

/* The "interested for your club?" form on the home page. Stored first (so nothing is lost if email fails), then emailed. */
if (!is_post()) {
    redirect('/#contact');
}
csrf_check();

if (!table_present('contact_requests')) {
    flash('The form is not available right now.', 'error');
    redirect('/');
}
// A hidden field only a script would fill in: act as though it worked, store nothing.
if (trim((string)($_POST['website'] ?? '')) !== '') {
    flash('Thank you. We will be in touch by email.');
    redirect('/#contact');
}
if (rate_limit_hit('contact_ip', rate_key(client_address()['ip']), 3600) > 4) {
    flash('You have sent several messages in the last hour. Please try again a little later.', 'error');
    redirect('/#contact');
}

$clean = static fn(string $v, int $max): string => mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', $v)), 0, $max);
$name = $clean((string)($_POST['name'] ?? ''), 120);
$club = $clean((string)($_POST['club'] ?? ''), 160);
$email = strtolower($clean((string)($_POST['email'] ?? ''), 190));
$message = mb_substr(trim(str_replace("\0", '', (string)($_POST['message'] ?? ''))), 0, 2000);
if ($name === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    flash('Please fill in your name, a valid email and a message.', 'error');
    redirect('/#contact');
}

db_run('INSERT INTO contact_requests (name, club, email, message) VALUES (?, ?, ?, ?)', [$name, $club, $email, $message]);
$id = (int)db()->lastInsertId();

$inbox = trim(platform_setting('contact_inbox'));
if (!filter_var($inbox, FILTER_VALIDATE_EMAIL)) {
    $inbox = (string)db_value(
        "SELECT u.email FROM admin_roles r JOIN users u ON u.id = r.user_id
         WHERE r.role = 'platform' AND u.is_active = 1 ORDER BY u.id LIMIT 1"
    );
}
if ($inbox !== '' && mail_is_configured()) {
    $body = "Someone filled in the form on the Curl Pick home page.\n\nName: $name\nClub: " . ($club !== '' ? $club : '(not given)')
          . "\nEmail: $email\n\n$message\n\n(Also saved under Admin > Public site.)\n";
    $res = send_mail($inbox, '', 'Curl Pick: interest from ' . ($club !== '' ? $club : $name), $body);
    if (!empty($res['ok'])) {
        db_run('UPDATE contact_requests SET emailed = 1 WHERE id = ?', [$id]);
    }
}
flash('Thank you. We will be in touch by email.');
redirect('/#contact');
