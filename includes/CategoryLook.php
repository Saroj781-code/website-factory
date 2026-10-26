<?php
declare(strict_types=1);

use Engine\DesignStyles;
use Engine\ThemeCompiler;

/**
 * Category looks: a palette (themes/palettes.json entries with a "category") plus its font pair and the
 * design style it suits. A category's first palette is its default; the others are alternates.
 *
 *   {"id": "salon-rose-blush", "name": "Rose Blush", "primary": …, "secondary": …, "accent": …,
 *    "category": "salon", "background": "tint", "fonts": "playfair-lato", "style": "editorial"}
 *
 * A blueprint may list its own palette ids ("palettes", first = default); otherwise those of its business type.
 * The look's font pair is final: a style's recommended fonts are used only on sites without a look.
 */
final class CategoryLook
{
    /** Name / category words that pick another default palette of the same business type. */
    private const KEYWORDS = [
        'salon'  => [['/\b(barber|gents|men\'?s salon|mens salon|hair ?cut)/i', 'salon-unisex-premium']],
        'clinic' => [['/\b(ayurved|homeopath|homoeopath|physiotherap)/i', 'clinic-ayurveda-green']],
    ];

    /** @return array<string, array> id => palette (only category palettes) */
    public static function all(): array
    {
        static $all = null;
        if ($all === null) {
            $all = [];
            foreach (ThemeCompiler::instance()->palettes() as $p) {
                if (isset($p['id'], $p['category']) && is_string($p['id']) && preg_match('/^[a-z0-9-]{3,60}$/', $p['id'])) {
                    $all[$p['id']] = $p;
                }
            }
        }
        return $all;
    }

    public static function get(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** Palette ids of a business type, in file order (first = default). @return string[] */
    public static function forType(string $type): array
    {
        return array_keys(array_filter(self::all(), fn ($p) => $p['category'] === $type));
    }

    /** A blueprint's palettes (its own list, else its type's). @return string[] */
    public static function forBlueprint(array $bp): array
    {
        $own = self::clean((array) ($bp['palettes'] ?? []));
        return $own ?: self::forType((string) ($bp['business_type'] ?? ''));
    }

    /** @return string[] existing palette ids, each once */
    public static function clean(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('strval', $ids), fn ($id) => self::get($id) !== null)));
    }

    /** The default palette for a business of a blueprint: a keyword in its name or category may pick an alternate. */
    public static function defaultFor(array $bp, string $name = '', string $category = ''): string
    {
        $list = self::forBlueprint($bp);
        $text = trim($name . ' ' . $category);
        foreach (self::KEYWORDS[$bp['business_type'] ?? ''] ?? [] as [$pattern, $id]) {
            if ($text !== '' && preg_match($pattern, $text) && in_array($id, $list, true)) {
                return $id;
            }
        }
        return $list[0] ?? '';
    }

    /** A theme (sites.theme_json decoded) with the palette's colours, background and font pair. */
    public static function themeWith(array $theme, array $palette): array
    {
        $theme['colors'] = ['primary' => $palette['primary'], 'secondary' => $palette['secondary'], 'accent' => $palette['accent']]
            + (is_array($theme['colors'] ?? null) ? $theme['colors'] : []);
        $theme['colors']['primary'] = $palette['primary'];
        $theme['colors']['secondary'] = $palette['secondary'];
        $theme['colors']['accent'] = $palette['accent'];
        $theme['choices'] = is_array($theme['choices'] ?? null) ? $theme['choices'] : [];
        if (in_array($palette['background'] ?? '', ['light', 'tint'], true)) {
            $theme['choices']['background'] = $palette['background'];
        }
        if (($palette['fonts'] ?? '') !== '' && isset(Engine\FontLibrary::instance()->pairs()[$palette['fonts']])) {
            $theme['choices']['font_pair'] = $palette['fonts'];
        }
        return $theme;
    }

    /**
     * The whole look on a saved site: the palette's design style (layouts, header, footer — not its fonts),
     * then the palette's colours, background and font pair. A version is saved first unless $version is false.
     * @param string|null $style a style instead of the palette's own (Style shuffle); '' = keep the site's layouts
     * @return array{palette: string, style: string}
     */
    public static function apply(int $siteId, string $paletteId, ?int $adminId, bool $version = true, ?string $style = null, ?string $hero = null): array
    {
        $palette = self::get($paletteId) ?? throw new InvalidArgumentException('Unknown palette.');
        $style ??= (string) ($palette['style'] ?? '');
        if ($style !== '' && DesignStyles::get($style)) {
            SiteStyle::apply($siteId, $style, false, $adminId, $hero, $version);
            $version = false; // one version is enough
        } else {
            $style = '';
        }
        if ($version) {
            VersionRepository::save($siteId, 'Before category look: ' . $palette['name'], $adminId);
        }
        $site = SiteRepository::find($siteId) ?? throw new InvalidArgumentException('Site not found.');
        SiteRepository::saveTheme($siteId, self::themeWith(SiteRepository::theme($site), $palette));
        $settings = SiteRepository::settings($site);
        $settings['palette'] = $paletteId;
        SiteRepository::saveSettings($siteId, $settings);
        return ['palette' => $paletteId, 'style' => $style];
    }

    /** The palette a site uses ('' = none). */
    public static function of(array $site): string
    {
        $id = (string) (SiteRepository::settings($site)['palette'] ?? '');
        return self::get($id) ? $id : '';
    }
}
