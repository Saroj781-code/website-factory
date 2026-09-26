<?php
declare(strict_types=1);

namespace Engine;

use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFilter;
use Twig\TwigFunction;

/** Helpers available inside layout and section templates. */
final class TwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            // {{ 100000|inr }} → ₹1,00,000
            new TwigFilter('inr', [Money::class, 'inr']),
        ];
    }

    public function getFunctions(): array
    {
        return [
            // {{ icon('telephone') }} → Bootstrap Icons <i> tag (name is validated).
            new TwigFunction('icon', [$this, 'icon']),
            // {{ cta_attrs(c.primary_cta) }} → href/target/rel attributes of a prepared CTA.
            new TwigFunction('cta_attrs', [$this, 'ctaAttrs']),
            // {{ image(c.image, {alt: c.image_alt, class: 'media-img', sizes: '50vw', eager: true}) }}
            new TwigFunction('image', [$this, 'image']),
        ];
    }

    /**
     * Full <img> tag: srcset/sizes from the WebP variants, width/height (no layout shift),
     * lazy loading unless eager (use eager only for the first, above-the-fold image).
     */
    public function image(mixed $ref, array $opts = []): Markup
    {
        if ($ref === null || $ref === '' || (!$ref instanceof ImageRef && !is_string($ref))) {
            return new Markup('', 'UTF-8');
        }
        $h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $img = $ref instanceof ImageRef ? $ref : new ImageRef($ref);
        // Alt text: the one given by the section, else the media library's alt.
        $attrs = ['src' => $img->src, 'alt' => trim((string) ($opts['alt'] ?? '')) ?: $img->alt];
        if (!empty($opts['class'])) {
            $attrs['class'] = (string) $opts['class'];
        }
        if ($img->sources) {
            $attrs['srcset'] = $img->srcset();
            $attrs['sizes'] = (string) ($opts['sizes'] ?? '100vw');
        }
        if ($img->width && $img->height) {
            $attrs['width'] = $img->width;
            $attrs['height'] = $img->height;
        }
        if (!empty($opts['eager'])) {
            $attrs['fetchpriority'] = 'high';
        } else {
            $attrs['loading'] = 'lazy';
        }
        $attrs['decoding'] = 'async';
        $html = '<img';
        foreach ($attrs as $name => $value) {
            $html .= ' ' . $name . '="' . $h($value) . '"';
        }
        return new Markup($html . '>', 'UTF-8');
    }

    public function icon(string $name, string $class = ''): Markup
    {
        if (!preg_match('/^[a-z0-9-]+$/', $name)) {
            return new Markup('', 'UTF-8');
        }
        $cls = trim('bi bi-' . $name . ' ' . preg_replace('/[^a-z0-9_ -]/i', '', $class));
        return new Markup('<i class="' . $cls . '" aria-hidden="true"></i>', 'UTF-8');
    }

    public function ctaAttrs(array $cta): Markup
    {
        $h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $attrs = 'href="' . $h($cta['href'] ?? '#') . '"';
        if (!empty($cta['external'])) {
            $attrs .= ' target="_blank" rel="noopener"';
        }
        return new Markup($attrs, 'UTF-8');
    }
}
