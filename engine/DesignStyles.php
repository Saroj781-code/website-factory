<?php
declare(strict_types=1);

namespace Engine;

/**
 * Design styles: whole layout families (Editorial, Bento …), separate from the theme preset.
 * The preset gives colours and fonts; a style gives the structure — which variant every section
 * type uses, the header and footer, spacing rhythm, type scale, decorations, image treatment.
 *
 *   design_styles/{key}/style.json
 *     { "name", "description", "fonts": "<font pair id>",
 *       "header": "v5", "footer": "v1", "heroes": ["v9", "v1"],
 *       "sections": { "hero": "v9", "services": "v3", … } }
 *   design_styles/{key}/style.css   rules under body.ds-{key} (decorations, rhythm, scale)
 *
 * A section type the style does not name keeps its variant. Content is never touched:
 * every variant reads the same fields (fields of other variants are kept when saved).
 */
final class DesignStyles
{
    private static ?array $all = null;

    /** @return array<string, array{key: string, name: string, description: string, fonts: string, header: string, footer: string, sections: array<string, string>}> */
    public static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        self::$all = [];
        foreach (glob(APP_ROOT . '/design_styles/*/style.json') ?: [] as $file) {
            $key = basename(dirname($file));
            $j = json_decode((string) file_get_contents($file), true);
            if (!preg_match('/^[a-z0-9-]{2,30}$/', $key) || !is_array($j)) {
                continue;
            }
            self::$all[$key] = [
                'key' => $key, 'name' => (string) ($j['name'] ?? $key), 'description' => (string) ($j['description'] ?? ''),
                'fonts' => (string) ($j['fonts'] ?? ''), 'header' => (string) ($j['header'] ?? ''), 'footer' => (string) ($j['footer'] ?? ''),
                'sort' => (int) ($j['sort'] ?? 99),
                // hero options for variety (Style shuffle); the first is the style's own hero
                'heroes' => array_values(array_unique(array_filter(array_merge([(string) ($j['sections']['hero'] ?? '')], (array) ($j['heroes'] ?? [])), fn ($v) => is_string($v) && preg_match('/^v\d{1,2}$/', $v)))),
                'sections' => array_filter((array) ($j['sections'] ?? []), fn ($v, $k) => is_string($k) && is_string($v) && preg_match('/^v\d{1,2}$/', $v), ARRAY_FILTER_USE_BOTH),
            ];
        }
        uasort(self::$all, fn ($a, $b) => $a['sort'] <=> $b['sort']);
        return self::$all;
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /** The style's CSS (scoped to body.ds-{key}); '' for no style. */
    public static function css(string $key): string
    {
        return self::get($key) ? (string) @file_get_contents(APP_ROOT . '/design_styles/' . $key . '/style.css') : '';
    }

    /** The variant the style gives a section type, when that variant exists; null = keep the section's own. $hero: one of the style's hero options instead of its first. */
    public static function variantFor(array $style, string $type, ?string $hero = null): ?string
    {
        $v = $type === 'hero' && $hero !== null && in_array($hero, $style['heroes'], true) ? $hero : ($style['sections'][$type] ?? null);
        return $v !== null && SectionRegistry::instance()->hasVariant($type, $v) ? $v : null;
    }

    /**
     * A site's settings with a style applied (header / footer variants, the style key).
     * @param array $settings sites.settings_json decoded
     */
    public static function settingsWith(array $settings, array $style): array
    {
        $layouts = LayoutRegistry::instance();
        foreach (['header', 'footer'] as $part) {
            if ($style[$part] !== '' && $layouts->hasVariant($part, $style[$part])) {
                $settings[$part] = ['variant' => $style[$part]] + (is_array($settings[$part] ?? null) ? $settings[$part] : []);
                $settings[$part]['variant'] = $style[$part];
            }
        }
        $settings['design_style'] = $style['key'];
        return $settings;
    }

    /** A theme (sites.theme_json decoded) with the style's recommended font pair. */
    public static function themeWithFonts(array $theme, array $style): array
    {
        if ($style['fonts'] !== '') {
            $theme['choices'] = (is_array($theme['choices'] ?? null) ? $theme['choices'] : []);
            $theme['choices']['font_pair'] = $style['fonts'];
        }
        return $theme;
    }

    /**
     * Render data (Blueprint::renderData / ExportRepository::data shape) with a style applied in memory —
     * for previews. Nothing is saved.
     */
    public static function applyToData(array $data, string $key, bool $fonts = true, ?string $hero = null): array
    {
        $style = self::get($key);
        if (!$style) {
            return $data;
        }
        $site = $data['site'];
        $settings = json_decode((string) ($site['settings_json'] ?? ''), true) ?: [];
        $site['settings_json'] = json_encode(self::settingsWith($settings, $style), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($fonts) {
            $theme = json_decode((string) ($site['theme_json'] ?? ''), true) ?: [];
            $site['theme_json'] = json_encode(self::themeWithFonts($theme, $style), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $data['site'] = $site;
        foreach ($data['sections'] as $pageId => $rows) {
            foreach ($rows as $i => $row) {
                if (($v = self::variantFor($style, (string) $row['type'], $hero)) !== null) {
                    $data['sections'][$pageId][$i]['variant'] = $v;
                }
            }
        }
        return $data;
    }
}
