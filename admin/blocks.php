<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\BlueprintUrls;
use Engine\Renderer;
use Engine\SectionRegistry;

// Saved blocks: cleaned sections that can be added to a page of any site (editor → Add section → Saved blocks).
// GET:  list | action=preview&id= (the block rendered with a neutral sample business)
// POST: rename | delete
// A block is made in the section editor ("Save as block"), never here.

$self = admin_url('blocks.php');
$ready = BlockRepository::ready();

if (!is_post() && query('action') === 'preview') {
    $block = ($ready ? BlockRepository::find(query_int('id')) : null) ?? abort(404, 'Block not found.');
    $key = 'block:' . (int) $block['id'];
    $data = Blueprint::renderData(BlockRepository::asBlueprint($block), $key);
    $page = $data['pages'][0];
    echo Renderer::create(new BlueprintUrls(base_url(), $key), 'preview')->render(
        $data['site'], $data['info'], $data['pages'], $page, $data['sections'][(int) $page['id']] ?? [],
        $data['preset'], $data['media'], $data['items'], $data['categories'], null
    );
    exit;
}

if (is_post()) {
    csrf_verify();
    $block = ($ready ? BlockRepository::find(input_int('id')) : null) ?? abort(404, 'Block not found.');
    switch (input('action')) {
        case 'rename':
            $name = mb_substr(trim(input('name')), 0, 100);
            if ($name === '') {
                flash('danger', 'The name cannot be empty.');
            } else {
                BlockRepository::rename((int) $block['id'], $name);
                flash('success', "Renamed to “{$name}”.");
            }
            break;
        case 'delete':
            BlockRepository::delete((int) $block['id']);
            flash('success', "Block “{$block['name']}” deleted. Sections already made from it are not affected.");
            break;
        default:
            abort(400, 'Unknown action.');
    }
    redirect($self);
}

$blocks = $ready ? BlockRepository::all() : [];
$registry = SectionRegistry::instance();

$pageTitle = 'Saved blocks';
$activeNav = 'blocks';
require __DIR__ . '/partials/header.php';
?>
<?php if (!$ready): ?>
    <div class="alert alert-warning">Run <code>database/migrations/009_blocks.sql</code> in phpMyAdmin to use saved blocks and global blocks.</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-xl-8">
        <div class="card shadow-sm">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-bookmark-plus"></i> Saved blocks (<?= count($blocks) ?>)</div>
            <?php if (!$blocks): ?>
                <div class="card-body text-secondary">No saved blocks yet. Open a page’s sections → <i class="bi bi-three-dots-vertical"></i> → <strong>Save as block</strong>.</div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead class="table-light"><tr><th>Block</th><th class="d-none d-md-table-cell">Section</th><th class="text-end">Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($blocks as $b): $def = $registry->get($b['section_type']); ?>
                        <tr>
                            <td>
                                <form method="post" action="<?= e($self) ?>" class="d-flex gap-1" style="max-width: 340px">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                                    <input class="form-control form-control-sm" name="name" value="<?= e($b['name']) ?>" maxlength="100" required aria-label="Block name">
                                    <button class="btn btn-sm btn-outline-secondary" type="submit" title="Rename"><i class="bi bi-check-lg"></i></button>
                                </form>
                                <div class="small text-secondary mt-1">
                                    <?= e(Options::label(Options::BUSINESS_TYPES, $b['business_type'])) ?>
                                    <?php if ($b['source_site']): ?> · from <?= e($b['source_site']) ?><?php endif; ?>
                                    · <?= e(format_date($b['created_at'])) ?>
                                </div>
                            </td>
                            <td class="small d-none d-md-table-cell">
                                <?= e($def['label'] ?? $b['section_type']) ?> · <?= e((string) $b['variant']) ?>
                                <?php if (!$def): ?><span class="badge text-bg-danger">Not installed</span><?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap">
                                <?php if ($def): ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('blocks.php', ['action' => 'preview', 'id' => $b['id']])) ?>" target="_blank" rel="noopener" title="Preview"><i class="bi bi-eye"></i></a>
                                <?php endif; ?>
                                <?= post_button($self, 'delete', (int) $b['id'], '<i class="bi bi-trash"></i>', 'Delete', 'btn-outline-danger', $self,
                                    "Delete the block \"{$b['name']}\"? Sections made from it stay as they are.") ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-xl-4">
        <div class="card shadow-sm">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-info-circle"></i> Three ways to reuse a section</div>
            <div class="card-body small">
                <p><strong>Saved block</strong> — for any site. The business’s name, contacts, links and own photos are taken out; if anything of the client is left, saving is refused with a list. Add it from <em>Add section → Saved blocks</em>.</p>
                <p><strong>Global block</strong> — inside one site. One section on several pages; edit it on any page and it changes on all. Manage them on the site’s <em>Pages</em> tab.</p>
                <p class="mb-0"><strong>Copy to another site</strong> — a plain copy of a section or page, texts as they are. To a site of the same client everything is copied; to another client’s site only stock photos — that client’s own photos are left out and listed.</p>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/partials/footer.php'; ?>
