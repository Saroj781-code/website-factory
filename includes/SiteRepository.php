<?php
declare(strict_types=1);

final class SiteRepository
{
    /** Columns editable from the site form. */
    public const FIELDS = ['client_id', 'name', 'slug', 'business_type', 'website_type', 'package', 'status'];

    /** Linked financial records (per site row "s"). Any > 0 blocks delete. */
    private const FINANCE_COUNT_SQL = '((SELECT COUNT(*) FROM payments p WHERE p.site_id = s.id)
        + (SELECT COUNT(*) FROM invoices i WHERE i.site_id = s.id)
        + (SELECT COUNT(*) FROM quotations q WHERE q.site_id = s.id)
        + (SELECT COUNT(*) FROM renewals r WHERE r.site_id = s.id))';

    public static function find(int $id): ?array
    {
        return DB::one(
            'SELECT s.*, c.name AS client_name, c.business_name AS client_business
               FROM sites s JOIN clients c ON c.id = s.client_id
              WHERE s.id = ?',
            [$id]
        );
    }

    /**
     * @param array{q?:string, status?:string, archived?:string, client_id?:int} $filters
     */
    public static function search(array $filters, int $limit, int $offset): array
    {
        [$where, $params] = self::where($filters);
        return DB::all(
            'SELECT s.*, c.name AS client_name, c.business_name AS client_business,
                    ' . self::FINANCE_COUNT_SQL . " AS finance_count
               FROM sites s JOIN clients c ON c.id = s.client_id
               {$where}
              ORDER BY s.created_at DESC, s.id DESC
              LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        );
    }

    public static function count(array $filters): int
    {
        [$where, $params] = self::where($filters);
        return (int) DB::value("SELECT COUNT(*) FROM sites s JOIN clients c ON c.id = s.client_id {$where}", $params);
    }

    /** status => count for the given filters (ignoring any status filter). */
    public static function statusCounts(array $filters): array
    {
        unset($filters['status']);
        [$where, $params] = self::where($filters);
        $counts = array_fill_keys(array_keys(Options::SITE_STATUSES), 0);
        $rows = DB::all("SELECT s.status, COUNT(*) AS n FROM sites s JOIN clients c ON c.id = s.client_id {$where} GROUP BY s.status", $params);
        foreach ($rows as $r) {
            $counts[$r['status']] = (int) $r['n'];
        }
        return $counts;
    }

    /** id => "Site name (Client)" of every other non-archived site, e.g. for "copy to site". */
    public static function otherOptions(int $exceptId): array
    {
        $out = [];
        foreach (DB::all(
            'SELECT s.id, s.name, c.name AS client FROM sites s LEFT JOIN clients c ON c.id = s.client_id
              WHERE s.id <> ? AND s.archived_at IS NULL ORDER BY s.name',
            [$exceptId]
        ) as $r) {
            $out[(int) $r['id']] = $r['name'] . ($r['client'] ? " ({$r['client']})" : '');
        }
        return $out;
    }

    /** All sites of one client (archived included). */
    public static function forClient(int $clientId): array
    {
        return DB::all(
            'SELECT s.*, ' . self::FINANCE_COUNT_SQL . ' AS finance_count
               FROM sites s WHERE s.client_id = ?
              ORDER BY s.archived_at IS NOT NULL, s.created_at DESC',
            [$clientId]
        );
    }

    /**
     * Creates the site, its empty site_info row and the default pages for its website_type.
     * @return array{id:int, slug:string} slug may differ from the requested one if it was taken
     */
    public static function create(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $data = array_intersect_key($data, array_flip(self::FIELDS));
            $data['slug'] = self::uniqueSlug($data['slug']);
            $data['status'] ??= 'draft';
            $data['preview_slug'] = bin2hex(random_bytes(6));
            // New sites put the city in page titles (sites made before keep "{page} | {site}").
            $data['settings_json'] = json_encode(['seo' => ['title_pattern' => '{page} | {site}, {city}']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $id = DB::insert('sites', $data);
            DB::insert('site_info', ['site_id' => $id]);
            PageRepository::createDefaults($id, $data['website_type']);
            return ['id' => $id, 'slug' => $data['slug']];
        });
    }

    /**
     * Business info with JSON columns decoded, plus the client's city (for {city}).
     * Returns an empty structure when the site_info row is missing.
     */
    public static function info(int $siteId): array
    {
        $row = DB::one(
            'SELECT i.*, c.city AS client_city
               FROM sites s
               JOIN clients c ON c.id = s.client_id
               LEFT JOIN site_info i ON i.site_id = s.id
              WHERE s.id = ?',
            [$siteId]
        ) ?? [];
        foreach (['phones_json', 'hours_json', 'holiday_json', 'social_json', 'branches_json'] as $col) {
            $decoded = json_decode((string) ($row[$col] ?? ''), true);
            $row[$col] = is_array($decoded) ? $decoded : [];
        }
        return $row;
    }

    /** Upserts all Business info columns (values already validated by site-info.php). */
    public static function saveInfo(int $siteId, array $info): void
    {
        $json = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $data = [
            'tagline'       => $info['tagline'] ?: null,
            'logo'          => $info['logo'] ?: null,
            'logo_dark'     => $info['logo_dark'] ?: null,
            'favicon'       => $info['favicon'] ?: null,
            'phones_json'   => $json(array_values($info['phones'])),
            'whatsapp'      => $info['whatsapp'] ?: null,
            'email'         => $info['email'] ? mb_strtolower($info['email']) : null,
            'address'       => $info['address'] ?: null,
            'city'          => $info['city'] ?: null,
            'pincode'       => $info['pincode'] ?: null,
            'map_url'       => $info['map_url'] ?: null,
            'lat'           => $info['lat'] !== '' ? $info['lat'] : null,
            'lng'           => $info['lng'] !== '' ? $info['lng'] : null,
            'hours_json'    => $json($info['hours']),
            'holiday_json'  => $json($info['holiday']),
            'social_json'   => $json(array_values($info['social'])),
            'branches_json' => $json(array_values($info['branches'])),
        ];
        $columns = implode(', ', array_map([DB::class, 'ident'], array_keys($data)));
        $updates = implode(', ', array_map(fn ($c) => DB::ident($c) . ' = VALUES(' . DB::ident($c) . ')', array_keys($data)));
        DB::run(
            "INSERT INTO site_info (site_id, {$columns}) VALUES (?" . str_repeat(', ?', count($data)) . ") ON DUPLICATE KEY UPDATE {$updates}",
            [$siteId, ...array_values($data)]
        );
    }

    public static function theme(array $site): array
    {
        $data = json_decode((string) ($site['theme_json'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    public static function saveTheme(int $id, array $theme): void
    {
        DB::update('sites', ['theme_json' => json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => $id]);
    }

    /** Header / footer / site-element settings ({header: {variant, settings}, footer: …, elements: …}). */
    public static function settings(array $site): array
    {
        $data = json_decode((string) ($site['settings_json'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    public static function saveSettings(int $id, array $settings): void
    {
        DB::update('sites', ['settings_json' => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => $id]);
    }

    public static function rename(int $id, string $name): void
    {
        DB::update('sites', ['name' => $name], ['id' => $id]);
    }

    /** @return string the slug actually saved */
    public static function update(int $id, array $data): string
    {
        $data = array_intersect_key($data, array_flip(self::FIELDS));
        $data['slug'] = self::uniqueSlug($data['slug'], $id);
        DB::update('sites', $data, ['id' => $id]);
        return $data['slug'];
    }

    /** $base, or $base-2, $base-3 ... whichever is free. */
    public static function uniqueSlug(string $base, int $excludeId = 0): string
    {
        $base = substr(slugify($base), 0, 90) ?: 'site';
        $base = rtrim($base, '-');
        $slug = $base;
        for ($n = 2; DB::value('SELECT 1 FROM sites WHERE slug = ? AND id <> ?', [$slug, $excludeId]); $n++) {
            $slug = "{$base}-{$n}";
        }
        return $slug;
    }

    /** Sites for a "choose a site" list (archived ones left out): id, name, client_id, client. */
    public static function options(): array
    {
        return DB::all(
            'SELECT s.id, s.name, s.client_id, COALESCE(NULLIF(c.business_name, \'\'), c.name) AS client
               FROM sites s JOIN clients c ON c.id = s.client_id
              WHERE s.archived_at IS NULL ORDER BY client, s.name'
        );
    }

    /** Reasons this site can't be deleted (empty = safe to delete). */
    public static function deleteBlockers(int $id): array
    {
        $count = (int) DB::value('SELECT ' . self::FINANCE_COUNT_SQL . ' FROM sites s WHERE s.id = ?', [$id]);
        return self::blockersFromCount($count);
    }

    public static function blockersFromRow(array $row): array
    {
        return self::blockersFromCount((int) $row['finance_count']);
    }

    /** Deletes the site (pages, sections, items, media rows … cascade) and its uploads folder. */
    public static function delete(int $id): void
    {
        $slug = (string) DB::value('SELECT slug FROM sites WHERE id = ?', [$id]);
        DB::delete('sites', ['id' => $id]);
        self::removeDir(APP_ROOT . '/uploads/site-' . $id);
        if ($slug !== '') {
            self::removeDir(APP_ROOT . '/exports/' . $slug); // its static exports and ZIPs
        }
    }

    private static function removeDir(string $dir): void
    {
        $norm = str_replace('\\', '/', $dir);
        // Only a site's upload folder or its exports folder may be removed.
        if (!is_dir($dir) || (!str_contains($norm, '/uploads/site-') && !preg_match('#/exports/[a-z0-9-]+$#', $norm))) {
            return;
        }
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }

    public static function setArchived(int $id, bool $archived): void
    {
        DB::update('sites', ['archived_at' => $archived ? date('Y-m-d H:i:s') : null], ['id' => $id]);
    }

    private static function blockersFromCount(int $count): array
    {
        return $count > 0 ? ["{$count} payment/invoice/quotation/renewal record(s)"] : [];
    }

    private static function where(array $filters): array
    {
        $where = [];
        $params = [];

        $archived = $filters['archived'] ?? 'active';
        if ($archived === 'archived') {
            $where[] = 's.archived_at IS NOT NULL';
        } elseif ($archived !== 'all') {
            $where[] = 's.archived_at IS NULL';
        }

        if (($filters['status'] ?? '') !== '') {
            $where[] = 's.status = ?';
            $params[] = $filters['status'];
        }

        if (!empty($filters['client_id'])) {
            $where[] = 's.client_id = ?';
            $params[] = (int) $filters['client_id'];
        }

        if (($filters['q'] ?? '') !== '') {
            $like = '%' . like_escape($filters['q']) . '%';
            $where[] = '(s.name LIKE ? OR s.slug LIKE ? OR c.name LIKE ? OR c.business_name LIKE ?)';
            array_push($params, $like, $like, $like, $like);
        }

        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
    }
}
