<?php
/**
 * Admin layout — top half. Expects:
 * @var string $pageTitle
 * @var string $activeNav  key from $navItems below
 */
$admin = current_admin();
$navItems = [
    'dashboard' => ['Dashboard', 'bi-speedometer2', admin_url(), true],
    'clients'   => ['Clients', 'bi-people', admin_url('clients.php'), true],
    'sites'     => ['Sites', 'bi-globe2', admin_url('sites.php'), true],
    'prospects' => ['Prospects', 'bi-binoculars', admin_url('prospects.php'), true],
    'blueprints' => ['Blueprints', 'bi-bookmarks', admin_url('blueprints.php'), true],
    'blocks'     => ['Saved blocks', 'bi-bookmark-plus', admin_url('blocks.php'), true],
    'leads'     => ['Leads', 'bi-inbox', admin_url('coming-soon.php', ['m' => 'leads']), false],
    'payments'  => ['Payments', 'bi-cash-coin', admin_url('coming-soon.php', ['m' => 'payments']), false],
    'renewals'  => ['Renewals', 'bi-arrow-repeat', admin_url('coming-soon.php', ['m' => 'renewals']), false],
    'settings'  => ['Settings', 'bi-gear', admin_url('settings.php'), true],
];
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> · Website Factory</title>
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/font/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('admin/admin.css')) ?>">
</head>
<body>
<div class="d-flex">
    <div class="wf-sidebar bg-dark">
        <aside class="offcanvas-lg offcanvas-start" data-bs-theme="dark" tabindex="-1" id="wfSidebar" aria-labelledby="wfSidebarLabel">
            <div class="offcanvas-header border-bottom border-secondary-subtle">
                <span class="offcanvas-title fw-semibold text-white" id="wfSidebarLabel"><i class="bi bi-boxes me-2"></i>Website Factory</span>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#wfSidebar" aria-label="Close"></button>
            </div>
            <div class="offcanvas-body d-flex flex-column w-100 p-0">
                <a href="<?= e(admin_url()) ?>" class="wf-brand d-none d-lg-flex text-white text-decoration-none">
                    <i class="bi bi-boxes"></i><span>Website Factory</span>
                </a>
                <nav class="nav flex-column wf-nav p-2">
                    <?php foreach ($navItems as $key => [$label, $icon, $href, $enabled]): ?>
                        <a class="nav-link<?= $key === $activeNav ? ' active' : '' ?><?= $enabled ? '' : ' is-soon' ?>"
                           href="<?= e($href) ?>"<?= $key === $activeNav ? ' aria-current="page"' : '' ?>>
                            <i class="bi <?= e($icon) ?>"></i>
                            <span><?= e($label) ?></span>
                            <?php if (!$enabled): ?><span class="badge text-bg-secondary ms-auto">Soon</span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
            </div>
        </aside>
    </div>

    <div class="wf-main flex-grow-1 d-flex flex-column min-vh-100">
        <header class="wf-topbar bg-body border-bottom d-flex align-items-center gap-2 px-3">
            <button class="btn btn-outline-secondary btn-sm d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#wfSidebar" aria-controls="wfSidebar" aria-label="Open menu">
                <i class="bi bi-list fs-5"></i>
            </button>
            <h1 class="h5 mb-0 text-truncate"><?= e($pageTitle) ?></h1>
            <div class="dropdown ms-auto">
                <button class="btn btn-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <i class="bi bi-person-circle"></i> <span class="d-none d-sm-inline"><?= e($admin['name'] ?? '') ?></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><span class="dropdown-item-text small text-secondary"><?= e($admin['email'] ?? '') ?></span></li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <form method="post" action="<?= e(admin_url('logout.php')) ?>">
                            <?= csrf_field() ?>
                            <button type="submit" class="dropdown-item"><i class="bi bi-box-arrow-right me-1"></i> Log out</button>
                        </form>
                    </li>
                </ul>
            </div>
        </header>

        <main class="flex-grow-1 p-3 p-lg-4">
            <?php require __DIR__ . '/flash.php'; ?>
