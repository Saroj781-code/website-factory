<?php
declare(strict_types=1);

/**
 * Placeholder people left in team and review sections ("Trainer name 1", "Doctor name 2", "Customer name",
 * a bare "Team member") — never in public. Used by the showcase dressing and export check, the publish
 * checklist, and the Blueprints page's one-time "Use sample names" action.
 */
final class SamplePeople
{
    /** Made-up initials + surname, always marked "(Sample)". Doctors keep the names they always had. */
    private const NAMES = ['A. Das', 'R. Nayak', 'S. Patra', 'M. Sahu', 'P. Mishra', 'K. Behera'];
    private const DOCTORS = ['R. Sharma', 'P. Mohanty', 'S. Rath', 'A. Kumar', 'S. Mishra', 'P. Das'];

    /** "<Word> name", "<Word> name 3", "Team member" — the whole name and nothing else. */
    public static function isPlaceholder(string $name): bool
    {
        return (bool) preg_match('/^\s*(?:\p{L}+ name(?: \d+)?|team member)\s*$/iu', $name);
    }

    /** For built HTML: "Trainer name 1", "Customer name", a person card that only says "Team member". */
    public const HTML_PATTERN = '\b[A-Za-z]+ name \d+\b|Customer name|>\s*Team member\s*<';

    /**
     * Team / testimonial items with every placeholder person replaced by a marked sample.
     * Reviews also get "Sample:" in front and lose a Google / Facebook source.
     */
    public static function fixItems(array $items, string $type): array
    {
        $n = 0;
        foreach ($items as $i => $it) {
            if (!is_array($it) || !self::isPlaceholder((string) ($it['name'] ?? ''))) {
                continue;
            }
            $name = trim((string) $it['name']);
            if ($type === 'testimonials') {
                $it['name'] = 'Customer (Sample)';
                $text = (string) ($it['text'] ?? '');
                $it['text'] = str_starts_with($text, 'Sample:') ? $text : 'Sample: ' . $text;
                $it['review_source'] = 'other';
            } else {
                $k = $n % count(self::NAMES);
                $it['name'] = match (true) {
                    (bool) preg_match('/^doctor/i', $name) => 'Dr. ' . self::DOCTORS[$k],
                    (bool) preg_match('/^(trainer|coach)/i', $name) => 'Coach ' . self::NAMES[$k],
                    default => self::NAMES[$k],
                } . ' (Sample)';
            }
            $items[$i] = $it;
            $n++;
        }
        return $items;
    }

    /** Placeholder people on a site's sections (rows with content_json and page_title). @return string[] "Page: name" */
    public static function inSections(array $sections): array
    {
        $found = [];
        foreach ($sections as $s) {
            if (!in_array($s['type'], ['team', 'testimonials'], true)) {
                continue;
            }
            $c = json_decode((string) ($s['content_json'] ?? ''), true) ?: [];
            foreach ((array) ($c['items'] ?? []) as $it) {
                if (is_array($it) && self::isPlaceholder((string) ($it['name'] ?? ''))) {
                    $found[] = ($s['page_title'] ?? '') . ': “' . trim((string) $it['name']) . '”';
                }
            }
        }
        return array_values(array_unique($found));
    }

    /** Replaces placeholder people in a saved site's team and review sections. @return int people replaced */
    public static function fixSite(int $siteId): int
    {
        $count = 0;
        foreach (SectionRepository::forSite($siteId) as $s) {
            if (!in_array($s['type'], ['team', 'testimonials'], true)) {
                continue;
            }
            $c = SectionRepository::content($s);
            if (!is_array($c['items'] ?? null)) {
                continue;
            }
            $fixed = self::fixItems($c['items'], $s['type']);
            if ($fixed !== $c['items']) {
                $count += count(array_filter($c['items'], fn ($it) => is_array($it) && self::isPlaceholder((string) ($it['name'] ?? ''))));
                SectionRepository::saveContent((int) $s['id'], ['items' => $fixed] + $c);
            }
        }
        return $count;
    }

    /** A blueprint with its placeholder people replaced. @return array{0: array, 1: int} [blueprint, how many] */
    public static function fixBlueprint(array $bp): array
    {
        $count = 0;
        foreach ($bp['pages'] ?? [] as $p => $page) {
            foreach ($page['sections'] ?? [] as $s => $section) {
                $items = $section['content']['items'] ?? null;
                if (!in_array($section['type'] ?? '', ['team', 'testimonials'], true) || !is_array($items)) {
                    continue;
                }
                $fixed = self::fixItems($items, $section['type']);
                if ($fixed !== $items) {
                    $count += count(array_filter($items, fn ($it) => is_array($it) && self::isPlaceholder((string) ($it['name'] ?? ''))));
                    $bp['pages'][$p]['sections'][$s]['content']['items'] = $fixed;
                }
            }
        }
        return [$bp, $count];
    }
}
