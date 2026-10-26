<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Showcase demos: one public sample site per blueprint, with the agency's own number everywhere (includes/Showcase.php).
// GET:  the seven sites, their addresses, the last ZIP
// POST (JSON, one site per request): create (slug) | refresh (slug) | look (slug) | export (slug, stamp) | zip (stamp)

$self = admin_url('showcase.php');

if (is_post()) {
    csrf_verify();
    set_time_limit(600); // a blueprint used for the first time resizes its stock photos
    session_write_close();
    $slug = input('slug');
    try {
        switch (input('action')) {
            case 'create':
                $r = Showcase::create($slug);
                json_response(['ok' => true, 'text' => "made in {$r['seconds']} s"]);
            case 'refresh':
                $t = Showcase::targets()[$slug] ?? null;
                if (!$t || !$t['site']) {
                    throw new RuntimeException('This site was not made yet.');
                }
                if (($why = Showcase::blocker()) !== '') {
                    throw new RuntimeException($why);
                }
                Engine\Region::set(Engine\Region::get('IN'));
                Showcase::dress((int) $t['site']['id'], $t['category']);
                json_response(['ok' => true, 'text' => 'number, banner and call-to-action set again']);
            case 'look':
                $name = Showcase::lookDefault($slug);
                json_response(['ok' => true, 'text' => $name !== '' ? "look “{$name}” applied (a version was saved first)" : 'its blueprint has no look']);
            case 'export':
                $r = Showcase::exportInto($slug, input('stamp'));
                json_response(['ok' => !$r['leaks'] && !$r['beacon'] && !$r['errors'],
                    'text' => "{$r['pages']} page(s), {$r['files']} files" . ($r['errors'] ? ", {$r['errors']} export error(s)" : '')
                        . ($r['beacon'] ? ' · VIEW BEACON FOUND' : ' · no view beacon')
                        . ($r['leaks'] ? ' · PROBLEMS: ' . implode(' | ', array_slice($r['leaks'], 0, 6)) : ' · only your number, no placeholders'),
                    'error' => $r['leaks'] || $r['beacon'] ? 'This site must be fixed before the ZIP is used.' : '']);
            case 'zip':
                $r = Showcase::zipBatch(input('stamp'));
                json_response(['ok' => true, 'file' => $r['file'], 'text' => "{$r['sites']} site(s) in one ZIP, " . number_format($r['bytes'] / 1048576, 2) . ' MB (' . $r['file'] . ')']);
            default:
                abort(400, 'Unknown action.');
        }
    } catch (Throwable $e) {
        json_response(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

if (query('action') === 'download') { // the newest ZIPs of exports/_showcase/ only
    $file = basename(query('file'));
    $path = APP_ROOT . '/exports/_showcase/' . $file;
    (preg_match('/^showcase-\d{8}-\d{6}\.zip$/', $file) && is_file($path)) || abort(404, 'ZIP not found.');
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

Showcase::removeStaleBatches(); // folders of an export that was not zipped
$targets = Showcase::targets();
$blocker = Showcase::blocker();
$made = count(array_filter($targets, fn ($t) => $t['site'] !== null));
$zips = glob(APP_ROOT . '/exports/_showcase/showcase-*.zip') ?: [];
rsort($zips);
$stamp = date('Ymd-His');

$pageTitle = 'Showcase demos';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('blueprints.php')) ?>"><i class="bi bi-arrow-left"></i> Blueprints</a>
    <span class="small text-secondary">Client “<?= e(Showcase::CLIENT) ?>” · <?= (int) $made ?> of <?= count($targets) ?> made · every number on them is your phone from <a href="<?= e(admin_url('settings.php')) ?>#pitch">Settings → Pitch</a></span>
</div>
<?php if ($blocker !== ''): ?>
    <div class="alert alert-danger"><i class="bi bi-slash-circle"></i> <?= e($blocker) ?> Nothing is made or exported until it is your real number — it goes on every public sample site.</div>
<?php endif; ?>

<div class="card shadow-sm" data-showcase data-url="<?= e($self) ?>" data-csrf="<?= e(csrf_token()) ?>" data-stamp="<?= e($stamp) ?>">
    <div class="card-header bg-body d-flex flex-wrap align-items-center gap-2">
        <span class="fw-semibold"><i class="bi bi-megaphone"></i> One sample site per blueprint</span>
        <div class="ms-auto d-flex flex-wrap gap-2">
            <button class="btn btn-sm btn-primary" type="button" data-run="create"<?= $blocker !== '' || $made === count($targets) ? ' disabled' : '' ?>><i class="bi bi-magic"></i> Create the missing ones</button>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-run="refresh"<?= $blocker !== '' || !$made ? ' disabled' : '' ?> title="Sets your number, the banner and the call-to-action again"><i class="bi bi-arrow-repeat"></i> Refresh numbers</button>
            <button class="btn btn-sm btn-outline-secondary" type="button" data-run="look"<?= !$made ? ' disabled' : '' ?> title="Each site gets its category’s default look: palette, fonts and design style"><i class="bi bi-palette"></i> Apply default looks</button>
            <button class="btn btn-sm btn-success" type="button" data-run="export"<?= $blocker !== '' || !$made ? ' disabled' : '' ?>><i class="bi bi-file-zip"></i> Export all into one ZIP</button>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0 small">
            <thead class="table-light"><tr><th>Site</th><th>Blueprint</th><th>Public address</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($targets as $slug => $t): ?>
                <tr data-slug="<?= e($slug) ?>" data-made="<?= $t['site'] ? '1' : '0' ?>">
                    <td class="fw-semibold"><?= e($t['name']) ?></td>
                    <td><?= $t['blueprint'] ? e($t['blueprint']['name']) : '<span class="text-danger">blueprint missing</span>' ?></td>
                    <td class="font-monospace"><?= e($t['url']) ?></td>
                    <td data-state><?= $t['site'] ? '<span class="badge text-bg-success">made</span>' : '<span class="badge text-bg-light border">not made</span>' ?></td>
                    <td class="text-end text-nowrap">
                        <?php if ($t['site']): ?>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('preview.php', ['site' => $t['site']['id']])) ?>" target="_blank" rel="noopener" title="Preview"><i class="bi bi-eye"></i></a>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('sites.php', ['action' => 'edit', 'id' => $t['site']['id']])) ?>" title="Open the site"><i class="bi bi-pencil"></i></a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-body small" data-result>
        <?php if ($zips): ?>
            Last ZIP: <a href="<?= e($self . '?action=download&file=' . rawurlencode(basename($zips[0]))) ?>"><?= e('exports/_showcase/' . basename($zips[0])) ?></a>
            (<?= e(number_format(filesize($zips[0]) / 1048576, 2)) ?> MB, <?= e(date('d M Y, H:i', (int) filemtime($zips[0]))) ?>). Extract it once in the web root of <?= e(ProspectDemo::settings()['domain']) ?> — each site has its own folder.
        <?php else: ?>
            <span class="text-secondary">Status Demo (badge, hidden from search engines), no view beacon, a banner and a call-to-action that open your WhatsApp. After an export every page is searched for any number that is not yours.</span>
        <?php endif; ?>
    </div>
</div>
<script>
(function () {
    'use strict';
    var box = document.querySelector('[data-showcase]');
    var rows = Array.prototype.slice.call(box.querySelectorAll('tr[data-slug]'));
    var result = box.querySelector('[data-result]');
    function post(fields) {
        var body = new FormData();
        body.set('_csrf', box.dataset.csrf);
        Object.keys(fields).forEach(function (k) { body.set(k, fields[k]); });
        return fetch(box.dataset.url, {method: 'POST', body: body, credentials: 'same-origin'}).then(function (r) { return r.json(); })
            .catch(function () { return {ok: false, error: 'No answer from the server.'}; });
    }
    function show(row, res) {
        var cell = row.querySelector('[data-state]');
        cell.textContent = '';
        var span = document.createElement('span');
        span.className = res.ok ? 'text-success' : 'text-danger fw-semibold';
        span.textContent = (res.text || '') + (res.ok ? '' : ' ' + (res.error || ''));
        cell.appendChild(span);
    }
    box.querySelectorAll('[data-run]').forEach(function (button) {
        button.addEventListener('click', function () {
            var action = button.dataset.run;
            var todo = rows.filter(function (r) { return action === 'create' ? r.dataset.made === '0' : r.dataset.made === '1'; });
            box.querySelectorAll('[data-run]').forEach(function (b) { b.disabled = true; });
            var allOk = true;
            var step = function (i) {
                if (i >= todo.length) {
                    if (action !== 'export') { result.textContent = 'Done. Reloading…'; window.location.reload(); return; }
                    if (!allOk) { result.textContent = 'Not zipped: fix the sites marked in red first, then export again.'; result.className = 'card-footer bg-body small text-danger fw-semibold'; return; }
                    post({action: 'zip', stamp: box.dataset.stamp}).then(function (res) {
                        result.textContent = res.ok ? res.text : (res.error || 'The ZIP could not be made.');
                        result.className = 'card-footer bg-body small ' + (res.ok ? 'text-success' : 'text-danger');
                    });
                    return;
                }
                todo[i].querySelector('[data-state]').textContent = 'working…';
                post({action: action, slug: todo[i].dataset.slug, stamp: box.dataset.stamp}).then(function (res) {
                    allOk = allOk && res.ok;
                    show(todo[i], res);
                    step(i + 1);
                });
            };
            step(0);
        });
    });
})();
</script>
<?php require __DIR__ . '/partials/footer.php'; ?>
