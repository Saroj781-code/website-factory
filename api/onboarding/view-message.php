<?php
defined('WF_API') || exit;
/** @var string $titleText @var string $bodyText */
?>
<!doctype html>
<html lang="<?= h(Lang::current()) ?>" dir="<?= h(Lang::dir()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= h($titleText) ?></title>
    <link rel="stylesheet" href="assets/form.css">
</head>
<body>
<main class="wrap">
    <section class="card message">
        <h1><?= h($titleText) ?></h1>
        <p><?= h($bodyText) ?></p>
    </section>
</main>
</body>
</html>
