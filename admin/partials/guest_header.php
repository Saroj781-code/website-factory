<?php
/** Minimal layout for login / setup. @var string $pageTitle */
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> · Website Factory</title>
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/font/bootstrap-icons.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(asset('admin/admin.css')) ?>">
</head>
<body class="wf-guest d-flex align-items-center min-vh-100 py-4">
<main class="container" style="max-width: 420px">
    <div class="text-center mb-4">
        <i class="bi bi-boxes fs-1 text-primary"></i>
        <div class="h4 mt-2 mb-0">Website Factory</div>
    </div>
    <?php require __DIR__ . '/flash.php'; ?>
