<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Demo sites of prospects.
// GET:  overview (every demo, its link and expiry; expired ones to remove from the server)
//       ?do=create&ids=1,2,3   make demos one by one (progress)
//       ?do=export[&ids=…]     export demos one by one into one ZIP (progress)
//       ?action=download&stamp=…   the combined ZIP
// POST (JSON, one prospect per request so no request runs long):
//       create (id) | export (id, stamp) | zip (stamp)

$self = admin_url('prospect-demos.php');
if (!ProspectRepository::ready() || !ProspectDemo::ready()) {
    flash('danger', 'Run database/migrations/012_prospect_demo.sql in phpMyAdmin first.');
    redirect(admin_url('prospects.php'));
}

if (query('action') === 'download') {
    $stamp = query('stamp');
    $file = preg_match('/^\d{8}-\d{6}$/', $stamp) ? APP_ROOT . '/exports/_demos/demos-' . $stamp . '.zip' : '';
    ($file !== '' && is_file($file)) || abort(404, 'That ZIP is not there any more.');
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($file));
    header('Content-Disposition: attachment; filename="demos-' . $stamp . '.zip"');
    readfile($file);
    exit;
}

if (is_post() && input('action') === 'sample_names') { // one-time: placeholder people on demo sites made before demos got sample names
    csrf_verify();
    $people = $sites = 0;
    foreach (ProspectDemo::siteIds() as $sid) {
        if (SiteRepository::find($sid) && ($n = SamplePeople::fixSite($sid)) > 0) {
            $people += $n;
            $sites++;
        }
    }
    flash('success', $people ? "{$people} placeholder name(s) replaced on {$sites} demo site(s) — “Coach A. Das (Sample)”, “Dr. R. Sharma (Sample)”, reviews “Customer (Sample)”. Export the demos again to put them online." : 'No placeholder names on demo sites.');
    redirect($self);
}
if (is_post()) {
    csrf_verify();
    session_write_close(); // a demo can take a while: do not hold the other admin pages
    set_time_limit(600);
    $action = input('action');
    try {
        if ($action === 'zip') {
            $zip = ProspectDemo::zipBatch(input('stamp'));
            json_response(['ok' => true, 'demos' => $zip['demos'], 'mb' => round($zip['bytes'] / 1048576, 2), 'file' => $zip['file'],
                           'download' => admin_url('prospect-demos.php', ['action' => 'download', 'stamp' => input('stamp')])]);
        }
        $p = ProspectRepository::find(input_int('id')) ?? json_response(['ok' => false, 'error' => 'Prospect not found.'], 404);
        if ($action === 'create') {
            $made = ProspectDemo::create($p, input('shuffle', '1') === '1');
            $fresh = ProspectRepository::find((int) $p['id']);
            json_response(['ok' => true, 'slug' => $made['slug'], 'seconds' => $made['seconds'], 'style' => $made['style'], 'hero' => $made['hero'], 'link' => ProspectDemo::link($fresh),
                           'preview' => admin_url('preview.php', ['site' => $made['site_id']])]);
        }
        if ($action === 'export') {
            $r = ProspectDemo::exportInto($p, input('stamp'));
            json_response(['ok' => true] + $r);
        }
        json_response(['ok' => false, 'error' => 'Unknown action.'], 400);
    } catch (PDOException $e) {
        json_response(['ok' => false, 'error' => 'Database error — see the PHP error log.'], 500);
    } catch (RuntimeException | InvalidArgumentException $e) {
        json_response(['ok' => false, 'error' => $e->getMessage()], 422);
    } catch (Throwable $e) {
        json_response(['ok' => false, 'error' => 'Failed: ' . $e->getMessage()], 500);
    }
}

$do = in_array(query('do'), ['create', 'export'], true) ? query('do') : '';
$ids = array_values(array_unique(array_filter(array_map('intval', explode(',', query('ids'))))));
$demos = ProspectDemo::withDemo();
$settings = ProspectDemo::settings();

