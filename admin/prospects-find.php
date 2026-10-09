<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Find businesses: Google Places Text Search → the import preview → prospects with source "places" (Phase 6A-5).
// GET:  the search form | ?search=<id> the preview of a stored search (kept 24 hours)
// POST: estimate (the form → how many API calls, the limits; an answer from the cache opens at once)
//       run (confirmed: ask Google) | import (search, rows[] ticked)

ProspectRepository::ready() || redirect(admin_url('prospects.php'));
$self = admin_url('prospects-find.php');
$ready = Places::ready();
$rules = ProspectRules::settings();
$categories = array_column($rules['categories'], 'label');
$form = ['category' => '', 'category_other' => '', 'city' => '', 'state' => '', 'country' => 'IN', 'near' => '', 'radius' => '5', 'max' => (string) Places::PAGE];
$last = AppSettings::get('places_form', []);
foreach (['city', 'state', 'country'] as $k) {
    $form[$k] = is_string($last[$k] ?? null) ? $last[$k] : $form[$k];
}
$errors = [];
$estimate = null;

if (is_post()) {
    csrf_verify();
    $ready || abort(400, 'Run migration 015 first.');
    $action = input('action');

    if ($action === 'import') {
        $search = Places::find(input_int('search'));
        if (!$search) {
            flash('danger', 'This search is older than ' . Places::CACHE_HOURS . ' hours; its results are no longer kept. Search again.');
            redirect($self);
        }
        $params = Places::paramsOf($search);
        $ticked = array_flip(array_map('intval', (array) ($_POST['rows'] ?? [])));
        $count = ['new' => 0, 'dnc' => 0];
        DB::transaction(function () use ($search, $params, $ticked, &$count) {
            $rows = Places::rows($search);
            $lines = $rows ? ProspectImport::analyze(array_combine(range(1, count($rows)), $rows), Places::MAP, 'skip', (string) $params['country']) : [];
            foreach ($lines as $l) {
                if (!isset($ticked[$l['row']]) || !in_array($l['action'], ['new', 'dnc'], true)) {
                    continue; // not ticked, or a duplicate / an error: never imported
                }
                $id = ProspectRepository::create($l['clean'], 'places', Places::label($params), $l['action'] === 'dnc' ? 'dnc' : 'new');
                DB::update('prospects', ['google_fetched_at' => $search['created_at']], ['id' => $id]); // the day the data came from Google
                $count[$l['action']]++;
            }
        });
        flash($count['new'] + $count['dnc'] ? 'success' : 'warning', $count['new'] + $count['dnc']
            ? "{$count['new']} prospect(s) imported" . ($count['dnc'] ? ", {$count['dnc']} more as “Do not contact” (they asked before)" : '') . '. Their Google data counts as fresh for ' . ProspectGoogle::DAYS . ' days.'
            : 'Nothing was imported — tick the businesses you want.');
        redirect($count['new'] + $count['dnc'] ? admin_url('prospects.php') : $self . '?search=' . (int) $search['id']);
    }

    foreach ($form as $k => $_) {
        $form[$k] = input($k);
    }
    [$params, $errors] = Places::params(['category' => $form['category'] === '_other' || $form['category'] === '' ? $form['category_other'] : $form['category']] + $form);
    if (!$errors) {
        AppSettings::set('places_form', ['city' => $params['city'], 'state' => $params['state'], 'country' => $params['country']]);
        if ($hit = Places::cached($params)) { // the same search within 24 hours: free
            flash('info', 'Shown from the cache of ' . format_date($hit['created_at'], 'd M, H:i') . ' — no API call was made.');
            redirect($self . '?search=' . (int) $hit['id']);
        }
        $calls = Places::callsFor($params['max']);
        if ($action === 'run') {
            try {
                set_time_limit(120);
                $search = Places::search($params);
                $note = (string) (Places::paramsOf($search)['note'] ?? '');
                flash($note !== '' ? 'warning' : 'success', "{$search['result_count']} businesses found with {$search['calls']} API call(s)." . ($note !== '' ? ' ' . $note : ''));
                redirect($self . '?search=' . (int) $search['id']);
            } catch (RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }
        $estimate = ['params' => $params, 'calls' => $calls, 'blocked' => Places::blocked($calls)];
    }
}

$search = $ready && query_int('search') ? Places::find(query_int('search')) : null;
if ($ready && query_int('search') && !$search) {
    flash('warning', 'That search is older than ' . Places::CACHE_HOURS . ' hours; its results are no longer kept.');
    redirect($self);
}
$lines = [];
if ($search) {
    $searchParams = Places::paramsOf($search);
    $rows = Places::rows($search);
    $lines = $rows ? ProspectImport::analyze(array_combine(range(1, count($rows)), $rows), Places::MAP, 'skip', (string) $searchParams['country']) : [];
    $types = array_count_values(array_column($lines, 'action'));
    $blueprintNames = array_column(BlueprintRepository::all(), 'name', 'key');
}
$limits = $ready ? Places::limits() : ['daily' => 0, 'monthly' => 0];
$month = $ready ? Places::callsThisMonth() : 0;
$today = $ready ? Places::searchesToday() : 0;

$pageTitle = 'Find businesses';
$activeNav = 'prospects';
require __DIR__ . '/partials/header.php';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('prospects.php')) ?>"><i class="bi bi-arrow-left"></i> Prospects</a>
    <?php if ($search): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e($self) ?>"><i class="bi bi-search"></i> New search</a><?php endif; ?>
    <?php if ($ready): ?>
        <span class="small text-secondary ms-auto">This month <strong><?= (int) $month ?></strong> / <?= (int) $limits['monthly'] ?> API calls · today <strong><?= (int) $today ?></strong> / <?= (int) $limits['daily'] ?> searches · <a href="<?= e(admin_url('settings.php')) ?>#places">limits</a></span>
    <?php endif; ?>
