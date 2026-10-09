<?php
declare(strict_types=1);

/**
 * Prospects: businesses to pitch to (Phase 6A). Separate from clients — a client row is made
 * only when a prospect is Won.
 */
final class ProspectRepository
{
    public const STAGES = [
        'new' => 'New', 'demo_ready' => 'Demo ready', 'sent' => 'Sent', 'viewed' => 'Viewed', 'replied' => 'Replied',
        'meeting' => 'Meeting', 'won' => 'Won', 'lost' => 'Lost', 'dnc' => 'Do not contact',
    ];
    public const STAGE_COLORS = [
        'new' => 'secondary', 'demo_ready' => 'info', 'sent' => 'primary', 'viewed' => 'warning', 'replied' => 'success',
        'meeting' => 'success', 'won' => 'success', 'lost' => 'dark', 'dnc' => 'danger',
    ];
    /** Fields a person (or an import) can set. */
    public const FIELDS = ['name', 'category', 'phone', 'whatsapp', 'address', 'city', 'state', 'country', 'pincode', 'lat', 'lng',
        'rating', 'review_count', 'website', 'maps_url', 'place_id', 'closed'];
    public const PER_PAGE = 50;
    /** Sources of a prospect typed in by hand (admin/prospect-add.php). */
    public const QUICK_SOURCES = ['field' => 'Field visit', 'referral' => 'Referral', 'social' => 'Social media'];

