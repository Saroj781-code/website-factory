<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\ItemTypes;
use Engine\Money;
use Engine\SchemaForm;

// Import items from CSV / Excel: upload → map columns → dry run (preview) → import → summary.
// GET:  upload form | step=map | step=preview | step=done | action=errors (CSV) | action=template (CSV)
// POST: upload | map | import
// The uploaded rows live in cache/imports/{token}.json between steps (deleted after a day).

const IMPORT_DIR = APP_ROOT . '/cache/imports';
const PREVIEW_ROWS = 500;

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
Engine\Region::set(Engine\Region::of($site)); // prices in the site's currency
$types = ItemTypes::instance();
$type = query('type') ?: input('type');
$t = $types->get($type) ?? abort(404, 'Unknown item type.');
$columns = ItemCsv::columns($type);
$self = admin_url('items-import.php', ['site' => $siteId, 'type' => $type]);
$listUrl = admin_url('items.php', ['site' => $siteId, 'type' => $type]);
$form = new SchemaForm();

/** Stored import of this site/type by token, or back to the upload step. */
$load = function (string $token) use ($siteId, $type, $self): array {
    $file = IMPORT_DIR . "/{$token}.json";
    $data = preg_match('/^[a-f0-9]{32}$/', $token) && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($data) || (int) $data['site'] !== $siteId || $data['type'] !== $type) {
        flash('warning', 'That import has expired. Please upload the file again.');
        redirect($self);
    }
    return $data;
};
$store = function (string $token, array $data): void {
    file_put_contents(IMPORT_DIR . "/{$token}.json", json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
};

/**
 * Dry run: what would happen to every row. Nothing is written.
 * @return array<int, array{row:int, status:string, name:string, messages:string[], dup_id:?int, save:?array, new_category:string}>
 */
$analyze = function (array $data) use ($siteId, $type, $form, $columns): array {
    $categoryOptions = ItemCategoryRepository::options($siteId, $type);
    $normCats = array_map([ItemCsv::class, 'norm'], $categoryOptions);
    $checkLabels = ['price' => $columns['price'] ?? 'Price', 'discount_price' => $columns['discount_price'] ?? 'Discounted price',
                    'sku' => $columns['sku'] ?? 'SKU', 'category_id' => $columns['category'] ?? 'Category',
                    'images' => 'Images', 'cta_value' => 'Button link / phone'];
    $seen = [];
    $out = [];
    foreach ($data['rows'] as $n => $row) {
        $cells = [];
        foreach ($data['map'] as $i => $key) {
            if ($key !== '') {
                $cells[$key] = (string) ($row[$i] ?? '');
            }
        }
        $name = trim($cells['name'] ?? '');
        $sku = trim($cells['sku'] ?? '');
        $catText = trim($cells['category'] ?? '');
        $catId = $catText !== '' ? array_search(ItemCsv::norm($catText), $normCats, true) : null;
        $catId = $catId === false ? null : $catId;
        $isNewCat = $catText !== '' && $catId === null;

        // Same row twice in the file (same SKU, or same name + category)?
        $keys = array_filter([$sku !== '' ? 'sku:' . mb_strtolower($sku) : '', $name !== '' ? 'name:' . ItemCsv::norm($name) . '|' . ItemCsv::norm($catText) : '']);
        $earlier = null;
        foreach ($keys as $k) {
            $earlier ??= $seen[$k] ?? null;
            $seen[$k] ??= $n;
        }

        $dup = null;
        if ($name !== '' || $sku !== '') {
            $dup = $isNewCat
                ? ($sku !== '' ? ItemRepository::findDuplicate($siteId, $type, $sku, "\0", null) : null) // a new category has no items yet
                : ItemRepository::findDuplicate($siteId, $type, $sku, $name, $catId !== null ? (int) $catId : null);
        }

        $result = ['row' => (int) $n, 'status' => 'new', 'name' => $name, 'messages' => [], 'dup_id' => $dup ? (int) $dup['id'] : null, 'save' => null, 'new_category' => ''];
        if ($earlier !== null) {
            $result['status'] = 'error';
            $result['messages'][] = "Same item as row {$earlier} of the file.";
            $out[] = $result;
            continue;
        }
        if ($dup && $data['mode'] === 'skip') {
            $result['status'] = 'skip';
            $result['messages'][] = 'Already exists: “' . $dup['name'] . '” — skipped.';
            $out[] = $result;
            continue;
        }

        $base = $dup ? ItemForm::values($dup) : ItemForm::defaults($type);
        [$post, $extraPost, $problems] = ItemCsv::toInput($type, $cells, $base, $dup ? $dup['extra'] : [], $categoryOptions);
        [$values, $extra, $errors, $extraErrors] = ItemForm::clean($form, $type, $categoryOptions, $post, $extraPost);
        [$save, $more] = ItemForm::check($siteId, $type, $values, $extra, $dup ? (int) $dup['id'] : null);
        $messages = array_merge($problems, array_values($errors), array_values($extraErrors));
        foreach ($more as $key => $message) {
            $messages[] = (str_starts_with($key, 'extra.') ? '' : ($checkLabels[$key] ?? $key) . ': ') . $message;
        }
        $result['messages'] = array_values(array_unique($messages));
        if ($result['messages']) {
            $result['status'] = 'error';
        } else {
            $result['status'] = $dup ? 'update' : 'new';
            $result['save'] = $save;
            $result['new_category'] = (string) ($values['new_category'] ?? '');
        }
        $out[] = $result;
    }
    return $out;
};

$summary = function (array $results): array {
    $count = ['new' => 0, 'update' => 0, 'skip' => 0, 'error' => 0];
    $newCats = [];
    foreach ($results as $r) {
        $count[$r['status']]++;
        if ($r['new_category'] !== '') {
            $newCats[ItemCsv::norm($r['new_category'])] ??= $r['new_category'];
        }
    }
    return [$count, array_values($newCats)];
};

/** CSV download with a UTF-8 BOM (Excel shows Hindi correctly). */
$sendCsv = function (string $filename, array $header, iterable $rows): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($out, array_map(fn ($v) => ItemCsv::csvCell((string) $v), $row), ',', '"', '');
    }
    fclose($out);
    exit;
};

