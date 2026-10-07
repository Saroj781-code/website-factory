<?php
declare(strict_types=1);
const WF_API = true;
require __DIR__ . '/../lib/bootstrap.php';

// The onboarding form a client opens from the link we send:  …/onboarding/?t=<signed token>
// Saving, uploads and the final "send" go to action.php (JSON).

$wanted = (string) ($_GET['lang'] ?? '');
if ($wanted === '') {
    $wanted = str_starts_with(strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')), 'hi') ? 'hi' : 'en';
}
Lang::set($wanted);

$rawToken = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
$ip = client_ip();

/** A small page with one message (wrong link, expired, sent, too many tries). */
$message = function (int $status, string $title, string $text): never {
    http_response_code($status);
    $titleText = t($title);
    $bodyText = t($text);
    require __DIR__ . '/view-message.php';
    exit;
};

if (RateLimit::blocked('badtoken', $ip) || !RateLimit::hit('view', $ip)) {
    $message(429, 'busy_title', 'busy_text');
}
[$token, $problem] = OnboardingToken::read($rawToken, (string) config('secret'));
if ($token === null) {
    RateLimit::hit('badtoken', $ip);
    $problem === 'expired' ? $message(410, 'expired_title', 'expired_text') : $message(404, 'bad_title', 'bad_text');
}

$submission = Submission::open($token['id']);
if ($submission['status'] !== 'draft') {
    $message(200, 'done_title', 'done_text');
}

$data = $submission['data'];
if (($data['name'] ?? '') === '') {
    $data['name'] = $token['name']; // the name we know it by — the client corrects it if needed
}
$files = $submission['files'];
$steps = array_merge($token['parts'], ['review']);
$formKey = OnboardingToken::formKey($token['id'], (string) config('secret'));
$self = '?t=' . rawurlencode($rawToken);
$templates = array_values(array_filter(
    OnboardingFields::TEMPLATES[$token['type']] ?? ['service'],
    fn ($type) => is_file(__DIR__ . '/templates/' . $type . '-template.xlsx')
));

/** One text field of the form. */
$field = function (string $key, array $def) use ($data): string {
    [$type, $max, $required] = $def;
    $value = (string) ($data[$key] ?? '');
    $id = 'f-' . $key;
    $label = '<label for="' . $id . '">' . h(t('f.' . $key)) . ($required ? ' <span class="req">*</span>' : '') . '</label>';
    $hint = Lang::t('h.' . $key) !== 'h.' . $key ? '<p class="hint">' . h(t('h.' . $key)) . '</p>' : '';
    $common = ' id="' . $id . '" name="' . h($key) . '" maxlength="' . $max . '"' . ($required ? ' required' : '');
    if ($type === 'textarea') {
        $input = '<textarea' . $common . ' rows="4">' . h($value) . '</textarea>';
    } elseif (str_starts_with($type, 'select:')) {
        $input = '<select' . $common . '><option value="">' . h(t('o.')) . '</option>';
        foreach (explode('|', substr($type, 7)) as $option) {
            $input .= '<option value="' . h($option) . '"' . ($option === $value ? ' selected' : '') . '>' . h(t('o.' . $option)) . '</option>';
        }
        $input .= '</select>';
    } else {
        $attrs = ['tel' => ' type="tel" inputmode="tel" autocomplete="tel"', 'email' => ' type="email" inputmode="email" autocomplete="email"',
                  'url' => ' type="text" inputmode="url" autocapitalize="none" spellcheck="false"'][$type] ?? ' type="text"';
        $input = '<input' . $attrs . $common . ' value="' . h($value) . '">';
    }
    return '<div class="field" data-field="' . h($key) . '">' . $label . $input . $hint . '<p class="error" hidden></p></div>';
};

/** The files of one kind, as list items. */
$fileList = function (string $kind) use ($files): string {
    $html = '';
    foreach ($files as $f) {
        if ($f['kind'] === $kind) {
            $html .= '<li data-file="' . h($f['id']) . '"><span class="file-name">' . h($f['name']) . '</span> <span class="file-size">' . round($f['size'] / 1024) . ' KB</span>'
                . ' <button type="button" class="link" data-remove="' . h($f['id']) . '">' . h(t('remove')) . '</button></li>';
        }
    }
    return $html;
};

require __DIR__ . '/view-form.php';
