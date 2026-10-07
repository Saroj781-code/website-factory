<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Import prospects from CSV / Excel: upload → map columns → preview (dry run) → import.
// GET:  upload form | step=map&token= | step=preview&token=
// POST: upload | map | import
// The uploaded rows live in cache/imports/p-{token}.json between the steps (deleted after a day).

const PROSPECT_IMPORT_DIR = APP_ROOT . '/cache/imports';

$self = admin_url('prospects-import.php');
$listUrl = admin_url('prospects.php');
if (!ProspectRepository::ready()) {
    flash('danger', 'Run database/migrations/011_prospects.sql in phpMyAdmin first.');
    redirect($listUrl);
}

$file = fn (string $token) => PROSPECT_IMPORT_DIR . '/p-' . $token . '.json';
$load = function (string $token) use ($file, $self): array {
    $data = preg_match('/^[a-f0-9]{32}$/', $token) && is_file($file($token)) ? json_decode((string) file_get_contents($file($token)), true) : null;
    if (!is_array($data)) {
        flash('danger', 'That import is no longer there — upload the file again.');
        redirect($self);
    }
    return $data;
};
$store = fn (string $token, array $data) => file_put_contents($file($token), json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);

if (is_post()) {
    csrf_verify();
    set_time_limit(300);
    switch (input('action')) {
        case 'upload':
            $upload = $_FILES['file'] ?? null;
            if (!is_array($upload) || ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name']) || $upload['size'] > ItemCsv::MAX_BYTES) {
                flash('danger', 'Choose a CSV or Excel (.xlsx) file, at most 5 MB.');
                redirect($self);
            }
            try {
                $parsed = ItemCsv::read($upload['tmp_name'], (string) $upload['name']);
            } catch (Throwable $e) {
                flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'Could not read the file.');
                redirect($self);
            }
            if (!is_dir(PROSPECT_IMPORT_DIR)) {
                mkdir(PROSPECT_IMPORT_DIR, 0775, true);
            }
            foreach (glob(PROSPECT_IMPORT_DIR . '/p-*.json') ?: [] as $old) {
                if (filemtime($old) < time() - 86400) {
                    @unlink($old);
                }
            }
            $token = bin2hex(random_bytes(16));
            $store($token, ['file' => mb_substr(basename((string) $upload['name']), 0, 150), 'headers' => $parsed['headers'], 'rows' => $parsed['rows'],
                            'map' => ProspectImport::guess($parsed['headers']), 'mode' => 'skip', 'country' => 'IN']);
            redirect(admin_url('prospects-import.php', ['step' => 'map', 'token' => $token]));

        case 'map':
            $token = input('token');
            $data = $load($token);
            $map = [];
            $used = [];
            $problem = '';
            foreach (array_keys($data['headers']) as $i) {
                $field = (string) ($_POST['map'][$i] ?? '');
                $field = isset(ProspectImport::COLUMNS[$field]) ? $field : '';
                if ($field !== '' && isset($used[$field])) {
                    $problem = '“' . ProspectImport::COLUMNS[$field] . '” is chosen for two columns — pick it once.';
                }
                $used[$field] = true;
                $map[$i] = $field;
            }
            if (!in_array('name', $map, true)) {
                $problem = 'Choose the column that holds the business name.';
            }
            $data['map'] = $map;
            $data['mode'] = input('mode') === 'update' ? 'update' : 'skip';
            $data['country'] = isset(ProspectImport::COUNTRIES[input('country')]) ? input('country') : 'IN';
            $store($token, $data);
            if ($problem !== '') {
                flash('danger', $problem);
                redirect(admin_url('prospects-import.php', ['step' => 'map', 'token' => $token]));
            }
            redirect(admin_url('prospects-import.php', ['step' => 'preview', 'token' => $token]));

        case 'import':
            $token = input('token');
            $data = $load($token);
            $count = ProspectImport::run(ProspectImport::analyze($data['rows'], $data['map'], $data['mode'], (string) ($data['country'] ?? 'IN')), (string) $data['file']);
            @unlink($file($token));
            flash('success', "Import of “{$data['file']}” done: {$count['new']} new, {$count['updated']} updated, {$count['skipped']} skipped"
                . ($count['dnc'] ? ", {$count['dnc']} kept as Do not contact" : '') . ($count['errors'] ? ", {$count['errors']} rows with errors left out" : '') . '.');
            redirect($listUrl);

        default:
            abort(400, 'Unknown action.');
    }
}

