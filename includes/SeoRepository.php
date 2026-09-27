<?php
declare(strict_types=1);

use Engine\OgImage;
use Engine\Seo;
use Engine\UrlRules;

/**
 * SEO data of a site: settings (sites.settings_json → seo), page SEO (pages.seo_json) and the
 * generated share images (Engine\OgImage).
 */
final class SeoRepository
{
    public static function settings(array $site): array
    {
        return Seo::settings(SiteRepository::settings($site));
    }

    public static function save(int $siteId, array $seo): void
    {
        $site = SiteRepository::find($siteId);
        $settings = SiteRepository::settings($site);
        $settings['seo'] = $seo;
        SiteRepository::saveSettings($siteId, $settings);
    }

    public static function savePage(int $pageId, array $entry): void
    {
        DB::update('pages', ['seo_json' => json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => $pageId]);
    }

    /**
     * Make (or reuse) every share image the site needs:
     *   site      own image (cropped) or the automatic one
     *   page-{id} pages with their own share image
     *   item-{id} detail pages, from the item's first photo
     * Unused files are removed. @return array<string, string> key => file (relative to the app root)
     */
    public static function ogImages(array $site, array $data): array
    {
        $siteId = (int) $site['id'];
        $og = new OgImage(APP_ROOT);
        $seo = self::settings($site);
        $media = $data['media'];
        $out = [];

        if ($own = self::mediaFile($media, $seo['og_image'])) {
            $out['site'] = $og->crop($siteId, 'site', $own);
        } else {
            $theme = Engine\ThemeCompiler::instance()->resolve(SiteRepository::theme($site), $data['preset']);
            $info = $data['info'];
            $out['site'] = $og->auto($siteId, 'site', [
                'photo'    => self::homePhoto($data),
                'logo'     => self::mediaFile($media, (string) ($info['logo'] ?? ''), true),
                'title'    => (string) $site['name'],
                'subtitle' => trim((string) ($info['tagline'] ?? '')) ?: trim((string) ($info['city'] ?? '')),
                'color'    => (string) ($theme['tokens']['primary'] ?? '#334155'),
                'font'     => (string) ($theme['tokens']['font-heading'] ?? ''),
                'text'     => $seo['og_text'],
            ]);
        }
        foreach ($data['pages'] as $p) {
            if ($file = self::mediaFile($media, Seo::entry($p['seo_json'] ?? null)['og_image'])) {
                $out['page-' . $p['id']] = $og->crop($siteId, 'page-' . $p['id'], $file);
            }
        }
        $detail = Engine\Renderer::create(new Engine\ExportUrls(), 'export')->detailTypes($site);
        foreach ($data['items'] as $i) {
            if (isset($detail[$i['type']]) && $i['status'] !== 'hidden' && ($file = self::mediaFile($media, (string) ($i['images'][0] ?? '')))) {
                $out['item-' . $i['id']] = $og->crop($siteId, 'item-' . $i['id'], $file);
            }
        }
        $out = array_filter($out);
        $og->prune($siteId, array_keys($out));
        return $out;
    }

    /**
     * File of a media:ID image for GD: the 1600 variant (or the original when smaller / not WebP-able).
     * $raster: logos — SVG cannot be drawn.
     */
    public static function mediaFile(array $media, string $value, bool $raster = false): ?string
    {
        $id = UrlRules::mediaId($value);
        $m = $id ? ($media[$id] ?? null) : null;
        if (!$m) {
            return null;
        }
        $best = null;
        foreach ($m['variants'] ?? [] as $v) {
            if (empty($v['wide']) && (int) $v['w'] <= 1600 && (!$best || (int) $v['w'] > (int) $best['w'])) {
                $best = $v;
            }
        }
        $path = $best['path'] ?? $m['path'];
        if (!preg_match('/\.(jpe?g|png|webp|gif)$/i', $path)) {
            return null;
        }
        return is_file(APP_ROOT . '/' . $path) ? $path : null;
    }

    /** First library image of the home page's first sections (usually the hero photo). */
    private static function homePhoto(array $data): ?string
    {
        foreach ($data['pages'] as $p) {
            if ($p['slug'] !== 'home') {
                continue;
            }
            foreach ($data['sections'][(int) $p['id']] ?? [] as $s) {
                if (!(int) $s['is_enabled']) {
                    continue;
                }
                preg_match_all('/media:(\d+)/', (string) $s['content_json'] . ' ' . (string) ($s['style_json'] ?? ''), $m);
                foreach ($m[0] as $ref) {
                    if ($file = self::mediaFile($data['media'], $ref)) {
                        return $file;
                    }
                }
            }
        }
        return null;
    }
}
