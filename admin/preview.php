<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login(); // preview is admin-only

use Engine\PreviewUrls;
use Engine\Renderer;

// Renders one page of a site exactly as the engine will export it.
// Framed by the section editor, so allow same-origin framing only.
//   ?site=5&page=about     a page          ?site=5&item=12     an item's detail page
//   ?site=5&notfound=1     the 404 page    &version=3          any of these from a saved version
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: frame-ancestors 'self'");
header('Cache-Control: no-store');

$site = SiteRepository::find(query_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];

// Data: the live rows, or a saved version (rendered without touching the live rows).
if ($versionId = query_int('version')) {
    $version = VersionRepository::find($siteId, $versionId) ?? abort(404, 'Version not found.');
    $data = VersionRepository::renderData($site, $version);
} else {
    $sections = [];
    foreach (PageRepository::forSite($siteId) as $p) {
        $sections[(int) $p['id']] = SectionRepository::forPage((int) $p['id']);
    }
    $data = [
        'site'       => $site,
        'info'       => SiteRepository::info($siteId),
        'pages'      => PageRepository::forSite($siteId),
        'sections'   => $sections,
        'items'      => ItemRepository::forSite($siteId),
        'categories' => ItemCategoryRepository::forSite($siteId),
    ];
}
$site = $data['site'];
$pages = $data['pages'];
if (!$pages) {
    abort(404, 'This site has no pages yet. Open the Pages tab and create them first.');
}

// Design tab: preview the unsaved theme draft kept in the session.
// Site elements tab: same for header/footer/element settings.
if (query('draft') === '1') {
    if (isset($_SESSION['theme_draft'][$siteId])) {
        $site['theme_json'] = json_encode($_SESSION['theme_draft'][$siteId]);
    }
    if (isset($_SESSION['settings_draft'][$siteId])) {
        $site['settings_json'] = json_encode($_SESSION['settings_draft'][$siteId]);
    }
}

$home = null;
foreach ($pages as $p) {
    if ($p['slug'] === PageRepository::HOME_SLUG) {
        $home = $p;
    }
}
$homeSections = $home ? ($data['sections'][(int) $home['id']] ?? []) : [];
$args = [ThemePresetRepository::layerFor(SiteRepository::theme($site)), MediaRepository::map($siteId), $data['items'], $data['categories']];
$renderer = Renderer::create(new PreviewUrls(base_url(), $siteId), 'preview');

if ($itemId = query_int('item')) {
    $item = null;
    foreach ($data['items'] as $i) {
        if ((int) $i['id'] === $itemId) {
            $item = $i;
        }
    }
    $item ?? abort(404, 'Item not found.');
    echo $renderer->renderItem($site, $data['info'], $pages, $homeSections, $item, ...$args);
    exit;
}
if (query('notfound') === '1') {
    echo $renderer->renderNotFound($site, $data['info'], $pages, $homeSections, ...$args);
    exit;
}

$slug = query('page', PageRepository::HOME_SLUG);
$page = null;
foreach ($pages as $p) {
    if ($p['slug'] === $slug) {
        $page = $p;
    }
}
$page ??= $slug === PageRepository::HOME_SLUG ? $pages[0] : abort(404, "Page \"{$slug}\" not found.");
echo $renderer->render($site, $data['info'], $pages, $page, $data['sections'][(int) $page['id']] ?? [], ...[...$args, $homeSections]);
