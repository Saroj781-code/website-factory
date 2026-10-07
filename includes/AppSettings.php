<?php
declare(strict_types=1);

/** Settings of the admin panel itself (app_settings table, one JSON value per name). */
final class AppSettings
{
    /** @var array<string, mixed> */
    private static array $cache = [];

    public static function ready(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { // a plain SELECT, not SHOW COLUMNS / information_schema
                DB::all('SELECT name FROM app_settings LIMIT 0');
                $ready = true;
            } catch (PDOException $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    public static function get(string $name, mixed $default = null): mixed
    {
        if (!array_key_exists($name, self::$cache)) {
            $row = self::ready() ? DB::one('SELECT value_json FROM app_settings WHERE name = ?', [$name]) : null;
            self::$cache[$name] = $row ? json_decode((string) $row['value_json'], true) : null;
        }
        return self::$cache[$name] ?? $default;
    }

    public static function set(string $name, mixed $value): void
    {
        DB::run(
            'INSERT INTO app_settings (name, value_json) VALUES (?, ?) ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)',
            [$name, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
        );
        self::$cache[$name] = $value;
    }
}
