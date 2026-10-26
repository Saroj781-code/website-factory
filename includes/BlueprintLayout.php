<?php
declare(strict_types=1);

/**
 * Suggested home-page section order for your own (database) blueprints of a business type — a one-time
 * "Use suggested layout" on the Blueprints page. Built-in blueprints already follow it in their JSON files.
 * Missing map / contact sections are copied from the Clinic blueprint; sections not in the list are turned off
 * (kept, so they can be turned on again).
 */
final class BlueprintLayout
{
    public const SUGGESTED = [
        // prices early, then map + contact (they were missing); home-service coverage and newsletter off by default
        'salon' => ['order' => ['hero', 'features', 'stats', 'pricing', 'before-after', 'team', 'testimonials', 'instagram', 'gallery', 'brands', 'video', 'timings', 'map', 'contact'],
                    'off'   => ['coverage', 'newsletter']],
    ];

    /** @return array{0: array, 1: string[]} [blueprint, what changed] — nothing changed = [] */
    public static function apply(array $bp): array
    {
        $plan = self::SUGGESTED[$bp['business_type'] ?? ''] ?? null;
        if (!$plan) {
            return [$bp, []];
        }
        $home = 0;
        foreach ($bp['pages'] as $i => $p) {
            if (($p['slug'] ?? '') === 'home') {
                $home = $i;
            }
        }
        $sections = $bp['pages'][$home]['sections'];
        $changes = [];
        $types = array_column($sections, 'type');
        $clinic = json_decode((string) @file_get_contents(APP_ROOT . '/blueprints/sites/clinic.json'), true);
        foreach (['map' => 'How to reach us', 'contact' => 'Book your visit'] as $type => $heading) {
            if (!in_array($type, $types, true) && in_array($type, $plan['order'], true)) {
                foreach ($clinic['pages'][0]['sections'] ?? [] as $s) {
                    if ($s['type'] === $type) {
                        $s['content']['heading'] = $heading;
                        $sections[] = $s;
                        $changes[] = "{$type} added";
                        break;
                    }
                }
            }
        }
        foreach ($sections as $k => $s) {
            if (in_array($s['type'], $plan['off'], true) && (int) $s['is_enabled'] === 1) {
                $sections[$k]['is_enabled'] = 0;
                $changes[] = "{$s['type']} turned off";
            }
        }
        $rank = array_flip($plan['order']);
        $before = array_column($sections, 'type');
        $indexed = array_map(null, array_keys($sections), $sections);
        usort($indexed, fn ($a, $b) => ($rank[$a[1]['type']] ?? 100 + $a[0]) <=> ($rank[$b[1]['type']] ?? 100 + $b[0]) ?: $a[0] <=> $b[0]);
        $sections = array_column($indexed, 1);
        if (array_column($sections, 'type') !== $before) {
            $changes[] = 'order: ' . implode(' › ', array_column(array_filter($sections, fn ($s) => (int) $s['is_enabled'] === 1), 'type'));
        }
        $bp['pages'][$home]['sections'] = array_values($sections);
        return [$bp, $changes];
    }
}
