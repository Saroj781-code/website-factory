<?php
declare(strict_types=1);

namespace Engine;

use Twig\Environment;
use Twig\Markup;

/**
 * Site + page + sections + Business info + theme → one complete HTML page.
 *
 * Pure: takes already-loaded rows, touches no database, so the same code
 * serves the admin preview and (later) the static exporter.
 */
final class Renderer
{
    public const DAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

    public function __construct(
        private readonly Environment $twig,
        private readonly SectionRegistry $registry,
        private readonly ThemeCompiler $theme,
        private readonly SchemaForm $form,
        private readonly UrlStrategy $urls,
        private readonly string $mode = 'preview',
    ) {
    }

    public static function create(UrlStrategy $urls, string $mode = 'preview'): self
    {
        return new self(
            TwigFactory::create(APP_ROOT, APP_ENV === 'local'),
            SectionRegistry::instance(),
            ThemeCompiler::instance(),
            new SchemaForm(),
            $urls,
            $mode,
        );
    }

    /**
     * Everything the <head> needs for a theme: the CSS blocks and the <body> classes.
     * Also used by the Design tab to swap styles in the preview without a reload.
     * @param string[] $scripts Indian scripts present on the page (FontLibrary::detectScripts)
     * @return array{fonts_css:string, theme_css:string, preset_css:string, custom_css:string, classes:string}
     */
    public function themeAssets(array $resolved, array $scripts): array
    {
        $fonts = $this->theme->fonts();
        return [
            'fonts_css'  => $fonts->css(
                $this->theme->fontUses($resolved),
                $scripts,
                $resolved['tokens']['font-devanagari'],
                fn (string $path) => $this->urls->asset($path),
                $resolved['custom_fonts']
            ),
            'theme_css'  => $this->theme->css($resolved),
            'preset_css' => $this->theme->presetCss($resolved['base_preset']),
            'custom_css' => $resolved['custom_css'],
            'classes'    => implode(' ', $resolved['classes']),
        ];
    }

    /** All user-visible text of a page, for script detection. */
    public static function pageText(array $site, array $info, array $pages, array $sections): string
    {
        $parts = [(string) $site['name'], (string) ($info['tagline'] ?? ''), (string) ($info['address'] ?? '')];
        foreach ($pages as $p) {
            $parts[] = (string) $p['title'];
        }
        foreach ($sections as $s) {
            $parts[] = (string) ($s['content_json'] ?? '');
        }
        return implode(' ', $parts);
    }

