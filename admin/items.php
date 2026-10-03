<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\ItemTypes;
use Engine\Money;
use Engine\SchemaForm;

// Content tab: items of one site (services, products, menu …), one item type at a time.
// GET:  list | action=new | action=edit&id= | action=export (CSV)
// POST: save | duplicate | delete | bulk | reorder (JSON) | cat_add | cat_rename | cat_image | cat_delete | cat_reorder (JSON)

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
Engine\Region::set(Engine\Region::of($site)); // prices in the site's currency
$types = ItemTypes::instance();
if (!$types->all()) {
    abort(500, 'No item types found in blueprints/item-types.');
}
$type = query('type') ?: input('type') ?: (string) array_key_first($types->all());
$t = $types->get($type) ?? abort(404, 'Unknown item type.');
$uses = fn (string $f) => $types->uses($type, $f);

/** URL of this tab for the current type, plus query values. */
$urlFor = fn (array $q = []) => admin_url('items.php', array_filter(['site' => $siteId, 'type' => $type] + $q, fn ($v) => $v !== null && $v !== ''));
$self = $urlFor();
$form = (new SchemaForm(rtrim(BASE_URL, '/')))->withMediaThumbs(MediaRepository::thumbMap($siteId));
$categoryOptions = ItemCategoryRepository::options($siteId, $type);

/** Item of this site and type, or 404. */
$ownItem = function (int $id) use ($siteId, $type): array {
    $item = ItemRepository::findForSite($siteId, $id);
    if (!$item || $item['type'] !== $type) {
        abort(404, 'Item not found.');
    }
    return $item;
};
/** Category of this site and type, or null. */
$ownCategory = function (int $id) use ($siteId, $type): ?array {
    $cat = ItemCategoryRepository::findForSite($siteId, $id);
    return $cat && $cat['type'] === $type ? $cat : null;
};
$return = safe_return(input('return'), $self);

$view = in_array(query('action'), ['new', 'edit'], true) ? query('action') : 'list';
$values = [];
$extra = [];
$errors = [];
$extraErrors = [];
$item = null;

// ---------------------------------------------------------------------
// CSV export
// ---------------------------------------------------------------------
if (!is_post() && query('action') === 'export') {
    $items = ItemRepository::listing($siteId, $type);
    $filename = $site['slug'] . '-' . $type . '-' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel opens UTF-8 (Hindi etc.) correctly
    fputcsv($out, array_keys(ItemCsv::columns($type)), ',', '"', '');
    foreach ($items as $i) {
        fputcsv($out, array_map([ItemCsv::class, 'csvCell'], ItemCsv::exportRow($type, $i, $categoryOptions)), ',', '"', '');
    }
    fclose($out);
    exit;
}

