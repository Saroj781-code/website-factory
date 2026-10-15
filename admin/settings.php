<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Settings of the admin panel. For now: prospecting (lead score, category → blueprint, auto-delete).
// POST: save | reset (back to the defaults) | rerate (work out every prospect's score again)
//       save_pitch (your name / phone / prices, daily limit, opt-out lines, templates, demo domain and days) | reset_pitch

$self = admin_url('settings.php');
$ready = ProspectRepository::ready();

if (is_post()) {
    csrf_verify();
    $ready || abort(400, 'Run migration 011 first.');
    $defaults = ProspectRules::defaults();
    switch (input('action')) {
        case 'save':
            $int = fn (mixed $v, int $min, int $max, int $fallback) => is_numeric($v) ? max($min, min($max, (int) $v)) : $fallback;
            $lines = fn (mixed $v, int $maxItems) => array_slice(array_values(array_unique(array_filter(array_map(
                fn ($l) => mb_substr(mb_strtolower(trim(strip_tags((string) $l))), 0, 60),
                preg_split('/[\r\n,]+/', is_string($v) ? $v : '') ?: []
            )))), 0, $maxItems);
            $s = [
                'weights' => [],
                'rating_min' => is_numeric($_POST['rating_min'] ?? null) ? max(0.0, min(5.0, round((float) $_POST['rating_min'], 1))) : $defaults['rating_min'],
                'reviews_min' => $int($_POST['reviews_min'] ?? null, 0, 100000, $defaults['reviews_min']),
                'hot' => $int($_POST['hot'] ?? null, 1, 100, $defaults['hot']),
                'warm' => $int($_POST['warm'] ?? null, 0, 100, $defaults['warm']),
                'social_domains' => array_values(array_filter($lines($_POST['social_domains'] ?? '', 200), fn ($d) => (bool) preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $d))),
                'no_blueprint' => $lines($_POST['no_blueprint'] ?? '', 100),
                'no_blueprint_exact' => $lines($_POST['no_blueprint_exact'] ?? '', 100),
                'categories' => [],
                'purge_months' => $int($_POST['purge_months'] ?? null, 0, 60, 0),
            ];
            foreach ($defaults['weights'] as $key => $default) {
                $s['weights'][$key] = $int($_POST['weights'][$key] ?? null, 0, 100, $default);
            }
            if ($s['warm'] >= $s['hot']) {
                flash('danger', '“Warm from” must be lower than “Hot from”.');
                redirect($self);
            }
            foreach ($defaults['categories'] as $rule) { // the set of rules is fixed; blueprint and keywords are yours
                $in = is_array($_POST['cat'][$rule['id']] ?? null) ? $_POST['cat'][$rule['id']] : [];
                $pick = fn (string $k) => is_string($in[$k] ?? null) && ($in[$k] === '' || BlueprintRepository::find($in[$k])) ? $in[$k] : '';
                $s['categories'][] = ['id' => $rule['id'], 'label' => $rule['label'], 'blueprint' => $pick('blueprint'), 'gulf_blueprint' => $pick('gulf_blueprint'),
                                      'keywords' => $lines($in['keywords'] ?? '', 100)];
            }
            AppSettings::set('prospecting', $s);
            if (isset($_POST['places_daily'], $_POST['places_monthly'])) { // limits of "Find businesses"
                AppSettings::set('places', ['daily' => $int($_POST['places_daily'], 0, 100, 5), 'monthly' => $int($_POST['places_monthly'], 0, 100000, 300)]);
            }
            $changed = ProspectRepository::rerate();
            flash('success', "Settings saved. {$changed} prospect(s) got a new score or blueprint.");
            redirect($self);

        case 'save_pitch':
            $line = fn (mixed $v, int $max) => mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags(is_string($v) ? $v : ''))), 0, $max);
            $block = fn (mixed $v) => mb_substr(trim(str_replace("\r\n", "\n", strip_tags(is_string($v) ? $v : ''))), 0, Pitch::MAX_LENGTH);
            $pitch = [
                'my_name' => $line($_POST['my_name'] ?? '', 80), 'my_phone' => $line($_POST['my_phone'] ?? '', 30),
                'price' => ['IN' => Pitch::amountOnly($line($_POST['price']['IN'] ?? '', 60)), 'SA' => Pitch::amountOnly($line($_POST['price']['SA'] ?? '', 60))],
                'daily_limit' => max(1, min(500, (int) ($_POST['daily_limit'] ?? 25))),
                'language' => isset(Pitch::LANGUAGES[$_POST['language'] ?? '']) ? $_POST['language'] : 'en',
                'optout' => [], 'templates' => [], 'formal' => [], 'price_blueprint' => [],
                'price_blueprint_known' => array_keys(Pitch::defaults()['price_blueprint']), // their defaults were on the form
            ];
            foreach ((array) ($_POST['price_blueprint'] ?? []) as $key => $text) { // a price text for the prospects of one blueprint
                if (is_string($text) && BlueprintRepository::find((string) $key) && Pitch::amountOnly($line($text, 60)) !== '') {
                    $pitch['price_blueprint'][(string) $key] = Pitch::amountOnly($line($text, 60));
                }
            }
            foreach (Pitch::formalDefaults() as $setKey => $langs) {
                foreach ($langs as $lang => $kinds) {
                    foreach ($kinds as $kind => $default) {
                        $text = $block($_POST['formal'][$setKey][$lang][$kind] ?? '');
                        if ($text !== '' && $text !== $default) {
                            $pitch['formal'][$setKey][$lang][$kind] = $text;
                        }
                    }
                }
            }
            $pitchDefaults = Pitch::defaults();
            foreach (Pitch::LANGUAGES as $lang => $label) {
                $pitch['optout'][$lang] = $line($_POST['optout'][$lang] ?? '', 300);
                foreach (Pitch::kinds() as $style => $styleLabel) {
                    $text = $block($_POST['templates'][$lang][$style] ?? '');
                    if ($text !== '' && $text !== $pitchDefaults['templates'][$lang][$style]) { // only what was changed is stored
                        $pitch['templates'][$lang][$style] = $text;
                    }
                }
            }
            $domain = rtrim($line($_POST['demo_domain'] ?? '', 200), '/');
            if (!preg_match('#^https?://[a-z0-9.-]+\.[a-z]{2,}(:\d+)?$#i', $domain)) {
                flash('danger', 'Demo address: use the form https://preview.example.com (no folder).');
                redirect($self . '#pitch');
            }
            AppSettings::set('pitch', $pitch);
            AppSettings::set('demos', ['domain' => $domain, 'days' => max(1, min(365, (int) ($_POST['demo_days'] ?? 30)))]);
            flash('success', 'Pitch and demo settings saved.');
            redirect($self . '#pitch');

        case 'reset_pitch':
            $keep = Pitch::settings();
            AppSettings::set('pitch', ['my_name' => $keep['my_name'], 'my_phone' => $keep['my_phone'], 'price' => $keep['price'], 'price_blueprint' => $keep['price_blueprint'], 'price_blueprint_known' => array_keys(Pitch::defaults()['price_blueprint']), 'daily_limit' => $keep['daily_limit'], 'language' => $keep['language']]);
            flash('success', 'Templates and opt-out lines are back to the built-in texts. Your name, phone and prices were kept.');
            redirect($self . '#pitch');

        case 'reset':
            AppSettings::set('prospecting', []);
            $changed = ProspectRepository::rerate();
            flash('success', "Back to the defaults. {$changed} prospect(s) got a new score or blueprint.");
            redirect($self);

        case 'rerate':
            flash('success', ProspectRepository::rerate() . ' prospect(s) got a new score or blueprint.');
            redirect($self);

        case 'purge':
            flash('success', ProspectRepository::purgeOld(true) . ' old Lost / Do-not-contact prospect(s) deleted.');
            redirect($self);

        default:
            abort(400, 'Unknown action.');
    }
}

