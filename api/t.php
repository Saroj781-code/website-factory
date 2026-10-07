<?php
declare(strict_types=1);
const WF_API = true;
require __DIR__ . '/lib/bootstrap.php';

// Beacon of a demo site: "this demo was opened" / "this button was pressed".
// POST from the demo page (navigator.sendBeacon), fields:
//   r  <code>-<tag>   from the demo link (?r=…); the tag proves the code was issued by the admin
//   e  view | click
//   k  click only: whatsapp | call | directions | menu
//   p  the page of the demo ("home", "privacy-policy", "menu/paneer-tikka")
// Stored: code, event, target, page, time. NOT stored: IP address, cookies, browser, referrer.
// The answer is always empty (204) — a beacon does not read it, and nothing is told to a stranger.

$done = function (): never {
    http_response_code(204);
    header('Access-Control-Allow-Origin: *'); // a demo lives on another address than this app
    exit;
};
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $done();
}
$field = fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$code = DemoCode::read($field('r'), (string) config('secret'));
$event = $field('e');
if ($code === null || !in_array($event, ['view', 'click'], true)) {
    $done();
}
$target = $event === 'click' && in_array($field('k'), ['whatsapp', 'call', 'directions', 'menu'], true) ? $field('k') : null;
if ($event === 'click' && $target === null) {
    $done();
}
$page = substr((string) preg_replace('/[^a-z0-9\-\/]+/', '', strtolower($field('p'))), 0, 80);

// The limits count by a daily hash of the IP address (lib/ratelimit.php) — the address itself is not kept.
if (!RateLimit::hit('track', client_ip()) || !RateLimit::hit('track-code', $code)) {
    $done();
}
ApiDb::run('INSERT INTO demo_events (code, event, target, page) VALUES (?, ?, ?, ?)', [$code, $event, $target, $page !== '' ? $page : 'home']);
$done();
