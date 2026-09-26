<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\SchemaForm;
use Engine\SectionRegistry;

// Section editor for one page: list (left), schema form, live preview (right).
// GET:  editor UI | action=form&section=ID (JSON: form HTML)
// POST: add | save | update | duplicate | delete | reorder   (all JSON)

$page = PageRepository::find(query_int('page') ?: input_int('page')) ?? abort(404, 'Page not found.');
$site = SiteRepository::find((int) $page['site_id']) ?? abort(404, 'Site not found.');
$pageId = (int) $page['id'];
$siteId = (int) $site['id'];
$registry = SectionRegistry::instance();
$form = (new SchemaForm(rtrim(BASE_URL, '/')))
    ->withMediaThumbs(MediaRepository::thumbMap($siteId))
    ->withItems(ItemCategoryRepository::optionsByType($siteId), ItemRepository::counts($siteId));
$self = admin_url('editor.php', ['page' => $pageId]);

/** Section of this page (from POST/GET "id"), or a JSON 404. */
$ownSection = function (int $id) use ($pageId): array {
    $section = SectionRepository::find($id);
    if (!$section || (int) $section['page_id'] !== $pageId) {
        json_response(['ok' => false, 'error' => 'Section not found on this page.'], 404);
    }
    return $section;
};

/** Left-hand list of sections as HTML. */
$renderList = function (int $activeId = 0) use ($pageId, $registry): string {
    $sections = SectionRepository::forPage($pageId);
    ob_start();
    require __DIR__ . '/partials/section_list.php';
    return (string) ob_get_clean();
};

/** Content + Style form of one section as HTML. $style null = the stored style. */
$renderForm = function (array $section, array $content, array $errors = [], ?array $style = null) use ($registry, $form): string {
    $definition = $registry->get($section['type']);
    $style ??= $form->normalize(Engine\SectionStyle::fields(), SectionRepository::style($section));
    ob_start();
    require __DIR__ . '/partials/section_form.php';
    return (string) ob_get_clean();
};

// ---------------------------------------------------------------------
// JSON actions
// ---------------------------------------------------------------------
if (!is_post() && query('action') === 'form') {
    $section = $ownSection(query_int('section'));
    if (!$registry->has($section['type'])) {
        json_response(['ok' => false, 'error' => "Section type \"{$section['type']}\" is not installed."], 422);
    }
    json_response(['ok' => true, 'html' => $renderForm($section, SectionRepository::content($section))]);
}

