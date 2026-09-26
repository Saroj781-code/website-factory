<?php
declare(strict_types=1);

namespace Engine;

/**
 * Colour maths for the theme system: parsing, HSL, mixing, shade scales and
 * WCAG contrast (with an auto-fix that keeps the hue and only moves lightness).
 * All colours in and out are "#rrggbb".
 */
final class ColorEngine
{
    public const AA_NORMAL = 4.5;
    public const AA_LARGE = 3.0;

    /** Normalise #rgb / #rrggbb / #rrggbbaa → #rrggbb, or null if not a hex colour. */
    public static function normalize(string $color): ?string
    {
        $c = strtolower(trim($color));
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $c, $m)) {
            return "#{$m[1]}{$m[1]}{$m[2]}{$m[2]}{$m[3]}{$m[3]}";
        }
        if (preg_match('/^#([0-9a-f]{6})(?:[0-9a-f]{2})?$/', $c, $m)) {
            return '#' . $m[1];
        }
        return null;
    }

    public static function isHex(string $color): bool
    {
        return self::normalize($color) !== null;
    }

    /** @return array{0:int,1:int,2:int} */
    public static function rgb(string $hex): array
    {
        $hex = self::normalize($hex) ?? '#000000';
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    public static function hex(int|float $r, int|float $g, int|float $b): string
    {
        $clamp = fn ($v) => max(0, min(255, (int) round($v)));
        return sprintf('#%02x%02x%02x', $clamp($r), $clamp($g), $clamp($b));
    }

    /** @return array{0:float,1:float,2:float} h 0-360, s 0-100, l 0-100 */
    public static function toHsl(string $hex): array
    {
        [$r, $g, $b] = array_map(fn ($v) => $v / 255, self::rgb($hex));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        $h = $s = 0.0;
        if ($max !== $min) {
            $d = $max - $min;
            $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
            $h = match ($max) {
                $r      => ($g - $b) / $d + ($g < $b ? 6 : 0),
                $g      => ($b - $r) / $d + 2,
                default => ($r - $g) / $d + 4,
            };
            $h *= 60;
        }
        return [$h, $s * 100, $l * 100];
    }

    public static function fromHsl(float $h, float $s, float $l): string
    {
        $h = fmod(fmod($h, 360) + 360, 360) / 360;
        $s = max(0, min(100, $s)) / 100;
        $l = max(0, min(100, $l)) / 100;
        if ($s == 0) {
            return self::hex($l * 255, $l * 255, $l * 255);
        }
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;
        $hue = function (float $t) use ($p, $q): float {
            if ($t < 0) $t += 1;
            if ($t > 1) $t -= 1;
            if ($t < 1 / 6) return $p + ($q - $p) * 6 * $t;
            if ($t < 1 / 2) return $q;
            if ($t < 2 / 3) return $p + ($q - $p) * (2 / 3 - $t) * 6;
            return $p;
        };
        return self::hex($hue($h + 1 / 3) * 255, $hue($h) * 255, $hue($h - 1 / 3) * 255);
    }

    /** Mix $a toward $b; $weight = share of $b (0..1). */
    public static function mix(string $a, string $b, float $weight): string
    {
        [$r1, $g1, $b1] = self::rgb($a);
        [$r2, $g2, $b2] = self::rgb($b);
        return self::hex($r1 + ($r2 - $r1) * $weight, $g1 + ($g2 - $g1) * $weight, $b1 + ($b2 - $b1) * $weight);
    }

    public static function lighten(string $hex, float $amount): string
    {
        [$h, $s, $l] = self::toHsl($hex);
        return self::fromHsl($h, $s, $l + $amount);
    }

    public static function darken(string $hex, float $amount): string
    {
        return self::lighten($hex, -$amount);
    }

    /** rgba() string for shadows/overlays. */
    public static function rgba(string $hex, float $alpha): string
    {
        [$r, $g, $b] = self::rgb($hex);
        return sprintf('rgba(%d, %d, %d, %s)', $r, $g, $b, rtrim(rtrim(number_format($alpha, 3, '.', ''), '0'), '.') ?: '0');
    }

    /**
     * Tailwind-style 50–900 scale around $hex (500 ≈ the colour itself).
     * @return array<int,string>
     */
    public static function shades(string $hex): array
    {
        $mixes = [50 => 0.92, 100 => 0.84, 200 => 0.68, 300 => 0.48, 400 => 0.24];
        $out = [];
        foreach ($mixes as $step => $w) {
            $out[$step] = self::mix($hex, '#ffffff', $w);
        }
        $out[500] = self::normalize($hex);
        foreach ([600 => 0.14, 700 => 0.30, 800 => 0.46, 900 => 0.62] as $step => $w) {
            $out[$step] = self::mix($hex, '#0b0b12', $w);
        }
        return $out;
    }

    /** Hover colour: a touch darker on light colours, lighter on very dark ones. */
    public static function hover(string $hex): string
    {
        return self::luminance($hex) < 0.04 ? self::mix($hex, '#ffffff', 0.14) : self::mix($hex, '#000000', 0.12);
    }

    // -----------------------------------------------------------------
    // WCAG contrast
    // -----------------------------------------------------------------

    public static function luminance(string $hex): float
    {
        $channel = function (int $v): float {
            $c = $v / 255;
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        [$r, $g, $b] = self::rgb($hex);
        return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
    }

    public static function contrast(string $a, string $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** White or near-black text, whichever reads better on $bg. */
    public static function bestText(string $bg, string $dark = '#0f172a', string $light = '#ffffff'): string
    {
        return self::contrast($bg, $light) >= self::contrast($bg, $dark) ? $light : $dark;
    }

    /**
     * Smallest lightness change to $fg (same hue/saturation) that reaches $target
     * contrast against $bg. Returns $fg unchanged if it already passes.
     */
    public static function fixContrast(string $fg, string $bg, float $target = self::AA_NORMAL): string
    {
        $fg = self::normalize($fg) ?? '#000000';
        if (self::contrast($fg, $bg) >= $target) {
            return $fg;
        }
        [$h, $s, $l] = self::toHsl($fg);
        $bgIsLight = self::luminance($bg) > 0.18;
        for ($step = 1; $step <= 100; $step++) {
            $candidate = self::fromHsl($h, $s, $bgIsLight ? $l - $step : $l + $step);
            if (self::contrast($candidate, $bg) >= $target) {
                return $candidate;
            }
        }
        return $bgIsLight ? '#000000' : '#ffffff';
    }
}
