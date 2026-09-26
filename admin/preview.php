<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login(); // preview is admin-only

use Engine\PreviewUrls;
use Engine\Renderer;

// Renders one page of a site exactly as the engine will export it.
// Framed by the section editor, so allow same-origin framing only.
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: frame-ancestors 'self'");
header('Cache-Control: no-store');

$site = SiteRepository::find(query_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
$pages = PageRepository::forSite($siteId);
if (!$pages) {
    abort(404, 'This site has no pages yet. Open the Pages tab and create them first.');
}

$slug = query('page', PageRepository::HOME_SLUG);
$page = PageRepository::findBySlug($siteId, $slug)
    ?? ($slug === PageRepository::HOME_SLUG ? $pages[0] : abort(404, "Page \"{$slug}\" not found."));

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

$renderer = Renderer::create(new PreviewUrls(BASE_URL, $siteId), 'preview');
echo $renderer->render(
    $site,
    SiteRepository::info($siteId),
    $pages,
    $page,
    SectionRepository::forPage((int) $page['id']),
    ThemePresetRepository::layerFor(SiteRepository::theme($site)),
    MediaRepository::map($siteId),
    ItemRepository::forSite($siteId),
    ItemCategoryRepository::forSite($siteId)
);