$step = query('step', 'upload');
$token = query('token');
$data = $step !== 'upload' ? $load($token) : null;
$lines = $step === 'preview' ? ProspectImport::analyze($data['rows'], $data['map'], $data['mode'], (string) ($data['country'] ?? 'IN')) : [];
$hasCountryColumn = $data ? in_array('country', $data['map'], true) : false;
$tally = array_count_values(array_column($lines, 'action')) + ['new' => 0, 'update' => 0, 'skip' => 0, 'dnc' => 0, 'error' => 0];
$labels = array_count_values(array_map(fn ($l) => $l['clean']['score_label'] ?? '', array_filter($lines, fn ($l) => in_array($l['action'], ['new', 'update'], true))));
$blueprintNames = array_column(BlueprintRepository::all(), 'name', 'key');

$pageTitle = 'Import prospects';
$activeNav = 'prospects';
require __DIR__ . '/partials/header.php';
?>
<div class="d-flex align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e($listUrl) ?>"><i class="bi bi-arrow-left"></i> Prospects</a>
    <span class="small text-secondary">1 Upload → 2 Match columns → 3 Check → Import</span>
</div>

<?php if ($step === 'upload'): ?>
<div class="row g-3">
    <div class="col-lg-6">
        <form class="card shadow-sm" method="post" action="<?= e($self) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?><input type="hidden" name="action" value="upload">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-upload"></i> Upload a file</div>
            <div class="card-body">
                <input class="form-control mb-2" type="file" name="file" accept=".csv,.xlsx,.txt" required>
                <div class="form-text mb-3">CSV or Excel (.xlsx), first row = column names, up to <?= number_format(ProspectImport::MAX_ROWS) ?> rows, 5 MB.</div>
                <button class="btn btn-primary" type="submit">Continue</button>
            </div>
        </form>
    </div>
    <div class="col-lg-6">
        <div class="card shadow-sm">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-info-circle"></i> What happens</div>
            <div class="card-body small">
                <ul class="mb-0 ps-3">
                    <li>An export of your scraper tool maps itself: <code>name, category, phone, whatsapp, address, city, rating, reviews_count, website, maps_url, place_id, lat, lng, social_links, extra_phones</code>.</li>
                    <li>No website but a Facebook / Instagram page in <code>social_links</code>: that page is kept as the website and scores as “only a social page”. Other phone numbers go into the notes.</li>
                    <li>A business that is already a prospect (same place id, same phone, or same name in the same city) is skipped or updated — you choose. An update never changes its stage, notes or “Do not contact”.</li>
                    <li>Every row gets a score and, from its category, a blueprint. You see all of it before anything is saved.</li>
                    <li>A business that asked not to be contacted stays “Do not contact”, even when it was deleted here since.</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<?php elseif ($step === 'map'): ?>
<form class="card shadow-sm" method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="map"><input type="hidden" name="token" value="<?= e($token) ?>">
    <div class="card-header bg-body fw-semibold">Match columns — <?= e($data['file']) ?> <span class="fw-normal text-secondary small">(<?= count($data['rows']) ?> rows)</span></div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead class="table-light"><tr><th>Column in the file</th><th>First values</th><th style="width: 16rem">Goes to</th></tr></thead>
            <tbody>
            <?php foreach ($data['headers'] as $i => $h): $samples = array_slice(array_filter(array_map(fn ($r) => trim((string) ($r[$i] ?? '')), array_slice($data['rows'], 0, 30)), fn ($v) => $v !== ''), 0, 2); ?>
                <tr>
                    <td class="fw-semibold"><?= e((string) $h) ?></td>
                    <td class="small text-secondary text-truncate" style="max-width: 320px"><?= e(mb_strimwidth(implode('  ·  ', $samples), 0, 90, '…')) ?></td>
                    <td><select class="form-select form-select-sm" name="map[<?= (int) $i ?>]" aria-label="Field for <?= e((string) $h) ?>"><?= select_options(ProspectImport::COLUMNS, $data['map'][$i] ?? '', '— not imported —') ?></select></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-body border-top">
        <div class="mb-3" style="max-width: 26rem">
            <label class="form-label" for="imp-country">Default country</label>
            <select class="form-select" id="imp-country" name="country"><?= select_options(ProspectImport::COUNTRIES, (string) ($data['country'] ?? 'IN')) ?></select>
            <div class="form-text">For rows without a country<?= $hasCountryColumn ? '' : ' — this file has no country column, so it is used for every row' ?>. It decides the phone format and, for restaurants, the Gulf blueprint.</div>
        </div>
        <div class="mb-3">
            <div class="form-label">A business that is already a prospect</div>
            <div class="form-check"><input class="form-check-input" type="radio" name="mode" id="mode-skip" value="skip"<?= $data['mode'] !== 'update' ? ' checked' : '' ?>><label class="form-check-label" for="mode-skip">Skip it</label></div>
            <div class="form-check"><input class="form-check-input" type="radio" name="mode" id="mode-update" value="update"<?= $data['mode'] === 'update' ? ' checked' : '' ?>><label class="form-check-label" for="mode-update">Update its details from the file (stage, notes and “Do not contact” stay)</label></div>
        </div>
        <button class="btn btn-primary" type="submit">Check the rows</button>
    </div>