// ---------------------------------------------------------------------
// Downloads
// ---------------------------------------------------------------------
if (!is_post() && query('action') === 'template') {
    $sendCsv("{$type}-import-template.csv", array_keys($columns), []);
}
if (!is_post() && query('action') === 'errors') {
    $data = $load(query('token'));
    $results = $data['results'] ?? $analyze($data);
    $rows = [];
    foreach ($results as $r) {
        if ($r['status'] === 'error') {
            $rows[] = array_merge($data['rows'][$r['row']] ?? [], [$r['row'], implode(' ', $r['messages'])]);
        }
    }
    $sendCsv("{$type}-import-errors.csv", array_merge($data['headers'], ['File row', 'Error']), $rows);
}

// ---------------------------------------------------------------------
// POST
// ---------------------------------------------------------------------
if (is_post()) {
    csrf_verify();
    switch (input('action')) {
        case 'upload':
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                flash('danger', ($file['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
                    ? 'The file is too large (max 5 MB).' : 'Choose a CSV or Excel (.xlsx) file.');
                redirect($self);
            }
            if ($file['size'] > ItemCsv::MAX_BYTES) {
                flash('danger', 'The file is too large (max 5 MB).');
                redirect($self);
            }
            try {
                $parsed = ItemCsv::read($file['tmp_name'], (string) $file['name']);
            } catch (Throwable $e) {
                flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'Could not read the file.');
                redirect($self);
            }
            if (!is_dir(IMPORT_DIR)) {
                mkdir(IMPORT_DIR, 0775, true);
            }
            foreach (glob(IMPORT_DIR . '/*.json') ?: [] as $old) {
                if (filemtime($old) < time() - 86400) {
                    @unlink($old);
                }
            }
            $token = bin2hex(random_bytes(16));
            $store($token, [
                'site' => $siteId, 'type' => $type, 'file' => mb_substr(basename((string) $file['name']), 0, 150),
                'headers' => $parsed['headers'], 'rows' => $parsed['rows'],
                'map' => ItemCsv::guess($parsed['headers'], $type), 'mode' => 'skip',
            ]);
            redirect(admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'step' => 'map', 'token' => $token]));

        case 'map':
            $token = input('token');
            $data = $load($token);
            $map = [];
            $used = [];
            $problem = '';
            foreach (array_keys($data['headers']) as $i) {
                $key = (string) ($_POST['map'][$i] ?? '');
                if ($key !== '' && !isset($columns[$key])) {
                    $key = '';
                }
                if ($key !== '' && isset($used[$key])) {
                    $problem = "“{$columns[$key]}” is chosen for two columns — pick it once.";
                }
                $used[$key] = true;
                $map[$i] = $key;
            }
            if (!isset($used['name'])) {
                $problem = "Choose which column is the {$types->name($type, 'name')} — it is required.";
            }
            $data['map'] = $map;
            $data['mode'] = input('mode') === 'update' ? 'update' : 'skip';
            unset($data['results']);
            $store($token, $data);
            if ($problem !== '') {
                flash('danger', $problem);
                redirect(admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'step' => 'map', 'token' => $token]));
            }
            redirect(admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'step' => 'preview', 'token' => $token]));

        case 'import':
            $token = input('token');
            $data = $load($token);
            $results = $analyze($data);
            [$count] = $summary($results);
            if ($count['new'] + $count['update'] === 0) {
                flash('warning', 'Nothing to import.');
                redirect(admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'step' => 'preview', 'token' => $token]));
            }
            DB::transaction(function () use ($results, $siteId, $type) {
                foreach ($results as $r) {
                    if ($r['save'] === null) {
                        continue;
                    }
                    $save = $r['save'];
                    if ($r['new_category'] !== '') {
                        $save['category_id'] = ItemCategoryRepository::ensure($siteId, $type, $r['new_category']);
                    }
                    ItemRepository::save($siteId, $type, $save, $r['dup_id']);
                }
            });
            // Keep the results for the summary and the error-rows download (no save payloads).
            $data['results'] = array_map(fn ($r) => array_merge($r, ['save' => null]), $results);
            $data['done'] = $count;
            $store($token, $data);
            redirect(admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'step' => 'done', 'token' => $token]));

        default:
            abort(400, 'Unknown action.');
    }
}

