<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Prospects: businesses to pitch to. GET: table (default) | view=board
// POST: bulk (ids[] + do: stage / blueprint / delete) | move (board drag, JSON) | sync (pull demo views from the api app)
// Opening the page pulls demo views by itself when the last try is older than 15 minutes.

$self = admin_url('prospects.php');
$ready = ProspectRepository::ready();

if (is_post()) {
    csrf_verify();
    $ready || abort(400, 'Run migration 011 first.');
    $action = input('action');

    if ($action === 'move') { // a card dragged to another stage
        $p = ProspectRepository::find(input_int('id'));
        if (!$p || !isset(ProspectRepository::STAGES[input('stage')])) {
            json_response(['ok' => false, 'error' => 'Prospect or stage not found.'], 404);
        }
        ProspectRepository::setStage($p, input('stage'));
        json_response(['ok' => true]);
    }

    if ($action === 'sync') {
        $back = safe_return(input('return'), $self);
        if (!ProspectViews::ready()) {
            flash('danger', 'Run database/migrations/013_prospect_views.sql first.');
        } elseif (ProspectViews::beaconUrl() === '') {
            flash('danger', 'The api app is not set up in config.php (ONBOARDING_URL and ONBOARDING_SECRET).');
        } else {
            try {
                $r = ProspectViews::sync();
                flash('success', $r['events']
                    ? "{$r['events']} event(s) for {$r['prospects']} prospect(s)." . ($r['viewed'] ? ' Opened their demo for the first time: ' . implode(', ', array_slice($r['viewed'], 0, 8)) . (count($r['viewed']) > 8 ? '…' : '') . '.' : '')
                        . ($r['unknown'] ? " {$r['unknown']} event(s) belonged to deleted prospects." : '')
                    : 'No new demo views.');
            } catch (Throwable $e) {
                flash('danger', $e->getMessage());
            }
        }
        redirect($back);
    }

    if ($action === 'bulk') {
        $back = safe_return(input('return'), $self);
        $prospects = ProspectRepository::many((array) ($_POST['ids'] ?? []));
        $do = input('do');
        if (!$prospects) {
            flash('danger', 'Tick at least one prospect.');
            redirect($back);
        }
        if ($do === 'demos' || $do === 'export') { // one by one on their own page, with progress
            redirect(admin_url('prospect-demos.php', ['do' => $do === 'demos' ? 'create' : 'export', 'ids' => implode(',', array_column($prospects, 'id'))]));
        }
        if ($do === 'websites') { // the website check of the ticked ones that have a site of their own
            Places::ready() || abort(400, 'Run migration 015 first.');
            set_time_limit(300);
            $count = ['ok' => 0, 'no_https' => 0, 'broken' => 0];
            $checked = 0;
            $skipped = 0;
            foreach ($prospects as $p) {
                if (ProspectRules::websiteKind((string) $p['website']) !== 'own' || $checked >= 15) {
                    $skipped++;
                    continue;
                }
                $res = WebsiteCheck::check((string) $p['website']);
                $row = array_intersect_key($p, array_flip(array_merge(ProspectRepository::FIELDS, ['phone_key', 'name_key']))) + ['website_status' => $res['status']];
                ProspectRepository::update((int) $p['id'], ProspectRepository::rate($row, $p) + ['website_checked_at' => date('Y-m-d H:i:s')], 'Website checked: ' . WebsiteCheck::STATUSES[$res['status']] . ' (' . $res['detail'] . ')');
                $count[$res['status']]++;
                $checked++;
            }
            flash($checked ? 'success' : 'warning', $checked
                ? "{$checked} website(s) checked: {$count['ok']} open, {$count['no_https']} without https, {$count['broken']} do not open." . ($skipped ? " {$skipped} skipped (no website of their own, or more than 15 at once)." : '')
                : 'None of the ticked prospects has a website of its own.');
            redirect($back);
        }
        $n = 0;
        if (str_starts_with($do, 'stage:') && isset(ProspectRepository::STAGES[substr($do, 6)])) {
            foreach ($prospects as $p) {
                $n += ProspectRepository::setStage($p, substr($do, 6)) ? 1 : 0;
            }
            flash('success', "{$n} prospect(s) moved to “" . ProspectRepository::STAGES[substr($do, 6)] . '”.');
        } elseif (str_starts_with($do, 'blueprint:')) {
            $key = substr($do, 10);
            if ($key !== '' && !BlueprintRepository::find($key)) {
                flash('danger', 'That blueprint no longer exists.');
                redirect($back);
            }
            foreach ($prospects as $p) {
                ProspectRepository::setBlueprint($p, $key !== '' ? $key : null);
            }
            flash('success', count($prospects) . ' prospect(s): blueprint ' . ($key !== '' ? 'set' : 'removed') . ' by hand.');
        } elseif ($do === 'delete') {
            foreach ($prospects as $p) {
                ProspectRepository::delete($p);
            }
            flash('success', count($prospects) . ' prospect(s) deleted. “Do not contact” ones are remembered, so an import cannot bring them back as new.');
        } else {
            flash('danger', 'Choose what to do with the ticked prospects.');
        }
        redirect($back);
    }
    abort(400, 'Unknown action.');
}