if (is_post()) {
    csrf_verify();
    $action = input('action');
    $id = input_int('id');

    switch ($action) {
        case 'add':
            $type = input('type');
            $variant = input('variant');
            $definition = $registry->get($type);
            if ($definition === null) {
                json_response(['ok' => false, 'error' => 'Unknown section type.'], 422);
            }
            if (!$registry->hasVariant($type, $variant)) {
                $variant = $registry->firstVariant($type);
            }
            $newId = SectionRepository::create($pageId, $type, $variant, $form->defaults($definition['fields']));
            $section = SectionRepository::find($newId);
            json_response([
                'ok'        => true,
                'id'        => $newId,
                'list_html' => $renderList($newId),
                'form_html' => $renderForm($section, SectionRepository::content($section)),
                'message'   => $definition['label'] . ' added.',
            ]);

        case 'save':
            $section = $ownSection($id);
            $definition = $registry->get($section['type']);
            if ($definition === null) {
                json_response(['ok' => false, 'error' => 'This section type is not installed.'], 422);
            }
            [$content, $errors] = $form->clean($definition['fields'], $_POST['content'] ?? []);

            // Style tab: style_json + visibility + scoped custom CSS.
            [$style, $styleErrors] = $form->clean(Engine\SectionStyle::fields(), $_POST['style'] ?? []);
            $styleErrors += Engine\SectionStyle::validate($style);
            foreach ($styleErrors as $path => $message) {
                $errors["style.{$path}"] = $message;
            }
            $visibility = input('visibility', 'all');
            if (!array_key_exists($visibility, SectionRepository::VISIBILITY)) {
                $visibility = 'all';
            }
            $rawCss = is_string($_POST['custom_css'] ?? null) ? $_POST['custom_css'] : '';
            if (strlen($rawCss) > Engine\CssSanitizer::MAX_LENGTH) {
                $errors['custom_css'] = 'Custom CSS is too long (max 20,000 characters).';
            }
            $customCss = Engine\CssSanitizer::clean($rawCss);

            if ($errors) {
                $posted = ['visibility' => $visibility, 'custom_css' => $rawCss] + $section;
                json_response([
                    'ok'        => false,
                    'error'     => 'Please fix the highlighted fields.',
                    'form_html' => $renderForm($posted, $content, $errors, $style),
                ], 422);
            }
            SectionRepository::saveAll($id, $content, $style, $visibility, $customCss);
            json_response(['ok' => true, 'list_html' => $renderList($id), 'message' => 'Saved.']);

        case 'update':
            $section = $ownSection($id);
            $field = input('field');
            $value = input('value');
            $data = match ($field) {
                'variant'    => $registry->hasVariant($section['type'], $value) ? ['variant' => $value] : null,
                'is_enabled' => ['is_enabled' => $value === '1' ? 1 : 0],
                'visibility' => array_key_exists($value, SectionRepository::VISIBILITY) ? ['visibility' => $value] : null,
                default      => null,
            };
            if ($data === null) {
                json_response(['ok' => false, 'error' => 'Invalid value.'], 422);
            }
            SectionRepository::update($id, $data);
            $response = ['ok' => true, 'list_html' => $renderList($id)];
            if ($field === 'variant') {
                // Content is shared by all variants; re-render only to refresh the "only vX" hints.
                $response['form_html'] = $renderForm(SectionRepository::find($id), SectionRepository::content($section));
            }
            json_response($response);

        case 'duplicate':
            $newId = SectionRepository::duplicate($ownSection($id));
            json_response(['ok' => true, 'id' => $newId, 'list_html' => $renderList($newId), 'message' => 'Section duplicated.']);

        case 'delete':
            SectionRepository::delete($ownSection($id));
            json_response(['ok' => true, 'list_html' => $renderList(), 'message' => 'Section deleted.']);

        case 'reorder':
            try {
                SectionRepository::reorder($pageId, array_map('intval', (array) ($_POST['ids'] ?? [])));
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage(), 'list_html' => $renderList()], 422);
            }
            json_response(['ok' => true]);

        default:
            json_response(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
}

// ---------------------------------------------------------------------
// Editor UI
// ---------------------------------------------------------------------
$pages = PageRepository::forSite($siteId);
$previewUrl = admin_url('preview.php', ['site' => $siteId, 'page' => $page['slug']]);

