<?php
declare(strict_types=1);
const WF_API = true;
require __DIR__ . '/lib/bootstrap.php';

// The admin panel's side door: it pulls what clients sent and then removes it from this server.
// POST only. Every request is signed with the shared secret:
//   time   unix time of the request (5 minutes of clock difference allowed)
//   sign   HMAC-SHA256( "sync|<time>|<action>|<id>|<ids>|<file>|<sha256 of hashes>" )
// Actions:
//   status   ids=a,b,c           → state of each link: none | draft | submitted | purged, file count
//   fetch    id                  → the submitted data and the list of files with their SHA-256
//   file     id, file            → the bytes of one file
//   purge    id, hashes (JSON)   → delete the data and files — ONLY when the caller proves it holds
//                                  every file (same SHA-256 for each) and the data (same SHA-256)
//   discard  id                  → delete without proof: for a link the admin cancelled
//   events                       → demo view / click events, oldest first (at most 5000), with the highest id
//   events_purge  file=<id>      → delete the events up to that id (the admin has stored them)
// A purged / discarded link stays locked (the client cannot fill it in again).

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    json_out(['ok' => false, 'error' => 'POST only.'], 405);
}
$ip = client_ip();
if (RateLimit::blocked('badsync', $ip) || !RateLimit::hit('sync', $ip)) {
    json_out(['ok' => false, 'error' => 'Too many requests.'], 429);
}

$post = fn (string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$action = $post('action');
$id = $post('id');
$ids = $post('ids');
$file = $post('file');
$hashes = $post('hashes');
$time = (int) $post('time');
$expected = hash_hmac('sha256', implode('|', ['sync', $time, $action, $id, $ids, $file, hash('sha256', $hashes)]), (string) config('secret'));
if (abs(time() - $time) > 300 || !hash_equals($expected, $post('sign'))) {
    RateLimit::hit('badsync', $ip);
    json_out(['ok' => false, 'error' => 'Not allowed.'], 403);
}

$validId = fn (string $v): bool => (bool) preg_match('/^[a-f0-9]{32}$/', $v);
$dir = fn (string $tokenId): string => API_ROOT . '/uploads/' . $tokenId;

/** none | draft | submitted | purged */
$state = function (?array $s): string {
    if ($s === null) {
        return 'none';
    }
    return $s['status'] === 'draft' ? 'draft' : ($s['data_json'] === null ? 'purged' : 'submitted');
};

/** Delete the files and empty the row; the row stays "submitted" so the link remains locked. */
$erase = function (string $tokenId) use ($dir): void {
    foreach (glob($dir($tokenId) . '/*') ?: [] as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
    @rmdir($dir($tokenId));
    ApiDb::run('INSERT IGNORE INTO submissions (token_id, ip) VALUES (?, ?)', [$tokenId, 'admin']);
    ApiDb::run("UPDATE submissions SET data_json = NULL, files_json = NULL, status = 'submitted', submitted_at = COALESCE(submitted_at, NOW()) WHERE token_id = ?", [$tokenId]);
};

switch ($action) {
    case 'status':
        $out = [];
        foreach (array_slice(array_filter(explode(',', $ids), $validId), 0, 100) as $tokenId) {
            $s = Submission::find($tokenId);
            $out[$tokenId] = ['state' => $state($s), 'submitted_at' => $s['submitted_at'] ?? null, 'files' => $s ? count($s['files']) : 0];
        }
        json_out(['ok' => true, 'links' => $out]);

    case 'fetch':
        $s = $validId($id) ? Submission::find($id) : null;
        if ($state($s) !== 'submitted') {
            json_out(['ok' => false, 'error' => 'Nothing to fetch for this link.', 'state' => $state($s)], 409);
        }
        json_out(['ok' => true, 'submitted_at' => $s['submitted_at'], 'data' => $s['data'], 'data_sha256' => hash('sha256', (string) $s['data_json']),
                  'files' => array_map(fn ($f) => array_intersect_key($f, array_flip(['id', 'kind', 'name', 'size', 'mime', 'sha256'])), $s['files'])]);

    case 'file':
        $s = $validId($id) ? Submission::find($id) : null;
        $found = null;
        foreach ($s['files'] ?? [] as $f) {
            if ($state($s) === 'submitted' && hash_equals((string) $f['id'], $file)) {
                $found = $f;
            }
        }
        $path = $found ? $dir($id) . '/' . basename((string) $found['stored']) : '';
        if (!$found || !is_file($path)) {
            json_out(['ok' => false, 'error' => 'File not found.'], 404);
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . filesize($path));
        header('X-WF-SHA256: ' . $found['sha256']);
        readfile($path);
        exit;

    case 'purge':
        $s = $validId($id) ? Submission::find($id) : null;
        if ($state($s) === 'purged') {
            json_out(['ok' => true, 'already' => true]);
        }
        if ($state($s) !== 'submitted') {
            json_out(['ok' => false, 'error' => 'Nothing to purge for this link.', 'state' => $state($s)], 409);
        }
        $proof = json_decode($hashes, true);
        $proof = is_array($proof) ? $proof : [];
        $problems = [];
        if (!hash_equals(hash('sha256', (string) $s['data_json']), (string) ($proof['data'] ?? ''))) {
            $problems[] = 'data';
        }
        foreach ($s['files'] as $f) {
            $path = $dir($id) . '/' . basename((string) $f['stored']);
            $claimed = (string) ($proof['files'][$f['id']] ?? '');
            // The admin's copy must equal what the client uploaded, and the file here must still be that file.
            if (!hash_equals((string) $f['sha256'], $claimed) || !is_file($path) || !hash_equals((string) $f['sha256'], (string) hash_file('sha256', $path))) {
                $problems[] = $f['id'];
            }
        }
        if ($problems) { // an incomplete sync: everything stays here
            json_out(['ok' => false, 'error' => 'Hashes do not match — nothing was deleted.', 'mismatch' => $problems], 409);
        }
        $erase($id);
        json_out(['ok' => true, 'deleted_files' => count($s['files'])]);

    case 'discard':
        if (!$validId($id)) {
            json_out(['ok' => false, 'error' => 'Bad link id.'], 422);
        }
        $erase($id);
        json_out(['ok' => true]);

    case 'events':
        $rows = ApiDb::run('SELECT id, code, event, target, page, created_at FROM demo_events ORDER BY id LIMIT 5000')->fetchAll();
        json_out(['ok' => true, 'events' => $rows, 'upto' => $rows ? (int) end($rows)['id'] : 0, 'now' => date('Y-m-d H:i:s')]);

    case 'events_purge':
        $upto = ctype_digit($file) ? (int) $file : 0;
        $deleted = $upto > 0 ? ApiDb::run('DELETE FROM demo_events WHERE id <= ?', [$upto])->rowCount() : 0;
        json_out(['ok' => true, 'deleted' => $deleted]);

    default:
        json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
}