</div>

<?php if (!$ready): ?>
    <div class="alert alert-warning">Run <code>database/migrations/015_places.sql</code> in phpMyAdmin to find businesses.</div>
<?php elseif (!Places::configured()): ?>
    <div class="alert alert-warning">Set <code>GOOGLE_PLACES_KEY</code> in <code>config.php</code> (a key of a Google Cloud project with “Places API (New)” switched on).</div>
<?php elseif ($search): ?>
    <form method="post" action="<?= e($self) ?>" id="findImport">
        <?= csrf_field() ?><input type="hidden" name="action" value="import"><input type="hidden" name="search" value="<?= (int) $search['id'] ?>">
        <div class="card shadow-sm">
            <div class="card-header bg-body d-flex flex-wrap align-items-center gap-2">
                <span class="fw-semibold"><?= e(Places::label($searchParams)) ?></span>
                <span class="small text-secondary"><?= count($lines) ?> found · <?= (int) ($types['new'] ?? 0) ?> new · <?= (int) ($types['skip'] ?? 0) ?> already a prospect<?= !empty($types['dnc']) ? ' · ' . (int) $types['dnc'] . ' do not contact' : '' ?><?= !empty($types['error']) ? ' · ' . (int) $types['error'] . ' unusable' : '' ?>
                    · searched <?= e(format_date($search['created_at'], 'd M, H:i')) ?>, kept <?= Places::CACHE_HOURS ?> hours</span>
                <button class="btn btn-sm btn-primary ms-auto" type="submit"<?= empty($types['new']) && empty($types['dnc']) ? ' disabled' : '' ?>><i class="bi bi-box-arrow-in-down"></i> Import ticked</button>
            </div>
            <?php if (!$lines): ?>
                <div class="card-body text-secondary">Google found nothing for this search.</div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light"><tr>
                        <th style="width: 2rem"><input class="form-check-input" type="checkbox" data-find-all aria-label="Tick all new ones" checked></th>
                        <th>Business</th><th>Phone</th><th>Website</th><th>Rating</th><th>Score</th><th>Blueprint</th><th>Import</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($lines as $l): $c = $l['clean']; $can = in_array($l['action'], ['new', 'dnc'], true); $kind = ProspectRules::websiteKind((string) ($c['website'] ?? ''), $rules); ?>
                        <tr class="<?= $l['action'] === 'skip' ? 'text-secondary' : ($l['action'] === 'dnc' ? 'table-danger' : '') ?>">
                            <td><?php if ($can): ?><input class="form-check-input" type="checkbox" name="rows[]" value="<?= (int) $l['row'] ?>" aria-label="Import <?= e((string) $c['name']) ?>"<?= $l['action'] === 'new' && ($c['score_label'] ?? '') !== 'excluded' ? ' checked' : '' ?> data-find-row><?php endif; ?></td>
                            <td><span class="fw-semibold"><?= e((string) $c['name']) ?></span><?= !empty($c['closed']) ? ' <span class="badge text-bg-dark">closed</span>' : '' ?>
                                <div class="text-secondary"><?= e((string) ($c['address'] ?? '')) ?><?php if (!empty($c['maps_url'])): ?> · <a href="<?= e((string) $c['maps_url']) ?>" target="_blank" rel="noopener noreferrer">Maps</a><?php endif; ?></div></td>
                            <td class="text-nowrap"><?= e((string) ($c['phone'] ?? '—')) ?></td>
                            <td><?php if ($kind === 'none'): ?><span class="text-success">none</span><?php else: ?><a href="<?= e((string) $c['website']) ?>" target="_blank" rel="noopener noreferrer"><?= $kind === 'social' ? 'social / listing' : 'own site' ?></a><?php endif; ?></td>
                            <td class="text-nowrap"><?= ($c['rating'] ?? null) !== null ? e((string) $c['rating']) . ' <span class="text-secondary">(' . (int) $c['review_count'] . ')</span>' : '—' ?></td>
                            <td><?php if (isset($c['score_label'])): ?><span class="badge text-bg-<?= ProspectRules::LABEL_COLORS[$c['score_label']] ?> border"><?= (int) $c['score'] ?> · <?= e(ProspectRules::LABELS[$c['score_label']]) ?></span><?php endif; ?></td>
                            <td><?= !empty($c['blueprint_key']) ? e($blueprintNames[$c['blueprint_key']] ?? 'missing') : '<span class="text-secondary">No blueprint</span>' ?></td>
                            <td><?php if ($l['action'] === 'new'): ?><span class="badge text-bg-success">New</span>
                                <?php elseif ($l['action'] === 'dnc'): ?><span class="badge text-bg-danger">Do not contact</span><div><?= e($l['why']) ?></div>
                                <?php elseif ($l['action'] === 'skip'): ?><span class="badge text-bg-secondary">Duplicate</span><div><?= e(str_replace(' of this file', ' of this search', $l['why'])) ?><?php if ($l['existing']): ?> · <a href="<?= e(admin_url('prospect.php', ['id' => $l['existing']['id']])) ?>"><?= e($l['existing']['name']) ?></a><?php endif; ?></div>
                                <?php else: ?><span class="badge text-bg-warning">Unusable</span><div><?= e($l['why']) ?></div><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <div class="card-footer bg-body small text-secondary">Business data: <strong>Google Maps</strong>. Kept here for <?= Places::CACHE_HOURS ?> hours; an imported prospect shows “Expired” <?= ProspectGoogle::DAYS ?> days after this search until you refresh or clear its Google fields.</div>
        </div>
    </form>
    <script>
    (function () {
        'use strict';
        var all = document.querySelector('[data-find-all]');
        if (all) { all.addEventListener('change', function () { document.querySelectorAll('[data-find-row]').forEach(function (b) { b.checked = all.checked; }); }); }
    })();
    </script>
