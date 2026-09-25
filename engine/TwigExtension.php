<?php
declare(strict_types=1);

namespace Engine;

use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFunction;

/** Helpers available inside layout and section templates. */
final class TwigExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            // {{ icon('telephone') }} → Bootstrap Icons <i> tag (name is validated).
            new TwigFunction('icon', [$this, 'icon']),
            // {{ cta_attrs(c.primary_cta) }} → href/target/rel attributes of a prepared CTA.
            new TwigFunction('cta_attrs', [$this, 'ctaAttrs']),
        ];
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
