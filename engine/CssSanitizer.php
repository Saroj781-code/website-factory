<?php
declare(strict_types=1);

namespace Engine;

/**
 * Makes admin-written CSS safe to inline in a <style> tag, and can scope it to
 * one element (sections: every selector is prefixed with the section's selector).
 */
final class CssSanitizer
{
    public const MAX_LENGTH = 20000;

    /** Removes anything that could break out of <style> or run script. */
    public static function clean(string $css): string
    {
        $css = substr(str_replace("\0", '', $css), 0, self::MAX_LENGTH);
        // No markup at all: whole tags (and their script content) go, then any stray "<".
        $css = preg_replace('#<\s*script\b.*?(<\s*/\s*script\s*>|$)#is', '', $css) ?? '';
        $css = preg_replace('#<[^>]*>#', '', $css) ?? '';
        $css = str_replace(['<!--', '-->', '<'], '', $css); // ">" stays: it is the CSS child combinator
        $css = preg_replace('/@import[^;]*;?/i', '', $css) ?? '';
        $css = preg_replace('/@charset[^;]*;?/i', '', $css) ?? '';
        // url(): https, site-relative or plain relative paths only.
        $css = preg_replace_callback('/url\(\s*([\'"]?)(.*?)\1\s*\)/i', function (array $m): string {
            $u = trim($m[2]);
            return preg_match('#^(https://|/(?!/)|[a-z0-9_.][a-z0-9_./-]*$)#i', $u)
                ? 'url("' . str_replace(['"', '\\', '(', ')'], '', $u) . '")'
                : 'none';
        }, $css) ?? '';
        $css = preg_replace('/expression\s*\(|behaviou?r\s*:|-moz-binding|javascript\s*:|vbscript\s*:/i', '/*blocked*/', $css) ?? '';
        return trim($css);
    }

    /**
     * Prefix every selector with $scope. ":root", "html", "body" and "&" become the scope itself.
     * @media / @supports blocks are scoped recursively; @keyframes / @font-face are left alone.
     */
    public static function scope(string $css, string $scope): string
    {
        $css = self::clean($css);
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? '';
        return trim(self::scopeBlock($css, $scope));
    }

    private static function scopeBlock(string $css, string $scope): string
    {
        $out = '';
        $len = strlen($css);
        $i = 0;
        while ($i < $len) {
            $open = strpos($css, '{', $i);
            if ($open === false) {
                break;
            }
            $prelude = trim(substr($css, $i, $open - $i));
            // find the matching close brace
            $depth = 1;
            $j = $open + 1;
            while ($j < $len && $depth > 0) {
                if ($css[$j] === '{') $depth++;
                elseif ($css[$j] === '}') $depth--;
                $j++;
            }
            $body = substr($css, $open + 1, $j - $open - 2);
            $i = $j;

            if ($prelude === '') {
                continue;
            }
            if (preg_match('/^@(media|supports|container)\b/i', $prelude)) {
                $out .= $prelude . '{' . self::scopeBlock($body, $scope) . "}\n";
            } elseif (str_starts_with($prelude, '@')) {
                $out .= $prelude . '{' . $body . "}\n"; // @keyframes, @font-face …
            } else {
                $selectors = array_map(function (string $sel) use ($scope): string {
                    $sel = trim($sel);
                    if ($sel === '' || preg_match('/^(:root|html|body|&)$/i', $sel)) {
                        return $scope;
                    }
                    $sel = preg_replace('/^(:root|html|body|&)\b\s*/i', '', $sel) ?? $sel;
                    return $scope . ' ' . $sel;
                }, explode(',', $prelude));
                $out .= implode(', ', $selectors) . '{' . trim($body) . "}\n";
            }
        }
        return $out;
    }
}
