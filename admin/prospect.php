<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// One prospect: details, score, blueprint, stage, notes, follow-up date, timeline.
// POST: save (details) | stage | blueprint | notes | note (a timeline entry) | convert (Won → client) | delete
//       photo_add (photos[]) | photo_delete (file)
//       google_refresh (1 API call) | google_clear | google_confirm (own[]) | website_check
// GET:  action=photo&f=<file> — one of its field photos (they are not served by the web server itself)

ProspectRepository::ready() || redirect(admin_url('prospects.php'));
$id = query_int('id') ?: input_int('id');
$p = ProspectRepository::find($id) ?? abort(404, 'Prospect not found.');
$self = admin_url('prospect.php', ['id' => $id]);
$errors = [];
$form = null;

if (query('action') === 'photo') {
    $path = ProspectPhotos::ready() ? ProspectPhotos::path($p, query('f')) : null;
    $path ?? abort(404, 'Photo not found.');
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

if (is_post()) {
    csrf_verify();
    switch (input('action')) {
        case 'save':
            $form = [];
            foreach (ProspectRepository::FIELDS as $f) {
                $form[$f] = input($f);
            }
            [$row, $problems] = ProspectRepository::clean($form);
            if ($problems) {
                $errors['name'] = 'Give the business name.';
            }
            foreach (['website' => 'Website', 'maps_url' => 'Google Maps link'] as $f => $label) {
                if ($form[$f] !== '' && $row[$f] === null) {
                    $errors[$f] = $label . ': use a full link (https://…).';
                }
            }
            if ($form['rating'] !== '' && $row['rating'] === null) {
                $errors['rating'] = 'Rating: a number from 0 to 5.';
            }
            $dup = !$errors ? ProspectRepository::duplicateOf($row, $id) : null;
            if ($dup) {
                $errors['name'] = "Another prospect is the same business (same {$dup['match']}): “{$dup['name']}”.";
            }
            if (!$errors) {
                ProspectRepository::update($id, ProspectRepository::rate($row, $p), 'Details edited');
                if (Places::ready()) {
                    ProspectGoogle::ownAfterEdit($p, $row); // what was changed by hand is own data from now on
                }
                flash('success', 'Saved. Score and blueprint were worked out again.');
                redirect($self);
            }
            break;

        case 'stage':
            if (ProspectRepository::setStage($p, input('stage'))) {
                flash('success', 'Stage: ' . ProspectRepository::STAGES[input('stage')] . '.' . (input('stage') === 'dnc' ? ' No demo or pitch will be made for this business.' : ''));
            }
            redirect($self);

        case 'blueprint':
            $key = input('blueprint');
            if ($key === 'auto') { // back to the category rules
                DB::update('prospects', ['blueprint_manual' => 0], ['id' => $id]);
                $fresh = ProspectRepository::find($id);
                ProspectRepository::update($id, ProspectRepository::rate(array_intersect_key($fresh, array_flip(array_merge(ProspectRepository::FIELDS, ['phone_key', 'name_key']))), $fresh), 'Blueprint back to automatic');
            } elseif ($key === '' || BlueprintRepository::find($key)) {
                ProspectRepository::setBlueprint($p, $key !== '' ? $key : null);
            }
            flash('success', 'Blueprint updated.');
            redirect($self);

        case 'notes':
            $date = input('next_followup');
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) ? $date : null;
            ProspectRepository::saveNotes($id, mb_substr(trim((string) ($_POST['notes'] ?? '')), 0, 5000), $date);
            if ($date !== ($p['next_followup'] ?: null)) {
                ProspectRepository::log($id, 'followup', $date ? 'Follow-up set for ' . format_date($date) : 'Follow-up date removed');
            }
            flash('success', 'Notes saved.');
            redirect($self);

        case 'note':
            $text = mb_substr(trim(input('text')), 0, 500);
            if ($text !== '') {
                ProspectRepository::log($id, 'note', $text);
            }
            redirect($self . '#timeline');

        case 'google_refresh':
        case 'google_clear':
        case 'google_confirm':
        case 'website_check':
            Places::ready() || abort(400, 'Run migration 015 first.');
            try {
                if (input('action') === 'google_refresh') {
                    $changed = ProspectGoogle::refresh($p);
                    flash('success', 'Google data refreshed (1 API call)' . ($changed ? ': ' . implode(', ', $changed) . ' changed.' : ' — nothing had changed.') . ' Fresh for ' . ProspectGoogle::DAYS . ' days.');
                } elseif (input('action') === 'google_clear') {
                    $cleared = ProspectGoogle::clear($p);
                    flash('success', $cleared ? 'Cleared: ' . implode(', ', $cleared) . '. The name, the place id and what you confirmed stay.' : 'There was nothing left from Google to clear.');
                } elseif (input('action') === 'google_confirm') {
                    ProspectGoogle::setConfirmed($p, array_map('strval', (array) ($_POST['own'] ?? [])));
                    flash('success', 'Saved. Confirmed fields are yours: they do not expire and are never cleared or overwritten.');
                } else {
                    $res = WebsiteCheck::check((string) $p['website']);
                    $row = array_intersect_key($p, array_flip(array_merge(ProspectRepository::FIELDS, ['phone_key', 'name_key']))) + ['website_status' => $res['status']];
                    ProspectRepository::update($id, ProspectRepository::rate($row, $p) + ['website_checked_at' => date('Y-m-d H:i:s')], 'Website checked: ' . WebsiteCheck::STATUSES[$res['status']] . ' (' . $res['detail'] . ')');
                    flash($res['status'] === 'ok' ? 'success' : 'warning', 'Website: ' . WebsiteCheck::STATUSES[$res['status']] . ' — ' . $res['detail'] . '.');
                }
            } catch (RuntimeException $e) {
                flash('danger', $e->getMessage());
            }
            redirect($self . '#google');

        case 'photo_add':
            ProspectPhotos::ready() || abort(400, 'Run migration 014 first.');
            $refused = ProspectPhotos::addUploads($p, $_FILES['photos'] ?? []);
            flash($refused ? 'warning' : 'success', $refused ? 'Not kept — ' . implode(' ', $refused) : 'Photo added.');
            redirect($self . '#photos');

        case 'photo_delete':
            ProspectPhotos::ready() || abort(400, 'Run migration 014 first.');
            ProspectPhotos::remove($p, input('file'));
            flash('success', 'Photo deleted.');
            redirect($self . '#photos');

        case 'convert':
            ProspectViews::ready() || abort(400, 'Run migration 013 first.');
            try {
                set_time_limit(120);
                $done = ProspectConvert::run($p, input('package'));
                flash('success', "“{$p['name']}” is a client now." . ($done['site_id'] ? ' Its demo became the client’s site (Draft, no domain yet).' : '')
                    . ($done['onboarding_url'] !== '' ? ' The onboarding link is ready below — send the welcome message.' : '') . ($done['note'] !== '' ? ' ' . $done['note'] : ''));
            } catch (Throwable $e) {
                flash('danger', 'Not converted: ' . $e->getMessage() . '.');
            }
            redirect($self . '#client');

        case 'delete':
            ProspectRepository::delete($p);
            flash('success', "“{$p['name']}” deleted." . ($p['stage'] === 'dnc' ? ' It stays remembered as “Do not contact”.' : ''));
            redirect(admin_url('prospects.php'));

        default:
            abort(400, 'Unknown action.');
    }
}

