<?php
declare(strict_types=1);
defined('WF_API') || exit;

/**
 * Files a client uploads through an onboarding link: logo, photos, price list.
 * The real content decides the type (never the file name); files get random names in
 * uploads/<token id>/, a folder the web server refuses to serve and where PHP is off.
 * They are not re-encoded here — the admin panel does that when the files are applied.
 */
final class OnboardingUploads
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    /** kind => [max files, allowed real types] */
    public const KINDS = [
        'logo'  => [1, ['jpg', 'png', 'webp']],
        'photo' => [20, ['jpg', 'png', 'webp']],
        'menu'  => [3, ['pdf', 'csv', 'xlsx', 'jpg', 'png', 'webp']],
    ];
    /** The form part each kind belongs to. */
    public const PART = ['logo' => 'logo', 'photo' => 'photos', 'menu' => 'menu'];

    /**
     * @param array $upload one entry of $_FILES
     * @param array $files  the submission's current files
     * @return array{0: ?array, 1: string} [file record, lang key of the problem]
     */
    public static function accept(string $tokenId, string $kind, array $upload, array $files): array
    {
        if (!isset(self::KINDS[$kind])) {
            return [null, 'e.file_kind'];
        }
        [$max, $allowed] = self::KINDS[$kind];
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return [null, 'e.file_big'];
        }
        $tmp = (string) ($upload['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            return [null, 'e.file_failed'];
        }
        $size = (int) filesize($tmp);
        if ($size <= 0 || $size > self::MAX_BYTES) {
            return [null, 'e.file_big'];
        }
        if ($kind !== 'logo' && count(array_filter($files, fn ($f) => $f['kind'] === $kind)) >= $max) {
            return [null, 'e.file_many'];
        }
        $type = self::realType($tmp, (string) ($upload['name'] ?? ''));
        if ($type === '' || !in_array($type, $allowed, true)) {
            return [null, 'e.file_type'];
        }

        $dir = API_ROOT . '/uploads/' . $tokenId; // token id is 32 hex characters, checked by the token reader
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            return [null, 'e.file_failed'];
        }
        $id = bin2hex(random_bytes(12));
        $stored = $id . '.' . $type;
        if (!move_uploaded_file($tmp, $dir . '/' . $stored)) {
            return [null, 'e.file_failed'];
        }
        @chmod($dir . '/' . $stored, 0640);
        return [[
            'id' => $id, 'kind' => $kind, 'name' => self::displayName((string) ($upload['name'] ?? ''), $type), 'stored' => $stored,
            'size' => $size, 'mime' => self::MIME[$type], 'sha256' => hash_file('sha256', $dir . '/' . $stored),
        ], ''];
    }

    public static function delete(string $tokenId, array $file): void
    {
        $path = API_ROOT . '/uploads/' . $tokenId . '/' . basename((string) $file['stored']);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private const MIME = [
        'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf', 'csv' => 'text/csv',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** jpg | png | webp | pdf | csv | xlsx, from the bytes of the file; '' for anything else. */
    private static function realType(string $path, string $originalName): string
    {
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
        $head = (string) file_get_contents($path, false, null, 0, 2048);
        if (stripos($head, '<?php') !== false || stripos($head, '<script') !== false) {
            return ''; // code, whatever it calls itself
        }
        $image = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? '';
        if ($image !== '') {
            $info = @getimagesize($path);
            $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
            return $info && ($types[$info[2]] ?? '') === $image && $info[0] >= 16 && $info[1] >= 16 && $info[0] <= 12000 && $info[1] <= 12000 ? $image : '';
        }
        if ($mime === 'application/pdf') {
            return str_starts_with($head, '%PDF-') ? 'pdf' : '';
        }
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'xlsx' && in_array($mime, ['application/zip', 'application/octet-stream', self::MIME['xlsx']], true) && str_starts_with($head, "PK\x03\x04") && class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($path) === true) {
                $ok = $zip->locateName('[Content_Types].xml') !== false && $zip->locateName('xl/workbook.xml') !== false;
                $zip->close();
                return $ok ? 'xlsx' : '';
            }
            return '';
        }
        if ($ext === 'csv' && in_array($mime, ['text/plain', 'text/csv', 'application/csv'], true) && !str_contains($head, "\0")) {
            return 'csv';
        }
        return '';
    }

    /** The client's file name, for the admin to recognise it: letters, digits, space, dash — and our own extension. */
    private static function displayName(string $name, string $type): string
    {
        $base = (string) preg_replace('/[^\p{L}\p{N} _\-]+/u', ' ', pathinfo($name, PATHINFO_FILENAME));
        $base = mb_substr(trim((string) preg_replace('/\s+/', ' ', $base)), 0, 80);
        return ($base !== '' ? $base : 'file') . '.' . $type;
    }
}
