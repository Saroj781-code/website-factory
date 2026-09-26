<?php
declare(strict_types=1);

namespace Engine;

use Stringable;

/**
 * A resolved image for templates. Prints as its URL ({{ c.image }} keeps working),
 * and carries what the image() Twig helper needs for srcset/width/height.
 */
final class ImageRef implements Stringable
{
    /**
     * @param array<int, array{w:int, url:string}> $sources responsive candidates, smallest first
     */
    public function __construct(
        public readonly string $src,
        public readonly array $sources = [],
        public readonly ?int $width = null,
        public readonly ?int $height = null,
        public readonly string $alt = '',
        public readonly ?int $mediaId = null,
    ) {
    }

    public function srcset(): string
    {
        return implode(', ', array_map(fn ($s) => $s['url'] . ' ' . $s['w'] . 'w', $this->sources));
    }

    public function __toString(): string
    {
        return $this->src;
    }
}
