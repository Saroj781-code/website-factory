<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// PDF documents of a site (includes/SiteDocuments.php): upload, rename, delete.
// Sections pick them in a "document" field (e.g. Public disclosure, Notice board).
// POST: upload (file, title) | rename (id, title) | delete (id)

$site = SiteRepository::find(query_int('site') ?: input_int('site')) ?? abort(404, 'Site not found.');
$siteId = (int) $site['id'];
$self = admin_url('documents.php', ['site' => $siteId]);

if (is_post()) {
    csrf_verify();
    try {
        switch (input('action')) {
            case 'upload':
                SiteDocuments::add($site, $_FILES['file'] ?? [], input('title'));
                flash('success', 'Document added. Choose it in a section (e.g. “Public disclosure”).');
                break;
            case 'rename':
                SiteDocuments::rename($site, input('id'), input('title'));
                flash('success', 'Title saved.');
                break;
            case 'delete':
                SiteDocuments::delete($site, input('id'));
                flash('success', 'Document deleted. Sections that showed it leave it out now.');
                break;
            default:
                abort(400, 'Unknown action.');
        }
    } catch (RuntimeException $e) {
        flash('danger', $e->getMessage());
    }
    redirect($self);
}

$docs = SiteDocuments::all($site);
$pageTitle = 'Documents · ' . $site['name'];
$activeNav = 'sites';
$siteTab = 'documents';
require __DIR__ . '/partials/header.php';
require __DIR__ . '/partials/site_tabs.php';
?>
<div class="row g-3">
    <div class="col-lg-4">
        <form class="card shadow-sm" method="post" action="<?= e($self) ?>" enctype="multipart/form-data">
            <?= csrf_field() ?><input type="hidden" name="action" value="upload">
            <div class="card-header bg-body fw-semibold"><i class="bi bi-file-earmark-pdf"></i> Add a PDF</div>
            <div class="card-body">
                <label class="form-label small" for="doc-title">Title</label>
                <input class="form-control mb-2" id="doc-title" name="title" maxlength="120" placeholder="Affiliation letter, Fee structure …">
                <input class="form-control mb-2" type="file" name="file" accept="application/pdf,.pdf" required aria-label="PDF file">
                <button class="btn btn-primary" type="submit">Upload</button>
                <div class="form-text">PDF only, up to <?= (int) (SiteDocuments::MAX_BYTES / 1048576) ?> MB. Checked by its contents, saved under a random name. Anyone with the website’s link can open a document that a section shows.</div>
            </div>
        </form>
    </div>
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-header bg-body fw-semibold"><?= count($docs) ?> document(s)</div>
            <?php if (!$docs): ?>
                <div class="card-body text-secondary small">No documents yet. A school’s “Mandatory Public Disclosure” section stays hidden until it has at least one.</div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($docs as $d): ?>
                        <li class="list-group-item d-flex flex-wrap align-items-center gap-2">
                            <i class="bi bi-file-earmark-pdf text-danger"></i>
                            <form method="post" action="<?= e($self) ?>" class="d-flex gap-2 flex-grow-1">
                                <?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= e($d['id']) ?>">
                                <input class="form-control form-control-sm" name="title" value="<?= e($d['title']) ?>" maxlength="120" aria-label="Title">
                                <button class="btn btn-sm btn-outline-secondary" type="submit">Save</button>
                            </form>
                            <span class="small text-secondary text-nowrap"><?= e(SiteDocuments::size($d['bytes'])) ?> · <?= e(format_date($d['uploaded'])) ?></span>
                            <a class="btn btn-sm btn-outline-secondary" href="<?= e(url(SiteDocuments::assetPath($siteId, $d['id']))) ?>" target="_blank" rel="noopener" title="Open"><i class="bi bi-box-arrow-up-right"></i></a>
                            <form method="post" action="<?= e($self) ?>" data-confirm="Delete “<?= e($d['title']) ?>”?" data-confirm-button="Delete"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($d['id']) ?>"><button class="btn btn-sm btn-outline-danger" type="submit" title="Delete"><i class="bi bi-trash"></i></button></form>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php require __DIR__ . '/partials/footer.php'; ?>
