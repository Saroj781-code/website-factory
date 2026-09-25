<?php
declare(strict_types=1);

namespace Engine;

use HTMLPurifier_AttrTransform;

/**
 * HTMLPurifier post-transform: adds rel="noopener" to every link.
 * A named class (not anonymous) because the definition is serialized to cache.
 */
final class NoopenerTransform extends HTMLPurifier_AttrTransform
{
    public function transform($attr, $config, $context)
    {
        if (isset($attr['href'])) {
            $rel = preg_split('/\s+/', trim($attr['rel'] ?? '')) ?: [];
            $rel[] = 'noopener';
            $attr['rel'] = implode(' ', array_unique(array_filter($rel)));
        }
        return $attr;
    }
}
