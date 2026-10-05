<?php
declare(strict_types=1);

/**
 * Backups: one ZIP per run with the database dump, the uploads folder and a manifest.
 *
 *   {BACKUP_DIR}/wf-YYYYMMDD-HHMM.zip
 *     database.sql    mysqldump of DB_NAME
 *     uploads/…       every uploaded file
 *     manifest.json   date, row count per table, number of files, git commit
 *
 * Not in a backup: config.php, exports/, cache/, vendor/ and the code (that is in git).
 * Settings (config.php, all optional): BACKUP_DIR (default: backups/ in the project),
 * BACKUP_KEEP (default 14), BACKUP_PASSWORD (AES-256; empty = not encrypted), MYSQLDUMP_PATH.
 * Used by tools/backup.php (CLI, Task Scheduler) and the dashboard's "Backup now".
 */
final class Backup
{
    private const NAME = '/^wf-\d{8}-\d{4}(\d{2})?\.zip$/';
    public const STALE_HOURS = 48;

    public static function dir(): string
    {
        $dir = defined('BACKUP_DIR') && trim((string) BACKUP_DIR) !== '' ? (string) BACKUP_DIR : APP_ROOT . '/backups';
        return rtrim(str_replace('\\', '/', $dir), '/');
    }

    public static function keep(): int
    {
        return max(1, defined('BACKUP_KEEP') ? (int) BACKUP_KEEP : 14);
    }

    public static function encrypted(): bool
    {
        return self::password() !== '';
    }

    /** Is the destination inside the project folder (so a dead disk loses site and backups together)? */
    public static function isLocal(): bool
    {
        $dir = strtolower((string) (realpath(self::dir()) ?: self::dir()));
        $root = strtolower((string) realpath(APP_ROOT));
        return str_starts_with(str_replace('\\', '/', $dir) . '/', str_replace('\\', '/', $root) . '/');
    }

