<?php
declare(strict_types=1);

namespace Engine;

/**
 * Self-hosted fonts from assets/fonts/fonts.json (written by tools/fetch-fonts.php)
 * plus per-site custom woff2 uploads. Builds font-family stacks and @font-face
 * rules for exactly the fonts, weights and scripts a page uses.
 */
final class FontLibrary
{
    public const SCRIPT_FONTS = ['devanagari', 'oriya', 'arabic'];

    /**
     * Characters left out of a subset's unicode-range. The rupee sign is in the Devanagari and
     * Odia ranges: every page with a price would otherwise download a ~100 KB Hindi font just for
     * "₹" (the Latin fonts' own latin-ext file or the system font draws it instead).
     */
    private const RANGE_SKIP = ['devanagari' => ['U+20A8', 'U+20B9'], 'oriya' => ['U+20B9']];

    private static ?self $instance = null;
    private array $manifest;

    public function __construct(string $fontsDir)
    {
        $file = $fontsDir . '/fonts.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $this->manifest = is_array($data) ? $data : ['families' => [], 'pairs' => [], 'ranges' => []];
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(APP_ROOT . '/assets/fonts');
    }

    /** Latin families selectable as heading/body font. @return array<string,string> id => name */
    public function selectable(): array
    {
        $out = [];
        foreach ($this->manifest['families'] as $id => $f) {
            if (array_intersect($f['subsets'], ['latin'])) {
                $out[$id] = $f['name'];
            }
        }
        asort($out);
        return $out;
    }

    /** @return array<string, array{label:string, heading:string, body:string}> */
    public function pairs(): array
    {
        return $this->manifest['pairs'];
    }

    public function has(string $id): bool
    {
        return isset($this->manifest['families'][$id]);
    }

    public function name(string $id, array $customFonts = []): string
    {
        foreach ($customFonts as $cf) {
            if ($cf['id'] === $id) {
                return $cf['name'];
            }
        }
        return $this->manifest['families'][$id]['name'] ?? $id;
    }

    /**
     * font-family value: the font, then the Indian-script fallbacks (only used for
     * those characters thanks to unicode-range), then a system stack.
     */
    public function stack(string $id, string $devanagari = 'mukta', array $customFonts = []): string
    {
        $category = $this->manifest['families'][$id]['category'] ?? 'sans';
        $generic = $category === 'serif'
            ? "Georgia, 'Times New Roman', serif"
            : "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif";
        $names = [$this->name($id, $customFonts), $this->name($devanagari), $this->name('noto-sans-oriya'), $this->name('tajawal')];
        return implode(', ', array_map(fn ($n) => "'" . str_replace("'", '', $n) . "'", array_unique($names))) . ', ' . $generic;
    }

    /**
     * @font-face rules.
     * @param array<string,int[]> $uses     font id => weights wanted (nearest available is used)
     * @param string[]            $scripts  scripts present on the page (devanagari, oriya)
     * @param callable(string):string $url  maps "assets/fonts/…" to a URL
     */
    public function css(array $uses, array $scripts, string $devanagari, callable $url, array $customFonts = []): string
    {
        $weights = array_values(array_unique(array_merge(...array_values($uses ?: [[400]]))));
        if (in_array('devanagari', $scripts, true)) {
            $uses[$devanagari] = $weights;
        }
        if (in_array('oriya', $scripts, true)) {
            $uses['noto-sans-oriya'] = $weights;
        }
        if (in_array('arabic', $scripts, true)) {
            $uses['tajawal'] = $weights;
        }

        $css = '';
        foreach ($uses as $id => $wanted) {
            $custom = null;
            foreach ($customFonts as $cf) {
                if ($cf['id'] === $id) {
                    $custom = $cf;
                }
            }
            if ($custom !== null) {
                $css .= sprintf(
                    "@font-face{font-family:'%s';font-style:normal;font-weight:100 900;font-display:swap;src:url('%s') format('woff2');}\n",
                    str_replace("'", '', $custom['name']),
                    $url($custom['file'])
                );
                continue;
            }
            $family = $this->manifest['families'][$id] ?? null;
            if ($family === null) {
                continue;
            }
            $done = [];
            foreach ($wanted as $w) {
                $weight = $this->nearest($family['weights'], (int) $w);
                if (isset($done[$weight])) {
                    continue;
                }
                $done[$weight] = true;
                foreach ($family['files'][$weight] ?? [] as $subset => $file) {
                    $css .= sprintf(
                        "@font-face{font-family:'%s';font-style:normal;font-weight:%d;font-display:swap;src:url('%s') format('woff2');unicode-range:%s;}\n",
                        $family['name'],
                        $weight,
                        $url('assets/fonts/' . $file),
                        $this->range((string) $subset)
                    );
                }
            }
        }
        return $css;
    }

    /**
     * The one or two font files needed for the first screen (heading weight of the heading
     * font, regular body weight), latin subset — for <link rel="preload">. Without it the
     * browser only finds fonts after styling the page, which delays the first paint.
     * @param array{0:string,1:int} $heading [font id, weight]
     * @param array{0:string,1:int} $body    [font id, weight]
     * @return string[] URLs
     */
    public function preloads(array $heading, array $body, callable $url, array $customFonts = []): array
    {
        $out = [];
        foreach ([$heading, $body] as [$id, $weight]) {
            foreach ($customFonts as $cf) {
                if ($cf['id'] === $id) {
                    $out[] = $url($cf['file']);
                    continue 2;
                }
            }
            $family = $this->manifest['families'][$id] ?? null;
            $file = $family ? ($family['files'][$this->nearest($family['weights'], $weight)]['latin'] ?? null) : null;
            if ($file !== null) {
                $out[] = $url('assets/fonts/' . $file);
            }
        }
        return array_values(array_unique($out));
    }

    private function range(string $subset): string
    {
        $range = (string) ($this->manifest['ranges'][$subset] ?? 'U+0000-FFFF');
        if (isset(self::RANGE_SKIP[$subset])) {
            $parts = array_diff(array_map('trim', explode(',', $range)), self::RANGE_SKIP[$subset]);
            $range = implode(', ', $parts);
        }
        return $range;
    }

    /** Which non-Latin scripts (Hindi, Odia, Arabic) appear in $text. @return string[] */
    public static function detectScripts(string $text): array
    {
        $found = [];
        if (preg_match('/[\x{0900}-\x{097F}]/u', $text)) {
            $found[] = 'devanagari';
        }
        if (preg_match('/[\x{0B00}-\x{0B7F}]/u', $text)) {
            $found[] = 'oriya';
        }
        if (preg_match('/[\x{0600}-\x{06FF}]/u', $text)) {
            $found[] = 'arabic';
        }
        return $found;
    }

    private function nearest(array $available, int $weight): int
    {
        usort($available, fn ($a, $b) => abs($a - $weight) <=> abs($b - $weight) ?: $b <=> $a);
        return (int) ($available[0] ?? 400);
    }
}
