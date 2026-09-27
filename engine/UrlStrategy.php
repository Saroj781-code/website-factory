<?php
declare(strict_types=1);

namespace Engine;

/**
 * How rendered pages link to other pages and assets.
 * Preview (admin iframe) and export (static files) implement this differently.
 */
interface UrlStrategy
{
    /** URL of a page of the site being rendered (page row with at least "slug"). */
    public function page(array $page): string;

    /** URL of a local asset path such as "uploads/logo.png" or "assets/vendor/…". */
    public function asset(string $path): string;

    /** URL of an item's detail page, e.g. "products/masala-box/". */
    public function item(string $segment, string $slug, int $id): string;
}
