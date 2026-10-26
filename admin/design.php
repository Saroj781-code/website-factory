<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\FontLibrary;
use Engine\LogoColors;
use Engine\PreviewUrls;
use Engine\Renderer;
use Engine\SafeFetcher;
use Engine\ThemeCompiler;
use Engine\ThemeSchema;
use Engine\UrlRules;

// Design tab: theme preset, Basic choices, Advanced tokens, contrast, logo colours.
// Edits live in a session draft ($_SESSION['theme_draft'][site]) shown by the preview
// (preview.php?draft=1) until "Save design" writes sites.theme_json.
//
// POST (JSON): draft | switch_preset | save | logo_colors | font_upload
// POST (form): apply_style — a design style (layout family) for the whole site, a version saved first

const FONT_MAX_BYTES = 500 * 1024;
const LOGO_MAX_BYTES = 2 * 1024 * 1024;

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
$self = admin_url('design.php', ['site' => $siteId]);
$compiler = ThemeCompiler::instance();
$fonts = $compiler->fonts();
[$saved] = $compiler->sanitize(SiteRepository::theme($site));

/** Keep only what differs from the preset, so presets can evolve under unchanged sites. */
$compact = function (array $theme) use ($compiler): array {
    $r = $compiler->resolve($theme, ThemePresetRepository::layerFor($theme));
    $theme['choices'] = array_diff_assoc($theme['choices'], $r['preset_choices']);
    $theme['colors'] = array_diff_assoc($theme['colors'], $r['preset_colors']);
    return $theme;
};

/** Everything the UI needs about a theme besides the form values. */
$describe = function (array $theme) use ($compiler, $compact, $saved, $site, $siteId): array {
    $r = $compiler->resolve($theme, ThemePresetRepository::layerFor($theme));
    $changed = [];
    foreach ($r['choices'] as $k => $v) {
        if ($v !== $r['preset_choices'][$k]) $changed[] = "choices.{$k}";
    }
    foreach ($r['colors'] as $k => $v) {
        if ($v !== $r['preset_colors'][$k]) $changed[] = "colors.{$k}";
    }
    foreach (array_keys($r['overrides']) as $k) {
        $changed[] = "overrides.{$k}";
    }
    $text = Renderer::pageText($site, SiteRepository::info($siteId), PageRepository::forSite($siteId), SectionRepository::forSite($siteId));
    $renderer = Renderer::create(new PreviewUrls(base_url(), $siteId));
    $darkToggle = !empty(SiteRepository::settings($site)['elements']['settings']['dark_toggle']);
    return [
        'assets'   => $renderer->themeAssets($r, FontLibrary::detectScripts($text), $darkToggle),
        'contrast' => $compiler->contrastReport($r),
        'changed'  => $changed,
        'baseline' => $r['baseline'],
        'dirty'    => $compact($theme) != $compact($saved),
    ];
};

$currentDraft = fn () => $_SESSION['theme_draft'][$siteId] ?? $saved;

