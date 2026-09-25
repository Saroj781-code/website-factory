<?php
declare(strict_types=1);

namespace Engine;

/** Default pages per website_type, from blueprints/default-pages.json. */
final class DefaultPages
{
    /** @return array<int, array{slug:string, title:string}> */
    public static function for(string $websiteType): array
    {
        static $map = null;
        if ($map === null) {
            $file = APP_ROOT . '/blueprints/default-pages.json';
            $map = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        }
        $pages = $map[$websiteType] ?? $map['single'] ?? [['slug' => 'home', 'title' => 'Home']];
        return array_values(array_filter($pages, fn ($p) => is_array($p) && isset($p['slug'], $p['title'])));
    }
}