$view = query('view') === 'board' ? 'board' : 'table';
$filters = ['q' => query('q'), 'city' => query('city'), 'category' => query('category'), 'label' => query('label'), 'stage' => query('stage'),
            'website' => query('website'), 'rating' => query('rating'), 'blueprint' => query('blueprint'), 'google' => query('google')];
$filters['label'] = isset(ProspectRules::LABELS[$filters['label']]) ? $filters['label'] : '';
$filters['stage'] = isset(ProspectRepository::STAGES[$filters['stage']]) ? $filters['stage'] : '';
$purged = $ready ? ProspectRepository::purgeOld() : 0;
$viewsReady = $ready && ProspectViews::ready();
$placesReady = $ready && Places::ready();
$autoSync = $viewsReady ? ProspectViews::autoSync() : null; // at most every 15 minutes, 5 s timeout
$syncStatus = $viewsReady ? ProspectViews::status() : null;
$dueCount = $viewsReady ? count(ProspectFollowups::due()) + count(ProspectFollowups::decide()) : 0;
$facets = $ready ? ProspectRepository::facets() : ['cities' => [], 'labels' => [], 'stages' => [], 'total' => 0];
$result = $ready && $view === 'table' ? ProspectRepository::search($filters, query_int('page', 1)) : ['rows' => [], 'pager' => paginate(0, 1)];
$board = $ready && $view === 'board' ? ProspectRepository::board(array_diff_key($filters, ['stage' => 1])) : [];
$blueprints = BlueprintRepository::all();
$blueprintNames = array_column($blueprints, 'name', 'key');
$filtered = (bool) array_filter($filters, fn ($v) => $v !== '');
$here = (string) parse_url($self, PHP_URL_PATH) . '?' . http_build_query(array_filter($filters + ['view' => $view === 'board' ? 'board' : '', 'page' => query_int('page', 1) > 1 ? query_int('page') : ''], fn ($v) => $v !== ''));

$pageTitle = 'Prospects';
$activeNav = 'prospects';
require __DIR__ . '/partials/header.php';
?>
<?php if (!$ready): ?>
    <div class="alert alert-warning">Run <code>database/migrations/011_prospects.sql</code> in phpMyAdmin to use prospecting.</div>
