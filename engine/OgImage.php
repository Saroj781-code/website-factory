<?php
declare(strict_types=1);

namespace Engine;

use GdImage;

/**
 * Share images (Open Graph, 1200×630 JPEG) made with GD into uploads/site-{id}/og/.
 *
 *   auto  photo (cover) + brand-colour shade + logo + business name / tagline
 *   crop  a chosen photo cut to 1200×630, nothing drawn on it (page / item / own site image)
 *
 * File names carry a hash of everything that went into them ({key}-{hash}.jpg), so an image
 * is only redrawn when its inputs change; older files of the same key are removed.
 *
 * Text needs a TrueType font in assets/og-fonts/ ({font-id}-700.ttf / -400.ttf, or
 * default-700.ttf / default-400.ttf). GD cannot join Hindi / Odia letters, so text in those
 * scripts is left out of the image.
 */
final class OgImage
{
    public const W = 1200;
    public const H = 630;
    private const VERSION = 3; // bump when the drawing changes

    public function __construct(private readonly string $root)
    {
    }

    public static function dir(int $siteId): string
    {
        return 'uploads/site-' . $siteId . '/og';
    }

    /** Newest file of a key, relative to the app root, or null. */
    public function find(int $siteId, string $key): ?string
    {
        $files = glob($this->root . '/' . self::dir($siteId) . '/' . $key . '-*.jpg') ?: [];
        if (!$files) {
            return null;
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        return self::dir($siteId) . '/' . basename($files[0]);
    }

    /**
     * Automatic image of a site.
     * @param array{photo: ?string, logo: ?string, title: string, subtitle: string, color: string, font: string, text: bool} $spec
     *        photo / logo: files relative to the app root; color: #rrggbb; font: font id for text
     * @return string|null file relative to the app root
     */
    public function auto(int $siteId, string $key, array $spec): ?string
    {
        $fonts = $spec['text'] ? $this->fonts($spec['font']) : null;
        $title = self::drawable($spec['title']) ? $spec['title'] : '';
        $subtitle = self::drawable($spec['subtitle']) ? $spec['subtitle'] : '';
        $inputs = [self::VERSION, 'auto', $this->stamp($spec['photo']), $this->stamp($spec['logo']), $spec['color'],
                   $fonts ? [$title, $subtitle, basename($fonts[0]), basename($fonts[1])] : null];
        return $this->produce($siteId, $key, $inputs, function () use ($spec, $fonts, $title, $subtitle): ?GdImage {
            $img = imagecreatetruecolor(self::W, self::H);
            [$r, $g, $b] = self::rgb($spec['color']);
            $photo = $spec['photo'] ? $this->load($spec['photo']) : null;
            if ($photo) {
                $this->cover($img, $photo);
                imagedestroy($photo);
                // Brand shade from the left (text side) + darker bottom, so white text reads well.
                for ($x = 0; $x < self::W; $x += 4) {
                    $alpha = (int) min(127, 30 + 97 * ($x / self::W) ** 1.3);
                    imagefilledrectangle($img, $x, 0, $x + 3, self::H, imagecolorallocatealpha($img, (int) ($r * .45), (int) ($g * .45), (int) ($b * .45), $alpha));
                }
            } else {
                for ($y = 0; $y < self::H; $y++) { // plain brand gradient
                    $k = 1 - .45 * $y / self::H;
                    imageline($img, 0, $y, self::W, $y, imagecolorallocate($img, (int) ($r * $k), (int) ($g * $k), (int) ($b * $k)));
                }
            }

            $top = 64;
            if ($spec['logo'] && ($logo = $this->load($spec['logo']))) {
                $h = 96;
                $w = (int) min(360, round(imagesx($logo) * $h / max(1, imagesy($logo))));
                $h = (int) round(imagesy($logo) * $w / max(1, imagesx($logo)));
                $pad = 18;
                $this->roundedBox($img, 64, $top, $w + 2 * $pad, $h + 2 * $pad, 16, imagecolorallocatealpha($img, 255, 255, 255, 8));
                imagecopyresampled($img, $logo, 64 + $pad, $top + $pad, 0, 0, $w, $h, imagesx($logo), imagesy($logo));
                imagedestroy($logo);
            }

            if ($fonts && $title !== '') {
                if ($photo) { // darker towards the bottom, where the text sits
                    for ($y = (int) (self::H * .35); $y < self::H; $y += 2) {
                        $alpha = (int) round(127 - 85 * max(0.0, ($y - self::H * .35) / (self::H * .65)) ** 1.2);
                        imagefilledrectangle($img, 0, $y, self::W, $y + 1, imagecolorallocatealpha($img, 0, 0, 0, max(0, $alpha)));
                    }
                }
                $white = imagecolorallocate($img, 255, 255, 255);
                $size = 64;
                $lines = $this->wrap($title, $fonts[0], $size, 900);
                while (count($lines) > 2 && $size > 40) {
                    $size -= 6;
                    $lines = $this->wrap($title, $fonts[0], $size, 900);
                }
                $lines = array_slice($lines, 0, 2);
                $subSize = 30;
                $subLines = $subtitle !== '' ? array_slice($this->wrap($subtitle, $fonts[1], $subSize, 900), 0, 2) : [];
                $y = self::H - 72 - count($subLines) * ($subSize * 1.5) - (count($subLines) ? 16 : 0) - (count($lines) - 1) * $size * 1.2;
                foreach ($lines as $line) {
                    imagettftext($img, $size, 0, 64, (int) $y, $white, $fonts[0], $line);
                    $y += $size * 1.2;
                }
                $y += 16 + $subSize * .3;
                foreach ($subLines as $line) {
                    imagettftext($img, $subSize, 0, 64, (int) $y, imagecolorallocatealpha($img, 255, 255, 255, 20), $fonts[1], $line);
                    $y += $subSize * 1.5;
                }
            }
            return $img;
        });
    }

    /** A chosen photo cut to 1200×630. @return string|null file relative to the app root */
    public function crop(int $siteId, string $key, string $photo): ?string
    {
        return $this->produce($siteId, $key, [self::VERSION, 'crop', $this->stamp($photo)], function () use ($photo): ?GdImage {
            $src = $this->load($photo);
            if (!$src) {
                return null;
            }
            $img = imagecreatetruecolor(self::W, self::H);
            $this->cover($img, $src);
            imagedestroy($src);
            return $img;
        });
    }

    /** Remove files of keys no longer in use. @param string[] $keep keys */
    public function prune(int $siteId, array $keep): void
    {
        foreach (glob($this->root . '/' . self::dir($siteId) . '/*.jpg') ?: [] as $file) {
            if (!in_array((string) preg_replace('/-[0-9a-f]{10}\.jpg$/', '', basename($file)), $keep, true)) {
                @unlink($file);
            }
        }
    }

    /** Latin / Common script only — GD draws Indian scripts without joining letters. */
    public static function drawable(string $text): bool
    {
        return $text !== '' && (bool) preg_match('/^[\p{Latin}\p{Common}\p{Inherited}]+$/u', $text);
    }

    /** @return array{0: string, 1: string}|null [bold, regular] TTF paths */
    public function fonts(string $fontId): ?array
    {
        $dir = $this->root . '/assets/og-fonts';
        foreach ([$fontId, 'default'] as $id) {
            $bold = "{$dir}/{$id}-700.ttf";
            if ($id !== '' && is_file($bold)) {
                $regular = "{$dir}/{$id}-400.ttf";
                return [$bold, is_file($regular) ? $regular : $bold];
            }
        }
        return null;
    }

    private function produce(int $siteId, string $key, array $inputs, callable $draw): ?string
    {
        $rel = self::dir($siteId) . '/' . $key . '-' . substr(sha1(json_encode($inputs)), 0, 10) . '.jpg';
        $file = $this->root . '/' . $rel;
        if (is_file($file)) {
            return $rel;
        }
        $img = $draw();
        if (!$img instanceof GdImage) {
            return null;
        }
        @mkdir(dirname($file), 0775, true);
        imageinterlace($img, true);
        imagejpeg($img, $file, 82);
        imagedestroy($img);
        foreach (glob($this->root . '/' . self::dir($siteId) . '/' . $key . '-*.jpg') ?: [] as $old) {
            if ($old !== $file && basename($old) !== basename($file)) {
                @unlink($old);
            }
        }
        return $rel;
    }

    private function stamp(?string $rel): ?string
    {
        return $rel && is_file($this->root . '/' . $rel) ? $rel . '@' . filemtime($this->root . '/' . $rel) : null;
    }

    private function load(string $rel): ?GdImage
    {
        $file = $this->root . '/' . $rel;
        if (!is_file($file)) {
            return null;
        }
        $img = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => @imagecreatefromjpeg($file),
            'png'         => @imagecreatefrompng($file),
            'webp'        => @imagecreatefromwebp($file),
            'gif'         => @imagecreatefromgif($file),
            default       => false,
        };
        return $img instanceof GdImage ? $img : null;
    }