// ---------------------------------------------------------------------
// POST actions
// ---------------------------------------------------------------------
if (is_post()) {
    csrf_verify();
    $action = input('action');
    $ids = array_map('intval', (array) ($_POST['ids'] ?? []));

    switch ($action) {
        case 'reorder':
        case 'cat_reorder':
            try {
                $action === 'reorder' ? ItemRepository::reorder($siteId, $type, $ids) : ItemCategoryRepository::reorder($siteId, $type, $ids);
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            json_response(['ok' => true]);

        case 'save':
            $id = input_int('id') ?: null;
            if ($id) {
                $item = $ownItem($id);
            }
            [$values, $extra, $errors, $extraErrors] = ItemForm::clean($form, $type, $categoryOptions, (array) ($_POST['item'] ?? []), (array) ($_POST['extra'] ?? []));
            [$data, $more] = ItemForm::check($siteId, $type, $values, $extra, $id);
            foreach ($more as $key => $message) {
                str_starts_with($key, 'extra.') ? $extraErrors[substr($key, 6)] = $message : $errors[$key] ??= $message;
            }
            $seoValues = Engine\Seo::cleanEntry((array) ($_POST['seo'] ?? []));
            if (isset(Engine\ItemPresenter::SECTION_FOR_TYPE[$type])) {
                $data['seo'] = $seoValues;
            }
            if (!$errors && !$extraErrors) {
                if (($values['new_category'] ?? '') !== '') {
                    $data['category_id'] = ItemCategoryRepository::ensure($siteId, $type, $values['new_category']);
                }
                $savedId = ItemRepository::save($siteId, $type, $data, $id);
                flash('success', "{$t['label']} “{$data['name']}” saved.");
                redirect(match (input('then')) {
                    'new'  => $urlFor(['action' => 'new', 'category' => (string) ($data['category_id'] ?? '')]),
                    'stay' => $urlFor(['action' => 'edit', 'id' => $savedId]),
                    default => $return,
                });
            }
            $view = $id ? 'edit' : 'new';
            break; // re-render the form with errors

        case 'duplicate':
            $newId = ItemRepository::duplicate($ownItem(input_int('id')));
            flash('success', 'Copy created (hidden until you set it to Active).');
            redirect($urlFor(['action' => 'edit', 'id' => $newId]));

        case 'delete':
            $item = $ownItem(input_int('id'));
            ItemRepository::deleteMany($siteId, [(int) $item['id']]);
            flash('success', "“{$item['name']}” deleted.");
            redirect($return);

        case 'bulk':
            if (!$ids) {
                flash('warning', 'Select one or more items first.');
                redirect($return);
            }
            $n = count($ids);
            switch (input('bulk')) {
                case 'price':
                    $percent = input('percent');
                    $step = (int) input('round');
                    if (!is_numeric($percent) || (float) $percent == 0 || (float) $percent < -90 || (float) $percent > 500) {
                        flash('danger', 'Enter a percentage between -90 and 500 (for example 10 or -5).');
                    } elseif (!in_array($step, [0, 1, 5, 10], true)) {
                        flash('danger', 'Choose a rounding option.');
                    } else {
                        $changed = ItemRepository::changePrices($siteId, $ids, (float) $percent, $step);
                        flash('success', "Prices changed by {$percent}% on {$changed} item(s)" . ($changed < $n ? ' (items without a price were skipped)' : '') . '.');
                    }
                    break;
                case 'status':
                    $status = input('status');
                    if (!isset(ItemTypes::STATUSES[$status])) {
                        flash('danger', 'Choose a status.');
                        break;
                    }
                    ItemRepository::setStatus($siteId, $ids, $status);
                    flash('success', "{$n} item(s) set to " . ItemTypes::STATUSES[$status] . '.');
                    break;
                case 'category':
                    $catId = input_int('category_id') ?: null;
                    if ($catId !== null && !$ownCategory($catId)) {
                        flash('danger', 'Choose a category.');
                        break;
                    }
                    ItemRepository::setCategory($siteId, $ids, $catId);
                    flash('success', "{$n} item(s) moved to " . ($catId ? "“{$categoryOptions[$catId]}”" : 'Uncategorized') . '.');
                    break;
                case 'copy':
                    $target = input_int('target_site');
                    $targets = SiteRepository::otherOptions($siteId);
                    if (!isset($targets[$target])) {
                        flash('danger', 'Choose the site to copy to.');
                        break;
                    }
                    try {
                        $copied = ItemRepository::copyToSite($siteId, $ids, $target);
                        flash('success', "{$copied} item(s) copied to {$targets[$target]} (with their images and categories).");
                    } catch (RuntimeException $e) {
                        flash('danger', 'Copy stopped: ' . $e->getMessage());
                    }
                    break;
                case 'delete':
                    $deleted = ItemRepository::deleteMany($siteId, $ids);
                    flash('success', "{$deleted} item(s) deleted.");
                    break;
                default:
                    flash('warning', 'Choose what to do with the selected items.');
            }
            redirect($return);

        case 'cat_add':
        case 'cat_rename':
            $name = ItemCategoryRepository::cleanName(input('name'));
            $cat = $action === 'cat_rename' ? ($ownCategory(input_int('id')) ?? abort(404, 'Category not found.')) : null;
            $same = $name !== '' ? ItemCategoryRepository::findByName($siteId, $type, $name) : null;
            if ($name === '') {
                flash('danger', 'Category name is required.');
            } elseif ($same && (!$cat || (int) $same['id'] !== (int) $cat['id'])) {
                flash('danger', "A category “{$same['name']}” already exists.");
            } elseif ($cat) {
                ItemCategoryRepository::rename((int) $cat['id'], $name);
                flash('success', "Category renamed to “{$name}”.");
            } else {
                ItemCategoryRepository::create($siteId, $type, $name);
                flash('success', "Category “{$name}” added.");
            }
            redirect($urlFor(['cats' => '1']));

        case 'cat_image':
            $cat = $ownCategory(input_int('id')) ?? abort(404, 'Category not found.');
            $image = input('image');
            if ($image !== '' && (!Engine\UrlRules::isMediaRef($image) || !MediaRepository::findForSite($siteId, (int) Engine\UrlRules::mediaId($image)))) {
                flash('danger', 'Choose the category photo from this site’s Media library.');
            } else {
                ItemCategoryRepository::setImage((int) $cat['id'], $image);
                flash('success', $image !== '' ? "Photo set for “{$cat['name']}”." : "Photo removed from “{$cat['name']}”.");
            }
            redirect($urlFor(['cats' => '1']));

        case 'cat_delete':
            $cat = $ownCategory(input_int('id')) ?? abort(404, 'Category not found.');
            $count = (int) DB::value('SELECT COUNT(*) FROM items WHERE category_id = ?', [$cat['id']]);
            ItemCategoryRepository::delete((int) $cat['id']);
            flash('success', "Category “{$cat['name']}” deleted" . ($count ? " — its {$count} item(s) are now Uncategorized." : '.'));
            redirect($urlFor(['cats' => '1']));

        default:
            abort(400, 'Unknown action.');
    }
}

// ---------------------------------------------------------------------
// Data for the views
// ---------------------------------------------------------------------
if ($view === 'edit' && $item === null) {
    $item = $ownItem(query_int('id'));
}
if ($view !== 'list' && !is_post()) {
    if ($item) {
        $values = ItemForm::values($item);
        $extra = $item['extra'];
        $seoValues = Engine\Seo::entry($item['seo_json'] ?? null);
    } else {
        $values = ItemForm::defaults($type) + ['category_id' => isset($categoryOptions[query_int('category')]) ? (string) query_int('category') : ''];
    }
}

$filters = ['category' => query('category'), 'status' => query('status'), 'q' => query('q')];
if ($view === 'list') {
    $items = ItemRepository::listing($siteId, $type, $filters);
    $counts = ItemRepository::counts($siteId);
    $categories = ItemCategoryRepository::forSite($siteId, $type);
    $otherSites = SiteRepository::otherOptions($siteId);
    $thumbs = MediaRepository::thumbMap($siteId);
    $filtered = array_filter($filters, fn ($v) => $v !== '') !== [];
}

$pageTitle = $view === 'list' ? 'Content' : ($view === 'new' ? 'Add ' . mb_strtolower($t['label']) : 'Edit ' . mb_strtolower($t['label']));
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
$siteTab = 'content';
require __DIR__ . '/partials/site_tabs.php';

$statusBadge = function (string $status): string {
    $cls = ['active' => 'text-bg-success', 'hidden' => 'text-bg-secondary', 'out_of_stock' => 'text-bg-warning'][$status] ?? 'text-bg-light';
    return '<span class="badge ' . $cls . '">' . e(ItemTypes::STATUSES[$status] ?? $status) . '</span>';
};
?>

<?php if ($view === 'list'): ?>
<!-- ===================================================== LIST ===== -->
<ul class="nav nav-pills wf-type-pills mb-3">
    <?php foreach ($types->all() as $key => $tt): ?>
        <li class="nav-item">
            <a class="nav-link<?= $key === $type ? ' active' : '' ?>" href="<?= e(admin_url('items.php', ['site' => $siteId, 'type' => $key])) ?>">
                <i class="bi bi-<?= e($tt['icon']) ?>"></i> <?= e($tt['plural']) ?>
                <span class="badge rounded-pill <?= $key === $type ? 'text-bg-light' : 'text-bg-secondary' ?>"><?= (int) ($counts[$key] ?? 0) ?></span>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
    <form method="get" class="d-flex flex-wrap gap-2 align-items-center">
        <input type="hidden" name="site" value="<?= $siteId ?>">
        <input type="hidden" name="type" value="<?= e($type) ?>">
        <input type="search" name="q" value="<?= e($filters['q']) ?>" class="form-control form-control-sm" style="width: 200px" placeholder="Search name, SKU…" aria-label="Search">
        <?php if ($uses('category')): ?>
            <select name="category" class="form-select form-select-sm w-auto" aria-label="Category" data-autosubmit>
                <?= select_options(['' => 'All categories', 'none' => 'Uncategorized'] + $categoryOptions, $filters['category']) ?>
            </select>
        <?php endif; ?>
        <select name="status" class="form-select form-select-sm w-auto" aria-label="Status" data-autosubmit>
            <?= select_options(['' => 'Any status'] + ItemTypes::STATUSES, $filters['status']) ?>
        </select>
        <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-funnel"></i> Filter</button>
        <?php if ($filtered): ?><a class="btn btn-sm btn-link" href="<?= e($self) ?>">Clear</a><?php endif; ?>
    </form>
    <div class="ms-auto d-flex flex-wrap gap-1">
        <?php if ($uses('category')): ?>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#catModal"><i class="bi bi-tags"></i> Categories</button>
        <?php endif; ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('items-import.php', ['site' => $siteId, 'type' => $type])) ?>"><i class="bi bi-upload"></i> Import</a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= e($urlFor(['action' => 'export'])) ?>"><i class="bi bi-download"></i> Export CSV</a>
        <a class="btn btn-sm btn-primary" href="<?= e($urlFor(['action' => 'new', 'category' => ctype_digit($filters['category']) ? $filters['category'] : ''])) ?>"><i class="bi bi-plus-lg"></i> Add <?= e(mb_strtolower($t['label'])) ?></a>
    </div>
