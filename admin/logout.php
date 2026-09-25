<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

// Logout is POST + CSRF only, so a link or image on another page can't log you out.
if (!is_post()) {
    redirect(admin_url());
}
csrf_verify();

logout();
start_secure_session();
flash('success', 'You have been logged out.');
redirect(admin_url('login.php'));
