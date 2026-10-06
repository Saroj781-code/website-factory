<?php
declare(strict_types=1);

/**
 * Site versions (site_versions): a JSON snapshot of everything that makes up a site's content
 * and look — site theme/settings, site_info, pages, sections, items, item categories.
 * Media files are not copied; they stay referenced as media:ID.
 */
final class VersionRepository
{
    public const FORMAT = 1;

    /** Full snapshot of a site as it is now. */
    public static function snapshot(int $siteId): array
    {
        $site = DB::one('SELECT name, domain, theme_json, settings_json FROM sites WHERE id = ?', [$siteId]) ?? [];
        $pages = DB::all('SELECT * FROM pages WHERE site_id = ? ORDER BY sort, id', [$siteId]);
        $pageIds = array_map('intval', array_column($pages, 'id'));
        $sections = $pageIds
            ? DB::all('SELECT * FROM sections WHERE page_id IN (' . implode(',', $pageIds) . ') ORDER BY page_id, sort, id')
            : [];
        return [
            'format'     => self::FORMAT,
            'site'       => $site,
            'info'       => DB::one('SELECT * FROM site_info WHERE site_id = ?', [$siteId]) ?? [],
            'pages'      => $pages,
            'sections'   => $sections,
            'categories' => DB::all('SELECT * FROM item_categories WHERE site_id = ? ORDER BY id', [$siteId]),
            'items'      => DB::all('SELECT * FROM items WHERE site_id = ? ORDER BY id', [$siteId]),
        ];
    }

    /** @return int new version id */
    public static function save(int $siteId, string $note, ?int $adminId): int
    {
        $no = (int) DB::value('SELECT COALESCE(MAX(version_no), 0) + 1 FROM site_versions WHERE site_id = ?', [$siteId]);
        return DB::insert('site_versions', [
            'site_id'       => $siteId,
            'version_no'    => $no,
            'snapshot_json' => json_encode(self::snapshot($siteId), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'note'          => mb_substr(trim($note), 0, 255) ?: null,
            'created_by'    => $adminId,
        ]);
    }

    /** Newest first, without the (large) snapshot. */
    public static function forSite(int $siteId): array
    {
        return DB::all(
            'SELECT v.id, v.version_no, v.note, v.created_at, a.name AS admin_name, LENGTH(v.snapshot_json) AS bytes,
                    (SELECT COUNT(*) FROM exports e WHERE e.version_id = v.id) AS exports
               FROM site_versions v LEFT JOIN admins a ON a.id = v.created_by
              WHERE v.site_id = ? ORDER BY v.version_no DESC',
            [$siteId]
        );
    }

    public static function find(int $siteId, int $id): ?array
    {
        $row = DB::one('SELECT * FROM site_versions WHERE id = ? AND site_id = ?', [$id, $siteId]);
        if (!$row) {
            return null;
        }
        $row['snapshot'] = json_decode((string) $row['snapshot_json'], true) ?: [];
        unset($row['snapshot_json']);
        return $row;
    }

    /**
     * Put a version back. The current state is saved first ("Before restoring vN").
     * Rows keep their original ids, so media:ID references and anchors stay valid.
     * @return array{backup_id: int, missing_media: int[]}
     */
    public static function restore(int $siteId, int $versionId, ?int $adminId): array
    {
        $version = self::find($siteId, $versionId) ?? throw new InvalidArgumentException('Version not found.');
        $snap = $version['snapshot'];
        if (($snap['format'] ?? 0) !== self::FORMAT) {
            throw new InvalidArgumentException('This version was saved in an unknown format.');
        }
        $backupId = self::save($siteId, 'Before restoring v' . $version['version_no'], $adminId);

        // Images the version uses that are gone from the library: their references are cleared.
        $known = array_flip(array_map('intval', array_column(DB::all('SELECT id FROM media WHERE site_id = ?', [$siteId]), 'id')));
        preg_match_all('/media:(\d+)/', json_encode($snap), $m);
        $missing = array_values(array_unique(array_filter(array_map('intval', $m[1]), fn ($id) => !isset($known[$id]))));
        foreach ($snap['items'] as $i => $item) {
            if ($item['image_id'] !== null && !isset($known[(int) $item['image_id']])) {
                $snap['items'][$i]['image_id'] = null;
            }
        }

        // Sections of a global block that was deleted since then come back as ordinary sections.
        $blocks = array_flip(GlobalBlockRepository::ids($siteId));
        foreach ($snap['sections'] as $i => $section) {
            if (($section['global_block_id'] ?? null) !== null && !isset($blocks[(int) $section['global_block_id']])) {
                $snap['sections'][$i]['global_block_id'] = null;
            }
        }

        DB::transaction(function () use ($siteId, $snap) {
            $pageIds = array_map('intval', array_column(DB::all('SELECT id FROM pages WHERE site_id = ?', [$siteId]), 'id'));
            if ($pageIds) {
                DB::run('DELETE FROM sections WHERE page_id IN (' . implode(',', $pageIds) . ')');
            }
            DB::run('DELETE FROM pages WHERE site_id = ?', [$siteId]);
            DB::run('DELETE FROM items WHERE site_id = ?', [$siteId]);
            DB::run('UPDATE item_categories SET parent_id = NULL WHERE site_id = ?', [$siteId]);
            DB::run('DELETE FROM item_categories WHERE site_id = ?', [$siteId]);

            DB::update('sites', array_intersect_key($snap['site'], array_flip(['name', 'domain', 'theme_json', 'settings_json'])), ['id' => $siteId]);
            if ($snap['info']) {
                DB::update('site_info', self::columns('site_info', array_diff_key($snap['info'], array_flip(['id', 'site_id', 'updated_at']))), ['site_id' => $siteId]);
            }
            foreach (['item_categories' => 'categories', 'items' => 'items', 'pages' => 'pages', 'sections' => 'sections'] as $table => $key) {
                foreach ($snap[$key] as $row) {
                    DB::insert($table, self::columns($table, $row));
                }
            }
        });
        GlobalBlockRepository::resync($siteId); // blocks follow the restored sections
        return ['backup_id' => $backupId, 'missing_media' => $missing];
    }

    /**
     * Data for rendering a version without touching the live rows (preview).
     * @return array{site: array, info: array, pages: array, sections: array, items: array, categories: array}
     */
    public static function renderData(array $site, array $version): array
    {
        $snap = $version['snapshot'];
        $sections = [];
        foreach ($snap['sections'] as $s) {
            $sections[(int) $s['page_id']][] = $s;
        }
        foreach ($sections as &$list) {
            usort($list, fn ($a, $b) => [(int) $a['sort'], (int) $a['id']] <=> [(int) $b['sort'], (int) $b['id']]);
        }
        unset($list);
        $info = $snap['info'];
        $info['client_city'] = SiteRepository::info((int) $site['id'])['client_city'] ?? '';
        $items = array_map(fn ($i) => ItemRepository::decodeRow($i), $snap['items']);
        return [
            'site'       => array_merge($site, array_intersect_key($snap['site'], array_flip(['name', 'domain', 'theme_json', 'settings_json']))),
            'info'       => $info,
            'pages'      => $snap['pages'],
            'sections'   => $sections,
            'items'      => $items,
            'categories' => $snap['categories'],
        ];
    }

    /** Only the columns the table has today (a version may predate or postdate a migration). */
    private static function columns(string $table, array $row): array
    {
        static $cache = [];
        $cache[$table] ??= array_flip(array_column(DB::all('SHOW COLUMNS FROM ' . DB::ident($table)), 'Field'));
        return array_intersect_key($row, $cache[$table]);
    }
}