// The work list of a run.
$todo = [];
$skipped = [];
if ($do === 'create') {
    foreach (ProspectRepository::many($ids) as $p) {
        ($why = ProspectDemo::blocker($p)) === '' ? $todo[] = $p : $skipped[] = ['name' => $p['name'], 'why' => $why];
    }
} elseif ($do === 'export') {
    foreach ($demos as $p) {
        if ($ids && !in_array((int) $p['id'], $ids, true)) {
            continue;
        }
        $why = $p['stage'] === 'dnc' ? 'Do not contact' : (ProspectDemo::expired($p) ? 'demo expired' : (in_array($p['stage'], ['won', 'lost'], true) ? 'stage is ' . ProspectRepository::STAGES[$p['stage']] : ''));
        $why === '' ? $todo[] = $p : $skipped[] = ['name' => $p['name'], 'why' => $why];
    }
}
$expired = array_values(array_filter($demos, fn ($p) => ProspectDemo::expired($p)));
// Demo sites that still have placeholder people (made before demos got sample names) — a one-time fix
$namesLeft = [];
if ($do === '') {
    foreach (ProspectDemo::siteIds() as $sid) {
        $site = SiteRepository::find($sid);
        if (!$site) {
            continue;
        }
        $data = ExportRepository::data($site);
        $rows = [];
        foreach ($data['pages'] as $pg) {
            foreach ($data['sections'][(int) $pg['id']] ?? [] as $s) {
                $rows[] = $s + ['page_title' => (string) $pg['title']];
            }
        }
        if (SamplePeople::inSections($rows)) {
            $namesLeft[$sid] = (string) $site['name'];
        }
    }
}
$blueprintNames = array_column(BlueprintRepository::all(), 'name', 'key');

$pageTitle = $do === 'create' ? 'Create demos' : ($do === 'export' ? 'Export demos' : 'Demos');
$activeNav = 'prospects';
require __DIR__ . '/partials/header.php';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('prospects.php')) ?>"><i class="bi bi-arrow-left"></i> Prospects</a>
    <?php if ($do !== ''): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($self) ?>">All demos</a><?php endif; ?>
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('prospect-send.php')) ?>"><i class="bi bi-whatsapp"></i> Send queue</a>
</div>

<?php if ($do !== ''): ?>
<div class="card shadow-sm" data-run="<?= e($do) ?>" data-url="<?= e($self) ?>" data-csrf="<?= e(csrf_token()) ?>" data-stamp="<?= e(date('Ymd-His')) ?>">
    <div class="card-header bg-body fw-semibold d-flex align-items-center gap-2">
        <span><?= $do === 'create' ? '<i class="bi bi-magic"></i> Create demos' : '<i class="bi bi-file-zip"></i> Export demos into one ZIP' ?></span>
        <span class="small text-secondary fw-normal" data-run-status><?= count($todo) ?> to do<?= $skipped ? ', ' . count($skipped) . ' left out' : '' ?></span>
        <button class="btn btn-sm btn-primary ms-auto" type="button" data-run-start<?= $todo ? '' : ' disabled' ?>>Start</button>
    </div>
    <div class="card-body">
        <?php if ($do === 'create'): ?>
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" id="shuffle" data-run-shuffle checked>
                <label class="form-check-label" for="shuffle"><strong>Style shuffle</strong> — each demo gets a design style that suits its category, never the same as the last demo of that city and category, and the hero changes too. Off: the blueprint’s default style.</label>
            </div>
            <p class="small text-secondary mb-2">One at a time — keep this page open. Each demo: its blueprint with the business’s name, phone, address and directions, in Demo mode at <code><?= e($settings['domain']) ?>/{slug}/</code>, for <?= (int) $settings['days'] ?> days. The first demo of a blueprint resizes its stock photos (slow on a busy computer); the next ones copy them.</p>
        <?php else: ?>
            <p class="small text-secondary mb-2">Each demo is built into its own <code>{slug}/</code> folder, then all of them go into one ZIP. Extract it once in the <code>public_html</code> of <code><?= e(parse_url($settings['domain'], PHP_URL_HOST) ?: $settings['domain']) ?></code>.</p>
        <?php endif; ?>
        <div class="progress mb-3" style="height: .6rem"><div class="progress-bar" data-run-bar style="width: 0"></div></div>
        <ul class="list-group small" data-run-list>
            <?php foreach ($todo as $p): ?>
                <li class="list-group-item d-flex align-items-center gap-2" data-id="<?= (int) $p['id'] ?>">
                    <span class="flex-grow-1"><a href="<?= e(admin_url('prospect.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a>
                        <span class="text-secondary"><?= e((string) $p['city']) ?> · <?= e($do === 'create' ? ($blueprintNames[$p['blueprint_key']] ?? '') : '/' . $p['site_slug'] . '/') ?></span></span>
                    <span class="text-secondary" data-row-status>waiting</span>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="alert alert-success mt-3 mb-0" data-run-done hidden></div>
        <?php if ($skipped): ?>
            <h3 class="h6 mt-3">Left out (<?= count($skipped) ?>)</h3>
            <ul class="small mb-0">
                <?php foreach ($skipped as $s): ?><li><?= e($s['name']) ?> — <span class="text-danger"><?= e($s['why']) ?></span></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if (!$todo && !$skipped): ?><p class="text-secondary mb-0">Nothing to do — tick prospects in the list and choose “Create demos”.</p><?php endif; ?>
    </div>
