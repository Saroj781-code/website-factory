<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\BusinessHours;
use Engine\MediaProcessor;
use Engine\PhoneRules;
use Engine\SchemaForm;
use Engine\UrlRules;

// Business info (full): identity + logos + favicon, phones, WhatsApp, email, location,
// opening hours (2 slots/day), holiday mode, social links and branches.
// Used by placeholders, header/footer, contact/timings sections.

const SOCIAL_NETWORKS = [
    'facebook'  => ['Facebook', 'https://facebook.com/yourpage'],
    'instagram' => ['Instagram', 'https://instagram.com/yourbusiness'],
    'youtube'   => ['YouTube', 'https://youtube.com/@yourchannel'],
    'twitter-x' => ['X (Twitter)', 'https://x.com/yourbusiness'],
    'linkedin'  => ['LinkedIn', 'https://linkedin.com/company/yourbusiness'],
    'google'    => ['Google review link', 'https://g.page/r/…/review'],
];

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
Engine\Region::set($region = Engine\Region::of($site)); // phone rules, postal code, currency of this site
$self = admin_url('site-info.php', ['site' => $siteId]);
$form = (new SchemaForm(rtrim(BASE_URL, '/')))->withMediaThumbs(MediaRepository::thumbMap($siteId));

/** Form sections (SchemaForm fields, prefix "info"). Hours have their own grid below. */
$groups = [
    'Identity' => [
        ['name' => 'name', 'type' => 'text', 'label' => 'Business name', 'required' => true, 'max' => 150, 'help' => 'Shown in the header and footer, and as {business}.'],
        ['name' => 'tagline', 'type' => 'text', 'label' => 'Tagline', 'max' => 255, 'placeholder' => 'Pure veg family restaurant since 1998'],
        ['name' => 'logo', 'type' => 'image', 'label' => 'Logo (for light backgrounds)'],
        ['name' => 'logo_dark', 'type' => 'image', 'label' => 'Logo for dark backgrounds (optional)', 'help' => 'Used on dark themes and when a visitor switches to dark mode.'],
        ['name' => 'favicon', 'type' => 'image', 'label' => 'Favicon source (optional)', 'help' => 'Empty = the logo. A square PNG/JPG/WebP works best; 32, 180, 192 and 512 px icons are generated on save.'],
    ],
    'Contact' => [
        ['name' => 'phones', 'type' => 'repeater', 'label' => 'Phone numbers', 'item_label' => 'phone', 'max_items' => 5,
         'fields' => [
             ['name' => 'label', 'type' => 'text', 'label' => 'Label', 'max' => 30, 'placeholder' => 'Office / Manager'],
             ['name' => 'number', 'type' => 'text', 'label' => 'Number', 'required' => true, 'max' => 20, 'placeholder' => '98765 43210'],
         ],
         'help' => 'The first number is used for {phone} and Call buttons.'],
        ['name' => 'whatsapp', 'type' => 'text', 'label' => 'WhatsApp number', 'max' => 20, 'placeholder' => $region->phone_example],
        ['name' => 'email', 'type' => 'text', 'label' => 'Email', 'max' => 190],
    ],
    'Location' => [
        ['name' => 'address', 'type' => 'textarea', 'label' => 'Address', 'max' => 500, 'rows' => 2],
        ['name' => 'city', 'type' => 'text', 'label' => 'City', 'max' => 100, 'help' => 'Used for {city}. Empty = the client\'s city.'],
        ['name' => 'pincode', 'type' => 'text', 'label' => $region->postal_label, 'max' => 6, 'placeholder' => $region->postal_example],
        ['name' => 'map_url', 'type' => 'textarea', 'label' => 'Google Maps embed URL', 'rows' => 2, 'help' => 'Google Maps → Share → Embed a map → copy (the whole <iframe> code works too). Latitude/longitude are filled from it when empty.'],
        ['name' => 'directions_url', 'type' => 'text', 'label' => 'Directions link (Google Maps share link)', 'max' => 600, 'placeholder' => 'https://maps.app.goo.gl/…',
         'help' => 'Google Maps → the place → Share → Copy link. “Get directions” buttons open this; empty = a search for the address. Not the embed link above.'],
        ['name' => 'lat', 'type' => 'text', 'label' => 'Latitude', 'max' => 20, 'placeholder' => '20.4625'],
        ['name' => 'lng', 'type' => 'text', 'label' => 'Longitude', 'max' => 20, 'placeholder' => '85.8830'],
    ],
    'Holiday mode' => [
        ['name' => 'holiday_on', 'type' => 'toggle', 'label' => 'Business is closed (show a banner on the website)'],
        ['name' => 'holiday_message', 'type' => 'text', 'label' => 'Message', 'max' => 160, 'placeholder' => 'Aaj band hai — kal se regular timings.'],
        ['name' => 'holiday_until', 'type' => 'date', 'label' => 'Until (optional, turns off automatically after this day, India time)'],
    ],
    'Social links' => array_map(
        fn ($key, $n) => ['name' => 'social_' . str_replace('-', '_', $key), 'type' => 'text', 'label' => $n[0], 'max' => 300, 'placeholder' => $n[1]],
        array_keys(SOCIAL_NETWORKS),
        SOCIAL_NETWORKS
    ),
    'Branches' => [
        ['name' => 'branches', 'type' => 'repeater', 'label' => 'Branches', 'item_label' => 'branch', 'max_items' => 20,
         'fields' => [
             ['name' => 'name', 'type' => 'text', 'label' => 'Branch name', 'required' => true, 'max' => 100, 'placeholder' => 'Cuttack — Link Road'],
             ['name' => 'address', 'type' => 'textarea', 'label' => 'Address', 'max' => 300, 'rows' => 2],
             ['name' => 'phone', 'type' => 'text', 'label' => 'Phone', 'max' => 20],
             ['name' => 'hours', 'type' => 'text', 'label' => 'Hours', 'max' => 80, 'placeholder' => 'Mon–Sat 10 AM – 9 PM'],
             ['name' => 'map_url', 'type' => 'text', 'label' => 'Google Maps embed URL', 'max' => 1000],
         ]],
    ],
];
$allFields = array_merge(...array_values($groups));

