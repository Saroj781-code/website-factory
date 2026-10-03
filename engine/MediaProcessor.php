<?php
declare(strict_types=1);

namespace Engine;

use enshrined\svgSanitize\Sanitizer as SvgSanitizer;
use GdImage;
use RuntimeException;

/**
 * Turns an uploaded file into safe library files. The raw upload is never kept:
 *  1. size ≤ 10 MB, real MIME via finfo, extension must match the MIME
 *  2. raster: getimagesize + pixel limit, EXIF orientation applied, longest side ≤ 2560 px,
 *     re-encoded with GD (drops EXIF/GPS and anything hidden in the file),
 *     WebP variants at 400 / 800 / 1600 px (only those smaller than the image)
 *  3. SVG: sanitized (scripts, event handlers, remote references removed) or rejected
 * Files go to uploads/site-{id}/YYYY/MM/{random}.{ext} (+ {random}-{w}.webp).
 */
final class MediaProcessor
{
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_EDGE = 2560;
    public const MAX_PIXELS = 40_000_000;
    public const VARIANTS = [200, 400, 600, 800, 1600]; // 200: thumbnails (menu rows)
    /** Extra large WebP for full-width heroes and section backgrounds only (made when the original is wider than WIDE_FROM). */
    public const WIDE = 2400;
    public const WIDE_FROM = 1800;
    /** Images at least this wide get a WebP at their own width (icons below it stay as uploaded). */
    public const FULL_MIN = 64;
    public const FAVICON_SIZES = [32, 180, 192, 512];

    /** Accepted MIME types => stored extension, and the upload extensions allowed for each. */
    private const TYPES = [
        'image/jpeg'    => ['jpg', ['jpg', 'jpeg']],
        'image/png'     => ['png', ['png']],
        'image/webp'    => ['webp', ['webp']],
        'image/gif'     => ['png', ['gif']],   // GIFs are re-encoded as (static) PNG
        'image/svg+xml' => ['svg', ['svg']],
    ];

    public function __construct(private readonly string $root)
    {
    }

    /** sha1 of the raw bytes — the key for "this image is already in the library". */
    public static function hash(string $file): string
    {
        return (string) sha1_file($file);
    }