$s = ProspectRules::settings();
$resolved = $ready ? ProspectRules::blueprintKeys($s) : [];
$blueprints = BlueprintRepository::all();
$options = array_column($blueprints, 'name', 'key');
$weightLabels = [
    'no_website' => 'No website', 'social_only' => 'Website is only a social page / listing', 'rating' => 'Rating at or above the limit',
    'reviews' => 'Reviews at or above the limit', 'blueprint' => 'A blueprint fits its category',
    'broken_site' => 'Its own website does not open (website check)', 'no_https' => 'Its own website has no https (website check)',
];
$max = $s['weights']['no_website'] + $s['weights']['rating'] + $s['weights']['reviews'] + $s['weights']['blueprint'];

$pageTitle = 'Settings';
$activeNav = 'settings';
require __DIR__ . '/partials/header.php';
?>
<?php if (!$ready): ?>
    <div class="alert alert-warning">Run <code>database/migrations/011_prospects.sql</code> in phpMyAdmin to use these settings.</div>
<?php else: ?>
<form method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="save">
    <div class="row g-3">
        <div class="col-xl-5">
            <div class="card shadow-sm">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-speedometer2"></i> Lead score (0–100)</div>
                <div class="card-body">
                    <?php foreach ($weightLabels as $key => $label): ?>
                        <div class="row g-2 align-items-center mb-2">
                            <label class="col-8 col-form-label col-form-label-sm" for="w-<?= e($key) ?>"><?= e($label) ?></label>
                            <div class="col-4"><div class="input-group input-group-sm"><span class="input-group-text">+</span><input class="form-control" type="number" id="w-<?= e($key) ?>" name="weights[<?= e($key) ?>]" value="<?= (int) $s['weights'][$key] ?>" min="0" max="100"></div></div>
                        </div>
                    <?php endforeach; ?>
                    <hr>
                    <div class="row g-2">
                        <div class="col-6"><label class="form-label small" for="s-rating">Rating limit</label><input class="form-control form-control-sm" type="number" step="0.1" min="0" max="5" id="s-rating" name="rating_min" value="<?= e(number_format((float) $s['rating_min'], 1)) ?>"></div>
                        <div class="col-6"><label class="form-label small" for="s-reviews">Reviews limit</label><input class="form-control form-control-sm" type="number" min="0" id="s-reviews" name="reviews_min" value="<?= (int) $s['reviews_min'] ?>"></div>
                        <div class="col-6"><label class="form-label small" for="s-hot">Hot from</label><input class="form-control form-control-sm" type="number" min="1" max="100" id="s-hot" name="hot" value="<?= (int) $s['hot'] ?>"></div>
                        <div class="col-6"><label class="form-label small" for="s-warm">Warm from</label><input class="form-control form-control-sm" type="number" min="0" max="100" id="s-warm" name="warm" value="<?= (int) $s['warm'] ?>"></div>
                    </div>
                    <p class="form-text mb-0">The most a business can get now is <strong><?= (int) min(100, $max) ?></strong> (no website + rating + reviews + blueprint). No phone number → “No contact” (0). Permanently closed → “Excluded”.</p>
                </div>
            </div>

            <div class="card shadow-sm mt-3">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-globe2"></i> Not a real website</div>
                <div class="card-body">
                    <label class="form-label small" for="s-social">A “website” on one of these is a social page or a listing (one per line)</label>
                    <textarea class="form-control font-monospace small" id="s-social" name="social_domains" rows="8"><?= e(implode("\n", $s['social_domains'])) ?></textarea>
                </div>
            </div>

            <?php if (Places::ready()): $placeLimits = Places::limits(); ?>
            <div class="card shadow-sm mt-3" id="places">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-binoculars"></i> Find businesses (Google Places)</div>
                <div class="card-body">
                    <div class="row g-2">
                        <div class="col-6"><label class="form-label small" for="s-places-daily">Searches per day</label><input class="form-control form-control-sm" type="number" min="0" max="100" id="s-places-daily" name="places_daily" value="<?= (int) $placeLimits['daily'] ?>"></div>
                        <div class="col-6"><label class="form-label small" for="s-places-monthly">API calls per month</label><input class="form-control form-control-sm" type="number" min="0" max="100000" id="s-places-monthly" name="places_monthly" value="<?= (int) $placeLimits['monthly'] ?>"></div>
                    </div>
                    <p class="form-text mb-0">Used this month: <strong><?= (int) Places::callsThisMonth() ?></strong> calls · today: <strong><?= (int) Places::searchesToday() ?></strong> searches. One call = up to 20 results; a Refresh of one prospect = 1 call. At a limit nothing more is sent to Google.
                        The key is <code>GOOGLE_PLACES_KEY</code> in config.php (<?= Places::configured() ? 'set' : 'not set' ?>).</p>
                </div>
            </div>
            <?php endif; ?>

            <div class="card shadow-sm mt-3">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-trash3"></i> Auto-delete</div>                <div class="card-body">
                    <label class="form-label small" for="s-purge">Delete Lost and Do-not-contact prospects after (months, 0 = never)</label>
                    <input class="form-control form-control-sm" type="number" min="0" max="60" id="s-purge" name="purge_months" value="<?= (int) $s['purge_months'] ?>" style="max-width: 8rem">
                    <p class="form-text mb-0">Counted from the day they got that stage; checked once a day when the Prospects page is opened. A deleted “Do not contact” business stays remembered (only a hash of its phone / place id), so an import cannot bring it back as new.</p>
                </div>
            </div>
        </div>

        <div class="col-xl-7">
            <div class="card shadow-sm">
                <div class="card-header bg-body fw-semibold"><i class="bi bi-bookmarks"></i> Category → blueprint</div>
                <div class="card-body">
                    <p class="small text-secondary">The first rule with a keyword in the business’s category wins (whole words; “salon” also matches “salons”). No rule → “No blueprint”: no demo is made until you choose one on the prospect’s page.</p>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="s-none">Never a blueprint by itself (checked first)</label>
                        <textarea class="form-control form-control-sm" id="s-none" name="no_blueprint" rows="2"><?= e(implode(', ', $s['no_blueprint'])) ?></textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="s-exact">No blueprint when the category is exactly this (to look at by hand)</label>
                        <input class="form-control form-control-sm" id="s-exact" name="no_blueprint_exact" value="<?= e(implode(', ', (array) $s['no_blueprint_exact'])) ?>">
                        <div class="form-text">“Hotel” alone is usually a place to stay; “Hotel &amp; Restaurant” or “Family restaurant” still become Restaurant.</div>
                    </div>
                    <?php foreach ($s['categories'] as $rule): [$own, $gulf] = $resolved[$rule['id']] ?? ['', '']; ?>
                        <div class="border rounded p-2 mb-2">
                            <div class="fw-semibold mb-1"><?= e($rule['label']) ?></div>
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label small mb-0" for="c-<?= e($rule['id']) ?>-b">Blueprint</label>
                                    <select class="form-select form-select-sm" id="c-<?= e($rule['id']) ?>-b" name="cat[<?= e($rule['id']) ?>][blueprint]"><?= select_options($options, (string) $rule['blueprint'], 'Automatic' . ($own !== '' ? ' — ' . ($options[$own] ?? $own) : ' — none found')) ?></select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small mb-0" for="c-<?= e($rule['id']) ?>-g">In Gulf countries (<?= e(implode(', ', ProspectRules::GULF)) ?>)</label>
                                    <select class="form-select form-select-sm" id="c-<?= e($rule['id']) ?>-g" name="cat[<?= e($rule['id']) ?>][gulf_blueprint]"><?= select_options($options, (string) $rule['gulf_blueprint'], 'Automatic' . ($gulf !== '' ? ' — ' . ($options[$gulf] ?? $gulf) : ' — none found')) ?></select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small mb-0" for="c-<?= e($rule['id']) ?>-k">Keywords (comma or new line)</label>
                                    <textarea class="form-control form-control-sm" id="c-<?= e($rule['id']) ?>-k" name="cat[<?= e($rule['id']) ?>][keywords]" rows="2"><?= e(implode(', ', (array) $rule['keywords'])) ?></textarea>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2 mt-3">
        <button class="btn btn-primary" type="submit"><i class="bi bi-check2"></i> Save and re-score all prospects</button>
    </div>
