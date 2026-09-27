<?php
declare(strict_types=1);

/**
 * Router for PHP's built-in server that behaves like normal shared hosting for a static
 * site copy: gzip for text files and long cache headers for versioned assets.
 * Local testing only (Lighthouse):
 *
 *   php -S localhost:8099 -t cache/static/{site-slug} tools/static-server.php
 */

$root = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\');
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
if ($path === '/' || str_ends_with($path, '/')) {
    $path .= 'index.html';
}
$file = realpath($root . $path);
if ($file === false || !str_starts_with($file, realpath($root)) || !is_file($file)) {
    // Like hosting with an error page: the nearest 404.html up the path (site root or subfolder).
    http_response_code(404);
    for ($dir = dirname($path); ; $dir = dirname($dir)) {
        $candidate = $root . rtrim(str_replace('\\', '/', $dir), '/') . '/404.html';
        if (is_file($candidate)) {
            header('Content-Type: text/html; charset=utf-8');
            readfile($candidate);
            exit;
        }
        if ($dir === '/' || $dir === '.' || $dir === '\\') {
            break;
        }
    }
    exit('Not found');
}

$types = [
    'html' => 'text/html; charset=utf-8', 'css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml',
    'json' => 'application/json', 'webp' => 'image/webp', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
    'png' => 'image/png', 'gif' => 'image/gif', 'woff2' => 'font/woff2', 'woff' => 'font/woff', 'ico' => 'image/x-icon',
];
$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
// Pages revalidate; assets carry ?v= cache-busting, so they can be cached for a year.
header($ext === 'html' ? 'Cache-Control: no-cache' : 'Cache-Control: public, max-age=31536000, immutable');

$body = (string) file_get_contents($file);
if (in_array($ext, ['html', 'css', 'js', 'svg', 'json'], true) && str_contains((string) ($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')) {
    $body = (string) gzencode($body, 6);
    header('Content-Encoding: gzip');
    header('Vary: Accept-Encoding');
}
header('Content-Length: ' . strlen($body));
echo $body;
