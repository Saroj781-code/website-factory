<?php
defined('WF_API') || exit;
/**
 * @var array    $token      id, type, name, region, parts, expiry
 * @var string   $rawToken   the signed link text
 * @var string   $formKey    proof for POSTs
 * @var array    $data       what was saved so far
 * @var array    $files      uploaded files
 * @var string[] $steps      parts of this link + "review"
 * @var string[] $templates  item types that have an Excel sheet
 * @var string   $self       "?t=…"
 * @var callable $field      (key, definition) => HTML
 * @var callable $fileList   (kind) => <li>…
 */
$count = fn (string $kind) => count(array_filter($files, fn ($f) => $f['kind'] === $kind));
$scriptTexts = Lang::forScript(['saved', 'saving', 'save_failed', 'uploading', 'remove', 'photos_count', 'confirm_submit', 'e.required', 'e.file_big', 'e.file_many', 'e.session', 'step_of']);
?>
<!doctype html>
<html lang="<?= h(Lang::current()) ?>" dir="<?= h(Lang::dir()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= h(t('title')) ?></title>
    <link rel="stylesheet" href="assets/form.css?v=<?= (int) filemtime(__DIR__ . '/assets/form.css') ?>">
</head>
<body>
<main class="wrap">
    <header class="top">
        <nav class="langs" aria-label="Language">
            <?php foreach (Lang::LANGS as $code => [$name]): ?>
                <a href="<?= h($self . '&lang=' . $code) ?>"<?= $code === Lang::current() ? ' class="on" aria-current="true"' : '' ?> lang="<?= h($code) ?>"><?= h($name) ?></a>
            <?php endforeach; ?>
        </nav>
        <h1><?= h($token['name'] !== '' ? t('hello', ['name' => $token['name']]) : t('title')) ?></h1>
        <p><?= h(t('intro')) ?></p>
        <p class="small"><?= h(t('valid_until', ['date' => date('j M Y', $token['expiry'])])) ?> <?= h(t('required_note')) ?></p>
    </header>

    <noscript><p class="card message">Please turn on JavaScript in your browser to fill in this form.</p></noscript>

    <div class="progress" aria-hidden="true"><div class="bar" data-bar></div></div>
    <p class="step-label" data-step-label></p>

    <form id="onboarding" novalidate
          data-token="<?= h($rawToken) ?>" data-key="<?= h($formKey) ?>" data-lang="<?= h(Lang::current()) ?>"
          data-texts="<?= h((string) json_encode($scriptTexts, JSON_UNESCAPED_UNICODE)) ?>">

        <?php foreach ($steps as $step): ?>
        <section class="card step" data-step="<?= h($step) ?>" hidden>
            <h2><?= h(t('p.' . $step)) ?></h2>

            <?php if (in_array($step, ['details', 'social', 'extra'], true)): ?>
                <?php if ($step === 'social'): ?><p><?= h(t('social_intro')) ?></p><?php endif; ?>
                <?php foreach (OnboardingFields::of($step, $token['type']) as $key => $def): ?>
                    <?= $field($key, $def) ?>
                <?php endforeach; ?>

            <?php elseif ($step === 'hours'): $hours = is_array($data['hours'] ?? null) ? $data['hours'] : []; ?>
                <p><?= h(t('hours_intro')) ?></p>
                <div class="hours" data-field="hours">
                    <?php foreach (OnboardingFields::DAYS as $n => $day): $row = $hours[$day] ?? []; ?>
                        <div class="day" data-day="<?= h($day) ?>">
                            <span class="day-name"><?= h(t('d.' . $day)) ?></span>
                            <label class="time"><span><?= h(t('hours_open')) ?></span><input type="time" name="hours[<?= h($day) ?>][open]" value="<?= h((string) ($row['open'] ?? '')) ?>"></label>
                            <label class="time"><span><?= h(t('hours_close')) ?></span><input type="time" name="hours[<?= h($day) ?>][close]" value="<?= h((string) ($row['close'] ?? '')) ?>"></label>
                            <label class="check"><input type="checkbox" name="hours[<?= h($day) ?>][closed]" value="1"<?= !empty($row['closed']) ? ' checked' : '' ?>> <?= h(t('hours_closed')) ?></label>
                        </div>
                        <?php if ($n === 0): ?><button type="button" class="link" data-copy-hours><?= h(t('hours_copy')) ?></button><?php endif; ?>
                    <?php endforeach; ?>
                    <p class="error" hidden></p>
                </div>
                <?= $field('hours_note', ['text', 200, false]) ?>

            <?php elseif ($step === 'logo'): ?>
                <p><?= h(t('logo_intro')) ?></p>
                <div class="uploader" data-uploader="logo" data-max="1">
                    <ul class="files" data-files><?= $fileList('logo') ?></ul>
                    <label class="btn secondary"><input type="file" accept="image/jpeg,image/png,image/webp" hidden> <?= h(t('choose_file')) ?></label>
                    <p class="hint"><?= h(t('file_limits')) ?></p>
                    <p class="error" hidden></p>
                </div>

            <?php elseif ($step === 'photos'): ?>
                <p><?= h(t('photos_intro')) ?></p>
                <p class="note"><?= h(t('photos_rights')) ?></p>
                <div class="uploader" data-uploader="photo" data-max="20">
                    <p class="count" data-count><?= h(t('photos_count', ['n' => $count('photo')])) ?></p>
                    <ul class="files" data-files><?= $fileList('photo') ?></ul>
                    <label class="btn secondary"><input type="file" accept="image/jpeg,image/png,image/webp" multiple hidden> <?= h(t('choose_photos')) ?></label>
                    <p class="hint"><?= h(t('file_limits')) ?></p>
                    <p class="error" hidden></p>
                </div>

            <?php elseif ($step === 'menu'): ?>
                <p><?= h(t('menu_intro')) ?></p>
                <?php if ($templates): ?>
                    <ul class="templates">
                        <?php foreach ($templates as $type): ?>
                            <li><a class="btn secondary" href="templates/<?= h($type) ?>-template.xlsx" download><?= h(t('menu_template')) ?>: <?= h(t('tpl.' . $type)) ?></a></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <div class="uploader" data-uploader="menu" data-max="3">
                    <ul class="files" data-files><?= $fileList('menu') ?></ul>
                    <label class="btn secondary"><input type="file" accept=".xlsx,.csv,.pdf,image/jpeg,image/png,image/webp" hidden> <?= h(t('choose_file')) ?></label>
                    <p class="hint"><?= h(t('menu_limits')) ?></p>
                    <p class="error" hidden></p>
                </div>

            <?php else: /* review */ ?>
                <p><?= h(t('review_intro')) ?></p>
                <div class="missing" data-missing hidden><strong><?= h(t('review_missing')) ?></strong> <span data-missing-list></span></div>
                <p class="small" data-file-summary data-template="<?= h(t('review_files')) ?>"></p>
                <p class="error" data-submit-error hidden></p>
            <?php endif; ?>

            <div class="actions">
                <?php if ($step !== $steps[0]): ?><button type="button" class="btn ghost" data-back><?= h(t('back')) ?></button><?php endif; ?>
                <?php if ($step === 'review'): ?>
                    <button type="button" class="btn primary" data-submit><?= h(t('submit')) ?></button>
                <?php else: ?>
                    <button type="button" class="btn primary" data-next><?= h(t('next')) ?></button>
                <?php endif; ?>
            </div>
        </section>
        <?php endforeach; ?>
    </form>

    <p class="status" data-status role="status" aria-live="polite"></p>
</main>
<script src="assets/form.js?v=<?= (int) filemtime(__DIR__ . '/assets/form.js') ?>"></script>
</body>
</html>
