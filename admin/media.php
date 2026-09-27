<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\MediaProcessor;

// Media library of one site (uploads/site-{id}/).
// GET:  page | action=list (JSON) | action=usage&id= (JSON)
// POST: check_hash | upload | update | crop | replace | delete   (all JSON)

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
$self = admin_url('media.php', ['site' => $siteId]);
$processor = new MediaProcessor(APP_ROOT);

/** Media row of this site from a request id, or a JSON 404. */
$own = function (int $id) use ($siteId): array {
    return MediaRepository::findForSite($siteId, $id) ?? json_response(['ok' => false, 'error' => 'Media not found.'], 404);
};

/** Validated folder name ('' = no folder). */
$folderInput = function (string $value): string {
    $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');
    if ($value !== '' && !preg_match(MediaRepository::FOLDER_PATTERN, $value)) {
        json_response(['ok' => false, 'error' => 'Folder names may use letters, numbers, spaces, - and _ (max 60).'], 422);
    }
    return $value;
};

/** The single uploaded file of a request, or a JSON error. */
$uploaded = function (string $field): array {
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || is_array($file['error'])) {
        json_response(['ok' => false, 'error' => 'No file received.'], 422);
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $message = match ($file['error']) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'File is too large (max 10 MB).',
            UPLOAD_ERR_PARTIAL => 'Upload was interrupted — try again.',
            UPLOAD_ERR_NO_FILE => 'No file received.',
            default => 'Upload failed (code ' . $file['error'] . ').',
        };
        json_response(['ok' => false, 'error' => $message], 422);
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        json_response(['ok' => false, 'error' => 'Invalid upload.'], 422);
    }
    return $file;
};

$withUsage = function (array $m, array $usage): array {
    return MediaRepository::toJson($m) + ['used' => count($usage[(int) $m['id']] ?? [])];
};

// ---------------------------------------------------------------------
// JSON API
// ---------------------------------------------------------------------
if (!is_post() && query('action') === 'list') {
    $usage = MediaUsage::scan($siteId);
    $items = MediaRepository::forSite($siteId, ['folder' => query('folder'), 'q' => query('q')]);
    if (query('unused') === '1') {
        $items = array_filter($items, fn ($m) => empty($usage[(int) $m['id']]));
    }
    json_response([
        'ok'      => true,
        'items'   => array_values(array_map(fn ($m) => $withUsage($m, $usage), $items)),
        'folders' => MediaRepository::folders($siteId),
    ]);
}

if (!is_post() && query('action') === 'usage') {
    $m = $own(query_int('id'));
    json_response(['ok' => true, 'places' => MediaUsage::scan($siteId)[(int) $m['id']] ?? []]);
}

