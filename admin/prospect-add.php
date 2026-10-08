<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Quick add: one prospect, typed in on the phone while standing in front of the shop (Phase 6A-4).
// The same cleaning, score, blueprint, duplicate check and "do not contact" memory as an import.
// POST: name, category (a list) or category_other, phone, area, city, notes, source (field | referral | social),
//       country (remembered), referred_by (referral), social_link (social), photos[] (max 3)

ProspectRepository::ready() || redirect(admin_url('prospects.php'));
$self = admin_url('prospect-add.php');
$photosReady = ProspectPhotos::ready();
$rules = ProspectRules::settings();
$categories = array_column($rules['categories'], 'label');
$errors = [];
$duplicate = null;
$last = AppSettings::get('quick_add', []);
$form = ['name' => '', 'category' => '', 'category_other' => '', 'phone' => '', 'area' => '', 'city' => (string) ($last['city'] ?? ''),
         'country' => isset(ProspectImport::COUNTRIES[$last['country'] ?? '']) ? $last['country'] : 'IN', 'notes' => '',
         'source' => isset(ProspectRepository::QUICK_SOURCES[$last['source'] ?? '']) ? $last['source'] : 'field', 'referred_by' => '', 'social_link' => ''];

if (is_post()) {
    csrf_verify();
    foreach ($form as $k => $_) {
        $form[$k] = $k === 'notes' ? trim((string) ($_POST['notes'] ?? '')) : input($k);
    }
    $source = isset(ProspectRepository::QUICK_SOURCES[$form['source']]) ? $form['source'] : 'field';
    $form['source'] = $source;
    $category = $form['category'] === '_other' || $form['category'] === '' ? $form['category_other'] : $form['category'];
    $social = $source === 'social' ? $form['social_link'] : '';
    [$row, $problems] = ProspectRepository::clean([
        'name' => $form['name'], 'category' => $category, 'phone' => $form['phone'], 'address' => $form['area'], 'city' => $form['city'],
        'country' => isset(ProspectImport::COUNTRIES[$form['country']]) ? $form['country'] : 'IN', 'website' => $social,
    ]);
    if ($problems) {
        $errors['name'] = 'Give the business name.';
    }
    if ($social !== '' && $row['website'] === null) {
        $errors['social_link'] = 'Use the full link of the page (https://…).';
    }
    if ($form['phone'] !== '' && $row['phone_key'] === null) {
        $errors['phone'] = 'This does not look like a phone number.';
    }
    if (!$errors && ($duplicate = ProspectRepository::duplicateOf($row))) {
        $errors['duplicate'] = "Already a prospect (same {$duplicate['match']}).";
    }
    if (!$errors) {
        $dnc = ProspectRepository::isSuppressed($row); // asked not to be contacted before, and was deleted since
        $ref = $source === 'referral' ? mb_substr(trim($form['referred_by']), 0, 100) : '';
        $id = ProspectRepository::create(ProspectRepository::rate($row, null, $rules), $source, $ref, $dnc ? 'dnc' : 'new');
        if ($form['notes'] !== '') {
            ProspectRepository::saveNotes($id, mb_substr($form['notes'], 0, 5000), null);
        }
        $refused = $photosReady && isset($_FILES['photos']) ? ProspectPhotos::addUploads(ProspectRepository::find($id), $_FILES['photos']) : [];
        AppSettings::set('quick_add', ['city' => (string) $row['city'], 'country' => $row['country'], 'source' => $source]);
        $p = ProspectRepository::find($id);
        flash($dnc ? 'warning' : 'success', "“{$p['name']}” added"
            . ($dnc ? ' as “Do not contact”: this business asked not to be contacted before.' : ': score ' . (int) $p['score'] . ' (' . ProspectRules::LABELS[$p['score_label']] . '), blueprint '
                . ($p['blueprint_key'] ? (BlueprintRepository::find($p['blueprint_key'])['name'] ?? 'missing') : 'none') . '.')
            . ($refused ? ' Photos not kept — ' . implode(' ', $refused) : ''));
        redirect(input('then') === 'open' ? admin_url('prospect.php', ['id' => $id]) : $self . '?added=' . $id);
    }
}