/** Legacy hour text like "9 AM – 10 PM" → a slot, so old data shows in the new grid. */
$parseLegacy = function (string $text): array {
    if (preg_match('/^\s*(closed|band)\s*$/iu', $text)) {
        return ['closed' => true, 'slots' => []];
    }
    $t = '(\d{1,2})(?:[:.](\d{2}))?\s*(am|pm)';
    if (preg_match("/{$t}\s*(?:–|—|-|to)\s*{$t}/iu", $text, $m)) {
        $to24 = fn ($h, $min, $ap) => sprintf('%02d:%02d', ((int) $h % 12) + (strtolower($ap) === 'pm' ? 12 : 0), (int) $min);
        return ['closed' => false, 'slots' => [[$to24($m[1], $m[2] ?: 0, $m[3]), $to24($m[4], $m[5] ?: 0, $m[6])]]];
    }
    return ['closed' => false, 'slots' => []];
};

// ---------------------------------------------------------------------
// Current values
// ---------------------------------------------------------------------
$stored = SiteRepository::info($siteId);
$values = [
    'name'      => $site['name'],
    'tagline'   => (string) ($stored['tagline'] ?? ''),
    'logo'      => (string) ($stored['logo'] ?? ''),
    'logo_dark' => (string) ($stored['logo_dark'] ?? ''),
    'favicon'   => (string) ($stored['favicon'] ?? ''),
    'phones'    => array_values(array_map(
        fn ($p) => is_array($p) ? ['label' => (string) ($p['label'] ?? ''), 'number' => (string) ($p['number'] ?? '')] : ['label' => '', 'number' => (string) $p],
        $stored['phones_json']
    )),
    'whatsapp'  => (string) ($stored['whatsapp'] ?? ''),
    'email'     => (string) ($stored['email'] ?? ''),
    'address'   => (string) ($stored['address'] ?? ''),
    'city'      => (string) ($stored['city'] ?? ''),
    'pincode'   => (string) ($stored['pincode'] ?? ''),
    'map_url'   => (string) ($stored['map_url'] ?? ''),
    'directions_url' => (string) (SiteRepository::settings($site)['directions_url'] ?? ''),
    'lat'       => $stored['lat'] !== null && $stored['lat'] !== '' ? rtrim(rtrim((string) $stored['lat'], '0'), '.') : '',
    'lng'       => $stored['lng'] !== null && $stored['lng'] !== '' ? rtrim(rtrim((string) $stored['lng'], '0'), '.') : '',
    'holiday_on'      => !empty($stored['holiday_json']['on']),
    'holiday_message' => (string) ($stored['holiday_json']['message'] ?? ''),
    'holiday_until'   => (string) ($stored['holiday_json']['until'] ?? ''),
    'branches'  => array_values(array_filter($stored['branches_json'], 'is_array')),
];
foreach ($stored['social_json'] as $k => $s) {
    [$network, $url] = is_array($s) ? [(string) ($s['network'] ?? ''), (string) ($s['url'] ?? '')] : [(string) $k, (string) $s];
    if (isset(SOCIAL_NETWORKS[$network])) {
        $values['social_' . str_replace('-', '_', $network)] = $url;
    }
}
$hours = [];
foreach (BusinessHours::normalize($stored['hours_json']) as $day => $h) {
    $hours[$day] = $h['text'] !== '' ? $parseLegacy($h['text']) : ['closed' => $h['closed'], 'slots' => $h['slots']];
}
$errors = [];
$warnings = [];

