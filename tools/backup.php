<?php
declare(strict_types=1);

/**
 * Makes a backup: database dump + uploads/ → {BACKUP_DIR}/wf-YYYYMMDD-HHMM.zip, then removes
 * the oldest ones beyond BACKUP_KEEP (see includes/Backup.php and tools/restore.md).
 *
 *   php tools/backup.php
 *
 * Exit code 0 = backup made, 1 = failed (the message is printed). For Windows Task Scheduler
 * use tools/backup.bat, which also keeps a log.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/config.php';
date_default_timezone_set(APP_TIMEZONE);
require APP_ROOT . '/includes/db.php';
require APP_ROOT . '/includes/Backup.php';

$result = Backup::run();
$when = date('Y-m-d H:i:s');
if (!$result['ok']) {
    fwrite(STDERR, "[{$when}] BACKUP FAILED: {$result['error']}\n");
    exit(1);
}
printf(
    "[%s] %s  %.1f MB  %d tables / %d rows, %d uploaded files, %.1fs%s%s\n",
    $when,
    Backup::dir() . '/' . $result['file'],
    $result['bytes'] / 1048576,
    $result['tables'],
    $result['rows'],
    $result['files'],
    $result['seconds'],
    Backup::encrypted() ? ', encrypted' : ', NOT encrypted (set BACKUP_PASSWORD)',
    $result['removed'] ? ', removed old: ' . implode(', ', $result['removed']) : ''
);
