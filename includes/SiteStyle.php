<?php
declare(strict_types=1);

use Engine\DesignStyles;

/**
 * Applies a design style (design_styles/{key}) to a saved site: a version is saved first, then every
 * section whose type the style names gets the style's variant, the header and footer change, and —
 * when asked — the theme gets the style's recommended font pair. Content is never touched.
 * Used by the Design tab, new sites from a blueprint, prospect demos (Style shuffle) and showcase demos.
 */
final class SiteStyle
{
    /**
     * @param string|null $hero    one of the style's hero options (Style shuffle); null = the style's own
     * @param bool        $version save a version first (not needed for a site made a moment ago)
     * @return array{version: int, sections: int, fonts: bool}
     */
    public static function apply(int $siteId, string $key, bool $fonts, ?int $adminId, ?string $hero = null, bool $version = true): array
    {
        $style = DesignStyles::get($key) ?? throw new InvalidArgumentException('Unknown design style.');
        $site = SiteRepository::find($siteId) ?? throw new InvalidArgumentException('Site not found.');

        $versionId = $version ? VersionRepository::save($siteId, 'Before design style: ' . $style['name'], $adminId) : 0;
        $changed = 0;
        DB::transaction(function () use ($site, $siteId, $style, $fonts, $hero, &$changed) {
            foreach (SectionRepository::forSite($siteId) as $section) {
                $v = DesignStyles::variantFor($style, (string) $section['type'], $hero);
                if ($v !== null && $v !== $section['variant']) {
                    SectionRepository::update((int) $section['id'], ['variant' => $v]);
                    $changed++;
                }
            }
            SiteRepository::saveSettings($siteId, DesignStyles::settingsWith(SiteRepository::settings($site), $style));
            if ($fonts) {
                SiteRepository::saveTheme($siteId, DesignStyles::themeWithFonts(SiteRepository::theme($site), $style));
            }
        });
        return ['version' => $versionId, 'sections' => $changed, 'fonts' => $fonts && $style['fonts'] !== ''];
    }

    /** "None": the style's own CSS layer goes; section variants, header, footer and fonts stay (a version is saved first). */
    public static function clear(int $siteId, ?int $adminId): int
    {
        $site = SiteRepository::find($siteId) ?? throw new InvalidArgumentException('Site not found.');
        $settings = SiteRepository::settings($site);
        if (!isset($settings['design_style'])) {
            return 0;
        }
        $versionId = VersionRepository::save($siteId, 'Before removing the design style', $adminId);
        unset($settings['design_style']);
        SiteRepository::saveSettings($siteId, $settings);
        return $versionId;
    }

    /** The style a site uses ('' = none). */
    public static function of(array $site): string
    {
        $key = (string) (SiteRepository::settings($site)['design_style'] ?? '');
        return DesignStyles::get($key) ? $key : '';
    }
}