// ---------------------------------------------------------------------
// Save
// ---------------------------------------------------------------------
if (is_post()) {
    csrf_verify();
    [$values, $errors] = $form->clean($allFields, $_POST['info'] ?? []);

    // Phone numbers of the site's country.
    foreach ($values['phones'] as $i => $p) {
        if ($p['number'] !== '' && !PhoneRules::isValid($p['number'])) {
            $errors["phones.{$i}.number"] = $region->code === 'IN'
                ? 'Enter an Indian mobile (98765 43210), landline with STD code (0671-2000000) or 1800 number.'
                : "Enter a valid {$region->label} number, e.g. {$region->phone_example}.";
        }
    }
    if ($values['whatsapp'] !== '') {
        $kind = PhoneRules::kind($values['whatsapp']);
        if ($kind === null) {
            $errors['whatsapp'] = "Enter a valid {$region->label} number, e.g. {$region->phone_example}.";
        } elseif ($kind !== PhoneRules::MOBILE) {
            $warnings[] = 'The WhatsApp number looks like a landline — that only works if it is registered on WhatsApp Business.';
        }
    }
    if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    }
    if ($values['pincode'] !== '' && !$region->postalValid($values['pincode'])) {
        $errors['pincode'] = $region->postal_hint;
    }
    if ($values['map_url'] !== '') {
        $embed = UrlRules::mapEmbed($values['map_url']);
        if ($embed === '') {
            $errors['map_url'] = 'Paste the Google Maps embed link (Share → Embed a map).';
        } else {
            $values['map_url'] = $embed;
            // Fill lat/lng from the embed URL (…!2d<lng>!3d<lat>…) when they are empty.
            if ($values['lat'] === '' && $values['lng'] === '' && preg_match('/!2d(-?\d+\.\d+)!3d(-?\d+\.\d+)/', $embed, $m)) {
                [$values['lng'], $values['lat']] = [$m[1], $m[2]];
            }
        }
    }
    if ($values['directions_url'] !== '') {
        $directions = UrlRules::directionsLink($values['directions_url']);
        $directions === '' ? $errors['directions_url'] = 'Paste the Google Maps share link of the place (https://maps.app.goo.gl/… or https://www.google.com/maps/…).' : $values['directions_url'] = $directions;
    }
    foreach (['lat' => 90, 'lng' => 180] as $axis => $limit) {
        if ($values[$axis] !== '' && (!is_numeric($values[$axis]) || abs((float) $values[$axis]) > $limit)) {
            $errors[$axis] = ($axis === 'lat' ? 'Latitude' : 'Longitude') . " must be a number between -{$limit} and {$limit}.";
        }
    }
    $social = [];
    foreach (SOCIAL_NETWORKS as $network => [$label]) {
        $key = 'social_' . str_replace('-', '_', $network);
        if ($values[$key] === '') {
            continue;
        }
        if (!UrlRules::isHttpUrl($values[$key])) {
            $errors[$key] = "{$label}: use a full http:// or https:// link.";
        } else {
            $social[] = ['network' => $network, 'url' => $values[$key]];
        }
    }
    foreach ($values['branches'] as $i => $b) {
        if ($b['phone'] !== '' && !PhoneRules::isValid($b['phone'])) {
            $errors["branches.{$i}.phone"] = "Enter a valid {$region->label} phone number.";
        }
        if ($b['map_url'] !== '') {
            $embed = UrlRules::mapEmbed($b['map_url']);
            $embed === '' ? $errors["branches.{$i}.map_url"] = 'Use a Google Maps embed link.' : $values['branches'][$i]['map_url'] = $embed;
        }
    }
    foreach (['logo', 'logo_dark', 'favicon'] as $key) {
        $id = UrlRules::mediaId($values[$key]);
        if ($id && !MediaRepository::findForSite($siteId, $id)) {
            $errors[$key] = 'That image is not in this site\'s media library.';
        }
    }

    // Opening hours grid.
    $hours = [];
    foreach (array_keys(BusinessHours::DAYS) as $day) {
        $in = $_POST['hours'][$day] ?? [];
        $closed = !empty($in['closed']);
        $slots = [];
        foreach ([0, 1] as $s) {
            if ($s === 1 && empty($in['split'])) {
                continue;
            }
            $open = (string) ($in['slots'][$s][0] ?? '');
            $close = (string) ($in['slots'][$s][1] ?? '');
            if ($open === '' && $close === '') {
                continue;
            }
            $slots[] = [$open, $close];
        }
        // A closing time earlier than the opening time = past midnight (18:00 – 02:00), only for the last slot.
        if (($problem = BusinessHours::slotsProblem($slots)) !== '') {
            $errors["hours.{$day}"] = BusinessHours::DAYS[$day] . ': ' . $problem . '.';
            $slots = array_values(array_filter($slots, fn ($s) => BusinessHours::isTime($s[0]) && BusinessHours::isTime($s[1])));
        }
        $hours[$day] = ['closed' => $closed, 'slots' => $closed ? [] : $slots];
    }

    if (!$errors) {
        DB::transaction(function () use ($siteId, $values, $hours, $social) {
            SiteRepository::rename($siteId, $values['name']);
            $settings = SiteRepository::settings(SiteRepository::find($siteId));
            if (($settings['directions_url'] ?? '') !== $values['directions_url']) { // lives in the site settings (no column of its own)
                $settings['directions_url'] = $values['directions_url'];
                SiteRepository::saveSettings($siteId, $settings);
            }
            SiteRepository::saveInfo($siteId, [
                'tagline' => $values['tagline'], 'logo' => $values['logo'], 'logo_dark' => $values['logo_dark'], 'favicon' => $values['favicon'],
                'phones' => array_values(array_filter($values['phones'], fn ($p) => $p['number'] !== '')),
                'whatsapp' => $values['whatsapp'], 'email' => $values['email'],
                'address' => $values['address'], 'city' => $values['city'], 'pincode' => $values['pincode'],
                'map_url' => $values['map_url'], 'lat' => $values['lat'], 'lng' => $values['lng'],
                'hours' => $hours,
                'holiday' => ['on' => $values['holiday_on'], 'message' => $values['holiday_message'], 'until' => $values['holiday_until']],
                'social' => $social,
                'branches' => $values['branches'],
            ]);
        });

        // Favicons from the favicon source, else the logo (raster library images only).
        $source = UrlRules::mediaId($values['favicon'] ?: $values['logo']);
        $media = $source ? MediaRepository::findForSite($siteId, $source) : null;
        if ($media && ($media['kind'] ?? 'image') === 'image') {
            try {
                (new MediaProcessor(APP_ROOT))->favicons($media['path'], $siteId);
            } catch (RuntimeException $e) {
                $warnings[] = 'Favicon: ' . $e->getMessage();
            }
        } elseif ($values['favicon'] !== '' || $values['logo'] !== '') {
            $warnings[] = 'Favicons are generated only from PNG/JPG/WebP images in the media library (not SVG or external URLs).';
        }

        flash('success', 'Business info saved.');
        foreach ($warnings as $w) {
            flash('warning', $w);
        }
        redirect($self);
    }
}

