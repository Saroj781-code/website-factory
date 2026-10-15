<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\ItemPresenter;
use Engine\ItemTypes;
use Engine\UrlRules;

// Publish tab: export settings, "Export now" (static files + ZIP + check report),
// export history (download, Live pin, delete) and versions (save, preview, restore).
// GET:  page | action=download&id=  (ZIP)
// POST: save_settings | checklist (JSON) | export (JSON) | live | unlive | delete | save_version | restore

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
$self = admin_url('publish.php', ['site' => $siteId]);
$adminId = (int) (current_admin()['id'] ?? 0) ?: null;

if (!is_post() && query('action') === 'download') {
    $export = ExportRepository::find($siteId, query_int('id')) ?? abort(404, 'Export not found.');
    $zip = ExportRepository::zipPath($export) ?? abort(404, 'The ZIP file is missing.');
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($zip) . '"');
    header('Content-Length: ' . filesize($zip));
    readfile($zip);
    exit;
}

if (is_post()) {
    csrf_verify();
    switch (input('action')) {
        case 'save_settings':
            $domain = rtrim(input('domain'), '/');
            $base = trim(input('base_path'));
            $errors = [];
            if ($domain !== '' && (!UrlRules::isHttpUrl($domain) || parse_url($domain, PHP_URL_PATH) || parse_url($domain, PHP_URL_QUERY))) {
                $errors[] = 'Domain: use the full address without a path, e.g. https://clientsite.com';
            }
            if (!preg_match('#^/([a-z0-9][a-z0-9-]*/)*$#', $base === '' ? '/' : '/' . trim($base, '/') . (trim($base, '/') === '' ? '' : '/'))) {
                $errors[] = 'Base path: "/" for a domain root, or a folder like /spice-garden/ (lowercase letters, numbers, hyphens).';
            }
            $detail = [];
            $segments = [];
            foreach (array_keys(ItemPresenter::SECTION_FOR_TYPE) as $type) {
                $segment = strtolower(trim((string) ($_POST['detail'][$type]['segment'] ?? ''), " /"));
                $on = ($_POST['detail'][$type]['on'] ?? '') === '1';
                if ($on && !preg_match('/^[a-z0-9][a-z0-9-]{0,40}$/', $segment)) {
                    $errors[] = ucfirst($type) . ' pages: the URL folder may use lowercase letters, numbers and hyphens.';
                }
                if ($on && isset($segments[$segment])) {
                    $errors[] = "Two item types use the folder \"{$segment}\".";
                }
                $segments[$segment] = true;
                $detail[$type] = ['on' => $on, 'segment' => $segment];
            }
            if ($errors) {
                foreach ($errors as $e) {
                    flash('danger', $e);
                }
                redirect($self);
            }
            $settings = SiteRepository::settings($site);
            $settings['publish'] = ['base_path' => '/' . trim($base, '/') . (trim($base, '/') === '' ? '' : '/'), 'detail' => $detail];
            SiteRepository::saveSettings($siteId, $settings);
            DB::update('sites', ['domain' => $domain !== '' ? $domain : null], ['id' => $siteId]);
            flash('success', 'Publish settings saved.');
            redirect($self);

        case 'children_consent': // schools and play schools: the parents agreed to the children's photos and names
            $settings = SiteRepository::settings($site);
            $settings['children_consent'] = input('consent') === '1';
            SiteRepository::saveSettings($siteId, $settings);
            flash('success', $settings['children_consent'] ? 'Saved: the parents’ permission is noted for this site.' : 'Saved: no permission noted.');
            redirect($self . '#children-consent');

        case 'checklist':
            json_response(['ok' => true, 'checklist' => PublishChecklist::run($site)]);

        case 'export':
            try {
                $export = ExportRepository::run(SiteRepository::find($siteId), $adminId);
            } catch (Throwable $e) {
                json_response(['ok' => false, 'error' => 'Export failed: ' . $e->getMessage()], 500);
            }
            json_response(['ok' => true, 'export' => [
                'id' => $export['id'], 'status' => $export['status'], 'pages' => $export['page_count'], 'files' => $export['file_count'],
                'zip_mb' => round($export['zip_bytes'] / 1048576, 2), 'log' => $export['log'], 'report' => $export['report'],
                'download' => admin_url('publish.php', ['site' => $siteId, 'action' => 'download', 'id' => $export['id']]),
            ]]);

        case 'live':
        case 'unlive':
            $export = ExportRepository::find($siteId, input_int('id')) ?? abort(404, 'Export not found.');
            if (input('action') === 'live' && $export['status'] === 'errors') {
                flash('danger', 'This export has errors, so it cannot be marked LIVE. Fix them (see the checklist), export again and mark that one.');
                redirect($self);
            }
            ExportRepository::setLive($siteId, (int) $export['id'], input('action') === 'live');
            flash('success', input('action') === 'live' ? "Export {$export['stamp']} is now marked LIVE (it will never be removed automatically)." : 'Live mark removed.');
            redirect($self);

        case 'delete':
            $export = ExportRepository::find($siteId, input_int('id')) ?? abort(404, 'Export not found.');
            if ($export['is_live']) {
                flash('warning', 'Remove the LIVE mark before deleting this export.');
                redirect($self);
            }
            ExportRepository::delete($export);
            flash('success', "Export {$export['stamp']} deleted.");
            redirect($self);

        case 'save_version':
            $id = VersionRepository::save($siteId, input('note') ?: 'Saved by hand', $adminId);
            flash('success', 'Version saved.');
            redirect($self . '#versions');

        case 'restore':
            try {
                $result = VersionRepository::restore($siteId, input_int('id'), $adminId);
            } catch (InvalidArgumentException $e) {
                flash('danger', $e->getMessage());
                redirect($self . '#versions');
            }
            flash('success', 'Version restored. The previous state was saved first — restore that one to go back.');
            if ($result['missing_media']) {
                flash('warning', count($result['missing_media']) . ' image(s) used by that version are no longer in the Media library (media ' . implode(', ', array_slice($result['missing_media'], 0, 10)) . '). Pick new images where they are empty.');
            }
            redirect($self . '#versions');

        default:
            abort(400, 'Unknown action.');
    }
}