    /**
     * @param string|null $targetBase  reuse this path stem (without extension) — used by Replace
     * @return array{kind:string, mime:string, path:string, width:?int, height:?int, size:int, variants:array, hash:string}
     */
    public function process(string $tmp, string $originalName, int $siteId, ?string $targetBase = null): array
    {
        if (!is_file($tmp)) {
            throw new RuntimeException('Upload failed.');
        }
        $bytes = (int) filesize($tmp);
        if ($bytes === 0 || $bytes > self::MAX_BYTES) {
            throw new RuntimeException('Files must be between 1 byte and 10 MB.');
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($mime === 'text/xml' || $mime === 'application/xml' || ($mime === 'text/plain' && $ext === 'svg')) {
            $mime = 'image/svg+xml'; // finfo reports some SVGs as XML/text
        }
        if (!isset(self::TYPES[$mime])) {
            throw new RuntimeException("Not an allowed image type (detected: {$mime}). Use JPG, PNG, WebP, GIF or SVG.");
        }
        [$storeExt, $allowedExt] = self::TYPES[$mime];
        if (!in_array($ext, $allowedExt, true)) {
            throw new RuntimeException("The file extension .{$ext} doesn't match its real type ({$mime}).");
        }

        $hash = self::hash($tmp);
        $base = $targetBase ?? $this->newBase($siteId);
        $this->ensureDir(dirname($this->abs($base)));

        if ($mime === 'image/svg+xml') {
            return $this->storeSvg($tmp, $base, $hash);
        }

        $info = @getimagesize($tmp);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw new RuntimeException('The file is not a readable image.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            throw new RuntimeException('Image is too large (over 40 megapixels).');
        }
        $img = @imagecreatefromstring((string) file_get_contents($tmp));
        if (!$img instanceof GdImage) {
            throw new RuntimeException('The image could not be decoded.');
        }
        if ($mime === 'image/jpeg') {
            $img = $this->applyOrientation($img, $tmp);
        }
        $img = $this->fit($img, self::MAX_EDGE);

        return $this->storeRaster($img, $base, $storeExt, $hash);
    }

    /** Re-cut an existing raster file and rebuild its variants (same path stem). */
    public function crop(string $path, int $x, int $y, int $w, int $h): array
    {
        $abs = $this->abs($path);
        $img = @imagecreatefromstring((string) @file_get_contents($abs));
        if (!$img instanceof GdImage) {
            throw new RuntimeException('Only JPG, PNG and WebP images can be cropped.');
        }
        $x = max(0, min($x, imagesx($img) - 1));
        $y = max(0, min($y, imagesy($img) - 1));
        $w = max(1, min($w, imagesx($img) - $x));
        $h = max(1, min($h, imagesy($img) - $y));
        $cropped = $this->canvas($w, $h);
        imagecopy($cropped, $img, 0, 0, $x, $y, $w, $h);
        imagedestroy($img);

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $base = substr($path, 0, -strlen($ext) - 1);
        $this->deleteVariants($base);
        return $this->storeRaster($cropped, $base, $ext, ''); // no upload hash: the image changed
    }

    /** favicon-{size}.png from a raster logo, centred on a transparent square. @return string folder */
    public function favicons(string $sourcePath, int $siteId): string
    {
        $img = @imagecreatefromstring((string) @file_get_contents($this->abs($sourcePath)));
        if (!$img instanceof GdImage) {
            throw new RuntimeException('Favicons need a PNG, JPG or WebP logo (SVG can\'t be converted by GD).');
        }
        $dir = "uploads/site-{$siteId}/favicon";
        $this->ensureDir($this->abs($dir));
        $sw = imagesx($img);
        $sh = imagesy($img);
        foreach (self::FAVICON_SIZES as $size) {
            $canvas = $this->canvas($size, $size);
            $scale = min($size / $sw, $size / $sh);
            $dw = max(1, (int) round($sw * $scale));
            $dh = max(1, (int) round($sh * $scale));
            imagecopyresampled($canvas, $img, (int) (($size - $dw) / 2), (int) (($size - $dh) / 2), 0, 0, $dw, $dh, $sw, $sh);
            imagepng($canvas, $this->abs("{$dir}/favicon-{$size}.png"), 9);
            imagedestroy($canvas);
        }
        imagedestroy($img);
        return $dir;
    }

    /** Remove a media item's files (original + variants). */
    public function deleteFiles(string $path, array $variants): void
    {
        foreach (array_merge([$path], array_column($variants, 'path')) as $p) {
            if ($p !== '' && str_starts_with($p, 'uploads/site-') && !str_contains($p, '..') && is_file($this->abs($p))) {
                @unlink($this->abs($p));
            }
        }
    }

    // -----------------------------------------------------------------

    private function storeRaster(GdImage $img, string $base, string $ext, string $hash): array
    {
        $path = "{$base}.{$ext}";
        $this->encode($img, $this->abs($path), $ext);
        $width = imagesx($img);
        $height = imagesy($img);

        $variants = [];
        foreach (self::VARIANTS as $w) {
            if ($w >= $width) {
                continue;
            }
            $h = (int) round($height * $w / $width);
            $small = $this->canvas($w, $h);
            imagecopyresampled($small, $img, 0, 0, 0, 0, $w, $h, $width, $height);
            $vPath = "{$base}-{$w}.webp";
            imagewebp($small, $this->abs($vPath), 80);
            imagedestroy($small);
            $variants[] = ['w' => $w, 'h' => $h, 'path' => $vPath, 'size' => (int) filesize($this->abs($vPath))];
        }
        if ($full = $this->fullVariant($img, $base)) {
            $variants[] = $full;
        }
        if ($wide = $this->wideVariant($img, $base)) {
            $variants[] = $wide;
        }
        imagedestroy($img);

        return [
            'kind'     => 'image',
            'mime'     => ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext],
            'path'     => $path,
            'width'    => $width,
            'height'   => $height,
            'size'     => (int) filesize($this->abs($path)),
            'variants' => $variants,
            'hash'     => $hash,
        ];
    }