<?php else: ?>
<?php if ($purged): ?><div class="alert alert-info small py-2"><?= (int) $purged ?> old Lost / Do-not-contact prospect(s) were deleted (Settings → auto-delete).</div><?php endif; ?>
<?php if ($ready && !$viewsReady && ProspectDemo::ready()): ?><div class="alert alert-warning small py-2">Run <code>database/migrations/013_prospect_views.sql</code> for demo views, follow-ups and “Convert to client”.</div><?php endif; ?>
<?php if ($autoSync && $autoSync['viewed']): ?><div class="alert alert-success small py-2"><i class="bi bi-eye"></i> Opened their demo for the first time: <strong><?= e(implode(', ', array_slice($autoSync['viewed'], 0, 8))) ?></strong>.</div><?php endif; ?>

<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <div class="btn-group btn-group-sm" role="group" aria-label="View">
        <a class="btn btn-outline-secondary<?= $view === 'table' ? ' active' : '' ?>" href="<?= e($self . '?' . http_build_query(array_filter($filters, fn ($v) => $v !== ''))) ?>"><i class="bi bi-table"></i> Table</a>
        <a class="btn btn-outline-secondary<?= $view === 'board' ? ' active' : '' ?>" href="<?= e($self . '?' . http_build_query(array_filter(['view' => 'board'] + array_diff_key($filters, ['stage' => 1]), fn ($v) => $v !== ''))) ?>"><i class="bi bi-kanban"></i> Board</a>
    </div>
    <span class="small text-secondary"><?= (int) $facets['total'] ?> prospects
        <?php foreach (['hot', 'warm', 'cold'] as $k): if (!empty($facets['labels'][$k])): ?>· <a class="text-decoration-none" href="<?= e($self . '?label=' . $k) ?>"><span class="badge text-bg-<?= ProspectRules::LABEL_COLORS[$k] ?>"><?= e(ProspectRules::LABELS[$k]) ?> <?= (int) $facets['labels'][$k] ?></span></a> <?php endif; endforeach; ?>
    </span>
    <a class="btn btn-sm btn-outline-secondary ms-auto" href="<?= e(admin_url('prospect-demos.php')) ?>"><i class="bi bi-window-stack"></i> Demos</a>
    <a class="btn btn-sm btn-outline-success" href="<?= e(admin_url('prospect-send.php', $dueCount ? ['tab' => 'followups'] : [])) ?>"><i class="bi bi-whatsapp"></i> Send queue<?= $dueCount ? ' <span class="badge text-bg-warning" title="Follow-ups and decisions waiting">' . (int) $dueCount . '</span>' : '' ?></a>
    <a class="btn btn-sm btn-primary" href="<?= e(admin_url('prospect-add.php')) ?>"><i class="bi bi-plus-lg"></i> Quick add</a>
    <a class="btn btn-sm btn-outline-primary" href="<?= e(admin_url('prospects-find.php')) ?>"><i class="bi bi-binoculars"></i> Find businesses</a>
    <a class="btn btn-sm btn-outline-primary" href="<?= e(admin_url('prospects-import.php')) ?>"><i class="bi bi-upload"></i> Import</a>
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('settings.php')) ?>"><i class="bi bi-sliders"></i> Score &amp; categories</a>
</div>

<?php if ($viewsReady): ?>
<form method="post" action="<?= e($self) ?>" class="d-flex flex-wrap align-items-center gap-2 mb-3 small">
    <?= csrf_field() ?><input type="hidden" name="action" value="sync"><input type="hidden" name="return" value="<?= e($here) ?>">
    <button class="btn btn-sm btn-outline-primary" type="submit"<?= ProspectViews::beaconUrl() === '' ? ' disabled' : '' ?>><i class="bi bi-arrow-repeat"></i> Sync views</button>
    <span class="text-secondary">
        <?php if (ProspectViews::beaconUrl() === ''): ?>The api app is not set up in config.php, so demo views cannot be counted.
        <?php else: ?>Demo views pulled: <?= $syncStatus['at'] !== '' ? e(format_date($syncStatus['at'], 'd M, H:i')) : 'never' ?> · by itself every <?= ProspectViews::AUTO_MINUTES ?> minutes when this page or the dashboard opens.<?php endif; ?>
    </span>
    <?php if ($syncStatus['error'] !== ''): ?><span class="text-danger"><i class="bi bi-exclamation-triangle"></i> Last try failed: <?= e($syncStatus['error']) ?></span><?php endif; ?>
