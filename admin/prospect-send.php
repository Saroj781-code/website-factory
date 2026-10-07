<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

// Sending pitches — always by hand, in WhatsApp.
// GET:  the send queue: ?tab=new (demo made, not messaged yet) | followups (Day 3 / Day 7 / a date set by hand)
//       | decide (demo expired, no reply: mark Lost, one more follow-up, or keep the demo 15 more days)
//       ?action=render&id=&lang=&style=   the message for a prospect (JSON, for the language / style pickers)
// POST: lost (id) | extend (id) — the Decide list
//       open  (id, lang, style, text[, over_limit=1]) → marks "Sent", then goes to wa.me with the text
//       copied (id, lang, style, text[, over_limit=1]) → marks "Sent" (JSON; the browser copies the text)
// "Do not contact", a missing / expired demo and the daily limit are checked here, on the server.

$self = admin_url('prospect-send.php');
if (!ProspectRepository::ready() || !ProspectDemo::ready()) {
    flash('danger', 'Run database/migrations/012_prospect_demo.sql in phpMyAdmin first.');
    redirect(admin_url('prospects.php'));
}
$pitchSettings = Pitch::settings();
$limit = (int) $pitchSettings['daily_limit'];

if (!is_post() && query('action') === 'render') {
    $p = ProspectRepository::find(query_int('id')) ?? json_response(['ok' => false, 'error' => 'Prospect not found.'], 404);
    $kind = isset(Pitch::kinds()[query('style')]) ? query('style') : 'short';
    if (($why = Pitch::blocker($p, $kind)) !== '') {
        json_response(['ok' => false, 'error' => $why], 422);
    }
    json_response(['ok' => true, 'text' => Pitch::render($p, query('lang'), $kind, $pitchSettings)]);
}

if (is_post()) {
    csrf_verify();
    $action = input('action');
    if (in_array($action, ['lost', 'extend'], true)) { // decisions about an expired demo
        $p = ProspectRepository::find(input_int('id')) ?? abort(404, 'Prospect not found.');
        if ($action === 'lost') {
            ProspectRepository::setStage($p, 'lost');
            flash('success', "“{$p['name']}” marked as Lost. Its demo is in the list of folders to remove from the server (Demos).");
        } elseif ($p['site_id'] !== null && !in_array($p['stage'], ['won', 'lost', 'dnc'], true)) {
            $until = ProspectFollowups::extend($p);
            flash('success', "Demo of “{$p['name']}” kept until " . format_date($until) . '. Its folder must still be on the server — export it again if you removed it.');
        }
        redirect($self . '?tab=decide');
    }
    $json = $action === 'copied';
    $fail = function (string $message, int $status = 422) use ($json): never {
        $json ? json_response(['ok' => false, 'error' => $message], $status) : abort($status, $message);
    };
    in_array($action, ['open', 'copied'], true) || $fail('Unknown action.', 400);
    $p = ProspectRepository::find(input_int('id')) ?? $fail('Prospect not found.', 404);
    $style = isset(Pitch::kinds()[input('style')]) ? input('style') : 'short';
    if (($why = Pitch::blocker($p, $style)) !== '') {
        $fail($why);
    }
    $text = trim(mb_substr(str_replace("\r\n", "\n", (string) ($_POST['text'] ?? '')), 0, Pitch::MAX_LENGTH));
    if ($text === '') {
        $fail('The message is empty.');
    }
    $lang = isset(Pitch::LANGUAGES[input('lang')]) ? input('lang') : Pitch::languageFor($p, $pitchSettings);
    $url = $action === 'open' ? Pitch::whatsappUrl($p, $text) : '';
    if ($action === 'open' && $url === '') {
        $fail('This business has no number WhatsApp can use — copy the message instead.');
    }

    // WhatsApp can block a number that messages many new people in a day.
    $today = Pitch::sentToday();
    if (isset(Pitch::STYLES[$style]) && $p['sent_at'] === null && $today >= $limit && input('over_limit') !== '1') { // follow-ups and welcomes are not new contacts
        if ($json) {
            json_response(['ok' => false, 'limit' => true, 'error' => "You already messaged {$today} new businesses today (limit {$limit}). WhatsApp can block a number for that."], 409);
        }
        $pageTitle = 'Daily limit reached';
        $activeNav = 'prospects';
        require __DIR__ . '/partials/header.php';
        ?>
        <div class="card shadow-sm border-warning" style="max-width: 640px">
            <div class="card-body">
                <h2 class="h5"><i class="bi bi-exclamation-triangle text-warning"></i> <?= (int) $today ?> new businesses messaged today</h2>
                <p>Your limit is <?= (int) $limit ?> a day. WhatsApp can restrict or ban a number that sends the same kind of message to many people who do not know it. It is safer to continue tomorrow.</p>
                <form method="post" action="<?= e($self) ?>">
                    <?= csrf_field() ?>
                    <?php foreach (['action' => 'open', 'id' => (string) $p['id'], 'lang' => $lang, 'style' => $style, 'text' => $text, 'over_limit' => '1'] as $k => $v): ?>
                        <input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>">
                    <?php endforeach; ?>
                    <button class="btn btn-outline-danger" type="submit">Send to “<?= e($p['name']) ?>” anyway</button>
                    <button class="btn btn-secondary" type="button" onclick="window.close()">Not today</button>
                </form>
            </div>
        </div>
        <?php
        require __DIR__ . '/partials/footer.php';
        exit;
    }

    $first = Pitch::markSent($p, $text, $lang, $style, $action === 'open' ? 'whatsapp' : 'copy');
    if ($json) {
        json_response(['ok' => true, 'today' => Pitch::sentToday(), 'limit' => $limit, 'first' => $first]);
    }
    header('Location: ' . $url, true, 303); // wa.me — the person presses Send there
    exit;
}

