<?php
/**
 * A message for one prospect: language + kind → text (editable) → Open in WhatsApp / Copy.
 * Used on the prospect's page and in the send queue. Sending goes through admin/prospect-send.php,
 * which checks "Do not contact", the demo and the daily limit again on the server.
 * @var array   $p              prospects row
 * @var array   $pitchSettings  Pitch::settings()
 * @var ?string $pitchGroup     'pitch' (default: short / detailed / offer) | 'followup' (day 3 / day 7) | 'welcome'
 */
$pitchGroup = $pitchGroup ?? 'pitch';
$pitchStyles = ['pitch' => Pitch::stylesFor($p), 'followup' => Pitch::FOLLOWUPS, 'welcome' => Pitch::WELCOME][$pitchGroup] ?? Pitch::STYLES;
$pitchFormal = $pitchGroup !== 'welcome' ? Pitch::formalSet($p) : null;
$pitchStyle = $pitchGroup === 'followup' ? ProspectFollowups::kindFor($p) : array_key_first($pitchStyles);
$pitchBlock = Pitch::blocker($p, $pitchStyle);
$pitchLang = Pitch::languageFor($p, $pitchSettings); // English for the Gulf countries
$pitchText = $pitchBlock === '' ? Pitch::render($p, $pitchLang, $pitchStyle, $pitchSettings) : '';
$pitchCanWhatsapp = $pitchBlock === '' && Pitch::whatsappUrl($p, 'x') !== '';
$boxId = 'pitch-' . $pitchGroup . '-' . (int) $p['id'];
?>
<?php if ($pitchBlock !== ''): ?>
    <p class="small text-secondary mb-0"><i class="bi bi-slash-circle"></i> <?= e($pitchBlock) ?></p>
<?php else: ?>
<form method="post" action="<?= e(admin_url('prospect-send.php')) ?>" target="_blank" rel="noopener" data-pitch data-render-url="<?= e(admin_url('prospect-send.php', ['action' => 'render', 'id' => $p['id']])) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="open">
    <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
    <div class="d-flex flex-wrap gap-2 mb-2">
        <select class="form-select form-select-sm w-auto" name="lang" aria-label="Language" data-pitch-lang><?= select_options(Pitch::LANGUAGES, $pitchLang) ?></select>
        <select class="form-select form-select-sm w-auto" name="style" aria-label="Kind of message" data-pitch-style><?= select_options($pitchStyles, $pitchStyle) ?></select>
        <span class="small text-secondary align-self-center" data-pitch-count></span>
    </div>
    <textarea class="form-control small mb-2" name="text" rows="<?= $pitchGroup === 'pitch' ? 9 : 7 ?>" maxlength="<?= Pitch::MAX_LENGTH ?>" aria-label="Message" id="<?= e($boxId) ?>" data-pitch-text><?= e($pitchText) ?></textarea>
    <div class="d-flex flex-wrap align-items-center gap-2">
        <?php if ($pitchCanWhatsapp): ?>
            <button class="btn btn-sm btn-success" type="submit"><i class="bi bi-whatsapp"></i> Open in WhatsApp</button>
        <?php else: ?>
            <span class="small text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> No number WhatsApp can use (landline?) — copy the message instead.</span>
        <?php endif; ?>
        <button class="btn btn-sm btn-outline-secondary" type="button" data-pitch-copy><i class="bi bi-clipboard"></i> Copy</button>
        <?php if ($pitchGroup === 'pitch'): ?>
            <span class="small text-secondary"><?= (int) $p['sent_count'] ? 'Sent ' . (int) $p['sent_count'] . '× · first on ' . e(format_date($p['sent_at'], 'd M, H:i')) : 'Not sent yet' ?></span>
        <?php endif; ?>
    </div>
    <?php if ($pitchFormal): ?><div class="form-text"><i class="bi bi-<?= $pitchFormal === 'hospital' ? 'hospital' : 'mortarboard' ?>"></i> <?= e(Pitch::FORMAL_SETS[$pitchFormal]) ?>: their own templates are used (English and Odia; Hindi shows the English text; no “offer”).</div><?php endif; ?>
    <div class="form-text"><?= $pitchGroup === 'pitch'
        ? 'You send it yourself in WhatsApp. Opening or copying marks the prospect as “Sent” and writes the message into its timeline.'
        : ($pitchGroup === 'followup'
            ? 'A follow-up is not a new contact for the daily limit. Opening or copying counts it and clears the follow-up date.' . (ProspectDemo::expired($p) ? ' The demo has expired: sending keeps it ' . ProspectFollowups::EXTEND_DAYS . ' more days.' : '')
            : 'The onboarding form: the client’s own details, timings, logo and photos.') ?></div>
</form>
<?php endif; ?>
<?php unset($pitchGroup); ?>
