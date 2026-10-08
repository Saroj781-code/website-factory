<?php
declare(strict_types=1);

// ---------------------------------------------------------------------
// Output & URLs
// ---------------------------------------------------------------------

/** Escape anything for HTML text or attribute context. */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * BASE_URL as this request should see it. The panel is normally opened as http://localhost/…; from a
 * phone it is opened through another name of the same computer (a Tailscale name, a LAN address).
 * Only a host listed in ALLOWED_HOSTS (config.php) is taken over — any other Host header gets links
 * to the configured BASE_URL, so a made-up host can never end up in a link or a redirect.
 */
function base_url(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    $base = rtrim(BASE_URL, '/');
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $allowed = defined('ALLOWED_HOSTS') && is_array(ALLOWED_HOSTS) ? array_map(fn ($h) => strtolower(trim((string) $h)), ALLOWED_HOSTS) : [];
    if ($host !== '' && preg_match('/^[a-z0-9.\-]+(:\d{1,5})?$/', $host) && in_array($host, $allowed, true)) {
        $base = (is_https() ? 'https' : 'http') . '://' . $host . rtrim((string) parse_url(BASE_URL, PHP_URL_PATH), '/');
    }
    return $base;
}

function url(string $path = '', array $query = []): string
{
    $url = base_url() . '/' . ltrim($path, '/');
    $query = array_filter($query, fn ($v) => $v !== null && $v !== '');
    return $query ? $url . '?' . http_build_query($query) : $url;
}

function admin_url(string $page = '', array $query = []): string
{
    return url('admin/' . ltrim($page, '/'), $query);
}

/** URL of a file in assets/, with ?v=<mtime> so browsers pick up changes after an update. */
function asset(string $path): string
{
    $path = ltrim($path, '/');
    $file = APP_ROOT . '/assets/' . $path;
    return url('assets/' . $path) . (is_file($file) ? '?v=' . filemtime($file) : '');
}

/** URL path of the admin folder, e.g. "/website-factory/admin/". */
function admin_base_path(): string
{
    return rtrim((string) parse_url(BASE_URL, PHP_URL_PATH), '/') . '/admin/';
}

/** Current query string with some keys replaced (null/'' removes a key). */
function query_with(array $override): string
{
    $params = array_merge($_GET, $override);
    $params = array_filter($params, fn ($v) => $v !== null && $v !== '' && !is_array($v));
    return http_build_query($params);
}

function redirect(string $to): never
{
    header('Location: ' . $to);
    exit;
}