$added = query_int('added') ? ProspectRepository::find(query_int('added')) : null;
$pageTitle = 'Quick add prospect';
$activeNav = 'prospects';
require __DIR__ . '/partials/header.php';
?>
<div class="mx-auto" style="max-width: 34rem">
    <div class="d-flex align-items-center gap-2 mb-3">
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('prospects.php')) ?>"><i class="bi bi-arrow-left"></i> Prospects</a>
        <?php if ($added): ?><a class="btn btn-sm btn-outline-primary ms-auto text-truncate" href="<?= e(admin_url('prospect.php', ['id' => $added['id']])) ?>">Open “<?= e($added['name']) ?>”</a><?php endif; ?>
    </div>

    <?php if ($duplicate): ?>
        <div class="alert alert-warning">
            <div class="fw-semibold"><i class="bi bi-people"></i> <?= e($errors['duplicate']) ?></div>
            <div class="small"><?= e($duplicate['name']) ?><?= $duplicate['city'] ? ', ' . e($duplicate['city']) : '' ?> · <?= e(ProspectRepository::STAGES[$duplicate['stage']]) ?> · added <?= e(format_date($duplicate['created_at'])) ?></div>
            <a class="btn btn-sm btn-warning mt-2" href="<?= e(admin_url('prospect.php', ['id' => $duplicate['id']])) ?>">Open it</a>
            <div class="small mt-2">Nothing was saved. Change the phone or the name if this is another business.</div>
        </div>
    <?php endif; ?>

    <form class="card shadow-sm" method="post" action="<?= e($self) ?>" enctype="multipart/form-data" novalidate>
        <?= csrf_field() ?>
        <div class="card-body d-grid gap-3">
            <div>
                <label class="form-label" for="qa-name">Business name</label>
                <input class="form-control form-control-lg<?= invalid($errors, 'name') ?>" id="qa-name" name="name" value="<?= e($form['name']) ?>" maxlength="200" required autocomplete="off" autocapitalize="words">
                <?= field_error($errors, 'name') ?>
            </div>
            <div>
                <label class="form-label" for="qa-category">Category</label>
                <select class="form-select form-select-lg" id="qa-category" name="category" data-qa-category>
                    <option value="">Choose…</option>
                    <?php foreach ($categories as $label): ?><option value="<?= e($label) ?>"<?= $form['category'] === $label ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    <option value="_other"<?= $form['category'] === '_other' ? ' selected' : '' ?>>Something else…</option>
                </select>
                <input class="form-control mt-2<?= $form['category'] === '_other' ? '' : ' d-none' ?>" name="category_other" value="<?= e($form['category_other']) ?>" maxlength="150" placeholder="What kind of business? (tailor, coaching centre…)" aria-label="Other category" data-qa-other>
            </div>
            <div>
                <label class="form-label" for="qa-phone">Phone</label>
                <input class="form-control form-control-lg<?= invalid($errors, 'phone') ?>" id="qa-phone" name="phone" value="<?= e($form['phone']) ?>" maxlength="30" type="tel" inputmode="tel" autocomplete="off">
                <?= field_error($errors, 'phone') ?>
                <div class="form-text">Without a phone number the prospect is saved as “No contact”.</div>
            </div>
            <div class="row g-2">
                <div class="col-7"><label class="form-label" for="qa-area">Area / street</label><input class="form-control" id="qa-area" name="area" value="<?= e($form['area']) ?>" maxlength="500" autocapitalize="words"></div>
                <div class="col-5"><label class="form-label" for="qa-city">City</label><input class="form-control" id="qa-city" name="city" value="<?= e($form['city']) ?>" maxlength="100" autocapitalize="words"></div>
                <div class="col-12"><select class="form-select form-select-sm w-auto" name="country" aria-label="Country"><?= select_options(ProspectImport::COUNTRIES, $form['country']) ?></select></div>
            </div>
            <div>
                <div class="form-label">Where from</div>
                <div class="btn-group w-100" role="group" aria-label="Source">
                    <?php foreach (ProspectRepository::QUICK_SOURCES as $k => $label): ?>
                        <input class="btn-check" type="radio" name="source" id="qa-source-<?= e($k) ?>" value="<?= e($k) ?>"<?= $form['source'] === $k ? ' checked' : '' ?> data-qa-source>
                        <label class="btn btn-outline-primary py-2" for="qa-source-<?= e($k) ?>"><?= e($label) ?></label>
                    <?php endforeach; ?>
                </div>
                <input class="form-control mt-2<?= $form['source'] === 'referral' ? '' : ' d-none' ?>" name="referred_by" value="<?= e($form['referred_by']) ?>" maxlength="100" placeholder="Who told you? (optional)" aria-label="Referred by" data-qa-for="referral">
                <input class="form-control mt-2<?= $form['source'] === 'social' ? '' : ' d-none' ?><?= invalid($errors, 'social_link') ?>" name="social_link" value="<?= e($form['social_link']) ?>" maxlength="500" inputmode="url" placeholder="Link of their page (optional)" aria-label="Social page" data-qa-for="social">
                <?= field_error($errors, 'social_link') ?>
            </div>
            <div>
                <label class="form-label" for="qa-notes">Notes</label>
                <textarea class="form-control" id="qa-notes" name="notes" rows="3" maxlength="5000" placeholder="Owner’s name, what they said, best time to call…"><?= e($form['notes']) ?></textarea>
            </div>
            <?php if ($photosReady): ?>
            <div>
                <label class="form-label" for="qa-photos">Photos <span class="text-secondary small">(max <?= ProspectPhotos::MAX ?>: shop front, visiting card, board / rate list)</span></label>
                <input class="form-control" id="qa-photos" name="photos[]" type="file" accept="image/jpeg,image/png,image/webp" multiple data-qa-photos data-max="<?= ProspectPhotos::MAX ?>">
                <div class="form-text" data-qa-photos-note>On a phone you can take the photo now or choose it from the gallery.<?= is_post() ? ' Choose the photos again — a browser does not keep them after an error.' : '' ?></div>
            </div>
            <?php else: ?>
                <div class="alert alert-warning small py-2 mb-0">Run <code>database/migrations/014_prospect_photos.sql</code> to add photos.</div>
            <?php endif; ?>
            <div class="d-grid gap-2">
                <button class="btn btn-primary btn-lg" type="submit" name="then" value="another"><i class="bi bi-plus-lg"></i> Save and add another</button>
                <button class="btn btn-outline-primary" type="submit" name="then" value="open">Save and open</button>
            </div>
        </div>
    </form>
