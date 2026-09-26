<?php
declare(strict_types=1);

/**
 * Where each media item of a site is used. Looks for "media:ID" in every place
 * content can live: section content/style, Business info, header/footer/element
 * settings, and items (image_id column + JSON fields).
 */
final class MediaUsage
{
    /** @return array<int, array<int, array{label:string, url:string}>> media id => places */
    public static function scan(int $siteId): array
    {
        $uses = [];
        $add = function (string $json, string $label, string $url) use (&$uses): void {
            if (preg_match_all('/media:(\d+)/', $json, $m)) {
                foreach (array_unique($m[1]) as $id) {
                    $uses[(int) $id][] = ['label' => $label, 'url' => $url];
                }
            }
        };

        $rows = DB::all(
            'SELECT s.id, s.type, s.content_json, s.style_json, p.id AS page_id, p.title AS page_title
               FROM sections s JOIN pages p ON p.id = s.page_id
              WHERE p.site_id = ?',
            [$siteId]
        );
        $registry = Engine\SectionRegistry::instance();
        foreach ($rows as $r) {
            $label = $r['page_title'] . ' › ' . ($registry->get($r['type'])['label'] ?? $r['type']);
            $add(($r['content_json'] ?? '') . ' ' . ($r['style_json'] ?? ''), $label, admin_url('editor.php', ['page' => $r['page_id']]));
        }

        $info = DB::one('SELECT * FROM site_info WHERE site_id = ?', [$siteId]) ?? [];
        $infoUrl = admin_url('site-info.php', ['site' => $siteId]);
        $add((string) ($info['logo'] ?? ''), 'Business info › Logo', $infoUrl);
        $add((string) ($info['logo_dark'] ?? ''), 'Business info › Logo (dark)', $infoUrl);
        $add((string) ($info['branches_json'] ?? ''), 'Business info › Branches', $infoUrl);

        $site = DB::one('SELECT settings_json FROM sites WHERE id = ?', [$siteId]);
        $add((string) ($site['settings_json'] ?? ''), 'Header & footer', admin_url('site-elements.php', ['site' => $siteId]));

        foreach (DB::all('SELECT * FROM items WHERE site_id = ?', [$siteId]) as $item) {
            $json = (string) ($item['extra_json'] ?? '') . ' ' . (string) ($item['images_json'] ?? '') . ($item['image_id'] ? ' media:' . $item['image_id'] : '');
            $add($json, 'Item › ' . $item['name'], admin_url('items.php', ['site' => $siteId, 'type' => $item['type'], 'action' => 'edit', 'id' => $item['id']]));
        }

        foreach ($uses as $id => $places) {
            $uses[$id] = array_values(array_unique($places, SORT_REGULAR));
        }
        return $uses;
    }
}
