<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\Renderer;
use Engine\UrlRules;

// Business info for one site: name, tagline, logo, phones, WhatsApp, email,
// address, map and opening hours. Used by placeholders, header/footer and contact sections.

const MAX_PHONES = 5;

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
$self = admin_url('site-info.php', ['site' => $siteId]);
$errors = [];

$stored = SiteRepository::info($siteId);
$form = [
    'name'     => $site['name'],
    'tagline'  => (string) ($stored['tagline'] ?? ''),
    'logo'     => (string) ($stored['logo'] ?? ''),
    'phones'   => array_values(array_filter($stored['phones_json'], 'is_string')),
    'whatsapp' => (string) ($stored['whatsapp'] ?? ''),
    'email'    => (string) ($stored['email'] ?? ''),
    'address'  => (string) ($stored['address'] ?? ''),
    'map_url'  => (string) ($stored['map_url'] ?? ''),
    'hours'    => array_map(fn ($k) => (string) ($stored['hours_json'][$k] ?? ''), array_combine(array_keys(Renderer::DAYS), array_keys(Renderer::DAYS))),
];

if (is_post()) {
    csrf_verify();

    $phones = array_values(array_filter(
        array_map(fn ($p) => is_string($p) ? trim($p) : '', (array) ($_POST['phones'] ?? [])),
        fn ($p) => $p !== ''
    ));
    $hours = [];
    foreach (array_keys(Renderer::DAYS) as $day) {
        $hours[$day] = trim((string) ($_POST['hours'][$day] ?? ''));
    }
    $form = [
        'name'     => input('name'),
        'tagline'  => input('tagline'),
        'logo'     => input('logo'),
        'phones'   => $phones,
        'whatsapp' => input('whatsapp'),
        'email'    => input('email'),
        'address'  => input('address'),
        'map_url'  => input('map_url'),
        'hours'    => $hours,
    ];

    $errors = Validator::validate($form, [
        'name'     => 'required|max:150',
        'tagline'  => 'max:255',
        'logo'     => 'max:255',
        'whatsapp' => 'phone',
        'email'    => 'email|max:190',
        'address'  => 'max:500',
    ], ['name' => 'Business name', 'whatsapp' => 'WhatsApp number']);

    if ($form['logo'] !== '' && !isset($errors['logo']) && !UrlRules::isImage($form['logo'])) {
        $errors['logo'] = 'Logo: use an https:// image URL or a path like uploads/logo.png.';
    }
    if (count($phones) > MAX_PHONES) {
        $errors['phones'] = 'At most ' . MAX_PHONES . ' phone numbers.';
    }
    foreach ($phones as $i => $phone) {
        if (Validator::validate(['p' => $phone], ['p' => 'phone'])) {
            $errors['phones'] = "Phone \"{$phone}\" is not a valid number.";
            break;
        }
    }
    if ($form['map_url'] !== '') {
        $embed = UrlRules::mapEmbed($form['map_url']);
        if ($embed === '') {
            $errors['map_url'] = 'Paste the Google Maps embed link (Share → Embed a map → copy HTML). The whole <iframe> code works too.';
        } else {
            $form['map_url'] = $embed; // store just the clean URL
        }
    }
    foreach ($hours as $day => $text) {
        if (mb_strlen($text) > 60) {
            $errors['hours'] = 'Each day can have at most 60 characters.';
        }
    }

    if (!$errors) {
        DB::transaction(function () use ($siteId, $form) {
            SiteRepository::rename($siteId, $form['name']);
            SiteRepository::saveInfo($siteId, $form);
        });
        flash('success', 'Business info saved.');
        redirect($self);
    }
}

$pageTitle = 'Business info';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';

$siteTab = 'info';
require __DIR__ . '/partials/site_tabs.php';

