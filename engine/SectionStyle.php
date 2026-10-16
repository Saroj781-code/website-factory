<?php
declare(strict_types=1);

namespace Engine;

/**
 * Per-section design overrides (the editor's "Style" tab), stored in sections.style_json.
 *
 * Everything compiles to CSS scoped to [data-section-id="N"]: section-level custom
 * properties (--text, --heading, --primary …) so the theme's own rules pick them up,
 * plus background, padding, width and alignment rules. Nothing leaks to other sections.
 */
final class SectionStyle
{
    public const DIVIDERS = ['none' => 'None', 'wave' => 'Wave', 'curve' => 'Curve', 'angle' => 'Angle', 'zigzag' => 'Zig-zag'];

    /** SchemaForm fields of the Style tab (prefix "style"). */
    public static function fields(): array
    {
        $dividers = self::DIVIDERS;
        return [
            ['name' => 'h_bg', 'type' => 'heading', 'label' => 'Background'],
            ['name' => 'bg_type', 'type' => 'select', 'label' => 'Background', 'default' => 'none',
             'options' => ['none' => 'Theme default', 'color' => 'Colour', 'gradient' => 'Gradient', 'image' => 'Image', 'pattern' => 'Pattern']],
            ['name' => 'bg_color', 'type' => 'color', 'label' => 'Colour', 'show_if' => ['bg_type' => ['color', 'pattern']]],
            ['name' => 'gradient_from', 'type' => 'color', 'label' => 'Gradient from (empty = primary)', 'show_if' => ['bg_type' => ['gradient']]],
            ['name' => 'gradient_to', 'type' => 'color', 'label' => 'Gradient to (empty = accent)', 'show_if' => ['bg_type' => ['gradient']]],
            ['name' => 'gradient_angle', 'type' => 'number', 'label' => 'Angle (°)', 'min' => 0, 'max' => 360, 'default' => 135, 'show_if' => ['bg_type' => ['gradient']]],
            ['name' => 'bg_image', 'type' => 'image', 'label' => 'Image', 'show_if' => ['bg_type' => ['image']]],
            ['name' => 'overlay_color', 'type' => 'color', 'label' => 'Overlay colour (empty = theme overlay)', 'show_if' => ['bg_type' => ['image']]],
            ['name' => 'overlay_opacity', 'type' => 'number', 'label' => 'Overlay opacity (%)', 'min' => 0, 'max' => 95, 'default' => 55, 'show_if' => ['bg_type' => ['image']]],
            ['name' => 'pattern', 'type' => 'select', 'label' => 'Pattern', 'default' => 'dots',
             'options' => ['dots' => 'Dots', 'grid' => 'Grid', 'diagonal' => 'Diagonal lines'], 'show_if' => ['bg_type' => ['pattern']]],
            ['name' => 'pattern_color', 'type' => 'color', 'label' => 'Pattern colour (empty = subtle)', 'show_if' => ['bg_type' => ['pattern']]],

            ['name' => 'h_layout', 'type' => 'heading', 'label' => 'Spacing & layout'],
            ['name' => 'padding_top', 'type' => 'number', 'label' => 'Padding top (px, empty = theme)', 'min' => 0, 'max' => 400],
            ['name' => 'padding_bottom', 'type' => 'number', 'label' => 'Padding bottom (px, empty = theme)', 'min' => 0, 'max' => 400],
            ['name' => 'width', 'type' => 'select', 'label' => 'Content width', 'default' => 'default',
             'options' => ['default' => 'Theme default', 'narrow' => 'Narrow (760px)', 'wide' => 'Wide (1400px)', 'full' => 'Full width']],
            ['name' => 'align', 'type' => 'select', 'label' => 'Text alignment', 'default' => 'default',
             'options' => ['default' => 'Section default', 'left' => 'Left', 'center' => 'Center', 'right' => 'Right']],

            ['name' => 'h_dividers', 'type' => 'heading', 'label' => 'Shape dividers'],
            ['name' => 'divider_top', 'type' => 'select', 'label' => 'Top edge', 'default' => 'none', 'options' => $dividers],
            ['name' => 'divider_bottom', 'type' => 'select', 'label' => 'Bottom edge', 'default' => 'none', 'options' => $dividers],

            ['name' => 'h_colors', 'type' => 'heading', 'label' => 'Colours', 'help' => 'empty = theme / automatic contrast'],
            ['name' => 'heading_color', 'type' => 'color', 'label' => 'Headings'],
            ['name' => 'text_color', 'type' => 'color', 'label' => 'Text'],
            ['name' => 'accent_color', 'type' => 'color', 'label' => 'Buttons & accents'],

            ['name' => 'h_menu', 'type' => 'heading', 'label' => 'Menu', 'help' => 'single-page sites'],
            ['name' => 'menu_label', 'type' => 'text', 'label' => 'Menu label (empty = short section name; call-to-action, map and branches are left out unless named here)', 'max' => 40],
            ['name' => 'menu_hide', 'type' => 'toggle', 'label' => 'Hide from menu', 'default' => false],

            ['name' => 'h_advanced', 'type' => 'heading', 'label' => 'Advanced'],
            ['name' => 'css_class', 'type' => 'text', 'label' => 'Extra CSS class(es)', 'max' => 80, 'placeholder' => 'my-highlight',
             'help' => 'Letters, numbers, - and _ only; separate several with spaces.'],
        ];
    }