if (is_post()) {
    csrf_verify();
    switch (input('action')) {
        case 'check_hash':
            $hash = strtolower(input('hash'));
            $dup = preg_match('/^[0-9a-f]{40}$/', $hash) ? MediaRepository::findByHash($siteId, $hash) : null;
            json_response(['ok' => true, 'duplicate' => $dup ? MediaRepository::toJson($dup) : null]);

        case 'upload':
            $file = $uploaded('file');
            $folder = $folderInput(input('folder'));
            // Server-side duplicate check too (the browser may not have hashed it).
            if (input('force') !== '1' && ($dup = MediaRepository::findByHash($siteId, MediaProcessor::hash($file['tmp_name'])))) {
                json_response(['ok' => true, 'duplicate' => MediaRepository::toJson($dup)]);
            }
            try {
                $stored = $processor->process($file['tmp_name'], (string) $file['name'], $siteId);
            } catch (RuntimeException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            $id = MediaRepository::create($siteId, $stored, (string) $file['name'], $folder);
            json_response(['ok' => true, 'item' => MediaRepository::toJson(MediaRepository::find($id)) + ['used' => 0]]);

        case 'update':
            $m = $own(input_int('id'));
            $alt = mb_substr(input('alt'), 0, 255);
            MediaRepository::updateMeta((int) $m['id'], $alt, $folderInput(input('folder')));
            json_response(['ok' => true, 'item' => MediaRepository::toJson(MediaRepository::find((int) $m['id']))]);

        case 'crop':
            $m = $own(input_int('id'));
            if (($m['kind'] ?? 'image') !== 'image') {
                json_response(['ok' => false, 'error' => 'SVG files can\'t be cropped.'], 422);
            }
            try {
                $stored = $processor->crop($m['path'], input_int('x'), input_int('y'), input_int('w'), input_int('h'));
            } catch (RuntimeException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            MediaRepository::updateFile((int) $m['id'], $stored);
            json_response(['ok' => true, 'item' => MediaRepository::toJson(MediaRepository::find((int) $m['id']))]);

        case 'replace':
            $m = $own(input_int('id'));
            $file = $uploaded('file');
            $base = substr($m['path'], 0, (int) strrpos($m['path'], '.'));
            try {
                // Same path stem, so media:ID keeps pointing at the new image everywhere it is used.
                $stored = $processor->process($file['tmp_name'], (string) $file['name'], $siteId, $base);
            } catch (RuntimeException $e) {
                json_response(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            // Remove old files the new version no longer has (other extension / fewer variants).
            $keep = array_merge([$stored['path']], array_column($stored['variants'], 'path'));
            $processor->deleteFiles(in_array($m['path'], $keep, true) ? '' : $m['path'],
                array_filter($m['variants'], fn ($v) => !in_array($v['path'], $keep, true)));
            MediaRepository::updateFile((int) $m['id'], $stored, (string) $file['name']);
            json_response(['ok' => true, 'item' => MediaRepository::toJson(MediaRepository::find((int) $m['id']))]);

        case 'regenerate':
            // Add the wide (2400px) variant to older images, a few per request (the page repeats until done).
            $todo = array_values(array_filter(MediaRepository::forSite($siteId), fn ($m) => ($m['kind'] ?? 'image') === 'image'
                && (int) $m['width'] > MediaProcessor::WIDE_FROM && !array_filter($m['variants'], fn ($v) => !empty($v['wide']))));
            $done = 0;
            foreach (array_slice($todo, 0, 4) as $m) {
                if ($variants = $processor->addWide($m)) {
                    MediaRepository::updateVariants((int) $m['id'], $variants);
                }
                $done++;
            }
            json_response(['ok' => true, 'done' => $done, 'left' => max(0, count($todo) - $done)]);

        case 'delete':
            $m = $own(input_int('id'));
            $places = MediaUsage::scan($siteId)[(int) $m['id']] ?? [];
            if ($places) {
                json_response(['ok' => false, 'error' => 'This image is in use. Replace it instead, or remove it from these places first.', 'places' => $places], 409);
            }
            $processor->deleteFiles($m['path'], $m['variants']);
            MediaRepository::delete((int) $m['id']);
            json_response(['ok' => true]);

        default:
            json_response(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
}

// ---------------------------------------------------------------------
// Page
// ---------------------------------------------------------------------
$pageTitle = 'Media';
$activeNav = 'sites';
require __DIR__ . '/partials/header.php';
$siteTab = 'media';
require __DIR__ . '/partials/site_tabs.php';
?>
<link rel="stylesheet" href="<?= e(asset('vendor/cropperjs/cropper.min.css')) ?>">

<div class="wf-media-page" data-media-library>
    <div class="card shadow-sm mb-3">
        <div class="card-body d-flex flex-wrap gap-2 align-items-center">
            <label class="btn btn-primary mb-0">
                <i class="bi bi-cloud-arrow-up"></i> Upload images
                <input type="file" class="d-none" multiple accept="image/jpeg,image/png,image/webp,image/gif,image/svg+xml,.svg" data-upload-input>
            </label>
            <button type="button" class="btn btn-outline-secondary" data-regenerate title="Create the extra 2400px size (full-width heroes and backgrounds) for images uploaded earlier"><i class="bi bi-aspect-ratio"></i> Make large sizes</button>
            <select class="form-select w-auto" data-folder-filter aria-label="Folder"><option value="">All folders</option></select>
            <input type="search" class="form-control w-auto flex-grow-1" placeholder="Search name or alt text" data-search style="min-width: 180px">
            <div class="form-check form-switch m-0">
                <input class="form-check-input" type="checkbox" id="unused-only" data-unused>
                <label class="form-check-label small" for="unused-only">Unused only</label>
            </div>
            <span class="small text-secondary ms-auto" data-count></span>
        </div>
        <div class="px-3 pb-3" data-queue></div>
    </div>

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="wf-dropzone" data-dropzone>
                <div class="wf-media-grid" data-grid></div>
                <div class="wf-dropzone-hint"><i class="bi bi-cloud-arrow-up"></i> Drop images to upload</div>
                <p class="text-secondary text-center py-5 mb-0 d-none" data-empty>No images yet — upload or drag &amp; drop JPG, PNG, WebP, GIF or SVG files (max 10 MB each).</p>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card shadow-sm wf-media-details" data-details>
                <div class="card-body text-secondary small" data-details-empty>Select an image to see details, edit alt text, crop, replace or delete it.</div>
                <div class="card-body d-none" data-details-body>
                    <img class="wf-media-preview mb-2" data-d-preview alt="">
                    <div class="small text-secondary mb-2" data-d-meta></div>
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="d-alt">Alt text (describe the image)</label>
                        <input class="form-control form-control-sm" id="d-alt" maxlength="255" data-d-alt>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small mb-1" for="d-folder">Folder</label>
                        <input class="form-control form-control-sm" id="d-folder" maxlength="60" list="folder-list" data-d-folder placeholder="e.g. Gallery">
                        <datalist id="folder-list" data-folder-list></datalist>
                    </div>
                    <button type="button" class="btn btn-sm btn-primary mb-3" data-d-save>Save details</button>
                    <div class="d-flex flex-wrap gap-1 mb-3">
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-d-crop><i class="bi bi-crop"></i> Crop</button>
                        <label class="btn btn-sm btn-outline-secondary mb-0"><i class="bi bi-arrow-repeat"></i> Replace
                            <input type="file" class="d-none" accept="image/jpeg,image/png,image/webp,image/gif,image/svg+xml,.svg" data-d-replace></label>
                        <button type="button" class="btn btn-sm btn-outline-danger ms-auto" data-d-delete><i class="bi bi-trash"></i> Delete</button>
                    </div>
                    <div class="small fw-semibold mb-1">Used in</div>
                    <ul class="small ps-3 mb-0" data-d-usage></ul>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Crop -->
<div class="modal fade" id="cropModal" tabindex="-1" aria-labelledby="cropTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="cropTitle">Crop image</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Aspect ratio">
                    <button type="button" class="btn btn-outline-secondary" data-ratio="1">1:1</button>
                    <button type="button" class="btn btn-outline-secondary" data-ratio="1.3333">4:3</button>
                    <button type="button" class="btn btn-outline-secondary" data-ratio="1.7778">16:9</button>
                    <button type="button" class="btn btn-outline-secondary active" data-ratio="NaN">Free</button>
                </div>
                <div class="wf-crop-area"><img data-crop-img alt=""></div>
                <p class="form-text mb-0">The cropped image replaces the original everywhere it is used.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" data-crop-apply><i class="bi bi-crop"></i> Apply crop</button>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/partials/media_picker.php'; ?>
<script src="<?= e(asset('vendor/sortablejs/Sortable.min.js')) ?>"></script>
<script src="<?= e(asset('vendor/cropperjs/cropper.min.js')) ?>"></script>
<script src="<?= e(asset('admin/media.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