    /** Scale $src to cover the canvas, centred. */
    private function cover(GdImage $dst, GdImage $src): void
    {
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = max(self::W / $sw, self::H / $sh);
        $cw = (int) round(self::W / $scale);
        $ch = (int) round(self::H / $scale);
        imagecopyresampled($dst, $src, 0, 0, (int) (($sw - $cw) / 2), (int) (($sh - $ch) / 2), self::W, self::H, $cw, $ch);
    }

    private function roundedBox(GdImage $img, int $x, int $y, int $w, int $h, int $r, int $color): void
    {
        imagefilledrectangle($img, $x + $r, $y, $x + $w - $r, $y + $h, $color);
        imagefilledrectangle($img, $x, $y + $r, $x + $r - 1, $y + $h - $r, $color);
        imagefilledrectangle($img, $x + $w - $r + 1, $y + $r, $x + $w, $y + $h - $r, $color);
        foreach ([[$x + $r, $y + $r, 180], [$x + $w - $r, $y + $r, 270], [$x + $r, $y + $h - $r, 90], [$x + $w - $r, $y + $h - $r, 0]] as [$cx, $cy, $start]) {
            imagefilledarc($img, $cx, $cy, 2 * $r, 2 * $r, $start, $start + 90, $color, IMG_ARC_PIE);
        }
    }

    /** @return string[] lines no wider than $max px */
    private function wrap(string $text, string $font, int $size, int $max): array
    {
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) as $word) {
            $try = $line === '' ? $word : "{$line} {$word}";
            $box = imagettfbbox($size, 0, $font, $try);
            if ($line !== '' && $box[2] - $box[0] > $max) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        return $lines;
    }

    /** @return int[] [r, g, b] */
    private static function rgb(string $hex): array
    {
        $hex = ltrim(ColorEngine::normalize($hex) ?? '#334155', '#');
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }
}