$pageTitle = 'Business info';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
$siteTab = 'info';
require __DIR__ . '/partials/site_tabs.php';

/** Errors for one group's fields (paths are relative to "info"). */
$renderGroup = function (array $fields) use ($form, $values, $errors): string {
    return $form->render($fields, $values, $errors, '', 'info');
};
$faviconFile = APP_ROOT . "/uploads/site-{$siteId}/favicon/favicon-180.png";
?>
<?php if ($errors): ?>
    <div class="alert alert-danger">Please fix the highlighted fields.</div>
<?php endif; ?>
<?php foreach ($warnings as $w): ?>
    <div class="alert alert-warning"><?= e($w) ?></div>
<?php endforeach; ?>

<form method="post" action="<?= e($self) ?>" novalidate class="wf-info-form" style="max-width: 1000px">
    <?= csrf_field() ?>
    <input type="hidden" name="site" value="<?= $siteId ?>">

    <?php foreach (['Identity', 'Contact', 'Location'] as $g): ?>
        <div class="card shadow-sm mb-3">
            <div class="card-header bg-body fw-semibold"><?= e($g) ?></div>
            <div class="card-body">
                <?= $renderGroup($groups[$g]) ?>
                <?php if ($g === 'Identity' && is_file($faviconFile)): ?>
                    <div class="small text-secondary d-flex align-items-center gap-2">
                        Current favicon: <img src="<?= e(url("uploads/site-{$siteId}/favicon/favicon-180.png") . '?v=' . filemtime($faviconFile)) ?>" alt="" width="32" height="32" class="rounded border">
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>

    <div class="card shadow-sm mb-3">
        <div class="card-header bg-body fw-semibold">Opening hours <span class="fw-normal small text-secondary">(<?= e($region->label) ?> time)</span></div>
        <div class="card-body">
            <p class="form-text mt-0">Open past midnight? Give the closing time as it is — <strong>18:00 to 02:00</strong> means until 2 AM the next morning, and those hours belong to this day’s row.</p>
            <?php foreach (BusinessHours::DAYS as $day => $label):
                $h = $hours[$day] ?? ['closed' => false, 'slots' => []];
                $split = count($h['slots']) > 1;
            ?>
                <div class="wf-hours-row<?= $h['closed'] ? ' is-closed' : '' ?>" data-hours-row>
                    <span class="wf-hours-day"><?= e($label) ?></span>
                    <div class="form-check m-0">
                        <input class="form-check-input" type="checkbox" id="closed-<?= $day ?>" name="hours[<?= $day ?>][closed]" value="1"<?= $h['closed'] ? ' checked' : '' ?> data-hours-closed>
                        <label class="form-check-label small" for="closed-<?= $day ?>">Closed</label>
                    </div>
                    <div class="wf-hours-slots">
                        <?php foreach ([0, 1] as $s): ?>
                            <div class="wf-hours-slot<?= $s === 1 && !$split ? ' d-none' : '' ?>" data-slot="<?= $s ?>">
                                <input type="time" class="form-control form-control-sm" name="hours[<?= $day ?>][slots][<?= $s ?>][0]" value="<?= e($h['slots'][$s][0] ?? '') ?>" aria-label="<?= e($label) ?> opens">
                                <span>–</span>
                                <input type="time" class="form-control form-control-sm" name="hours[<?= $day ?>][slots][<?= $s ?>][1]" value="<?= e($h['slots'][$s][1] ?? '') ?>" aria-label="<?= e($label) ?> closes">
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-check m-0">
                        <input class="form-check-input" type="checkbox" id="split-<?= $day ?>" name="hours[<?= $day ?>][split]" value="1"<?= $split ? ' checked' : '' ?> data-hours-split>
                        <label class="form-check-label small" for="split-<?= $day ?>">2 slots (break)</label>
                    </div>
                    <?php if (isset($errors["hours.{$day}"])): ?><div class="invalid-feedback d-block w-100"><?= e($errors["hours.{$day}"]) ?></div><?php endif; ?>
                </div>
            <?php endforeach; ?>
            <button type="button" class="btn btn-sm btn-link px-0" data-hours-copy><i class="bi bi-files"></i> Copy Monday to all days</button>
        </div>
    </div>

    <?php foreach (['Holiday mode', 'Social links', 'Branches'] as $g): ?>
        <div class="card shadow-sm mb-3">
            <div class="card-header bg-body fw-semibold"><?= e($g) ?></div>
            <div class="card-body"><?= $renderGroup($groups[$g]) ?></div>
        </div>
    <?php endforeach; ?>

    <div class="d-flex gap-2 mb-4">
        <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Save business info</button>
        <a class="btn btn-outline-secondary" href="<?= e($self) ?>">Reset</a>
    </div>
