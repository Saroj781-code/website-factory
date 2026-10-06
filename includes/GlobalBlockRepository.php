<?php
declare(strict_types=1);

/**
 * Global blocks (global_blocks): one section shared by several pages of a site.
 *
 * Every placement is an ordinary sections row with global_block_id set and a full copy of the
 * content, so rendering, exports, versions and media usage need to know nothing about blocks.
 * Saving one placement writes the same content, style, variant and CSS to the block and to all
 * its other placements (syncFrom). Position, "shown" and device visibility stay per page.
 */
final class GlobalBlockRepository
{
    private const SHARED = ['variant', 'content_json', 'style_json', 'custom_css'];

    /** Blocks of a site with the pages they are on. */
    public static function forSite(int $siteId): array
    {
        $blocks = DB::all('SELECT * FROM global_blocks WHERE site_id = ? ORDER BY name, id', [$siteId]);
        $uses = [];
        foreach (DB::all(
            'SELECT s.global_block_id, p.id AS page_id, p.title FROM sections s JOIN pages p ON p.id = s.page_id
              WHERE p.site_id = ? AND s.global_block_id IS NOT NULL ORDER BY p.sort, p.id',
            [$siteId]
        ) as $row) {
            $uses[(int) $row['global_block_id']][(int) $row['page_id']] = (string) $row['title'];
        }
        foreach ($blocks as &$b) {
            $b['pages'] = $uses[(int) $b['id']] ?? [];
        }
        return $blocks;
    }

    public static function find(int $siteId, int $id): ?array
    {
        return DB::one('SELECT * FROM global_blocks WHERE id = ? AND site_id = ?', [$id, $siteId]);
    }

    /** id => name, for labels in the section list. */
    public static function names(int $siteId): array
    {
        return array_column(DB::all('SELECT id, name FROM global_blocks WHERE site_id = ?', [$siteId]), 'name', 'id');
    }

    /** Turn a section into a global block (the section becomes its first placement). @return int block id */
    public static function createFrom(array $section, string $name): int
    {
        return DB::transaction(function () use ($section, $name) {
            $id = DB::insert('global_blocks', [
                'site_id' => (int) $section['site_id'], 'name' => mb_substr($name, 0, 100), 'type' => $section['type'], 'variant' => $section['variant'],
                'content_json' => $section['content_json'], 'style_json' => $section['style_json'], 'custom_css' => $section['custom_css'], 'is_enabled' => 1,
            ]);
            DB::update('sections', ['global_block_id' => $id], ['id' => (int) $section['id']]);
            return $id;
        });
    }

    /** Put a block on a page, at the end. @return int new section id */
    public static function place(array $block, int $pageId): int
    {
        $sort = (int) DB::value('SELECT COALESCE(MAX(sort), -1) + 1 FROM sections WHERE page_id = ?', [$pageId]);
        return DB::insert('sections', [
            'page_id' => $pageId, 'type' => $block['type'], 'variant' => $block['variant'], 'sort' => $sort, 'is_enabled' => 1, 'visibility' => 'all',
            'content_json' => $block['content_json'], 'style_json' => $block['style_json'], 'custom_css' => $block['custom_css'], 'global_block_id' => (int) $block['id'],
        ]);
    }

    /**
     * After a placement was saved: its content goes to the block and to every other placement.
     * @return int other sections updated
     */
    public static function syncFrom(int $sectionId): int
    {
        $s = DB::one('SELECT * FROM sections WHERE id = ?', [$sectionId]);
        if (!$s || $s['global_block_id'] === null) {
            return 0;
        }
        $shared = array_intersect_key($s, array_flip(self::SHARED));
        return DB::transaction(function () use ($s, $shared, $sectionId) {
            DB::update('global_blocks', $shared, ['id' => (int) $s['global_block_id']]);
            $others = array_column(DB::all('SELECT id FROM sections WHERE global_block_id = ? AND id <> ?', [(int) $s['global_block_id'], $sectionId]), 'id');
            foreach ($others as $id) {
                DB::update('sections', $shared, ['id' => (int) $id]);
            }
            return count($others);
        });
    }

    /** The section keeps its content and becomes an ordinary one again. */
    public static function detach(int $sectionId): void
    {
        DB::update('sections', ['global_block_id' => null], ['id' => $sectionId]);
    }

    public static function rename(int $id, string $name): void
    {
        DB::update('global_blocks', ['name' => mb_substr($name, 0, 100)], ['id' => $id]);
    }

    /** Deletes the block; its placements stay on their pages as ordinary sections (FK: SET NULL). */
    public static function delete(int $id): void
    {
        DB::delete('global_blocks', ['id' => $id]);
    }

    /**
     * After sections were written from outside (a version restore): links to blocks that no longer
     * exist are dropped first by the caller; here every block takes the content of its first placement.
     */
    public static function resync(int $siteId): void
    {
        foreach (DB::all('SELECT id FROM global_blocks WHERE site_id = ?', [$siteId]) as $b) {
            $first = DB::one(
                'SELECT s.id FROM sections s JOIN pages p ON p.id = s.page_id WHERE s.global_block_id = ? ORDER BY p.sort, s.sort, s.id LIMIT 1',
                [(int) $b['id']]
            );
            if ($first) {
                self::syncFrom((int) $first['id']);
            }
        }
    }

    /** Ids of the site's blocks — to check global_block_id values coming from a snapshot. */
    public static function ids(int $siteId): array
    {
        return array_map('intval', array_column(DB::all('SELECT id FROM global_blocks WHERE site_id = ?', [$siteId]), 'id'));
    }
}
