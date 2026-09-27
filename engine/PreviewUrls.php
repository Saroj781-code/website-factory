<?php
declare(strict_types=1);

namespace Engine;

/** Links for the admin preview: pages go through admin/preview.php, assets through BASE_URL. */
final class PreviewUrls implements UrlStrategy
{
    public function __construct(private readonly string $baseUrl, private readonly int $siteId)
    {
    }

    public function page(array $page): string
    {
        return rtrim($this->baseUrl, '/') . '/admin/preview.php?' . http_build_query(['site' => $this->siteId, 'page' => $page['slug']]);
    }

    public function item(string $segment, string $slug, int $id): string
    {
        return rtrim($this->baseUrl, '/') . '/admin/preview.php?' . http_build_query(['site' => $this->siteId, 'item' => $id]);
    }

    public function asset(string $path): string
    {
        return rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
    }
}
