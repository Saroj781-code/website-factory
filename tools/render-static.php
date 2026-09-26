<?php
declare(strict_types=1);

/**
 * Writes a static copy of a site (every published page + the files it uses) for local
 * checks such as Lighthouse. Read-only on the database. The seed of the Phase 5 exporter.
 *
 *   php tools/render-static.php <site-id> [output-dir]
 *
 * Default output: cache/static/{site-slug}/ — serve it with
 *   php -S localhost:8099 -t cache/static/{site-slug}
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
use Engine\StaticUrls;

$siteId = (int) ($argv[1] ?? 0);
$site = $siteId ? SiteRepository::find($siteId) : null;
if (!$site) {
    fwrite(STDERR, "Usage: php tools/render-static.php <site-id> [output-dir]\n");
    exit(1);
}
$out = rtrim($argv[2] ?? APP_ROOT . '/cache/static/' . $site['slug'], '/\\');
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    fwrite(STDERR, "Cannot create {$out}\n");
    exit(1);
}

$urls = new StaticUrls();
$renderer = Renderer::create($urls, 'export');
$pages = array_values(array_filter(PageRepository::forSite($siteId), fn ($p) => ($p['status'] ?? 'published') === 'published'));
$info = SiteRepository::info($siteId);
$layer = ThemePresetRepository::layerFor(SiteRepository::theme($site));
$media = MediaRepository::map($siteId);
$items = ItemRepository::forSite($siteId);
$categories = ItemCategoryRepository::forSite($siteId);

foreach ($pages as $page) {
    $html = $renderer->render($site, $info, $pages, $page, SectionRepository::forPage((int) $page['id']), $layer, $media, $items, $categories);
    file_put_contents("{$out}/" . $urls->page($page), $html);
    echo 'page  ', $urls->page($page), ' (', number_format(strlen($html)), " bytes)\n";
}

// Copy the files the pages use. The icon font's CSS loads its fonts relatively, so copy that folder.
$files = $urls->assets();
foreach ($files as $path) {
    if (str_ends_with($path, 'bootstrap-icons.min.css')) {
        foreach (glob(APP_ROOT . '/' . dirname($path) . '/fonts/*.woff2') ?: [] as $font) {
            $files[] = substr($font, strlen(APP_ROOT) + 1);
        }
    }
}
$bytes = 0;
foreach (array_unique($files) as $path) {
    $src = APP_ROOT . '/' . $path;
    if (str_contains($path, '..') || !is_file($src)) {
        echo "skip  {$path}\n";
        continue;
    }
    @mkdir(dirname("{$out}/{$path}"), 0775, true);
    copy($src, "{$out}/{$path}");
    $bytes += filesize($src);
}
echo count(array_unique($files)), ' files copied (', number_format($bytes), " bytes) to {$out}\n";
