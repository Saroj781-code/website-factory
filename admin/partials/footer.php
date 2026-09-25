        </main>
    </div>
</div>

<!-- Shared confirm dialog, used by any <form data-confirm="..."> -->
<div class="modal fade" id="wfConfirm" tabindex="-1" aria-labelledby="wfConfirmTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="wfConfirmTitle">Please confirm</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body"><p class="mb-0" id="wfConfirmMessage"></p></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="wfConfirmOk">Yes, continue</button>
            </div>
        </div>
    </div>
</div>

<script src="<?= e(asset('vendor/bootstrap/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset('admin/admin.js')) ?>"></script>
</body>
</html>