</div>
<script src="<?= e(asset('admin/prospect-demos.js')) ?>"></script>

<?php else: ?>
<?php if ($namesLeft): ?>
<form class="alert alert-warning d-flex flex-wrap align-items-center gap-2" method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="sample_names">
    <span><i class="bi bi-person-exclamation"></i> <?= count($namesLeft) ?> demo site(s) still show placeholder names (“Trainer name 1”, “Customer name”, “Team member”): <?= e(implode(', ', array_slice($namesLeft, 0, 6)) . (count($namesLeft) > 6 ? ' …' : '')) ?></span>
    <button class="btn btn-sm btn-warning ms-auto" type="submit"><i class="bi bi-magic"></i> Use sample names on demo sites</button>
</form>
<?php endif; ?>
<div class="card shadow-sm mb-3">
    <div class="card-header bg-body fw-semibold d-flex flex-wrap align-items-center gap-2">
        <span><i class="bi bi-window-stack"></i> Demos (<?= count($demos) ?>)</span>
        <a class="btn btn-sm btn-primary ms-auto<?= $demos ? '' : ' disabled' ?>" href="<?= e($self . '?do=export') ?>"><i class="bi bi-file-zip"></i> Export all active demos</a>
    </div>
    <?php if (!$demos): ?>
        <div class="card-body text-secondary">No demos yet. In the prospects list: tick businesses → “With ticked…” → <strong>Create demos</strong>.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light"><tr><th>Business</th><th>Stage</th><th>Demo link</th><th>Until</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($demos as $p): $gone = ProspectDemo::expired($p); $link = $settings['domain'] . '/' . $p['site_slug'] . '/' . ProspectDemo::query($p); ?>
                <tr<?= $gone ? ' class="table-warning"' : '' ?>>
                    <td><a class="fw-semibold" href="<?= e(admin_url('prospect.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a><div class="text-secondary"><?= e((string) $p['city']) ?></div></td>
                    <td><span class="badge text-bg-<?= ProspectRepository::STAGE_COLORS[$p['stage']] ?>"><?= e(ProspectRepository::STAGES[$p['stage']]) ?></span></td>
                    <td class="font-monospace text-break" style="max-width: 320px"><?= e($link) ?></td>
                    <td class="text-nowrap<?= $gone ? ' text-danger fw-semibold' : '' ?>"><?= e(format_date($p['demo_expires_at'])) ?><?= $gone ? ' · expired' : '' ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('preview.php', ['site' => $p['site_id']])) ?>" target="_blank" rel="noopener" title="Preview"><i class="bi bi-eye"></i></a>
                        <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('sites.php', ['action' => 'edit', 'id' => $p['site_id']])) ?>" title="Open the site"><i class="bi bi-pencil"></i></a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php if ($expired): ?>
<div class="card shadow-sm border-warning">
    <div class="card-header bg-body fw-semibold"><i class="bi bi-hourglass-bottom"></i> Expired — remove from the server (<?= count($expired) ?>)</div>
    <div class="card-body">
        <p class="small text-secondary">These demos are past their date. Delete these folders in the <code>public_html</code> of <code><?= e(parse_url($settings['domain'], PHP_URL_HOST) ?: $settings['domain']) ?></code>, then delete the demo sites here (Sites → the site → delete) when you no longer need them. Nothing is deleted automatically.</p>
        <textarea class="form-control font-monospace small" rows="<?= min(10, count($expired) + 1) ?>" readonly aria-label="Folders to delete on the server"><?= e(implode("\n", array_map(fn ($p) => $p['site_slug'] . '/', $expired))) ?></textarea>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
