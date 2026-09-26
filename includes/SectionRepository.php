<?php
declare(strict_types=1);

final class SectionRepository
{
    public const VISIBILITY = ['all' => 'All devices', 'desktop' => 'Desktop only', 'mobile' => 'Mobile only'];

    /** Section with its page's site_id, so callers can check ownership. */
    public static function find(int $id): ?array
    {
        return DB::one(
            'SELECT s.*, p.site_id, p.slug AS page_slug
               FROM sections s JOIN pages p ON p.id = s.page_id
              WHERE s.id = ?',
            [$id]
        );
    }

    /** Every section of a site (all pages) — used for whole-site checks like script detection. */
    public static function forSite(int $siteId): array
    {
        return DB::all(
            'SELECT s.* FROM sections s JOIN pages p ON p.id = s.page_id WHERE p.site_id = ? ORDER BY p.sort, s.sort',
            [$siteId]
        );
    }

    public static function forPage(int $pageId): array
    {
        return DB::all('SELECT * FROM sections WHERE page_id = ? ORDER BY sort, id', [$pageId]);
    }

    /** Adds a section at the end of the page. @return int new id */
    public static function create(int $pageId, string $type, string $variant, array $content): int
    {
        $sort = (int) DB::value('SELECT COALESCE(MAX(sort), -1) + 1 FROM sections WHERE page_id = ?', [$pageId]);
        return DB::insert('sections', [
            'page_id'      => $pageId,
            'type'         => $type,
            'variant'      => $variant,
            'sort'         => $sort,
            'is_enabled'   => 1,
            'visibility'   => 'all',
            'content_json' => self::encode($content),
        ]);
    }

    public static function saveContent(int $id, array $content): void
    {
        DB::update('sections', ['content_json' => self::encode($content)], ['id' => $id]);
    }

    /** Content tab + Style tab in one go. */
    public static function saveAll(int $id, array $content, array $style, string $visibility, string $customCss): void
    {
        DB::update('sections', [
            'content_json' => self::encode($content),
            'style_json'   => self::encode($style),
            'visibility'   => $visibility,
            'custom_css'   => $customCss !== '' ? $customCss : null,
        ], ['id' => $id]);
    }

    public static function style(array $section): array
    {
        $data = json_decode((string) ($section['style_json'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    /** @param array $data subset of variant, is_enabled, visibility */
    public static function update(int $id, array $data): void
    {
        $data = array_intersect_key($data, array_flip(['variant', 'is_enabled', 'visibility']));
        if ($data) {
            DB::update('sections', $data, ['id' => $id]);
        }
    }

    /** Copies a section right below the original. @return int new id */
    public static function duplicate(array $section): int
    {
        return DB::transaction(function () use ($section) {
            $pageId = (int) $section['page_id'];
            DB::run('UPDATE sections SET sort = sort + 1 WHERE page_id = ? AND sort > ?', [$pageId, (int) $section['sort']]);
            return DB::insert('sections', [
                'page_id'      => $pageId,
                'type'         => $section['type'],
                'variant'      => $section['variant'],
                'sort'         => (int) $section['sort'] + 1,
                'is_enabled'   => $section['is_enabled'],
                'visibility'   => $section['visibility'],
                'content_json' => $section['content_json'],
                'style_json'   => $section['style_json'],
                'custom_css'   => $section['custom_css'],
            ]);
        });
    }

    public static function delete(array $section): void
    {
        DB::transaction(function () use ($section) {
            DB::delete('sections', ['id' => $section['id']]);
            self::resequence((int) $section['page_id']);
        });
    }

    /** @param int[] $ids section ids in the new order (must all belong to the page) */
    public static function reorder(int $pageId, array $ids): void
    {
        DB::transaction(function () use ($pageId, $ids) {
            $own = array_map('intval', array_column(DB::all('SELECT id FROM sections WHERE page_id = ?', [$pageId]), 'id'));
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (count($ids) !== count($own) || array_diff($ids, $own)) {
                throw new InvalidArgumentException('Section list does not match this page.');
            }
            foreach ($ids as $sort => $id) {
                DB::update('sections', ['sort' => $sort], ['id' => $id]);
            }
        });
    }

    public static function content(array $section): array
    {
        $data = json_decode((string) ($section['content_json'] ?? ''), true);
        return is_array($data) ? $data : [];
    }

    private static function resequence(int $pageId): void
    {
        foreach (DB::all('SELECT id FROM sections WHERE page_id = ? ORDER BY sort, id', [$pageId]) as $sort => $row) {
            DB::update('sections', ['sort' => $sort], ['id' => $row['id']]);
        }
    }

    private static function encode(array $content): string
    {
        return json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
