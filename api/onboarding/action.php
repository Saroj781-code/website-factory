<?php
declare(strict_types=1);
const WF_API = true;
require __DIR__ . '/../lib/bootstrap.php';

// JSON endpoint of the onboarding form. POST only, every request carries:
//   t     the signed link     k  the form key the page was served with     lang
//   do    save | upload | remove | submit
// Nothing is accepted for a wrong / expired link or after the form was sent.

Lang::set(is_string($_POST['lang'] ?? null) ? $_POST['lang'] : 'en');
$fail = fn (string $key, int $status = 422, array $more = []) => json_out(['ok' => false, 'error' => t($key)] + $more, $status);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $fail('e.session', 405);
}
$ip = client_ip();
if (RateLimit::blocked('badtoken', $ip)) {
    $fail('e.limit', 429);
}
// A request body larger than post_max_size arrives empty.
if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $fail('e.file_big', 413);
}
[$token, $problem] = OnboardingToken::read(is_string($_POST['t'] ?? null) ? $_POST['t'] : '', (string) config('secret'));
if ($token === null) {
    RateLimit::hit('badtoken', $ip);
    $fail($problem === 'expired' ? 'expired_text' : 'bad_text', $problem === 'expired' ? 410 : 404);
}
if (!same_origin() || !OnboardingToken::formKeyValid(is_string($_POST['k'] ?? null) ? $_POST['k'] : '', $token['id'], (string) config('secret'))) {
    $fail('e.session', 403);
}

$tokenId = $token['id'];
$do = is_string($_POST['do'] ?? null) ? $_POST['do'] : '';
$isFile = in_array($do, ['upload', 'remove'], true);
if (!RateLimit::hit($isFile ? 'upload' : 'save', $ip) || ($do === 'upload' && !RateLimit::hit('token-upload', $tokenId))) {
    $fail('e.limit', 429);
}

$submission = Submission::open($tokenId);
if ($submission['status'] !== 'draft') {
    $fail('e.locked', 409, ['locked' => true]);
}
$files = $submission['files'];
$errorTexts = fn (array $errors) => array_map(fn ($key) => t($key), $errors);
$has = fn (string $kind) => count(array_filter($files, fn ($f) => $f['kind'] === $kind));

switch ($do) {
    case 'save':
        [$data, $errors] = OnboardingFields::clean($_POST, $token, false);
        if (!Submission::saveData($tokenId, $data)) {
            $fail('e.locked', 409, ['locked' => true]);
        }
        json_out(['ok' => true, 'errors' => $errorTexts($errors)]);

    case 'upload':
        $kind = is_string($_POST['kind'] ?? null) ? $_POST['kind'] : '';
        if (!isset(OnboardingUploads::PART[$kind]) || !in_array(OnboardingUploads::PART[$kind], $token['parts'], true)) {
            $fail('e.file_kind');
        }
        [$file, $problem] = OnboardingUploads::accept($tokenId, $kind, is_array($_FILES['file'] ?? null) ? $_FILES['file'] : [], $files);
        if ($file === null) {
            $fail($problem);
        }
        $replaced = [];
        if ($kind === 'logo') { // one logo: the new one replaces the old
            foreach ($files as $n => $old) {
                if ($old['kind'] === 'logo') {
                    OnboardingUploads::delete($tokenId, $old);
                    $replaced[] = $old['id'];
                    unset($files[$n]);
                }
            }
        }
        $files[] = $file;
        if (!Submission::saveFiles($tokenId, $files)) {
            OnboardingUploads::delete($tokenId, $file);
            $fail('e.locked', 409, ['locked' => true]);
        }
        json_out(['ok' => true, 'file' => ['id' => $file['id'], 'name' => $file['name'], 'kb' => (int) round($file['size'] / 1024)], 'replaced' => $replaced]);

    case 'remove':
        $id = is_string($_POST['id'] ?? null) ? $_POST['id'] : '';
        foreach ($files as $n => $old) {
            if (hash_equals((string) $old['id'], $id)) {
                OnboardingUploads::delete($tokenId, $old);
                unset($files[$n]);
            }
        }
        if (!Submission::saveFiles($tokenId, $files)) {
            $fail('e.locked', 409, ['locked' => true]);
        }
        json_out(['ok' => true]);

    case 'submit':
        [$data, $errors] = OnboardingFields::clean($_POST, $token, true);
        Submission::saveData($tokenId, $data); // keep what was typed even when something is missing
        if ($errors) {
            json_out(['ok' => false, 'error' => t('review_missing'), 'errors' => $errorTexts($errors)], 422);
        }
        if (!Submission::submit($tokenId)) {
            $fail('e.locked', 409, ['locked' => true]);
        }
        json_out(['ok' => true, 'title' => t('done_title'), 'text' => t('done_text')]);

    default:
        $fail('e.session', 400);
}
