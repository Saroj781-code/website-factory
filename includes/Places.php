<?php
declare(strict_types=1);

/**
 * "Find businesses": Google Places Text Search (New) from inside the panel (Phase 6A-5).
 *
 *   key      GOOGLE_PLACES_KEY in config.php. It only ever leaves this computer in the header of a
 *            request to places.googleapis.com; it is never printed, logged or put into an error text.
 *   fields   exactly FIELDS below — no reviews, no photos.
 *   limits   searches per day and API calls per month (Settings). A page of 20 results is one call.
 *   cache    the same search within 24 hours is answered from places_searches (0 calls); after
 *            24 hours the stored results are emptied (the row stays as a log line).
 *   expiry   see ProspectGoogle: what came from Google is marked with the day it came.
 */
final class Places
{
    public const PAGE = 20;
    public const SIZES = [20, 40, 60];
    public const CACHE_HOURS = 24;
    public const MAX_RADIUS_KM = 50;
    /** Requested for every place. Phone, website and rating make a call an "Enterprise" one. */
    private const FIELDS = ['id', 'displayName', 'formattedAddress', 'addressComponents', 'location', 'types', 'businessStatus', 'googleMapsUri',
        'nationalPhoneNumber', 'internationalPhoneNumber', 'websiteUri', 'rating', 'userRatingCount'];
    private const SEARCH_URL = 'https://places.googleapis.com/v1/places:searchText';
    private const DETAILS_URL = 'https://places.googleapis.com/v1/places/';
    /** The columns of a stored result, in the order ProspectImport::analyze() reads them. */
    public const MAP = ['name', 'category', 'phone', 'address', 'city', 'state', 'country', 'pincode', 'lat', 'lng', 'rating', 'review_count', 'website', 'maps_url', 'place_id', 'closed'];

