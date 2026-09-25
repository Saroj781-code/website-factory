<?php
/**
 * Schema form for one section (returned as JSON by editor.php).
 * @var array              $section     sections row
 * @var array              $definition  registry definition of its type
 * @var array              $content     current content
 * @var array              $errors      path => message
 * @var Engine\SchemaForm  $form
 */
?>
<form data-section-form data-id="<?= (int) $section['id'] ?>" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?= (int) $section['id'] ?>">

    <div class="d-flex align-items-center gap-2 mb-3">
        <h3 class="h6 mb-0"><?= e($definition['label']) ?></h3>
        <span class="badge text-bg-light"><?= e($section['variant']) ?> — <?= e($definition['variants'][$section['variant']] ?? '') ?></span>
    </div>

    <?php if ($errors): ?>
        <div class="alert alert-danger py-2 small">Please fix the highlighted fields.</div>
    <?php endif; ?>

    <?= $form->render($definition['fields'], $content, $errors, (string) $section['variant']) ?>

    <p class="form-text">
        Placeholders: <code>{business}</code> <code>{phone}</code> <code>{whatsapp}</code> <code>{email}</code>
        <code>{address}</code> <code>{city}</code> <code>{tagline}</code> — filled from Business info.
    </p>

    <div class="wf-form-actions">
        <button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Save section</button>
        <span class="small ms-2" data-save-status></span>
    </div>
</form>
