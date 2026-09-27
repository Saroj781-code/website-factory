<?php
declare(strict_types=1);

/**
 * Builds a static copy of a site with the real exporter (Engine\Exporter) and runs the export
 * checks — without saving a version or an export record. Handy for Lighthouse and quick checks.
 *
 *   php tools/render-static.php <site-id> [output-dir]
 *
 * Default output: cache/static/{site-slug}/ — serve it like normal hosting with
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
foreach (['SiteRepository', 'PageRepository', 'SectionRepository', 'ThemePresetRepository', 'MediaRepository', 'ItemCategoryRepository', 'ItemRepository', 'VersionRepository', 'ExportRepository', 'RedirectRepository', 'SeoRepository'] as $repo) {
    require APP_ROOT . "/includes/{$repo}.php";
}

$siteId = (int) ($argv[1] ?? 0);
$site = $siteId ? SiteRepository::find($siteId) : null;
if (!$site) {
    fwrite(STDERR, "Usage: php tools/render-static.php <site-id> [output-dir]\n");
    exit(1);
}
$out = rtrim($argv[2] ?? APP_ROOT . '/cache/static/' . $site['slug'], '/\\');

$m = ExportRepository::buildOnly($site, $out);
foreach ($m['log'] as $line) {
    echo "  {$line}\n";
}
$r = $m['report'];
printf("%d page(s), %d file(s), %s MB → %s\n", $r['stats']['pages'], $r['stats']['files'], number_format($r['stats']['bytes'] / 1048576, 2), $out);
printf("check: %d error(s), %d warning(s)\n", count($r['errors']), count($r['warnings']));
foreach (array_merge(array_map(fn ($e) => ['ERROR', $e], $r['errors']), array_map(fn ($w) => ['warn ', $w], $r['warnings'])) as [$kind, $x]) {
    echo "  {$kind} {$x['file']}: {$x['message']}\n";
}
