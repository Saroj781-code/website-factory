<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\LayoutRegistry;
use Engine\SchemaForm;
use Engine\ThemeCompiler;

// "Header & footer" tab: header variant + settings, footer variant + settings, and the
// always-available elements (floating button, mobile bar, announcement, back-to-top,
// visitor light/dark toggle). Edits live in $_SESSION['settings_draft'][site] and are
// shown by preview.php?draft=1 until "Save" writes sites.settings_json.
//
// POST (JSON): draft | save

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
$self = admin_url('site-elements.php', ['site' => $siteId]);
$layouts = LayoutRegistry::instance();
$form = new SchemaForm(rtrim(BASE_URL, '/'));
$saved = $layouts->normalize(SiteRepository::settings($site), $form);

if (is_post()) {
    csrf_verify();
    [$settings, $errors] = $layouts->clean([
        'header'   => (array) ($_POST['header'] ?? []),
        'footer'   => (array) ($_POST['footer'] ?? []),
        'elements' => (array) ($_POST['elements'] ?? []),
    ], $form);

    switch (input('action')) {
        case 'draft':
            $_SESSION['settings_draft'][$siteId] = $settings;
            json_response(['ok' => true, 'errors' => $errors, 'dirty' => $settings != $saved]);

        case 'save':
            if ($errors) {
                json_response(['ok' => false, 'error' => 'Fix the highlighted values first.', 'errors' => $errors], 422);
            }
            SiteRepository::saveSettings($siteId, $settings);
            unset($_SESSION['settings_draft'][$siteId]);
            json_response(['ok' => true, 'message' => 'Header, footer and site elements saved.']);

        default:
            json_response(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
}

// ---------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------
unset($_SESSION['settings_draft'][$siteId]); // always start from what is saved
$settings = $saved;
$resolved = ThemeCompiler::instance()->resolve(SiteRepository::theme($site), ThemePresetRepository::layerFor(SiteRepository::theme($site)));
$presetDefaults = ['header' => $resolved['header'], 'footer' => $resolved['footer']];
$pages = PageRepository::forSite($siteId);
$previewUrl = admin_url('preview.php', ['site' => $siteId, 'page' => $pages[0]['slug'] ?? 'home', 'draft' => 1]);

/** Mini wireframe of a header/footer variant for the picker. */
$thumb = function (string $part, string $variant): string {
    $pieces = [
        'header' => [
            'v1' => '<i class="t-logo"></i><i class="t-menu"></i><i class="t-btn"></i>',
            'v2' => '<i class="t-logo"></i><i class="t-menu"></i><i class="t-text"></i><i class="t-dot"></i>',
            'v3' => '<i class="t-strip"></i><i class="t-logo"></i><i class="t-menu"></i><i class="t-btn"></i>',
            'v4' => '<i class="t-logo t-light"></i><i class="t-menu t-light"></i><i class="t-btn"></i>',
            'v5' => '<i class="t-logo t-center"></i><i class="t-menu t-center t-below"></i>',
            'v6' => '<i class="t-menu t-short"></i><i class="t-logo"></i><i class="t-menu t-short"></i>',
        ],
        'footer' => [
            'v1' => '<i class="t-logo t-center"></i><i class="t-line t-center"></i><i class="t-line t-center t-short"></i>',
            'v2' => '<i class="t-col"></i><i class="t-col"></i><i class="t-col"></i><i class="t-col"></i>',
            'v3' => '<i class="t-col t-wide"></i><i class="t-map"></i>',
            'v4' => '<i class="t-band"></i><i class="t-col"></i><i class="t-col"></i><i class="t-col"></i>',
        ],
    ];
    return '<span class="wf-vthumb wf-vthumb--' . $part . ' wf-vthumb--' . $part . '-' . e($variant) . '">' . ($pieces[$part][$variant] ?? '') . '</span>';
};

$pageTitle = 'Header & footer';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
$siteTab = 'elements';
require __DIR__ . '/partials/site_tabs.php';
?>
<div class="wf-design wf-site-elements" data-site-elements
     data-endpoint="<?= e($self) ?>"
     data-preview-url="<?= e($previewUrl) ?>"
     data-csrf="<?= e(csrf_token()) ?>">

    <?php foreach ($layouts->errors() as $part => $problems): ?>
        <div class="alert alert-danger small py-2"><strong><?= e($part) ?> package is broken:</strong> <?= e(implode(' ', $problems)) ?></div>
    <?php endforeach; ?>

    <div class="row g-3">
        <div class="col-xl-5">
            <form data-elements-form novalidate onsubmit="return false">
                <div class="card shadow-sm">
                    <div class="card-header bg-body d-flex align-items-center gap-2">
                        <span class="fw-semibold">Header, footer &amp; site elements</span>
                        <span class="ms-auto small text-warning-emphasis d-none" data-dirty-badge><i class="bi bi-circle-fill small"></i> Unsaved</span>
                    </div>
                    <div class="card-body tab-content">
                        <div class="alert alert-danger small py-2 d-none" data-errors></div>
                        <div class="accordion accordion-flush" id="chrome">
                            <?php foreach (['header' => 'Header', 'footer' => 'Footer'] as $part => $label):
                                $current = $settings[$part]['variant'] ?? '';
                                $effective = $layouts->variant($part, $current, $presetDefaults[$part]);
                            ?>
                                <div class="accordion-item" data-part="<?= $part ?>">
                                    <h3 class="accordion-header">
                                        <button class="accordion-button<?= $part === 'header' ? '' : ' collapsed' ?> py-2" type="button" data-bs-toggle="collapse" data-bs-target="#part-<?= $part ?>">
                                            <?= e($label) ?> <span class="badge text-bg-light ms-2" data-effective-variant><?= e($effective) ?></span>
                                        </button>
                                    </h3>
                                    <div id="part-<?= $part ?>" class="accordion-collapse collapse<?= $part === 'header' ? ' show' : '' ?>" data-bs-parent="#chrome">
                                        <div class="accordion-body px-0">
                                            <div class="wf-variants mb-3">
                                                <label class="wf-variant">
                                                    <input type="radio" class="btn-check" name="<?= $part ?>[variant]" value=""<?= $current === '' ? ' checked' : '' ?> data-preset-variant="<?= e($presetDefaults[$part]) ?>">
                                                    <span class="wf-variant-box">
                                                        <?= $thumb($part, $presetDefaults[$part]) ?>
                                                        <span class="wf-variant-name">Preset default <span class="text-secondary">(<?= e($presetDefaults[$part]) ?>)</span></span>
                                                    </span>
                                                </label>
                                                <?php foreach ($layouts->variants($part) as $v => $vLabel): ?>
                                                    <label class="wf-variant" title="<?= e($vLabel) ?>">
                                                        <input type="radio" class="btn-check" name="<?= $part ?>[variant]" value="<?= e($v) ?>"<?= $current === $v ? ' checked' : '' ?>>
                                                        <span class="wf-variant-box">
                                                            <?= $thumb($part, $v) ?>
                                                            <span class="wf-variant-name"><?= e($v) ?> · <?= e($vLabel) ?></span>
                                                        </span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <?= $form->render($layouts->fields($part), $settings[$part]['settings'] ?? [], [], $effective, "{$part}[settings]") ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>

                            <div class="accordion-item" data-part="elements">
                                <h3 class="accordion-header">
                                    <button class="accordion-button collapsed py-2" type="button" data-bs-toggle="collapse" data-bs-target="#part-elements">Site elements</button>
                                </h3>
                                <div id="part-elements" class="accordion-collapse collapse" data-bs-parent="#chrome">
                                    <div class="accordion-body px-0">
                                        <input type="hidden" name="elements[variant]" value="">
                                        <?= $form->render($layouts->fields('elements'), $settings['elements']['settings'] ?? [], [], '', 'elements[settings]') ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer bg-body d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-primary" data-save><i class="bi bi-check-lg"></i> Save</button>
                        <a class="btn btn-outline-secondary" href="<?= e($self) ?>">Discard changes</a>
                        <span class="small ms-auto" data-save-status></span>
                    </div>
                </div>
            </form>
        </div>

        <div class="col-xl-7">
            <div class="card shadow-sm wf-preview-card">
                <div class="card-header bg-body d-flex align-items-center gap-2">
                    <select class="form-select form-select-sm w-auto me-auto" aria-label="Preview page" data-preview-page>
                        <?php foreach ($pages as $p): ?>
                            <option value="<?= e($p['slug']) ?>"><?= e($p['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="small text-secondary" data-preview-status></span>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Device">
                        <button type="button" class="btn btn-outline-secondary active" data-device="1280" title="Desktop"><i class="bi bi-display"></i></button>
                        <button type="button" class="btn btn-outline-secondary" data-device="768" title="Tablet"><i class="bi bi-tablet"></i></button>
                        <button type="button" class="btn btn-outline-secondary" data-device="375" title="Mobile"><i class="bi bi-phone"></i></button>
                    </div>
                </div>
                <div class="wf-preview-wrap" data-preview-wrap>
                    <iframe class="wf-preview-frame" data-preview-frame src="<?= e($previewUrl) ?>" title="Preview"></iframe>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="<?= e(asset('admin/site-elements.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
