<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\BlueprintUrls;
use Engine\Region;
use Engine\Renderer;

// Blueprints: starter sites (pages, sections, sample content, design) for the New site form.
// GET:  list | action=preview&key=&page= (the blueprint rendered, no site needed) | action=export&key= (JSON download)
// POST: from_site (site → blueprint, refused when client data is left) | import (JSON file) | rename | delete

$self = admin_url('blueprints.php');
$blocked = null; // ['site' => row, 'name' => string, 'problems' => [...]] when "Save as blueprint" was refused

if (!is_post() && query('action') === 'preview') {
    $key = query('key');
    $bp = BlueprintRepository::find($key) ?? abort(404, 'Blueprint not found.');
    $data = Blueprint::renderData($bp, $key);
    $slug = query('page', 'home');
    $page = null;
    foreach ($data['pages'] as $p) {
        $page = $p['slug'] === $slug ? $p : $page;
    }
    $page ??= $data['pages'][0] ?? abort(404, 'This blueprint has no pages.');
    $home = null;
    foreach ($data['pages'] as $p) {
        $home = $p['slug'] === 'home' ? $p : $home;
    }
    echo Renderer::create(new BlueprintUrls(base_url(), $key), 'preview')->render(
        $data['site'], $data['info'], $data['pages'], $page, $data['sections'][(int) $page['id']] ?? [],
        $data['preset'], $data['media'], $data['items'], $data['categories'], $home ? ($data['sections'][(int) $home['id']] ?? []) : null
    );
    exit;
}