$v = $form ?? $p;
$parts = json_decode((string) ($p['score_json'] ?? ''), true) ?: [];
$blueprints = BlueprintRepository::all();
$blueprint = $p['blueprint_key'] ? BlueprintRepository::find($p['blueprint_key']) : null;
$rule = ProspectRules::blueprintFor((string) $p['category'], (string) $p['name'], (string) $p['country']);
$events = ProspectRepository::events($id);
$kind = ProspectRules::websiteKind((string) $p['website']);
$dnc = $p['stage'] === 'dnc';
$icons = ['imported' => 'box-arrow-in-down', 'updated' => 'pencil', 'stage' => 'signpost', 'note' => 'chat-left-text', 'followup' => 'calendar-event', 'demo' => 'window-stack', 'pitch' => 'whatsapp', 'view' => 'eye', 'won' => 'trophy'];
$demoReady = ProspectDemo::ready();
$demoSite = $demoReady && $p['site_id'] !== null ? SiteRepository::find((int) $p['site_id']) : null;
$demoBlock = $demoReady ? ProspectDemo::blocker($p) : 'Run database/migrations/012_prospect_demo.sql first.';
$pitchSettings = $demoReady ? Pitch::settings() : [];
$viewsReady = ProspectViews::ready();
$placesReady = Places::ready();
$googleState = $placesReady ? ProspectGoogle::state($p) : '';
$ownFields = $placesReady ? ProspectGoogle::own($p) : [];
$viewDays = $viewsReady ? array_reverse(ProspectViews::days($p), true) : [];
$viewClicks = $viewsReady ? ProspectViews::clicks($p) : [];
$client = $p['client_id'] !== null ? ClientRepository::find((int) $p['client_id']) : null;
$convertBlock = $viewsReady ? ProspectConvert::blocker($p) : '';
$onboardingUrl = $client && $viewsReady ? ProspectConvert::onboardingUrl($p) : '';
$followupDue = $viewsReady && !$client && $p['sent_at'] !== null && in_array($p['stage'], ['sent', 'viewed'], true);