</div>

<?php if (!$items): ?>
    <div class="card shadow-sm"><div class="card-body text-center text-secondary py-5">
        <i class="bi bi-<?= e($t['icon']) ?> fs-1 d-block mb-2"></i>
        <?php if ($filtered): ?>
            No <?= e(mb_strtolower($t['plural'])) ?> match these filters.
        <?php else: ?>
            No <?= e(mb_strtolower($t['plural'])) ?> yet. Add them one by one, or import a CSV / Excel file.
        <?php endif; ?>
    </div></div>
<?php else: ?>
<form method="post" action="<?= e($self) ?>" id="bulkForm">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="bulk">
    <input type="hidden" name="return" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? $self)) ?>">

    <div class="wf-bulk-bar card card-body py-2 mb-2 d-none" data-bulk-bar>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <strong class="small"><span data-bulk-count>0</span> selected</strong>
            <select name="bulk" class="form-select form-select-sm w-auto" data-bulk-op aria-label="Bulk action">
                <option value="">Choose action…</option>
                <?php if ($uses('price')): ?><option value="price">Change prices by %</option><?php endif; ?>
                <option value="status">Set status</option>
                <?php if ($uses('category')): ?><option value="category">Move to category</option><?php endif; ?>
                <?php if ($otherSites): ?><option value="copy">Copy to another site</option><?php endif; ?>
                <option value="delete">Delete</option>
            </select>
            <span class="d-none d-flex gap-2 align-items-center" data-bulk-for="price">
                <input type="number" step="any" name="percent" class="form-control form-control-sm" style="width: 90px" placeholder="10" aria-label="Percent">
                <span class="small">%</span>
                <select name="round" class="form-select form-select-sm w-auto" aria-label="Rounding">
                    <option value="1">round to <?= e(Engine\Region::current()->currencyLabel()) ?> 1</option>
                    <option value="5">round to <?= e(Engine\Region::current()->currencyLabel()) ?> 5</option>
                    <option value="10">round to <?= e(Engine\Region::current()->currencyLabel()) ?> 10</option>
                    <option value="0">no rounding (paise)</option>
                </select>
                <span class="small text-secondary">use -5 to reduce</span>
            </span>
            <span class="d-none" data-bulk-for="status">
                <select name="status" class="form-select form-select-sm w-auto" aria-label="Status"><?= select_options(ItemTypes::STATUSES, 'active') ?></select>
            </span>
            <span class="d-none" data-bulk-for="category">
                <select name="category_id" class="form-select form-select-sm w-auto" aria-label="Category"><?= select_options(['' => '— Uncategorized —'] + $categoryOptions, '') ?></select>
            </span>
            <span class="d-none" data-bulk-for="copy">
                <select name="target_site" class="form-select form-select-sm w-auto" aria-label="Target site"><?= select_options($otherSites, null, 'Choose site…') ?></select>
            </span>
            <button type="submit" class="btn btn-sm btn-primary" data-bulk-apply>Apply</button>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 wf-items-table">
                <thead class="table-light">
                    <tr>
                        <th style="width: 2rem"><input type="checkbox" class="form-check-input" data-check-all aria-label="Select all"></th>
                        <th style="width: 2rem"></th>
                        <?php if ($uses('images')): ?><th style="width: 56px"></th><?php endif; ?>
                        <th><?= e($types->name($type, 'name')) ?></th>
                        <?php if ($uses('category')): ?><th><?= e($types->name($type, 'category')) ?></th><?php endif; ?>
                        <?php if ($uses('price')): ?><th class="text-end">Price</th><?php endif; ?>
                        <th>Status</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody data-items-sortable data-sort-url="<?= e($self) ?>">
                    <?php foreach ($items as $i):
                        $thumb = '';
                        if ($uses('images') && ($first = $i['images'][0] ?? '') !== '') {
                            $thumb = Engine\UrlRules::isMediaRef($first) ? ($thumbs[$first] ?? '') : $first;
                        }
                        $price = $i['price'];
                        $sale = $i['discount_price'];
                        $editUrl = $urlFor(['action' => 'edit', 'id' => $i['id']]);
                    ?>
                    <tr data-id="<?= (int) $i['id'] ?>">
                        <td><input type="checkbox" class="form-check-input" name="ids[]" value="<?= (int) $i['id'] ?>" data-check aria-label="Select <?= e($i['name']) ?>"></td>
                        <td class="wf-drag text-secondary" title="Drag to reorder"><i class="bi bi-grip-vertical"></i></td>
                        <?php if ($uses('images')): ?>
                            <td><?php if ($thumb !== ''): ?><img src="<?= e($thumb) ?>" alt="" class="wf-item-thumb" loading="lazy"><?php else: ?><span class="wf-item-thumb wf-item-thumb--empty"><i class="bi bi-image"></i></span><?php endif; ?></td>
                        <?php endif; ?>
                        <td>
                            <a href="<?= e($editUrl) ?>" class="fw-semibold text-decoration-none"><?= e($i['name']) ?></a>
                            <?php if ($i['is_featured']): ?><span class="badge text-bg-warning-subtle border border-warning-subtle text-warning-emphasis ms-1"><i class="bi bi-star-fill"></i> Featured</span><?php endif; ?>
                            <?php if ($i['sku']): ?><span class="small text-secondary ms-1"><?= e($i['sku']) ?></span><?php endif; ?>
                            <?php if ($i['short_description']): ?><div class="small text-secondary text-truncate" style="max-width: 420px"><?= e($i['short_description']) ?></div><?php endif; ?>
                        </td>
                        <?php if ($uses('category')): ?><td class="small"><?= e($i['category_name'] ?? '') ?: '<span class="text-secondary">—</span>' ?></td><?php endif; ?>
                        <?php if ($uses('price')): ?>
                            <td class="text-end text-nowrap">
                                <?php if ($sale !== null && $price !== null && (float) $sale < (float) $price): ?>
                                    <strong><?= e(Money::inr($sale)) ?></strong> <s class="small text-secondary"><?= e(Money::inr($price)) ?></s>
                                    <div class="small text-success"><?= Money::discountPercent($price, $sale) ?>% off</div>
                                <?php else: ?>
                                    <?= $price !== null || $sale !== null ? e(Money::inr($price ?? $sale)) : '<span class="text-secondary">—</span>' ?>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td><?= $statusBadge($i['status']) ?></td>
                        <td class="text-end text-nowrap">
                            <a class="btn btn-sm btn-outline-primary" href="<?= e($editUrl) ?>" title="Edit"><i class="bi bi-pencil"></i></a>
                            <button class="btn btn-sm btn-outline-secondary" type="submit" form="dupForm" name="id" value="<?= (int) $i['id'] ?>" title="Duplicate"><i class="bi bi-copy"></i></button>
                            <button class="btn btn-sm btn-outline-danger" type="button" data-delete-item="<?= (int) $i['id'] ?>" data-name="<?= e($i['name']) ?>" title="Delete"><i class="bi bi-trash"></i></button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="form-text"><?= count($items) ?> <?= e(mb_strtolower($t['plural'])) ?> shown. Drag <i class="bi bi-grip-vertical"></i> to change the order used by “Manual order” lists<?= $filtered ? ' (only the shown items swap places)' : '' ?>.</div>
