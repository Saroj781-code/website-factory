<?php
declare(strict_types=1);

namespace Engine;

use RuntimeException;

/**
 * Dominant colours of a logo, with GD (no AI): the image is shrunk, pixels are
 * bucketed, near-identical buckets merged, and near-white / near-black /
 * transparent pixels ignored unless nothing else is left. SVG logos are read
 * as text (fill / stroke / stop-color values).
 */
final class LogoColors
{
    /**
     * @param string $data raw image bytes
     * @return array<int, array{hex:string, share:float}> up to $max colours, most common first
     */
    public static function extract(string $data, int $max = 5): array
    {
        if (self::looksLikeSvg($data)) {
            return self::fromSvg($data, $max);
        }
        $info = @getimagesizefromstring($data);
        if ($info === false || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) {
            throw new RuntimeException('Use a PNG, JPG, GIF, WebP or SVG logo.');
        }
        if ($info[0] * $info[1] > 25_000_000) {
            throw new RuntimeException('Image dimensions are too large.');
        }
        $src = @imagecreatefromstring($data);
        if ($src === false) {
            throw new RuntimeException('Could not read the image.');
        }

        $size = 72;
        $img = imagecreatetruecolor($size, $size);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagecopyresampled($img, $src, 0, 0, 0, 0, $size, $size, imagesx($src), imagesy($src));
        imagedestroy($src);

        $buckets = [];
        for ($x = 0; $x < $size; $x++) {
            for ($y = 0; $y < $size; $y++) {
                $c = imagecolorat($img, $x, $y);
                $alpha = ($c >> 24) & 0x7F;
                if ($alpha > 90) {
                    continue; // mostly transparent
                }
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                $key = ($r >> 4) << 8 | ($g >> 4) << 4 | ($b >> 4);
                $buckets[$key] ??= [0, 0, 0, 0];
                $buckets[$key][0] += $r;
                $buckets[$key][1] += $g;
                $buckets[$key][2] += $b;
                $buckets[$key][3]++;
            }
        }
        imagedestroy($img);

        $colors = [];
        foreach ($buckets as [$r, $g, $b, $n]) {
            $colors[] = ['hex' => ColorEngine::hex($r / $n, $g / $n, $b / $n), 'count' => $n];
        }
        return self::rank($colors, $max);
    }

    private static function looksLikeSvg(string $data): bool
    {
        $head = strtolower(substr(ltrim($data), 0, 1024));
        return str_contains($head, '<svg') || (str_starts_with($head, '<?xml') && str_contains(strtolower($data), '<svg'));
    }

    private static function fromSvg(string $svg, int $max): array
    {
        preg_match_all('/(?:fill|stroke|stop-color|color)\s*[:=]\s*["\']?\s*(#[0-9a-f]{3,8}|rgb\(\s*\d+\s*,\s*\d+\s*,\s*\d+\s*\))/i', $svg, $m);
        $colors = [];
        foreach ($m[1] as $value) {
            if (preg_match('/rgb\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i', $value, $rgb)) {
                $hex = ColorEngine::hex((int) $rgb[1], (int) $rgb[2], (int) $rgb[3]);
            } else {
                $hex = ColorEngine::normalize($value);
            }
            if ($hex !== null) {
                $colors[] = ['hex' => $hex, 'count' => 1];
            }
        }
        if (!$colors) {
            throw new RuntimeException('No colours found in this SVG.');
        }
        return self::rank($colors, $max);
    }

    /** Merge close colours, drop near-white/black when possible, return shares. */
    private static function rank(array $colors, int $max): array
    {
        usort($colors, fn ($a, $b) => $b['count'] <=> $a['count']);
        $merged = [];
        foreach ($colors as $c) {
            foreach ($merged as &$m) {
                if (self::distance($m['hex'], $c['hex']) < 42) {
                    $m['count'] += $c['count'];
                    continue 2;
                }
            }
            unset($m);
            $merged[] = $c;
        }
        $total = array_sum(array_column($merged, 'count')) ?: 1;

        $isNeutral = function (string $hex): bool {
            [, $s, $l] = ColorEngine::toHsl($hex);
            return $l > 94 || $l < 7 || ($s < 6 && ($l > 85 || $l < 15));
        };
        $brand = array_values(array_filter($merged, fn ($c) => !$isNeutral($c['hex'])));
        $pick = count($brand) >= 2 ? $brand : $merged;
        usort($pick, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_map(fn ($c) => ['hex' => $c['hex'], 'share' => round($c['count'] / $total, 3)], array_slice($pick, 0, $max));
    }

    private static function distance(string $a, string $b): float
    {
        [$r1, $g1, $b1] = ColorEngine::rgb($a);
        [$r2, $g2, $b2] = ColorEngine::rgb($b);
        return sqrt(2 * ($r1 - $r2) ** 2 + 4 * ($g1 - $g2) ** 2 + 3 * ($b1 - $b2) ** 2) / 3;
    }
}