// ---------------------------------------------------------------------
// Views
// ---------------------------------------------------------------------
$step = in_array(query('step'), ['map', 'preview', 'done'], true) ? query('step') : 'upload';
$token = query('token');
$data = $step !== 'upload' ? $load($token) : null;
if ($step === 'done' && !isset($data['done'])) {
    $step = 'preview';
}
$stepUrl = fn (string $s) => admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'step' => $s, 'token' => $token]);

$pageTitle = 'Import ' . mb_strtolower($t['plural']);
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
$siteTab = 'content';
require __DIR__ . '/partials/site_tabs.php';

$steps = ['upload' => '1. Upload', 'map' => '2. Match columns', 'preview' => '3. Check', 'done' => '4. Done'];
$badge = [
    'new'    => '<span class="badge text-bg-success">New</span>',
    'update' => '<span class="badge text-bg-primary">Update</span>',
    'skip'   => '<span class="badge text-bg-secondary">Skip</span>',
    'error'  => '<span class="badge text-bg-danger">Error</span>',
];
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e($listUrl) ?>"><i class="bi bi-arrow-left"></i> <?= e($t['plural']) ?></a>
    <h3 class="h6 mb-0">Import <?= e(mb_strtolower($t['plural'])) ?><?= $data ? ' — ' . e($data['file']) : '' ?></h3>
    <ol class="wf-steps ms-auto small mb-0 d-flex gap-3 list-unstyled">
        <?php foreach ($steps as $k => $label): ?>
            <li class="<?= $k === $step ? 'fw-semibold text-primary' : 'text-secondary' ?>"><?= e($label) ?></li>
        <?php endforeach; ?>
    </ol>
</div>