</form>

<form method="post" action="<?= e($self) ?>" id="dupForm" class="d-none"><?= csrf_field() ?><input type="hidden" name="action" value="duplicate"></form>
<form method="post" action="<?= e($self) ?>" id="deleteForm" class="d-none" data-confirm="" data-confirm-button="Delete">
    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="">
    <input type="hidden" name="return" value="<?= e((string) ($_SERVER['REQUEST_URI'] ?? $self)) ?>">
</form>
<?php endif; ?>

<?php if ($uses('category')): ?>
<!-- Categories -->
<div class="modal fade" id="catModal" tabindex="-1" aria-labelledby="catModalTitle" aria-hidden="true"<?= query('cats') === '1' ? ' data-open' : '' ?>>
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="catModalTitle"><?= e($t['plural']) ?> categories</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form method="post" action="<?= e($self) ?>" class="d-flex gap-2 mb-3">
                    <?= csrf_field() ?><input type="hidden" name="action" value="cat_add">
                    <input type="text" name="name" class="form-control form-control-sm" maxlength="150" placeholder="New category, e.g. Starters" required aria-label="New category">
                    <button class="btn btn-sm btn-primary text-nowrap" type="submit"><i class="bi bi-plus-lg"></i> Add</button>
                </form>
                <?php if (!$categories): ?>
                    <p class="text-secondary small mb-0">No categories yet.</p>
                <?php else: ?>
                    <ul class="list-group" data-cats-sortable data-sort-url="<?= e($self) ?>">
                        <?php foreach ($categories as $c): ?>
                            <li class="list-group-item d-flex gap-2 align-items-center py-1" data-id="<?= (int) $c['id'] ?>">
                                <span class="wf-drag text-secondary" title="Drag to reorder"><i class="bi bi-grip-vertical"></i></span>
                                <form method="post" action="<?= e($self) ?>" class="d-flex gap-1 flex-grow-1">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="cat_rename"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                    <input type="text" name="name" value="<?= e($c['name']) ?>" class="form-control form-control-sm" maxlength="150" required aria-label="Category name">
                                    <button class="btn btn-sm btn-outline-secondary" type="submit" title="Rename"><i class="bi bi-check-lg"></i></button>
                                </form>
                                <?php $catImage = (string) ($c['image'] ?? ''); ?>
                                <form method="post" action="<?= e($self) ?>" class="d-flex gap-1 align-items-center" data-image-field data-cat-image>
                                    <?= csrf_field() ?><input type="hidden" name="action" value="cat_image"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                    <input type="hidden" name="image" value="<?= e($catImage) ?>" data-image-input>
                                    <img class="wf-thumb wf-thumb-sm<?= $catImage === '' ? ' d-none' : '' ?>" src="<?= e($thumbs[$catImage] ?? '') ?>" alt="" data-image-preview>
                                    <button class="btn btn-sm btn-outline-secondary" type="button" data-media-pick data-bs-dismiss="modal" title="Category photo — shown beside dishes without their own photo"><i class="bi bi-image"></i></button>
                                    <?php if ($catImage !== ''): ?><button class="btn btn-sm btn-outline-secondary" type="submit" name="image" value="" title="Remove photo"><i class="bi bi-x-lg"></i></button><?php endif; ?>
                                </form>
                                <span class="badge text-bg-light" title="Items"><?= (int) $c['item_count'] ?></span>
                                <form method="post" action="<?= e($self) ?>" data-confirm="Delete category “<?= e($c['name']) ?>”? Its <?= (int) $c['item_count'] ?> item(s) become Uncategorized (they are not deleted)." data-confirm-button="Delete">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="cat_delete"><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger" type="submit" title="Delete"><i class="bi bi-trash"></i></button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <div class="form-text">Drag to set the order categories appear on the website. <i class="bi bi-image"></i> sets a category photo: sections with “Show item photos” use it for items without their own photo.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php else: ?>
