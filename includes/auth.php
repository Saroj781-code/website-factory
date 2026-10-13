<?php
declare(strict_types=1);

const LOGIN_MAX_ATTEMPTS = 5;      // failed attempts allowed ...
const LOGIN_LOCK_MINUTES = 15;     // ... within this window, then locked for the same window
const SESSION_IDLE_SECONDS = 7200;        // log out after 2 hours without activity …
const SESSION_IDLE_SECONDS_LOCAL = 28800; // … 8 hours on the own computer (APP_ENV 'local')

// Valid bcrypt hash used when the email is unknown, so response time
// doesn't reveal which emails exist.
const DUMMY_PASSWORD_HASH = '$2y$10$FZqZDgWadwo0yu19z2I0suETPpGFDXlYH9Q.38TU8rjzkY5XbFklm';

/** How long a login may sit idle: 8 hours where APP_ENV is 'local', 2 hours anywhere else. */
function session_idle_seconds(): int
{
    return defined('APP_ENV') && APP_ENV === 'local' ? SESSION_IDLE_SECONDS_LOCAL : SESSION_IDLE_SECONDS;
}

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    // PHP deletes session files after session.gc_maxlifetime (24 minutes by default), and in a shared folder
    // another app's clean-up does it with its own, shorter limit. So: our own folder and our own limit.
    $dir = APP_ROOT . '/cache/sessions';
    if (is_dir($dir) || @mkdir($dir, 0700, true)) {
        ini_set('session.save_path', $dir);
    }
    ini_set('session.gc_maxlifetime', (string) (session_idle_seconds() + 600));
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('wf_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => rtrim((string) parse_url(BASE_URL, PHP_URL_PATH), '/') . '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function current_admin(): ?array
{
    static $admin = false;
    if ($admin === false) {
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        $admin = $id ? DB::one('SELECT id, name, email FROM admins WHERE id = ? AND is_active = 1', [$id]) : null;
    }
    return $admin;
}

/** Guard for every protected page. Redirects to login when not signed in. */
function require_login(): array
{
    if (isset($_SESSION['admin_id']) && time() - (int) ($_SESSION['last_activity'] ?? 0) > session_idle_seconds()) {
        logout();
        start_secure_session();
        flash('warning', 'Your session expired. Please log in again.');
    }

    $admin = current_admin();
    if ($admin === null) {
        if (!is_post()) {
            $_SESSION['intended'] = (string) ($_SERVER['REQUEST_URI'] ?? '');
        }
        redirect(admin_url('login.php'));
    }

    $_SESSION['last_activity'] = time();
    return $admin;
}

/** Seconds until this email/IP may try again (0 = not locked). */
function login_lock_seconds(string $email, string $ip): int
{
    // The lock lifts when the Nth most recent failure falls out of the window.
    $row = DB::one(
        'SELECT attempted_at FROM login_attempts
          WHERE success = 0 AND (ip = ? OR email = ?) AND attempted_at > NOW() - INTERVAL ? MINUTE
          ORDER BY attempted_at DESC LIMIT 1 OFFSET ?',
        [$ip, $email, LOGIN_LOCK_MINUTES, LOGIN_MAX_ATTEMPTS - 1]
    );
    if ($row === null) {
        return 0;
    }
    return max(0, strtotime($row['attempted_at']) + LOGIN_LOCK_MINUTES * 60 - time());
}

function lock_message(int $seconds): string
{
    return sprintf('Too many failed attempts. Try again in %d minute(s).', max(1, (int) ceil($seconds / 60)));
}

/** @return string|null error message, or null on success */
function attempt_login(string $email, string $password): ?string
{
    $email = mb_strtolower(trim($email));
    $ip = client_ip();

    if ($wait = login_lock_seconds($email, $ip)) {
        return lock_message($wait);
    }

    $admin = DB::one('SELECT id, password_hash, is_active FROM admins WHERE email = ?', [$email]);
    $valid = password_verify($password, $admin['password_hash'] ?? DUMMY_PASSWORD_HASH)
        && $admin !== null
        && (int) $admin['is_active'] === 1;

    DB::insert('login_attempts', ['ip' => $ip, 'email' => $email, 'success' => $valid ? 1 : 0]);

    if (!$valid) {
        $wait = login_lock_seconds($email, $ip);
        return $wait ? lock_message($wait) : 'Invalid email or password.';
    }

    if (password_needs_rehash($admin['password_hash'], PASSWORD_DEFAULT)) {
        DB::update('admins', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], ['id' => $admin['id']]);
    }
    DB::update('admins', ['last_login_at' => date('Y-m-d H:i:s'), 'last_login_ip' => $ip], ['id' => $admin['id']]);
    DB::run('DELETE FROM login_attempts WHERE success = 0 AND (ip = ? OR email = ?)', [$ip, $email]);
    DB::run('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 30 DAY');

    session_regenerate_id(true);
    unset($_SESSION['_csrf']); // new session, new CSRF token
    $_SESSION['admin_id'] = (int) $admin['id'];
    $_SESSION['last_activity'] = time();
    return null;
}

function logout(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'],
        ]);
    }
    session_destroy();
}
