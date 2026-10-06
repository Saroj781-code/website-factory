<?php
declare(strict_types=1);

/**
 * Saved blocks (saved_blocks): one cleaned section — content, style, custom CSS — that can be
 * added to a page of any site. Made by Blueprint::blockFromSection, so no client data is in them.
 */
final class BlockRepository
{
    /** The columns of migration 009 are there. */
    public static function ready(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { // a plain SELECT, not SHOW COLUMNS / information_schema
                DB::all('SELECT custom_css, source_site_id FROM saved_blocks LIMIT 0');
                DB::all('SELECT custom_css FROM global_blocks LIMIT 0');
                $ready = true;
            } catch (PDOException $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** Newest first, with the name of the site each came from. */
    public static function all(): array
    {
        return DB::all(
            'SELECT b.*, s.name AS source_site FROM saved_blocks b LEFT JOIN sites s ON s.id = b.source_site_id
              ORDER BY b.section_type, b.name, b.id'
        );
    }

    public static function find(int $id): ?array
    {
        return DB::one('SELECT * FROM saved_blocks WHERE id = ?', [$id]);
    }

    /** @param array $block result of Blueprint::blockFromSection()['block'] */
    public static function create(array $block, array $site): int
    {
        $s = $block['section'];
        return DB::insert('saved_blocks', [
            'name'           => mb_substr((string) $block['name'], 0, 100),
            'section_type'   => $s['type'],
            'variant'        => $s['variant'],
            'business_type'  => (string) $site['business_type'],
            'content_json'   => json_encode($s['content'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'style_json'     => json_encode($s['style'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'custom_css'     => $s['custom_css'] !== '' ? $s['custom_css'] : null,
            'source_site_id' => (int) $site['id'],
        ]);
    }

    public static function rename(int $id, string $name): void
    {
        DB::update('saved_blocks', ['name' => mb_substr($name, 0, 100)], ['id' => $id]);
    }

    public static function delete(int $id): bool
    {
        return DB::delete('saved_blocks', ['id' => $id]) > 0;
    }

    /** A blueprint with one page holding this block — for Engine\Renderer via Blueprint::renderData (preview). */
    public static function asBlueprint(array $block): array
    {
        return [
            'format' => Blueprint::FORMAT, 'name' => (string) $block['name'], 'business_type' => (string) ($block['business_type'] ?: 'agency'),
            'website_type' => 'single', 'region' => Engine\Region::DEFAULT, 'stock_folder' => '', 'theme' => ['preset' => Engine\ThemeCompiler::DEFAULT_PRESET],
            'preset_layer' => null, 'settings' => [], 'categories' => [], 'items' => [],
            'pages' => [['title' => 'Home', 'slug' => 'home', 'type' => 'normal', 'in_menu' => 1, 'sections' => [[
                'type' => (string) $block['section_type'], 'variant' => (string) $block['variant'], 'visibility' => 'all', 'is_enabled' => 1,
                'content' => json_decode((string) ($block['content_json'] ?? ''), true) ?: [], 'style' => json_decode((string) ($block['style_json'] ?? ''), true) ?: [],
                'custom_css' => (string) ($block['custom_css'] ?? ''),
            ]]]],
        ];
    }
}
