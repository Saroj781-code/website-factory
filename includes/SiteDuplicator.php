<?php
declare(strict_types=1);

use Engine\ItemPresenter;
use Engine\SchemaForm;
use Engine\SectionRegistry;

/**
 * A complete copy of a site as a new Draft: Business info, pages, sections, items, categories,
 * design, layout settings, and the media files it uses (copied into the new site's library —
 * a file that is already there, by hash, is not copied twice).
 *
 * Not copied: exports, versions, redirects, the domain, tracking IDs and verification codes.
 */
final class SiteDuplicator
{
    /**
     * @return array{id: int, slug: string, media: int}
     */
    public static function duplicate(array $source, int $clientId, string $name): array
    {
        $sourceId = (int) $source['id'];
        ['id' => $newId, 'slug' => $slug] = SiteRepository::create([
            'client_id' => $clientId, 'name' => $name, 'slug' => $name, 'business_type' => $source['business_type'],
            'website_type' => $source['website_type'], 'package' => $source['package'], 'status' => 'draft',
        ]);

        try {
            // 1. Media: every file of the library, old id → new id
            $mediaMap = [];
            foreach (MediaRepository::map($sourceId) as $id => $m) {
                $mediaMap[$id] = MediaRepository::copyToSite($m, $newId);
            }
            $remap = function (mixed $data) use ($mediaMap): mixed {
                $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $json = (string) preg_replace_callback('/"media:(\d+)"/', fn ($m) => isset($mediaMap[(int) $m[1]]) ? '"media:' . $mediaMap[(int) $m[1]] . '"' : '""', $json);
                return json_decode($json, true);
            };

            DB::transaction(function () use ($source, $sourceId, $newId, $remap) {
                $snap = VersionRepository::snapshot($sourceId);

                // 2. Design + settings (the copy starts without tracking IDs or verification codes; a blueprint sample marker is kept, the texts are still samples)
                DB::update('sites', ['theme_json' => json_encode($remap(SiteRepository::theme($source)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => $newId]);
                $settings = $remap(SiteRepository::settings($source));
                foreach (['ga4', 'gtm', 'pixel', 'google_verify', 'bing_verify', 'head_code', 'body_code'] as $k) {
                    unset($settings['seo'][$k]);
                }
                if (isset($settings['publish'])) {
                    $settings['publish']['base_path'] = '/';
                }
                SiteRepository::saveSettings($newId, $settings);

                // 3. Business info
                $info = $snap['info'];
                if ($info) {
                    unset($info['site_id'], $info['updated_at']);
                    foreach (['logo', 'logo_dark', 'favicon'] as $k) {
                        $info[$k] = $remap($info[$k] ?? null) ?: null;
                    }
                    DB::update('site_info', $info, ['site_id' => $newId]);
                }

                // 4. Categories, items
                $catMap = [];
                foreach ($snap['categories'] as $c) {
                    $old = (int) $c['id'];
                    unset($c['id'], $c['created_at'], $c['updated_at']);
                    $c['site_id'] = $newId;
                    $c['parent_id'] = null;
                    if (array_key_exists('image', $c)) {
                        $c['image'] = $remap($c['image']) ?: null;
                    }
                    $catMap[$old] = DB::insert('item_categories', $c);
                }
                foreach ($snap['items'] as $i) {
                    unset($i['id'], $i['created_at'], $i['updated_at']);
                    $i['site_id'] = $newId;
                    $i['category_id'] = $i['category_id'] ? ($catMap[(int) $i['category_id']] ?? null) : null;
                    $images = $remap(json_decode((string) ($i['images_json'] ?? ''), true) ?: []);
                    $images = array_values(array_filter($images));
                    $i['images_json'] = json_encode($images, JSON_UNESCAPED_SLASHES);
                    $i['image_id'] = isset($images[0]) ? Engine\UrlRules::mediaId((string) $images[0]) : null;
                    $i['extra_json'] = json_encode((object) $remap(json_decode((string) ($i['extra_json'] ?? ''), true) ?: []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    DB::insert('items', $i);
                }

                // 5. Pages and sections (items fields point at the new category ids)
                DB::delete('pages', ['site_id' => $newId]); // the defaults a new site gets
                $registry = SectionRegistry::instance();
                $form = new SchemaForm();
                $pageMap = [];
                $blockMap = []; // global blocks of the source → the copy's own
                foreach ($snap['pages'] as $p) {
                    $old = (int) $p['id'];
                    unset($p['id'], $p['created_at'], $p['updated_at']);
                    $p['site_id'] = $newId;
                    $pageMap[$old] = DB::insert('pages', $p);
                }
                foreach ($snap['sections'] as $s) {
                    unset($s['id'], $s['created_at'], $s['updated_at']);
                    $s['page_id'] = $pageMap[(int) $s['page_id']] ?? null;
                    if ($s['page_id'] === null) {
                        continue;
                    }
                    $content = $remap(json_decode((string) ($s['content_json'] ?? ''), true) ?: []);
                    if ($def = $registry->get((string) $s['type'])) {
                        $content = Blueprint::mapFields($def['fields'], $form->normalize($def['fields'], $content), function (string $type, mixed $v) use ($catMap) {
                            if ($type === 'items' && is_array($v) && ($v['category'] ?? '') !== '') {
                                $v['category'] = (string) ($catMap[(int) $v['category']] ?? '');
                            }
                            return $v;
                        });
                    }
                    $s['content_json'] = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $s['style_json'] = json_encode($remap(json_decode((string) ($s['style_json'] ?? ''), true) ?: []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($s['global_block_id'] !== null) {
                        $old = (int) $s['global_block_id'];
                        if (!isset($blockMap[$old]) && ($block = GlobalBlockRepository::find($sourceId, $old))) {
                            $blockMap[$old] = DB::insert('global_blocks', ['site_id' => $newId, 'name' => $block['name'], 'type' => $s['type'], 'variant' => $s['variant'],
                                'content_json' => $s['content_json'], 'style_json' => $s['style_json'], 'custom_css' => $s['custom_css'] ?? null, 'is_enabled' => 1]);
                        }
                        $s['global_block_id'] = $blockMap[$old] ?? null;
                    }
                    DB::insert('sections', $s);
                }
            });

            // 6. Favicons are files made from the favicon image
            $from = APP_ROOT . "/uploads/site-{$sourceId}/favicon";
            if (is_dir($from)) {
                @mkdir(APP_ROOT . "/uploads/site-{$newId}/favicon", 0775, true);
                foreach (glob($from . '/*.png') ?: [] as $file) {
                    copy($file, APP_ROOT . "/uploads/site-{$newId}/favicon/" . basename($file));
                }
            }
        } catch (Throwable $e) {
            SiteRepository::delete($newId); // no half copies
            throw $e;
        }
        return ['id' => $newId, 'slug' => $slug, 'media' => count($mediaMap)];
    }
}