</form>
<?php endif; ?>

<form class="card shadow-sm mb-3" method="get" action="<?= e($self) ?>">
    <?php if ($view === 'board'): ?><input type="hidden" name="view" value="board"><?php endif; ?>
    <div class="card-body row g-2 align-items-end">
        <div class="col-6 col-md-3"><label class="form-label small mb-1" for="f-q">Search</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= e($filters['q']) ?>" placeholder="Name, phone, city…"></div>
        <div class="col-6 col-md-2"><label class="form-label small mb-1" for="f-city">City</label><select class="form-select form-select-sm" id="f-city" name="city"><?= select_options(array_combine(array_keys($facets['cities']), array_map(fn ($c, $n) => "{$c} ({$n})", array_keys($facets['cities']), $facets['cities'])), $filters['city'], 'All') ?></select></div>
        <div class="col-6 col-md-2"><label class="form-label small mb-1" for="f-cat">Category</label><input class="form-control form-control-sm" id="f-cat" name="category" value="<?= e($filters['category']) ?>" placeholder="salon…"></div>
        <div class="col-6 col-md-1"><label class="form-label small mb-1" for="f-label">Score</label><select class="form-select form-select-sm" id="f-label" name="label"><?= select_options(ProspectRules::LABELS, $filters['label'], 'All') ?></select></div>
        <?php if ($view === 'table'): ?><div class="col-6 col-md-1"><label class="form-label small mb-1" for="f-stage">Stage</label><select class="form-select form-select-sm" id="f-stage" name="stage"><?= select_options(ProspectRepository::STAGES, $filters['stage'], 'All') ?></select></div><?php endif; ?>
        <div class="col-6 col-md-1"><label class="form-label small mb-1" for="f-web">Website</label><select class="form-select form-select-sm" id="f-web" name="website"><?= select_options(['none' => 'None', 'has' => 'Has one'], $filters['website'], 'Any') ?></select></div>
        <div class="col-6 col-md-1"><label class="form-label small mb-1" for="f-rating">Rating ≥</label><select class="form-select form-select-sm" id="f-rating" name="rating"><?= select_options(['3' => '3.0', '3.5' => '3.5', '4' => '4.0', '4.5' => '4.5'], $filters['rating'], 'Any') ?></select></div>
        <?php if ($placesReady): ?><div class="col-6 col-md-1"><label class="form-label small mb-1" for="f-google">Google</label><select class="form-select form-select-sm" id="f-google" name="google"><?= select_options(['places' => 'From Google', 'expiring' => 'Expiring / expired', 'expired' => 'Expired'], $filters['google'], 'Any') ?></select></div><?php endif; ?>
        <div class="col-auto d-flex gap-1">
            <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-funnel"></i> Filter</button>
            <?php if ($filtered): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($self . ($view === 'board' ? '?view=board' : '')) ?>">Clear</a><?php endif; ?>
        </div>
    </div>
</form>

