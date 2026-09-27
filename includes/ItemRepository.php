<?php
declare(strict_types=1);

/**
 * Items (services, products, menu …) of a site.
 * Common columns + extra_json (type-specific fields) + images_json (media:ID / URLs).
 */
final class ItemRepository
{
    public static function find(int $id): ?array
    {
        $row = DB::one('SELECT * FROM items WHERE id = ?', [$id]);
        return $row ? self::decode($row) : null;
    }

    public static function findForSite(int $siteId, int $id): ?array
    {
        $row = self::find($id);
        return $row && (int) $row['site_id'] === $siteId ? $row : null;
    }

    /** All items of a site (every type and status) — the renderer filters. */
    public static function forSite(int $siteId): array
    {
        return array_map([self::class, 'decode'], DB::all('SELECT * FROM items WHERE site_id = ? ORDER BY type, sort, id', [$siteId]));
    }

    /** @param array{category?:string, status?:string, q?:string} $f  category: id | "none" */
    public static function listing(int $siteId, string $type, array $f = []): array
    {
        $where = ['i.site_id = ?', 'i.type = ?'];
        $params = [$siteId, $type];
        if (($f['category'] ?? '') === 'none') {
            $where[] = 'i.category_id IS NULL';
        } elseif (($f['category'] ?? '') !== '') {
            $where[] = 'i.category_id = ?';
            $params[] = (int) $f['category'];
        }
        if (($f['status'] ?? '') !== '') {
            $where[] = 'i.status = ?';
            $params[] = $f['status'];
        }
        if (($f['q'] ?? '') !== '') {
            $like = '%' . like_escape($f['q']) . '%';
            $where[] = '(i.name LIKE ? OR i.sku LIKE ? OR i.short_description LIKE ?)';
            array_push($params, $like, $like, $like);
        }
        return array_map([self::class, 'decode'], DB::all(
            'SELECT i.*, c.name AS category_name FROM items i LEFT JOIN item_categories c ON c.id = i.category_id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY i.sort, i.id',
            $params
        ));
    }

