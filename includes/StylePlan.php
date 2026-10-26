<?php
declare(strict_types=1);

use Engine\DesignStyles;

/**
 * Which design styles suit a blueprint, and which one a new prospect demo gets (Style shuffle).
 *
 * A blueprint's "styles" list (first = its default style) comes from the blueprint itself; a blueprint
 * without one uses the list of its business type below. Only styles that suit the category are listed —
 * Playful never goes on a hospital.
 */
final class StylePlan
{
    public const BY_TYPE = [
        'hospital'   => ['split-story', 'swiss-minimal', 'editorial'],
        'clinic'     => ['swiss-minimal', 'split-story', 'bento'],
        'school'     => ['split-story', 'editorial', 'bento'],
        'playschool' => ['playful', 'photo-first'],
        'college'    => ['bento', 'split-story', 'bold-type'],
        'gym'        => ['bold-type', 'bento', 'photo-first'],
        'restaurant' => ['editorial', 'photo-first', 'bento'],
        'salon'      => ['editorial', 'photo-first', 'playful'],
        'shop'       => ['bento', 'playful', 'bold-type'],
        'isp'        => ['bento', 'bold-type', 'swiss-minimal'],
        'services'   => ['bold-type', 'swiss-minimal', 'bento'],
    ];

    /** The suitable styles of a blueprint, in order (first = default). Unknown keys are dropped. @return string[] */
    public static function forBlueprint(array $bp): array
    {
        $list = is_array($bp['styles'] ?? null) && $bp['styles'] ? $bp['styles'] : (self::BY_TYPE[$bp['business_type'] ?? ''] ?? []);
        return self::clean($list);
    }

    /** True when the blueprint carries its own list (not the fallback of its type). */
    public static function hasOwnList(array $bp): bool
    {
        return is_array($bp['styles'] ?? null) && self::clean($bp['styles']) !== [];
    }

    public static function defaultFor(array $bp): string
    {
        return self::forBlueprint($bp)[0] ?? '';
    }

    /** @return string[] existing style keys, each once */
    public static function clean(array $list): array
    {
        return array_values(array_unique(array_filter(array_map('strval', $list), fn ($k) => DesignStyles::get($k) !== null)));
    }

    /**
     * Style shuffle for a new demo: a style from the blueprint's list that differs from the last demo of the
     * same city and blueprint (and is the least used there), and the hero option least used there.
     * @param array $history earlier demos of that city + blueprint, oldest first: [['style' => key, 'hero' => vN], …]
     * @return array{style: string, hero: string|null}
     */
    public static function pick(array $suitable, array $history): array
    {
        if (!$suitable) {
            return ['style' => '', 'hero' => null];
        }
        $last = $history ? (string) end($history)['style'] : '';
        $candidates = count($suitable) > 1 ? array_values(array_diff($suitable, [$last])) : $suitable;
        $uses = array_count_values(array_map(fn ($h) => (string) $h['style'], $history));
        usort($candidates, fn ($a, $b) => ($uses[$a] ?? 0) <=> ($uses[$b] ?? 0) ?: array_search($a, $suitable, true) <=> array_search($b, $suitable, true));
        $style = $candidates[0];

        $heroes = DesignStyles::get($style)['heroes'] ?? [];
        $heroUses = array_count_values(array_map(fn ($h) => (string) $h['hero'], $history));
        $lastHero = $history ? (string) end($history)['hero'] : '';
        usort($heroes, fn ($a, $b) => (($a === $lastHero) <=> ($b === $lastHero)) ?: (($heroUses[$a] ?? 0) <=> ($heroUses[$b] ?? 0)) ?: 0);
        return ['style' => $style, 'hero' => $heroes[0] ?? null];
    }

    /**
     * Earlier demos of a city + blueprint, oldest first, read from the demo sites themselves.
     * @param array $prospects rows with site_id, city, blueprint_key (ProspectDemo::withDemo())
     */
    public static function history(array $prospects, string $city, string $blueprintKey, int $exceptSiteId = 0): array
    {
        $norm = fn (string $c) => mb_strtolower(trim($c));
        $rows = array_filter($prospects, fn ($p) => (int) $p['site_id'] > 0 && (int) $p['site_id'] !== $exceptSiteId
            && $norm((string) $p['city']) === $norm($city) && (string) $p['blueprint_key'] === $blueprintKey);
        usort($rows, fn ($a, $b) => (int) $a['site_id'] <=> (int) $b['site_id']);
        $out = [];
        foreach ($rows as $p) {
            $site = SiteRepository::find((int) $p['site_id']);
            if (!$site) {
                continue;
            }
            $hero = '';
            foreach (SectionRepository::forSite((int) $site['id']) as $s) {
                if ($s['type'] === 'hero') {
                    $hero = (string) $s['variant'];
                    break;
                }
            }
            $out[] = ['style' => SiteStyle::of($site), 'hero' => $hero];
        }
        return $out;
    }
}