</form>

<?php require __DIR__ . '/partials/media_picker.php'; ?>
<script src="<?= e(asset('vendor/sortablejs/Sortable.min.js')) ?>"></script>
<script>
// Hours grid: "Closed" greys the row, "2 slots" shows the second slot, copy Monday to every day.
document.querySelectorAll('[data-hours-row]').forEach(function (row) {
    row.querySelector('[data-hours-closed]').addEventListener('change', function (e) { row.classList.toggle('is-closed', e.target.checked); });
    row.querySelector('[data-hours-split]').addEventListener('change', function (e) { row.querySelector('[data-slot="1"]').classList.toggle('d-none', !e.target.checked); });
});
document.querySelector('[data-hours-copy]').addEventListener('click', function () {
    var rows = document.querySelectorAll('[data-hours-row]');
    var src = rows[0];
    [].slice.call(rows, 1).forEach(function (row) {
        ['[data-hours-closed]', '[data-hours-split]'].forEach(function (s) { row.querySelector(s).checked = src.querySelector(s).checked; row.querySelector(s).dispatchEvent(new Event('change')); });
        var from = src.querySelectorAll('input[type=time]'), to = row.querySelectorAll('input[type=time]');
        from.forEach(function (input, i) { to[i].value = input.value; });
    });
});
</script>
<?php require __DIR__ . '/partials/footer.php'; ?>
