<?php
declare(strict_types=1);

use Engine\DesignStyles;

/**
 * Applies a design style (design_styles/{key}) to a saved site: a version is saved first, then every
 * section whose type the style names gets the style's variant, the header and footer change, and —
 * when asked — the theme gets the style's recommended font pair. Content is never touched.
 * (The Design tab's Style dropdown will call this; the Style Gallery only previews.)
 */
final class SiteStyle
{
    /** @return array{version: int, sections: int, fonts: bool} */
    public static function apply(int $siteId, string $key, bool $fonts, ?int $adminId): array
    {
        $style = DesignStyles::get($key) ?? throw new InvalidArgumentException('Unknown design style.');
        $site = SiteRepository::find($siteId) ?? throw new InvalidArgumentException('Site not found.');

        $version = VersionRepository::save($siteId, 'Before design style: ' . $style['name'], $adminId);
        $changed = 0;
        DB::transaction(function () use ($site, $siteId, $style, $fonts, &$changed) {
            foreach (SectionRepository::forSite($siteId) as $section) {
                $v = DesignStyles::variantFor($style, (string) $section['type']);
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
        return ['version' => $version, 'sections' => $changed, 'fonts' => $fonts && $style['fonts'] !== ''];
    }
}