$tab = in_array(query('tab'), ['followups', 'decide'], true) ? query('tab') : 'new';
$followups = ProspectFollowups::due();
$decide = ProspectFollowups::decide();
$queue = DB::all(
    "SELECT * FROM prospects WHERE site_id IS NOT NULL AND stage = 'demo_ready' AND (demo_expires_at IS NULL OR demo_expires_at > NOW())
      ORDER BY score DESC, id LIMIT 40"
);
$waiting = (int) DB::value("SELECT COUNT(*) FROM prospects WHERE site_id IS NOT NULL AND stage = 'demo_ready' AND (demo_expires_at IS NULL OR demo_expires_at > NOW())");
$today = Pitch::sentToday();
$missing = array_filter(['your name' => $pitchSettings['my_name'] === ''], fn ($v) => $v);

$pageTitle = 'Send queue';
$activeNav = 'prospects';
require __DIR__ . '/partials/header.php';
?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-3">
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('prospects.php')) ?>"><i class="bi bi-arrow-left"></i> Prospects</a>
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('prospect-demos.php')) ?>"><i class="bi bi-window-stack"></i> Demos</a>
    <a class="btn btn-sm btn-outline-secondary" href="<?= e(admin_url('settings.php')) ?>#pitch"><i class="bi bi-chat-left-text"></i> Templates</a>
    <span class="ms-auto badge fs-6 text-bg-<?= $today >= $limit ? 'danger' : ($today >= $limit * 0.8 ? 'warning' : 'success') ?>" data-sent-today>New contacts today: <?= (int) $today ?> / <?= (int) $limit ?></span>
</div>
<?php if ($today >= $limit): ?>
    <div class="alert alert-warning py-2"><i class="bi bi-exclamation-triangle"></i> You reached today’s limit of new contacts. WhatsApp can block a number that messages many unknown people in a day — continue tomorrow.</div>
<?php endif; ?>
<?php if ($missing): ?>
    <div class="alert alert-info py-2 small">Your name is not set yet, so <code>{my_name}</code> is empty in the messages — <a href="<?= e(admin_url('settings.php')) ?>#pitch">set it in Settings</a>.</div>
<?php endif; ?>

<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link<?= $tab === 'new' ? ' active' : '' ?>" href="<?= e($self) ?>">New <span class="badge text-bg-light border"><?= (int) $waiting ?></span></a></li>
    <li class="nav-item"><a class="nav-link<?= $tab === 'followups' ? ' active' : '' ?>" href="<?= e($self . '?tab=followups') ?>">Follow-ups <span class="badge text-bg-<?= $followups ? 'warning' : 'light border' ?>"><?= count($followups) ?></span></a></li>
    <li class="nav-item"><a class="nav-link<?= $tab === 'decide' ? ' active' : '' ?>" href="<?= e($self . '?tab=decide') ?>">Decide <span class="badge text-bg-<?= $decide ? 'danger' : 'light border' ?>"><?= count($decide) ?></span></a></li>
</ul>