if (!is_post() && query('action') === 'export') {
    $bp = BlueprintRepository::find(query('key')) ?? abort(404, 'Blueprint not found.');
    $file = 'blueprint-' . (slugify((string) $bp['name'], 60) ?: 'site') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    echo json_encode($bp, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (is_post()) {
    csrf_verify();
    $key = input('key');
    switch (input('action')) {
        case 'from_site':
            $site = SiteRepository::find(input_int('site')) ?? abort(404, 'Site not found.');
            $name = mb_substr(trim(input('name')), 0, 100);
            if ($name === '') {
                flash('danger', 'Give the blueprint a name.');
                redirect(admin_url('sites.php', ['action' => 'edit', 'id' => $site['id']]) . '#reuse');
            }
            Region::set(Region::of($site));
            $result = Blueprint::fromSite($site, $name);
            if ($result['blueprint'] === null) {
                $blocked = ['site' => $site, 'name' => $name, 'problems' => $result['problems']];
                break; // show the list; nothing was saved
            }
            $newKey = BlueprintRepository::create($result['blueprint']);
            $r = $result['report'];
            flash('success', "Blueprint “{$name}” saved. Final check passed: no client data found. "
                . "{$r['texts_changed']} text(s) cleaned, {$r['photos_kept']} stock photo(s) kept, {$r['photos_replaced']} own photo(s) replaced by stock, "
                . "{$r['photos_removed']} removed, {$r['sections_dropped']} section(s) left out, {$r['items']} sample item(s). Open the preview and read it once.");
            redirect($self . '#' . str_replace(':', '-', $newKey));

        case 'import':
            $upload = $_FILES['file'] ?? null;
            if (!is_array($upload) || ($upload['error'] ?? 1) !== UPLOAD_ERR_OK || ($upload['size'] ?? 0) > 2 * 1024 * 1024) {
                flash('danger', 'Choose a blueprint .json file (max 2 MB).');
                redirect($self);
            }
            [$bp, $notes] = Blueprint::validate(json_decode((string) file_get_contents($upload['tmp_name']), true));
            if ($bp === null) {
                flash('danger', 'Import refused: ' . implode(' ', array_slice($notes, 0, 5)));
                redirect($self);
            }
            $newKey = BlueprintRepository::create($bp);
            flash('success', "Blueprint “{$bp['name']}” imported." . ($notes ? ' Notes: ' . implode(' ', array_slice($notes, 0, 4)) : ''));
            redirect($self . '#' . str_replace(':', '-', $newKey));

        case 'sample_names': // one-time: "Team member" / "Trainer name 1" … → marked sample names
            $bp = BlueprintRepository::find($key);
            if (!$bp || BlueprintRepository::isSystem($key)) {
                flash('danger', 'Only your own blueprints can be changed here.');
                redirect($self);
            }
            [$fixed, $count] = SamplePeople::fixBlueprint($bp);
            if ($count > 0) {
                unset($fixed['name']); // the name lives in its own column
                BlueprintRepository::saveData($key, $fixed + ['name' => $bp['name']]);
            }
            flash('success', $count ? "“{$bp['name']}”: {$count} placeholder name(s) replaced by sample names marked “(Sample)”. Sites already made from it are not changed." : "“{$bp['name']}” has no placeholder names.");
            redirect($self . '#' . str_replace(':', '-', $key));

        case 'set_styles': // one-time: write the suitable design styles of its business type into one of your own blueprints
            $bp = BlueprintRepository::find($key);
            $list = $bp ? (StylePlan::BY_TYPE[$bp['business_type']] ?? []) : [];
            if (!$bp || BlueprintRepository::isSystem($key) || !$list) {
                flash('danger', 'Only your own blueprints of a known business type can get a style list here.');
                redirect($self);
            }
            $bp['styles'] = StylePlan::clean($list);
            BlueprintRepository::saveData($key, $bp);
            flash('success', "“{$bp['name']}”: styles set — " . implode(', ', $bp['styles']) . ' (the first is the default for new sites and demos).');
            redirect($self . '#' . str_replace(':', '-', $key));

        case 'suggested_layout': // one-time: the suggested section order for your own blueprint (BlueprintLayout)
            $bp = BlueprintRepository::find($key);
            if (!$bp || BlueprintRepository::isSystem($key)) {
                flash('danger', 'Only your own blueprints can be changed here.');
                redirect($self);
            }
            [$fixed, $changes] = BlueprintLayout::apply($bp);
            if ($changes) {
                BlueprintRepository::saveData($key, $fixed);
            }
            flash('success', $changes ? "“{$bp['name']}”: " . implode('; ', $changes) . '. Sites already made from it are not changed.' : "“{$bp['name']}” already has the suggested layout.");
            redirect($self . '#' . str_replace(':', '-', $key));

        case 'rename':
            $name = mb_substr(trim(input('name')), 0, 100);
            if ($name === '' || BlueprintRepository::isSystem($key) || !BlueprintRepository::find($key)) {
                flash('danger', 'Only your own blueprints can be renamed, and the name cannot be empty.');
            } else {
                BlueprintRepository::rename($key, $name);
                flash('success', "Renamed to “{$name}”.");
            }
            redirect($self);

        case 'delete':
            if (BlueprintRepository::isSystem($key) || !BlueprintRepository::delete($key)) {
                flash('danger', 'Built-in blueprints cannot be deleted.');
            } else {
                flash('success', 'Blueprint deleted. Sites already made from it are not affected.');
            }
            redirect($self);

        default:
            abort(400, 'Unknown action.');
    }
}

$blueprints = BlueprintRepository::all();
// Own blueprints that still have placeholder people ("Team member", "Trainer name 1") — offered a one-time fix
$placeholderPeople = [];
$bpStyles = []; // key => [styles (first = default), whether the blueprint carries the list itself]
$bpLayout = []; // key => true when the suggested section order would change it
foreach ($blueprints as $b) {
    $bp = BlueprintRepository::find($b['key']);
    if (!$bp) {
        continue;
    }
    $bpStyles[$b['key']] = [StylePlan::forBlueprint($bp), StylePlan::hasOwnList($bp)];
    $bpLayout[$b['key']] = !$b['system'] && BlueprintLayout::apply($bp)[1] !== [];
    if (!$b['system'] && ($n = SamplePeople::fixBlueprint($bp)[1]) > 0) {
        $placeholderPeople[$b['key']] = ['name' => $b['name'], 'count' => $n];
    }
}
$styleNames = array_map(fn ($s) => $s['name'], Engine\DesignStyles::all());

$pageTitle = 'Blueprints';
$activeNav = 'blueprints';
require __DIR__ . '/partials/header.php';
?>
<?php if ($blocked): ?>
    <div class="alert alert-danger">
        <h2 class="h6"><i class="bi bi-shield-exclamation"></i> Blueprint “<?= e($blocked['name']) ?>” was not saved</h2>
        <p class="mb-2">The final check found <?= count($blocked['problems']) ?> thing(s) of the client that would have gone into the blueprint. Change them in
            <a href="<?= e(admin_url('pages.php', ['site' => $blocked['site']['id']])) ?>"><?= e($blocked['site']['name']) ?></a> (or in a copy of it), then save again.</p>
        <div class="table-responsive">
            <table class="table table-sm table-danger align-middle mb-0 small">
                <thead><tr><th>What</th><th>Where</th><th>Found</th></tr></thead>
                <tbody>
                <?php foreach ($blocked['problems'] as $p): ?>
                    <tr><td class="text-nowrap"><?= e($p['what']) ?></td><td><?= e($p['where']) ?></td><td><code><?= e($p['text']) ?></code></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php if ($placeholderPeople): ?>
    <div class="alert alert-warning">
        <i class="bi bi-person-exclamation"></i> These blueprints still have placeholder names in team or reviews (“Team member”, “Trainer name 1”) — every site made from them starts with those names.
        <div class="d-flex flex-wrap gap-2 mt-2">
        <?php foreach ($placeholderPeople as $k => $p): ?>
            <form method="post" action="<?= e($self) ?>" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="sample_names"><input type="hidden" name="key" value="<?= e($k) ?>">
                <button class="btn btn-sm btn-warning" type="submit"><i class="bi bi-magic"></i> <?= e($p['name']) ?>: use sample names (<?= (int) $p['count'] ?>)</button>
            </form>
        <?php endforeach; ?>
        </div>
        <div class="small mt-2">Names become “A. Das (Sample)”, “R. Nayak (Sample)” … (“Dr. …” for doctors, “Coach …” for trainers). Sites already made are not changed.</div>
    </div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-xl-8">
        <div class="card shadow-sm">
            <div class="card-header bg-body d-flex align-items-center">
                <span class="fw-semibold"><i class="bi bi-bookmarks"></i> Blueprints (<?= count($blueprints) ?>)</span>
                <a class="btn btn-sm btn-outline-secondary ms-auto" href="<?= e(admin_url('styles.php')) ?>"><i class="bi bi-palette"></i> Style Gallery</a>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('showcase.php')) ?>"><i class="bi bi-megaphone"></i> Showcase demos</a>
                <a class="btn btn-sm btn-primary" href="<?= e(admin_url('sites.php', ['action' => 'add'])) ?>"><i class="bi bi-plus-lg"></i> New site</a>
            </div>
            <?php if (!$blueprints): ?>
                <div class="card-body text-secondary">No blueprints yet. Open a site → Details → <strong>Save as blueprint</strong>.</div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead class="table-light"><tr><th>Blueprint</th><th class="d-none d-md-table-cell">Contents</th><th class="text-end">Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($blueprints as $b): $anchor = str_replace(':', '-', $b['key']); ?>
                        <tr id="<?= e($anchor) ?>">
                            <td>
                                <?php if ($b['system']): ?>
                                    <span class="fw-semibold"><?= e($b['name']) ?></span> <span class="badge text-bg-light border">built-in</span>
                                <?php else: ?>
                                    <form method="post" action="<?= e($self) ?>" class="d-flex gap-1" style="max-width: 320px">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="key" value="<?= e($b['key']) ?>">
                                        <input class="form-control form-control-sm" name="name" value="<?= e($b['name']) ?>" maxlength="100" required aria-label="Blueprint name">
                                        <button class="btn btn-sm btn-outline-secondary" type="submit" title="Rename"><i class="bi bi-check-lg"></i></button>
                                    </form>
                                <?php endif; ?>
                                <div class="small text-secondary mt-1">
                                    <?= e(Options::label(Options::BUSINESS_TYPES, $b['business_type'])) ?> · <?= e(Options::label(Options::WEBSITE_TYPES, $b['website_type'])) ?> ·
                                    <?= e(Region::options()[$b['region']] ?? $b['region']) ?>
                                </div>
                                <?php [$list, $own] = $bpStyles[$b['key']] ?? [[], false]; ?>
                                <div class="d-flex flex-wrap align-items-center gap-1 mt-1 small">
                                    <i class="bi bi-palette text-secondary" title="Design styles that suit it — the first is the default"></i>
                                    <?php foreach ($list as $i => $st): ?>
                                        <span class="badge <?= $i === 0 ? 'text-bg-primary' : 'text-bg-light border' ?>"<?= $i === 0 ? ' title="Default style"' : '' ?>><?= e($styleNames[$st] ?? $st) ?></span>
                                    <?php endforeach; ?>
                                    <?php if (!$list): ?><span class="text-secondary">no styles</span><?php endif; ?>
                                    <?php if (!$b['system'] && !$own && isset(StylePlan::BY_TYPE[$b['business_type']])): ?>
                                        <form method="post" action="<?= e($self) ?>" class="d-inline ms-1">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="set_styles"><input type="hidden" name="key" value="<?= e($b['key']) ?>">
                                            <button class="btn btn-link btn-sm p-0" type="submit" title="Save this list into the blueprint">Set styles</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (!empty($bpLayout[$b['key']])): ?>
                                        <form method="post" action="<?= e($self) ?>" class="d-inline ms-1">
                                            <?= csrf_field() ?><input type="hidden" name="action" value="suggested_layout"><input type="hidden" name="key" value="<?= e($b['key']) ?>">
                                            <button class="btn btn-link btn-sm p-0" type="submit" title="Suggested section order (map and contact added, coverage and newsletter turned off)">Use suggested layout</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="small d-none d-md-table-cell"><?= (int) $b['pages'] ?> page(s) · <?= (int) $b['sections'] ?> sections · <?= (int) $b['items'] ?> sample items</td>
                            <td class="text-end text-nowrap">
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('blueprints.php', ['action' => 'preview', 'key' => $b['key']])) ?>" target="_blank" rel="noopener" title="Preview"><i class="bi bi-eye"></i></a>
                                <a class="btn btn-sm btn-outline-primary" href="<?= e(admin_url('sites.php', ['action' => 'add', 'blueprint' => $b['key']])) ?>" title="New site from this blueprint"><i class="bi bi-plus-lg"></i> Use</a>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('blueprints.php', ['action' => 'export', 'key' => $b['key']])) ?>" title="Export JSON"><i class="bi bi-download"></i></a>
                                <?php if (!$b['system']): ?>
                                <form method="post" action="<?= e($self) ?>" class="d-inline" data-confirm="Delete the blueprint “<?= e($b['name']) ?>”? Sites made from it stay as they are." data-confirm-button="Delete">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="key" value="<?= e($b['key']) ?>">
                                    <button class="btn btn-sm btn-outline-danger" title="Delete"><i class="bi bi-trash"></i></button>
                                </form>
                                <?php endif; ?>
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
        <form class="card shadow-sm mb-3" method="post" action="<?= e($self) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="import">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-upload"></i> Import a blueprint</div>
            <div class="card-body">
                <input class="form-control mb-2" type="file" name="file" accept=".json,application/json" required>
                <div class="form-text mb-2">A .json file exported here. It is checked and cleaned like content typed in the editor; unknown sections are skipped, and files with phone numbers, e-mail addresses or links are refused.</div>
                <button class="btn btn-outline-primary" type="submit">Import</button>
            </div>
        </form>
        <div class="card shadow-sm">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-info-circle"></i> How it works</div>
            <div class="card-body small">
                <ol class="mb-0 ps-3">
                    <li>Build a good site once. Site → Details → <strong>Save as blueprint</strong>.</li>
                    <li>The business’s name, contacts, links, logo and own photos never go in: names become <code>{business}</code> / <code>{city}</code>, own photos become stock photos. If anything of the client is left, saving is refused with a list.</li>
                    <li>New site → <strong>Start from a blueprint</strong> → fill in Business info.</li>
                    <li>The publish checklist shows which sample texts, photos and items are still there.</li>
                </ol>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/partials/footer.php'; ?>
