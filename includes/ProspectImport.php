<?php
declare(strict_types=1);

/**
 * Prospects from a CSV / Excel file (ItemCsv reads the file): which column is which field,
 * and what an import would do with every row.
 *
 * The header names of the user's own scraper tool (table ai_scraper.leads: name, category, phone,
 * whatsapp, address, city, rating, reviews_count, website, maps_url, place_id, lat, lng,
 * lead_notes, social_links, extra_phones …) map themselves; "area", "email", "lead_score" and the tool's
 * own columns are left out.
 *   social_links  when the business has no website but a Facebook / Instagram … page, that page is kept as
 *                 its website — which scores as "only a social page", not as "no website"
 *   extra_phones  go into the notes
 */
final class ProspectImport
{
    public const MAX_ROWS = 5000;

    /** field => label, in the order the mapping step shows them */
    public const COLUMNS = [
        'name' => 'Business name', 'category' => 'Category', 'phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'address' => 'Address', 'city' => 'City',
        'state' => 'State', 'country' => 'Country', 'pincode' => 'PIN / postal code', 'lat' => 'Latitude', 'lng' => 'Longitude', 'rating' => 'Rating',
        'review_count' => 'Number of reviews', 'website' => 'Website', 'maps_url' => 'Google Maps link', 'place_id' => 'Google place id',
        'closed' => 'Permanently closed (yes / status)', 'notes' => 'Notes',
        'social' => 'Social links (used as website when there is none)', 'extra_phones' => 'Other phone numbers (into the notes)',
    ];

    /** Countries offered for rows that have none. */
    public const COUNTRIES = ['IN' => 'India', 'SA' => 'Saudi Arabia', 'AE' => 'United Arab Emirates', 'QA' => 'Qatar', 'OM' => 'Oman', 'KW' => 'Kuwait', 'BH' => 'Bahrain'];

    /** Header names (lower case, letters and digits only) people and tools use. */
    private const SYNONYMS = [
        'name' => ['name', 'businessname', 'title', 'business', 'company', 'companyname', 'shopname', 'placename'],
        'category' => ['category', 'categories', 'type', 'businesstype', 'maincategory', 'primarycategory'],
        'phone' => ['phone', 'phonenumber', 'phoneno', 'mobile', 'mobilenumber', 'contact', 'contactnumber', 'telephone', 'tel'],
        'whatsapp' => ['whatsapp', 'whatsappnumber', 'wa'],
        'address' => ['address', 'fulladdress', 'streetaddress', 'formattedaddress'],
        'city' => ['city', 'town'],
        'state' => ['state', 'province'],
        'country' => ['country', 'countrycode'],
        'pincode' => ['pincode', 'pin', 'zip', 'zipcode', 'postalcode', 'postcode'],
        'lat' => ['lat', 'latitude'],
        'lng' => ['lng', 'lon', 'long', 'longitude'],
        'rating' => ['rating', 'stars', 'averagerating', 'googlerating', 'totalscore'],
        'review_count' => ['reviewscount', 'reviewcount', 'reviews', 'totalreviews', 'userratingstotal', 'numberofreviews', 'ratingcount', 'noofreviews'],
        'website' => ['website', 'websiteurl', 'site', 'web', 'domain'],
        'maps_url' => ['mapsurl', 'googlemapsurl', 'mapurl', 'maplink', 'googlemapslink', 'gmapsurl', 'googlemaps', 'mapslink'],
        'place_id' => ['placeid', 'googleplaceid'],
        'closed' => ['closed', 'permanentlyclosed', 'businessstatus'],
        'notes' => ['notes', 'leadnotes', 'remarks', 'comment', 'comments'],
        'social' => ['sociallinks', 'social', 'socialmedia', 'sociallink', 'facebook', 'instagram', 'facebookurl', 'instagramurl'],
        'extra_phones' => ['extraphones', 'otherphones', 'altphone', 'alternatephone', 'phone2', 'secondaryphone'],
    ];