    public static function ready(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { // the tables and columns of migration 015 — plain SELECTs, not SHOW COLUMNS
                DB::all('SELECT id FROM places_searches LIMIT 0');
                DB::all('SELECT month FROM places_usage LIMIT 0');
                DB::all('SELECT google_fetched_at, own_fields, website_status, website_checked_at FROM prospects LIMIT 0');
                $ready = true;
            } catch (PDOException $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    public static function configured(): bool
    {
        return defined('GOOGLE_PLACES_KEY') && is_string(GOOGLE_PLACES_KEY) && strlen(trim(GOOGLE_PLACES_KEY)) >= 20;
    }

    /** @return array{daily: int, monthly: int} */
    public static function limits(): array
    {
        $s = AppSettings::get('places', []);
        return ['daily' => max(0, min(100, (int) ($s['daily'] ?? 5))), 'monthly' => max(0, min(100000, (int) ($s['monthly'] ?? 300)))];
    }

    public static function callsThisMonth(): int
    {
        return (int) DB::value('SELECT calls FROM places_usage WHERE month = ?', [date('Y-m')]);
    }

    /** Searches that went to Google today (answers from the cache do not count). */
    public static function searchesToday(): int
    {
        return (int) DB::value('SELECT COUNT(*) FROM places_searches WHERE calls > 0 AND created_at >= ?', [date('Y-m-d 00:00:00')]);
    }

    /** API calls a search for this many results needs at most. */
    public static function callsFor(int $max): int
    {
        return (int) ceil(self::size($max) / self::PAGE);
    }

    public static function size(int $max): int
    {
        return in_array($max, self::SIZES, true) ? $max : self::PAGE;
    }

    /**
     * A search form → what is searched for. Problems are returned in words.
     * @return array{0: array, 1: string[]} [params, problems]
     */
    public static function params(array $in): array
    {
        $text = fn (string $k, int $max) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in[$k] ?? '')))), 0, $max);
        $country = isset(ProspectImport::COUNTRIES[$in['country'] ?? '']) ? (string) $in['country'] : 'IN';
        $p = ['category' => $text('category', 60), 'city' => $text('city', 80), 'state' => $text('state', 80), 'country' => $country,
              'near' => '', 'radius' => 0, 'max' => self::size((int) ($in['max'] ?? self::PAGE))];
        $problems = [];
        if ($p['category'] === '') {
            $problems[] = 'Say what kind of business to look for.';
        }
        $near = trim((string) ($in['near'] ?? ''));
        if ($near !== '') {
            if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $near, $m) && abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180) {
                $p['near'] = number_format((float) $m[1], 5, '.', '') . ',' . number_format((float) $m[2], 5, '.', '');
                $p['radius'] = max(1, min(self::MAX_RADIUS_KM, (int) ($in['radius'] ?? 5) ?: 5));
            } else {
                $problems[] = '“Near”: paste latitude,longitude as Google Maps shows them, e.g. 19.3150,84.7941.';
            }
        }
        if ($p['city'] === '' && $p['near'] === '') {
            $problems[] = 'Give a city, or a point to search near.';
        }
        return [$p, $problems];
    }

    /** "gym in Brahmapur, Odisha, India" */
    public static function queryText(array $p): string
    {
        $place = implode(', ', array_filter([$p['city'], $p['state'], ProspectImport::COUNTRIES[$p['country']] ?? '']));
        return $p['city'] !== '' ? $p['category'] . ' in ' . $place : $p['category'];
    }

    public static function label(array $p): string
    {
        return mb_substr(self::queryText($p) . ($p['near'] !== '' ? " (within {$p['radius']} km of {$p['near']})" : ''), 0, 150);
    }

    public static function hash(array $p): string
    {
        return hash('sha256', mb_strtolower(json_encode([$p['category'], $p['city'], $p['state'], $p['country'], $p['near'], $p['radius'], $p['max']], JSON_UNESCAPED_UNICODE)));
    }

    /** The stored answer of the same search when it is younger than 24 hours. */
    public static function cached(array $p): ?array
    {
        return DB::one(
            'SELECT * FROM places_searches WHERE query_hash = ? AND results_json IS NOT NULL AND created_at > ? ORDER BY id DESC LIMIT 1',
            [self::hash($p), date('Y-m-d H:i:s', time() - self::CACHE_HOURS * 3600)]
        );
    }

    /** A stored search whose results are still there (younger than 24 hours). */
    public static function find(int $id): ?array
    {
        self::purge();
        return DB::one('SELECT * FROM places_searches WHERE id = ? AND results_json IS NOT NULL', [$id]);
    }

    /** Results older than 24 hours are emptied. Runs whenever the page is opened. */
    public static function purge(): int
    {
        return DB::run('UPDATE places_searches SET results_json = NULL WHERE results_json IS NOT NULL AND created_at <= ?', [date('Y-m-d H:i:s', time() - self::CACHE_HOURS * 3600)])->rowCount();
    }

    /**
     * '' when a new search may go to Google now, otherwise why not.
     * @param int $calls how many calls it would take
     */
    public static function blocked(int $calls): string
    {
        $limits = self::limits();
        return match (true) {
            !self::configured() => 'GOOGLE_PLACES_KEY is not set in config.php.',
            self::searchesToday() >= $limits['daily'] => "Today’s limit of {$limits['daily']} searches is reached. Tomorrow again, or raise it in Settings.",
            self::callsThisMonth() + $calls > $limits['monthly'] => 'This search needs ' . $calls . ' call(s); only ' . max(0, $limits['monthly'] - self::callsThisMonth()) . " of this month’s {$limits['monthly']} are left.",
            default => '',
        };
    }

    /**
     * Ask Google. Every page is one call and is counted before it is sent.
     * @return array the new places_searches row
     */
    public static function search(array $p): array
    {
        if (($why = self::blocked(self::callsFor($p['max']))) !== '') {
            throw new RuntimeException($why);
        }
        $body = ['textQuery' => self::queryText($p), 'pageSize' => self::PAGE, 'languageCode' => 'en', 'regionCode' => $p['country']];
        if ($p['near'] !== '') {
            [$lat, $lng] = array_map('floatval', explode(',', $p['near']));
            $body['locationBias'] = ['circle' => ['center' => ['latitude' => $lat, 'longitude' => $lng], 'radius' => (float) ($p['radius'] * 1000)]];
        }
        $mask = implode(',', array_map(fn ($f) => 'places.' . $f, self::FIELDS)) . ',nextPageToken';
        $rows = [];
        $calls = 0;
        $error = '';
        $token = '';
        do {
            if (self::callsThisMonth() >= self::limits()['monthly']) {
                $error = 'Stopped: this month’s call limit is reached.';
                break;
            }
            self::count();
            $calls++;
            try {
                $res = self::request('POST', self::SEARCH_URL, $mask, $body + ($token !== '' ? ['pageToken' => $token] : []));
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
                break;
            }
            foreach ((array) ($res['places'] ?? []) as $place) {
                if (is_array($place) && ($row = self::row($place, $p)) !== null) {
                    $rows[$row[14]] = $row; // by place id: a place never twice
                }
            }
            $token = is_string($res['nextPageToken'] ?? null) ? $res['nextPageToken'] : '';
        } while ($token !== '' && count($rows) < $p['max'] && $calls < self::callsFor($p['max']));

        if (!$rows && $error !== '') {
            // Nothing came back: keep a log line (the call was made) without results, and say why.
            DB::insert('places_searches', ['query_hash' => self::hash($p), 'params_json' => json_encode($p, JSON_UNESCAPED_UNICODE), 'results_json' => null, 'result_count' => 0, 'calls' => $calls]);
            throw new RuntimeException($error);
        }
        $rows = array_slice(array_values($rows), 0, $p['max']);
        $id = DB::insert('places_searches', [
            'query_hash' => self::hash($p), 'params_json' => json_encode($p + ['note' => $error], JSON_UNESCAPED_UNICODE),
            'results_json' => json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'result_count' => count($rows), 'calls' => $calls,
        ]);
        return DB::one('SELECT * FROM places_searches WHERE id = ?', [$id]);
    }

    /** The current data of one place (the "Refresh" of a prospect): one call. @return array a MAP row */
    public static function details(string $placeId, array $p): array
    {
        if (!preg_match('/^[A-Za-z0-9_\-]{5,120}$/', $placeId)) {
            throw new RuntimeException('This prospect has no Google place id.');
        }
        if (!self::configured()) {
            throw new RuntimeException('GOOGLE_PLACES_KEY is not set in config.php.');
        }
        if (self::callsThisMonth() >= self::limits()['monthly']) {
            throw new RuntimeException('This month’s call limit is reached.');
        }
        self::count();
        $row = self::row(self::request('GET', self::DETAILS_URL . rawurlencode($placeId), implode(',', self::FIELDS), null), $p);
        if ($row === null) {
            throw new RuntimeException('Google returned nothing for this place.');
        }
        return $row;
    }

    /** @return array<int, array> the stored rows of a search */
    public static function rows(array $search): array
    {
        $rows = json_decode((string) $search['results_json'], true);
        return array_values(array_filter(is_array($rows) ? $rows : [], fn ($r) => is_array($r) && count($r) === count(self::MAP)));
    }

    public static function paramsOf(array $search): array
    {
        $p = json_decode((string) $search['params_json'], true);
        return (is_array($p) ? $p : []) + ['category' => '', 'city' => '', 'state' => '', 'country' => 'IN', 'near' => '', 'radius' => 0, 'max' => self::PAGE, 'note' => ''];
    }

    /**
     * One place of Google's answer → the cells of a prospect, in MAP order. Only these are ever stored.
     * The category is what was searched for ("gym"), so the category rules pick the blueprint.
     */
    public static function row(array $place, array $p): ?array
    {
        $id = is_string($place['id'] ?? null) ? $place['id'] : '';
        $name = is_string($place['displayName']['text'] ?? null) ? trim($place['displayName']['text']) : '';
        if ($id === '' || $name === '') {
            return null;
        }
        $part = ['city' => '', 'state' => '', 'country' => '', 'pincode' => ''];
        $fallbackCity = '';
        foreach ((array) ($place['addressComponents'] ?? []) as $c) {
            $types = (array) ($c['types'] ?? []);
            $long = (string) ($c['longText'] ?? '');
            if (in_array('locality', $types, true)) {
                $part['city'] = $long;
            } elseif (in_array('administrative_area_level_3', $types, true) || in_array('postal_town', $types, true)) {
                $fallbackCity = $fallbackCity ?: $long;
            } elseif (in_array('administrative_area_level_1', $types, true)) {
                $part['state'] = $long;
            } elseif (in_array('country', $types, true)) {
                $part['country'] = strtoupper((string) ($c['shortText'] ?? ''));
            } elseif (in_array('postal_code', $types, true)) {
                $part['pincode'] = $long;
            }
        }
        $num = fn (mixed $v) => is_int($v) || is_float($v) ? (string) $v : '';
        return [
            $name, $p['category'],
            (string) ($place['nationalPhoneNumber'] ?? $place['internationalPhoneNumber'] ?? ''),
            (string) ($place['formattedAddress'] ?? ''),
            $part['city'] ?: ($fallbackCity ?: (string) $p['city']), $part['state'] ?: (string) $p['state'],
            preg_match('/^[A-Z]{2}$/', $part['country']) ? $part['country'] : (string) $p['country'], $part['pincode'],
            $num($place['location']['latitude'] ?? null), $num($place['location']['longitude'] ?? null),
            $num($place['rating'] ?? null), $num($place['userRatingCount'] ?? null),
            (string) ($place['websiteUri'] ?? ''), (string) ($place['googleMapsUri'] ?? ''), $id,
            ($place['businessStatus'] ?? '') === 'CLOSED_PERMANENTLY' ? '1' : '0',
        ];
    }

    private static function count(): void
    {
        DB::run('INSERT INTO places_usage (month, calls) VALUES (?, 1) ON DUPLICATE KEY UPDATE calls = calls + 1', [date('Y-m')]);
    }

    /** One HTTPS request to Google. An error never carries the key or the request. */
    private static function request(string $method, string $url, string $mask, ?array $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Goog-Api-Key: ' . trim((string) GOOGLE_PLACES_KEY), 'X-Goog-FieldMask: ' . $mask],
        ] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)] : []));
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $failed = $raw === false;
        curl_close($ch);
        if ($failed) {
            throw new RuntimeException('Google could not be reached (no connection or a timeout).');
        }
        $json = json_decode((string) $raw, true);
        if ($status !== 200 || !is_array($json)) {
            $why = is_array($json) && is_string($json['error']['status'] ?? null) ? $json['error']['status'] : 'HTTP ' . $status;
            $hint = match ($why) {
                'PERMISSION_DENIED' => ' — is “Places API (New)” switched on for this key, and billing set up?',
                'INVALID_ARGUMENT' => ' — Google did not accept the search.',
                'RESOURCE_EXHAUSTED' => ' — the quota of the Google project is used up.',
                default => '',
            };
            throw new RuntimeException('Google answered with an error: ' . preg_replace('/[^A-Za-z0-9_ ]/', '', $why) . $hint);
        }
        return $json;
    }
}
