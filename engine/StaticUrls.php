<?php
declare(strict_types=1);

namespace Engine;

/**
 * Links for a static copy of a site: pages as relative .html files (home = index.html),
 * assets as relative paths. Every asset asked for is recorded so the caller can copy it.
 */
final class StaticUrls implements UrlStrategy
{
    /** @var array<string, true> project-relative paths (no query string) */
    private array $assets = [];

    public function page(array $page): string
    {
        return ($page['slug'] ?? '') === 'home' ? 'index.html' : $page['slug'] . '.html';
    }

    public function asset(string $path): string
    {
        $clean = ltrim((string) strtok($path, '?'), '/');
        $this->assets[$clean] = true;
        return $path; // keep ?v= cache-busting; relative to the site root
    }

    /** @return string[] */
    public function assets(): array
    {
        return array_keys($this->assets);
    }
}
