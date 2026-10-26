<?php
declare(strict_types=1);

/**
 * Where blueprints live:
 *   built-in  blueprints/sites/{slug}.json   (in git, read-only)        key "file:{slug}"
 *   saved     presets table, data_json                                    key "db:{id}"
 */
final class BlueprintRepository
{
    private const DIR = '/blueprints/sites';

    /**
     * Every blueprint, built-in first, without the heavy content.
     * @return array<int, array{key: string, name: string, business_type: string, website_type: string, region: string, system: bool, pages: int, sections: int, items: int, created: string}>
     */
    public static function all(): array
    {
        $out = [];
        foreach (glob(APP_ROOT . self::DIR . '/*.json') ?: [] as $file) {
            $bp = json_decode((string) file_get_contents($file), true);
            if (is_array($bp) && (int) ($bp['format'] ?? 0) === Blueprint::FORMAT) {
                $out[] = self::summary('file:' . basename($file, '.json'), $bp, true);
            }
        }
        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        foreach (DB::all('SELECT id, name, data_json, created_at FROM presets ORDER BY name, id') as $row) {
            $bp = json_decode((string) $row['data_json'], true);
            if (is_array($bp) && (int) ($bp['format'] ?? 0) === Blueprint::FORMAT) {
                $bp['name'] = (string) $row['name'];
                $out[] = self::summary('db:' . (int) $row['id'], $bp, false);
            }
        }
        return $out;
    }

    /** Options for the New site form: key => "Name (Restaurant / Cafe)". */
    public static function options(): array
    {
        $out = [];
        foreach (self::all() as $b) {
            $out[$b['system'] ? 'Built-in' : 'My blueprints'][$b['key']] = $b['name'] . ' — ' . Options::label(Options::BUSINESS_TYPES, $b['business_type']);
        }
        return $out;
    }

    public static function find(string $key): ?array
    {
        if (preg_match('/^file:([a-z0-9-]{1,60})$/', $key, $m)) {
            $file = APP_ROOT . self::DIR . '/' . $m[1] . '.json';
            $bp = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        } elseif (preg_match('/^db:(\d+)$/', $key, $m)) {
            $row = DB::one('SELECT name, data_json FROM presets WHERE id = ?', [(int) $m[1]]);
            $bp = $row ? json_decode((string) $row['data_json'], true) : null;
            if (is_array($bp)) {
                $bp['name'] = (string) $row['name'];
            }
        } else {
            return null;
        }
        return is_array($bp) && (int) ($bp['format'] ?? 0) === Blueprint::FORMAT ? $bp : null;
    }

    /** @return string key of the new blueprint */
    public static function create(array $blueprint): string
    {
        $id = DB::insert('presets', [
            'business_type' => (string) $blueprint['business_type'],
            'name'          => mb_substr((string) $blueprint['name'], 0, 100),
            'description'   => null,
            'data_json'     => json_encode($blueprint, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        return 'db:' . $id;
    }

    /** Replaces the data of one of your own (database) blueprints; the name stays. */
    public static function saveData(string $key, array $blueprint): bool
    {
        return (bool) preg_match('/^db:(\d+)$/', $key, $m)
            && DB::update('presets', ['data_json' => json_encode($blueprint, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)], ['id' => (int) $m[1]]) >= 0;
    }

    public static function rename(string $key, string $name): bool
    {
        return (bool) preg_match('/^db:(\d+)$/', $key, $m) && DB::update('presets', ['name' => mb_substr($name, 0, 100)], ['id' => (int) $m[1]]) >= 0;
    }

    public static function delete(string $key): bool
    {
        return (bool) preg_match('/^db:(\d+)$/', $key, $m) && DB::delete('presets', ['id' => (int) $m[1]]) > 0;
    }

    public static function isSystem(string $key): bool
    {
        return str_starts_with($key, 'file:');
    }

    /** Sites made from a blueprint (their settings remember its key). */
    public static function usage(string $key): int
    {
        return (int) DB::value('SELECT COUNT(*) FROM sites WHERE JSON_UNQUOTE(JSON_EXTRACT(settings_json, \'$.blueprint.key\')) = ?', [$key]);
    }

    private static function summary(string $key, array $bp, bool $system): array
    {
        return [
            'key'           => $key,
            'name'          => (string) ($bp['name'] ?? $key),
            'business_type' => (string) ($bp['business_type'] ?? ''),
            'website_type'  => (string) ($bp['website_type'] ?? ''),
            'region'        => (string) ($bp['region'] ?? Engine\Region::DEFAULT),
            'system'        => $system,
            'pages'         => count($bp['pages'] ?? []),
            'sections'      => array_sum(array_map(fn ($p) => count($p['sections'] ?? []), $bp['pages'] ?? [])),
            'items'         => count($bp['items'] ?? []),
            'created'       => (string) ($bp['created'] ?? ''),
        ];
    }
}