    /**
     * Existing backups, newest first.
     * @return array<int, array{file: string, bytes: int, time: int}>
     */
    public static function all(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/wf-*.zip') ?: [] as $file) {
            if (preg_match(self::NAME, basename($file))) {
                $out[] = ['file' => basename($file), 'bytes' => (int) filesize($file), 'time' => (int) filemtime($file)];
            }
        }
        usort($out, fn ($a, $b) => [$b['time'], $b['file']] <=> [$a['time'], $a['file']]);
        return $out;
    }

    /** Result of the last run (also a failed one), or null. */
    public static function lastRun(): ?array
    {
        $data = json_decode((string) @file_get_contents(self::statusFile()), true);
        return is_array($data) ? $data : null;
    }

    /**
     * What the dashboard shows: the newest backup and everything worth a warning.
     * @return array{latest: ?array, count: int, dir: string, keep: int, warnings: string[]}
     */
    public static function overview(): array
    {
        $all = self::all();
        $latest = $all[0] ?? null;
        $last = self::lastRun();
        $warnings = [];
        if ($last !== null && empty($last['ok'])) {
            $warnings[] = 'The last backup run failed (' . date('d M Y, H:i', (int) ($last['time'] ?? time())) . '): ' . (string) ($last['error'] ?? 'unknown error');
        }
        if ($latest === null) {
            $warnings[] = 'No backup has been made yet.';
        } elseif (time() - $latest['time'] > self::STALE_HOURS * 3600) {
            $warnings[] = 'The newest backup is older than ' . (self::STALE_HOURS / 24) . ' days — check the scheduled task.';
        }
        if (!self::encrypted()) {
            $warnings[] = 'Backups are not encrypted: set BACKUP_PASSWORD in config.php.';
        }
        if (self::isLocal()) {
            $warnings[] = 'Backup sirf isi computer pe hai: the destination is inside the project folder. Set BACKUP_DIR in config.php to a synced or external folder.';
        }
        return ['latest' => $latest, 'count' => count($all), 'dir' => self::dir(), 'keep' => self::keep(), 'warnings' => $warnings];
    }

    /**
     * Make a backup now.
     * @return array{ok: bool, file?: string, bytes?: int, seconds?: float, tables?: int, rows?: int, files?: int, removed?: string[], error?: string}
     */
    public static function run(): array
    {
        @set_time_limit(900);
        $started = microtime(true);
        $dir = self::dir();
        $lock = null;
        $tmpZip = null;
        $tmpSql = null;
        try {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException("Cannot create the backup folder: {$dir}");
            }
            self::protect($dir);
            $lock = fopen($dir . '/.backup.lock', 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Another backup is running right now.');
            }

            $tmpSql = self::dump();
            $counts = self::rowCounts();

            $stamp = date('Ymd-Hi');
            $name = is_file("{$dir}/wf-{$stamp}.zip") ? 'wf-' . date('Ymd-His') . '.zip' : "wf-{$stamp}.zip";
            $tmpZip = "{$dir}/.{$name}.part"; // renamed when complete, so a sync client never uploads half a file
            $zip = new ZipArchive();
            if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Cannot write the ZIP file in ' . $dir);
            }
            $password = self::password();
            $add = function (string $path, string $entry, bool $store) use ($zip, $password): void {
                if (!$zip->addFile($path, $entry)) {
                    throw new RuntimeException("Cannot add {$entry} to the ZIP.");
                }
                if ($store) {
                    $zip->setCompressionName($entry, ZipArchive::CM_STORE); // images are compressed already
                }
                if ($password !== '') {
                    $zip->setEncryptionName($entry, ZipArchive::EM_AES_256, $password);
                }
            };

            $add($tmpSql, 'database.sql', false);
            $files = 0;
            $uploads = APP_ROOT . '/uploads';
            if (is_dir($uploads)) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($uploads) + 1));
                    if (!$f->isFile() || str_starts_with($rel, '_tmp')) {
                        continue; // staging folders of imports are not site data
                    }
                    $add($f->getPathname(), 'uploads/' . $rel, (bool) preg_match('/\.(jpe?g|png|webp|gif|zip|woff2?)$/i', $rel));
                    $files++;
                }
            }
            $manifest = [
                'app'       => 'website-factory',
                'created'   => date('c'),
                'database'  => DB_NAME,
                'tables'    => $counts,
                'rows'      => array_sum($counts),
                'uploads'   => $files,
                'commit'    => trim((string) @shell_exec('git -C ' . escapeshellarg(APP_ROOT) . ' rev-parse --short HEAD 2>' . (DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null'))),
                'encrypted' => $password !== '',
            ];
            $zip->addFromString('manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            if ($password !== '') {
                $zip->setEncryptionName('manifest.json', ZipArchive::EM_AES_256, $password);
            }
            if (!$zip->close()) {
                throw new RuntimeException('Writing the ZIP failed (disk full?).');
            }
            if (!rename($tmpZip, "{$dir}/{$name}")) {
                throw new RuntimeException('Could not finish the ZIP file.');
            }
            $tmpZip = null;

            $removed = self::prune();
            $result = ['ok' => true, 'file' => $name, 'bytes' => (int) filesize("{$dir}/{$name}"), 'seconds' => round(microtime(true) - $started, 1),
                       'tables' => count($counts), 'rows' => array_sum($counts), 'files' => $files, 'removed' => $removed];
        } catch (Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            if ($tmpSql !== null) {
                @unlink($tmpSql);
            }
            if ($tmpZip !== null) {
                @unlink($tmpZip);
            }
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        @file_put_contents(self::statusFile(), json_encode($result + ['time' => time()]));
        return $result;
    }

    /** Keep the newest keep() backups. @return string[] deleted file names */
    public static function prune(): array
    {
        $removed = [];
        foreach (array_slice(self::all(), self::keep()) as $old) {
            if (@unlink(self::dir() . '/' . $old['file'])) {
                $removed[] = $old['file'];
            }
        }
        return $removed;
    }

    /** mysqldump of the whole database into a temp file. @return string path */
    private static function dump(): string
    {
        $bin = self::mysqldump();
        $tmp = sys_get_temp_dir();
        $sql = tempnam($tmp, 'wfsql');
        // The password travels in a private options file, never on the command line.
        $cnf = tempnam($tmp, 'wfcnf');
        file_put_contents($cnf, "[client]\nhost=\"" . DB_HOST . "\"\nport=" . (int) DB_PORT . "\nuser=\"" . addcslashes((string) DB_USER, '"\\') . "\"\npassword=\"" . addcslashes((string) DB_PASS, '"\\') . "\"\n");
        $cmd = [$bin, '--defaults-extra-file=' . $cnf, '--single-transaction', '--routines', '--triggers', '--hex-blob',
                '--default-character-set=utf8mb4', '--result-file=' . $sql, DB_NAME];
        try {
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($proc)) {
                throw new RuntimeException('Could not start mysqldump.');
            }
            stream_get_contents($pipes[1]);
            $err = trim((string) stream_get_contents($pipes[2]));
            $code = proc_close($proc);
        } finally {
            @unlink($cnf);
        }
        if ($code !== 0 || !is_file($sql) || filesize($sql) < 200) {
            @unlink($sql);
            throw new RuntimeException('mysqldump failed' . ($err !== '' ? ': ' . $err : " (exit code {$code})."));
        }
        // A complete dump ends with this line; anything else was cut short.
        $tail = (string) file_get_contents($sql, false, null, max(0, filesize($sql) - 200));
        if (!str_contains($tail, 'Dump completed')) {
            @unlink($sql);
            throw new RuntimeException('The database dump is incomplete.');
        }
        return $sql;
    }

    private static function mysqldump(): string
    {
        $candidates = array_filter([
            defined('MYSQLDUMP_PATH') ? (string) MYSQLDUMP_PATH : '',
            dirname(PHP_BINARY) . '/../mysql/bin/mysqldump.exe',    // XAMPP, CLI:    C:\xampp\php\php.exe
            dirname(PHP_BINARY) . '/../../mysql/bin/mysqldump.exe', // XAMPP, Apache: C:\xampp\apache\bin\httpd.exe
            'C:/xampp/mysql/bin/mysqldump.exe',
            '/usr/bin/mysqldump',
        ]);
        foreach ($candidates as $c) {
            if (is_file($c)) {
                return (string) realpath($c);
            }
        }
        throw new RuntimeException('mysqldump was not found — set MYSQLDUMP_PATH in config.php.');
    }

    /** @return array<string, int> table => rows (for the manifest and restore checks) */
    public static function rowCounts(): array
    {
        $counts = [];
        foreach (DB::all('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'') as $row) {
            $table = (string) reset($row);
            $counts[$table] = (int) DB::value('SELECT COUNT(*) FROM ' . DB::ident($table));
        }
        ksort($counts);
        return $counts;
    }

    private static function password(): string
    {
        return defined('BACKUP_PASSWORD') ? (string) BACKUP_PASSWORD : '';
    }

    private static function statusFile(): string
    {
        return APP_ROOT . '/cache/backup-status.json';
    }

    /** A backup folder inside the web root must never be served. */
    private static function protect(string $dir): void
    {
        if (self::isLocal() && !is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "# Backups hold the whole database — never served.\nRequire all denied\n");
        }
    }
}
