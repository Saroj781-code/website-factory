<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

if ((int) DB::value('SELECT COUNT(*) FROM admins') === 0) {
    redirect(admin_url('setup.php'));
}
if (current_admin()) {
    redirect(admin_url());
}

$error = null;
$email = '';

if (is_post()) {
    csrf_verify();
    $email = input('email');
    $password = $_POST['password'] ?? '';

    if ($email === '' || !is_string($password) || $password === '') {
        $error = 'Enter your email and password.';
    } else {
        $error = attempt_login($email, $password);
        if ($error === null) {
            $intended = (string) ($_SESSION['intended'] ?? '');
            unset($_SESSION['intended']);
            redirect(safe_return($intended, admin_url()));
        }
    }
}

$pageTitle = 'Log in';
require __DIR__ . '/partials/guest_header.php';
?>
<div class="card shadow-sm">
    <div class="card-body p-4">
        <h1 class="h5 mb-3">Log in</h1>
        <?php if ($error): ?>
            <div class="alert alert-danger py-2" role="alert"><?= e($error) ?></div>
        <?php endif; ?>
        <form method="post" novalidate>
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="email">Email</label>
                <input class="form-control" type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="username" required autofocus>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Password</label>
                <input class="form-control" type="password" id="password" name="password" autocomplete="current-password" required>
            </div>
            <button class="btn btn-primary w-100" type="submit"><i class="bi bi-box-arrow-in-right"></i> Log in</button>
        </form>
    </div>
</div>
<?php require __DIR__ . '/partials/guest_footer.php'; ?>
