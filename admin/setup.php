<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';

// One-time setup: creates the first admin. Disabled as soon as any admin exists.
if ((int) DB::value('SELECT COUNT(*) FROM admins') > 0) {
    abort(404, 'Setup is already complete. Log in with your admin account.');
}

$data = ['name' => '', 'email' => ''];
$errors = [];

if (is_post()) {
    csrf_verify();
    $data = [
        'name'             => input('name'),
        'email'            => mb_strtolower(input('email')),
        'password'         => is_string($_POST['password'] ?? null) ? $_POST['password'] : '',
        'password_confirm' => is_string($_POST['password_confirm'] ?? null) ? $_POST['password_confirm'] : '',
    ];
    $errors = Validator::validate($data, [
        'name'             => 'required|max:100',
        'email'            => 'required|email|max:190',
        'password'         => 'required|min:8|max:64',
        'password_confirm' => 'required|same:password',
    ], ['password_confirm' => 'Password confirmation']);

    if (!$errors) {
        $created = DB::transaction(function () use ($data) {
            // Re-check inside the transaction so two tabs can't both create an admin.
            if ((int) DB::value('SELECT COUNT(*) FROM admins FOR UPDATE') > 0) {
                return false;
            }
            DB::insert('admins', [
                'name'          => $data['name'],
                'email'         => $data['email'],
                'password_hash' => password_hash($data['password'], PASSWORD_DEFAULT),
            ]);
            return true;
        });

        if (!$created) {
            abort(404, 'Setup is already complete. Log in with your admin account.');
        }
        flash('success', 'Admin account created. Setup is now disabled — please log in.');
        redirect(admin_url('login.php'));
    }
}

$pageTitle = 'First-time setup';
require __DIR__ . '/partials/guest_header.php';
?>
<div class="card shadow-sm">
    <div class="card-body p-4">
        <h1 class="h5">Create the first admin</h1>
        <p class="text-secondary small">This page works only once. After the account is created it switches itself off.</p>
        <form method="post" novalidate>
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label" for="name">Name</label>
                <input class="form-control<?= invalid($errors, 'name') ?>" id="name" name="name" value="<?= e($data['name']) ?>" required autofocus>
                <?= field_error($errors, 'name') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="email">Email</label>
                <input class="form-control<?= invalid($errors, 'email') ?>" type="email" id="email" name="email" value="<?= e($data['email']) ?>" autocomplete="username" required>
                <?= field_error($errors, 'email') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password">Password <span class="text-secondary small">(min 8 characters)</span></label>
                <input class="form-control<?= invalid($errors, 'password') ?>" type="password" id="password" name="password" autocomplete="new-password" required>
                <?= field_error($errors, 'password') ?>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password_confirm">Confirm password</label>
                <input class="form-control<?= invalid($errors, 'password_confirm') ?>" type="password" id="password_confirm" name="password_confirm" autocomplete="new-password" required>
                <?= field_error($errors, 'password_confirm') ?>
            </div>
            <button class="btn btn-primary w-100" type="submit">Create admin</button>
        </form>
    </div>
</div>
<?php require __DIR__ . '/partials/guest_footer.php'; ?>
