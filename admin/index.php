<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Counts exclude archived records; archived totals are shown separately.
$totalClients = (int) DB::value('SELECT COUNT(*) FROM clients WHERE archived_at IS NULL');
$archivedClients = (int) DB::value('SELECT COUNT(*) FROM clients WHERE archived_at IS NOT NULL');

$statusCounts = SiteRepository::statusCounts(['archived' => 'active']);
$totalSites = array_sum($statusCounts);
$archivedSites = (int) DB::value('SELECT COUNT(*) FROM sites WHERE archived_at IS NOT NULL');

$monthStart = date('Y-m-01 00:00:00');
$newThisMonth = (int) DB::value('SELECT COUNT(*) FROM sites WHERE archived_at IS NULL AND created_at >= ?', [$monthStart]);

$recentSites = SiteRepository::search(['archived' => 'active'], 5, 0);

$statusIcons = ['draft' => 'bi-pencil-square', 'demo' => 'bi-eye', 'live' => 'bi-broadcast', 'suspended' => 'bi-pause-circle'];

$pageTitle = 'Dashboard';
$activeNav = 'dashboard';
require __DIR__ . '/partials/header.php';
?>
<div class="row g-3 mb-4">
    <div class="col-6 col-xl-4">
        <a class="card wf-stat h-100 shadow-sm" href="<?= e(admin_url('clients.php')) ?>">
            <div class="card-body d-flex justify-content-between">
                <div>
                    <div class="text-secondary small">Total clients</div>
                    <div class="wf-stat-value"><?= $totalClients ?></div>
                    <?php if ($archivedClients): ?><div class="small text-secondary">+<?= $archivedClients ?> archived</div><?php endif; ?>
                </div>
                <i class="bi bi-people wf-stat-icon text-primary"></i>
            </div>
        </a>
    </div>
    <div class="col-6 col-xl-4">
        <a class="card wf-stat h-100 shadow-sm" href="<?= e(admin_url('sites.php')) ?>">
            <div class="card-body d-flex justify-content-between">
                <div>
                    <div class="text-secondary small">Total sites</div>
                    <div class="wf-stat-value"><?= $totalSites ?></div>
                    <?php if ($archivedSites): ?><div class="small text-secondary">+<?= $archivedSites ?> archived</div><?php endif; ?>
                </div>
                <i class="bi bi-globe2 wf-stat-icon text-primary"></i>
            </div>
        </a>
    </div>
    <div class="col-12 col-xl-4">
        <div class="card wf-stat h-100 shadow-sm">
            <div class="card-body d-flex justify-content-between">
                <div>
                    <div class="text-secondary small">New sites this month (<?= e(date('F Y')) ?>)</div>
                    <div class="wf-stat-value"><?= $newThisMonth ?></div>
                </div>
                <i class="bi bi-calendar-plus wf-stat-icon text-success"></i>
            </div>
        </div>
    </div>
</div>

<h2 class="h6 text-secondary text-uppercase mb-3">Sites by status</h2>
<div class="row g-3 mb-4">
    <?php foreach (Options::SITE_STATUSES as $status => $label): ?>
        <div class="col-6 col-md-3">
            <a class="card wf-stat h-100 shadow-sm border-start border-4 border-<?= Options::STATUS_COLORS[$status] ?>"
               href="<?= e(admin_url('sites.php', ['status' => $status])) ?>">
                <div class="card-body d-flex justify-content-between">
                    <div>
                        <div class="text-secondary small"><?= e($label) ?></div>
                        <div class="wf-stat-value"><?= $statusCounts[$status] ?></div>
                    </div>
                    <i class="bi <?= $statusIcons[$status] ?> wf-stat-icon"></i>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-body d-flex align-items-center">
        <span class="fw-semibold">Recent sites</span>
        <a class="btn btn-sm btn-primary ms-auto" href="<?= e(admin_url('sites.php', ['action' => 'add'])) ?>"><i class="bi bi-plus-lg"></i> New site</a>
    </div>
    <?php if (!$recentSites): ?>
        <div class="card-body text-secondary">No sites yet.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead><tr><th>Site</th><th>Client</th><th>Status</th><th class="d-none d-md-table-cell">Created</th></tr></thead>
                <tbody>
                <?php foreach ($recentSites as $s): ?>
                    <tr>
                        <td>
                            <a href="<?= e(admin_url('sites.php', ['action' => 'edit', 'id' => $s['id']])) ?>"><?= e($s['name']) ?></a>
                            <div class="small text-secondary"><?= e($s['slug']) ?></div>
                        </td>
                        <td><a class="link-secondary" href="<?= e(admin_url('clients.php', ['action' => 'view', 'id' => $s['client_id']])) ?>"><?= e($s['client_name']) ?></a></td>
                        <td><?= status_badge($s['status']) ?></td>
                        <td class="d-none d-md-table-cell"><?= e(format_date($s['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php $backup = Backup::overview(); $latest = $backup['latest']; ?>
<div class="card shadow-sm mt-4" id="backup">
    <div class="card-header bg-body d-flex align-items-center gap-2">
        <span class="fw-semibold"><i class="bi bi-hdd-stack"></i> Backup</span>
        <form method="post" action="<?= e(admin_url('backup.php')) ?>" class="ms-auto" data-backup-form>
            <?= csrf_field() ?>
            <button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-cloud-arrow-up"></i> Backup now</button>
        </form>
    </div>
    <div class="card-body">
        <?php if ($latest): ?>
            <p class="mb-1"><strong>Last backup:</strong> <?= e(date('d M Y, H:i', $latest['time'])) ?>
                <span class="text-secondary">(<?= e(number_format($latest['bytes'] / 1048576, 1)) ?> MB · <?= e($latest['file']) ?>)</span></p>
        <?php else: ?>
            <p class="mb-1"><strong>Last backup:</strong> never</p>
        <?php endif; ?>
        <p class="small text-secondary mb-2"><?= (int) $backup['count'] ?> backup(s) in <code><?= e($backup['dir']) ?></code> · the newest <?= (int) $backup['keep'] ?> are kept ·
            database + uploads<?= Backup::encrypted() ? ' · AES-256 encrypted' : '' ?></p>
        <?php foreach ($backup['warnings'] as $warning): ?>
            <div class="alert alert-warning small py-2 mb-2"><i class="bi bi-exclamation-triangle"></i> <?= e($warning) ?></div>
        <?php endforeach; ?>
        <p class="small text-secondary mb-0">Nightly: Windows Task Scheduler runs <code>tools\backup.bat</code>. Restore steps: <code>tools/restore.md</code>.</p>
    </div>
</div>
<script>
// A backup takes a while: show that it is running and block a second click.
document.querySelector('[data-backup-form]').addEventListener('submit', function () {
    var btn = this.querySelector('button');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Backing up…';
});
</script>
<?php require __DIR__ . '/partials/footer.php'; ?>