    /** Extra checks SchemaForm can't express. @return array<string,string> errors */
    public static function validate(array $style): array
    {
        $errors = [];
        if (($style['css_class'] ?? '') !== '' && !preg_match('/^[A-Za-z_][\w-]*( [A-Za-z_][\w-]*)*$/', $style['css_class'])) {
            $errors['css_class'] = 'CSS classes may contain letters, numbers, - and _ (space-separated).';
        }
        if (($style['bg_type'] ?? '') === 'image' && ($style['bg_image'] ?? '') === '') {
            $errors['bg_image'] = 'Choose an image, or pick another background type.';
        }
        return $errors;
    }

    /**
     * @param array $style   normalized style values
     * @param array $tokens  resolved theme tokens (for automatic contrast)
     * @param callable(string):?string $backgroundUrl  image value (media:ID, URL, path) → URL
     * @return array{css: string, classes: string[], divider_top: string, divider_bottom: string}
     */
    public static function compile(int $id, array $style, string $customCss, array $tokens, callable $backgroundUrl, bool $isFirst): array
    {
        $sel = '[data-section-id="' . $id . '"]';
        $decl = [];
        $vars = [];
        $rules = [];
        $classes = [];
        $contrastBg = null; // hex of the effective background, when known

        switch ($style['bg_type'] ?? 'none') {
            case 'color':
                if ($bg = ColorEngine::normalize((string) $style['bg_color'])) {
                    $decl[] = "background: {$bg}";
                    $vars['s-bg'] = $bg;
                    $contrastBg = $bg;
                }
                break;

            case 'gradient':
                $from = ColorEngine::normalize((string) $style['gradient_from']) ?? $tokens['primary'];
                $to = ColorEngine::normalize((string) $style['gradient_to']) ?? $tokens['accent'];
                $angle = max(0, min(360, (int) ($style['gradient_angle'] ?? 135)));
                $decl[] = "background: linear-gradient({$angle}deg, {$from}, {$to})";
                $vars['s-divider-top'] = $from;
                $vars['s-divider-bottom'] = $to;
                $contrastBg = ColorEngine::mix($from, $to, .5);
                break;

            case 'image':
                $src = self::cssUrl((string) $style['bg_image'], $backgroundUrl);
                if ($src !== null) {
                    $overlay = ColorEngine::normalize((string) $style['overlay_color']) ?? $tokens['overlay'];
                    $opacity = max(0, min(95, (int) ($style['overlay_opacity'] ?? 55)));
                    $decl[] = "background: {$overlay} url(\"{$src}\") center / cover no-repeat";
                    $rules[] = "{$sel}::before { content: \"\"; position: absolute; inset: 0; background: {$overlay}; opacity: " . ($opacity / 100) . '; pointer-events: none; }';
                    $rules[] = "{$sel} > .container { position: relative; z-index: 1; }";
                    // Large screens get the 2400px image (phones keep the lighter 1600px one).
                    $wideSrc = self::cssUrl((string) $style['bg_image'], fn ($v) => $backgroundUrl($v, true));
                    if ($wideSrc !== null && $wideSrc !== $src) {
                        $rules[] = "@media (min-width: 1400px) { {$sel} { background-image: url(\"{$wideSrc}\"); } }";
                    }
                    $vars['s-bg'] = $overlay;
                    $classes[] = 's-has-image';
                    if ($opacity >= 40) {
                        $contrastBg = $overlay;
                    }
                }
                break;

            case 'pattern':
                $base = ColorEngine::normalize((string) $style['bg_color']);
                $ink = ColorEngine::normalize((string) $style['pattern_color']) ?? 'color-mix(in srgb, var(--text) 13%, transparent)';
                $layer = match ($style['pattern'] ?? 'dots') {
                    'grid'     => "linear-gradient({$ink} 1px, transparent 1px) 0 0 / 28px 28px, linear-gradient(90deg, {$ink} 1px, transparent 1px) 0 0 / 28px 28px",
                    'diagonal' => "repeating-linear-gradient(45deg, {$ink} 0 1px, transparent 1px 14px)",
                    default    => "radial-gradient({$ink} 1.5px, transparent 1.7px) 0 0 / 22px 22px",
                };
                $decl[] = "background: {$layer}, " . ($base ?? 'var(--s-bg, var(--bg))');
                if ($base) {
                    $vars['s-bg'] = $base;
                    $contrastBg = $base;
                }
                break;
        }

        // Colours: explicit overrides, else automatic contrast on a known background.
        $heading = ColorEngine::normalize((string) ($style['heading_color'] ?? ''));
        $text = ColorEngine::normalize((string) ($style['text_color'] ?? ''));
        // Gradients are judged at both ends; everything else by its single colour.
        $ends = ($style['bg_type'] ?? '') === 'gradient' && isset($from, $to) ? [$from, $to] : [$contrastBg];
        $worst = fn (string $ink) => min(array_map(fn ($bg) => ColorEngine::contrast($ink, $bg), $ends));
        if ($contrastBg !== null && $heading === null && $text === null && $worst($tokens['text']) < ColorEngine::AA_NORMAL) {
            $ink = $worst('#ffffff') >= $worst('#0f172a') ? '#ffffff' : '#0f172a';
            $vars['heading'] = $ink;
            $vars['text'] = ColorEngine::mix($ink, $contrastBg, .12);
            $vars['muted'] = ColorEngine::mix($ink, $contrastBg, .3);
            $vars['link'] = ColorEngine::fixContrast($tokens['primary'], $contrastBg);
            // Cards keep the theme surface, so they also keep the theme's text colours.
            $rules[] = "{$sel} .card, {$sel} .service-row { --heading: {$tokens['heading']}; --text: {$tokens['text']}; --muted: {$tokens['muted']}; --link: {$tokens['link']}; }";
        }
        if ($heading !== null) {
            $vars['heading'] = $heading;
        }
        if ($text !== null) {
            $vars['text'] = $text;
            $vars['muted'] = $contrastBg !== null ? ColorEngine::mix($text, $contrastBg, .25) : $text;
        }
        if ($accent = ColorEngine::normalize((string) ($style['accent_color'] ?? ''))) {
            $vars += ['primary' => $accent, 'btn-bg' => $accent, 'link' => $accent];
            $vars['primary-hover'] = ColorEngine::hover($accent);
            $vars['primary-contrast'] = ColorEngine::bestText($accent);
            $vars['primary-light'] = ColorEngine::mix($accent, '#ffffff', .85);
        }

        if (is_int($style['padding_top'] ?? null) || is_float($style['padding_top'] ?? null)) {
            $decl[] = 'padding-top: ' . (int) $style['padding_top'] . 'px';
        }
        if (is_int($style['padding_bottom'] ?? null) || is_float($style['padding_bottom'] ?? null)) {
            $decl[] = 'padding-bottom: ' . (int) $style['padding_bottom'] . 'px';
        }

        $width = ['narrow' => '760px', 'wide' => '1400px', 'full' => 'none'][$style['width'] ?? ''] ?? null;
        if ($width !== null) {
            $rules[] = "{$sel} .container { max-width: {$width}; }";
        }

        $align = $style['align'] ?? 'default';
        if (in_array($align, ['left', 'center', 'right'], true)) {
            $justify = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end'][$align];
            $rules[] = "{$sel}, {$sel} .section-head { text-align: {$align}; }";
            $rules[] = "{$sel} .section-head { margin-inline: " . ($align === 'center' ? 'auto' : ($align === 'left' ? '0 auto' : 'auto 0')) . '; }';
            $rules[] = "{$sel} .btn-group { justify-content: {$justify}; }";
        }

        foreach ($vars as $name => $value) {
            $decl[] = "--{$name}: {$value}";
        }
        if ($decl) {
            array_unshift($rules, "{$sel} { " . implode('; ', $decl) . '; }');
        }
        if (trim($customCss) !== '') {
            $rules[] = CssSanitizer::scope($customCss, $sel);
        }

        $top = $isFirst ? 'none' : (string) ($style['divider_top'] ?? 'none');
        $bottom = (string) ($style['divider_bottom'] ?? 'none');
        if ($top !== 'none' && isset(self::DIVIDERS[$top])) {
            $classes[] = 'has-divider-top';
        }
        if ($bottom !== 'none' && isset(self::DIVIDERS[$bottom])) {
            $classes[] = 'has-divider-bottom';
        }
        if (($style['css_class'] ?? '') !== '' && preg_match('/^[A-Za-z_][\w-]*( [A-Za-z_][\w-]*)*$/', $style['css_class'])) {
            $classes[] = $style['css_class'];
        }

        return [
            'css'            => implode("\n", $rules),
            'classes'        => $classes,
            'divider_top'    => self::divider($top, 'top'),
            'divider_bottom' => self::divider($bottom, 'bottom'),
        ];
    }

