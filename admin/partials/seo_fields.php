<?php
/**
 * SEO fields of one page / item: title, description (with counters), share image, noindex,
 * and a Google-style snippet preview (assets/admin/seo.js).
 * @var Engine\SchemaForm $form
 * @var array  $seoValues      Engine\Seo::entry()
 * @var string $seoName        form name prefix, e.g. "seo" or "page[12]"
 * @var string $seoTitle       title used when the field is empty (from the pattern)
 * @var string $seoDescription description used when the field is empty
 * @var string $seoUrl         address shown in the preview
 * @var bool   $seoImage       show the share image picker
 */
$fields = [
    ['name' => 'title', 'type' => 'text', 'label' => 'SEO title', 'placeholder' => $seoTitle, 'max' => 120,
     'help' => 'Empty: “' . $seoTitle . '” (from the title pattern). Best under ' . Engine\Seo::TITLE_MAX . ' characters.'],
    ['name' => 'description', 'type' => 'textarea', 'label' => 'Meta description', 'placeholder' => $seoDescription, 'rows' => 3, 'max' => 300,
     'help' => 'Shown under the title in Google. Best 70–' . Engine\Seo::DESC_MAX . ' characters.'],
];
if ($seoImage) {
    $fields[] = ['name' => 'og_image', 'type' => 'image', 'label' => 'Share image', 'help' => 'For WhatsApp / Facebook previews. Empty: the site’s share image. Cut to 1200×630.'];
}
$fields[] = ['name' => 'noindex', 'type' => 'toggle', 'label' => 'Hide from search engines (noindex)'];
?>
<div class="wf-seo" data-seo-block>
    <?= $form->render($fields, $seoValues, [], '', $seoName) ?>
    <div class="wf-snippet" data-seo-snippet data-title-default="<?= e($seoTitle) ?>" data-desc-default="<?= e($seoDescription) ?>">
        <div class="wf-snippet-label small text-secondary mb-1"><i class="bi bi-google"></i> Search result preview</div>
        <div class="wf-snippet-url" data-snippet-url><?= e($seoUrl) ?></div>
        <div class="wf-snippet-title" data-snippet-title></div>
        <div class="wf-snippet-desc" data-snippet-desc></div>
        <div class="wf-snippet-noindex small text-danger d-none" data-snippet-noindex><i class="bi bi-eye-slash"></i> Hidden from search engines</div>
    </div>
</div>
