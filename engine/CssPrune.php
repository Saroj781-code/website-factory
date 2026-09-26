<?php
declare(strict_types=1);

namespace Engine;

/**
 * Drops CSS rules for variants a page doesn't use. A selector that names a variant class
 * such as ".s-hero--v3" or ".site-header--v5" is kept only when that variant is on the page;
 * rules without variant classes are always kept. Handles nested @media / @supports blocks.
 * Used for exported pages (the admin preview keeps everything so variants can be switched).
 */
final class CssPrune
{
    /** @param array<string, string[]> $keep class prefix => used variants, e.g. ["s-hero" => ["v6"]] */
    public static function byVariants(string $css, array $keep): string
    {
        if (!$keep) {
            return $css;
        }
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $prefixes = implode('|', array_map(fn ($p) => preg_quote($p, '/'), array_keys($keep)));
        $pattern = '/\.(' . $prefixes . ')--([a-z0-9]+)(?![a-z0-9-])/';
        return self::block($css, $pattern, $keep);
    }

    private static function block(string $css, string $pattern, array $keep): string
    {
        $out = '';
        $len = strlen($css);
        $i = 0;
        while ($i < $len) {
            $open = strpos($css, '{', $i);
            if ($open === false) {
                break;
            }
            // Find the matching closing brace.
            $depth = 1;
            $j = $open + 1;
            while ($j < $len && $depth > 0) {
                $depth += $css[$j] === '{' ? 1 : ($css[$j] === '}' ? -1 : 0);
                $j++;
            }
            $prelude = trim(substr($css, $i, $open - $i));
            $body = substr($css, $open + 1, $j - $open - 2);
            $i = $j;

            if (str_starts_with($prelude, '@media') || str_starts_with($prelude, '@supports')) {
                $inner = self::block($body, $pattern, $keep);
                if (trim($inner) !== '') {
                    $out .= $prelude . '{' . $inner . "}\n";
                }
                continue;
            }
            if (str_starts_with($prelude, '@')) { // @keyframes, @font-face …: keep as they are
                $out .= $prelude . '{' . $body . "}\n";
                continue;
            }
            $live = array_filter(array_map('trim', explode(',', $prelude)), function (string $sel) use ($pattern, $keep) {
                preg_match_all($pattern, $sel, $m, PREG_SET_ORDER);
                foreach ($m as [, $prefix, $variant]) {
                    if (!in_array($variant, $keep[$prefix], true)) {
                        return false;
                    }
                }
                return $sel !== '';
            });
            if ($live) {
                $out .= implode(', ', $live) . '{' . trim($body) . "}\n";
            }
        }
        return $out;
    }
}
