<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// "Backup now" on the dashboard. POST only; the ZIP is never offered for download here
// (it holds the whole database) — it is taken from the backup folder.

if (!is_post()) {
    redirect(admin_url('index.php'));
}
csrf_verify();

$result = Backup::run();
if ($result['ok']) {
    flash('success', sprintf(
        'Backup made: %s (%.1f MB, %d tables, %d uploaded files, %.0f s).%s',
        $result['file'],
        $result['bytes'] / 1048576,
        $result['tables'],
        $result['files'],
        $result['seconds'],
        $result['removed'] ? ' Removed old: ' . implode(', ', $result['removed']) . '.' : ''
    ));
} else {
    flash('danger', 'Backup failed: ' . $result['error']);
}
redirect(admin_url('index.php') . '#backup');
