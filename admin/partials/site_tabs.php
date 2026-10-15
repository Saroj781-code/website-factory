<?php
/**
 * Header + tabs shared by the site screens (Details, Business info, Pages).
 * @var array  $site         sites row
 * @var string $siteTab      details | info | pages
 * @var string $siteActions  optional trusted HTML shown on the right (buttons)
 */
$siteId = (int) $site['id'];
$tabs = [
    'details' => ['Details', 'bi-sliders', admin_url('sites.php', ['action' => 'edit', 'id' => $siteId])],
    'info'    => ['Business info', 'bi-shop', admin_url('site-info.php', ['site' => $siteId])],
    'pages'   => ['Pages', 'bi-files', admin_url('pages.php', ['site' => $siteId])],
    'content' => ['Content', 'bi-card-list', admin_url('items.php', ['site' => $siteId])],
    'design'  => ['Design', 'bi-palette', admin_url('design.php', ['site' => $siteId])],
    'elements' => ['Header & footer', 'bi-layout-three-columns', admin_url('site-elements.php', ['site' => $siteId])],
    'media'    => ['Media', 'bi-images', admin_url('media.php', ['site' => $siteId])],
    'documents' => ['Documents', 'bi-file-earmark-pdf', admin_url('documents.php', ['site' => $siteId])],
    'seo'      => ['SEO', 'bi-search', admin_url('seo.php', ['site' => $siteId])],
    'publish'  => ['Publish', 'bi-rocket-takeoff', admin_url('publish.php', ['site' => $siteId])],
];
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('sites.php')) ?>"><i class="bi bi-arrow-left"></i> Sites</a>
    <h2 class="h5 mb-0 text-truncate"><?= e($site['name']) ?></h2>
    <?= status_badge($site['status']) ?>
    <?php if (!empty($site['archived_at'])): ?><?= archived_badge() ?><?php endif; ?>
    <div class="ms-auto d-flex flex-wrap gap-1">
        <a class="btn btn-sm btn-outline-primary" href="<?= e(admin_url('preview.php', ['site' => $siteId])) ?>" target="_blank" rel="noopener">
            <i class="bi bi-eye"></i> <span class="d-none d-md-inline">Preview</span>
        </a>
        <?= $siteActions ?? '' ?>
    </div>
</div>
<ul class="nav nav-tabs mb-3">
    <?php foreach ($tabs as $key => [$label, $icon, $href]): ?>
        <li class="nav-item">
            <a class="nav-link<?= $key === $siteTab ? ' active' : '' ?>" href="<?= e($href) ?>"<?= $key === $siteTab ? ' aria-current="page"' : '' ?>>
                <i class="bi <?= $icon ?>"></i> <?= e($label) ?>
            </a>
        </li>
    <?php endforeach; ?>
</ul>