    private function storeSvg(string $tmp, string $base, string $hash): array
    {
        $sanitizer = new SvgSanitizer();
        $sanitizer->removeRemoteReferences(true);
        $sanitizer->minify(true);
        $clean = $sanitizer->sanitize((string) file_get_contents($tmp));
        if (!is_string($clean) || !str_contains($clean, '<svg')) {
            throw new RuntimeException('This SVG could not be made safe and was rejected.');
        }
        $path = "{$base}.svg";
        file_put_contents($this->abs($path), $clean);

        [$width, $height] = $this->svgSize($clean);
        return [
            'kind' => 'svg', 'mime' => 'image/svg+xml', 'path' => $path, 'width' => $width, 'height' => $height,
            'size' => strlen($clean), 'variants' => [], 'hash' => $hash,
        ];
    }

    /** @return array{0:?int,1:?int} */
    private function svgSize(string $svg): array
    {
        if (preg_match('/<svg[^>]*\bviewBox\s*=\s*["\']\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $svg, $m)) {
            return [(int) round((float) $m[1]), (int) round((float) $m[2])];
        }
        if (preg_match('/<svg[^>]*\bwidth\s*=\s*["\']([\d.]+)/i', $svg, $w) && preg_match('/<svg[^>]*\bheight\s*=\s*["\']([\d.]+)/i', $svg, $h)) {
            return [(int) $w[1], (int) $h[1]];
        }
        return [null, null];
    }

    private function applyOrientation(GdImage $img, string $file): GdImage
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
        if ($angle !== 0) {
            $rotated = imagerotate($img, $angle, 0);
            imagedestroy($img);
            $img = $rotated;
        }
        return $img;
    }

    private function fit(GdImage $img, int $maxEdge): GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $scale = $maxEdge / max($w, $h);
        if ($scale >= 1) {
            return $img;
        }
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = $this->canvas($nw, $nh);
        imagecopyresampled($out, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($img);
        return $out;
    }

    /** Transparent true-colour canvas (keeps PNG/WebP alpha). */
    private function canvas(int $w, int $h): GdImage
    {
        $c = imagecreatetruecolor($w, $h);
        imagealphablending($c, false);
        imagesavealpha($c, true);
        imagefill($c, 0, 0, imagecolorallocatealpha($c, 0, 0, 0, 127));
        imagealphablending($c, true);
        return $c;
    }

    private function encode(GdImage $img, string $abs, string $ext): void
    {
        imagesavealpha($img, true);
        $ok = match ($ext) {
            'jpg'  => imagejpeg($this->flatten($img), $abs, 85),
            'png'  => imagepng($img, $abs, 6),
            'webp' => imagewebp($img, $abs, 85),
        };
        if (!$ok) {
            throw new RuntimeException('Could not save the image.');
        }
    }

