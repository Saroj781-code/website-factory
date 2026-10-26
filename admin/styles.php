<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\BlueprintUrls;
use Engine\DesignStyles;
use Engine\Renderer;

// Style Gallery: every design style on a sample blueprint, desktop and phone side by side.
// Rendered in memory (Blueprint::renderData + DesignStyles::applyToData) — nothing is saved.
// GET: gallery (?bp=) | action=render&bp=&style=&fonts= (one home page, framed by the gallery)

$self = admin_url('styles.php');

// The sample blueprints: Restaurant first (the default), then Hospital, Gym, Play School and Salon — found by name.
$samples = [];
foreach (['Restaurant', 'Hospital', 'Gym', 'Play School', 'Salon'] as $want) {
    foreach (BlueprintRepository::all() as $b) {
        if (strcasecmp((string) $b['name'], $want) === 0 && !isset($samples[$b['key']])) {
            $samples[$b['key']] = $want;
            break;
        }
    }
}
$bpKey = query('bp');
$bpKey = isset($samples[$bpKey]) ? $bpKey : (string) array_key_first($samples);
$styles = DesignStyles::all();

if (query('action') === 'render') {
    header('X-Frame-Options: SAMEORIGIN');
    header("Content-Security-Policy: frame-ancestors 'self'");
    header('Cache-Control: no-store');
    $bp = BlueprintRepository::find($bpKey) ?? abort(404, 'Blueprint not found.');
    $data = Blueprint::renderData($bp, $bpKey);
    $style = query('style');
    if ($style !== '') {
        isset($styles[$style]) || abort(404, 'Style not found.');
        $data = DesignStyles::applyToData($data, $style, query('fonts', '1') === '1');
    }
    $page = $data['pages'][0] ?? abort(404, 'This blueprint has no pages.');
    foreach ($data['pages'] as $p) {
        $page = $p['slug'] === 'home' ? $p : $page;
    }
    echo Renderer::create(new BlueprintUrls(base_url(), $bpKey), 'preview')->render(
        $data['site'], $data['info'], $data['pages'], $page, $data['sections'][(int) $page['id']] ?? [],
        $data['preset'], $data['media'], $data['items'], $data['categories'], $data['sections'][(int) $page['id']] ?? []
    );
    exit;
}

$fontNames = [];
foreach (Engine\FontLibrary::instance()->pairs() as $id => $pair) {
    $fontNames[$id] = (string) ($pair['label'] ?? $id);
}
$cards = ['' => ['name' => 'As the blueprint', 'description' => 'No style: the blueprint’s own section variants, header, footer and fonts.', 'fonts' => '', 'header' => '', 'footer' => '']] + $styles;

$pageTitle = 'Style Gallery';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('blueprints.php')) ?>"><i class="bi bi-arrow-left"></i> Blueprints</a>
    <form class="d-flex align-items-center gap-2 ms-auto" method="get" action="<?= e($self) ?>">
        <label class="small text-secondary" for="bp">Sample</label>
        <select class="form-select form-select-sm w-auto" id="bp" name="bp" onchange="this.form.submit()">
            <?php foreach ($samples as $k => $name): ?>
                <option value="<?= e($k) ?>"<?= $k === $bpKey ? ' selected' : '' ?>><?= e($name) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button class="btn btn-sm btn-primary">Show</button></noscript>
    </form>
</div>
<p class="small text-secondary">A design style changes the structure — section layouts, header, footer, spacing, decoration — and keeps the colours of the theme preset and all content. Shown here with each style’s recommended fonts. Nothing is saved.</p>

<?php if (!$samples): ?>
    <div class="alert alert-warning">No Restaurant, Hospital or Gym blueprint found.</div>
<?php endif; ?>

<div class="d-flex flex-column gap-4">
<?php foreach ($cards as $key => $st):
    $src = admin_url('styles.php', ['action' => 'render', 'bp' => $bpKey, 'style' => $key]); ?>
    <section class="card shadow-sm style-card">
        <div class="card-header bg-body d-flex flex-wrap align-items-center gap-2">
            <span class="fw-semibold"><?= e($st['name']) ?></span>
            <?php if ($key !== ''): ?>
                <span class="badge text-bg-light border"><i class="bi bi-fonts"></i> <?= e($fontNames[$st['fonts']] ?? $st['fonts']) ?></span>
                <span class="badge text-bg-light border">header <?= e($st['header']) ?> · footer <?= e($st['footer']) ?></span>
            <?php endif; ?>
            <a class="btn btn-sm btn-outline-secondary ms-auto" href="<?= e($src) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Full preview</a>
            <?php if ($key !== ''): ?>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('styles.php', ['action' => 'render', 'bp' => $bpKey, 'style' => $key, 'fonts' => '0'])) ?>" target="_blank" rel="noopener" title="With the blueprint's own fonts">without its fonts</a>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <p class="small text-secondary mb-3"><?= e($st['description']) ?></p>
            <div class="style-shots">
                <div class="shot shot-desktop" data-w="1280" data-h="800"><iframe src="<?= e($src) ?>" title="<?= e($st['name']) ?> on desktop" loading="lazy" tabindex="-1" scrolling="no"></iframe></div>
                <div class="shot shot-mobile" data-w="375" data-h="760"><iframe src="<?= e($src) ?>" title="<?= e($st['name']) ?> on a phone" loading="lazy" tabindex="-1"></iframe></div>
            </div>
        </div>
    </section>
<?php endforeach; ?>
</div>
<style>
.style-shots { display: grid; gap: 1rem; grid-template-columns: 1fr; align-items: start; }
@media (min-width: 992px) { .style-shots { grid-template-columns: 1fr 220px; } }
.shot { position: relative; overflow: hidden; border: 1px solid var(--bs-border-color); border-radius: .5rem; background: var(--bs-tertiary-bg); }
.shot iframe { position: absolute; top: 0; left: 0; border: 0; transform-origin: 0 0; pointer-events: none; }
.shot-desktop { aspect-ratio: 1280 / 800; }
.shot-mobile { aspect-ratio: 375 / 760; max-width: 220px; border-radius: 1.25rem; border-width: 4px; border-color: #222; }
.shot-mobile iframe { pointer-events: auto; }
</style>
<script>
(function () {
    'use strict';
    // Each frame renders at its real size (1280 or 375 wide) and is scaled down to its box.
    var fit = function (box) {
        var frame = box.querySelector('iframe');
        var w = +box.dataset.w, h = +box.dataset.h, scale = box.clientWidth / w;
        frame.style.width = w + 'px';
        frame.style.height = h + 'px';
        frame.style.transform = 'scale(' + scale + ')';
    };
    var boxes = document.querySelectorAll('.shot');
    boxes.forEach(fit);
    if ('ResizeObserver' in window) {
        var ro = new ResizeObserver(function (entries) { entries.forEach(function (e) { fit(e.target); }); });
        boxes.forEach(function (b) { ro.observe(b); });
    }
})();
</script>
<?php require __DIR__ . '/partials/footer.php'; ?>