    /** type => count */
    public static function counts(int $siteId): array
    {
        $out = [];
        foreach (DB::all('SELECT type, COUNT(*) AS n FROM items WHERE site_id = ? GROUP BY type', [$siteId]) as $r) {
            $out[$r['type']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * Insert or update. $data uses form keys: name, slug, category_id, short, long, price, discount_price,
     * sku, images[], cta{type,label,value}, extra{}, is_featured, status.
     * @return int id
     */
    public static function save(int $siteId, string $type, array $data, ?int $id = null): int
    {
        $images = array_values($data['images'] ?? []);
        $row = [
            'category_id'       => $data['category_id'] ?: null,
            'name'              => $data['name'],
            'slug'              => self::uniqueSlug($siteId, $type, (string) ($data['slug'] ?: $data['name']), (int) $id),
            'short_description' => ($data['short'] ?? '') !== '' ? $data['short'] : null,
            'description'       => ($data['long'] ?? '') !== '' ? $data['long'] : null,
            'price'             => $data['price'] ?? null,
            'discount_price'    => $data['discount_price'] ?? null,
            'sku'               => ($data['sku'] ?? '') !== '' ? $data['sku'] : null,
            'image_id'          => isset($images[0]) ? Engine\UrlRules::mediaId($images[0]) : null,
            'images_json'       => json_encode($images, JSON_UNESCAPED_SLASHES),
            'cta_json'          => json_encode($data['cta'] ?? ['type' => 'none'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'extra_json'        => json_encode((object) ($data['extra'] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'is_featured'       => !empty($data['is_featured']) ? 1 : 0,
            'status'            => $data['status'] ?? 'active',
        ];
        if (array_key_exists('seo', $data)) {
            $row['seo_json'] = json_encode($data['seo'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($id) {
            $oldSlug = (string) DB::value('SELECT slug FROM items WHERE id = ?', [$id]);
            DB::update('items', $row, ['id' => $id]);
            if ($oldSlug !== '' && $oldSlug !== $row['slug'] && isset(Engine\ItemPresenter::SECTION_FOR_TYPE[$type])) {
                // Old detail-page address keeps working (redirect page in exports).
                $segment = ExportRepository::settings(SiteRepository::find($siteId))['detail'][$type]['segment'];
                RedirectRepository::record($siteId, 'item', $id, "{$segment}/{$oldSlug}/");
            }
            return $id;
        }
        $row += ['site_id' => $siteId, 'type' => $type,
                 'sort' => (int) DB::value('SELECT COALESCE(MAX(sort), -1) + 1 FROM items WHERE site_id = ? AND type = ?', [$siteId, $type])];
        return DB::insert('items', $row);
    }

    /** Form-shaped data of a stored item (inverse of save()). */
    public static function formData(array $item): array
    {
        return [
            'name' => $item['name'], 'slug' => $item['slug'], 'category_id' => (string) ($item['category_id'] ?? ''),
            'short' => (string) ($item['short_description'] ?? ''), 'long' => (string) ($item['description'] ?? ''),
            'price' => $item['price'], 'discount_price' => $item['discount_price'], 'sku' => (string) ($item['sku'] ?? ''),
            'images' => $item['images'], 'cta' => $item['cta'], 'extra' => $item['extra'],
            'is_featured' => (bool) $item['is_featured'], 'status' => $item['status'],
            'seo' => Engine\Seo::entry($item['seo_json'] ?? null),
        ];
    }

    /** Copy right below the original, hidden, with " (copy)". @return int new id */
    public static function duplicate(array $item): int
    {
        return DB::transaction(function () use ($item) {
            DB::run('UPDATE items SET sort = sort + 1 WHERE site_id = ? AND type = ? AND sort > ?', [$item['site_id'], $item['type'], $item['sort']]);
            $data = self::formData($item);
            $data['name'] = mb_substr($item['name'] . ' (copy)', 0, 200);
            $data['slug'] = '';
            $data['status'] = 'hidden';
            $id = self::save((int) $item['site_id'], $item['type'], $data);
            DB::update('items', ['sort' => (int) $item['sort'] + 1], ['id' => $id]);
            return $id;
        });
    }

    /** @param int[] $ids */
    public static function deleteMany(int $siteId, array $ids): int
    {
        return self::forIds($siteId, $ids, fn ($id) => DB::delete('items', ['id' => $id]));
    }

    public static function setStatus(int $siteId, array $ids, string $status): int
    {
        return self::forIds($siteId, $ids, fn ($id) => DB::update('items', ['status' => $status], ['id' => $id]));
    }

    public static function setCategory(int $siteId, array $ids, ?int $categoryId): int
    {
        return self::forIds($siteId, $ids, fn ($id) => DB::update('items', ['category_id' => $categoryId], ['id' => $id]));
    }

    /**
     * Change price and discounted price by $percent (e.g. 10 or -5), rounded to the nearest $step rupees.
     * Items without a price are skipped. @return int items changed
     */
    public static function changePrices(int $siteId, array $ids, float $percent, int $step): int
    {
        $apply = function (?string $value) use ($percent, $step): ?float {
            if ($value === null) {
                return null;
            }
            $new = (float) $value * (1 + $percent / 100);
            $new = $step > 0 ? round($new / $step) * $step : round($new, 2);
            return max(0, $new);
        };
        return self::forIds($siteId, $ids, function ($id) use ($apply) {
            $item = DB::one('SELECT price, discount_price FROM items WHERE id = ?', [$id]);
            if ($item['price'] === null && $item['discount_price'] === null) {
                return 0;
            }
            return DB::update('items', ['price' => $apply($item['price']), 'discount_price' => $apply($item['discount_price'])], ['id' => $id]);
        });
    }

    public static function reorder(int $siteId, string $type, array $ids): void
    {
        DB::transaction(function () use ($siteId, $type, $ids) {
            // Renumber first so every item has its own slot.
            $all = array_map('intval', array_column(DB::all('SELECT id FROM items WHERE site_id = ? AND type = ? ORDER BY sort, id', [$siteId, $type]), 'id'));
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (!$ids || array_diff($ids, $all)) {
                throw new InvalidArgumentException('Item list does not match.');
            }
            // A filtered list (one category, a search) reorders only the shown items,
            // inside the slots they already occupy — the other items stay where they are.
            $slots = array_values(array_keys(array_intersect($all, $ids)));
            foreach ($ids as $n => $id) {
                $all[$slots[$n]] = $id;
            }
            foreach ($all as $sort => $id) {
                DB::update('items', ['sort' => $sort], ['id' => $id]);
            }
        });
    }

    /** Same SKU, or same name + category, within a site and type. */
    public static function findDuplicate(int $siteId, string $type, string $sku, string $name, ?int $categoryId): ?array
    {
        if ($sku !== '') {
            $row = DB::one('SELECT * FROM items WHERE site_id = ? AND type = ? AND sku = ?', [$siteId, $type, $sku]);
            if ($row) {
                return self::decode($row);
            }
        }
        $row = DB::one(
            'SELECT * FROM items WHERE site_id = ? AND type = ? AND LOWER(TRIM(name)) = ? AND ' . ($categoryId ? 'category_id = ?' : 'category_id IS NULL'),
            array_merge([$siteId, $type, mb_strtolower(trim($name))], $categoryId ? [$categoryId] : [])
        );
        return $row ? self::decode($row) : null;
    }

    /**
     * Copy items to another site: categories matched by name (created when missing),
     * library images copied into the target library (reusing an image with the same hash).
     * @return int items copied
     */
    public static function copyToSite(int $siteId, array $ids, int $targetSiteId): int
    {
        $copied = 0;
        foreach ($ids as $id) {
            $item = self::findForSite($siteId, (int) $id);
            if (!$item) {
                continue;
            }
            $data = self::formData($item);
            $data['slug'] = $item['slug'];
            $data['category_id'] = null;
            if ($item['category_id'] && ($cat = ItemCategoryRepository::find((int) $item['category_id']))) {
                $data['category_id'] = ItemCategoryRepository::ensure($targetSiteId, $item['type'], $cat['name']);
            }
            $data['images'] = array_values(array_filter(array_map(function (string $ref) use ($siteId, $targetSiteId) {
                $mediaId = Engine\UrlRules::mediaId($ref);
                if (!$mediaId) {
                    return $ref; // URL images travel as they are
                }
                $media = MediaRepository::findForSite($siteId, $mediaId);
                return $media ? 'media:' . MediaRepository::copyToSite($media, $targetSiteId) : null;
            }, $item['images'])));
            // Library images inside extra fields (e.g. testimonial photo, brand logo)
            foreach ($data['extra'] as $key => $value) {
                if (is_string($value) && ($mediaId = Engine\UrlRules::mediaId($value)) && ($media = MediaRepository::findForSite($siteId, $mediaId))) {
                    $data['extra'][$key] = 'media:' . MediaRepository::copyToSite($media, $targetSiteId);
                }
            }
            self::save($targetSiteId, $item['type'], $data);
            $copied++;
        }
        return $copied;
    }

    public static function uniqueSlug(int $siteId, string $type, string $base, int $excludeId = 0): string
    {
        $base = slugify($base, 150) ?: 'item';
        $slug = $base;
        for ($n = 2; DB::value('SELECT 1 FROM items WHERE site_id = ? AND type = ? AND slug = ? AND id <> ?', [$siteId, $type, $slug, $excludeId]); $n++) {
            $slug = "{$base}-{$n}";
        }
        return $slug;
    }

    private static function forIds(int $siteId, array $ids, callable $fn): int
    {
        $count = 0;
        DB::transaction(function () use ($siteId, $ids, $fn, &$count) {
            foreach (array_unique(array_map('intval', $ids)) as $id) {
                if (DB::value('SELECT 1 FROM items WHERE id = ? AND site_id = ?', [$id, $siteId])) {
                    $count += (int) ($fn($id) !== 0);
                }
            }
        });
        return $count;
    }

    /** A raw items row (e.g. from a version snapshot) in the decoded shape the renderer uses. */
    public static function decodeRow(array $row): array
    {
        return self::decode($row);
    }

    private static function decode(array $row): array
    {
        foreach (['images' => 'images_json', 'cta' => 'cta_json', 'extra' => 'extra_json'] as $key => $col) {
            $v = json_decode((string) ($row[$col] ?? ''), true);
            $row[$key] = is_array($v) ? $v : [];
        }
        // Items saved before 004 have only image_id.
        if (!$row['images'] && !empty($row['image_id'])) {
            $row['images'] = ['media:' . $row['image_id']];
        }
        return $row;
    }
}