<?php else: ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger py-2"><?= e($error) ?></div><?php endforeach; ?>

    <?php if ($estimate): $ep = $estimate['params']; ?>
        <form class="card shadow-sm border-primary mb-3" method="post" action="<?= e($self) ?>" data-find-run>
            <?= csrf_field() ?><input type="hidden" name="action" value="run">
            <?php foreach ($form as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
            <div class="card-body">
                <div class="fw-semibold mb-1">“<?= e(Places::label($ep)) ?>”, up to <?= (int) $ep['max'] ?> results</div>
                <p class="mb-2">This search takes <strong><?= $estimate['calls'] === 1 ? '1 API call' : 'up to ' . (int) $estimate['calls'] . ' API calls' ?></strong> (one per <?= Places::PAGE ?> results).
                    This month: <strong><?= (int) $month ?> / <?= (int) $limits['monthly'] ?></strong> calls used. Today: <strong><?= (int) $today ?> / <?= (int) $limits['daily'] ?></strong> searches.</p>
                <?php if ($estimate['blocked'] !== ''): ?>
                    <div class="alert alert-danger py-2 mb-0"><i class="bi bi-slash-circle"></i> <?= e($estimate['blocked']) ?></div>
                <?php else: ?>
                    <button class="btn btn-primary" type="submit"><i class="bi bi-search"></i> Search now</button>
                    <span class="small text-secondary ms-2">Phone, website and rating make each call an “Enterprise” one in Google’s price list. The same search is free again for <?= Places::CACHE_HOURS ?> hours.</span>
                <?php endif; ?>
            </div>
        </form>
    <?php endif; ?>

    <form class="card shadow-sm" method="post" action="<?= e($self) ?>" novalidate>
        <?= csrf_field() ?><input type="hidden" name="action" value="estimate">
        <div class="card-header bg-body fw-semibold"><i class="bi bi-binoculars"></i> Find businesses <span class="fw-normal small text-secondary">· Google Maps</span></div>
        <div class="card-body row g-3">
            <div class="col-md-4">
                <label class="form-label" for="ff-category">Kind of business</label>
                <select class="form-select" id="ff-category" name="category" data-find-category>
                    <option value="">Choose…</option>
                    <?php foreach ($categories as $label): ?><option value="<?= e($label) ?>"<?= $form['category'] === $label ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    <option value="_other"<?= $form['category'] === '_other' ? ' selected' : '' ?>>Something else…</option>
                </select>
                <input class="form-control mt-2<?= $form['category'] === '_other' ? '' : ' d-none' ?>" name="category_other" value="<?= e($form['category_other']) ?>" maxlength="60" placeholder="dentist, coaching centre, bakery…" aria-label="Other kind of business" data-find-other>
                <div class="form-text">This word is searched for and becomes the prospect’s category (it picks the blueprint).</div>
            </div>
            <div class="col-md-3"><label class="form-label" for="ff-city">City</label><input class="form-control" id="ff-city" name="city" value="<?= e($form['city']) ?>" maxlength="80"></div>
            <div class="col-md-3"><label class="form-label" for="ff-state">State</label><input class="form-control" id="ff-state" name="state" value="<?= e($form['state']) ?>" maxlength="80"></div>
            <div class="col-md-2"><label class="form-label" for="ff-country">Country</label><select class="form-select" id="ff-country" name="country"><?= select_options(ProspectImport::COUNTRIES, $form['country']) ?></select></div>
            <div class="col-md-4">
                <label class="form-label" for="ff-near">Near (optional)</label>
                <input class="form-control font-monospace" id="ff-near" name="near" value="<?= e($form['near']) ?>" maxlength="40" placeholder="19.3150,84.7941" inputmode="decimal">
                <div class="form-text">Latitude,longitude copied from Google Maps (right-click a point). Results near it come first; some can lie outside.</div>
            </div>
            <div class="col-md-2"><label class="form-label" for="ff-radius">Radius (km)</label><input class="form-control" type="number" id="ff-radius" name="radius" value="<?= e($form['radius']) ?>" min="1" max="<?= Places::MAX_RADIUS_KM ?>"></div>
            <div class="col-md-2"><label class="form-label" for="ff-max">Results</label><select class="form-select" id="ff-max" name="max"><?= select_options(array_combine(Places::SIZES, array_map(fn ($n) => "{$n} (" . Places::callsFor($n) . ' call' . ($n > Places::PAGE ? 's' : '') . ')', Places::SIZES)), $form['max']) ?></select></div>
            <div class="col-md-4 d-flex align-items-end"><button class="btn btn-outline-primary" type="submit"><i class="bi bi-calculator"></i> Check the cost</button></div>
        </div>
        <div class="card-footer bg-body small text-secondary">Nothing is sent to Google until you confirm on the next step. Asked for: name, address, location, types, open / closed, Maps link, phone, website, rating and number of ratings — never reviews or photos.</div>
    </form>
    <script>
    (function () {
        'use strict';
        var cat = document.querySelector('[data-find-category]'), other = document.querySelector('[data-find-other]');
        cat.addEventListener('change', function () { other.classList.toggle('d-none', cat.value !== '_other'); if (cat.value === '_other') { other.focus(); } });
        var run = document.querySelector('[data-find-run]');
        if (run) { run.addEventListener('submit', function () { var b = run.querySelector('button'); b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Searching…'; }); }
    })();
    </script>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