$pageTitle = $p['name'];
$activeNav = 'prospects';
require __DIR__ . '/partials/header.php';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('prospects.php')) ?>"><i class="bi bi-arrow-left"></i> Prospects</a>
    <span class="badge text-bg-<?= ProspectRepository::STAGE_COLORS[$p['stage']] ?>"><?= e(ProspectRepository::STAGES[$p['stage']]) ?></span>
    <span class="badge text-bg-<?= ProspectRules::LABEL_COLORS[$p['score_label']] ?> border"><?= (int) $p['score'] ?> · <?= e(ProspectRules::LABELS[$p['score_label']]) ?></span>
    <?php if ($googleState === 'expired'): ?><a class="badge text-bg-danger text-decoration-none" href="#google">Google data expired</a><?php endif; ?>
    <span class="small text-secondary">from <?= e(ProspectRepository::QUICK_SOURCES[$p['source']] ?? ($p['source'] === 'places' ? 'Google Maps' : $p['source'])) ?><?= $p['source_ref'] ? ' · ' . e($p['source_ref']) : '' ?> · added <?= e(format_date($p['created_at'])) ?></span>
</div>
<?php if ($dnc): ?>
    <div class="alert alert-danger py-2"><i class="bi bi-slash-circle"></i> <strong>Do not contact.</strong> No demo and no pitch message is made for this business.</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-xl-7">
        <form class="card shadow-sm" method="post" action="<?= e($self) ?>" novalidate>
            <?= csrf_field() ?><input type="hidden" name="action" value="save">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-shop"></i> Business</div>
            <div class="card-body row g-3">
                <?php
                $input = function (string $name, string $label, string $col = 'col-md-6', string $type = 'text', string $extra = '') use ($v, $errors): string {
                    return '<div class="' . $col . '"><label class="form-label" for="p-' . $name . '">' . e($label) . '</label>'
                        . '<input class="form-control' . invalid($errors, $name) . '" type="' . $type . '" id="p-' . $name . '" name="' . $name . '" value="' . e((string) ($v[$name] ?? '')) . '"' . $extra . '>'
                        . field_error($errors, $name) . '</div>';
                };
                echo $input('name', 'Business name', 'col-md-8', 'text', ' maxlength="200" required');
                echo $input('category', 'Category', 'col-md-4', 'text', ' maxlength="150"');
                echo $input('phone', 'Phone', 'col-md-4', 'text', ' maxlength="30"');
                echo $input('whatsapp', 'WhatsApp', 'col-md-4', 'text', ' maxlength="30"');
                echo $input('country', 'Country (code or name)', 'col-md-4', 'text', ' maxlength="40"');
                echo $input('address', 'Address', 'col-12', 'text', ' maxlength="500"');
                echo $input('city', 'City', 'col-md-4', 'text', ' maxlength="100"');
                echo $input('state', 'State', 'col-md-4', 'text', ' maxlength="100"');
                echo $input('pincode', 'PIN / postal code', 'col-md-4', 'text', ' maxlength="12"');
                echo $input('website', 'Website', 'col-md-6', 'text', ' maxlength="500"');
                echo $input('maps_url', 'Google Maps link', 'col-md-6', 'text', ' maxlength="600"');
                echo $input('rating', 'Rating', 'col-md-3', 'text', ' maxlength="4" inputmode="decimal"');
                echo $input('review_count', 'Reviews', 'col-md-3', 'text', ' maxlength="8" inputmode="numeric"');
                echo $input('lat', 'Latitude', 'col-md-3', 'text', ' maxlength="14"');
                echo $input('lng', 'Longitude', 'col-md-3', 'text', ' maxlength="14"');
                echo $input('place_id', 'Google place id', 'col-md-8', 'text', ' maxlength="120"');
                ?>
                <div class="col-md-4 d-flex align-items-end">
                    <div class="form-check"><input type="hidden" name="closed" value="0"><input class="form-check-input" type="checkbox" id="p-closed" name="closed" value="1"<?= !empty($v['closed']) && $v['closed'] !== '0' ? ' checked' : '' ?>><label class="form-check-label" for="p-closed">Permanently closed</label></div>
                </div>
                <div class="col-12 d-flex flex-wrap gap-2">
                    <button class="btn btn-primary" type="submit">Save</button>
                    <?php if ($p['maps_url']): ?><a class="btn btn-outline-secondary" href="<?= e($p['maps_url']) ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-geo-alt"></i> Open in Maps</a><?php endif; ?>
                    <?php if ($kind !== 'none'): ?><a class="btn btn-outline-secondary" href="<?= e((string) $p['website']) ?>" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right"></i> Website</a><?php endif; ?>
                </div>
            </div>
        </form>

        <?php if (ProspectPhotos::ready()): $photos = ProspectPhotos::of($p); ?>
        <div class="card shadow-sm mt-3" id="photos">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-camera"></i> Photos <span class="fw-normal small text-secondary">· <?= count($photos) ?> of <?= ProspectPhotos::MAX ?> · seen only here</span></div>
            <div class="card-body">
                <?php if ($photos): ?>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <?php foreach ($photos as $file): $src = admin_url('prospect.php', ['id' => $id, 'action' => 'photo', 'f' => $file]); ?>
                            <div class="text-center">
                                <a href="<?= e($src) ?>" target="_blank" rel="noopener"><img class="rounded border" src="<?= e($src) ?>" alt="Photo of <?= e($p['name']) ?>" loading="lazy" style="width: 8rem; height: 8rem; object-fit: cover"></a>
                                <form method="post" action="<?= e($self) ?>" data-confirm="Delete this photo?" data-confirm-button="Delete"><?= csrf_field() ?><input type="hidden" name="action" value="photo_delete"><input type="hidden" name="file" value="<?= e($file) ?>"><button class="btn btn-sm btn-link link-danger p-0" type="submit">Delete</button></form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if (count($photos) < ProspectPhotos::MAX): ?>
                    <form method="post" action="<?= e($self) ?>" enctype="multipart/form-data" class="d-flex gap-2">
                        <?= csrf_field() ?><input type="hidden" name="action" value="photo_add">
                        <input class="form-control form-control-sm" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required aria-label="Add photos">
                        <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit">Add</button>
                    </form>
                    <div class="form-text">Shop front, visiting card, board / rate list. Saved again as a JPEG, max 1600 px.</div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="card shadow-sm mt-3" id="timeline">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-clock-history"></i> Timeline</div>
            <div class="card-body">
                <form method="post" action="<?= e($self) ?>" class="d-flex gap-2 mb-3">
                    <?= csrf_field() ?><input type="hidden" name="action" value="note">
                    <input class="form-control form-control-sm" name="text" maxlength="500" placeholder="Add a line: “Called, asked to message on Monday”…" aria-label="Timeline note" required>
                    <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit">Add</button>
                </form>
                <ul class="list-unstyled mb-0 small">
                    <?php foreach ($events as $ev): ?>
                        <li class="d-flex gap-2 py-1 border-top">
                            <i class="bi bi-<?= e($icons[$ev['type']] ?? 'dot') ?> text-secondary"></i>
                            <span class="flex-grow-1"><?= e((string) $ev['detail']) ?>
                                <?php $sentText = (string) ((json_decode((string) ($ev['meta_json'] ?? ''), true) ?: [])['text'] ?? ''); if ($sentText !== ''): ?>
                                    <details class="mt-1"><summary class="text-secondary">the message</summary><div class="border rounded p-2 mt-1 bg-body-tertiary" style="white-space: pre-wrap"><?= e($sentText) ?></div></details>
                                <?php endif; ?>
                            </span>
                            <span class="text-secondary text-nowrap"><?= e(format_date($ev['created_at'], 'd M Y, H:i')) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </div>

    <div class="col-xl-5">
        <div class="card shadow-sm">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-signpost-split"></i> Stage</div>
            <div class="card-body">
                <form method="post" action="<?= e($self) ?>" class="d-flex flex-wrap gap-1">
                    <?= csrf_field() ?><input type="hidden" name="action" value="stage">
                    <?php foreach (ProspectRepository::STAGES as $k => $label): ?>
                        <button class="btn btn-sm btn-<?= $k === $p['stage'] ? ProspectRepository::STAGE_COLORS[$k] : 'outline-secondary' ?>" type="submit" name="stage" value="<?= e($k) ?>"<?= $k === $p['stage'] ? ' disabled' : '' ?>
                            <?= $k === 'dnc' ? ' data-confirm-dnc' : '' ?>><?= e($label) ?></button>
                    <?php endforeach; ?>
                </form>
                <div class="form-text">In this stage since <?= e(format_date($p['stage_at'], 'd M Y, H:i')) ?>.</div>
            </div>
        </div>

        <?php if ($client): ?>
        <div class="card shadow-sm mt-3 border-success" id="client">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-trophy text-success"></i> Client</div>
            <div class="card-body">
                <p class="mb-2"><a class="fw-semibold" href="<?= e(admin_url('clients.php', ['action' => 'view', 'id' => $client['id']])) ?>"><?= e($client['business_name'] ?: $client['name']) ?></a>
                    <?php if ($demoSite): ?> · site <a href="<?= e(admin_url('sites.php', ['action' => 'edit', 'id' => $demoSite['id']])) ?>"><?= e($demoSite['name']) ?></a> <?= status_badge($demoSite['status']) ?> · <?= e(Options::label(Options::PACKAGES, (string) $demoSite['package'])) ?><?php endif; ?></p>
                <?php if ($onboardingUrl !== ''): ?>
                    <label class="form-label small mb-1" for="p-onboarding">Onboarding link</label>
                    <div class="input-group input-group-sm mb-3">
                        <input class="form-control font-monospace" id="p-onboarding" value="<?= e($onboardingUrl) ?>" readonly onclick="this.select()">
                        <?php if ($demoSite): ?><a class="btn btn-outline-secondary" href="<?= e(admin_url('onboarding.php', ['site' => $demoSite['id']])) ?>" title="Onboarding of this site"><i class="bi bi-ui-checks"></i></a><?php endif; ?>
                    </div>
                    <div class="small fw-semibold mb-1">Welcome message</div>
                    <?php $pitchGroup = 'welcome'; require __DIR__ . '/partials/pitch_box.php'; ?>
                <?php elseif ($demoSite): ?>
                    <p class="small text-secondary mb-0">No open onboarding link. Make one on the site’s <a href="<?= e(admin_url('onboarding.php', ['site' => $demoSite['id']])) ?>">Onboarding</a> page; the welcome message appears here then.</p>
                <?php else: ?>
                    <p class="small text-secondary mb-0">There was no demo site — create a site for this client.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php elseif ($viewsReady && $convertBlock === ''): ?>
        <form class="card shadow-sm mt-3<?= in_array($p['stage'], ['replied', 'meeting', 'won'], true) ? ' border-success' : '' ?>" id="client" method="post" action="<?= e($self) ?>"
              data-confirm="Make “<?= e($p['name']) ?>” a client? Its demo becomes the client’s own site (Draft)." data-confirm-button="Convert">
            <?= csrf_field() ?><input type="hidden" name="action" value="convert">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-trophy"></i> Won? Convert to a client</div>
            <div class="card-body">
                <div class="d-flex flex-wrap gap-2">
                    <select class="form-select form-select-sm w-auto" name="package" aria-label="Package"><?= select_options(Options::PACKAGES, 'basic') ?></select>
                    <button class="btn btn-sm btn-success" type="submit"><i class="bi bi-person-check"></i> Convert to client</button>
                </div>
                <div class="form-text">One step: a client is made from this prospect<?= $demoSite ? ', the demo site moves to it (Demo off, expiry removed, status Draft, no domain)' : ' (there is no demo site to hand over)' ?>, an onboarding link is made and the stage becomes Won.</div>
            </div>
        </form>
        <?php endif; ?>

        <?php if ($viewsReady && ($p['sent_at'] !== null || $viewDays)): ?>
        <div class="card shadow-sm mt-3" id="views">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-eye"></i> Demo views</div>
            <?php if (!$viewDays): ?>
                <div class="card-body small text-secondary">Has not opened the demo yet (as of the last sync).</div>
            <?php else: ?>
                <div class="card-body pb-2">
                    <div class="d-flex flex-wrap gap-3 small">
                        <div><div class="text-secondary">Views</div><div class="fs-5 fw-semibold"><?= (int) $p['view_count'] ?></div></div>
                        <div><div class="text-secondary">Days</div><div class="fs-5 fw-semibold"><?= (int) $p['view_days'] ?></div></div>
                        <div><div class="text-secondary">First seen</div><div class="fw-semibold"><?= e(format_date($p['first_viewed_at'], 'd M Y, H:i')) ?></div></div>
                        <div><div class="text-secondary">Last seen</div><div class="fw-semibold"><?= e(format_date($p['last_viewed_at'], 'd M Y, H:i')) ?></div></div>
                    </div>
                    <div class="mt-2 small">
                        <?php foreach (ProspectViews::CLICKS as $k => $label): ?>
                            <span class="badge text-bg-<?= !empty($viewClicks[$k]) ? 'success' : 'light border text-secondary' ?>"><?= e($label) ?> <?= (int) ($viewClicks[$k] ?? 0) ?></span>
                        <?php endforeach; ?>
                        <span class="text-secondary">buttons pressed</span>
                    </div>
                </div>
                <ul class="list-group list-group-flush small">
                    <?php foreach (array_slice($viewDays, 0, 10, true) as $day => $d): ?>
                        <li class="list-group-item d-flex gap-2"><span class="text-nowrap fw-semibold"><?= e(format_date($day, 'd M')) ?></span><span class="text-secondary"><?= e(ProspectViews::summary($d)) ?></span></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (!$client): ?>
        <div class="card shadow-sm mt-3" id="demo">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-window-stack"></i> Demo site</div>
            <div class="card-body">
                <?php if ($demoSite): $demoLink = ProspectDemo::link($p, $demoSite); $demoGone = ProspectDemo::expired($p); ?>
                    <div class="input-group input-group-sm mb-2">
                        <input class="form-control font-monospace" value="<?= e($demoLink) ?>" readonly aria-label="Demo link" onclick="this.select()">
                        <a class="btn btn-outline-secondary" href="<?= e(admin_url('preview.php', ['site' => $demoSite['id']])) ?>" target="_blank" rel="noopener" title="Preview here"><i class="bi bi-eye"></i></a>
                        <a class="btn btn-outline-secondary" href="<?= e(admin_url('sites.php', ['action' => 'edit', 'id' => $demoSite['id']])) ?>" title="Open the site"><i class="bi bi-pencil"></i></a>
                    </div>
                    <p class="small mb-0<?= $demoGone ? ' text-danger' : ' text-secondary' ?>"><?= $demoGone ? 'Expired on ' : 'The link works after you upload the export. Until ' ?><?= e(format_date($p['demo_expires_at'])) ?>.
                        <a href="<?= e(admin_url('prospect-demos.php', ['do' => 'export', 'ids' => $p['id']])) ?>">Export this demo</a></p>
                <?php elseif ($demoBlock === ''): ?>
                    <a class="btn btn-sm btn-primary" href="<?= e(admin_url('prospect-demos.php', ['do' => 'create', 'ids' => $p['id']])) ?>"><i class="bi bi-magic"></i> Create demo</a>
                    <span class="small text-secondary ms-1">from “<?= e($blueprint['name'] ?? '') ?>”, with this business’s name, phone, address and directions</span>
                <?php else: ?>
                    <p class="small text-secondary mb-0"><i class="bi bi-slash-circle"></i> No demo can be made: <?= e($demoBlock) ?>.</p>
                <?php endif; ?>
            </div>
        </div>

        <?php endif; ?>

        <?php if ($demoReady && !$client): ?>
        <div class="card shadow-sm mt-3" id="pitch">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-whatsapp"></i> Pitch message</div>
            <div class="card-body"><?php require __DIR__ . '/partials/pitch_box.php'; ?></div>
        </div>
        <?php endif; ?>

        <?php if ($followupDue): ?>
        <div class="card shadow-sm mt-3" id="followup">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-reply"></i> Follow-up <span class="fw-normal small text-secondary">· <?= (int) $p['followups_sent'] ?> sent · pitched <?= e(format_date($p['sent_at'], 'd M')) ?> · reminders on day <?= implode(' and ', ProspectFollowups::DAYS) ?></span></div>
            <div class="card-body"><?php $pitchGroup = 'followup'; require __DIR__ . '/partials/pitch_box.php'; ?></div>
        </div>
        <?php endif; ?>

        <?php $refetch = $placesReady && $googleState === '' && $p['source'] === 'places' && $p['place_id']; // cleared before: can be fetched again ?>
        <?php if ($placesReady && ($googleState !== '' || $kind === 'own' || $refetch)): ?>
        <div class="card shadow-sm mt-3<?= $googleState === 'expired' ? ' border-danger' : ($googleState === 'expiring' ? ' border-warning' : '') ?>" id="google">
            <div class="card-header bg-body fw-semibold d-flex align-items-center gap-2"><i class="bi bi-geo-alt"></i> <?= $googleState !== '' || $refetch ? 'Google data' : 'Website check' ?>
                <?php if ($googleState === 'expired'): ?><span class="badge text-bg-danger ms-auto">Expired</span>
                <?php elseif ($googleState === 'expiring'): ?><span class="badge text-bg-warning ms-auto">Expires <?= e(date('d M', (int) ProspectGoogle::expiresAt($p))) ?></span><?php endif; ?></div>
            <div class="card-body">
                <?php if ($googleState !== ''): ?>
                    <p class="small mb-2">From <strong>Google Maps</strong> on <?= e(format_date($p['google_fetched_at'], 'd M Y')) ?> · <?= $googleState === 'expired' ? 'older than ' . ProspectGoogle::DAYS . ' days: refresh it or clear it' : 'fresh until ' . e(date('d M Y', (int) ProspectGoogle::expiresAt($p))) ?>.
                        Nothing changes by itself.</p>
                    <form method="post" action="<?= e($self) ?>" class="mb-3">
                        <?= csrf_field() ?><input type="hidden" name="action" value="google_confirm">
                        <div class="small fw-semibold mb-1">Confirmed by me (my own data — never expires, never cleared):</div>
                        <div class="d-flex flex-wrap gap-3 small mb-2">
                            <?php foreach (ProspectGoogle::CONFIRMABLE as $f => $label): ?>
                                <div class="form-check"><input class="form-check-input" type="checkbox" id="own-<?= e($f) ?>" name="own[]" value="<?= e($f) ?>"<?= in_array($f, $ownFields, true) ? ' checked' : '' ?>><label class="form-check-label" for="own-<?= e($f) ?>"><?= e($label) ?></label></div>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($otherOwn = array_diff($ownFields, array_keys(ProspectGoogle::CONFIRMABLE))): ?><div class="small text-secondary mb-2">Also yours because you edited them: <?= e(implode(', ', $otherOwn)) ?>.</div><?php endif; ?>
                        <button class="btn btn-sm btn-outline-secondary" type="submit">Save</button>
                        <span class="small text-secondary ms-1">A field you change in “Business” counts as confirmed by itself; so do name, phone and WhatsApp once the business answers.</span>
                    </form>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if ($p['place_id']): ?>
                        <form method="post" action="<?= e($self) ?>" data-confirm="Ask Google for this business again? This is 1 API call (this month: <?= (int) Places::callsThisMonth() ?> / <?= (int) Places::limits()['monthly'] ?>)." data-confirm-button="Refresh" data-confirm-class="btn-primary"><?= csrf_field() ?><input type="hidden" name="action" value="google_refresh"><button class="btn btn-sm btn-outline-primary" type="submit"<?= Places::configured() ? '' : ' disabled' ?>><i class="bi bi-arrow-repeat"></i> Refresh (1 call)</button></form>
                        <?php endif; ?>
                        <form method="post" action="<?= e($self) ?>" data-confirm="Clear what came from Google? Address, PIN, coordinates, rating, reviews, website, Maps link and the phone are emptied unless you confirmed them. The name and the place id stay." data-confirm-button="Clear"><?= csrf_field() ?><input type="hidden" name="action" value="google_clear"><button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-eraser"></i> Clear Google fields</button></form>
                    </div>
                <?php elseif ($refetch): ?>
                    <p class="small mb-2">Its Google fields were cleared. The place id is kept, so the data of <strong>Google Maps</strong> can be fetched again.</p>
                    <form method="post" action="<?= e($self) ?>" data-confirm="Ask Google for this business again? This is 1 API call (this month: <?= (int) Places::callsThisMonth() ?> / <?= (int) Places::limits()['monthly'] ?>)." data-confirm-button="Fetch" data-confirm-class="btn-primary"><?= csrf_field() ?><input type="hidden" name="action" value="google_refresh"><button class="btn btn-sm btn-outline-primary" type="submit"<?= Places::configured() ? '' : ' disabled' ?>><i class="bi bi-arrow-repeat"></i> Fetch again (1 call)</button></form>
                <?php endif; ?>
                <?php if ($kind === 'own'): ?>
                    <div class="d-flex flex-wrap align-items-center gap-2 small<?= $googleState !== '' ? ' border-top mt-3 pt-3' : '' ?>">
                        <span>Website: <?php if ($p['website_status']): ?><span class="badge text-bg-<?= ['ok' => 'success', 'no_https' => 'warning', 'broken' => 'danger'][$p['website_status']] ?? 'secondary' ?>"><?= e(WebsiteCheck::STATUSES[$p['website_status']] ?? $p['website_status']) ?></span> <span class="text-secondary">checked <?= e(format_date($p['website_checked_at'], 'd M, H:i')) ?></span><?php else: ?><span class="text-secondary">not checked yet</span><?php endif; ?></span>
                        <form method="post" action="<?= e($self) ?>" class="ms-auto"><?= csrf_field() ?><input type="hidden" name="action" value="website_check"><button class="btn btn-sm btn-outline-secondary" type="submit"><i class="bi bi-globe2"></i> Check website</button></form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="card shadow-sm mt-3">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-speedometer2"></i> Score <?= (int) $p['score'] ?> / 100</div>            <ul class="list-group list-group-flush small">
                <?php foreach ($parts as [$text, $points]): ?>
                    <li class="list-group-item d-flex"><span class="flex-grow-1"><?= e((string) $text) ?></span><span class="fw-semibold<?= $points > 0 ? ' text-success' : ' text-secondary' ?>"><?= $points > 0 ? '+' . (int) $points : '0' ?></span></li>
                <?php endforeach; ?>
            </ul>
            <div class="card-footer bg-body small text-secondary">Weights and limits: <a href="<?= e(admin_url('settings.php')) ?>">Settings</a>.</div>
        </div>

        <form class="card shadow-sm mt-3" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="blueprint">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-bookmarks"></i> Blueprint for the demo</div>
            <div class="card-body">
                <p class="small mb-2">
                    <?php if ($blueprint): ?>
                        <strong><?= e($blueprint['name']) ?></strong> — <?= (int) $p['blueprint_manual'] ? 'chosen by hand' : 'from the category (“' . e($rule['rule']) . '” rule)' ?>.
                    <?php elseif ($p['blueprint_key']): ?>
                        <span class="text-danger">The chosen blueprint no longer exists.</span>
                    <?php else: ?>
                        <strong>No blueprint</strong> — <?= (int) $p['blueprint_manual'] ? 'set by hand' : 'no category rule matches “' . e((string) ($p['category'] ?: $p['name'])) . '”' ?>. No demo can be made until one is chosen.
                    <?php endif; ?>
                </p>
                <div class="d-flex gap-2">
                    <select class="form-select form-select-sm" name="blueprint" aria-label="Blueprint">
                        <option value="auto">Automatic (from the category)</option>
                        <?php foreach ($blueprints as $b): ?><option value="<?= e($b['key']) ?>"<?= (int) $p['blueprint_manual'] && $b['key'] === $p['blueprint_key'] ? ' selected' : '' ?>><?= e($b['name']) ?></option><?php endforeach; ?>
                        <option value=""<?= (int) $p['blueprint_manual'] && !$p['blueprint_key'] ? ' selected' : '' ?>>No blueprint</option>
                    </select>
                    <button class="btn btn-sm btn-outline-primary" type="submit">Set</button>
                </div>
            </div>
        </form>

        <form class="card shadow-sm mt-3" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="notes">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-journal-text"></i> Notes and follow-up</div>
            <div class="card-body">
                <textarea class="form-control mb-2" name="notes" rows="5" maxlength="5000" aria-label="Notes" placeholder="Owner’s name, what they said, what they need…"><?= e((string) $p['notes']) ?></textarea>
                <label class="form-label small" for="p-followup">Next follow-up</label>
                <div class="d-flex gap-2">
                    <input class="form-control form-control-sm" type="date" id="p-followup" name="next_followup" value="<?= e((string) $p['next_followup']) ?>" style="max-width: 12rem">
                    <button class="btn btn-sm btn-primary" type="submit">Save</button>
                </div>
            </div>
        </form>

        <form method="post" action="<?= e($self) ?>" class="mt-3 text-end" data-confirm="Delete “<?= e($p['name']) ?>”? Its timeline goes with it." data-confirm-button="Delete">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete">
            <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i> Delete prospect</button>
        </form>
    </div>
</div>
<script>
document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-confirm-dnc]') && !window.confirm('Mark as “Do not contact”? No demo or pitch will ever be made for this business, and it is remembered even if you delete it.')) {
        ev.preventDefault();
    }
});
</script>
<script src="<?= e(asset('admin/pitch.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