<!-- ===================================================== EDIT ===== -->
<?php
$groups = ItemForm::fields($type, $categoryOptions);
$extraFields = $types->extra($type);
?>
<div class="d-flex align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e($return) ?>"><i class="bi bi-arrow-left"></i> <?= e($t['plural']) ?></a>
    <h3 class="h6 mb-0"><?= $item ? e($item['name']) : 'New ' . e(mb_strtolower($t['label'])) ?></h3>
    <?php if ($item): ?>
        <form method="post" action="<?= e($self) ?>" class="ms-auto">
            <?= csrf_field() ?><input type="hidden" name="action" value="duplicate"><input type="hidden" name="id" value="<?= (int) $item['id'] ?>">
            <button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-copy"></i> Duplicate</button>
        </form>
    <?php endif; ?>
</div>
<?php if ($errors || $extraErrors): ?>
    <div class="alert alert-danger">Please fix the highlighted fields.</div>
<?php endif; ?>

<form method="post" action="<?= e($self) ?>" novalidate data-unsaved>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int) ($item['id'] ?? 0) ?>">
    <input type="hidden" name="return" value="<?= e($return) ?>">
    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card shadow-sm mb-3"><div class="card-body">
                <?= $form->render($groups['main'], $values, $errors, '', 'item') ?>
            </div></div>
            <?php if ($extraFields): ?>
                <div class="card shadow-sm mb-3">
                    <div class="card-header bg-body fw-semibold"><?= e($t['label']) ?> details</div>
                    <div class="card-body"><?= $form->render($extraFields, $extra, $extraErrors, '', 'extra') ?></div>
                </div>
            <?php endif; ?>
        </div>
        <div class="col-lg-4">
            <div class="card shadow-sm mb-3"><div class="card-body">
                <?= $form->render($groups['side'], $values, $errors, '', 'item') ?>
            </div></div>
            <?php if (isset(Engine\ItemPresenter::SECTION_FOR_TYPE[$type])):
                $publish = ExportRepository::settings($site)['detail'][$type];
                $seoSettings = SeoRepository::settings($site);
                $seoName = 'seo';
                $seoValues ??= Engine\Seo::entry(null);
                $seoImage = false;
                $itemName = (string) ($values['name'] ?? '') ?: 'Item name';
                $siteInfo = SiteRepository::info($siteId);
                $seoTitle = Engine\Seo::title($seoSettings['title_pattern'], ['page' => $itemName, 'site' => $site['name'],
                    'city' => trim((string) ($siteInfo['city'] ?? '')) ?: (string) ($siteInfo['client_city'] ?? ''), 'tagline' => (string) ($siteInfo['tagline'] ?? '')]);
                $seoDescription = Engine\Seo::excerpt((string) ($values['short'] ?? ''));
                $seoUrl = (Engine\Seo::siteUrl($site) ?: 'https://your-domain/') . $publish['segment'] . '/' . (($values['slug'] ?? '') ?: 'item-name') . '/';
            ?>
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-search"></i> SEO of the detail page</div>
                <div class="card-body">
                    <?php if (!$publish['on']): ?>
                        <div class="alert alert-secondary small py-2">Detail pages for <?= e(mb_strtolower($t['plural'])) ?> are off — switch them on in <a href="<?= e(admin_url('publish.php', ['site' => $siteId])) ?>">Publish</a>. The share image is the item’s first photo.</div>
                    <?php endif; ?>
                    <?php require __DIR__ . '/partials/seo_fields.php'; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2 mb-4 wf-sticky-actions">
        <button class="btn btn-primary" type="submit" name="then" value="list"><i class="bi bi-check-lg"></i> Save</button>
        <button class="btn btn-outline-primary" type="submit" name="then" value="new"><i class="bi bi-plus-lg"></i> Save &amp; add next</button>
        <button class="btn btn-outline-secondary" type="submit" name="then" value="stay">Save &amp; keep editing</button>
        <a class="btn btn-link" href="<?= e($return) ?>">Cancel</a>
    </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/partials/media_picker.php'; // item photos (edit) and category photos (list) ?>

<script src="<?= e(asset('vendor/sortablejs/Sortable.min.js')) ?>"></script>
<script src="<?= e(asset('admin/items.js')) ?>"></script>
<script src="<?= e(asset('admin/seo.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