if (is_post()) {
    csrf_verify();
    switch (input('action')) {
        case 'apply_style':
            $adminId = (int) (current_admin()['id'] ?? 0) ?: null;
            $key = input('style');
            $hasDraft = isset($_SESSION['theme_draft'][$siteId]);
            try {
                if ($key === '') {
                    $v = SiteStyle::clear($siteId, $adminId);
                    flash('success', $v ? 'Design style removed (section layouts, header and footer stay as they are). The site before it is saved as a version.' : 'This site has no design style.');
                } else {
                    $fontsToo = input('fonts') === '1';
                    $r = SiteStyle::apply($siteId, $key, $fontsToo, $adminId);
                    $st = Engine\DesignStyles::get($key);
                    if ($fontsToo && $hasDraft) { // unsaved design edits stay; only the font pair follows the style
                        $_SESSION['theme_draft'][$siteId] = Engine\DesignStyles::themeWithFonts($_SESSION['theme_draft'][$siteId], $st);
                    }
                    flash('success', "Style “{$st['name']}” applied: {$r['sections']} section layout(s), header " . $st['header'] . ', footer ' . $st['footer']
                        . ($r['fonts'] ? ', fonts ' . ($fonts->pairs()[$st['fonts']]['label'] ?? $st['fonts']) : '') . '. The site before it is saved as a version (Publish → Versions).');
                }
            } catch (Throwable $e) {
                flash('danger', 'The style could not be applied: ' . $e->getMessage());
            }
            redirect(admin_url('design.php', ['site' => $siteId] + ($hasDraft ? ['draft' => 1] : [])));

        case 'draft':
            [$theme, $errors] = $compiler->sanitize((array) ($_POST['theme'] ?? []));
            $_SESSION['theme_draft'][$siteId] = $theme;
            json_response(['ok' => true, 'errors' => $errors] + $describe($theme));

        case 'switch_preset':
            $old = $currentDraft();
            [$theme] = $compiler->sanitize([
                'preset'       => input('preset'),
                'overrides'    => input('keep') === '1' ? $old['overrides'] : [],
                'custom_css'   => $old['custom_css'],
                'custom_fonts' => $old['custom_fonts'],
            ]);
            $_SESSION['theme_draft'][$siteId] = $theme;
            json_response(['ok' => true, 'reload' => admin_url('design.php', ['site' => $siteId, 'draft' => 1])]);

        case 'save':
            [$theme, $errors] = $compiler->sanitize((array) ($_POST['theme'] ?? []));
            if ($errors) {
                json_response(['ok' => false, 'error' => 'Fix the invalid values first: ' . implode(' ', $errors), 'errors' => $errors], 422);
            }
            SiteRepository::saveTheme($siteId, $compact($theme));
            unset($_SESSION['theme_draft'][$siteId]);
            json_response(['ok' => true, 'message' => 'Design saved.']);

        case 'save_preset':
            if (!ThemePresetRepository::available()) {
                json_response(['ok' => false, 'error' => 'Run database/migrations/002_theme_presets.sql in phpMyAdmin first.'], 422);
            }
            $name = trim(preg_replace('/\s+/', ' ', input('preset_name')) ?? '');
            if ($name === '' || mb_strlen($name) > 100) {
                json_response(['ok' => false, 'error' => 'Give the preset a name (max 100 characters).'], 422);
            }
            [$theme, $errors] = $compiler->sanitize((array) ($_POST['theme'] ?? []));
            if ($errors) {
                json_response(['ok' => false, 'error' => 'Fix the invalid values first: ' . implode(' ', $errors)], 422);
            }
            // Flatten everything the current look depends on into one layer on top of its base preset.
            $layer = ThemePresetRepository::layerFor($theme);
            $r = $compiler->resolve($theme, $layer);
            $stored = [
                'choices'      => $r['choices'],
                'colors'       => $r['colors'],
                'overrides'    => array_merge($layer['theme']['overrides'] ?? [], $r['overrides']),
                'custom_css'   => $r['custom_css'], // already includes a saved preset's own CSS
                'custom_fonts' => $r['custom_fonts'],
            ];
            $layouts = Engine\LayoutRegistry::instance();
            $siteSettings = SiteRepository::settings($site);
            $variants = [
                'header' => $layouts->variant('header', (string) ($siteSettings['header']['variant'] ?? ''), $r['header']),
                'footer' => $layouts->variant('footer', (string) ($siteSettings['footer']['variant'] ?? ''), $r['footer']),
            ];
            $newId = ThemePresetRepository::create($name, $r['base_preset'], $stored, $variants, $siteId);
            json_response(['ok' => true, 'message' => "Preset \"{$name}\" saved.", 'preset' => 'custom-' . $newId,
                           'reload' => admin_url('design.php', ['site' => $siteId, 'draft' => 1])]);

        case 'delete_preset':
            $presetId = input_int('preset_id');
            if (!ThemePresetRepository::find($presetId)) {
                json_response(['ok' => false, 'error' => 'Preset not found.'], 404);
            }
            if ($used = ThemePresetRepository::usage($presetId)) {
                json_response(['ok' => false, 'error' => "This preset is used by {$used} site(s). Switch them to another preset first."], 422);
            }
            ThemePresetRepository::delete($presetId);
            json_response(['ok' => true, 'reload' => admin_url('design.php', ['site' => $siteId, 'draft' => 1])]);

        case 'logo_colors':
            try {
                if (!empty($_FILES['logo']['tmp_name']) && is_uploaded_file($_FILES['logo']['tmp_name'])) {
                    if ($_FILES['logo']['size'] > LOGO_MAX_BYTES) {
                        throw new RuntimeException('Logo must be 2 MB or smaller.');
                    }
                    $data = (string) file_get_contents($_FILES['logo']['tmp_name']); // read only, never stored
                } else {
                    $logo = trim((string) (SiteRepository::info($siteId)['logo'] ?? ''));
                    if ($logo === '') {
                        throw new RuntimeException('No logo in Business info yet — upload one here instead.');
                    }
                    if (UrlRules::isHttpUrl($logo)) {
                        $data = SafeFetcher::image($logo)['body'];
                    } else {
                        $path = realpath(APP_ROOT . '/' . $logo);
                        $allowed = array_filter(array_map('realpath', [APP_ROOT . '/uploads', APP_ROOT . '/stock', APP_ROOT . '/assets']));
                        $inside = $path !== false && array_filter($allowed, fn ($dir) => str_starts_with($path, $dir . DIRECTORY_SEPARATOR));
                        if (!$inside || !UrlRules::isImage($logo) || filesize($path) > LOGO_MAX_BYTES) {
                            throw new RuntimeException('The Business info logo path is not a readable image.');
                        }
                        $data = (string) file_get_contents($path);
                    }
                }
                json_response(['ok' => true, 'colors' => LogoColors::extract($data)]);
            } catch (RuntimeException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }

        case 'font_upload':
            $file = $_FILES['font'] ?? null;
            $name = trim(preg_replace('/[^\p{L}\p{N} \-]/u', '', input('font_name')) ?? '');
            if (!$file || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
                json_response(['ok' => false, 'error' => 'Choose a .woff2 file.'], 422);
            }
            if ($file['size'] > FONT_MAX_BYTES) {
                json_response(['ok' => false, 'error' => 'Font must be 500 KB or smaller.'], 422);
            }
            if (file_get_contents($file['tmp_name'], false, null, 0, 4) !== 'wOF2') {
                json_response(['ok' => false, 'error' => 'That is not a WOFF2 font file.'], 422);
            }
            $name = $name !== '' ? mb_substr($name, 0, 40) : pathinfo((string) $file['name'], PATHINFO_FILENAME);
            $slug = slugify($name, 40) ?: 'font';
            $dir = APP_ROOT . "/uploads/fonts/site-{$siteId}";
            if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
                json_response(['ok' => false, 'error' => 'Could not create the fonts folder.'], 500);
            }
            $rel = "uploads/fonts/site-{$siteId}/{$slug}.woff2";
            if (!move_uploaded_file($file['tmp_name'], APP_ROOT . '/' . $rel)) {
                json_response(['ok' => false, 'error' => 'Could not save the font.'], 500);
            }
            json_response(['ok' => true, 'font' => ['id' => 'custom-' . $slug, 'name' => $name, 'file' => $rel]]);

        default:
            json_response(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
}

// ---------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------
if (query('draft') === '1' && isset($_SESSION['theme_draft'][$siteId])) {
    $theme = $_SESSION['theme_draft'][$siteId];
} else {
    unset($_SESSION['theme_draft'][$siteId]);
    $theme = $saved;
}
$resolved = $compiler->resolve($theme, ThemePresetRepository::layerFor($theme));
$state = $describe($theme);
$presets = $compiler->presets();
$presetViews = [];
foreach ($presets as $id => $p) {
    $presetViews[$id] = ['name' => $p['name'], 'description' => $p['description'], 'custom' => 0,
                         'tokens' => $compiler->resolve(['preset' => $id])['tokens']];
}
$customViews = [];
foreach (ThemePresetRepository::all() as $row) {
    $cid = 'custom-' . $row['id'];
    $layer = ThemePresetRepository::layerFor(['preset' => $cid]);
    $customViews[$cid] = ['name' => $row['name'], 'description' => 'Saved preset, based on ' . ucfirst($row['base_preset']), 'custom' => (int) $row['id'],
                          'tokens' => $compiler->resolve(['preset' => $cid], $layer)['tokens']];
}

/** Preset card: a mini page in the preset's real colours, radius and heading font. */
$presetCard = function (string $id, array $view) use ($resolved, $fonts): string {
    $t = $view['tokens'];
    $style = sprintf(
        "--p-bg: %s; --p-surface: %s; --p-heading: %s; --p-text: %s; --p-primary: %s; --p-contrast: %s; --p-accent: %s; --p-border: %s; --p-radius: %s; --p-btn-radius: %s; --p-font: '%s'",
        $t['bg'], $t['surface'], $t['heading'], $t['muted'], $t['primary'], $t['primary-contrast'], $t['accent'], $t['border'], $t['radius-card'], $t['radius-button'], $fonts->name($t['font-heading'])
    );
    $delete = $view['custom']
        ? '<span class="wf-preset-delete" role="button" tabindex="0" data-delete-preset="' . $view['custom'] . '" title="Delete this saved preset"><i class="bi bi-x-lg"></i></span>'
        : '';
    return '<div class="wf-preset-wrap"><button type="button" class="wf-preset' . ($id === $resolved['preset'] ? ' is-active' : '') . '" data-preset="' . e($id) . '" title="' . e($view['description']) . '" style="' . e($style) . '">'
        . '<span class="wf-preset-canvas"><span class="wf-preset-card"><span class="wf-preset-aa">Aa</span><span class="wf-preset-line"></span><span class="wf-preset-btn">Button</span></span>'
        . '<span class="wf-preset-dots"><i style="background: var(--p-primary)"></i><i style="background: var(--p-accent)"></i><i style="background: var(--p-heading)"></i></span></span>'
        . '<span class="wf-preset-name">' . e($view['name']) . '</span></button>' . $delete . '</div>';
};
$fontOptions = $fonts->selectable();
foreach ($resolved['custom_fonts'] as $cf) {
    $fontOptions[$cf['id']] = $cf['name'] . ' (custom)';
}
$pages = PageRepository::forSite($siteId);
$previewPage = $pages[0]['slug'] ?? 'home';
$previewUrl = admin_url('preview.php', ['site' => $siteId, 'page' => $previewPage, 'draft' => 1]);
$_SESSION['theme_draft'][$siteId] = $theme; // the preview always shows what the form shows

// Fonts for the preset cards and font dropdown samples (browsers download only what is displayed).
$adminFontCss = $fonts->css(array_fill_keys(array_keys($fonts->selectable()), [400, 700]), [], 'mukta', fn ($p) => url($p));

$isChanged = fn (string $key) => in_array($key, $state['changed'], true);
$dot = fn (string $key) => '<span class="wf-dot' . ($isChanged($key) ? ' is-on' : '') . '" data-indicator="' . e($key) . '" title="Changed from preset"></span>';

$pageTitle = 'Design';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
$siteTab = 'design';
require __DIR__ . '/partials/site_tabs.php';
?>
<style><?= $adminFontCss /* generated @font-face rules for local font files */ ?></style>

<?php $currentStyle = SiteStyle::of($site); $allStyles = Engine\DesignStyles::all(); $suitable = StylePlan::forBlueprint(['business_type' => $site['business_type']]); ?>
<form class="card shadow-sm mb-3" method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="apply_style">
    <div class="card-body d-flex flex-wrap align-items-center gap-2">
        <span class="fw-semibold"><i class="bi bi-grid-1x2"></i> Style</span>
        <span class="badge <?= $currentStyle ? 'text-bg-primary' : 'text-bg-light border' ?>"><?= e($currentStyle ? $allStyles[$currentStyle]['name'] : 'none') ?></span>
        <select class="form-select form-select-sm w-auto" name="style" aria-label="Design style">
            <option value=""<?= $currentStyle === '' ? ' selected' : '' ?>>None (keep the layouts as they are)</option>
            <?php foreach ($allStyles as $k => $st): ?>
                <option value="<?= e($k) ?>"<?= $k === $currentStyle ? ' selected' : '' ?>><?= e($st['name']) ?><?= in_array($k, $suitable, true) ? ' ★' : '' ?></option>
            <?php endforeach; ?>
        </select>
        <div class="form-check form-check-inline mb-0 small">
            <input class="form-check-input" type="checkbox" id="style_fonts" name="fonts" value="1" checked>
            <label class="form-check-label" for="style_fonts">Recommended fonts bhi lagao</label>
        </div>
        <button class="btn btn-sm btn-primary" type="submit"><i class="bi bi-check2"></i> Apply</button>
        <a class="small ms-auto" href="<?= e(admin_url('styles.php')) ?>" target="_blank" rel="noopener">Style Gallery</a>
        <div class="w-100 small text-secondary">A style changes the section layouts, header, footer and spacing — colours and content stay. ★ = suits this business type. A version of the site is saved first.</div>
    </div>
</form>

<div class="wf-design" data-design
     data-endpoint="<?= e($self) ?>"
     data-preview-url="<?= e($previewUrl) ?>"
     data-csrf="<?= e(csrf_token()) ?>"
     data-state="<?= e(json_encode($state, JSON_UNESCAPED_SLASHES)) ?>"
     data-preset-basic="<?= e(json_encode(['choices' => $resolved['preset_choices'], 'colors' => $resolved['preset_colors']])) ?>"
     data-has-overrides="<?= $resolved['overrides'] ? '1' : '0' ?>">

    <div class="row g-3">
        <div class="col-xl-5">
            <form data-design-form novalidate onsubmit="return false">
                <input type="hidden" name="theme[preset]" value="<?= e($resolved['preset']) ?>">
                <?php foreach ($resolved['custom_fonts'] as $i => $cf): ?>
                    <?php foreach (['id', 'name', 'file'] as $k): ?>
                        <input type="hidden" name="theme[custom_fonts][<?= $i ?>][<?= $k ?>]" value="<?= e($cf[$k]) ?>">
                    <?php endforeach; ?>
                <?php endforeach; ?>

                <div class="card shadow-sm">
                    <div class="card-header bg-body d-flex align-items-center gap-2">
                        <ul class="nav nav-pills nav-sm" role="tablist">
                            <li class="nav-item"><button class="nav-link active py-1" type="button" data-bs-toggle="pill" data-bs-target="#design-basic" role="tab">Basic</button></li>
                            <li class="nav-item"><button class="nav-link py-1" type="button" data-bs-toggle="pill" data-bs-target="#design-advanced" role="tab">Advanced</button></li>
                        </ul>
                        <span class="ms-auto small text-warning-emphasis<?= $state['dirty'] ? '' : ' d-none' ?>" data-dirty-badge><i class="bi bi-circle-fill small"></i> Unsaved</span>
                    </div>

                    <div class="card-body tab-content">
                        <!-- ============================== BASIC ============================== -->
                        <div class="tab-pane fade show active" id="design-basic" role="tabpanel">
                            <h3 class="h6 d-flex align-items-center">Preset
                                <span class="ms-2 small fw-normal text-secondary">Start here — everything below can be changed.</span></h3>
                            <div class="wf-presets mb-3">
                                <?php foreach ($presetViews as $id => $view): ?><?= $presetCard($id, $view) ?><?php endforeach; ?>
                            </div>
                            <h3 class="h6 d-flex align-items-center">My presets
                                <button type="button" class="btn btn-sm btn-outline-primary ms-auto" data-save-preset<?= ThemePresetRepository::available() ? '' : ' disabled' ?>><i class="bi bi-bookmark-plus"></i> Save current as preset</button></h3>
                            <?php if (!ThemePresetRepository::available()): ?>
                                <p class="small text-warning-emphasis">Run <code>database/migrations/002_theme_presets.sql</code> in phpMyAdmin to enable saved presets.</p>
                            <?php elseif (!$customViews): ?>
                                <p class="small text-secondary">No saved presets yet. Style this site, then "Save current as preset" to reuse the look on other sites.</p>
                            <?php else: ?>
                                <div class="wf-presets mb-3">
                                    <?php foreach ($customViews as $id => $view): ?><?= $presetCard($id, $view) ?><?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                            <div class="mb-4"></div>

                            <h3 class="h6">Brand colors</h3>
                            <div class="row g-2 mb-2">
                                <?php foreach (ThemeSchema::BRAND_COLORS as $key => $label): ?>
                                    <div class="col-4">
                                        <label class="form-label small mb-1"><?= e($label) ?> <?= $dot("colors.{$key}") ?></label>
                                        <div class="input-group input-group-sm">
                                            <input type="color" class="form-control form-control-color" value="<?= e($resolved['colors'][$key]) ?>" data-color-picker aria-label="<?= e($label) ?> picker">
                                            <input type="text" class="form-control font-monospace" name="theme[colors][<?= $key ?>]" value="<?= e($resolved['colors'][$key]) ?>" maxlength="7" data-color-text>
                                        </div>
                                        <div class="invalid-feedback d-block small" data-error-for="colors.<?= $key ?>"></div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="wf-palettes mb-3" aria-label="Ready palettes">
                                <?php foreach (array_filter($compiler->palettes(), fn ($p) => !isset($p['category'])) as $pal): ?>
                                    <button type="button" class="wf-palette" title="<?= e($pal['name']) ?>"
                                            data-palette="<?= e(json_encode(['primary' => $pal['primary'], 'secondary' => $pal['secondary'], 'accent' => $pal['accent']])) ?>">
                                        <i style="background: <?= e($pal['primary']) ?>"></i><i style="background: <?= e($pal['secondary']) ?>"></i><i style="background: <?= e($pal['accent']) ?>"></i>
                                    </button>
                                <?php endforeach; ?>
                            </div>

                            <div class="wf-logo-colors mb-4">
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" data-logo-source="info"><i class="bi bi-magic"></i> Colors from logo</button>
                                    <label class="btn btn-sm btn-outline-secondary mb-0">
                                        <i class="bi bi-upload"></i> Upload logo
                                        <input type="file" class="d-none" accept="image/png,image/jpeg,image/gif,image/webp,image/svg+xml,.svg" data-logo-file>
                                    </label>
                                    <span class="small text-secondary" data-logo-status></span>
                                </div>
                                <div class="d-flex flex-wrap gap-2 mt-2" data-logo-swatches></div>
                            </div>

                            <h3 class="h6">Style</h3>
                            <div class="mb-3">
                                <label class="form-label small mb-1" for="font-pair">Fonts <?= $dot('choices.font_pair') ?></label>
                                <select class="form-select form-select-sm" id="font-pair" name="theme[choices][font_pair]">
                                    <?php foreach ($fonts->pairs() as $pid => $pair): ?>
                                        <option value="<?= e($pid) ?>"<?= $pid === $resolved['choices']['font_pair'] ? ' selected' : '' ?> style="font-family: '<?= e($fonts->name($pair['heading'])) ?>'"><?= e($pair['label']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php foreach (ThemeSchema::CHOICES as $key => [$label, $options]): if ($key === 'font_pair') continue; ?>
                                <div class="mb-2 d-flex align-items-center gap-2 flex-wrap">
                                    <span class="small wf-choice-label"><?= e($label) ?> <?= $dot("choices.{$key}") ?></span>
                                    <div class="btn-group btn-group-sm flex-wrap" role="group" aria-label="<?= e($label) ?>">
                                        <?php foreach ($options as $value => $optLabel): $id = "c-{$key}-{$value}"; ?>
                                            <input type="radio" class="btn-check" name="theme[choices][<?= $key ?>]" id="<?= $id ?>" value="<?= e($value) ?>"<?= $resolved['choices'][$key] === $value ? ' checked' : '' ?>>
                                            <label class="btn btn-outline-secondary" for="<?= $id ?>"><?= e($optLabel) ?></label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($resolved['choices']['animation'] !== 'off'): ?>
                                <p class="form-text mt-1 mb-0">Scroll animations switch on with the header/footer update (Phase 3B).</p>
                            <?php endif; ?>
                            <button type="button" class="btn btn-sm btn-link px-0 mt-2" data-reset-basic><i class="bi bi-arrow-counterclockwise"></i> Reset Basic to preset</button>

                            <h3 class="h6 mt-4">Contrast check <span class="small fw-normal text-secondary">(WCAG AA)</span></h3>
                            <div data-contrast></div>
                        </div>

                        <!-- ============================ ADVANCED ============================ -->
                        <div class="tab-pane fade" id="design-advanced" role="tabpanel">
                            <p class="small text-secondary">Leave a field empty to use the value from the preset and Basic settings (shown as placeholder).</p>
                            <div class="accordion accordion-flush" id="adv">
                                <?php foreach (ThemeSchema::GROUPS as $group => $groupLabel): $tokens = ThemeSchema::tokensIn($group); ?>
                                    <div class="accordion-item" data-group="<?= e($group) ?>">
                                        <h4 class="accordion-header">
                                            <button class="accordion-button collapsed py-2" type="button" data-bs-toggle="collapse" data-bs-target="#adv-<?= $group ?>">
                                                <?= e($groupLabel) ?>
                                                <span class="badge text-bg-warning ms-2 d-none" data-group-count></span>
                                            </button>
                                        </h4>
                                        <div id="adv-<?= $group ?>" class="accordion-collapse collapse" data-bs-parent="#adv">
                                            <div class="accordion-body px-0">
                                                <div class="text-end mb-2">
                                                    <button type="button" class="btn btn-sm btn-link p-0" data-reset-group="<?= e($group) ?>"><i class="bi bi-arrow-counterclockwise"></i> Reset to preset</button>
                                                </div>
                                                <div class="row g-2">
                                                    <?php foreach ($tokens as $token):
                                                        [, $type, $label, $extra] = ThemeSchema::TOKENS[$token] + [3 => null];
                                                        $value = $resolved['overrides'][$token] ?? '';
                                                        $base = (string) $resolved['baseline'][$token];
                                                        $name = "theme[overrides][{$token}]";
                                                        $fid = 'tok-' . $token;
                                                        $wide = in_array($type, ['shadow'], true) || $token === 'space-section';
                                                    ?>
                                                        <div class="<?= $wide ? 'col-12' : 'col-sm-6' ?>" data-token="<?= e($token) ?>">
                                                            <label class="form-label small mb-1" for="<?= $fid ?>"><?= e($label) ?> <?= $dot("overrides.{$token}") ?></label>
                                                            <?php if ($type === 'color'): ?>
                                                                <div class="input-group input-group-sm">
                                                                    <input type="color" class="form-control form-control-color" value="<?= e($value ?: $base) ?>" data-color-picker aria-label="<?= e($label) ?> picker">
                                                                    <input type="text" class="form-control font-monospace" id="<?= $fid ?>" name="<?= e($name) ?>" value="<?= e($value) ?>" placeholder="<?= e($base) ?>" maxlength="7" data-color-text data-baseline>
                                                                </div>
                                                            <?php elseif ($type === 'font' || $type === 'select' || $type === 'bool'): ?>
                                                                <?php
                                                                $opts = match ($type) {
                                                                    'font'  => $fontOptions,
                                                                    'bool'  => ['1' => 'Yes', '0' => 'No'],
                                                                    default => $extra,
                                                                };
                                                                $baseLabel = $opts[$base] ?? ($type === 'font' ? $fonts->name($base) : $base);
                                                                ?>
                                                                <select class="form-select form-select-sm" id="<?= $fid ?>" name="<?= e($name) ?>" data-baseline data-options='<?= e(json_encode($opts)) ?>'>
                                                                    <option value="">Preset (<?= e($baseLabel) ?>)</option>
                                                                    <?php foreach ($opts as $ov => $ol): ?>
                                                                        <option value="<?= e((string) $ov) ?>"<?= (string) $ov === $value ? ' selected' : '' ?><?= $type === 'font' ? ' style="font-family: \'' . e(preg_replace('/ \(custom\)$/', '', $ol)) . '\'"' : '' ?>><?= e($ol) ?></option>
                                                                    <?php endforeach; ?>
                                                                </select>
                                                            <?php else: ?>
                                                                <input type="text" class="form-control form-control-sm font-monospace" id="<?= $fid ?>" name="<?= e($name) ?>" value="<?= e($value) ?>" placeholder="<?= e($base) ?>" data-baseline>
                                                            <?php endif; ?>
                                                            <div class="invalid-feedback d-block small" data-error-for="overrides.<?= e($token) ?>"></div>
                                                        </div>
                                                    <?php endforeach; ?>
                                                </div>

                                                <?php if ($group === 'typography'): ?>
                                                    <div class="border rounded p-2 mt-3">
                                                        <div class="small fw-semibold mb-1">Custom font (WOFF2, max 500 KB)</div>
                                                        <div class="input-group input-group-sm">
                                                            <input type="text" class="form-control" placeholder="Font name" maxlength="40" data-font-name>
                                                            <input type="file" class="form-control" accept=".woff2,font/woff2" data-font-file>
                                                            <button class="btn btn-outline-primary" type="button" data-font-upload>Upload</button>
                                                        </div>
                                                        <div class="small mt-1" data-font-status></div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>

                                <div class="accordion-item" data-group="css">
                                    <h4 class="accordion-header">
                                        <button class="accordion-button collapsed py-2" type="button" data-bs-toggle="collapse" data-bs-target="#adv-css">Custom CSS (whole site)</button>
                                    </h4>
                                    <div id="adv-css" class="accordion-collapse collapse" data-bs-parent="#adv">
                                        <div class="accordion-body px-0">
                                            <textarea class="form-control font-monospace small" name="theme[custom_css]" rows="8" spellcheck="false" placeholder=".s-hero h1 { letter-spacing: -.03em; }"><?= e($resolved['theme']['custom_css']) /* this site's CSS only; a saved preset's CSS is added on render */ ?></textarea>
                                            <div class="form-text">Use theme variables like <code>var(--primary)</code>. &lt;script&gt;, @import and javascript: are removed.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card-footer bg-body d-flex align-items-center gap-2 wf-design-actions">
                        <button type="button" class="btn btn-primary" data-save><i class="bi bi-check-lg"></i> Save design</button>
                        <a class="btn btn-outline-secondary" href="<?= e($self) ?>" data-discard>Discard changes</a>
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
                            <option value="<?= e($p['slug']) ?>"<?= $p['slug'] === $previewPage ? ' selected' : '' ?>><?= e($p['title']) ?></option>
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
                    <iframe class="wf-preview-frame" data-preview-frame src="<?= e($previewUrl) ?>" title="Design preview"></iframe>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Preset switch: keep or drop Advanced overrides -->
<div class="modal fade" id="presetModal" tabindex="-1" aria-labelledby="presetModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="presetModalTitle">Switch to <span data-preset-name></span>?</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">Basic settings (colors, fonts, corners …) will switch to the new preset's defaults.</p>
                <p class="mb-0">You have <strong data-override-count></strong> Advanced override(s). Keep them on the new preset, or remove them?</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-outline-danger" data-preset-keep="0">Remove overrides</button>
                <button type="button" class="btn btn-primary" data-preset-keep="1">Keep overrides</button>
            </div>
        </div>
    </div>
</div>

<!-- Save as preset -->
<div class="modal fade" id="savePresetModal" tabindex="-1" aria-labelledby="savePresetTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" data-save-preset-form onsubmit="return false">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="savePresetTitle">Save as preset</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="preset-name">Preset name</label>
                <input class="form-control" id="preset-name" maxlength="100" placeholder="e.g. Cafe warm gold" required>
                <p class="form-text mb-0">Saves the current colours, fonts, styles, custom CSS and this site's header/footer variants.
                    It will appear under "My presets" in every site's Design tab and in the New site form.</p>
                <div class="text-danger small mt-2" data-save-preset-error></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="bi bi-bookmark-plus"></i> Save preset</button>
            </div>
        </form>
    </div>
</div>

<script src="<?= e(asset('admin/design.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
