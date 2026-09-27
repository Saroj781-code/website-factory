<?php
declare(strict_types=1);

final class PageRepository
{
    public const HOME_SLUG = 'home';

    /** Slugs that would clash with export file names or folders. */
    public const RESERVED_SLUGS = ['index', 'assets', 'uploads', 'stock', 'preview', 'admin', 'api', 'sitemap', 'robots', '404'];

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM pages WHERE id = ?', [$id]);
    }

    public static function findBySlug(int $siteId, string $slug): ?array
    {
        return DB::one('SELECT * FROM pages WHERE site_id = ? AND slug = ?', [$siteId, $slug]);
    }

    /** All pages of a site in menu order, with section counts. */
    public static function forSite(int $siteId): array
    {
        return DB::all(
            'SELECT p.*, (SELECT COUNT(*) FROM sections s WHERE s.page_id = p.id) AS section_count
               FROM pages p WHERE p.site_id = ?
              ORDER BY p.sort, p.id',
            [$siteId]
        );
    }

    public static function isHome(array $page): bool
    {
        return $page['slug'] === self::HOME_SLUG;
    }

    /** @return int new page id */
    public static function create(int $siteId, string $title, string $slug, bool $inMenu = true, string $type = 'normal'): int
    {
        $sort = (int) DB::value('SELECT COALESCE(MAX(sort), -1) + 1 FROM pages WHERE site_id = ?', [$siteId]);
        return DB::insert('pages', [
            'site_id' => $siteId,
            'slug'    => self::uniqueSlug($siteId, $slug),
            'title'   => $title,
            'type'    => $type,
            'in_menu' => $inMenu ? 1 : 0,
            'sort'    => $sort,
            'status'  => 'published',
        ]);
    }

    /** Title and in_menu can always change; the home page keeps its slug. @return string saved slug */
    public static function update(array $page, string $title, string $slug, bool $inMenu): string
    {
        $slug = self::isHome($page) ? self::HOME_SLUG : self::uniqueSlug((int) $page['site_id'], $slug, (int) $page['id']);
        DB::update('pages', ['title' => $title, 'slug' => $slug, 'in_menu' => $inMenu ? 1 : 0], ['id' => $page['id']]);
        if ($slug !== $page['slug']) { // the old address keeps working (redirect page in exports)
            RedirectRepository::record((int) $page['site_id'], 'page', (int) $page['id'], $page['slug'] . '/');
        }
        return $slug;
    }

    /** Legal pages of a site by template key (privacy / terms / refund), from their slugs. @return array<string, array> */
    public static function legal(int $siteId): array
    {
        $out = [];
        foreach (Engine\LegalTemplates::PAGES as $key => [, $slug]) {
            if ($p = self::findBySlug($siteId, $slug)) {
                $out[$key] = $p;
            }
        }
        return $out;
    }

    /**
     * Make legal pages from Engine\LegalTemplates (skips ones that exist): type "legal", not in
     * the menu (the footer links them), one "legal" section with the template text.
     * @param string[] $keys privacy | terms | refund
     * @return string[] titles created
     */
    public static function createLegal(array $site, array $keys, bool $tracking): array
    {
        $siteId = (int) $site['id'];
        $existing = self::legal($siteId);
        $info = SiteRepository::info($siteId);
        $made = [];
        foreach ($keys as $key) {
            if (!isset(Engine\LegalTemplates::PAGES[$key]) || isset($existing[$key])) {
                continue;
            }
            $t = Engine\LegalTemplates::build($key, (string) $site['business_type'], $info, $tracking);
            DB::transaction(function () use ($siteId, $t) {
                $pageId = self::create($siteId, $t['title'], $t['slug'], false, 'legal');
                SectionRepository::create($pageId, 'legal', 'v1', ['heading' => $t['title'], 'updated' => date('Y-m-d'), 'body' => Engine\Sanitizer::richtext($t['body'])]);
            });
            $made[] = $t['title'];
        }
        return $made;
    }

    /** Deletes a page and (by cascade) its sections. The home page can't be deleted. */
    public static function delete(array $page): void
    {
        if (self::isHome($page)) {
            throw new RuntimeException('The home page cannot be deleted.');
        }
        DB::transaction(function () use ($page) {
            DB::delete('pages', ['id' => $page['id']]);
            self::resequence((int) $page['site_id']);
        });
    }

    /** @param int[] $ids page ids in the new order (must all belong to the site) */
    public static function reorder(int $siteId, array $ids): void
    {
        DB::transaction(function () use ($siteId, $ids) {
            $own = array_map('intval', array_column(DB::all('SELECT id FROM pages WHERE site_id = ?', [$siteId]), 'id'));
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (count($ids) !== count($own) || array_diff($ids, $own)) {
                throw new InvalidArgumentException('Page list does not match this site.');
            }
            foreach ($ids as $sort => $id) {
                DB::update('pages', ['sort' => $sort], ['id' => $id]);
            }
        });
    }

    /**
     * Creates the default pages for the site's website_type, skipping slugs
     * that already exist. Safe to run more than once. @return int pages created
     */
    public static function createDefaults(int $siteId, string $websiteType): int
    {
        $created = 0;
        foreach (Engine\DefaultPages::for($websiteType) as $p) {
            if (!self::findBySlug($siteId, $p['slug'])) {
                self::create($siteId, $p['title'], $p['slug']);
                $created++;
            }
        }
        return $created;
    }

    /** $base, or $base-2, $base-3 … unique within the site; never a reserved name. */
    public static function uniqueSlug(int $siteId, string $base, int $excludeId = 0): string
    {
        $base = slugify($base, 60) ?: 'page';
        if (in_array($base, self::RESERVED_SLUGS, true)) {
            $base .= '-page';
        }
        $slug = $base;
        for ($n = 2; DB::value('SELECT 1 FROM pages WHERE site_id = ? AND slug = ? AND id <> ?', [$siteId, $slug, $excludeId]); $n++) {
            $slug = "{$base}-{$n}";
        }
        return $slug;
    }

    private static function resequence(int $siteId): void
    {
        foreach (DB::all('SELECT id FROM pages WHERE site_id = ? ORDER BY sort, id', [$siteId]) as $sort => $row) {
            DB::update('pages', ['sort' => $sort], ['id' => $row['id']]);
        }
    }
}