</form>

<?php else: ?>
<div class="card shadow-sm mb-3">
    <div class="card-body d-flex flex-wrap align-items-center gap-3">
        <div><span class="fs-4 fw-semibold text-success"><?= $tally['new'] ?></span> new</div>
        <div><span class="fs-4 fw-semibold text-primary"><?= $tally['update'] ?></span> to update</div>
        <div><span class="fs-4 fw-semibold text-secondary"><?= $tally['skip'] ?></span> skipped</div>
        <?php if ($tally['dnc']): ?><div><span class="fs-4 fw-semibold text-danger"><?= $tally['dnc'] ?></span> do not contact</div><?php endif; ?>
        <?php if ($tally['error']): ?><div><span class="fs-4 fw-semibold text-danger"><?= $tally['error'] ?></span> with errors (left out)</div><?php endif; ?>
        <div class="small">Default country: <strong><?= e(ProspectImport::COUNTRIES[$data['country'] ?? 'IN']) ?></strong><?= $hasCountryColumn ? ' <span class="text-secondary">(rows without one)</span>' : ' <span class="text-secondary">(all rows)</span>' ?></div>
        <div class="small text-secondary">
            <?php foreach (ProspectRules::LABELS as $k => $label): if (!empty($labels[$k])): ?><span class="badge text-bg-<?= ProspectRules::LABEL_COLORS[$k] ?> border"><?= e($label) ?> <?= (int) $labels[$k] ?></span> <?php endif; endforeach; ?>
        </div>
        <form method="post" action="<?= e($self) ?>" class="ms-auto d-flex gap-2">
            <?= csrf_field() ?><input type="hidden" name="action" value="import"><input type="hidden" name="token" value="<?= e($token) ?>">
            <a class="btn btn-outline-secondary" href="<?= e(admin_url('prospects-import.php', ['step' => 'map', 'token' => $token])) ?>">Back</a>
            <button class="btn btn-primary" type="submit"<?= $tally['new'] + $tally['update'] + $tally['dnc'] === 0 ? ' disabled' : '' ?>><i class="bi bi-check2-circle"></i> Import</button>
        </form>
    </div>
</div>
<div class="card shadow-sm">
    <div class="card-header bg-body fw-semibold">Rows of <?= e($data['file']) ?> <span class="fw-normal small text-secondary">(first 300 shown)</span></div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light"><tr><th>Row</th><th>Will be</th><th>Business</th><th>City</th><th>Phone</th><th>Website</th><th>Rating</th><th>Score</th><th>Blueprint</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($lines, 0, 300) as $l): $c = $l['clean']; $kind = ProspectRules::websiteKind((string) ($c['website'] ?? '')); ?>
                <tr<?= $l['action'] === 'error' ? ' class="table-danger"' : ($l['action'] === 'skip' ? ' class="text-secondary"' : '') ?>>
                    <td><?= (int) $l['row'] ?></td>
                    <td class="text-nowrap"><span class="badge text-bg-<?= ['new' => 'success', 'update' => 'primary', 'skip' => 'secondary', 'dnc' => 'danger', 'error' => 'danger'][$l['action']] ?>"><?= e(['new' => 'New', 'update' => 'Update', 'skip' => 'Skip', 'dnc' => 'Do not contact', 'error' => 'Error'][$l['action']]) ?></span>
                        <?php if ($l['why'] !== ''): ?><div class="text-secondary" style="max-width: 220px; white-space: normal"><?= e($l['why']) ?></div><?php endif; ?></td>
                    <td><?= e((string) $c['name']) ?><div class="text-secondary"><?= e((string) ($c['category'] ?? '')) ?></div></td>
                    <td><?= e((string) ($c['city'] ?? '')) ?> <span class="badge text-bg-light border"><?= e($c['country']) ?></span></td>
                    <td class="text-nowrap"><?= e((string) ($c['phone'] ?? '—')) ?></td>
                    <td><?= $kind === 'none' ? '<span class="text-success">none</span>' : ($kind === 'social' ? '<span class="text-warning-emphasis">social / listing</span>' : 'own site') ?></td>
                    <td class="text-nowrap"><?= $c['rating'] !== null ? e($c['rating']) . ' (' . (int) $c['review_count'] . ')' : '—' ?></td>
                    <td><?php if (isset($c['score_label'])): ?><span class="badge text-bg-<?= ProspectRules::LABEL_COLORS[$c['score_label']] ?> border"><?= (int) $c['score'] ?> · <?= e(ProspectRules::LABELS[$c['score_label']]) ?></span><?php endif; ?></td>
                    <td><?= isset($c['blueprint_key']) && $c['blueprint_key'] ? e($blueprintNames[$c['blueprint_key']] ?? $c['blueprint_key']) : '<span class="text-secondary">No blueprint</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