<?php if ($step === 'upload'): ?>
<div class="card shadow-sm" style="max-width: 760px">
    <div class="card-body">
        <form method="post" action="<?= e($self) ?>" enctype="multipart/form-data" class="mb-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="upload">
            <input type="hidden" name="MAX_FILE_SIZE" value="<?= ItemCsv::MAX_BYTES ?>">
            <label class="form-label fw-semibold" for="importFile">CSV or Excel file</label>
            <div class="d-flex gap-2">
                <input class="form-control" type="file" id="importFile" name="file" accept=".csv,.txt,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                <button class="btn btn-primary text-nowrap" type="submit"><i class="bi bi-upload"></i> Upload</button>
            </div>
            <div class="form-text">Max 5 MB and <?= number_format(ItemCsv::MAX_ROWS) ?> rows. First row = column names. UTF-8, Excel “Unicode text” and comma / semicolon / tab separated files all work. Nothing is saved until you confirm on step 3.</div>
        </form>
        <h4 class="h6">Columns you can use</h4>
        <p class="small text-secondary mb-2">Any column names work — you match them on the next step. Only <strong><?= e($types->name($type, 'name')) ?></strong> is required.
            New category names are created automatically. Prices like <code>₹1,499</code>, <code>Rs. 250</code> or <code>1,00,000</code> are fine.</p>
        <div class="d-flex flex-wrap gap-1 mb-3">
            <?php foreach ($columns as $key => $label): ?><span class="badge text-bg-light border"><?= e($label) ?></span><?php endforeach; ?>
        </div>
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'action' => 'template'])) ?>"><i class="bi bi-filetype-csv"></i> Download empty template</a>
        <a class="btn btn-sm btn-link" href="<?= e(admin_url('items.php', ['site' => $siteId, 'type' => $type, 'action' => 'export'])) ?>">or export current <?= e(mb_strtolower($t['plural'])) ?> (same columns)</a>
    </div>
</div>

<?php elseif ($step === 'map'): ?>
<form method="post" action="<?= e($self) ?>" class="card shadow-sm" style="max-width: 1000px">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="map">
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <div class="card-body">
        <p class="small text-secondary"><?= count($data['rows']) ?> data rows found. Match each column of your file to a field (guessed automatically — please check), or ignore it.</p>
        <div class="table-responsive">
            <table class="table table-sm wf-import-map">
                <thead><tr><th>Column in your file</th><th>Example values</th><th style="width: 260px">Import as</th></tr></thead>
                <tbody>
                <?php foreach ($data['headers'] as $i => $header):
                    $samples = [];
                    foreach ($data['rows'] as $row) {
                        if (($row[$i] ?? '') !== '' && count($samples) < 3) {
                            $samples[] = mb_strimwidth((string) $row[$i], 0, 40, '…');
                        }
                    }
                ?>
                    <tr>
                        <td class="fw-semibold"><?= e($header) ?></td>
                        <td class="small text-secondary"><?= e(implode(' · ', $samples)) ?: '<em>empty</em>' ?></td>
                        <td>
                            <select name="map[<?= (int) $i ?>]" class="form-select form-select-sm<?= ($data['map'][$i] ?? '') === '' ? ' text-secondary' : '' ?>" aria-label="Import <?= e($header) ?> as">
                                <?= select_options(['' => '— Ignore this column —'] + $columns, $data['map'][$i] ?? '') ?>
                            </select>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <fieldset class="mb-2">
            <legend class="form-label fw-semibold fs-6 mb-1">When an item already exists <span class="fw-normal small text-secondary">(same SKU, or same name in the same category)</span></legend>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="mode" id="modeSkip" value="skip"<?= $data['mode'] !== 'update' ? ' checked' : '' ?>>
                <label class="form-check-label" for="modeSkip">Skip it (keep what is already there)</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="mode" id="modeUpdate" value="update"<?= $data['mode'] === 'update' ? ' checked' : '' ?>>
                <label class="form-check-label" for="modeUpdate">Update it with the file's values (columns you ignore stay unchanged)</label>
            </div>
        </fieldset>
    </div>
    <div class="card-footer bg-body d-flex gap-2">
        <button class="btn btn-primary" type="submit">Check rows <i class="bi bi-arrow-right"></i></button>
        <a class="btn btn-link" href="<?= e($self) ?>">Upload a different file</a>
    </div>
</form>

<?php elseif ($step === 'preview'):
    $results = $analyze($data);
    [$count, $newCats] = $summary($results);
    $toImport = $count['new'] + $count['update'];
    // Errors first, then the rest in file order.
    usort($results, fn ($a, $b) => [$a['status'] !== 'error', $a['row']] <=> [$b['status'] !== 'error', $b['row']]);
    $catNames = ItemCategoryRepository::options($siteId, $type);
?>
<div class="d-flex flex-wrap gap-2 mb-3">
    <?php foreach (['new' => 'will be added', 'update' => 'will be updated', 'skip' => 'already exist (skipped)', 'error' => 'have errors (not imported)'] as $k => $label): ?>
        <div class="card shadow-sm"><div class="card-body py-2 px-3"><?= $badge[$k] ?> <strong class="ms-1"><?= $count[$k] ?></strong> <span class="small text-secondary"><?= e($label) ?></span></div></div>
    <?php endforeach; ?>