<?php if ($view === 'table'): ?>
<form method="post" action="<?= e($self) ?>" id="bulkForm">
    <?= csrf_field() ?><input type="hidden" name="action" value="bulk"><input type="hidden" name="return" value="<?= e($here) ?>">
    <div class="card shadow-sm">
        <div class="card-header bg-body d-flex flex-wrap align-items-center gap-2">
            <span class="fw-semibold"><?= (int) $result['pager']['total'] ?> <?= $filtered ? 'match' : 'prospects' ?></span>
            <span class="small text-secondary" data-bulk-count></span>
            <div class="ms-auto d-flex gap-1">
                <select class="form-select form-select-sm" name="do" aria-label="With the ticked prospects" style="max-width: 16rem">
                    <option value="">With ticked…</option>
                    <optgroup label="Demo">
                        <option value="demos">Create demos</option>
                        <option value="export">Export their demos (one ZIP)</option>
                    </optgroup>
                    <optgroup label="Move to">
                        <?php foreach (ProspectRepository::STAGES as $k => $label): ?><option value="stage:<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
                    </optgroup>
                    <optgroup label="Blueprint (by hand)">
                        <?php foreach ($blueprints as $b): ?><option value="blueprint:<?= e($b['key']) ?>"><?= e($b['name']) ?></option><?php endforeach; ?>
                        <option value="blueprint:">No blueprint</option>
                    </optgroup>
                    <?php if ($placesReady): ?><option value="websites">Check their websites (max 15)</option><?php endif; ?>
                    <option value="delete">Delete</option>
                </select>
                <button class="btn btn-sm btn-outline-primary" type="submit">Apply</button>
            </div>
        </div>
        <?php if (!$result['rows']): ?>
            <div class="card-body text-secondary"><?= $filtered ? 'Nothing matches these filters.' : 'No prospects yet — import a file from your scraper tool.' ?></div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light"><tr>
                    <th style="width: 2rem"><input class="form-check-input" type="checkbox" data-bulk-all aria-label="Tick all on this page"></th>
                    <th>Business</th><th>City</th><th>Phone</th><th>Website</th><th>Rating</th><th>Score</th><th>Blueprint</th><th>Stage</th><th>Demo views</th><th>Follow-up</th>
                </tr></thead>
                <tbody>
                <?php foreach ($result['rows'] as $p): $kind = ProspectRules::websiteKind((string) $p['website']); ?>
                    <tr<?= $p['stage'] === 'dnc' ? ' class="table-danger"' : '' ?>>
                        <td><input class="form-check-input" type="checkbox" name="ids[]" value="<?= (int) $p['id'] ?>" aria-label="Tick <?= e($p['name']) ?>"></td>
                        <td><a class="fw-semibold" href="<?= e(admin_url('prospect.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a><div class="text-secondary"><?= e((string) $p['category']) ?></div></td>
                        <td><?= e((string) $p['city']) ?><?= $p['country'] !== 'IN' ? ' <span class="badge text-bg-light border">' . e($p['country']) . '</span>' : '' ?></td>
                        <td class="text-nowrap"><?= e((string) ($p['phone'] ?? '—')) ?></td>
                        <td><?php if ($kind === 'none'): ?><span class="text-success">none</span><?php else: ?><a href="<?= e((string) $p['website']) ?>" target="_blank" rel="noopener noreferrer"><?= $kind === 'social' ? 'social / listing' : 'own site' ?></a><?php if ($kind === 'own' && !empty($p['website_status']) && $p['website_status'] !== 'ok'): ?> <span class="badge text-bg-<?= $p['website_status'] === 'broken' ? 'danger' : 'warning' ?>"><?= $p['website_status'] === 'broken' ? 'broken' : 'no https' ?></span><?php endif; ?><?php endif; ?></td>
                        <td class="text-nowrap"><?= $p['rating'] !== null ? e($p['rating']) . ' <span class="text-secondary">(' . (int) $p['review_count'] . ')</span>' : '—' ?></td>
                        <td><span class="badge text-bg-<?= ProspectRules::LABEL_COLORS[$p['score_label']] ?> border"><?= (int) $p['score'] ?> · <?= e(ProspectRules::LABELS[$p['score_label']]) ?></span></td>
                        <td><?= $p['blueprint_key'] ? e($blueprintNames[$p['blueprint_key']] ?? 'missing') . ((int) $p['blueprint_manual'] ? ' <i class="bi bi-hand-index-thumb text-secondary" title="Chosen by hand"></i>' : '') : '<span class="text-secondary">No blueprint</span>' ?></td>
                        <td><span class="badge text-bg-<?= ProspectRepository::STAGE_COLORS[$p['stage']] ?>"><?= e(ProspectRepository::STAGES[$p['stage']]) ?></span><?= !empty($p['site_id']) ? ' <i class="bi bi-window-stack text-secondary" title="Has a demo site"></i>' : '' ?><?php if ($placesReady && ($gs = ProspectGoogle::state($p)) !== '' && $gs !== 'fresh'): ?> <span class="badge text-bg-<?= $gs === 'expired' ? 'danger' : 'warning' ?>" title="Google data from <?= e(format_date($p['google_fetched_at'])) ?>"><?= $gs === 'expired' ? 'Expired' : 'Expiring' ?></span><?php endif; ?></td>
                        <td class="text-nowrap"><?php if ((int) ($p['view_count'] ?? 0)): ?><span class="badge text-bg-info"><i class="bi bi-eye"></i> Viewed</span> <?= (int) $p['view_count'] ?>× <span class="text-secondary">· last <?= e(format_date($p['last_viewed_at'], 'd M, H:i')) ?></span><?php elseif (!empty($p['sent_at'])): ?><span class="text-secondary">not opened</span><?php endif; ?></td>
                        <td class="text-nowrap<?= $p['next_followup'] && $p['next_followup'] <= date('Y-m-d') ? ' text-danger fw-semibold' : '' ?>"><?= $p['next_followup'] ? e(format_date($p['next_followup'], 'd M')) : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if ($result['pager']['pages'] > 1): ?><div class="card-footer bg-body"><?= pagination($result['pager']) ?></div><?php endif; ?>
    </div>