    /** JPEG has no alpha: put transparent pixels on white. */
    private function flatten(GdImage $img): GdImage
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopy($out, $img, 0, 0, 0, 0, $w, $h);
        return $out;
    }

    private function deleteVariants(string $base): void
    {
        foreach (array_merge(self::VARIANTS, [self::WIDE]) as $w) {
            @unlink($this->abs("{$base}-{$w}.webp"));
        }
        foreach (glob($this->abs("{$base}-*.webp")) ?: [] as $f) { // wide variant of a narrower original (e.g. -1920.webp)
            if (preg_match('/-\d+\.webp$/', $f)) {
                @unlink($f);
            }
        }
    }

    /** The wide WebP (up to 2400 px) when the image is wide enough, else null. */
    /**
     * WebP at the image's own width, for sizes the fixed variants do not cover: between them
     * (a 1254px PNG: 400, 800 and this one) and below them (a 206px logo) — so pages never need
     * the heavy original.
     */
    private function fullVariant(GdImage $img, string $base): ?array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < self::FULL_MIN || $w > max(self::VARIANTS) || in_array($w, self::VARIANTS, true)) {
            return null;
        }
        $copy = $this->canvas($w, $h);
        imagecopy($copy, $img, 0, 0, 0, 0, $w, $h);
        $vPath = "{$base}-{$w}.webp";
        imagewebp($copy, $this->abs($vPath), 80);
        imagedestroy($copy);
        return ['w' => $w, 'h' => $h, 'path' => $vPath, 'size' => (int) filesize($this->abs($vPath))];
    }

    private function wideVariant(GdImage $img, string $base): ?array
    {
        $width = imagesx($img);
        if ($width <= self::WIDE_FROM) {
            return null;
        }
        $w = min(self::WIDE, $width);
        $h = (int) round(imagesy($img) * $w / $width);
        $big = $this->canvas($w, $h);
        imagecopyresampled($big, $img, 0, 0, 0, 0, $w, $h, $width, imagesy($img));
        $vPath = "{$base}-{$w}.webp";
        imagewebp($big, $this->abs($vPath), 78);
        imagedestroy($big);
        return ['w' => $w, 'h' => $h, 'path' => $vPath, 'size' => (int) filesize($this->abs($vPath)), 'wide' => true];
    }

    /**
     * Add the sizes an image uploaded earlier is missing: the wide variant (full-width use) and
     * the WebP at its own width.
     * @return array|null the new variants list, or null when nothing was needed
     */
    public function addWide(array $media): ?array
    {
        [$needWide, $needFull, $widths] = self::missingSizes($media);
        if (!$needWide && !$needFull && !$widths) {
            return null;
        }
        $img = @imagecreatefromstring((string) @file_get_contents($this->abs($media['path'])));
        if (!$img instanceof GdImage) {
            return null;
        }
        $ext = strtolower(pathinfo($media['path'], PATHINFO_EXTENSION));
        $base = substr($media['path'], 0, -strlen($ext) - 1);
        $added = array_values(array_filter([$needFull ? $this->fullVariant($img, $base) : null, $needWide ? $this->wideVariant($img, $base) : null]));
        foreach ($widths as $w) { // a standard size added after this image was uploaded (e.g. 600)
            $h = (int) round(imagesy($img) * $w / imagesx($img));
            $small = $this->canvas($w, $h);
            imagecopyresampled($small, $img, 0, 0, 0, 0, $w, $h, imagesx($img), imagesy($img));
            $vPath = "{$base}-{$w}.webp";
            imagewebp($small, $this->abs($vPath), 80);
            imagedestroy($small);
            $added[] = ['w' => $w, 'h' => $h, 'path' => $vPath, 'size' => (int) filesize($this->abs($vPath))];
        }
        imagedestroy($img);
        if (!$added) {
            return null;
        }
        $all = array_merge($media['variants'], $added);
        usort($all, fn ($a, $b) => [!empty($a['wide']), (int) $a['w']] <=> [!empty($b['wide']), (int) $b['w']]);
        return $all;
    }

    /** @return array{0: bool, 1: bool, 2: int[]} [wide variant missing, own-width WebP missing, missing standard widths] */
    public static function missingSizes(array $media): array
    {
        if (($media['kind'] ?? 'image') !== 'image' || !preg_match('/\.(jpe?g|png|webp)$/i', (string) $media['path'])) {
            return [false, false, []];
        }
        $width = (int) $media['width'];
        $have = array_map(fn ($v) => (int) $v['w'], $media['variants']);
        return [
            $width > self::WIDE_FROM && !array_filter($media['variants'], fn ($v) => !empty($v['wide'])),
            $width >= self::FULL_MIN && $width <= max(self::VARIANTS) && !in_array($width, self::VARIANTS, true)
                && !array_filter($media['variants'], fn ($v) => (int) $v['w'] === $width),
            array_values(array_filter(self::VARIANTS, fn ($w) => $w < $width && !in_array($w, $have, true))),
        ];
    }

    private function newBase(int $siteId): string
    {
        return sprintf('uploads/site-%d/%s/%s', $siteId, date('Y/m'), bin2hex(random_bytes(8)));
    }

    private function abs(string $rel): string
    {
        return $this->root . '/' . ltrim($rel, '/');
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the upload folder.');
        }
    }
}
