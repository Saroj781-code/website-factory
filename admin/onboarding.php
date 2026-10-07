<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\ItemTypes;

// What a client sent through an onboarding link: Sync → review → Apply.
// GET:  ?site=&link=          the review page
//       &action=file&f=ID     one of the client's files (from the private folder, admin only)
// POST: refresh (ask the api app which links were filled in) | sync | purge (retry the removal on the server)
//       apply | import (a price-list sheet → the items import)

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
Engine\Region::set(Engine\Region::of($site));
$siteUrl = admin_url('sites.php', ['action' => 'edit', 'id' => $siteId]) . '#onboarding';
if (!Onboarding::tableReady()) {
    flash('danger', 'Run database/migrations/010_onboarding.sql in phpMyAdmin first.');
    redirect($siteUrl);
}
$linkId = query_int('link') ?: input_int('link');
$link = $linkId ? (Onboarding::find($siteId, $linkId) ?? abort(404, 'Onboarding link not found.')) : null;
$self = admin_url('onboarding.php', ['site' => $siteId, 'link' => $linkId]);

if (is_post()) {
    csrf_verify();
    set_time_limit(600); // downloads, and photos are resized into several widths
    $action = input('action');
    try {
        if ($action === 'refresh') {
            $found = OnboardingSync::refresh($site);
            flash($found ? 'success' : 'info', $found ? "{$found} link(s) were filled in — Sync them." : 'No new answers yet.');
            redirect($siteUrl);
        }
        $link ?? abort(404, 'Onboarding link not found.');
        if ($link['status'] === 'cancelled') {
            flash('danger', 'This link was cancelled.');
            redirect($siteUrl);
        }
        switch ($action) {
            case 'sync':
                $r = OnboardingSync::sync($link);
                if ($r['ok']) {
                    flash('success', "Synced: the answers and {$r['files']} file(s) are on this computer, every file checked. {$r['note']}");
                    if (!$r['purged']) {
                        flash('warning', 'The server still has its copy.');
                    }
                    redirect($self);
                }
                flash('danger', 'Sync is not complete — nothing was deleted on the server. Not received: ' . implode(' · ', $r['failed']));
                redirect($siteUrl);

            case 'purge':
                $record = OnboardingSync::retryPurge($link);
                flash($record['purged'] ? 'success' : 'warning', $record['note']);
                redirect($self);

            case 'apply':
                if (!in_array($link['status'], ['synced', 'applied'], true)) {
                    flash('danger', 'Sync this link first.');
                    redirect($siteUrl);
                }
                $r = OnboardingSync::apply($site, $link, array_map('strval', (array) ($_POST['keys'] ?? [])), array_map('strval', (array) ($_POST['files'] ?? [])));
                flash('success', "Applied to “{$site['name']}”: {$r['fields']} detail(s)" . ($r['logo'] ? ', the logo' : '') . ", {$r['photos']} photo(s) (Media library, folder “From client”).");
                foreach ($r['skipped'] as $s) {
                    flash('warning', 'Skipped — ' . $s);
                }
                redirect($self);

            case 'import':
                $type = input('type');
                ItemTypes::instance()->has($type) || abort(400, 'Unknown item type.');
                redirect(OnboardingSync::startImport($site, $link, input('file'), $type));

            default:
                abort(400, 'Unknown action.');
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
        redirect($link && in_array($link['status'], ['synced', 'applied'], true) ? $self : $siteUrl);
    }
}

$link ?? redirect($siteUrl);
$record = OnboardingSync::record($link);

// One of the client's files, to look at or download.
if (query('action') === 'file') {
    foreach ($record['files'] as $f) {
        if (hash_equals((string) $f['id'], query('f'))) {
            $path = OnboardingSync::path($linkId, $f);
            is_file($path) || abort(404, 'The file is not on this computer any more.');
            $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf', 'csv' => 'text/csv',
                      'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
            $inline = in_array($f['ext'], ['jpg', 'png', 'webp'], true);
            header('Content-Type: ' . $types[$f['ext']]);
            header('Content-Length: ' . filesize($path));
            header('X-Content-Type-Options: nosniff');
            header("Content-Security-Policy: default-src 'none'; sandbox");
            header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', '\\'], '', $f['name']) . '"');
            header('Cache-Control: private, max-age=600');
            readfile($path);
            exit;
        }
    }
    abort(404, 'File not found.');
}

if (!in_array($link['status'], ['synced', 'applied'], true)) {
    flash('info', 'Sync this link first.');
    redirect($siteUrl);
}

$review = OnboardingSync::review($site, $link);
$byKind = ['logo' => [], 'photo' => [], 'menu' => []];
foreach ($record['files'] as $f) {
    $byKind[$f['kind']][] = $f;
}
$fileUrl = fn (array $f) => admin_url('onboarding.php', ['site' => $siteId, 'link' => $linkId, 'action' => 'file', 'f' => $f['id']]);
$itemTypes = ItemTypes::instance();
$importTypes = array_values(array_filter(['menu', 'service', 'product', 'plan'], fn ($t) => $itemTypes->has($t)));
$guessType = ['restaurant' => 'menu', 'shop' => 'product', 'isp' => 'plan', 'gym' => 'plan'][$site['business_type']] ?? 'service';
$applied = $link['status'] === 'applied';

$pageTitle = 'Client’s answers';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e($siteUrl) ?>"><i class="bi bi-arrow-left"></i> <?= e($site['name']) ?></a>
    <span class="text-secondary small">Sent by the client on <?= e(format_date($link['submitted_at'], 'd M Y, H:i')) ?> · synced <?= e(format_date($link['synced_at'], 'd M Y, H:i')) ?></span>
    <?php if ($applied): ?><span class="badge text-bg-success">Applied <?= e(format_date($link['applied_at'])) ?></span><?php endif; ?>
</div>

<?php if ($record['purged']): ?>
    <div class="alert alert-success small py-2"><i class="bi bi-shield-check"></i> <?= e($record['note']) ?> The client’s original files are in <code>uploads/_onboarding/<?= $linkId ?>/</code> on this computer (in the backup, not on the web).</div>
<?php else: ?>
    <form method="post" action="<?= e($self) ?>" class="alert alert-warning small py-2 d-flex flex-wrap align-items-center gap-2">
        <?= csrf_field() ?><input type="hidden" name="action" value="purge">
        <span class="flex-grow-1"><i class="bi bi-exclamation-triangle"></i> The server still has its copy of this client’s data. <?= e($record['note']) ?></span>
        <button class="btn btn-sm btn-outline-dark" type="submit">Remove it from the server now</button>
    </form>
<?php endif; ?>

<form method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="apply">

    <div class="card shadow-sm mb-3">
        <div class="card-header bg-body fw-semibold"><i class="bi bi-card-checklist"></i> Business details</div>
        <?php if (!$review['rows']): ?>
            <div class="card-body text-secondary small">The client sent no details that fit Business info.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead class="table-light"><tr><th style="width: 2.5rem"></th><th>Field</th><th>On the site now</th><th>Client sent</th></tr></thead>
                <tbody>
                <?php foreach ($review['rows'] as $r): $same = $r['note'] === 'same as now'; ?>
                    <tr<?= $r['ok'] ? '' : ' class="table-warning"' ?>>
                        <td><input class="form-check-input" type="checkbox" name="keys[]" value="<?= e($r['key']) ?>" aria-label="Apply <?= e($r['label']) ?>"<?= $r['ok'] && !$same ? ' checked' : '' ?><?= $r['ok'] ? '' : ' disabled' ?>></td>
                        <td class="fw-semibold text-nowrap"><?= e($r['label']) ?></td>
                        <td class="small text-secondary" style="max-width: 260px"><?= $r['current'] !== '' ? nl2br(e($r['current'])) : '—' ?></td>
                        <td class="small" style="max-width: 320px"><?= nl2br(e($r['sent'])) ?>
                            <?php if ($r['note'] !== ''): ?><div class="<?= $r['ok'] ? 'text-secondary' : 'text-danger' ?>"><i class="bi bi-<?= $r['ok'] ? 'check2' : 'exclamation-circle' ?>"></i> <?= e($r['note']) ?><?= $r['ok'] ? '' : ' — fix it in Business info by hand' ?></div><?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer bg-body small text-secondary">Ticked rows replace what the site has now. Phone numbers: the client’s numbers replace the whole list.</div>
        <?php endif; ?>
    </div>

    <?php if ($byKind['logo'] || $byKind['photo']): ?>
    <div class="card shadow-sm mb-3">
        <div class="card-header bg-body fw-semibold d-flex align-items-center"><span><i class="bi bi-images"></i> Logo and photos (<?= count($byKind['logo']) + count($byKind['photo']) ?>)</span>
            <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" data-toggle-files>Tick / untick all</button></div>
        <div class="card-body">
            <p class="small text-secondary">Ticked files go into the Media library (folder “From client”), resized and with location data removed. The logo also becomes the site’s logo. Look at each one: photos taken from the web or with other brands’ logos should stay unticked.</p>
            <div class="row g-2">
                <?php foreach (array_merge($byKind['logo'], $byKind['photo']) as $f): ?>
                    <div class="col-6 col-md-3 col-xl-2">
                        <label class="d-block border rounded p-1 h-100 small">
                            <a href="<?= e($fileUrl($f)) ?>" target="_blank" rel="noopener"><img src="<?= e($fileUrl($f)) ?>" alt="" loading="lazy" style="width: 100%; height: 110px; object-fit: <?= $f['kind'] === 'logo' ? 'contain' : 'cover' ?>; background: #f3f5f8"></a>
                            <span class="d-flex gap-1 align-items-start mt-1">
                                <input class="form-check-input flex-shrink-0" type="checkbox" name="files[]" value="<?= e($f['id']) ?>" checked>
                                <span class="text-truncate" title="<?= e($f['name']) ?>"><?php if ($f['kind'] === 'logo'): ?><span class="badge text-bg-primary">Logo</span> <?php endif; ?><?= e($f['name']) ?></span>
                            </span>
                            <span class="text-secondary"><?= round($f['size'] / 1024) ?> KB</span>
                        </label>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-4">
        <button class="btn btn-primary" type="submit" data-confirm-apply><i class="bi bi-check2-circle"></i> Apply the ticked items to “<?= e($site['name']) ?>”</button>
        <span class="small text-secondary"><?= $applied ? 'Already applied once — applying again overwrites the ticked fields again; photos that are in the library are not added twice.' : 'Save a version first (Publish tab) if the site already has real content.' ?></span>
    </div>
</form>

<?php if ($byKind['menu']): ?>
<div class="card shadow-sm mb-3">
    <div class="card-header bg-body fw-semibold"><i class="bi bi-file-earmark-spreadsheet"></i> Menu / price list (<?= count($byKind['menu']) ?>)</div>
    <ul class="list-group list-group-flush">
        <?php foreach ($byKind['menu'] as $f): $sheet = in_array($f['ext'], ['xlsx', 'csv'], true); ?>
            <li class="list-group-item d-flex flex-wrap align-items-center gap-2">
                <span class="flex-grow-1"><i class="bi bi-<?= $sheet ? 'file-earmark-spreadsheet' : ($f['ext'] === 'pdf' ? 'file-earmark-pdf' : 'file-earmark-image') ?>"></i> <?= e($f['name']) ?> <span class="small text-secondary"><?= round($f['size'] / 1024) ?> KB</span></span>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e($fileUrl($f)) ?>" target="_blank" rel="noopener"><i class="bi bi-download"></i> Open</a>
                <?php if ($sheet): ?>
                    <form method="post" action="<?= e($self) ?>" class="d-flex gap-1">
                        <?= csrf_field() ?><input type="hidden" name="action" value="import"><input type="hidden" name="file" value="<?= e($f['id']) ?>">
                        <select class="form-select form-select-sm" name="type" aria-label="Import as">
                            <?php foreach ($importTypes as $t): ?><option value="<?= e($t) ?>"<?= $t === $guessType ? ' selected' : '' ?>><?= e($itemTypes->get($t)['plural'] ?? $t) ?></option><?php endforeach; ?>
                        </select>
                        <button class="btn btn-sm btn-primary text-nowrap" type="submit"><i class="bi bi-box-arrow-in-down"></i> Import</button>
                    </form>
                <?php else: ?>
                    <span class="small text-secondary">type it in by hand (Content tab)</span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <div class="card-footer bg-body small text-secondary">A sheet opens in the items import with its columns already matched — you still see the preview before anything is saved.</div>
</div>
<?php endif; ?>

<?php if ($review['notes']): ?>
<div class="card shadow-sm mb-3">
    <div class="card-header bg-body fw-semibold"><i class="bi bi-chat-left-text"></i> For you to use in the pages</div>
    <div class="card-body">
        <p class="small text-secondary">Answers that have no field in Business info — copy what you need into the sections.</p>
        <dl class="mb-0">
            <?php foreach ($review['notes'] as $label => $text): ?>
                <dt class="small text-secondary"><?= e($label) ?></dt>
                <dd style="white-space: pre-wrap"><?= e($text) ?></dd>
            <?php endforeach; ?>
        </dl>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('click', function (ev) {
    if (!ev.target.closest('[data-toggle-files]')) return;
    var boxes = document.querySelectorAll('input[name="files[]"]');
    var all = [].every.call(boxes, function (b) { return b.checked; });
    boxes.forEach(function (b) { b.checked = !all; });
});
</script>
<?php require __DIR__ . '/partials/footer.php'; ?>