$pageTitle = 'Edit: ' . $page['title'];
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
?>
<div class="wf-editor" data-editor
     data-endpoint="<?= e($self) ?>"
     data-preview-url="<?= e($previewUrl) ?>"
     data-csrf="<?= e(csrf_token()) ?>">

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('pages.php', ['site' => $siteId])) ?>"><i class="bi bi-arrow-left"></i> Pages</a>
        <span class="fw-semibold text-truncate"><?= e($site['name']) ?></span>
        <select class="form-select form-select-sm w-auto" aria-label="Switch page" onchange="location.href=this.value">
            <?php foreach ($pages as $p): ?>
                <option value="<?= e(admin_url('editor.php', ['page' => $p['id']])) ?>"<?= (int) $p['id'] === $pageId ? ' selected' : '' ?>><?= e($p['title']) ?></option>
            <?php endforeach; ?>
        </select>
        <a class="btn btn-sm btn-outline-primary ms-auto" href="<?= e($previewUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> <span class="d-none d-md-inline">Open preview</span></a>
    </div>

    <?php foreach ($registry->errors() as $type => $problems): ?>
        <div class="alert alert-danger small py-2">
            <strong>Section package "<?= e($type) ?>" is broken and was skipped:</strong> <?= e(implode(' ', $problems)) ?>
        </div>
    <?php endforeach; ?>
    <?php foreach ($registry->warnings() as $type => $problems): ?>
        <div class="alert alert-warning small py-2"><strong><?= e($type) ?>:</strong> <?= e(implode(' ', $problems)) ?></div>
    <?php endforeach; ?>

    <div class="row g-3">
        <div class="col-xl-5">
            <div class="card shadow-sm mb-3">
                <div class="card-header bg-body d-flex align-items-center">
                    <span class="fw-semibold">Sections</span>
                    <button class="btn btn-sm btn-primary ms-auto" type="button" data-bs-toggle="modal" data-bs-target="#addSectionModal"><i class="bi bi-plus-lg"></i> Add section</button>
                </div>
                <div data-section-list-wrap><?= $renderList() ?></div>
            </div>

            <div class="card shadow-sm wf-form-card">
                <div class="card-body" data-form-panel>
                    <p class="text-secondary mb-0"><i class="bi bi-hand-index"></i> Select a section to edit its content.</p>
                </div>
            </div>
        </div>

        <div class="col-xl-7">
            <div class="card shadow-sm wf-preview-card">
                <div class="card-header bg-body d-flex align-items-center gap-2">
                    <span class="fw-semibold me-auto">Preview</span>
                    <span class="small text-secondary" data-preview-status></span>
                    <div class="btn-group btn-group-sm" role="group" aria-label="Device">
                        <button type="button" class="btn btn-outline-secondary active" data-device="1280" title="Desktop (1280px)"><i class="bi bi-display"></i></button>
                        <button type="button" class="btn btn-outline-secondary" data-device="768" title="Tablet (768px)"><i class="bi bi-tablet"></i></button>
                        <button type="button" class="btn btn-outline-secondary" data-device="375" title="Mobile (375px)"><i class="bi bi-phone"></i></button>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-preview-reload title="Reload preview"><i class="bi bi-arrow-clockwise"></i></button>
                </div>
                <div class="wf-preview-wrap" data-preview-wrap>
                    <iframe class="wf-preview-frame" data-preview-frame src="<?= e($previewUrl) ?>" title="Page preview"></iframe>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Add section -->
<div class="modal fade" id="addSectionModal" tabindex="-1" aria-labelledby="addSectionTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header gap-2">
                <h2 class="modal-title fs-5" id="addSectionTitle">Add section</h2>
                <input type="search" class="form-control form-control-sm ms-auto" style="max-width: 240px" placeholder="Search sections…" aria-label="Search sections" data-add-search>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php foreach ($registry->all() as $type => $def): ?>
                    <section class="wf-add-type mb-4" data-add-group="<?= e(mb_strtolower($type . ' ' . $def['label'] . ' ' . $def['description'])) ?>">
                        <h3 class="h6 mb-0"><?= e($def['label']) ?></h3>
                        <p class="small text-secondary mb-2"><?= e($def['description']) ?></p>
                        <div class="wf-add-variants">
                            <?php foreach ($def['variants'] as $variant => $label): $hasPreview = $registry->previewFile($type, $variant) !== null; ?>
                                <button type="button" class="wf-add-variant" data-add-type="<?= e($type) ?>" data-add-variant="<?= e($variant) ?>" title="Add <?= e($def['label'] . ' — ' . $label) ?>">
                                    <?php if ($hasPreview): ?>
                                        <img src="<?= e(admin_url('section-preview.php', ['type' => $type, 'variant' => $variant])) ?>" alt="" loading="lazy">
                                    <?php else: ?>
                                        <span class="wf-add-placeholder"><i class="bi bi-layout-wtf"></i></span>
                                    <?php endif; ?>
                                    <span class="wf-add-label"><strong><?= e($variant) ?></strong> <?= e($label) ?></span>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
                <?php if (!$registry->all()): ?>
                    <p class="text-secondary">No section packages found in <code>sections/</code>.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/partials/media_picker.php'; ?>
<script src="<?= e(asset('vendor/sortablejs/Sortable.min.js')) ?>"></script>
<script src="<?= e(asset('admin/editor.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