    public static function ready(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { // a plain SELECT, not SHOW COLUMNS / information_schema
                DB::all('SELECT id FROM prospects LIMIT 0');
                DB::all('SELECT key_hash FROM prospect_suppressions LIMIT 0');
                $ready = AppSettings::ready();
            } catch (PDOException $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM prospects WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------------ cleaning

    /**
     * Raw values (a form or an import row) → column values, with the keys used for dedupe.
     * @return array{0: array, 1: string[]} [row, problems] — a row with problems is not saved
     */
    public static function clean(array $in): array
    {
        $text = fn (string $k, int $max) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($in[$k] ?? '')))), 0, $max);
        $problems = [];
        $name = $text('name', 200);
        if ($name === '') {
            $problems[] = 'no business name';
        }
        $country = ProspectRules::countryCode((string) ($in['country'] ?? ''));
        $phone = $text('phone', 30);
        $whatsapp = $text('whatsapp', 30);
        $num = function (string $k, float $min, float $max, int $decimals) use ($in): ?string {
            $v = str_replace(',', '', trim((string) ($in[$k] ?? '')));
            return $v !== '' && is_numeric($v) && (float) $v >= $min && (float) $v <= $max ? number_format((float) $v, $decimals, '.', '') : null;
        };
        $url = function (string $k, int $max) use ($text): ?string {
            $v = $text($k, $max);
            if ($v === '') {
                return null;
            }
            $v = preg_match('#^https?://#i', $v) ? $v : 'https://' . ltrim($v, '/');
            return filter_var($v, FILTER_VALIDATE_URL) && !preg_match('/[\s<>"\']/', $v) ? $v : null;
        };
        $closed = $in['closed'] ?? '';
        $closed = is_bool($closed) || is_int($closed) ? (bool) $closed : (bool) preg_match('/^(1|yes|true|y|closed|permanently[ _]closed|closed[ _]permanently)$/i', trim((string) $closed));
        $city = $text('city', 100);
        $row = [
            'name' => $name, 'name_key' => ProspectRules::nameKey($name, $city), 'category' => $text('category', 150) ?: null,
            'phone' => $phone ?: null, 'phone_key' => ProspectRules::phoneKey($phone !== '' ? $phone : $whatsapp, $country), 'whatsapp' => $whatsapp ?: null,
            'address' => $text('address', 500) ?: null, 'city' => $city ?: null, 'state' => $text('state', 100) ?: null, 'country' => $country,
            'pincode' => $text('pincode', 12) ?: null, 'lat' => $num('lat', -90, 90, 7), 'lng' => $num('lng', -180, 180, 7),
            'rating' => $num('rating', 0, 5, 1), 'review_count' => ($r = $num('review_count', 0, 9999999, 0)) !== null ? (int) $r : null,
            'website' => $url('website', 500), 'maps_url' => $url('maps_url', 600),
            'place_id' => preg_match('/^[A-Za-z0-9_\-:.]{5,120}$/', trim((string) ($in['place_id'] ?? ''))) ? trim((string) $in['place_id']) : null,
            'closed' => $closed ? 1 : 0,
        ];
        return [$row, $problems];
    }

    /** Score and blueprint of a cleaned row. A blueprint chosen by hand stays. */
    public static function rate(array $row, ?array $existing = null, ?array $settings = null): array
    {
        $settings ??= ProspectRules::settings();
        if ($existing && (int) $existing['blueprint_manual'] === 1) {
            $row['blueprint_key'] = $existing['blueprint_key'];
            $row['blueprint_manual'] = 1;
        } else {
            $row['blueprint_key'] = ProspectRules::blueprintFor((string) ($row['category'] ?? ''), (string) $row['name'], (string) $row['country'], $settings)['key'];
            $row['blueprint_manual'] = 0;
        }
        // The result of the website check belongs to the address it was made for.
        $status = null;
        if ($existing && Places::ready()) {
            if ((string) ($existing['website'] ?? '') === (string) ($row['website'] ?? '')) {
                $status = $existing['website_status'] ?? null;
            } else {
                $row['website_status'] = null;
                $row['website_checked_at'] = null;
            }
        }
        $score = ProspectRules::score($row + ['website_status' => $status], $settings);
        $row['score'] = $score['score'];
        $row['score_label'] = $score['label'];
        $row['score_json'] = json_encode($score['parts'], JSON_UNESCAPED_UNICODE);
        return $row;
    }

    // ------------------------------------------------------------------ dedupe + do-not-contact memory

    /** The prospect this row already is: same place id, else same phone, else same name in the same city. */
    public static function duplicateOf(array $row, int $exceptId = 0): ?array
    {
        if ($row['place_id'] !== null && ($p = DB::one('SELECT * FROM prospects WHERE place_id = ? AND id <> ?', [$row['place_id'], $exceptId]))) {
            return $p + ['match' => 'place id'];
        }
        if ($row['phone_key'] !== null && ($p = DB::one('SELECT * FROM prospects WHERE phone_key = ? AND country = ? AND id <> ? ORDER BY id LIMIT 1', [$row['phone_key'], $row['country'], $exceptId]))) {
            return $p + ['match' => 'phone'];
        }
        if ($row['city'] !== null && ($p = DB::one('SELECT * FROM prospects WHERE name_key = ? AND id <> ? ORDER BY id LIMIT 1', [$row['name_key'], $exceptId]))) {
            return $p + ['match' => 'name + city'];
        }
        return null;
    }

    /** @return string[] SHA-256 hashes that stand for this business in the do-not-contact memory */
    public static function suppressionKeys(array $row): array
    {
        $keys = [];
        if (!empty($row['phone_key'])) {
            $keys[] = hash('sha256', 'phone:' . $row['country'] . ':' . $row['phone_key']);
        }
        if (!empty($row['place_id'])) {
            $keys[] = hash('sha256', 'place:' . $row['place_id']);
        }
        return $keys;
    }

    public static function isSuppressed(array $row): bool
    {
        $keys = self::suppressionKeys($row);
        return $keys && DB::value('SELECT COUNT(*) FROM prospect_suppressions WHERE key_hash IN (' . implode(',', array_fill(0, count($keys), '?')) . ')', $keys) > 0;
    }

    private static function suppress(array $row): void
    {
        foreach (self::suppressionKeys($row) as $hash) {
            DB::run('INSERT IGNORE INTO prospect_suppressions (key_hash) VALUES (?)', [$hash]);
        }
    }

    // ------------------------------------------------------------------ write

    /** @param array $row cleaned and rated  @return int id */
    public static function create(array $row, string $source, string $sourceRef, string $stage = 'new'): int
    {
        $id = DB::insert('prospects', $row + ['source' => $source, 'source_ref' => mb_substr($sourceRef, 0, 150) ?: null, 'stage' => $stage]);
        self::log($id, 'imported', match (true) {
            $source === 'manual' => 'Added by hand',
            isset(self::QUICK_SOURCES[$source]) => 'Added by hand — ' . self::QUICK_SOURCES[$source] . ($source === 'referral' && $sourceRef !== '' ? ', told by ' . $sourceRef : ''),
            default => 'Imported from ' . ($sourceRef !== '' ? $sourceRef : $source),
        });
        if ($stage === 'dnc') {
            self::log($id, 'stage', 'Do not contact — this business asked not to be contacted before');
        }
        return $id;
    }

    /** Business facts only: stage, notes, follow-up and "do not contact" are never touched by an update. */
    public static function update(int $id, array $row, string $note = 'Details updated'): void
    {
        DB::update('prospects', array_diff_key($row, array_flip(['stage', 'notes', 'next_followup', 'site_id', 'client_id'])), ['id' => $id]);
        self::log($id, 'updated', $note);
    }

    public static function setStage(array $prospect, string $stage): bool
    {
        if (!isset(self::STAGES[$stage]) || $prospect['stage'] === $stage) {
            return false;
        }
        DB::update('prospects', ['stage' => $stage, 'stage_at' => date('Y-m-d H:i:s')], ['id' => (int) $prospect['id']]);
        self::log((int) $prospect['id'], 'stage', self::STAGES[$prospect['stage']] . ' → ' . self::STAGES[$stage]);
        if (Places::ready()) {
            ProspectGoogle::onStage($prospect, $stage); // the business answered: name and numbers are its own now
        }
        if ($stage === 'dnc') {
            self::suppress($prospect); // remembered even after this row is deleted
        }
        return true;
    }

    public static function setBlueprint(array $prospect, ?string $key): void
    {
        $row = array_intersect_key($prospect, array_flip(array_merge(self::FIELDS, ['phone_key', 'name_key'])));
        $row['blueprint_key'] = $key;
        $row['blueprint_manual'] = 1;
        $score = ProspectRules::score($row + ['website_status' => $prospect['website_status'] ?? null]);
        DB::update('prospects', ['blueprint_key' => $key, 'blueprint_manual' => 1, 'score' => $score['score'], 'score_label' => $score['label'],
            'score_json' => json_encode($score['parts'], JSON_UNESCAPED_UNICODE)], ['id' => (int) $prospect['id']]);
        self::log((int) $prospect['id'], 'updated', 'Blueprint set by hand: ' . ($key !== null ? (BlueprintRepository::find($key)['name'] ?? $key) : 'none'));
    }

    public static function saveNotes(int $id, string $notes, ?string $followup): void
    {
        DB::update('prospects', ['notes' => $notes !== '' ? $notes : null, 'next_followup' => $followup], ['id' => $id]);
    }

    public static function log(int $id, string $type, string $detail, array $meta = []): void
    {
        DB::insert('prospect_events', ['prospect_id' => $id, 'type' => $type, 'detail' => mb_substr($detail, 0, 500), 'meta_json' => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null]);
    }

    public static function events(int $id): array
    {
        return DB::all('SELECT * FROM prospect_events WHERE prospect_id = ? ORDER BY created_at DESC, id DESC', [$id]);
    }

    /** A "do not contact" business stays in the memory, so an import cannot bring it back as new. */
    public static function delete(array $prospect): void
    {
        if ($prospect['stage'] === 'dnc') {
            self::suppress($prospect);
        }
        DB::delete('prospects', ['id' => (int) $prospect['id']]);
        ProspectPhotos::removeAll((int) $prospect['id']); // its field photos go with it
    }

    /** Recalculate blueprint and score of every prospect (after the rules changed). @return int rows changed */
    public static function rerate(): int
    {
        $settings = ProspectRules::settings();
        $changed = 0;
        foreach (DB::all('SELECT * FROM prospects') as $p) {
            $row = self::rate(array_intersect_key($p, array_flip(array_merge(self::FIELDS, ['phone_key', 'name_key']))), $p, $settings);
            $new = array_intersect_key($row, array_flip(['blueprint_key', 'blueprint_manual', 'score', 'score_label', 'score_json']));
            if ((string) $new['blueprint_key'] !== (string) $p['blueprint_key'] || (int) $new['score'] !== (int) $p['score'] || $new['score_label'] !== $p['score_label']) {
                DB::update('prospects', $new, ['id' => (int) $p['id']]);
                $changed++;
            }
        }
        return $changed;
    }

    /**
     * Lost and Do-not-contact prospects older than the setting are deleted (at most once a day).
     * @return int rows deleted
     */
    public static function purgeOld(bool $force = false): int
    {
        $months = (int) (ProspectRules::settings()['purge_months'] ?? 0);
        if ($months <= 0 || (!$force && AppSettings::get('prospect_purge_last') === date('Y-m-d'))) {
            return 0;
        }
        AppSettings::set('prospect_purge_last', date('Y-m-d'));
        $old = DB::all("SELECT * FROM prospects WHERE stage IN ('lost', 'dnc') AND stage_at < DATE_SUB(NOW(), INTERVAL ? MONTH)", [$months]);
        foreach ($old as $p) {
            self::delete($p);
        }
        return count($old);
    }

    // ------------------------------------------------------------------ lists

    /**
     * @param array $f q, city, category, label, stage, website (none|social|own), rating (min), blueprint (yes|no)
     * @return array{0: string, 1: array} [WHERE sql, params]
     */
    private static function where(array $f): array
    {
        $w = ['1 = 1'];
        $p = [];
        if (($f['q'] ?? '') !== '') {
            $like = '%' . like_escape($f['q']) . '%';
            $w[] = '(name LIKE ? OR phone LIKE ? OR city LIKE ? OR category LIKE ? OR address LIKE ?)';
            array_push($p, $like, $like, $like, $like, $like);
        }
        foreach (['city' => 'city = ?', 'stage' => 'stage = ?', 'label' => 'score_label = ?'] as $key => $sql) {
            if (($f[$key] ?? '') !== '') {
                $w[] = $sql;
                $p[] = $f[$key];
            }
        }
        if (($f['category'] ?? '') !== '') {
            $w[] = 'category LIKE ?';
            $p[] = '%' . like_escape($f['category']) . '%';
        }
        if (($f['label'] ?? '') === '') { // closed businesses stay out of sight unless asked for
            $w[] = "score_label <> 'excluded'";
        }
        if (($f['rating'] ?? '') !== '' && is_numeric($f['rating'])) {
            $w[] = 'rating >= ?';
            $p[] = (float) $f['rating'];
        }
        if (($f['blueprint'] ?? '') === 'yes') {
            $w[] = 'blueprint_key IS NOT NULL';
        } elseif (($f['blueprint'] ?? '') === 'no') {
            $w[] = 'blueprint_key IS NULL';
        }
        if (in_array($f['google'] ?? '', ['places', 'expiring', 'expired'], true) && Places::ready()) {
            if ($f['google'] === 'places') {
                $w[] = "source = 'places'";
            } else { // "expiring" also shows what is expired already
                $w[] = 'google_fetched_at IS NOT NULL AND google_fetched_at <= ?';
                $p[] = date('Y-m-d H:i:s', time() - (ProspectGoogle::DAYS - ($f['google'] === 'expiring' ? ProspectGoogle::WARN_DAYS : 0)) * 86400);
            }
        }
        if (($f['website'] ?? '') === 'none') {
            $w[] = "(website IS NULL OR website = '')";
        } elseif (($f['website'] ?? '') === 'has') {
            $w[] = "website IS NOT NULL AND website <> ''";
        }
        return [implode(' AND ', $w), $p];
    }

    /** @return array{rows: array, pager: array} */
    public static function search(array $filters, int $page): array
    {
        [$where, $params] = self::where($filters);
        $pager = paginate((int) DB::value("SELECT COUNT(*) FROM prospects WHERE {$where}", $params), $page, self::PER_PAGE);
        $rows = DB::all(
            "SELECT * FROM prospects WHERE {$where} ORDER BY score DESC, COALESCE(rating, 0) DESC, COALESCE(review_count, 0) DESC, id DESC LIMIT " . (int) $pager['per_page'] . ' OFFSET ' . (int) $pager['offset'],
            $params
        );
        return ['rows' => $rows, 'pager' => $pager];
    }

    /** For the board: the best prospects of every stage, and how many each stage has. @return array<string, array{total: int, rows: array}> */
    public static function board(array $filters, int $perStage = 30): array
    {
        $out = [];
        foreach (array_keys(self::STAGES) as $stage) {
            [$where, $params] = self::where(['stage' => $stage] + $filters);
            $out[$stage] = [
                'total' => (int) DB::value("SELECT COUNT(*) FROM prospects WHERE {$where}", $params),
                'rows'  => DB::all("SELECT * FROM prospects WHERE {$where} ORDER BY score DESC, stage_at DESC, id DESC LIMIT " . (int) $perStage, $params),
            ];
        }
        return $out;
    }

    /** Values for the filter dropdowns. */
    public static function facets(): array
    {
        return [
            'cities' => array_column(DB::all("SELECT city, COUNT(*) AS n FROM prospects WHERE city IS NOT NULL AND city <> '' GROUP BY city ORDER BY n DESC, city LIMIT 200"), 'n', 'city'),
            'labels' => array_column(DB::all('SELECT score_label, COUNT(*) AS n FROM prospects GROUP BY score_label'), 'n', 'score_label'),
            'stages' => array_column(DB::all('SELECT stage, COUNT(*) AS n FROM prospects GROUP BY stage'), 'n', 'stage'),
            'total'  => (int) DB::value('SELECT COUNT(*) FROM prospects'),
        ];
    }

    /** @param int[] $ids */
    public static function many(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        return $ids ? DB::all('SELECT * FROM prospects WHERE id IN (' . implode(',', $ids) . ')') : [];
    }
}
