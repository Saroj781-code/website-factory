<?php
declare(strict_types=1);

namespace Engine;

/**
 * Links for an exported (static) site. Pages live in clean-URL folders:
 *   index.html, about/index.html, products/masala-box/index.html
 * Links are relative to the page being written ($prefix = "", "../", "../../"), so the same
 * files work at a domain root and in a subfolder. The 404 page is the exception: it can be
 * served at any depth, so it uses the absolute base path ("/" or "/spice-garden/").
 */
final class ExportUrls implements UrlStrategy
{
    public function __construct(private readonly string $prefix = '')
    {
    }

    /** For a page this many folders below the site root. */
    public static function atDepth(int $depth): self
    {
        return new self(str_repeat('../', max(0, $depth)));
    }

    /** Absolute links from a base path, e.g. "/spice-garden/" (for 404.html). */
    public static function fromBase(string $basePath): self
    {
        return new self('/' . trim($basePath, '/') . (trim($basePath, '/') === '' ? '' : '/'));
    }

    /** Folder of a page inside the export ("" for home, "about/"). */
    public static function pageDir(array $page): string
    {
        return ($page['slug'] ?? '') === 'home' ? '' : $page['slug'] . '/';
    }

    public function page(array $page): string
    {
        $dir = self::pageDir($page);
        return ($this->prefix . $dir) === '' ? './' : $this->prefix . $dir;
    }

    public function item(string $segment, string $slug, int $id): string
    {
        return $this->prefix . $segment . '/' . $slug . '/';
    }

    public function asset(string $path): string
    {
        return $this->prefix . ltrim($path, '/');
    }
}