</div>
<script>
(function () {
    'use strict';
    var cat = document.querySelector('[data-qa-category]'), other = document.querySelector('[data-qa-other]');
    cat.addEventListener('change', function () { other.classList.toggle('d-none', cat.value !== '_other'); if (cat.value === '_other') { other.focus(); } });
    document.querySelectorAll('[data-qa-source]').forEach(function (radio) {
        radio.addEventListener('change', function () {
            document.querySelectorAll('[data-qa-for]').forEach(function (el) { el.classList.toggle('d-none', el.dataset.qaFor !== radio.value); });
        });
    });
    var photos = document.querySelector('[data-qa-photos]');
    if (photos) {
        photos.addEventListener('change', function () {
            var note = document.querySelector('[data-qa-photos-note]'), max = parseInt(photos.dataset.max, 10);
            note.textContent = photos.files.length > max ? 'Only the first ' + max + ' photos are kept.' : photos.files.length + ' photo(s) chosen.';
            note.classList.toggle('text-danger', photos.files.length > max);
        });
    }
    document.querySelector('form[enctype]').addEventListener('submit', function () { // photos take a moment on mobile data
        var form = this;
        setTimeout(function () { form.querySelectorAll('button[type=submit]').forEach(function (b) { b.disabled = true; }); }, 0);
    });
})();
</script>
<?php require __DIR__ . '/partials/footer.php'; ?>
