<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

$modules = ['leads' => 'Leads', 'payments' => 'Payments', 'renewals' => 'Renewals', 'settings' => 'Settings'];
$key = query('m');
$activeNav = isset($modules[$key]) ? $key : '';
$pageTitle = $modules[$key] ?? 'Coming soon';

require __DIR__ . '/partials/header.php';
?>
<div class="card shadow-sm">
    <div class="card-body text-center py-5">
        <i class="bi bi-cone-striped display-5 text-warning"></i>
        <h2 class="h4 mt-3"><?= e($pageTitle) ?> — coming soon</h2>
        <p class="text-secondary mb-4">This module will be added in a later phase.</p>
        <a class="btn btn-primary" href="<?= e(admin_url()) ?>">Back to dashboard</a>
    </div>
</div>
<?php require __DIR__ . '/partials/footer.php'; ?>
