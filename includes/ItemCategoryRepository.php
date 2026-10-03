<?php
declare(strict_types=1);

/** Item categories — one list per site and item type (item_categories.type). */
final class ItemCategoryRepository
{
    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM item_categories WHERE id = ?', [$id]);
    }

    public static function findForSite(int $siteId, int $id): ?array
    {
        $row = self::find($id);
        return $row && (int) $row['site_id'] === $siteId ? $row : null;
    }

    /** @return array<int, array> ordered; $type null = all types (for the renderer) */
    public static function forSite(int $siteId, ?string $type = null): array
    {
        return $type === null
            ? DB::all('SELECT * FROM item_categories WHERE site_id = ? ORDER BY type, sort, id', [$siteId])
            : DB::all(
                'SELECT c.*, (SELECT COUNT(*) FROM items i WHERE i.category_id = c.id) AS item_count
                   FROM item_categories c WHERE c.site_id = ? AND c.type = ? ORDER BY c.sort, c.id',
                [$siteId, $type]
            );
    }

    /** id => name for a type (select options). */
    public static function options(int $siteId, string $type): array
    {
        $out = [];
        foreach (self::forSite($siteId, $type) as $c) {
            $out[(int) $c['id']] = $c['name'];
        }
        return $out;
    }

    /** type => [id => name], for "items" fields in the section editor. */
    public static function optionsByType(int $siteId): array
    {
        $out = [];
        foreach (self::forSite($siteId) as $c) {
            $out[$c['type']][(int) $c['id']] = $c['name'];
        }
        return $out;
    }

    /** Case-insensitive, whitespace-tolerant name match. */
    public static function findByName(int $siteId, string $type, string $name): ?array
    {
        $name = self::cleanName($name);
        foreach (self::forSite($siteId, $type) as $c) {
            if (mb_strtolower(self::cleanName($c['name'])) === mb_strtolower($name)) {
                return $c;
            }
        }
        return null;
    }

    /** Existing category id for the name, or a new one. */
    public static function ensure(int $siteId, string $type, string $name): int
    {
        return (int) (self::findByName($siteId, $type, $name)['id'] ?? self::create($siteId, $type, $name));
    }

    public static function create(int $siteId, string $type, string $name): int
    {
        $name = self::cleanName($name);
        $base = slugify($name, 120) ?: 'category';
        $slug = $base;
        for ($n = 2; DB::value('SELECT 1 FROM item_categories WHERE site_id = ? AND type = ? AND slug = ?', [$siteId, $type, $slug]); $n++) {
            $slug = "{$base}-{$n}";
        }
        $sort = (int) DB::value('SELECT COALESCE(MAX(sort), -1) + 1 FROM item_categories WHERE site_id = ? AND type = ?', [$siteId, $type]);
        return DB::insert('item_categories', ['site_id' => $siteId, 'type' => $type, 'name' => $name, 'slug' => $slug, 'sort' => $sort]);
    }

    public static function rename(int $id, string $name): void
    {
        DB::update('item_categories', ['name' => self::cleanName($name)], ['id' => $id]);
    }

    /** Category photo ("media:12", or null): shown beside items without their own photo. Needs migration 008. */
    public static function setImage(int $id, ?string $image): void
    {
        DB::update('item_categories', ['image' => $image !== null && $image !== '' ? $image : null], ['id' => $id]);
    }

    /** Items of the category become uncategorized (FK ON DELETE SET NULL). */
    public static function delete(int $id): void
    {
        DB::delete('item_categories', ['id' => $id]);
    }

    public static function reorder(int $siteId, string $type, array $ids): void
    {
        DB::transaction(function () use ($siteId, $type, $ids) {
            $own = array_map('intval', array_column(self::forSite($siteId, $type), 'id'));
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (count($ids) !== count($own) || array_diff($ids, $own)) {
                throw new InvalidArgumentException('Category list does not match.');
            }
            foreach ($ids as $sort => $id) {
                DB::update('item_categories', ['sort' => $sort], ['id' => $id]);
            }
        });
    }

    public static function cleanName(string $name): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, 150);
    }
}
