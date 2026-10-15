<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\SchemaForm;
use Engine\SectionRegistry;

// Section editor for one page: list (left), schema form, live preview (right).
// GET:  editor UI | action=form&section=ID (JSON: form HTML)
// POST: add | save | update | duplicate | delete | reorder   (all JSON)
//       save_block | add_block (saved blocks) · make_global | detach_global | add_global (global blocks)
//       copy_section (to a page of another site) — GET action=copy_pages&target=SITE lists that site's pages

$page = PageRepository::find(query_int('page') ?: input_int('page')) ?? abort(404, 'Page not found.');
$site = SiteRepository::find((int) $page['site_id']) ?? abort(404, 'Site not found.');
$pageId = (int) $page['id'];
$siteId = (int) $site['id'];
$registry = SectionRegistry::instance();
$form = (new SchemaForm(base_url()))
    ->withMediaThumbs(MediaRepository::thumbMap($siteId))
    ->withItems(ItemCategoryRepository::optionsByType($siteId), ItemRepository::counts($siteId))
    ->withDocuments(SiteDocuments::options($site));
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
$renderList = function (int $activeId = 0) use ($pageId, $siteId, $registry): string {
    $sections = SectionRepository::forPage($pageId);
    $globalNames = GlobalBlockRepository::names($siteId);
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

if (!is_post() && query('action') === 'copy_pages') {
    $target = SiteRepository::find(query_int('target'));
    if (!$target || (int) $target['id'] === $siteId) {
        json_response(['ok' => false, 'error' => 'Choose another site.'], 422);
    }
    json_response(['ok' => true, 'same_client' => (int) $target['client_id'] === (int) $site['client_id'],
                   'pages' => array_map(fn ($p) => ['id' => (int) $p['id'], 'title' => (string) $p['title']], PageRepository::forSite((int) $target['id']))]);
}

if (is_post()) {
    csrf_verify();
    $action = input('action');
    $id = input_int('id');
    if (in_array($action, ['save_block', 'add_block', 'make_global', 'detach_global', 'add_global'], true) && !BlockRepository::ready()) {
        json_response(['ok' => false, 'error' => 'Run database/migrations/009_blocks.sql in phpMyAdmin first.'], 422);
    }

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
            $synced = GlobalBlockRepository::syncFrom($id);
            json_response(['ok' => true, 'list_html' => $renderList($id), 'message' => $synced ? "Saved — also on {$synced} other page(s) (global block)." : 'Saved.']);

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
            if ($field === 'variant') {
                GlobalBlockRepository::syncFrom($id); // a global block looks the same on every page
            }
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

        // ---- Saved blocks: a cleaned copy of a section, for any site
        case 'save_block':
            $section = $ownSection($id);
            $name = mb_substr(trim(input('name')), 0, 100);
            if ($name === '') {
                json_response(['ok' => false, 'error' => 'Give the block a name.'], 422);
            }
            Engine\Region::set(Engine\Region::of($site));
            $result = Blueprint::blockFromSection($site, $section, $name);
            if ($result['block'] === null) { // client data left: nothing is saved
                json_response(['ok' => false, 'error' => 'Not saved — the final check found client data in this section.', 'problems' => $result['problems']], 422);
            }
            BlockRepository::create($result['block'], $site);
            $r = $result['report'];
            json_response(['ok' => true, 'message' => "Block “{$name}” saved. No client data found: {$r['texts_changed']} text(s) cleaned, "
                . ($r['photos_replaced'] + $r['photos_removed']) . ' own photo(s) replaced or removed.']);

        case 'add_block':
            $block = BlockRepository::find(input_int('block'));
            if (!$block) {
                json_response(['ok' => false, 'error' => 'Block not found.'], 404);
            }
            try {
                $newId = Blueprint::applyBlock($block, $siteId, $pageId);
            } catch (InvalidArgumentException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            $section = SectionRepository::find($newId);
            json_response(['ok' => true, 'id' => $newId, 'list_html' => $renderList($newId), 'form_html' => $renderForm($section, SectionRepository::content($section)),
                           'message' => "Block “{$block['name']}” added. Its texts are samples — the publish checklist lists them."]);

        // ---- Global blocks: one section on several pages of this site
        case 'make_global':
            $section = $ownSection($id);
            $name = mb_substr(trim(input('name')), 0, 100);
            if ($name === '' || $section['global_block_id'] !== null) {
                json_response(['ok' => false, 'error' => $name === '' ? 'Give the global block a name.' : 'This section is a global block already.'], 422);
            }
            GlobalBlockRepository::createFrom($section, $name);
            json_response(['ok' => true, 'list_html' => $renderList($id), 'message' => "Global block “{$name}” created. Add it to other pages from Add section → Global blocks."]);

        case 'detach_global':
            GlobalBlockRepository::detach((int) $ownSection($id)['id']);
            json_response(['ok' => true, 'list_html' => $renderList($id), 'message' => 'Detached — this section is on its own again.']);

        case 'add_global':
            $block = GlobalBlockRepository::find($siteId, input_int('block'));
            if (!$block || !$registry->has($block['type'])) {
                json_response(['ok' => false, 'error' => 'Global block not found.'], 404);
            }
            $newId = GlobalBlockRepository::place($block, $pageId);
            $section = SectionRepository::find($newId);
            json_response(['ok' => true, 'id' => $newId, 'list_html' => $renderList($newId), 'form_html' => $renderForm($section, SectionRepository::content($section)),
                           'message' => "Global block “{$block['name']}” added to this page."]);

        // ---- Copy to another site
        case 'copy_section':
            $section = $ownSection($id);
            $targetPage = PageRepository::find(input_int('target_page'));
            $target = $targetPage ? SiteRepository::find((int) $targetPage['site_id']) : null;
            if (!$target || (int) $target['id'] === $siteId) {
                json_response(['ok' => false, 'error' => 'Choose a page of another site.'], 422);
            }
            $copier = new SectionCopier($site, $target);
            if (!$copier->sameClient() && input('confirm_other_client') !== '1') {
                json_response(['ok' => false, 'error' => 'That site belongs to another client — confirm the copy first.'], 422);
            }
            if (!$copier->section($section, (int) $targetPage['id'])) {
                json_response(['ok' => false, 'error' => implode(' ', $copier->warnings)], 422);
            }
            json_response(['ok' => true, 'warnings' => $copier->warnings, 'text_warnings' => array_values(array_unique($copier->textWarnings)),
                           'target_url' => admin_url('editor.php', ['page' => $targetPage['id']]),
                           'message' => "Copied to “{$target['name']}” › {$targetPage['title']} ({$copier->photos} photo(s))."
                               . ($copier->textsChanged ? " {$copier->textsChanged} text(s): this business’s name / phone / address replaced by placeholders." : '')
                               . ($copier->warnings ? ' ' . count($copier->warnings) . ' own photo(s) of this client were left out.' : '')]);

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
                <?php
                $savedBlocks = array_values(array_filter(BlockRepository::ready() ? BlockRepository::all() : [], fn ($b) => $registry->has($b['section_type'])));
                $globalBlocks = array_values(array_filter(GlobalBlockRepository::forSite($siteId), fn ($b) => $registry->has($b['type'])));
                ?>
                <ul class="nav nav-pills mb-3" role="tablist">
                    <li class="nav-item"><button class="nav-link active" type="button" data-bs-toggle="pill" data-bs-target="#addTabNew" role="tab">New section</button></li>
                    <li class="nav-item"><button class="nav-link" type="button" data-bs-toggle="pill" data-bs-target="#addTabSaved" role="tab">Saved blocks <span class="badge text-bg-light"><?= count($savedBlocks) ?></span></button></li>
                    <li class="nav-item"><button class="nav-link" type="button" data-bs-toggle="pill" data-bs-target="#addTabGlobal" role="tab">Global blocks <span class="badge text-bg-light"><?= count($globalBlocks) ?></span></button></li>
                </ul>
                <div class="tab-content">
                <div class="tab-pane fade" id="addTabSaved" role="tabpanel">
                    <?php if (!BlockRepository::ready()): ?>
                        <p class="text-secondary">Run <code>database/migrations/009_blocks.sql</code> in phpMyAdmin to use blocks.</p>
                    <?php elseif (!$savedBlocks): ?>
                        <p class="text-secondary">No saved blocks yet. In the section list: <i class="bi bi-three-dots-vertical"></i> → <strong>Save as block</strong>. A block is cleaned of the business’s name, contacts and own photos, and can be added to any site.</p>
                    <?php else: ?>
                        <div class="list-group">
                            <?php foreach ($savedBlocks as $b): $bDef = $registry->get($b['section_type']); ?>
                                <div class="list-group-item d-flex align-items-center gap-2" data-add-group="<?= e(mb_strtolower($b['name'] . ' ' . $b['section_type'] . ' ' . $bDef['label'] . ' ' . $b['business_type'])) ?>">
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="fw-semibold text-truncate"><?= e($b['name']) ?></div>
                                        <div class="small text-secondary"><?= e($bDef['label']) ?> · <?= e((string) $b['variant']) ?> · <?= e(Options::label(Options::BUSINESS_TYPES, $b['business_type'])) ?><?= $b['business_type'] === $site['business_type'] ? ' <span class="badge text-bg-success">same business type</span>' : '' ?></div>
                                    </div>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('blocks.php', ['action' => 'preview', 'id' => $b['id']])) ?>" target="_blank" rel="noopener" title="Preview"><i class="bi bi-eye"></i></a>
                                    <button type="button" class="btn btn-sm btn-primary" data-add-block="<?= (int) $b['id'] ?>"><i class="bi bi-plus-lg"></i> Add</button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="form-text mb-0"><a href="<?= e(admin_url('blocks.php')) ?>">Manage saved blocks</a></p>
                    <?php endif; ?>
                </div>
                <div class="tab-pane fade" id="addTabGlobal" role="tabpanel">
                    <?php if (!$globalBlocks): ?>
                        <p class="text-secondary">No global blocks on this site yet. In the section list: <i class="bi bi-three-dots-vertical"></i> → <strong>Make global</strong>. A global block is one section shown on several pages — edit it once, it changes everywhere.</p>
                    <?php else: ?>
                        <div class="list-group">
                            <?php foreach ($globalBlocks as $b): $onThisPage = isset($b['pages'][$pageId]); ?>
                                <div class="list-group-item d-flex align-items-center gap-2" data-add-group="<?= e(mb_strtolower($b['name'] . ' ' . $b['type'])) ?>">
                                    <div class="flex-grow-1 min-w-0">
                                        <div class="fw-semibold text-truncate"><i class="bi bi-globe2"></i> <?= e($b['name']) ?></div>
                                        <div class="small text-secondary"><?= e($registry->get($b['type'])['label']) ?> · on: <?= e($b['pages'] ? implode(', ', $b['pages']) : 'no page') ?></div>
                                    </div>
                                    <button type="button" class="btn btn-sm btn-primary" data-add-global="<?= (int) $b['id'] ?>"<?= $onThisPage ? ' disabled title="Already on this page"' : '' ?>><i class="bi bi-plus-lg"></i> Add</button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <p class="form-text mb-0">Rename or delete global blocks on the <a href="<?= e(admin_url('pages.php', ['site' => $siteId])) ?>#global-blocks">Pages</a> tab.</p>
                    <?php endif; ?>
                </div>
                <div class="tab-pane fade show active" id="addTabNew" role="tabpanel">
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
                </div><!-- /#addTabNew -->
                </div><!-- /.tab-content -->
            </div>
        </div>
    </div>
</div>

<!-- Copy a section to another site -->
<div class="modal fade" id="copySectionModal" tabindex="-1" aria-labelledby="copySectionTitle" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" data-copy-form>
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="copySectionTitle">Copy section to another site</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-secondary" data-copy-what></p>
                <div class="mb-3">
                    <label class="form-label" for="copyTargetSite">Site</label>
                    <select class="form-select" id="copyTargetSite" data-copy-site required>
                        <option value="">Choose a site…</option>
                        <?php foreach (SiteRepository::options() as $o): if ((int) $o['id'] === $siteId) { continue; } ?>
                            <option value="<?= (int) $o['id'] ?>" data-same="<?= (int) $o['client_id'] === (int) $site['client_id'] ? '1' : '0' ?>"><?= e($o['name']) ?> — <?= e($o['client']) ?><?= (int) $o['client_id'] === (int) $site['client_id'] ? ' (same client)' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="copyTargetPage">Page</label>
                    <select class="form-select" id="copyTargetPage" data-copy-page required disabled><option value="">Choose a site first</option></select>
                    <div class="form-text">The section is added at the end of that page. Its item lists show all categories there.</div>
                </div>
                <div class="alert alert-warning small mb-0" data-copy-other hidden>
                    <strong>This site belongs to another client.</strong> This business’s name, phone, WhatsApp, e-mail and address are replaced by placeholders (the other site’s own details show there).
                    Staff names, local places, other numbers and links cannot be replaced — they are listed after copying. Prices and descriptions are copied as they are.
                    Only stock photos are copied; this client’s own photos are left out and listed.
                    <div class="form-check mt-2">
                        <input class="form-check-input" type="checkbox" id="copyConfirm" data-copy-confirm>
                        <label class="form-check-label" for="copyConfirm">Yes, copy this section to another client’s site</label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" data-copy-submit>Copy</button>
            </div>
        </form>
    </div>
</div>

<!-- Result list: client data found (block not saved) / photos left out (copy) -->
<div class="modal fade" id="blockReportModal" tabindex="-1" aria-labelledby="blockReportTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="blockReportTitle"></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" data-report-body></div>
            <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK</button></div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/partials/media_picker.php'; ?>
<script src="<?= e(asset('vendor/sortablejs/Sortable.min.js')) ?>"></script>
<script src="<?= e(asset('admin/editor.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
