<?php
declare(strict_types=1);

/**
 * Website Factory API app — the small public side (onboarding form now; tracking and contact
 * forms later). It shares NO code, config or database with the admin panel: only the secret
 * that signs links.
 */
defined('WF_API') || exit;

const API_ROOT = __DIR__ . '/..';

$configFile = API_ROOT . '/config.php';
if (!is_file($configFile)) {
    http_response_code(503);
    exit('Not set up yet: copy config.sample.php to config.php.');
}
/** @var array $CONFIG */
$CONFIG = require $configFile;
if (!is_array($CONFIG) || strlen((string) ($CONFIG['secret'] ?? '')) < 32) {
    http_response_code(503);
    exit('Not set up yet: config.php needs a secret of at least 32 characters.');
}

$local = ($CONFIG['env'] ?? '') === 'local';
error_reporting(E_ALL);
ini_set('display_errors', $local ? '1' : '0');
ini_set('log_errors', '1');
date_default_timezone_set((string) ($CONFIG['timezone'] ?? 'Asia/Kolkata'));
mb_internal_encoding('UTF-8');

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

set_exception_handler(function (Throwable $e) use ($local): void {
    error_log('[wf-api] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    $wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    $message = $local ? $e->getMessage() : 'Something went wrong. Please try again in a minute.';
    echo $wantsJson ? json_encode(['ok' => false, 'error' => $message]) : htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    exit;
});

require __DIR__ . '/db.php';
require __DIR__ . '/token.php';
require __DIR__ . '/ratelimit.php';
require __DIR__ . '/lang.php';
require __DIR__ . '/fields.php';
require __DIR__ . '/uploads.php';

/** HTML-escape. */
function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function config(string $key): mixed
{
    global $CONFIG;
    return $CONFIG[$key] ?? null;
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); // never a forwarded header: it can be forged
}

/** @return never */
function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** A POST from another website is refused (the browser says where a request comes from). */
function same_origin(): bool
{
    $site = (string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($site !== '') {
        return $site === 'same-origin';
    }
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    return $origin === '' || parse_url($origin, PHP_URL_HOST) === explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0];
}
