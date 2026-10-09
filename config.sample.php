<?php
// Copy this file to config.php and fill in your local values.
// config.php is git-ignored and blocked from the browser by .htaccess.

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'website_factory');
define('DB_USER', 'root');
define('DB_PASS', '');

// Full URL of the project folder, no trailing slash.
define('BASE_URL', 'http://localhost/website-factory');

// Other names this computer may be opened by — e.g. from your phone over Tailscale or the home Wi-Fi.
// Exactly as typed in the phone's address bar, without http:// and without a path (add :port only if not 80).
// A request for any name that is not listed keeps getting links to BASE_URL above.
// define('ALLOWED_HOSTS', ['my-pc.tail1234.ts.net', '100.101.102.103', '192.168.1.20']);

// 'local' shows PHP errors on screen, anything else hides them.
define('APP_ENV', 'local');
define('APP_TIMEZONE', 'Asia/Kolkata');

// Backups (tools/backup.php, dashboard "Backup now") — see tools/restore.md. All optional.
// Where the ZIP files go. Use a folder that leaves this computer, e.g. the Google Drive
// desktop folder. Default when not set: backups/ inside the project (this computer only).
// define('BACKUP_DIR', 'G:/My Drive/website-factory-backups');
// How many backups to keep (the oldest are deleted).
define('BACKUP_KEEP', 14);
// AES-256 password of the ZIP files. Empty = not encrypted (the dashboard warns).
// Keep a copy of it OUTSIDE this file too — without it a backup cannot be opened.
define('BACKUP_PASSWORD', '');

// Find businesses (Prospects → Find businesses): a key of a Google Cloud project with "Places API (New)" switched on.
// Restrict the key to that API in the Google console. It is only ever sent to places.googleapis.com.
// define('GOOGLE_PLACES_KEY', '');

// Client onboarding links (site → Details → Client onboarding link). The form is the separate api/ app.
// Address of the api app, no trailing slash. Local test: http://localhost/website-factory/api
// define('ONBOARDING_URL', 'https://api.example.com');
// A long random text (at least 32 characters) — the SAME as 'secret' in api/config.php. It signs the links.
// define('ONBOARDING_SECRET', '');