    /**
     * @param array $site     sites row
     * @param array $info     site_info row (JSON columns may be strings or arrays) + optional "city"
     * @param array $pages    all pages of the site (for the menu)
     * @param array $page     the page being rendered
     * @param array $sections section rows of that page, in order
     */
    public function render(array $site, array $info, array $pages, array $page, array $sections, ?array $customPreset = null): string
    {
        $placeholders = $this->placeholders($site, $info);
        $infoView = $this->prepareInfo($site, $info, $placeholders);

        $views = [];
        $usedTypes = [];
        $anchors = [];
        foreach ($sections as $row) {
            if (!(int) $row['is_enabled']) {
                continue;
            }
            $type = (string) $row['type'];
            $variant = (string) $row['variant'];
            $definition = $this->registry->get($type);
            if ($definition === null || !$this->registry->hasVariant($type, $variant)) {
                $views[] = ['missing' => true, 'id' => (int) $row['id'], 'type' => $type, 'variant' => $variant];
                continue;
            }

            $stored = json_decode((string) ($row['content_json'] ?? ''), true);
            $content = $this->form->normalize($definition['fields'], is_array($stored) ? $stored : []);

            // First section of a type gets the type as its id (#contact), later ones #contact-2 …
            $anchors[$type] = ($anchors[$type] ?? 0) + 1;
            $views[] = [
                'missing'  => false,
                'id'       => (int) $row['id'],
                'anchor'   => $anchors[$type] === 1 ? $type : $type . '-' . $anchors[$type],
                'type'     => $type,
                'variant'  => $variant,
                'template' => $this->registry->template($type, $variant),
                'classes'  => trim("s s-{$type} s-{$type}--{$variant} " . match ((string) ($row['visibility'] ?? 'all')) {
                    'desktop' => 'only-desktop',
                    'mobile'  => 'only-mobile',
                    default   => '',
                }),
                'c'        => $this->prepare($definition['fields'], $content, $placeholders, $infoView),
            ];
            $usedTypes[$type] = true;
        }

        $css = (string) @file_get_contents(APP_ROOT . '/layouts/base.css');
        foreach (array_keys($usedTypes) as $type) {
            $css .= "\n/* section: {$type} */\n" . $this->registry->css($type);
        }

        $resolved = $this->theme->resolve($this->decode($site['theme_json'] ?? null), $customPreset);
        $assets = $this->themeAssets($resolved, FontLibrary::detectScripts(self::pageText($site, $info, $pages, $sections)));

        $seo = $this->decode($page['seo_json'] ?? null);
        $isHome = ($page['slug'] ?? '') === 'home';
        $title = (string) ($seo['title'] ?? '') ?: ($isHome ? $site['name'] . ($infoView['tagline'] !== '' ? ' — ' . $infoView['tagline'] : '') : $page['title'] . ' | ' . $site['name']);

        return $this->twig->render('page.twig', [
            'mode'      => $this->mode,
            'site'      => ['id' => (int) $site['id'], 'name' => (string) $site['name'], 'slug' => (string) $site['slug']],
            'page'      => [
                'title'            => (string) $page['title'],
                'slug'             => (string) $page['slug'],
                'meta_title'       => $title,
                'meta_description' => (string) ($seo['description'] ?? '') ?: $infoView['tagline'],
            ],
            'menu'      => $this->menu($pages, (string) $page['slug']),
            'home_url'  => $this->urls->page(['slug' => 'home']),
            'info'      => $infoView,
            'sections'  => $views,
            'theme_css'    => new Markup($assets['theme_css'], 'UTF-8'),
            'fonts_css'    => new Markup($assets['fonts_css'], 'UTF-8'),
            'preset_css'   => new Markup($assets['preset_css'], 'UTF-8'),
            'custom_css'   => new Markup($assets['custom_css'], 'UTF-8'), // sanitized by CssSanitizer
            'body_classes' => $assets['classes'],
            'css'       => new Markup($css, 'UTF-8'),
            'icons_css' => $this->urls->asset('assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css'),
            'year'      => date('Y'),
        ]);
    }

    private function placeholders(array $site, array $info): Placeholders
    {
        $phones = $this->decode($info['phones_json'] ?? null);
        return new Placeholders([
            'business' => (string) $site['name'],
            'phone'    => (string) ($phones[0] ?? ''),
            'whatsapp' => (string) ($info['whatsapp'] ?? ''),
            'email'    => (string) ($info['email'] ?? ''),
            'address'  => (string) ($info['address'] ?? ''),
            'city'     => (string) ($info['city'] ?? ''),
            'tagline'  => (string) ($info['tagline'] ?? ''),
        ]);
    }

