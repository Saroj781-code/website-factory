<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Pages of one site. GET: list    POST: add | update | delete | create_defaults | reorder (JSON)

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
Engine\Region::set(Engine\Region::of($site)); // legal templates use the site's country
$self = admin_url('pages.php', ['site' => $siteId]);
$errors = [];
$addForm = ['title' => '', 'slug' => '', 'in_menu' => true];

/** Page of this site from POST "id", or 404. */
$ownPage = function () use ($siteId): array {
    $page = PageRepository::find(input_int('id'));
    if (!$page || (int) $page['site_id'] !== $siteId) {
        abort(404, 'Page not found.');
    }
    return $page;
};

if (is_post()) {
    csrf_verify();
    $action = input('action');

    switch ($action) {
        case 'reorder':
            $ids = array_map('intval', (array) ($_POST['ids'] ?? []));
            try {
                PageRepository::reorder($siteId, $ids);
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            json_response(['ok' => true]);

        case 'add':
            $addForm = ['title' => input('title'), 'slug' => input('slug'), 'in_menu' => input('in_menu') === '1'];
            $errors = Validator::validate($addForm, ['title' => 'required|max:200', 'slug' => 'max:100'], ['title' => 'Page title']);
            if (!$errors) {
                $id = PageRepository::create($siteId, $addForm['title'], $addForm['slug'] !== '' ? $addForm['slug'] : $addForm['title'], $addForm['in_menu']);
                $page = PageRepository::find($id);
                flash('success', "Page \"{$page['title']}\" added at /{$page['slug']}.");
                redirect($self);
            }
            break; // re-render with errors

        case 'update':
            $page = $ownPage();
            $title = input('title');
            $slug = input('slug');
            if ($title === '' || mb_strlen($title) > 200) {
                flash('danger', 'Page title is required (max 200 characters).');
                redirect($self);
            }
            $saved = PageRepository::update($page, $title, $slug !== '' ? $slug : $title, input('in_menu') === '1');
            $note = PageRepository::isHome($page) && $slug !== '' && $slug !== PageRepository::HOME_SLUG ? ' The home page slug always stays "home".' : '';
            flash('success', "Page \"{$title}\" saved (/{$saved}).{$note}");
            redirect($self);

        case 'delete':
            $page = $ownPage();
            if (PageRepository::isHome($page)) {
                flash('danger', 'The home page cannot be deleted.');
            } else {
                PageRepository::delete($page);
                flash('success', "Page \"{$page['title']}\" and its sections deleted.");
            }
            redirect($self);

        case 'create_legal':
            $keys = array_values(array_intersect(array_keys(Engine\LegalTemplates::PAGES), (array) ($_POST['legal'] ?? [])));
            $seo = SeoRepository::settings($site);
            $made = PageRepository::createLegal($site, $keys, $seo['ga4'] !== '' || $seo['gtm'] !== '' || $seo['pixel'] !== '');
            flash($made ? 'success' : 'info', $made
                ? 'Created: ' . implode(', ', $made) . '. They are linked in the footer — read them through and adjust to how the business really works.'
                : 'Nothing to create — tick a page that does not exist yet.');
            redirect($self . '#legal');

        case 'create_defaults':
            $count = PageRepository::createDefaults($siteId, $site['website_type']);
            flash($count ? 'success' : 'info', $count
                ? "{$count} default page(s) created for a " . Options::label(Options::WEBSITE_TYPES, $site['website_type']) . ' site.'
                : 'All default pages already exist.');
            redirect($self);

        default:
            abort(400, 'Unknown action.');
    }
}

$pages = PageRepository::forSite($siteId);
$defaults = Engine\DefaultPages::for($site['website_type']);
$existingSlugs = array_column($pages, 'slug');
$missingDefaults = array_filter($defaults, fn ($p) => !in_array($p['slug'], $existingSlugs, true));
$legal = PageRepository::legal($siteId);

$pageTitle = 'Pages';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';

$siteTab = 'pages';
require __DIR__ . '/partials/site_tabs.php';
?>
<div class="row g-3">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-header bg-body d-flex align-items-center gap-2">
                <span class="fw-semibold">Pages (<?= count($pages) ?>)</span>
                <span class="text-secondary small d-none d-md-inline">Drag <i class="bi bi-grip-vertical"></i> to change menu order</span>
                <?php if ($missingDefaults): ?>
                    <form method="post" action="<?= e($self) ?>" class="ms-auto">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="create_defaults">
                        <button class="btn btn-sm btn-outline-primary" type="submit" title="<?= e(implode(', ', array_column($missingDefaults, 'title'))) ?>">
                            <i class="bi bi-magic"></i> Create default pages
                        </button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if (!$pages): ?>
                <div class="card-body text-secondary">
                    No pages yet. Use <strong>Create default pages</strong> to add the standard pages for a
                    <?= e(Options::label(Options::WEBSITE_TYPES, $site['website_type'])) ?> site.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0 align-middle">
                        <thead>
                        <tr>
                            <th style="width: 2rem"></th>
                            <th>Page</th>
                            <th class="d-none d-md-table-cell">In menu</th>
                            <th class="d-none d-md-table-cell text-center">Sections</th>
                            <th class="text-end">Actions</th>
                        </tr>
                        </thead>
                        <tbody data-sortable data-sort-url="<?= e($self) ?>">
                        <?php foreach ($pages as $p): $isHome = PageRepository::isHome($p); ?>
                            <tr data-id="<?= (int) $p['id'] ?>">
                                <td class="text-secondary wf-drag" title="Drag to reorder"><i class="bi bi-grip-vertical"></i></td>
                                <td>
                                    <a class="fw-semibold" href="<?= e(admin_url('editor.php', ['page' => $p['id']])) ?>"><?= e($p['title']) ?></a>
                                    <?php if ($isHome): ?><span class="badge text-bg-primary">Home</span><?php endif; ?>
                                    <div class="small text-secondary font-monospace">/<?= e($p['slug']) ?><?= $isHome ? ' → index.html' : '' ?></div>
                                </td>
                                <td class="d-none d-md-table-cell">
                                    <?= (int) $p['in_menu'] ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-dash-circle text-secondary"></i>' ?>
                                </td>
                                <td class="d-none d-md-table-cell text-center"><?= (int) $p['section_count'] ?></td>
                                <td>
                                    <div class="wf-actions">
                                        <a class="btn btn-sm btn-primary" href="<?= e(admin_url('editor.php', ['page' => $p['id']])) ?>"><i class="bi bi-layout-text-window"></i> <span class="d-none d-md-inline">Sections</span></a>
                                        <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('preview.php', ['site' => $siteId, 'page' => $p['slug']])) ?>" target="_blank" rel="noopener" title="Preview"><i class="bi bi-eye"></i></a>
                                        <button type="button" class="btn btn-sm btn-outline-primary" title="Settings"
                                                data-bs-toggle="modal" data-bs-target="#pageModal"
                                                data-page-id="<?= (int) $p['id'] ?>" data-page-title="<?= e($p['title']) ?>"
                                                data-page-slug="<?= e($p['slug']) ?>" data-page-menu="<?= (int) $p['in_menu'] ?>"
                                                data-page-home="<?= $isHome ? '1' : '0' ?>">
                                            <i class="bi bi-gear"></i>
                                        </button>
                                        <?php if (!$isHome): ?>
                                            <?= post_button($self, 'delete', (int) $p['id'], '<i class="bi bi-trash"></i>', 'Delete', 'btn-outline-danger', $self,
                                                "Delete page \"{$p['title']}\" and all its sections? This cannot be undone.") ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-lg-4">
        <form class="card shadow-sm" method="post" action="<?= e($self) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <div class="card-header bg-body fw-semibold">Add page</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label" for="add-title">Title <span class="text-danger">*</span></label>
                    <input class="form-control<?= invalid($errors, 'title') ?>" id="add-title" name="title" value="<?= e($addForm['title']) ?>" maxlength="200" data-slug-source required>
                    <?= field_error($errors, 'title') ?>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="add-slug">Slug</label>
                    <input class="form-control font-monospace<?= invalid($errors, 'slug') ?>" id="add-slug" name="slug" value="<?= e($addForm['slug']) ?>" maxlength="100" data-slug-target>
                    <div class="form-text text-primary d-none" data-slug-hint><i class="bi bi-info-circle"></i> Slug save karne par automatically banega.</div>
                    <?= field_error($errors, 'slug') ?>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="add-menu" name="in_menu" value="1"<?= $addForm['in_menu'] ? ' checked' : '' ?>>
                    <label class="form-check-label" for="add-menu">Show in menu</label>
                </div>
                <button class="btn btn-primary" type="submit"><i class="bi bi-plus-lg"></i> Add page</button>
            </div>
        </form>

        <form class="card shadow-sm mt-3" id="legal" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_legal">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-shield-check"></i> Legal pages</div>
            <div class="card-body">
                <p class="small text-secondary">Made from a template with this business’s details, linked in the footer (not in the menu). A starting point — read and adjust; it is not legal advice.</p>
                <?php foreach (Engine\LegalTemplates::PAGES as $key => [$title, $slug]): $exists = isset($legal[$key]); ?>
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="legal-<?= $key ?>" name="legal[]" value="<?= $key ?>"<?= $exists ? ' disabled' : (($key !== 'refund' || in_array($site['business_type'], Engine\LegalTemplates::REFUND_DEFAULT, true)) ? ' checked' : '') ?>>
                        <label class="form-check-label" for="legal-<?= $key ?>"><?= e($title) ?>
                            <span class="small text-secondary font-monospace">/<?= e($slug) ?>/</span>
                            <?php if ($exists): ?><span class="badge text-bg-success">exists</span><?php endif; ?>
                        </label>
                    </div>
                <?php endforeach; ?>
                <?php if (count($legal) < count(Engine\LegalTemplates::PAGES)): ?>
                    <button class="btn btn-outline-primary mt-2" type="submit"><i class="bi bi-file-earmark-plus"></i> Create selected</button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- Page settings -->
<div class="modal fade" id="pageModal" tabindex="-1" aria-labelledby="pageModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" value="">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="pageModalTitle">Page settings</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="pm-title">Title</label>
                    <input class="form-control" id="pm-title" name="title" maxlength="200" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="pm-slug">Slug</label>
                    <input class="form-control font-monospace" id="pm-slug" name="slug" maxlength="100">
                    <div class="form-text" data-home-note>The home page slug is fixed ("home" → index.html).</div>
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="pm-menu" name="in_menu" value="1">
                    <label class="form-check-label" for="pm-menu">Show in menu</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<script src="<?= e(asset('vendor/sortablejs/Sortable.min.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