/** Accept only a local admin path as a redirect target (prevents open redirects). */
function safe_return(string $to, string $fallback): string
{
    $ok = $to !== ''
        && str_starts_with($to, admin_base_path())
        && !str_contains($to, '//')
        && !str_contains($to, '\\')
        && !preg_match('/[\r\n]/', $to);
    return $ok ? $to : $fallback;
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function abort(int $code, string $message): never
{
    http_response_code($code);
    $title = match ($code) {
        400 => 'Bad Request',
        403 => 'Forbidden',
        404 => 'Not Found',
        419 => 'Page Expired',
        default => 'Error',
    };
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . '</title>'
        . '<link rel="stylesheet" href="' . e(asset('vendor/bootstrap/css/bootstrap.min.css')) . '">'
        . '</head><body class="bg-body-tertiary"><div class="container py-5" style="max-width:560px">'
        . '<div class="card shadow-sm"><div class="card-body p-4">'
        . '<h1 class="h4">' . $code . ' · ' . e($title) . '</h1>'
        . '<p class="text-secondary">' . e($message) . '</p>'
        . '<a class="btn btn-primary" href="' . e(admin_url()) . '">Go to admin</a>'
        . '</div></div></div></body></html>';
    exit;
}

// ---------------------------------------------------------------------
// Request input
// ---------------------------------------------------------------------

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** Trimmed string from $_POST. */
function input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function input_int(string $key, int $default = 0): int
{
    $value = filter_var($_POST[$key] ?? null, FILTER_VALIDATE_INT);
    return is_int($value) ? $value : $default;
}

/** Trimmed string from $_GET. */
function query(string $key, string $default = ''): string
{
    $value = $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function query_int(string $key, int $default = 0): int
{
    $value = filter_var($_GET[$key] ?? null, FILTER_VALIDATE_INT);
    return is_int($value) ? $value : $default;
}

// ---------------------------------------------------------------------
// Flash messages
// ---------------------------------------------------------------------

/** @param string $type success | danger | warning | info */
function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $messages = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $messages;
}

// ---------------------------------------------------------------------
// Misc
// ---------------------------------------------------------------------

/**
 * URL slug: only a-z, 0-9 and single hyphens.
 * Indian-script names are transliterated to readable Latin (needs the intl extension):
 * गणेश किराना स्टोर -> ganesh-kirana-stor, ଜଗନ୍ନାଥ -> jagannath, ज्ञान -> gyan.
 */
function slugify(string $text, int $max = 80): string
{
    $text = str_replace(["'", '’', '‘'], '', $text); // Saroj's -> sarojs, not saroj-s

    if (function_exists('transliterator_transliterate')) {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $text = implode(' ', array_map('transliterate_indic_word', $words));
        $text = transliterator_transliterate('Any-Latin; Latin-ASCII', $text) ?: $text;
    } elseif (function_exists('iconv')) {
        // Without intl: at least turn accented Latin letters into ASCII (é -> e).
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        // Some iconv builds (Windows) emit accent marks separately: é -> 'e
        $text = $ascii !== false ? preg_replace('/[\'"`^~]/', '', $ascii) : $text;
    }
    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
    return trim(substr(trim($text, '-'), 0, $max), '-');
}

/**
 * Transliterate one word written in an Indian script (Devanagari ... Malayalam,
 * U+0900–U+0DFF) the way people spell it in English. Other words pass through.
 */
function transliterate_indic_word(string $word): string
{
    if (!preg_match('/[\x{0900}-\x{0DFF}]/u', $word)) {
        return $word;
    }
    // Trailing chandrabindu / anusvara (ँ ं, ଁ ଂ and their equivalents): साईं -> साई
    $word = preg_replace('/[\x{0901}\x{0902}\x{0981}\x{0982}\x{0A01}\x{0A02}\x{0A70}\x{0A81}\x{0A82}\x{0B01}\x{0B02}\x{0B82}\x{0C00}-\x{0C02}\x{0C80}-\x{0C82}\x{0D00}-\x{0D02}]+$/u', '', $word) ?? $word;
    $endsInConjunct = (bool) preg_match(indic_final_conjunct_regex(), $word);
    // ICU separates adjacent vowels with an apostrophe: sā'ī
    $word = str_replace("'", '', (string) transliterator_transliterate('Any-Latin', $word));
    // Drop the inherent short "a" at the end (gaṇēśa -> gaṇēś); long ā stays (kirānā),
    // and so does "a" after a र/य/व conjunct (mitra, chandra, satya).
    if (!$endsInConjunct) {
        $word = preg_replace('/(?<=[^aeiouāēīōū])a$/u', '', $word) ?? $word;
    }
    // ISO letters -> common English spelling. strtr() matches longest keys first,
    // so "ch" (छ) becomes "chh" before "c" (च) becomes "ch". jñ = ज्ञ / ଜ୍ଞ.
    return strtr($word, [
        'ch' => 'chh', 'c' => 'ch', 'jñ' => 'gy',
        'ś' => 'sh', 'ṣ' => 'sh', 'Ś' => 'Sh', 'Ṣ' => 'Sh',
    ]);
}

/**
 * Matches a word ending in virama + ra/ya/va (न्द्र, त्र, न्त्र, त्य, र्य, त्व)
 * in any Indian script. Only these clusters keep their final "a": loanwords
 * that end in other clusters (ट्रेडर्स, टेस्ट, पार्क) still lose it.
 */
function indic_final_conjunct_regex(): string
{
    static $regex = null;
    if ($regex === null) {
        $virama = $finals = '';
        // Each script block is 0x80 wide and uses the same offsets.
        for ($base = 0x0900; $base <= 0x0D00; $base += 0x80) {
            $virama .= sprintf('\x{%04X}', $base + 0x4D);
            foreach ([0x2F, 0x30, 0x35] as $offset) { // ya, ra, va
                $finals .= sprintf('\x{%04X}', $base + $offset);
            }
        }
        $finals .= '\x{0B5F}\x{0B71}'; // Odia ୟ (yya) and ୱ (wa)
        $regex = "/[{$virama}][{$finals}]\\p{Mn}?$/u";
    }
    return $regex;
}

/** Escape % and _ for use inside a LIKE pattern. */
function like_escape(string $value): string
{
    return addcslashes($value, '%_\\');
}

/** @return array{page:int, per_page:int, pages:int, total:int, offset:int} */
function paginate(int $total, int $page, int $perPage = 20): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, $page), $pages);
    return [
        'page'     => $page,
        'per_page' => $perPage,
        'pages'    => $pages,
        'total'    => $total,
        'offset'   => ($page - 1) * $perPage,
    ];
}

function format_date(?string $value, string $format = 'd M Y'): string
{
    if (!$value) {
        return '—';
    }
    $time = strtotime($value);
    return $time ? date($format, $time) : '—';
}

/** Convert '' to null so optional columns store NULL instead of empty strings. */
function nullify(array $data): array
{
    return array_map(fn ($v) => $v === '' ? null : $v, $data);
}
