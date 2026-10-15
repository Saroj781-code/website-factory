<?php
declare(strict_types=1);

/**
 * PDF documents of a site (Mandatory Public Disclosure of a school, prospectus, fee list …).
 *
 * Kept apart from the media library, which holds images only. A file is accepted only when its
 * real bytes are a PDF (it starts with "%PDF-" and finfo agrees), ≤ 10 MB; it is stored under a
 * random name in uploads/site-{id}/docs/ and listed in sites.settings_json["documents"].
 * Sections refer to a document by its id (field type "document"); an export copies the file
 * because the page links to it.
 */
final class SiteDocuments
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_FILES = 40;

    /** @return array<string, array{id: string, title: string, bytes: int, uploaded: string}> id => document, newest first */
    public static function all(array $site): array
    {
        $list = SiteRepository::settings($site)['documents'] ?? [];
        $out = [];
        foreach (is_array($list) ? $list : [] as $d) {
            if (is_array($d) && self::validId((string) ($d['id'] ?? '')) && is_file(self::path((int) $site['id'], (string) $d['id']))) {
                $out[$d['id']] = ['id' => (string) $d['id'], 'title' => (string) ($d['title'] ?? 'Document'), 'bytes' => (int) ($d['bytes'] ?? 0), 'uploaded' => (string) ($d['uploaded'] ?? '')];
            }
        }
        return $out;
    }

    /** For the "document" field: id => "Title (1.2 MB)". */
    public static function options(array $site): array
    {
        return array_map(fn ($d) => $d['title'] . ' (' . self::size($d['bytes']) . ')', self::all($site));
    }

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^[a-f0-9]{16}$/', $id);
    }

    public static function path(int $siteId, string $id): string
    {
        return APP_ROOT . '/uploads/site-' . $siteId . '/docs/' . $id . '.pdf';
    }

    /** The path the renderer links to (an asset path, copied into an export). */
    public static function assetPath(int $siteId, string $id): string
    {
        return 'uploads/site-' . $siteId . '/docs/' . $id . '.pdf';
    }

    public static function size(int $bytes): string
    {
        return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /**
     * Add one uploaded file ($_FILES['file']).
     * @return string the new id
     */
    public static function add(array $site, array $file, string $title): string
    {
        $docs = self::all($site);
        if (count($docs) >= self::MAX_FILES) {
            throw new RuntimeException('A site keeps at most ' . self::MAX_FILES . ' documents.');
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
            throw new RuntimeException(in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The file is too big.' : 'Choose a PDF file.');
        }
        if (filesize($tmp) > self::MAX_BYTES) {
            throw new RuntimeException('The file is bigger than 10 MB.');
        }
        $head = (string) file_get_contents($tmp, false, null, 0, 5);
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if ($head !== '%PDF-' || $mime !== 'application/pdf' || !preg_match('/\.pdf$/i', (string) ($file['name'] ?? ''))) {
            throw new RuntimeException('Only PDF files can be added here.');
        }
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($title))), 0, 120);
        if ($title === '') {
            $title = mb_substr(trim((string) preg_replace('/\.pdf$/i', '', basename((string) $file['name']))), 0, 120) ?: 'Document';
        }
        $id = bin2hex(random_bytes(8));
        $dir = dirname(self::path((int) $site['id'], $id));
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('The documents folder could not be made.');
        }
        if (!move_uploaded_file($tmp, self::path((int) $site['id'], $id))) {
            throw new RuntimeException('The file could not be saved.');
        }
        $docs = [$id => ['id' => $id, 'title' => $title, 'bytes' => (int) filesize(self::path((int) $site['id'], $id)), 'uploaded' => date('Y-m-d H:i:s')]] + $docs;
        self::save($site, $docs);
        return $id;
    }

    public static function rename(array $site, string $id, string $title): void
    {
        $docs = self::all($site);
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($title))), 0, 120);
        if (isset($docs[$id]) && $title !== '') {
            $docs[$id]['title'] = $title;
            self::save($site, $docs);
        }
    }

    public static function delete(array $site, string $id): void
    {
        $docs = self::all($site);
        if (!isset($docs[$id])) {
            return;
        }
        @unlink(self::path((int) $site['id'], $id));
        unset($docs[$id]);
        self::save($site, $docs);
    }

    private static function save(array $site, array $docs): void
    {
        $fresh = SiteRepository::find((int) $site['id']) ?? $site;
        $settings = SiteRepository::settings($fresh);
        $settings['documents'] = array_values($docs);
        SiteRepository::saveSettings((int) $site['id'], $settings);
    }
}