    /** Inline SVG shape; its colour comes from the section (--s-divider-* / --s-bg). */
    public static function divider(string $type, string $edge): string
    {
        $paths = [
            'wave'   => 'M0,40 C240,80 480,0 720,40 C960,80 1200,0 1440,40 L1440,80 L0,80 Z',
            'curve'  => 'M0,80 C480,-8 960,-8 1440,80 Z',
            'angle'  => 'M0,80 L1440,0 L1440,80 Z',
            'zigzag' => self::zigzag(),
        ];
        if (!isset($paths[$type])) {
            return '';
        }
        return '<div class="s-divider s-divider--' . $edge . '" aria-hidden="true">'
            . '<svg viewBox="0 0 1440 80" preserveAspectRatio="none" focusable="false"><path fill="currentColor" d="' . $paths[$type] . '"/></svg></div>';
    }

    private static function zigzag(): string
    {
        $d = 'M0,80 L0,56';
        for ($x = 0; $x < 1440; $x += 48) {
            $d .= ' L' . ($x + 24) . ',32 L' . ($x + 48) . ',56';
        }
        return $d . ' L1440,80 Z';
    }

    /** A safe value for url("…"), or null. */
    private static function cssUrl(string $value, callable $backgroundUrl): ?string
    {
        if ($value === '' || !UrlRules::isImage($value)) {
            return null;
        }
        $url = $backgroundUrl($value);
        return is_string($url) && $url !== '' && !preg_match('/["\'\\\\()\s<>]/', $url) ? $url : null;
    }
}
