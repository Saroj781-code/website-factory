<?php
/**
 * Sections list for the editor (re-rendered after every change).
 * @var array                   $sections  rows of SectionRepository::forPage()
 * @var Engine\SectionRegistry  $registry
 * @var int                     $activeId  highlighted section
 */
?>
<?php if (!$sections): ?>
    <div class="card-body text-secondary small">No sections yet. Click <strong>Add section</strong> to start.</div>
<?php else: ?>
    <ul class="list-group list-group-flush" data-section-list>
        <?php foreach ($sections as $s):
            $id = (int) $s['id'];
            $def = $registry->get($s['type']);
            $installed = $def !== null && $registry->hasVariant($s['type'], $s['variant']);
            $enabled = (int) $s['is_enabled'] === 1;
            $content = SectionRepository::content($s);
            $summary = '';
            foreach ($def['fields'] ?? [] as $f) {
                if ($f['type'] === 'text' && is_string($content[$f['name']] ?? null) && $content[$f['name']] !== '') {
                    $summary = $content[$f['name']];
                    if ($f['name'] === 'heading') {
                        break;
                    }
                }
            }
        ?>
            <li class="list-group-item wf-section-item<?= $id === $activeId ? ' is-active' : '' ?><?= $enabled ? '' : ' is-disabled' ?>" data-id="<?= $id ?>">
                <div class="d-flex align-items-center gap-2">
                    <span class="wf-drag text-secondary" title="Drag to reorder"><i class="bi bi-grip-vertical"></i></span>

                    <button type="button" class="btn btn-link p-0 text-start text-decoration-none text-body flex-grow-1 min-w-0" data-open="<?= $id ?>"<?= $installed ? '' : ' disabled' ?>>
                        <span class="fw-semibold"><?= e($def['label'] ?? $s['type']) ?></span>
                        <?php if (!$installed): ?><span class="badge text-bg-danger">Not installed</span><?php endif; ?>
                        <?php if (!$enabled): ?><span class="badge text-bg-secondary">Hidden</span><?php endif; ?>
                        <?php if ($s['visibility'] !== 'all'): ?>
                            <span class="badge text-bg-info"><i class="bi bi-<?= $s['visibility'] === 'mobile' ? 'phone' : 'display' ?>"></i> <?= e($s['visibility']) ?> only</span>
                        <?php endif; ?>
                        <span class="d-block small text-secondary text-truncate"><?= e($summary !== '' ? $summary : ($installed ? '' : $s['type'] . '/' . $s['variant'])) ?></span>
                    </button>

                    <?php if ($installed): ?>
                        <select class="form-select form-select-sm w-auto" data-update="variant" aria-label="Variant" title="Variant (content is kept)">
                            <?php foreach ($def['variants'] as $v => $label): ?>
                                <option value="<?= e($v) ?>"<?= $v === $s['variant'] ? ' selected' : '' ?> title="<?= e($label) ?>"><?= e($v) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>

                    <div class="form-check form-switch m-0" title="<?= $enabled ? 'Shown — click to hide' : 'Hidden — click to show' ?>">
                        <input class="form-check-input" type="checkbox" role="switch" data-update="is_enabled" aria-label="Show section"<?= $enabled ? ' checked' : '' ?>>
                    </div>

                    <div class="dropdown">
                        <button class="btn btn-sm btn-light" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions"><i class="bi bi-three-dots-vertical"></i></button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><h6 class="dropdown-header">Visible on</h6></li>
                            <?php foreach (SectionRepository::VISIBILITY as $key => $label): ?>
                                <li><button type="button" class="dropdown-item<?= $s['visibility'] === $key ? ' active' : '' ?>" data-visibility="<?= e($key) ?>"><?= e($label) ?></button></li>
                            <?php endforeach; ?>
                            <li><hr class="dropdown-divider"></li>
                            <?php if ($installed): ?>
                                <li><button type="button" class="dropdown-item" data-duplicate><i class="bi bi-copy me-1"></i> Duplicate</button></li>
                            <?php endif; ?>
                            <li><button type="button" class="dropdown-item text-danger" data-delete data-name="<?= e($def['label'] ?? $s['type']) ?>"><i class="bi bi-trash me-1"></i> Delete</button></li>
                        </ul>
                    </div>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