$phoneRows = $form['phones'] ?: [''];
?>
<form method="post" action="<?= e($self) ?>" novalidate style="max-width: 960px">
    <?= csrf_field() ?>
    <input type="hidden" name="site" value="<?= $siteId ?>">

    <div class="card shadow-sm mb-3">
        <div class="card-header bg-body fw-semibold">Business</div>
        <div class="card-body row g-3">
            <div class="col-md-6">
                <label class="form-label" for="name">Business name <span class="text-danger">*</span></label>
                <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" value="<?= e($form['name']) ?>" maxlength="150" required>
                <?= field_error($errors, 'name') ?>
                <div class="form-text">Shown in the header, footer and as <code>{business}</code>.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="tagline">Tagline</label>
                <input class="form-control<?= invalid($errors, 'tagline') ?>" id="tagline" name="tagline" value="<?= e($form['tagline']) ?>" maxlength="255" placeholder="Pure veg family restaurant since 1998">
                <?= field_error($errors, 'tagline') ?>
            </div>
            <div class="col-12">
                <label class="form-label" for="logo">Logo</label>
                <div class="d-flex gap-2 align-items-start">
                    <?php $logoSrc = $form['logo'] === '' ? '' : (UrlRules::isHttpUrl($form['logo']) ? $form['logo'] : url($form['logo'])); ?>
                    <img class="wf-thumb<?= $logoSrc === '' ? ' d-none' : '' ?>" src="<?= e($logoSrc) ?>" alt="" data-image-preview data-asset-base="<?= e(rtrim(BASE_URL, '/')) ?>">
                    <input class="form-control<?= invalid($errors, 'logo') ?>" id="logo" name="logo" value="<?= e($form['logo']) ?>" maxlength="255" placeholder="https://… or uploads/logo.png" data-image-input>
                </div>
                <?= field_error($errors, 'logo') ?>
                <div class="form-text">Media library comes in Phase 4 — for now paste an image URL or a path inside the project.</div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-3">
        <div class="card-header bg-body fw-semibold">Contact</div>
        <div class="card-body row g-3">
            <div class="col-md-6">
                <label class="form-label">Phone numbers</label>
                <div class="d-flex flex-column gap-2" data-phone-list data-max="<?= MAX_PHONES ?>">
                    <?php foreach ($phoneRows as $phone): ?>
                        <div class="input-group" data-phone-row>
                            <input class="form-control<?= invalid($errors, 'phones') ?>" type="tel" name="phones[]" value="<?= e($phone) ?>" maxlength="20" placeholder="98765 43210">
                            <button class="btn btn-outline-secondary" type="button" data-phone-remove title="Remove"><i class="bi bi-x-lg"></i></button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if (isset($errors['phones'])): ?><div class="invalid-feedback d-block"><?= e($errors['phones']) ?></div><?php endif; ?>
                <button class="btn btn-sm btn-outline-primary mt-2" type="button" data-phone-add><i class="bi bi-plus-lg"></i> Add phone</button>
                <div class="form-text">The first number is used for <code>{phone}</code> and Call buttons.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="whatsapp">WhatsApp number</label>
                <input class="form-control<?= invalid($errors, 'whatsapp') ?>" type="tel" id="whatsapp" name="whatsapp" value="<?= e($form['whatsapp']) ?>" maxlength="20" placeholder="98765 43210">
                <?= field_error($errors, 'whatsapp') ?>
                <div class="form-text">10-digit Indian numbers get +91 automatically.</div>

                <label class="form-label mt-3" for="email">Email</label>
                <input class="form-control<?= invalid($errors, 'email') ?>" type="email" id="email" name="email" value="<?= e($form['email']) ?>" maxlength="190">
                <?= field_error($errors, 'email') ?>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="address">Address</label>
                <textarea class="form-control<?= invalid($errors, 'address') ?>" id="address" name="address" rows="3" maxlength="500"><?= e($form['address']) ?></textarea>
                <?= field_error($errors, 'address') ?>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="map_url">Google Maps embed URL</label>
                <textarea class="form-control font-monospace small<?= invalid($errors, 'map_url') ?>" id="map_url" name="map_url" rows="3" placeholder="https://www.google.com/maps/embed?pb=…"><?= e($form['map_url']) ?></textarea>
                <?= field_error($errors, 'map_url') ?>
                <div class="form-text">Google Maps → Share → Embed a map → copy. Empty = map from the address.</div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-3">
        <div class="card-header bg-body fw-semibold">Opening hours</div>
        <div class="card-body">
            <?php if (isset($errors['hours'])): ?><div class="alert alert-danger py-2"><?= e($errors['hours']) ?></div><?php endif; ?>
            <div class="row g-2">
                <?php foreach (Renderer::DAYS as $key => $day): ?>
                    <div class="col-sm-6 col-lg-4">
                        <div class="input-group input-group-sm">
                            <label class="input-group-text" style="width: 6.5rem" for="hours-<?= $key ?>"><?= e($day) ?></label>
                            <input class="form-control" id="hours-<?= $key ?>" name="hours[<?= $key ?>]" value="<?= e($form['hours'][$key]) ?>" maxlength="60" placeholder="9 AM – 9 PM / Closed">
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="form-text">Leave a day empty to hide it.</div>
        </div>
    </div>

    <div class="d-flex gap-2 mb-4">
        <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Save business info</button>
        <a class="btn btn-outline-secondary" href="<?= e($self) ?>">Reset</a>
    </div>
</form>
<?php require __DIR__ . '/partials/footer.php'; ?>
