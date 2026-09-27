<?php
declare(strict_types=1);

/**
 * Makes the "Add section" thumbnails: sections/{type}/previews/{variant}.png (480×300).
 * Every type × variant is rendered with a real site's data (its Business info, media,
 * Content tab and theme), screenshotted with headless Chrome and scaled down with GD.
 *
 *   php tools/section-previews.php <sample-site-id> [type]
 *
 * Needs a static server for the site copy (see tools/render-static.php):
 *   php -S localhost:8099 -t cache/static/{site-slug} tools/static-server.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/config.php';
date_default_timezone_set(APP_TIMEZONE);
require APP_ROOT . '/vendor/autoload.php';
require APP_ROOT . '/includes/db.php';
require APP_ROOT . '/includes/helpers.php';
foreach (['SiteRepository', 'PageRepository', 'SectionRepository', 'ThemePresetRepository', 'MediaRepository', 'ItemCategoryRepository', 'ItemRepository'] as $repo) {
    require APP_ROOT . "/includes/{$repo}.php";
}

use Engine\Renderer;
use Engine\SchemaForm;
use Engine\SectionRegistry;
use Engine\ExportUrls;

const CHROME = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
define('SERVER', getenv('WF_PREVIEW_SERVER') ?: 'http://localhost:8099'); // where the static copy is served

$siteId = (int) ($argv[1] ?? 0);
$only = (string) ($argv[2] ?? '');
$site = $siteId ? SiteRepository::find($siteId) : null;
if (!$site || !is_file(CHROME)) {
    fwrite(STDERR, "Usage: php tools/section-previews.php <site-id> [type]   (needs Chrome at " . CHROME . ")\n");
    exit(1);
}
$root = APP_ROOT . '/cache/static/' . $site['slug'];
if (!is_dir($root)) {
    fwrite(STDERR, "Run php tools/render-static.php {$siteId} first, and start the static server.\n");
    exit(1);
}

$registry = SectionRegistry::instance();
$form = new SchemaForm();
$pages = PageRepository::forSite($siteId);
$home = $pages[0];
$info = SiteRepository::info($siteId);
$layer = ThemePresetRepository::layerFor(SiteRepository::theme($site));
$media = MediaRepository::map($siteId);
$items = ItemRepository::forSite($siteId);
$categories = ItemCategoryRepository::forSite($siteId);
$refs = array_map(fn ($id) => "media:{$id}", array_keys($media));

// Content per type: the site's own section of that type if it has one, else schema defaults
// with sample images and "Content tab" as the source.
$existing = [];
foreach (SectionRepository::forSite($siteId) as $row) {
    $existing[$row['type']] ??= json_decode((string) $row['content_json'], true) ?: [];
}
$samples = [
    'hero'    => ['image' => $refs[0] ?? '', 'images' => array_slice($refs, 3, 3), 'slides' => array_map(fn ($r) => ['image' => $r, 'heading' => '', 'text' => ''], array_slice($refs, 0, 3))],
    'gallery' => ['images' => array_slice($refs, 1, 10)],
    'cta'     => ['image' => $refs[2] ?? ''],
];

// Every library image (all sizes) must be in the static copy, not just those its pages use.
foreach ($media as $m) {
    foreach (array_merge([$m['path']], array_column($m['variants'], 'path')) as $p) {
        if (str_starts_with($p, 'uploads/') && !is_file("{$root}/{$p}")) {
            @mkdir(dirname("{$root}/{$p}"), 0775, true);
            copy(APP_ROOT . "/{$p}", "{$root}/{$p}");
        }
    }
}

$tmp = "{$root}/_previews";
@mkdir($tmp, 0775, true);
$urls = ExportUrls::atDepth(1); // previews live in _previews/
$renderer = Renderer::create($urls, 'export');
$made = 0;
foreach ($registry->all() as $type => $def) {
    if ($only !== '' && $type !== $only) {
        continue;
    }
    foreach (array_keys($def['variants']) as $variant) {
        $content = array_merge($form->defaults($def['fields']), $existing[$type] ?? [], $samples[$type] ?? []);
        // Sections that can use the Content tab show it when the site has such items.
        if (isset($content['source']) && !isset($existing[$type])) {
            foreach ($def['fields'] as $f) {
                if ($f['type'] === 'items' && array_filter($items, fn ($i) => $i['type'] === $f['item_type'])) {
                    $content['source'] = 'library';
                }
            }
        }
        $section = ['id' => 1, 'type' => $type, 'variant' => $variant, 'is_enabled' => 1, 'content_json' => json_encode($content), 'style_json' => null];
        $html = $renderer->render($site, $info, [$home], $home, [$section], $layer, $media, $items, $categories);
        // Only the section: no header/footer/floating buttons, animations off.
        $html = preg_replace('#<header[^>]*data-site-header.*?</header>#s', '', $html);
        $html = preg_replace('#<footer.*?</footer>#s', '', $html);
        $html = str_replace('</head>', '<style>.float-actions,.bottom-bar,.back-to-top,.holiday-banner,.announce{display:none!important}*{animation:none!important;transition:none!important}.reveal{opacity:1!important;transform:none!important}</style></head>', $html);
        $file = "{$type}-{$variant}.html";
        // Headless screenshots don't always trigger lazy loading: load every image up front.
        file_put_contents("{$tmp}/{$file}", str_replace([' loading="lazy"', ' decoding="async"'], '', $html));

        $png = "{$tmp}/{$type}-{$variant}.png";
        @unlink($png);
        $cmd = '"' . CHROME . '" --headless=new --disable-gpu --hide-scrollbars --window-size=1280,800 --virtual-time-budget=8000'
            . ' --screenshot=' . escapeshellarg($png) . ' ' . escapeshellarg(SERVER . "/_previews/{$file}");
        exec($cmd . ' 2>&1', $out, $code);
        if (!is_file($png)) {
            echo "FAIL {$type}/{$variant}\n";
            continue;
        }
        // 1280×800 → 480×300
        $src = imagecreatefrompng($png);
        $dst = imagecreatetruecolor(480, 300);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, 480, 300, 1280, 800);
        @mkdir(APP_ROOT . "/sections/{$type}/previews", 0775, true);
        imagepng($dst, APP_ROOT . "/sections/{$type}/previews/{$variant}.png", 9);
        echo "ok   {$type}/{$variant}\n";
        $made++;
    }
}
echo "{$made} previews written.\n";