$settings = ExportRepository::settings($site);
$exports = ExportRepository::forSite($siteId);
$versions = VersionRepository::forSite($siteId);
$types = ItemTypes::instance();
$statusBadge = fn (string $s) => ['ok' => '<span class="badge text-bg-success">No problems</span>', 'warnings' => '<span class="badge text-bg-warning">Warnings</span>', 'errors' => '<span class="badge text-bg-danger">Errors</span>'][$s] ?? e($s);

$pageTitle = 'Publish';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
$siteTab = 'publish';
require __DIR__ . '/partials/site_tabs.php';
?>
<div class="row g-3">
    <div class="col-xl-5">
        <!-- Publish checklist -->
        <div class="card shadow-sm mb-3" data-checklist data-url="<?= e($self) ?>">
            <div class="card-header bg-body fw-semibold d-flex align-items-center gap-2">
                <span><i class="bi bi-clipboard-check"></i> Publish checklist</span>
                <span class="ms-auto" data-checklist-score></span>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-checklist-run title="Check again"><i class="bi bi-arrow-clockwise"></i></button>
            </div>
            <div class="card-body small" data-checklist-body><span class="spinner-border spinner-border-sm"></span> Checking the site…</div>
        </div>

        <?php if (in_array($site['business_type'], PublishChecklist::CHILDREN_TYPES, true)): $consent = !empty(SiteRepository::settings($site)['children_consent']); ?>
        <form class="card shadow-sm mb-3" id="children-consent" method="post" action="<?= e($self) ?>">
            <?= csrf_field() ?><input type="hidden" name="action" value="children_consent">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-people"></i> Children on the site</div>
            <div class="card-body small">
                <div class="form-check mb-2">
                    <input type="hidden" name="consent" value="0">
                    <input class="form-check-input" type="checkbox" id="consent" name="consent" value="1"<?= $consent ? ' checked' : '' ?>>
                    <label class="form-check-label" for="consent">Parents’ permission taken for every photo and name of a child on this website</label>
                </div>
                <p class="text-secondary mb-2">Until this is ticked, the checklist warns when the client’s own photos (gallery, achievements, reviews) or achievement texts with names are on the site. Prefer photos from behind, groups from a distance, or no children at all.</p>
                <button class="btn btn-sm btn-outline-primary" type="submit">Save</button>
            </div>
        </form>
        <?php endif; ?>

        <!-- Export now -->
        <div class="card shadow-sm mb-3">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-box-arrow-up"></i> Export</div>
            <div class="card-body">
                <p class="small text-secondary">Builds the static website (clean URLs, only the files it uses), checks every link and image, and makes a ZIP. A version of the current content is saved with it.</p>
                <button type="button" class="btn btn-primary" data-export-now data-url="<?= e($self) ?>"><i class="bi bi-rocket-takeoff"></i> Export now</button>
                <div class="alert alert-danger small mt-3 mb-0 d-none" data-export-confirm>
                    <strong>The checklist has <span data-export-confirm-count></span> error(s).</strong> You can export anyway (for a client preview), but this export cannot be marked LIVE.
                    <div class="mt-2"><button type="button" class="btn btn-sm btn-danger" data-export-anyway>Export anyway</button>
                    <button type="button" class="btn btn-sm btn-link" data-export-cancel>Cancel</button></div>
                </div>
                <ol class="wf-export-steps small mt-3 mb-0 d-none" data-export-steps>
                    <li>Saving a version</li><li>Rendering pages</li><li>Copying files</li><li>Checking links &amp; images</li><li>Making the ZIP</li>
                </ol>
                <div class="mt-3" data-export-result></div>
            </div>
        </div>

        <!-- Settings -->
        <form method="post" action="<?= e($self) ?>" class="card shadow-sm mb-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_settings">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-gear"></i> Publish settings</div>
            <div class="card-body">
                <div class="mb-3">
                    <label class="form-label fw-semibold small" for="domain">Primary domain</label>
                    <input class="form-control" id="domain" name="domain" value="<?= e((string) ($site['domain'] ?? '')) ?>" placeholder="https://clientsite.com">
                    <div class="form-text">Used for canonical links, sitemap.xml, share images and structured data (SEO tab). Pages link to each other relatively, so the export works anywhere.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold small" for="base_path">Base path</label>
                    <input class="form-control font-monospace" id="base_path" name="base_path" value="<?= e($settings['base_path']) ?>" placeholder="/">
                    <div class="form-text"><code>/</code> when the site is at a domain root; <code>/<?= e($site['slug']) ?>/</code> when it is in a subfolder (e.g. preview.sarojdigital.in/<?= e($site['slug']) ?>/). Only the 404 page needs this.</div>
                </div>
                <h3 class="h6 mt-4">Detail pages</h3>
                <p class="small text-secondary">A page for every item of a type (photos, price, description, order button). Names in the lists link to them.</p>
                <?php foreach ($settings['detail'] as $type => $d): $t = $types->get($type); ?>
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <input type="hidden" name="detail[<?= e($type) ?>][on]" value="0">
                        <div class="form-check form-switch m-0" style="min-width: 150px">
                            <input class="form-check-input" type="checkbox" role="switch" id="d-<?= e($type) ?>" name="detail[<?= e($type) ?>][on]" value="1"<?= $d['on'] ? ' checked' : '' ?>>
                            <label class="form-check-label" for="d-<?= e($type) ?>"><?= e($t['plural'] ?? $type) ?></label>
                        </div>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text font-monospace">/</span>
                            <input class="form-control font-monospace" name="detail[<?= e($type) ?>][segment]" value="<?= e($d['segment']) ?>" aria-label="<?= e($t['plural'] ?? $type) ?> URL folder">
                            <span class="input-group-text font-monospace">/name/</span>
                        </div>
                    </div>
                <?php endforeach; ?>
                <button class="btn btn-outline-primary mt-2" type="submit"><i class="bi bi-check-lg"></i> Save settings</button>
            </div>
        </form>
    </div>

    <div class="col-xl-7">
        <!-- History -->
        <div class="card shadow-sm mb-3">
            <div class="card-header bg-body fw-semibold d-flex"><span><i class="bi bi-clock-history"></i> Exports</span><span class="ms-auto small text-secondary fw-normal">Newest <?= ExportRepository::KEEP ?> are kept; LIVE is never removed</span></div>
            <?php if (!$exports): ?>
                <div class="card-body text-secondary small">No exports yet.</div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light"><tr><th>When</th><th>Pages / files</th><th>ZIP</th><th>Check</th><th class="text-end">Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($exports as $x): $r = $x['report']; ?>
                        <tr class="<?= $x['is_live'] ? 'table-success' : '' ?>">
                            <td class="small">
                                <?= e(format_date($x['created_at'], 'd M Y, H:i')) ?>
                                <?php if ($x['is_live']): ?><span class="badge text-bg-success ms-1">LIVE</span><?php endif; ?>
                                <div class="text-secondary"><?= e($x['admin_name'] ?? '') ?><?= $x['version_no'] ? ' · v' . (int) $x['version_no'] : '' ?> · base <?= e($x['base_path']) ?></div>
                            </td>
                            <td class="small"><?= (int) $x['page_count'] ?> / <?= (int) $x['file_count'] ?></td>
                            <td class="small text-nowrap"><?= number_format($x['zip_bytes'] / 1048576, 1) ?> MB</td>
                            <td>
                                <details class="small">
                                    <summary><?= $statusBadge($x['status']) ?><?php if (isset($r['checklist']['score'])): ?> <span class="badge text-bg-light border" title="Checklist score"><?= (int) $r['checklist']['score'] ?>/100</span><?php endif; ?></summary>
                                    <?php foreach ($r['checklist']['errors'] ?? [] as $p): ?><div class="text-danger">✗ <?= e($p['message']) ?></div><?php endforeach; ?>
                                    <?php foreach ($r['errors'] as $p): ?><div class="text-danger"><?= e($p['file'] . ': ' . $p['message']) ?></div><?php endforeach; ?>
                                    <?php foreach ($r['warnings'] as $p): ?><div class="text-warning-emphasis"><?= e($p['file'] . ': ' . $p['message']) ?></div><?php endforeach; ?>
                                    <?php foreach ($r['log'] ?? [] as $line): ?><div class="text-secondary"><?= e($line) ?></div><?php endforeach; ?>
                                </details>
                            </td>
                            <td class="text-end text-nowrap">
                                <a class="btn btn-sm btn-outline-primary" href="<?= e(admin_url('publish.php', ['site' => $siteId, 'action' => 'download', 'id' => $x['id']])) ?>" title="Download ZIP"><i class="bi bi-download"></i></a>
                                <form method="post" action="<?= e($self) ?>" class="d-inline">
                                    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
                                    <?php if ($x['is_live']): ?>
                                        <button class="btn btn-sm btn-success" name="action" value="unlive" title="Remove LIVE mark"><i class="bi bi-pin-angle-fill"></i></button>
                                    <?php elseif ($x['status'] === 'errors'): ?>
                                        <span class="d-inline-block" tabindex="0" title="Has errors — cannot be marked LIVE. Fix them and export again."><button class="btn btn-sm btn-outline-secondary" type="button" disabled aria-label="Cannot mark LIVE: this export has errors"><i class="bi bi-pin-angle"></i></button></span>
                                    <?php else: ?>
                                        <button class="btn btn-sm btn-outline-success" name="action" value="live" title="Mark as LIVE (the version on the client's server)"><i class="bi bi-pin-angle"></i></button>
                                    <?php endif; ?>
                                </form>
                                <?php if (!$x['is_live']): ?>
                                <form method="post" action="<?= e($self) ?>" class="d-inline" data-confirm="Delete export <?= e($x['stamp']) ?> (folder and ZIP)?" data-confirm-button="Delete">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $x['id'] ?>">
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

        <!-- Versions -->
        <div class="card shadow-sm mb-3" id="versions">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-layers"></i> Versions</div>
            <div class="card-body pb-2">
                <form method="post" action="<?= e($self) ?>" class="d-flex gap-2 mb-2">
                    <?= csrf_field() ?><input type="hidden" name="action" value="save_version">
                    <input class="form-control form-control-sm" name="note" maxlength="255" placeholder="Note, e.g. Before changing the menu" aria-label="Version note">
                    <button class="btn btn-sm btn-outline-primary text-nowrap" type="submit"><i class="bi bi-save"></i> Save version</button>
                </form>
                <div class="form-text mb-2">A version holds pages, sections, Content-tab items, Business info, theme and settings (images stay in the Media library).</div>
            </div>
            <?php if ($versions): ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead class="table-light"><tr><th>#</th><th>Note</th><th>When / who</th><th class="text-end">Actions</th></tr></thead>
                    <tbody>
                    <?php foreach ($versions as $v): ?>
                        <tr>
                            <td class="fw-semibold">v<?= (int) $v['version_no'] ?></td>
                            <td class="small"><?= e($v['note'] ?? '') ?><?= $v['exports'] ? ' <span class="badge text-bg-light border">exported</span>' : '' ?></td>
                            <td class="small text-secondary"><?= e(format_date($v['created_at'], 'd M Y, H:i')) ?><br><?= e($v['admin_name'] ?? '') ?></td>
                            <td class="text-end text-nowrap">
                                <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('preview.php', ['site' => $siteId, 'version' => $v['id']])) ?>" target="_blank" rel="noopener" title="Preview this version"><i class="bi bi-eye"></i></a>
                                <form method="post" action="<?= e($self) ?>" class="d-inline" data-confirm="Restore v<?= (int) $v['version_no'] ?>? The current state is saved as a new version first, so you can come back." data-confirm-button="Restore" data-confirm-class="btn-primary">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
                                    <button class="btn btn-sm btn-outline-primary" title="Restore"><i class="bi bi-arrow-counterclockwise"></i> Restore</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="<?= e(asset('admin/publish.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