</div>
<?php if ($newCats): ?>
    <div class="alert alert-info py-2 small"><i class="bi bi-tags"></i> New categories will be created: <strong><?= e(implode(', ', $newCats)) ?></strong></div>
<?php endif; ?>

<form method="post" action="<?= e($self) ?>" class="d-flex flex-wrap gap-2 mb-3" data-confirm="Import <?= $toImport ?> row(s) now?" data-confirm-class="btn-primary" data-confirm-button="Import">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="import">
    <input type="hidden" name="token" value="<?= e($token) ?>">
    <button class="btn btn-primary" type="submit"<?= $toImport ? '' : ' disabled' ?>><i class="bi bi-check2-all"></i> Import <?= $toImport ?> row(s)</button>
    <?php if ($count['error']): ?>
        <a class="btn btn-outline-danger" href="<?= e(admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'action' => 'errors', 'token' => $token])) ?>"><i class="bi bi-download"></i> Download <?= $count['error'] ?> error row(s) as CSV</a>
    <?php endif; ?>
    <a class="btn btn-outline-secondary" href="<?= e($stepUrl('map')) ?>"><i class="bi bi-arrow-left"></i> Change column matching</a>
</form>

<div class="card shadow-sm">
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 wf-import-preview">
            <thead class="table-light"><tr><th>Row</th><th>Result</th><th><?= e($types->name($type, 'name')) ?></th><th>Details</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($results, 0, PREVIEW_ROWS) as $r): ?>
                <tr class="<?= $r['status'] === 'error' ? 'table-danger' : '' ?>">
                    <td class="text-secondary"><?= (int) $r['row'] ?></td>
                    <td><?= $badge[$r['status']] ?></td>
                    <td class="fw-semibold"><?= e($r['name']) ?: '<em class="text-secondary">(empty)</em>' ?></td>
                    <td class="small">
                        <?php if ($r['messages']): ?>
                            <?= e(implode(' ', $r['messages'])) ?>
                        <?php elseif ($r['save']): $s = $r['save']; ?>
                            <?php if ($s['price'] !== null): ?><?= e(Money::inr($s['discount_price'] ?? $s['price'])) ?><?php if ($s['discount_price'] !== null): ?> <s class="text-secondary"><?= e(Money::inr($s['price'])) ?></s><?php endif; ?> · <?php endif; ?>
                            <?= e($r['new_category'] !== '' ? $r['new_category'] . ' (new)' : $catNames[$s['category_id'] ?? 0] ?? '') ?>
                            <?php if ($s['status'] !== 'active'): ?> · <?= e(ItemTypes::STATUSES[$s['status']]) ?><?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php if (count($results) > PREVIEW_ROWS): ?>
    <div class="form-text">Showing the first <?= PREVIEW_ROWS ?> of <?= count($results) ?> rows (errors first). All rows are imported.</div>
<?php endif; ?>

<?php else: /* done */
    $count = $data['done'];
?>
<div class="card shadow-sm" style="max-width: 760px">
    <div class="card-body">
        <h4 class="h5"><i class="bi bi-check-circle text-success"></i> Import finished</h4>
        <ul class="mb-3">
            <li><strong><?= (int) $count['new'] ?></strong> added</li>
            <li><strong><?= (int) $count['update'] ?></strong> updated</li>
            <li><strong><?= (int) $count['skip'] ?></strong> skipped (already existed)</li>
            <li><strong><?= (int) $count['error'] ?></strong> not imported because of errors</li>
        </ul>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-primary" href="<?= e($listUrl) ?>">View <?= e(mb_strtolower($t['plural'])) ?></a>
            <?php if ($count['error']): ?>
                <a class="btn btn-outline-danger" href="<?= e(admin_url('items-import.php', ['site' => $siteId, 'type' => $type, 'action' => 'errors', 'token' => $token])) ?>"><i class="bi bi-download"></i> Download error rows (fix and import again)</a>
            <?php endif; ?>
            <a class="btn btn-outline-secondary" href="<?= e($self) ?>">Import another file</a>
        </div>
    </div>
</div>
<?php endif; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
