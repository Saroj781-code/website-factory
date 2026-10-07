<?php
declare(strict_types=1);

use Engine\BusinessHours;
use Engine\MediaProcessor;
use Engine\PhoneRules;
use Engine\Region;
use Engine\UrlRules;

/**
 * Onboarding, the admin half (Phase 7B-2): pull what a client sent from the api app ("Sync"),
 * show it next to the site's current Business info ("review") and put the chosen parts into
 * the site ("Apply").
 *
 * Sync copies the data and every file to this computer, checks each file's SHA-256 against what
 * the api app recorded when the client uploaded it, and only then asks the api app to delete its
 * copy — sending the hashes along; the api app checks them again and refuses when one is off.
 * An incomplete sync leaves everything on the server.
 *
 * The client's original files: uploads/_onboarding/<link id>/ (never served; in the backup).
 */
final class OnboardingSync
{
    private const TIMEOUT = 60;

    // ------------------------------------------------------------------ talking to the api app

    /**
     * @return array{0: int, 1: string, 2: array<string, string>} [status, body, headers]
     */
    private static function call(string $action, array $fields = [], ?string $saveTo = null, int $timeout = self::TIMEOUT): array
    {
        if (($why = Onboarding::problem()) !== '') {
            throw new RuntimeException($why);
        }
        $fields += ['id' => '', 'ids' => '', 'file' => '', 'hashes' => ''];
        $time = time();
        $fields['action'] = $action;
        $fields['time'] = (string) $time;
        $fields['sign'] = hash_hmac('sha256', implode('|', ['sync', $time, $action, $fields['id'], $fields['ids'], $fields['file'], hash('sha256', $fields['hashes'])]), (string) ONBOARDING_SECRET);

        $headers = [];
        $ch = curl_init(rtrim((string) ONBOARDING_URL, '/') . '/sync.php');
        $out = $saveTo !== null ? fopen($saveTo, 'wb') : null;
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields), CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ] + ($out ? [CURLOPT_FILE => $out] : [CURLOPT_RETURNTRANSFER => true]));
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($out) {
            fclose($out);
        }
        if ($body === false) {
            throw new RuntimeException('The api app could not be reached (' . $error . '). Check ONBOARDING_URL and your internet connection.');
        }
        return [$status, is_string($body) ? $body : '', $headers];
    }

    /** A signed request to api/sync.php for other parts of the admin (demo views). */
    public static function api(string $action, array $fields = [], int $timeout = self::TIMEOUT): array
    {
        return self::json($action, $fields, $timeout);
    }

    private static function json(string $action, array $fields = [], int $timeout = self::TIMEOUT): array
    {
        [$status, $body] = self::call($action, $fields, null, $timeout);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException("The api app answered with something unexpected (HTTP {$status}). Is ONBOARDING_URL the address of the api folder?");
        }
        if ($status === 403) {
            throw new RuntimeException('The api app refused the request: ONBOARDING_SECRET here and “secret” in api/config.php must be the same (and both clocks right).');
        }
        return $data + ['http' => $status];
    }

    // ------------------------------------------------------------------ status

    /**
     * Ask the api app which of the site's open links were filled in; "sent" rows become "submitted".
     * @return int links newly found as filled in
     */
    public static function refresh(array $site): int
    {
        $open = array_filter(Onboarding::forSite($site), fn ($l) => $l['status'] === 'sent');
        if (!$open) {
            return 0;
        }
        $res = self::json('status', ['ids' => implode(',', array_column($open, 'token_id'))]);
        $found = 0;
        foreach ($open as $l) {
            $info = $res['links'][$l['token_id']] ?? null;
            if ($info && in_array($info['state'], ['submitted', 'purged'], true)) {
                DB::update('onboarding_links', ['status' => 'submitted', 'submitted_at' => $info['submitted_at'] ?: date('Y-m-d H:i:s')], ['id' => (int) $l['id']]);
                $found++;
            }
        }
        return $found;
    }

    // ------------------------------------------------------------------ sync

    public static function dir(int $linkId): string
    {
        return APP_ROOT . '/uploads/_onboarding/' . $linkId;
    }

    /**
     * Copy a submitted link's data and files here; delete them on the server when every hash matches.
     * @return array{ok: bool, files: int, failed: string[], purged: bool, note: string}
     */
    public static function sync(array $link): array
    {
        $linkId = (int) $link['id'];
        $res = self::json('fetch', ['id' => (string) $link['token_id']]);
        if (empty($res['ok'])) {
            $state = (string) ($res['state'] ?? '');
            throw new RuntimeException(match ($state) {
                'none', 'draft' => 'The client has not sent this form yet.',
                'purged' => 'This link was already synced and removed from the server.',
                default => 'Sync failed: ' . ($res['error'] ?? 'unknown answer'),
            });
        }
        $dir = self::dir($linkId);
        self::protect();
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the folder for the client’s files.');
        }
        $files = [];
        $failed = [];
        foreach ((array) $res['files'] as $f) {
            $id = preg_replace('/[^a-f0-9]/', '', (string) ($f['id'] ?? ''));
            $ext = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION)));
            $sha = (string) ($f['sha256'] ?? '');
            if ($id === '' || !in_array($ext, ['jpg', 'png', 'webp', 'pdf', 'csv', 'xlsx'], true) || !preg_match('/^[a-f0-9]{64}$/', $sha)) {
                $failed[] = (string) ($f['name'] ?? '?') . ' (unexpected file record)';
                continue;
            }
            $path = "{$dir}/{$id}.{$ext}";
            if (!is_file($path) || hash_file('sha256', $path) !== $sha) { // a file from an earlier, interrupted sync is kept
                [$status] = self::call('file', ['id' => (string) $link['token_id'], 'file' => $id], $path . '.part');
                if ($status !== 200 || !is_file($path . '.part') || hash_file('sha256', $path . '.part') !== $sha) {
                    @unlink($path . '.part');
                    $failed[] = (string) $f['name'] . ($status !== 200 ? " (HTTP {$status})" : ' (hash does not match)');
                    continue;
                }
                rename($path . '.part', $path);
            }
            $files[] = ['id' => $id, 'kind' => (string) $f['kind'], 'name' => mb_substr((string) $f['name'], 0, 120), 'size' => (int) filesize($path), 'sha256' => $sha, 'ext' => $ext];
        }

        $record = ['data' => $res['data'], 'files' => $files, 'purged' => false, 'note' => ''];
        if ($failed) { // incomplete: nothing is deleted on the server, the link stays "Filled in"
            $record['note'] = count($failed) . ' file(s) did not arrive intact; everything is still on the server. Sync again.';
            DB::update('onboarding_links', ['data_json' => json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'status' => 'submitted',
                'submitted_at' => $res['submitted_at'] ?: null], ['id' => $linkId]);
            return ['ok' => false, 'files' => count($files), 'failed' => $failed, 'purged' => false, 'note' => $record['note']];
        }

        // Everything is here and verified: save it, then ask the server to delete its copy (it checks the hashes again).
        DB::update('onboarding_links', ['data_json' => json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'status' => 'synced',
            'submitted_at' => $res['submitted_at'] ?: null, 'synced_at' => date('Y-m-d H:i:s')], ['id' => $linkId]);
        $proof = ['data' => (string) ($res['data_sha256'] ?? ''), 'files' => array_column($files, 'sha256', 'id')];
        try {
            $purge = self::json('purge', ['id' => (string) $link['token_id'], 'hashes' => (string) json_encode($proof)]);
            $record['purged'] = !empty($purge['ok']);
            $record['note'] = $record['purged'] ? 'Removed from the server after all hashes matched.'
                : 'Synced, but the server kept its copy: ' . ($purge['error'] ?? 'unknown reason') . ' Use “Sync” again to retry the removal.';
        } catch (RuntimeException $e) {
            $record['note'] = 'Synced, but the server could not be asked to delete its copy (' . $e->getMessage() . '). Use “Sync” again to retry.';
        }
        DB::update('onboarding_links', ['data_json' => json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => $linkId]);
        return ['ok' => true, 'files' => count($files), 'failed' => [], 'purged' => $record['purged'], 'note' => $record['note']];
    }

    /** For a synced link whose server copy is still there: ask again, with the hashes of the local files as they are now. */
    public static function retryPurge(array $link): array
    {
        $record = self::record($link);
        $files = [];
        foreach ($record['files'] as $f) {
            $path = self::path((int) $link['id'], $f);
            $files[$f['id']] = is_file($path) ? (string) hash_file('sha256', $path) : '';
        }
        $fetch = self::json('fetch', ['id' => (string) $link['token_id']]);
        if (($fetch['state'] ?? '') === 'purged') {
            $record['purged'] = true;
            $record['note'] = 'Removed from the server.';
        } elseif (!empty($fetch['ok'])) {
            $purge = self::json('purge', ['id' => (string) $link['token_id'], 'hashes' => (string) json_encode(['data' => (string) $fetch['data_sha256'], 'files' => $files])]);
            $record['purged'] = !empty($purge['ok']);
            $record['note'] = $record['purged'] ? 'Removed from the server after all hashes matched.' : 'The server kept its copy: ' . ($purge['error'] ?? 'unknown reason');
        }
        DB::update('onboarding_links', ['data_json' => json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => (int) $link['id']]);
        return $record;
    }

    /** A cancelled link: whatever the client typed or uploaded is deleted on the server (best effort). */
    public static function discard(array $link): bool
    {
        try {
            return !empty(self::json('discard', ['id' => (string) $link['token_id']])['ok']);
        } catch (RuntimeException $e) {
            return false;
        }
    }

    /** @return array{data: array, files: array, purged: bool, note: string} */
    public static function record(array $link): array
    {
        $r = json_decode((string) ($link['data_json'] ?? ''), true);
        return (is_array($r) ? $r : []) + ['data' => [], 'files' => [], 'purged' => false, 'note' => ''];
    }

    public static function path(int $linkId, array $file): string
    {
        return self::dir($linkId) . '/' . preg_replace('/[^a-f0-9]/', '', (string) $file['id']) . '.' . preg_replace('/[^a-z0-9]/', '', (string) $file['ext']);
    }

    /** The folder with clients' original files is never served by the web server. */
    private static function protect(): void
    {
        $base = APP_ROOT . '/uploads/_onboarding';
        if (!is_dir($base)) {
            mkdir($base, 0775, true);
        }
        if (!is_file($base . '/.htaccess')) {
            file_put_contents($base . '/.htaccess', "# Clients' original files from onboarding links: only through admin/onboarding.php.\nRequire all denied\n");
        }
    }

    // ------------------------------------------------------------------ review

    private const SOCIAL = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'youtube' => 'YouTube', 'google' => 'Google review link'];
    private const TEXT = ['name' => 'Business name', 'tagline' => 'Tagline', 'email' => 'E-mail', 'address' => 'Address', 'city' => 'City', 'pincode' => 'PIN / postal code'];

    /**
     * What the client sent, next to what the site has now.
     * @return array{rows: array<int, array{key: string, label: string, current: string, sent: string, ok: bool, note: string}>, notes: array<string, string>}
     *         rows can be applied (ok) or not (note says why); notes are answers that have no field in Business info
     */
    public static function review(array $site, array $link): array
    {
        Region::set($region = Region::of($site));
        $data = self::record($link)['data'];
        $info = SiteRepository::info((int) $site['id']);
        $get = fn (string $k) => trim((string) ($data[$k] ?? ''));
        $rows = [];
        $row = function (string $key, string $label, string $current, string $sent, string $problem = '') use (&$rows) {
            if ($sent !== '') {
                $rows[] = ['key' => $key, 'label' => $label, 'current' => $current, 'sent' => $sent, 'ok' => $problem === '', 'note' => $problem !== '' ? $problem : ($current === $sent ? 'same as now' : '')];
            }
        };

        foreach (self::TEXT as $key => $label) {
            $current = $key === 'name' ? (string) $site['name'] : (string) ($info[$key] ?? '');
            $problem = match (true) {
                $key === 'email' && $get($key) !== '' && !filter_var($get($key), FILTER_VALIDATE_EMAIL) => 'not a valid e-mail address',
                $key === 'pincode' && $get($key) !== '' && !$region->postalValid($get($key)) => 'not a valid postal code for ' . $region->label,
                default => '',
            };
            $row($key, $label, $current, $get($key), $problem);
        }

        $currentPhones = implode(', ', array_filter(array_map(fn ($p) => is_array($p) ? (string) ($p['number'] ?? '') : (string) $p, $info['phones_json'])));
        $phones = array_values(array_filter([$get('phone'), $get('phone2')]));
        $bad = array_filter($phones, fn ($p) => !PhoneRules::isValid($p));
        $row('phones', 'Phone number(s)', $currentPhones, implode(', ', $phones), $bad ? 'not a valid ' . $region->label . ' number: ' . implode(', ', $bad) : '');
        $row('whatsapp', 'WhatsApp', (string) ($info['whatsapp'] ?? ''), $get('whatsapp'), $get('whatsapp') !== '' && PhoneRules::kind($get('whatsapp')) === null ? 'not a valid ' . $region->label . ' number' : '');

        $hours = self::hours($data['hours'] ?? null);
        if ($hours['week']) {
            $now = BusinessHours::normalize($info['hours_json']);
            $text = fn (array $week) => implode(' · ', array_map(fn ($day, $h) => substr(BusinessHours::DAYS[$day], 0, 3) . ' ' . (BusinessHours::label($h) ?: '—'), array_keys($week), $week));
            $row('hours', 'Opening hours', $info['hours_json'] ? $text($now) : '', $text(BusinessHours::normalize($hours['week'])), $hours['problem']);
        }

        $social = [];
        foreach ($info['social_json'] as $k => $s) {
            is_array($s) ? $social[(string) ($s['network'] ?? '')] = (string) ($s['url'] ?? '') : $social[(string) $k] = (string) $s;
        }
        foreach (self::SOCIAL as $network => $label) {
            $row('social_' . $network, $label, $social[$network] ?? '', $get($network), $get($network) !== '' && !UrlRules::isHttpUrl($get($network)) ? 'not a full http(s) link' : '');
        }

        $row('directions', 'Directions link (Google Maps)', (string) (SiteRepository::settings($site)['directions_url'] ?? ''), $get('map_link'),
            $get('map_link') !== '' && UrlRules::directionsLink($get('map_link')) === '' ? 'not a Google Maps share link (maps.app.goo.gl/… or google.com/maps/…)' : '');

        $notes = [];
        foreach (['website' => 'Current website', 'hours_note' => 'About timings'] as $key => $label) {
            if ($get($key) !== '') {
                $notes[$label] = $get($key);
            }
        }
        $known = array_merge(array_keys(self::TEXT), array_keys(self::SOCIAL), ['phone', 'phone2', 'whatsapp', 'hours', 'map_link', 'website', 'hours_note']);
        foreach ($data as $key => $value) {
            if (!in_array($key, $known, true) && is_string($value) && trim($value) !== '') {
                $notes[ucfirst(str_replace('_', ' ', (string) $key))] = trim($value);
            }
        }
        return ['rows' => $rows, 'notes' => $notes];
    }

    /**
     * The form's hours ({closed, open, close} per day) as Business info hours ({closed, slots}).
     * @return array{week: array, problem: string} week [] when the client gave no hours at all
     */
    private static function hours(mixed $sent): array
    {
        $week = [];
        $problem = '';
        $any = false;
        foreach (array_keys(BusinessHours::DAYS) as $day) {
            $d = is_array($sent[$day] ?? null) ? $sent[$day] : [];
            $closed = !empty($d['closed']);
            $open = (string) ($d['open'] ?? '');
            $close = (string) ($d['close'] ?? '');
            $slots = [];
            if (!$closed && $open !== '' && $close !== '') {
                if (BusinessHours::slotsProblem([[$open, $close]]) === '') { // closing before opening = past midnight
                    $slots[] = [$open, $close];
                } else {
                    $problem = BusinessHours::DAYS[$day] . ': opening and closing time are the same';
                }
            }
            $any = $any || $closed || $slots;
            $week[$day] = ['closed' => $closed, 'slots' => $slots];
        }
        return ['week' => $any ? $week : [], 'problem' => $problem];
    }

    // ------------------------------------------------------------------ apply

    /**
     * Put the chosen answers and files into the site.
     * @param string[] $keys    keys of review() rows (only applicable ones are used)
     * @param string[] $fileIds logo / photo files to add to the Media library
     * @return array{fields: int, photos: int, logo: bool, skipped: string[]}
     */
    public static function apply(array $site, array $link, array $keys, array $fileIds): array
    {
        $siteId = (int) $site['id'];
        Region::set(Region::of($site));
        $record = self::record($link);
        $data = $record['data'];
        $review = self::review($site, $link);
        $chosen = [];
        foreach ($review['rows'] as $r) {
            if ($r['ok'] && in_array($r['key'], $keys, true)) {
                $chosen[$r['key']] = true;
            }
        }
        $stored = SiteRepository::info($siteId);
        $get = fn (string $k) => trim((string) ($data[$k] ?? ''));

        // Files first (they can fail one by one without touching the texts).
        $result = ['fields' => 0, 'photos' => 0, 'logo' => false, 'skipped' => []];
        $processor = new MediaProcessor(APP_ROOT);
        $logoRef = '';
        foreach ($record['files'] as $f) {
            if (!in_array($f['id'], $fileIds, true) || !in_array($f['kind'], ['logo', 'photo'], true)) {
                continue;
            }
            $path = self::path((int) $link['id'], $f);
            try {
                if (!is_file($path) || hash_file('sha256', $path) !== $f['sha256']) {
                    throw new RuntimeException('the downloaded file is missing or changed');
                }
                $existing = MediaRepository::findByHash($siteId, MediaProcessor::hash($path));
                $mediaId = $existing ? (int) $existing['id'] : MediaRepository::create($siteId, $processor->process($path, $f['name'], $siteId), $f['name'], 'From client');
                if ($f['kind'] === 'logo') {
                    $logoRef = 'media:' . $mediaId;
                    $result['logo'] = true;
                } else {
                    $result['photos']++;
                }
            } catch (Throwable $e) {
                $result['skipped'][] = $f['name'] . ': ' . $e->getMessage();
            }
        }

        $phones = $stored['phones_json'];
        if (isset($chosen['phones'])) {
            $phones = array_map(fn ($n) => ['label' => '', 'number' => $n], array_values(array_filter([$get('phone'), $get('phone2')])));
        }
        $social = [];
        foreach ($stored['social_json'] as $k => $s) {
            is_array($s) ? $social[(string) ($s['network'] ?? '')] = (string) ($s['url'] ?? '') : $social[(string) $k] = (string) $s;
        }
        foreach (array_keys(self::SOCIAL) as $network) {
            if (isset($chosen['social_' . $network])) {
                $social[$network] = $get($network);
            }
        }
        $text = fn (string $k) => isset($chosen[$k]) ? $get($k) : (string) ($stored[$k] ?? '');
        $info = [
            'tagline' => $text('tagline'), 'logo' => $logoRef !== '' ? $logoRef : (string) ($stored['logo'] ?? ''),
            'logo_dark' => (string) ($stored['logo_dark'] ?? ''), 'favicon' => (string) ($stored['favicon'] ?? ''),
            'phones' => $phones, 'whatsapp' => $text('whatsapp'), 'email' => $text('email'),
            'address' => $text('address'), 'city' => $text('city'), 'pincode' => $text('pincode'),
            'map_url' => (string) ($stored['map_url'] ?? ''), 'lat' => (string) ($stored['lat'] ?? ''), 'lng' => (string) ($stored['lng'] ?? ''),
            'hours' => isset($chosen['hours']) ? self::hours($data['hours'] ?? null)['week'] : $stored['hours_json'],
            'holiday' => $stored['holiday_json'] ?: ['on' => false, 'message' => '', 'until' => ''],
            'social' => array_values(array_map(fn ($network, $url) => ['network' => $network, 'url' => $url], array_keys(array_filter($social)), array_filter($social))),
            'branches' => $stored['branches_json'],
        ];
        DB::transaction(function () use ($siteId, $info, $chosen, $get, $link) {
            if (isset($chosen['name']) && $get('name') !== '') {
                SiteRepository::rename($siteId, mb_substr($get('name'), 0, 150));
            }
            SiteRepository::saveInfo($siteId, $info);
            if (isset($chosen['directions'])) {
                $settings = SiteRepository::settings(SiteRepository::find($siteId));
                $settings['directions_url'] = UrlRules::directionsLink($get('map_link'));
                SiteRepository::saveSettings($siteId, $settings);
            }
            DB::update('onboarding_links', ['status' => 'applied', 'applied_at' => date('Y-m-d H:i:s')], ['id' => (int) $link['id']]);
        });
        $result['fields'] = count($chosen);

        // Favicons follow the logo, as on the Business info page.
        if ($logoRef !== '' && ($stored['favicon'] ?? '') === '' && ($media = MediaRepository::findForSite($siteId, (int) UrlRules::mediaId($logoRef))) && ($media['kind'] ?? 'image') === 'image') {
            try {
                $processor->favicons($media['path'], $siteId);
            } catch (RuntimeException $e) {
                $result['skipped'][] = 'Favicon: ' . $e->getMessage();
            }
        }
        return $result;
    }

    /**
     * Hand a price-list sheet (xlsx / csv) to the items import: its "map columns" step opens with the file read.
     * @return string URL of the import's map step
     */
    public static function startImport(array $site, array $link, string $fileId, string $type): string
    {
        foreach (self::record($link)['files'] as $f) {
            if ($f['id'] === $fileId && $f['kind'] === 'menu' && in_array($f['ext'], ['xlsx', 'csv'], true)) {
                $path = self::path((int) $link['id'], $f);
                if (!is_file($path) || hash_file('sha256', $path) !== $f['sha256']) {
                    throw new RuntimeException('The downloaded sheet is missing or was changed on this computer.');
                }
                $parsed = ItemCsv::read($path, $f['name']);
                $dir = APP_ROOT . '/cache/imports';
                if (!is_dir($dir)) {
                    mkdir($dir, 0775, true);
                }
                $token = bin2hex(random_bytes(16));
                file_put_contents("{$dir}/{$token}.json", json_encode([
                    'site' => (int) $site['id'], 'type' => $type, 'file' => mb_substr($f['name'], 0, 150), 'headers' => $parsed['headers'], 'rows' => $parsed['rows'],
                    'map' => ItemCsv::guess($parsed['headers'], $type), 'mode' => 'skip',
                ], JSON_UNESCAPED_UNICODE), LOCK_EX);
                return admin_url('items-import.php', ['site' => (int) $site['id'], 'type' => $type, 'step' => 'map', 'token' => $token]);
            }
        }
        throw new RuntimeException('That file is not a price-list sheet of this link.');
    }
}
