<?php
$allowedTypes = ['success', 'danger', 'warning', 'info'];
foreach (take_flashes() as $flash):
    $flashType = in_array($flash['type'], $allowedTypes, true) ? $flash['type'] : 'info';
?>
    <div class="alert alert-<?= $flashType ?> alert-dismissible fade show" role="alert">
        <?= e($flash['message']) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endforeach; ?>