    /** @return string[] column index => field ('' = not imported); each field once */
    public static function guess(array $headers): array
    {
        $map = [];
        $used = [];
        foreach ($headers as $i => $h) {
            $n = ItemCsv::norm((string) $h);
            $field = '';
            foreach (self::SYNONYMS as $key => $words) {
                if (in_array($n, $words, true)) {
                    $field = $key;
                    break;
                }
            }
            $map[$i] = $field !== '' && !isset($used[$field]) ? $field : '';
            $used[$field] = true;
        }
        return $map;
    }

    /**
     * What an import would do, row by row. Nothing is written.
     * @param string $mode what to do with a business that is already a prospect: skip | update
     * @return array<int, array{row: int, action: string, why: string, clean: array, notes: string, existing: ?array}>
     *         action: new | update | skip | dnc (new, but it asked not to be contacted before) | error
     */
    public static function analyze(array $rows, array $map, string $mode, string $defaultCountry = 'IN'): array
    {
        $settings = ProspectRules::settings();
        $defaultCountry = isset(self::COUNTRIES[$defaultCountry]) ? $defaultCountry : 'IN';
        $out = [];
        $seen = []; // the same business twice in one file
        foreach (array_slice($rows, 0, self::MAX_ROWS, true) as $n => $cells) {
            $in = [];
            foreach ($map as $i => $field) {
                if ($field !== '') {
                    $in[$field] = trim((string) ($cells[$i] ?? ''));
                }
            }
            if (trim((string) ($in['country'] ?? '')) === '') {
                $in['country'] = $defaultCountry; // the file has no country (column or cell)
            }
            // No website, but a social page: that page is what the business has on the web.
            if (trim((string) ($in['website'] ?? '')) === '' && ($page = self::socialPage((string) ($in['social'] ?? ''), $settings)) !== '') {
                $in['website'] = $page;
            }
            $notes = trim((string) ($in['notes'] ?? ''));
            if (($others = self::phones((string) ($in['extra_phones'] ?? ''))) !== '') {
                $notes = trim($notes . "\nOther phones: " . $others);
            }
            [$clean, $problems] = ProspectRepository::clean($in);
            $line = ['row' => (int) $n, 'action' => 'new', 'why' => '', 'clean' => $clean, 'notes' => mb_substr($notes, 0, 2000), 'existing' => null];
            if ($problems) {
                $out[] = ['action' => 'error', 'why' => implode(', ', $problems)] + $line;
                continue;
            }
            // The same three checks as against the saved prospects: place id, phone, name + city.
            $keys = array_filter([
                $clean['place_id'] !== null ? 'i:' . $clean['place_id'] : null,
                $clean['phone_key'] !== null ? 'p:' . $clean['country'] . $clean['phone_key'] : null,
                $clean['city'] !== null ? 'n:' . $clean['name_key'] : null,
            ]);
            $twinKey = array_key_first(array_intersect_key($seen, array_flip($keys)));
            if ($twinKey !== null) {
                $same = ['i' => 'place id', 'p' => 'phone', 'n' => 'name + city'][$twinKey[0]];
                $out[] = ['action' => 'skip', 'why' => 'same ' . $same . ' as row ' . $seen[$twinKey] . ' of this file'] + $line;
                continue;
            }
            $seen += array_fill_keys($keys, $line['row']);
            $existing = ProspectRepository::duplicateOf($clean);
            if ($existing) {
                $line['existing'] = ['id' => (int) $existing['id'], 'name' => $existing['name'], 'stage' => $existing['stage']];
                $line['clean'] = ProspectRepository::rate($clean, $existing, $settings);
                $out[] = ['action' => $mode === 'update' ? 'update' : 'skip', 'why' => 'already a prospect (same ' . $existing['match'] . ')'] + $line;
                continue;
            }
            $line['clean'] = ProspectRepository::rate($clean, null, $settings);
            if (ProspectRepository::isSuppressed($clean)) {
                $out[] = ['action' => 'dnc', 'why' => 'asked not to be contacted before — imported as “Do not contact”'] + $line;
                continue;
            }
            $out[] = $line;
        }
        return $out;
    }

