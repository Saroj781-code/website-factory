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
            // {{ 5|money }} → the site's currency: ₹5 / SAR 5
            new TwigFilter('money', [Money::class, 'format']),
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
            // {{ image_url(img, 1600) }} → URL of the largest variant up to that width (lightbox, backgrounds).
            new TwigFunction('image_url', [$this, 'imageUrl']),
            // {% set v = video(c.video_url) %} → {provider, id, embed, thumb} or null
            new TwigFunction('video', [UrlRules::class, 'video']),
        ];
    }

    public function imageUrl(mixed $ref, int $maxWidth = 1600): string
    {
        if (!$ref instanceof ImageRef) {
            return is_string($ref) ? $ref : '';
        }
        $best = null;
        foreach ($ref->sources as $s) {
            if ($s['w'] <= $maxWidth && ($best === null || $s['w'] > $best['w'])) {
                $best = $s;
            }
        }
        return $best['url'] ?? $ref->src;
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
        // The wide (≤2400px) variant is offered only where asked for: full-width heroes / backgrounds.
        $sources = empty($opts['wide']) ? array_values(array_filter($img->sources, fn ($s) => empty($s['wide']))) : $img->sources;
        // {max: 400}: thumbnails offer only the small files (exports copy every file a page lists).
        if (!empty($opts['max']) && ($small = array_values(array_filter($sources, fn ($s) => $s['w'] <= (int) $opts['max'])))) {
            $sources = $small;
            $attrs['src'] = end($small)['url'];
        }
        if (count($sources) > 1) {
            $attrs['srcset'] = implode(', ', array_map(fn ($s) => $s['url'] . ' ' . $s['w'] . 'w', $sources));
            $attrs['sizes'] = (string) ($opts['sizes'] ?? '100vw');
        }
        if ($img->width && $img->height) {
            $attrs['width'] = $img->width;
            $attrs['height'] = $img->height;
        }
        if (!empty($opts['eager'])) {
            $attrs['fetchpriority'] = 'high'; // above the fold: load first
            // The first photo is also preloaded from <head> (usually the largest paint of the page).
            // Images without size variants (the header logo) are not worth a preload.
            if (isset($attrs['srcset'])) {
                self::$preload ??= ['href' => $attrs['src'], 'srcset' => $attrs['srcset'], 'sizes' => $attrs['sizes']];
            }
        } elseif (($opts['loading'] ?? '') !== 'eager') {
            $attrs['loading'] = 'lazy'; // {loading: 'eager'} = normal loading, no priority boost
        }
        $attrs['decoding'] = 'async';
        $html = '<img';
        foreach ($attrs as $name => $value) {
            $html .= ' ' . $name . '="' . $h($value) . '"';
        }
        return new Markup($html . '>', 'UTF-8');
    }

    /** @var array{viewBox: string, icons: array<string,string>}|null Bootstrap Icons as SVG paths (tools/build-icons.php) */
    private static ?array $icons = null;

    /** @var array<string, true> icons used by the page being rendered (for the sprite) */
    private static array $used = [];

    private static function icons(): array
    {
        return self::$icons ??= json_decode((string) @file_get_contents(APP_ROOT . '/assets/vendor/bootstrap-icons/icons.json'), true)
            ?: ['viewBox' => '0 0 16 16', 'icons' => []];
    }

    /**
     * SVG icon (no icon font to download): <use> of a symbol in the page's sprite, so an icon
     * used 30 times is stored once. Sized 1em and coloured by currentColor like text.
     * Unknown names render nothing.
     */
    public function icon(string $name, string $class = ''): Markup
    {
        if (!preg_match('/^[a-z0-9-]+$/', $name) || !isset(self::icons()['icons'][$name])) {
            return new Markup('', 'UTF-8');
        }
        self::$used[$name] = true;
        $cls = trim('bi bi-' . $name . ' ' . preg_replace('/[^a-z0-9_ -]/i', '', $class));
        return new Markup('<svg class="' . $cls . '" aria-hidden="true" focusable="false"><use href="#bi-' . $name . '"/></svg>', 'UTF-8');
    }

    /** Start collecting icons (and the image to preload) for a new page. */
    public static function resetIcons(): void
    {
        self::$used = [];
        self::$preload = null;
    }

    /** @var array{href: string, srcset: string, sizes: string}|null first eager image of the page being rendered */
    private static ?array $preload = null;

    /** <link rel="preload" as="image"> for the first eager image since resetIcons(), or ''. */
    public static function imagePreload(): string
    {
        if (self::$preload === null) {
            return '';
        }
        $h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $p = self::$preload;
        return '<link rel="preload" as="image" href="' . $h($p['href']) . '"'
            . ($p['srcset'] !== '' ? ' imagesrcset="' . $h($p['srcset']) . '" imagesizes="' . $h($p['sizes']) . '"' : '')
            . ' fetchpriority="high">';
    }

    /** Hidden SVG sprite with a <symbol> for every icon used since resetIcons(). */
    public static function iconSprite(): string
    {
        if (!self::$used) {
            return '';
        }
        $all = self::icons();
        $symbols = '';
        foreach (array_keys(self::$used) as $name) {
            $symbols .= '<symbol id="bi-' . $name . '" viewBox="' . $all['viewBox'] . '"><path d="' . $all['icons'][$name] . '"/></symbol>';
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" style="display:none">' . $symbols . '</svg>';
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