<?php if ($tab === 'followups'): ?>
    <?php if (!$followups): ?>
        <div class="card shadow-sm"><div class="card-body text-secondary">No follow-ups today. A prospect appears here <?= ProspectFollowups::DAYS[1] ?> and <?= ProspectFollowups::DAYS[2] ?> days after its pitch while it is “Sent” or “Viewed”, and on a follow-up date you set on its page.</div></div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($followups as $p): ?>
                <div class="col-xl-6">
                    <div class="card shadow-sm h-100">
                        <div class="card-header bg-body">
                            <div class="d-flex align-items-center gap-2">
                                <a class="fw-semibold text-truncate" href="<?= e(admin_url('prospect.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a>
                                <span class="badge text-bg-<?= ProspectRepository::STAGE_COLORS[$p['stage']] ?> ms-auto"><?= e(ProspectRepository::STAGES[$p['stage']]) ?></span>
                            </div>
                            <div class="small text-secondary"><?= e($p['due_text']) ?> · <?= (int) $p['view_count'] ? 'opened the demo ' . (int) $p['view_count'] . '×, last ' . e(format_date($p['last_viewed_at'], 'd M')) : 'has not opened the demo' ?></div>
                        </div>
                        <div class="card-body"><?php $pitchGroup = 'followup'; require __DIR__ . '/partials/pitch_box.php'; ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

<?php elseif ($tab === 'decide'): ?>
    <?php if (!$decide): ?>
        <div class="card shadow-sm"><div class="card-body text-secondary">Nothing to decide. A prospect comes here when its demo’s time is over and it has not replied — nothing is marked Lost by itself.</div></div>
    <?php else: ?>
        <p class="small text-secondary">The demo’s time is over and there was no reply. Decide for each one:</p>
        <div class="row g-3">
            <?php foreach ($decide as $p): ?>
                <div class="col-xl-6">
                    <div class="card shadow-sm h-100 border-warning">
                        <div class="card-header bg-body">
                            <div class="d-flex align-items-center gap-2">
                                <a class="fw-semibold text-truncate" href="<?= e(admin_url('prospect.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a>
                                <span class="badge text-bg-<?= ProspectRepository::STAGE_COLORS[$p['stage']] ?> ms-auto"><?= e(ProspectRepository::STAGES[$p['stage']]) ?></span>
                            </div>
                            <div class="small text-secondary">Demo expired <?= e(format_date($p['demo_expires_at'])) ?> · <?= $p['sent_at'] ? 'pitched ' . e(format_date($p['sent_at'], 'd M')) . ', ' . (int) $p['followups_sent'] . ' follow-up(s)' : 'never pitched' ?> · <?= (int) $p['view_count'] ? 'opened the demo ' . (int) $p['view_count'] . '×' : 'did not open the demo' ?></div>
                        </div>
                        <div class="card-body">
                            <div class="d-flex flex-wrap gap-2 mb-3">
                                <form method="post" action="<?= e($self) ?>" data-confirm="Mark “<?= e($p['name']) ?>” as Lost?" data-confirm-button="Mark Lost"><?= csrf_field() ?><input type="hidden" name="action" value="lost"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn btn-sm btn-outline-dark" type="submit"><i class="bi bi-x-circle"></i> Mark Lost</button></form>
                                <form method="post" action="<?= e($self) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="extend"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><button class="btn btn-sm btn-outline-primary" type="submit"><i class="bi bi-calendar-plus"></i> Keep the demo <?= ProspectFollowups::EXTEND_DAYS ?> more days</button></form>
                            </div>
                            <?php if ($p['sent_at']): ?>
                                <div class="small fw-semibold mb-1">Or one more follow-up:</div>
                                <?php $pitchGroup = 'followup'; require __DIR__ . '/partials/pitch_box.php'; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

<?php elseif (!$queue): ?>
    <div class="card shadow-sm"><div class="card-body text-secondary">Nobody is waiting. Make demos first (Prospects → tick → “Create demos”); prospects in the stage “Demo ready” appear here.</div></div>
<?php else: ?>
    <p class="small text-secondary"><?= (int) $waiting ?> waiting (best score first<?= $waiting > count($queue) ? ', the first ' . count($queue) . ' shown' : '' ?>). Check the message, open WhatsApp, press Send there — the prospect then leaves this list.</p>
    <div class="row g-3">
        <?php foreach ($queue as $p): ?>
            <div class="col-xl-6">
                <div class="card shadow-sm h-100">
                    <div class="card-header bg-body d-flex align-items-center gap-2">
                        <a class="fw-semibold text-truncate" href="<?= e(admin_url('prospect.php', ['id' => $p['id']])) ?>"><?= e($p['name']) ?></a>
                        <span class="small text-secondary text-truncate"><?= e(trim(($p['category'] ?? '') . ' · ' . ($p['city'] ?? ''), ' ·')) ?></span>
                        <span class="badge text-bg-<?= ProspectRules::LABEL_COLORS[$p['score_label']] ?> border ms-auto"><?= (int) $p['score'] ?></span>
                    </div>
                    <div class="card-body"><?php require __DIR__ . '/partials/pitch_box.php'; ?></div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<script src="<?= e(asset('admin/pitch.js')) ?>"></script>
<?php require __DIR__ . '/partials/footer.php'; ?>