</form>

<?php else: ?>
<p class="small text-secondary">Drag a card to another column to change its stage. Each column shows its 30 best-scored prospects.</p>
<div class="wf-board" data-board data-url="<?= e($self) ?>" data-csrf="<?= e(csrf_token()) ?>">
    <?php foreach (ProspectRepository::STAGES as $stage => $label): $col = $board[$stage]; ?>
        <section class="wf-board-col">
            <h2 class="h6 d-flex align-items-center gap-2"><span class="badge text-bg-<?= ProspectRepository::STAGE_COLORS[$stage] ?>"><?= e($label) ?></span><span class="text-secondary small" data-col-count><?= (int) $col['total'] ?></span></h2>
            <div class="wf-board-list" data-stage="<?= e($stage) ?>">
                <?php foreach ($col['rows'] as $p): ?>
                    <article class="wf-board-card" data-id="<?= (int) $p['id'] ?>">
                        <a class="fw-semibold text-decoration-none" href="<?= e(admin_url('prospect.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a>
                        <div class="small text-secondary text-truncate"><?= e(trim(($p['category'] ?? '') . ' · ' . ($p['city'] ?? ''), ' ·')) ?></div>
                        <div class="d-flex align-items-center gap-1 mt-1">
                            <span class="badge text-bg-<?= ProspectRules::LABEL_COLORS[$p['score_label']] ?> border"><?= (int) $p['score'] ?></span>
                            <?php if ($p['rating'] !== null): ?><span class="small text-secondary"><i class="bi bi-star-fill text-warning"></i> <?= e($p['rating']) ?></span><?php endif; ?>
                            <?php if ((int) ($p['view_count'] ?? 0)): ?><span class="small text-info-emphasis" title="Opened the demo, last on <?= e(format_date($p['last_viewed_at'], 'd M, H:i')) ?>"><i class="bi bi-eye"></i> <?= (int) $p['view_count'] ?></span><?php endif; ?>
                            <?php if ($p['next_followup']): ?><span class="small ms-auto<?= $p['next_followup'] <= date('Y-m-d') ? ' text-danger fw-semibold' : ' text-secondary' ?>"><i class="bi bi-calendar-event"></i> <?= e(format_date($p['next_followup'], 'd M')) ?></span><?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
</div>
<script src="<?= e(asset('vendor/sortablejs/Sortable.min.js')) ?>"></script>
<?php endif; ?>
<script src="<?= e(asset('admin/prospects.js')) ?>"></script>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
