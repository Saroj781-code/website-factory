<?php
declare(strict_types=1);

namespace Engine;

/** Links for the preview of a blueprint (admin/blueprints.php): no site exists, pages are read from the JSON. */
final class BlueprintUrls implements UrlStrategy
{
    public function __construct(private readonly string $baseUrl, private readonly string $key)
    {
    }

    public function page(array $page): string
    {
        return rtrim($this->baseUrl, '/') . '/admin/blueprints.php?' . http_build_query(['action' => 'preview', 'key' => $this->key, 'page' => $page['slug']]);
    }

    public function item(string $segment, string $slug, int $id): string
    {
        return '#'; // detail pages are not part of a blueprint preview
    }

    public function asset(string $path): string
    {
        return rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
    }
}