</form>

<?php $pitch = Pitch::settings(); $demoSettings = ProspectDemo::settings(); ?>
<form method="post" action="<?= e($self) ?>" class="mt-4" id="pitch">
    <?= csrf_field() ?><input type="hidden" name="action" value="save_pitch">
    <div class="card shadow-sm">
        <div class="card-header bg-body fw-semibold"><i class="bi bi-whatsapp"></i> Pitch messages and demos</div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-3"><label class="form-label small" for="pi-name">Your name <code>{my_name}</code></label><input class="form-control form-control-sm" id="pi-name" name="my_name" value="<?= e($pitch['my_name']) ?>" maxlength="80"></div>
                <div class="col-md-3"><label class="form-label small" for="pi-phone">Your phone <code>{my_phone}</code></label><input class="form-control form-control-sm" id="pi-phone" name="my_phone" value="<?= e($pitch['my_phone']) ?>" maxlength="30"></div>
                <div class="col-md-3"><label class="form-label small" for="pi-price-in">Price, India <code>{price}</code> <span class="text-secondary">(amount only: ₹4,999)</span></label><input class="form-control form-control-sm" id="pi-price-in" name="price[IN]" value="<?= e($pitch['price']['IN']) ?>" maxlength="60" placeholder="₹4,999"></div>
                <div class="col-md-3"><label class="form-label small" for="pi-price-sa">Price, Saudi Arabia <code>{price}</code> <span class="text-secondary">(SAR 499)</span></label><input class="form-control form-control-sm" id="pi-price-sa" name="price[SA]" value="<?= e($pitch['price']['SA']) ?>" maxlength="60" placeholder="SAR 499"></div>
                <div class="col-md-3"><label class="form-label small" for="pi-lang">Language shown first <span class="text-secondary">(Gulf: always English)</span></label><select class="form-select form-select-sm" id="pi-lang" name="language"><?= select_options(Pitch::LANGUAGES, $pitch['language']) ?></select></div>
                <div class="col-md-3"><label class="form-label small" for="pi-limit">New contacts a day (warning after)</label><input class="form-control form-control-sm" type="number" min="1" max="500" id="pi-limit" name="daily_limit" value="<?= (int) $pitch['daily_limit'] ?>"></div>
                <div class="col-md-4"><label class="form-label small" for="pi-domain">Demos are uploaded to</label><input class="form-control form-control-sm font-monospace" id="pi-domain" name="demo_domain" value="<?= e($demoSettings['domain']) ?>" maxlength="200"></div>
                <div class="col-md-2"><label class="form-label small" for="pi-days">A demo lasts (days)</label><input class="form-control form-control-sm" type="number" min="1" max="365" id="pi-days" name="demo_days" value="<?= (int) $demoSettings['days'] ?>"></div>
            </div>
            <p class="form-text">Fields: <code>{business}</code> <code>{city}</code> <code>{rating}</code> <code>{reviews}</code> <code>{demo_link}</code> <code>{price}</code> <code>{my_name}</code> <code>{my_phone}</code>; in the welcome message <code>{onboarding_link}</code>.
                In follow-ups, <code>[[{if_seen}…]]</code> is kept only when the demo was opened and <code>[[{if_unseen}…]]</code> only when it was not.
                A part in <code>[[double brackets]]</code> is left out when a field inside it is empty — so a business without a rating gets no half sentence. A price left empty: the price sentence is left out.</p>

            <?php foreach (Pitch::FORMAL_SETS as $setKey => $setLabel): ?>
            <h3 class="h6 mt-4"><i class="bi bi-<?= $setKey === 'hospital' ? 'hospital' : 'mortarboard' ?>"></i> <?= e($setLabel) ?> — own templates</h3>
            <p class="form-text mt-0"><?= $setKey === 'playschool' ? 'Friendly and respectful.' : 'Formal.' ?> Used for a prospect whose blueprint is <?= e(implode(' / ', array_map(fn ($t) => Options::BUSINESS_TYPES[$t] ?? $t, array_keys(Pitch::SET_FOR_TYPE, $setKey, true)))) ?>. English and Odia only; a prospect set to Hindi gets the English text. No “offer” message. Same fields as above.</p>
            <?php foreach (Pitch::FORMAL_LANGUAGES as $lang): ?>
                <div class="row g-3 mb-2" lang="<?= e($lang) ?>">
                    <?php foreach (Pitch::FORMAL_KINDS as $kind => $kindLabel): ?>
                        <div class="col-lg-3 col-md-6">
                            <label class="form-label small fw-semibold" for="formal-<?= e($setKey . '-' . $lang . '-' . $kind) ?>"><?= e(Pitch::LANGUAGES[$lang] . ' · ' . $kindLabel) ?></label>
                            <textarea class="form-control small" id="formal-<?= e($setKey . '-' . $lang . '-' . $kind) ?>" name="formal[<?= e($setKey) ?>][<?= e($lang) ?>][<?= e($kind) ?>]" rows="11" maxlength="<?= Pitch::MAX_LENGTH ?>"><?= e($pitch['formal'][$setKey][$lang][$kind]) ?></textarea>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
            <?php endforeach; ?>
            <h3 class="h6 mt-4"><i class="bi bi-tag"></i> Price by blueprint</h3>
            <p class="form-text mt-0">Optional. When a blueprint has an amount here, <code>{price}</code> is this amount for its prospects instead of the region’s price above. Write the amount only (₹4,999) — “Starting from” is in the templates, in each language.</p>
            <div class="row g-2 mb-3">
                <?php foreach ($blueprints as $b): ?>
                    <div class="col-lg-3 col-md-4 col-6"><label class="form-label small" for="pb-<?= e(md5($b['key'])) ?>"><?= e($b['name']) ?></label><input class="form-control form-control-sm" id="pb-<?= e(md5($b['key'])) ?>" name="price_blueprint[<?= e($b['key']) ?>]" value="<?= e((string) ($pitch['price_blueprint'][$b['key']] ?? '')) ?>" maxlength="60"></div>
                <?php endforeach; ?>
            </div>

            <ul class="nav nav-tabs" role="tablist">
                <?php foreach (Pitch::LANGUAGES as $lang => $label): ?>
                    <li class="nav-item"><button class="nav-link<?= $lang === $pitch['language'] ? ' active' : '' ?>" type="button" data-bs-toggle="tab" data-bs-target="#tpl-<?= e($lang) ?>" role="tab"><?= e($label) ?></button></li>
                <?php endforeach; ?>
            </ul>
            <div class="tab-content border border-top-0 rounded-bottom p-3">
                <?php foreach (Pitch::LANGUAGES as $lang => $label): ?>
                    <div class="tab-pane fade<?= $lang === $pitch['language'] ? ' show active' : '' ?>" id="tpl-<?= e($lang) ?>" role="tabpanel" lang="<?= e($lang) ?>">
                        <div class="row g-3">
                            <?php foreach (Pitch::kinds() as $style => $styleLabel): ?>
                                <div class="col-lg-4">
                                    <label class="form-label small fw-semibold" for="tpl-<?= e($lang . '-' . $style) ?>"><?= e($styleLabel) ?></label>
                                    <textarea class="form-control small" id="tpl-<?= e($lang . '-' . $style) ?>" name="templates[<?= e($lang) ?>][<?= e($style) ?>]" rows="12" maxlength="<?= Pitch::MAX_LENGTH ?>"><?= e($pitch['templates'][$lang][$style]) ?></textarea>
                                </div>
                            <?php endforeach; ?>
                            <div class="col-12">
                                <label class="form-label small fw-semibold" for="opt-<?= e($lang) ?>">Opt-out line — added to the end of every <?= e($label) ?> message</label>
                                <input class="form-control form-control-sm" id="opt-<?= e($lang) ?>" name="optout[<?= e($lang) ?>]" value="<?= e($pitch['optout'][$lang]) ?>" maxlength="300">
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <button class="btn btn-primary" type="submit"><i class="bi bi-check2"></i> Save pitch and demo settings</button>
                <button class="btn btn-outline-warning" type="submit" name="action" value="reset_pitch" data-confirm-reset>Built-in texts again</button>
            </div>
        </div>
    </div>
</form>
<script>
document.addEventListener('click', function (ev) {
    if (ev.target.closest('[data-confirm-reset]') && !window.confirm('Replace every template and opt-out line with the built-in text? Your name, phone and prices stay.')) { ev.preventDefault(); }
});
</script>

<div class="d-flex flex-wrap gap-2 mt-3 mb-4">
    <form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="rerate"><button class="btn btn-sm btn-outline-secondary" type="submit">Re-score all prospects now</button></form>
    <form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="purge"><button class="btn btn-sm btn-outline-secondary" type="submit">Run auto-delete now</button></form>
    <form method="post" action="<?= e($self) ?>" data-confirm="Put every prospecting setting back to its default?" data-confirm-button="Reset" data-confirm-class="btn-warning"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><button class="btn btn-sm btn-outline-warning" type="submit">Back to the defaults</button></form>
</div>
<?php endif; ?>
<?php require __DIR__ . '/partials/footer.php'; ?>
