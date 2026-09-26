<?php
/**
 * Media picker modal + shared upload code (assets/admin/media-picker.js).
 * Include on any page with image/gallery fields. Needs $siteId.
 * @var int $siteId
 */
?>
<div class="modal fade" id="mediaPicker" tabindex="-1" aria-labelledby="mediaPickerTitle" aria-hidden="true"
     data-media-endpoint="<?= e(admin_url('media.php', ['site' => $siteId])) ?>"
     data-csrf="<?= e(csrf_token()) ?>">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header gap-2 flex-wrap">
                <h2 class="modal-title fs-5 me-auto" id="mediaPickerTitle">Media library</h2>
                <label class="btn btn-sm btn-primary mb-0">
                    <i class="bi bi-cloud-arrow-up"></i> Upload
                    <input type="file" class="d-none" multiple accept="image/jpeg,image/png,image/webp,image/gif,image/svg+xml,.svg" data-picker-upload>
                </label>
                <select class="form-select form-select-sm w-auto" data-picker-folder aria-label="Folder"><option value="">All folders</option></select>
                <input type="search" class="form-control form-control-sm w-auto" placeholder="Search" data-picker-search>
                <button type="button" class="btn-close ms-2" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div data-picker-queue></div>
                <div class="wf-media-grid" data-picker-grid></div>
                <p class="text-secondary text-center py-4 mb-0 d-none" data-picker-empty>No images yet — upload some.</p>
            </div>
            <div class="modal-footer">
                <span class="small text-secondary me-auto" data-picker-selection></span>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" data-picker-choose disabled>Use selected</button>
            </div>
        </div>
    </div>
</div>
<script src="<?= e(asset('admin/media-picker.js')) ?>"></script>
