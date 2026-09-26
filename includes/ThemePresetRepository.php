<?php
declare(strict_types=1);

/**
 * User-saved theme presets ("Save as Preset"), table theme_presets (migration 002).
 * A site uses one via theme_json.preset = "custom-{id}".
 * If migration 002 has not been run yet, reads return nothing and available() is false.
 */
final class ThemePresetRepository
{
    private static ?bool $available = null;

    public static function available(): bool
    {
        if (self::$available === null) {
            try {
                DB::value('SELECT 1 FROM theme_presets LIMIT 1');
                self::$available = true;
            } catch (PDOException) {
                self::$available = false;
            }
        }
        return self::$available;
    }

    /** @return array<int, array> newest first, with decoded theme/settings */
    public static function all(): array
    {
        if (!self::available()) {
            return [];
        }
        return array_map([self::class, 'decode'], DB::all('SELECT * FROM theme_presets ORDER BY name'));
    }

    public static function find(int $id): ?array
    {
        if (!self::available()) {
            return null;
        }
        $row = DB::one('SELECT * FROM theme_presets WHERE id = ?', [$id]);
        return $row ? self::decode($row) : null;
    }

    /** @return int new id */
    public static function create(string $name, string $basePreset, array $theme, array $settings, int $sourceSiteId): int
    {
        $base = slugify($name, 80) ?: 'preset';
        $slug = $base;
        for ($n = 2; DB::value('SELECT 1 FROM theme_presets WHERE slug = ?', [$slug]); $n++) {
            $slug = "{$base}-{$n}";
        }
        return DB::insert('theme_presets', [
            'name'           => $name,
            'slug'           => $slug,
            'base_preset'    => $basePreset,
            'theme_json'     => json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'settings_json'  => json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'source_site_id' => $sourceSiteId,
        ]);
    }

    /** Sites whose theme uses this preset. */
    public static function usage(int $id): int
    {
        return (int) DB::value(
            "SELECT COUNT(*) FROM sites WHERE JSON_UNQUOTE(JSON_EXTRACT(theme_json, '$.preset')) = ?",
            ['custom-' . $id]
        );
    }

    public static function delete(int $id): void
    {
        DB::delete('theme_presets', ['id' => $id]);
    }

    /**
     * The preset layer ThemeCompiler::resolve() needs when a theme uses "custom-N",
     * or null for system presets (and for a deleted custom preset, which then
     * falls back to the default preset).
     */
    public static function layerFor(array $theme): ?array
    {
        $preset = (string) ($theme['preset'] ?? '');
        if (!preg_match('/^custom-(\d+)$/', $preset, $m) || !($row = self::find((int) $m[1]))) {
            return null;
        }
        return [
            'name'        => $row['name'],
            'base_preset' => $row['base_preset'],
            'theme'       => $row['theme'],
            'header'      => (string) ($row['settings']['header'] ?? ''),
            'footer'      => (string) ($row['settings']['footer'] ?? ''),
        ];
    }

    private static function decode(array $row): array
    {
        $row['theme'] = json_decode((string) $row['theme_json'], true) ?: [];
        $row['settings'] = json_decode((string) ($row['settings_json'] ?? ''), true) ?: [];
        return $row;
    }
}
