<?php
declare(strict_types=1);

/**
 * Photos of a prospect taken in the field: shop front, visiting card, board / rate list (Phase 6A-4).
 * Every upload is decoded and written again as a JPEG (max 1600 px), so nothing but pixels is kept.
 * The files are in uploads/_prospects/{id}/, a folder the web server does not serve; the admin
 * shows them through admin/prospect.php?action=photo (login required).
 */
final class ProspectPhotos
{
    public const MAX = 3;
    public const MAX_BYTES = 15 * 1024 * 1024;
    private const MAX_EDGE = 1600;
    private const MAX_PIXELS = 40000000;
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public static function ready(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { // the column of migration 014 — a plain SELECT, not SHOW COLUMNS
                DB::all('SELECT photos_json FROM prospects LIMIT 0');
                $ready = true;
            } catch (PDOException $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** @return string[] file names */
    public static function of(array $p): array
    {
        $list = json_decode((string) ($p['photos_json'] ?? ''), true);
        return array_values(array_filter(is_array($list) ? $list : [], fn ($f) => is_string($f) && self::validName($f)));
    }

    public static function validName(string $file): bool
    {
        return (bool) preg_match('/^[a-f0-9]{20}\.jpg$/', $file);
    }

    /** Absolute path of a prospect's photo, or null when it is not one of its photos. */
    public static function path(array $p, string $file): ?string
    {
        if (!in_array($file, self::of($p), true)) {
            return null;
        }
        $path = self::dir((int) $p['id']) . '/' . $file;
        return is_file($path) ? $path : null;
    }

    /**
     * Add the uploaded files of one form field (name="photos[]") to a prospect.
     * @param array $files $_FILES['photos']
     * @return string[] what was refused, in words (an empty list = everything was kept)
     */
    public static function addUploads(array $p, array $files): array
    {
        $have = self::of($p);
        $problems = [];
        $names = (array) ($files['name'] ?? []);
        foreach ($names as $i => $name) {
            $error = (int) (((array) ($files['error'] ?? []))[$i] ?? UPLOAD_ERR_NO_FILE);
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $label = mb_substr((string) $name, 0, 60);
            if (count($have) >= self::MAX) {
                $problems[] = "“{$label}”: a prospect keeps at most " . self::MAX . ' photos.';
                continue;
            }
            $tmp = (string) (((array) ($files['tmp_name'] ?? []))[$i] ?? '');
            if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)) {
                $problems[] = "“{$label}”: the upload did not arrive" . (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? ' (the file is too big).' : '.');
                continue;
            }
            try {
                $have[] = self::store((int) $p['id'], $tmp);
            } catch (RuntimeException $e) {
                $problems[] = "“{$label}”: " . $e->getMessage();
            }
        }
        DB::update('prospects', ['photos_json' => $have ? json_encode($have) : null], ['id' => (int) $p['id']]);
        return $problems;
    }

    public static function remove(array $p, string $file): void
    {
        $have = self::of($p);
        if (!in_array($file, $have, true)) {
            return;
        }
        @unlink(self::dir((int) $p['id']) . '/' . $file);
        $have = array_values(array_diff($have, [$file]));
        DB::update('prospects', ['photos_json' => $have ? json_encode($have) : null], ['id' => (int) $p['id']]);
    }

    /** With the prospect itself: its photos go too. */
    public static function removeAll(int $prospectId): void
    {
        $dir = self::dir($prospectId);
        foreach (glob($dir . '/*.jpg') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /** Decode by the real bytes, turn upright, shrink, write as a JPEG. @return string the new file name */
    private static function store(int $prospectId, string $tmp): string
    {
        if (filesize($tmp) > self::MAX_BYTES) {
            throw new RuntimeException('bigger than ' . (int) (self::MAX_BYTES / 1048576) . ' MB.');
        }
        $info = @getimagesize($tmp);
        if ($info === false || !in_array($info['mime'], self::TYPES, true) || $info[0] < 1 || $info[1] < 1) {
            throw new RuntimeException('not a photo (JPG, PNG or WebP).');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new RuntimeException('too many pixels (over 40 megapixels).');
        }
        @ini_set('memory_limit', '512M'); // a 12-megapixel phone photo needs ~50 MB while it is open
        $img = @imagecreatefromstring((string) file_get_contents($tmp));
        if (!$img instanceof GdImage) {
            throw new RuntimeException('the photo could not be read.');
        }
        if ($info['mime'] === 'image/jpeg') {
            $img = self::upright($img, $tmp);
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = min(1, self::MAX_EDGE / max($w, $h));
        $out = imagecreatetruecolor(max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale)));
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255)); // transparent PNG → white
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);
        imagedestroy($img);

        $dir = self::dir($prospectId);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('the photo folder could not be made.');
        }
        self::guard();
        $name = bin2hex(random_bytes(10)) . '.jpg';
        $ok = imagejpeg($out, $dir . '/' . $name, 82);
        imagedestroy($out);
        if (!$ok) {
            throw new RuntimeException('the photo could not be saved.');
        }
        return $name;
    }

    /** Phone photos lie on their side and say so in EXIF. */
    private static function upright(GdImage $img, string $file): GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($file) : false;
        $orientation = (int) ($exif['Orientation'] ?? 1);
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($img, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };
        if ($angle !== 0 && ($rotated = imagerotate($img, $angle, 0)) instanceof GdImage) {
            imagedestroy($img);
            return $rotated;
        }
        return $img;
    }

    private static function dir(int $prospectId): string
    {
        return APP_ROOT . '/uploads/_prospects/' . $prospectId;
    }

    /** uploads/_prospects/ is never served directly (visiting cards carry personal details). */
    private static function guard(): void
    {
        $file = APP_ROOT . '/uploads/_prospects/.htaccess';
        if (!is_file($file)) {
            @file_put_contents($file, "# Photos of prospects: shown only through the admin panel.\nRequire all denied\n");
        }
    }
}