    /**
     * The first link of a "social links" cell that is on the list of social / listing sites (Settings).
     * The cell may be JSON ({"facebook": "https://…"} or a list) or links separated by spaces, commas or |.
     */
    public static function socialPage(string $cell, array $settings): string
    {
        $cell = trim($cell);
        if ($cell === '' || $cell === '[]' || $cell === '{}') {
            return '';
        }
        $json = json_decode($cell, true);
        $links = [];
        if (is_array($json)) {
            array_walk_recursive($json, function ($v) use (&$links) { if (is_string($v)) { $links[] = $v; } });
        } else {
            $links = preg_split('/[\s,|;]+/', $cell) ?: [];
        }
        foreach ($links as $link) {
            $link = trim($link);
            $link = $link !== '' && !preg_match('#^https?://#i', $link) ? 'https://' . ltrim($link, '/') : $link;
            if ($link !== '' && filter_var($link, FILTER_VALIDATE_URL) && !preg_match('/[\s<>"\']/', $link) && ProspectRules::websiteKind($link, $settings) === 'social') {
                return mb_substr($link, 0, 500);
            }
        }
        return '';
    }

    /** Phone numbers of an "other phones" cell (JSON list or text), as one line for the notes. */
    public static function phones(string $cell): string
    {
        $cell = trim($cell);
        $json = json_decode($cell, true);
        $parts = [];
        if (is_array($json)) {
            array_walk_recursive($json, function ($v) use (&$parts) { if (is_scalar($v)) { $parts[] = (string) $v; } });
        } else {
            $parts = preg_split('/[,|;\/\n]+/', $cell) ?: [];
        }
        $parts = array_filter(array_map(fn ($p) => trim((string) preg_replace('/[^0-9+\-() ]/', '', $p)), $parts), fn ($p) => strlen((string) preg_replace('/\D/', '', $p)) >= 7);
        return mb_substr(implode(', ', array_slice(array_values(array_unique($parts)), 0, 6)), 0, 200);
    }

    /**
     * @param array $lines result of analyze()
     * @return array{new: int, updated: int, skipped: int, dnc: int, errors: int}
     */
    public static function run(array $lines, string $fileName): array
    {
        $count = ['new' => 0, 'updated' => 0, 'skipped' => 0, 'dnc' => 0, 'errors' => 0];
        DB::transaction(function () use ($lines, $fileName, &$count) {
            foreach ($lines as $l) {
                switch ($l['action']) {
                    case 'new':
                    case 'dnc':
                        $id = ProspectRepository::create($l['clean'], 'csv', $fileName, $l['action'] === 'dnc' ? 'dnc' : 'new');
                        if ($l['notes'] !== '') {
                            ProspectRepository::saveNotes($id, $l['notes'], null);
                        }
                        $count[$l['action'] === 'dnc' ? 'dnc' : 'new']++;
                        break;
                    case 'update':
                        // Only what the file has: an empty cell never wipes a value that is there.
                        $current = ProspectRepository::find($l['existing']['id']);
                        $row = $l['clean'];
                        foreach ($row as $k => $v) {
                            if (($v === null || $v === '') && isset($current[$k]) && $current[$k] !== '') {
                                $row[$k] = $current[$k];
                            }
                        }
                        $row['closed'] = max((int) $row['closed'], 0);
                        $row = ProspectRepository::rate(array_intersect_key($row, array_flip(array_merge(ProspectRepository::FIELDS, ['phone_key', 'name_key']))), $current);
                        ProspectRepository::update((int) $current['id'], $row, 'Updated from ' . $fileName);
                        $count['updated']++;
                        break;
                    case 'skip':
                        $count['skipped']++;
                        break;
                    default:
                        $count['errors']++;
                }
            }
        });
        return $count;
    }
}