    /** Business info shaped for templates: links already built, empty values removed. */
    private function prepareInfo(array $site, array $info, Placeholders $ph): array
    {
        $phones = [];
        foreach ($this->decode($info['phones_json'] ?? null) as $p) {
            if (is_string($p) && trim($p) !== '') {
                $phones[] = ['display' => trim($p), 'href' => 'tel:' . UrlRules::phoneDigits($p)];
            }
        }
        $whatsapp = trim((string) ($info['whatsapp'] ?? ''));
        $wa = UrlRules::whatsappNumber($whatsapp);
        $email = trim((string) ($info['email'] ?? ''));
        $address = trim((string) ($info['address'] ?? ''));
        $logo = trim((string) ($info['logo'] ?? ''));

        $hours = [];
        $hoursData = $this->decode($info['hours_json'] ?? null);
        foreach (self::DAYS as $key => $day) {
            if (is_string($hoursData[$key] ?? null) && trim($hoursData[$key]) !== '') {
                $hours[] = ['day' => $day, 'short' => substr($day, 0, 3), 'text' => trim($hoursData[$key])];
            }
        }

        $mapEmbed = UrlRules::mapEmbed((string) ($info['map_url'] ?? ''));
        if ($mapEmbed === '' && $address !== '') {
            $mapEmbed = 'https://maps.google.com/maps?q=' . rawurlencode($address) . '&output=embed';
        }

        return [
            'business'  => (string) $site['name'],
            'tagline'   => trim((string) ($info['tagline'] ?? '')),
            'logo'      => $logo !== '' && UrlRules::isImage($logo) ? $this->imageUrl($logo) : '',
            'phones'    => $phones,
            'phone'     => $phones[0] ?? null,
            'whatsapp'  => $wa !== '' ? ['display' => $whatsapp, 'href' => 'https://wa.me/' . $wa] : null,
            'email'     => $email !== '' ? ['display' => $email, 'href' => 'mailto:' . $email] : null,
            'address'   => $address,
            'city'      => (string) ($info['city'] ?? ''),
            'map_embed' => $mapEmbed,
            'map_link'  => $address !== '' ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($address) : '',
            'hours'     => $hours,
        ];
    }

    /** Content values → template-ready values (placeholders, URLs, CTA links, safe HTML). */
    private function prepare(array $fields, array $content, Placeholders $ph, array $info): array
    {
        $out = [];
        foreach ($fields as $f) {
            $value = $content[$f['name']];
            $out[$f['name']] = match ($f['type']) {
                'text', 'textarea' => $ph->text((string) $value),
                'richtext'         => new Markup($ph->html((string) $value), 'UTF-8'), // sanitized on save
                'image'            => $this->imageUrl((string) $value),
                'cta'              => $this->cta($value, $ph, $info),
                'repeater'         => array_map(fn ($item) => $this->prepare($f['fields'], $item, $ph, $info), $value),
                default            => $value,
            };
        }
        return $out;
    }

    private function cta(array $cta, Placeholders $ph, array $info): array
    {
        $value = trim($cta['value']);
        $external = false;
        switch ($cta['type']) {
            case 'whatsapp':
                $number = UrlRules::whatsappNumber($value);
                $href = $number !== '' ? 'https://wa.me/' . $number : ($info['whatsapp']['href'] ?? '');
                $external = true;
                break;
            case 'call':
                $href = $value !== '' ? 'tel:' . UrlRules::phoneDigits($value) : ($info['phone']['href'] ?? '');
                break;
            case 'scroll':
                $href = $value !== '' ? '#' . ltrim($value, '#') : '';
                break;
            default: // link
                $href = UrlRules::isLink($value) ? $value : '';
                $external = UrlRules::isHttpUrl($value);
        }
        $label = $ph->text($cta['label']);
        return [
            'label'    => $label,
            'type'     => $cta['type'],
            'href'     => $href,
            'external' => $external,
            'enabled'  => $label !== '' && $href !== '',
        ];
    }

    private function imageUrl(string $value): string
    {
        if ($value === '' || !UrlRules::isImage($value)) {
            return '';
        }
        return UrlRules::isHttpUrl($value) ? $value : $this->urls->asset($value);
    }

    private function menu(array $pages, string $current): array
    {
        $items = array_filter($pages, fn ($p) => (int) $p['in_menu'] === 1 && ($p['status'] ?? 'published') === 'published');
        usort($items, fn ($a, $b) => [(int) $a['sort'], (int) $a['id']] <=> [(int) $b['sort'], (int) $b['id']]);
        return array_map(fn ($p) => [
            'title'  => (string) $p['title'],
            'url'    => $this->urls->page($p),
            'active' => $p['slug'] === $current,
        ], array_values($items));
    }

    private function decode(mixed $json): array
    {
        if (is_array($json)) {
            return $json;
        }
        $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        return is_array($data) ? $data : [];
    }
}
