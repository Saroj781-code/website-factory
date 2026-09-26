<?php
/**
 * Content + Style form for one section (returned as JSON by editor.php).
 * @var array              $section     sections row
 * @var array              $definition  registry definition of its type
 * @var array              $content     current content
 * @var array              $style       current style values (style_json)
 * @var array              $errors      "content.path" / "style.path" / "custom_css" => message
 * @var Engine\SchemaForm  $form
 */
$sectionId = (int) $section['id'];
$contentErrors = [];
$styleErrors = [];
foreach ($errors as $path => $message) {
    if (str_starts_with($path, 'style.')) {
        $styleErrors[substr($path, 6)] = $message;
    } elseif ($path !== 'custom_css') {
        $contentErrors[$path] = $message;
    }
}
$styleTabActive = !$contentErrors && ($styleErrors || isset($errors['custom_css']));
?>
<form data-section-form data-id="<?= $sectionId ?>" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= $sectionId ?>">

    <div class="d-flex align-items-center gap-2 mb-2">
        <h3 class="h6 mb-0"><?= e($definition['label']) ?></h3>
        <span class="badge text-bg-light"><?= e($section['variant']) ?> — <?= e($definition['variants'][$section['variant']] ?? '') ?></span>
    </div>

    <ul class="nav nav-tabs mb-3" role="tablist">
        <li class="nav-item"><button class="nav-link<?= $styleTabActive ? '' : ' active' ?>" type="button" data-bs-toggle="tab" data-bs-target="#sec-content-<?= $sectionId ?>" role="tab"><i class="bi bi-pencil-square"></i> Content</button></li>
        <li class="nav-item"><button class="nav-link<?= $styleTabActive ? ' active' : '' ?>" type="button" data-bs-toggle="tab" data-bs-target="#sec-style-<?= $sectionId ?>" role="tab"><i class="bi bi-brush"></i> Style</button></li>
    </ul>

    <?php if ($errors): ?>
        <div class="alert alert-danger py-2 small">Please fix the highlighted fields.</div>
    <?php endif; ?>

    <div class="tab-content">
        <div class="tab-pane fade<?= $styleTabActive ? '' : ' show active' ?>" id="sec-content-<?= $sectionId ?>" role="tabpanel">
            <?= $form->render($definition['fields'], $content, $contentErrors, (string) $section['variant']) ?>
            <p class="form-text">
                Placeholders: <code>{business}</code> <code>{phone}</code> <code>{whatsapp}</code> <code>{email}</code>
                <code>{address}</code> <code>{city}</code> <code>{tagline}</code> — filled from Business info.
            </p>
        </div>

        <div class="tab-pane fade<?= $styleTabActive ? ' show active' : '' ?>" id="sec-style-<?= $sectionId ?>" role="tabpanel">
            <div class="mb-3">
                <label class="form-label fw-semibold small" for="vis-<?= $sectionId ?>">Visible on</label>
                <select class="form-select" id="vis-<?= $sectionId ?>" name="visibility">
                    <?= select_options(SectionRepository::VISIBILITY, (string) $section['visibility']) ?>
                </select>
            </div>
            <?= $form->render(Engine\SectionStyle::fields(), $style, $styleErrors, '', 'style') ?>
            <div class="mb-3">
                <label class="form-label fw-semibold small" for="css-<?= $sectionId ?>">Custom CSS <span class="fw-normal text-secondary">(only this section)</span></label>
                <textarea class="form-control font-monospace small<?= isset($errors['custom_css']) ? ' is-invalid' : '' ?>" id="css-<?= $sectionId ?>" name="custom_css" rows="5" spellcheck="false"
                          placeholder="h2 { letter-spacing: .05em; }&#10;.card { border-width: 2px; }"><?= e((string) ($section['custom_css'] ?? '')) ?></textarea>
                <?php if (isset($errors['custom_css'])): ?><div class="invalid-feedback d-block"><?= e($errors['custom_css']) ?></div><?php endif; ?>
                <div class="form-text">Selectors are automatically limited to this section. &lt;script&gt;, @import and javascript: are removed.</div>
            </div>
        </div>
    </div>

    <div class="wf-form-actions">
        <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Save section</button>
        <span class="small ms-2" data-save-status></span>
    </div>
</form>
