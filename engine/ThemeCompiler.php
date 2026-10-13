<?php
declare(strict_types=1);

namespace Engine;

/**
 * Resolves a site's theme and compiles it to CSS.
 *
 * theme_json shape (sites.theme_json, theme_presets.theme_json):
 *   {
 *     "preset":      "modern",
 *     "choices":     {"background": "light", "corners": "soft", ...},   Basic tab
 *     "colors":      {"primary": "#2563eb", "secondary": "…", "accent": "…"},
 *     "overrides":   {"muted": "#555555", "radius-card": "4px", ...},     Advanced tab
 *     "custom_css":  "…",
 *     "custom_fonts": [{"id": "custom-brand", "name": "Brand", "file": "uploads/fonts/site-3/brand.woff2"}]
 *   }
 *
 * Resolution order: DEFAULTS → preset choices/colors (+ site choices/colors) →
 * palette derived from colors + background → preset overrides → site overrides →
 * computed tokens (heading sizes, button metrics …) for whatever was not overridden.
 * Every value is validated, so theme_json can never inject arbitrary CSS.
 */
final class ThemeCompiler
{
    public const DEFAULT_PRESET = 'modern';

    private const LENGTH = '/^(0|-?\d*\.?\d+(px|rem|em|%|vw|vh|ch)|(clamp|min|max|calc)\([0-9a-z.%(),+\-*\/\s]{1,80}\))$/i';
    private const SHADOW = '/^(none|[0-9a-z.%()#,\-\s]{1,200})$/i';
    private const COMPUTED = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    private static ?self $instance = null;
    private array $presetCache = [];

    public function __construct(private readonly string $themesDir, private readonly FontLibrary $fonts)
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(APP_ROOT . '/themes', FontLibrary::instance());
    }

    public function fonts(): FontLibrary
    {
        return $this->fonts;
    }

    // -----------------------------------------------------------------
    // Presets & palettes
    // -----------------------------------------------------------------

    /** System presets: id => definition (from themes/{id}/tokens.json). */
    public function presets(): array
    {
        $out = [];
        foreach (glob($this->themesDir . '/*/tokens.json') ?: [] as $file) {
            $id = basename(dirname($file));
            if ($preset = $this->preset($id)) {
                $out[$id] = $preset;
            }
        }
        uasort($out, fn ($a, $b) => ($a['sort'] ?? 99) <=> ($b['sort'] ?? 99));
        return $out;
    }

    public function preset(string $id): ?array
    {
        if (!preg_match('/^[a-z][a-z0-9-]*$/', $id)) {
            return null;
        }
        if (!array_key_exists($id, $this->presetCache)) {
            $file = "{$this->themesDir}/{$id}/tokens.json";
            $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (is_array($data)) {
                [$clean] = $this->sanitize($data + ['preset' => $id]);
                $data = [
                    'id'          => $id,
                    'name'        => (string) ($data['name'] ?? ucfirst($id)),
                    'description' => (string) ($data['description'] ?? ''),
                    'sort'        => (int) ($data['sort'] ?? 99),
                    'header'      => (string) ($data['header'] ?? 'v1'),
                    'footer'      => (string) ($data['footer'] ?? 'v1'),
                    'choices'     => $clean['choices'],
                    'colors'      => $clean['colors'],
                    'overrides'   => $clean['overrides'],
                    'css_file'    => is_file("{$this->themesDir}/{$id}/base.css") ? "{$this->themesDir}/{$id}/base.css" : null,
                ];
            }
            $this->presetCache[$id] = is_array($data) ? $data : null;
        }
        return $this->presetCache[$id];
    }

    /** The 12 ready-made palettes shown in the Basic tab. */
    public function palettes(): array
    {
        $file = $this->themesDir . '/palettes.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return is_array($data) ? $data : [];
    }

    /** Extra CSS shipped with a preset (glass blur, premium ornaments …). */
    public function presetCss(string $id): string
    {
        $file = $this->preset($id)['css_file'] ?? null;
        return $file ? (string) file_get_contents($file) : '';
    }

    // -----------------------------------------------------------------
    // Validation
    // -----------------------------------------------------------------

    /**
     * Normalise user input into a clean theme array. Invalid values are dropped
     * and reported. @return array{0: array, 1: array<string,string>}
     */
    public function sanitize(array $input, array $customFonts = []): array
    {
        $errors = [];
        $theme = [
            'preset'       => self::DEFAULT_PRESET,
            'choices'      => [],
            'colors'       => [],
            'overrides'    => [],
            'custom_css'   => '',
            'custom_fonts' => [],
        ];

        $preset = is_string($input['preset'] ?? null) ? $input['preset'] : '';
        if (preg_match('/^(custom-\d+|[a-z][a-z0-9-]*)$/', $preset) && (str_starts_with($preset, 'custom-') || is_file("{$this->themesDir}/{$preset}/tokens.json"))) {
            $theme['preset'] = $preset;
        }

        foreach (ThemeSchema::CHOICES as $key => [$label, $options]) {
            $value = $input['choices'][$key] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $valid = $key === 'font_pair' ? isset($this->fonts->pairs()[$value]) : isset($options[$value]);
            if ($valid) {
                $theme['choices'][$key] = $value;
            } else {
                $errors["choices.{$key}"] = "{$label}: invalid choice.";
            }
        }

        foreach (ThemeSchema::BRAND_COLORS as $key => $label) {
            $value = $input['colors'][$key] ?? null;
            if (is_string($value) && $value !== '') {
                $hex = ColorEngine::normalize($value);
                $hex !== null ? $theme['colors'][$key] = $hex : $errors["colors.{$key}"] = "{$label}: use a colour like #2563eb.";
            }
        }

        // Custom fonts first, so overrides can reference them.
        foreach ((array) ($input['custom_fonts'] ?? []) as $cf) {
            if (is_array($cf) && preg_match('/^custom-[a-z0-9-]{1,40}$/', (string) ($cf['id'] ?? ''))
                && preg_match('#^uploads/fonts/site-\d+/[a-z0-9-]+\.woff2$#', (string) ($cf['file'] ?? ''))
                && is_file(APP_ROOT . '/' . $cf['file'])) {
                $theme['custom_fonts'][] = [
                    'id'   => $cf['id'],
                    'name' => mb_substr(preg_replace('/[^\p{L}\p{N} \-]/u', '', (string) ($cf['name'] ?? 'Custom')) ?: 'Custom', 0, 40),
                    'file' => $cf['file'],
                ];
            }
        }
        $customIds = array_column(array_merge($theme['custom_fonts'], $customFonts), 'id');

        foreach ((array) ($input['overrides'] ?? []) as $name => $value) {
            if (!is_string($name) || !isset(ThemeSchema::TOKENS[$name]) || !is_scalar($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '') {
                continue; // empty = use the computed value
            }
            $clean = $this->validToken($name, $value, $customIds);
            if ($clean === null) {
                $errors["overrides.{$name}"] = ThemeSchema::TOKENS[$name][2] . ': invalid value.';
            } else {
                $theme['overrides'][$name] = $clean;
            }
        }

        if (is_string($input['custom_css'] ?? null)) {
            $theme['custom_css'] = CssSanitizer::clean($input['custom_css']);
        }
        return [$theme, $errors];
    }

    private function validToken(string $name, string $value, array $customFontIds): ?string
    {
        [, $type, , $extra] = ThemeSchema::TOKENS[$name] + [3 => null];
        return match ($type) {
            'color'  => ColorEngine::normalize($value),
            'font'   => $this->fonts->has($value) || in_array($value, $customFontIds, true) ? $value : null,
            'select' => array_key_exists($value, $extra) ? $value : null,
            'bool'   => in_array($value, ['0', '1'], true) ? $value : null,
            'number' => is_numeric($value) && $value >= $extra[0] && $value <= $extra[1] ? (string) (float) $value : null,
            'length' => preg_match(self::LENGTH, $value) ? $value : null,
            'shadow' => preg_match(self::SHADOW, $value) && !preg_match('/url|expression/i', $value) ? $value : null,
            default  => null,
        };
    }

    // -----------------------------------------------------------------
    // Resolution
    // -----------------------------------------------------------------

    /**
     * @param array      $theme       sanitized site theme
     * @param array|null $customPreset a saved preset (theme_presets row data) when theme.preset is "custom-N"
     */
    public function resolve(array $theme, ?array $customPreset = null): array
    {
        [$theme] = $this->sanitize($theme);

        // The preset layer: a system preset, or a saved preset on top of its base preset.
        $baseId = $theme['preset'];
        $layer = ['choices' => [], 'colors' => [], 'overrides' => [], 'custom_css' => ''];
        if (str_starts_with($baseId, 'custom-') && $customPreset !== null) {
            [$saved] = $this->sanitize($customPreset['theme'] ?? []);
            $baseId = (string) ($customPreset['base_preset'] ?? self::DEFAULT_PRESET);
            $layer = $saved;
            $theme['custom_fonts'] = array_merge($saved['custom_fonts'], $theme['custom_fonts']);
        }
        $preset = $this->preset($baseId) ?? $this->preset(self::DEFAULT_PRESET) ?? ['id' => self::DEFAULT_PRESET, 'name' => 'Modern', 'choices' => [], 'colors' => [], 'overrides' => [], 'header' => 'v1', 'footer' => 'v1'];

        $presetChoices = array_merge($this->defaultChoices(), $preset['choices'], $layer['choices']);
        $presetColors = array_merge(['primary' => '#2563eb', 'secondary' => '#0f172a', 'accent' => '#f59e0b'], $preset['colors'], $layer['colors']);
        $presetOverrides = array_merge($preset['overrides'], $layer['overrides']);

        $choices = array_merge($presetChoices, $theme['choices']);
        $colors = array_merge($presetColors, $theme['colors']);

        $baseline = $this->build($choices, $colors, $presetOverrides, []);
        $tokens = $this->build($choices, $colors, $presetOverrides, $theme['overrides']);
        // What the preset alone would give (for "differs from preset" indicators).
        $pristine = $this->build($presetChoices, $presetColors, $presetOverrides, []);

        return [
            'preset'         => $theme['preset'],
            'base_preset'    => $preset['id'],
            'preset_name'    => $customPreset['name'] ?? $preset['name'],
            // A saved preset remembers the header/footer variants it was saved with.
            'header'         => ($customPreset['header'] ?? '') ?: ($preset['header'] ?? 'v1'),
            'footer'         => ($customPreset['footer'] ?? '') ?: ($preset['footer'] ?? 'v1'),
            'choices'        => $choices,
            'colors'         => $colors,
            'preset_choices' => $presetChoices,
            'preset_colors'  => $presetColors,
            'overrides'      => $theme['overrides'],
            'baseline'       => $baseline,
            'pristine'       => $pristine,
            'tokens'         => $tokens,
            'classes'        => $this->classes($tokens, $choices, $preset['id']),
            // Saved preset CSS first, then the site's own (theme.custom_css holds only the site's).
            'custom_css'     => trim($layer['custom_css'] . "\n" . $theme['custom_css']),
            'custom_fonts'   => $theme['custom_fonts'],
            'theme'          => $theme,
        ];
    }

    private function defaultChoices(): array
    {
        return [
            'background' => 'light', 'layout' => 'full', 'font_pair' => 'outfit-inter', 'corners' => 'soft',
            'shadows' => 'soft', 'buttons' => 'filled', 'spacing' => 'normal', 'animation' => 'subtle',
        ];
    }

    private function build(array $choices, array $colors, array $presetOverrides, array $siteOverrides): array
    {
        $t = ThemeSchema::DEFAULTS;
        foreach (ThemeSchema::CHOICE_TOKENS as $key => $map) {
            $t = array_merge($t, $map[$choices[$key]] ?? []);
        }
        $pair = $this->fonts->pairs()[$choices['font_pair']] ?? ['heading' => 'outfit', 'body' => 'inter'];
        $t['font-heading'] = $pair['heading'];
        $t['font-body'] = $pair['body'];

        $t = array_merge($t, $this->palette($colors, $choices['background']));
        $t = array_merge($t, $presetOverrides, $siteOverrides);

        // A brand-colour override should still carry its derived shades unless those were overridden too.
        $explicit = array_merge($presetOverrides, $siteOverrides);
        foreach (['primary-hover' => 'hover', 'primary-contrast' => 'contrast'] as $token => $kind) {
            if (!isset($explicit[$token])) {
                $t[$token] = $kind === 'hover' ? ColorEngine::hover($t['primary']) : ColorEngine::bestText($t['primary']);
            }
        }

        // Heading sizes from base size + scale, unless set explicitly.
        $base = $this->px($t['font-size-base']);
        $r = (float) $t['type-scale'];
        $sizes = [
            'h1' => [3.0, 5.0], 'h2' => [2.1, 3.8], 'h3' => [1.15, 1.7], 'h4' => [1.0, 1.25], 'h5' => [0.5, 0.5], 'h6' => [0.0, 0.0],
        ];
        foreach ($sizes as $h => [$minExp, $maxExp]) {
            if (isset($explicit[$h])) {
                continue;
            }
            $min = round($base * $r ** $minExp);
            $max = round($base * $r ** $maxExp);
            $t[$h] = $min === $max ? "{$max}px" : sprintf('clamp(%dpx, %svw, %dpx)', $min, rtrim(rtrim(number_format($max / 12.8, 2, '.', ''), '0'), '.'), $max);
        }
        return $t;
    }

    /**
     * Full colour palette from the three brand colours and the background mode.
     * Neutrals take the secondary colour's hue so greys feel part of the brand.
     */
    public function palette(array $colors, string $mode): array
    {
        $primary = ColorEngine::normalize($colors['primary'] ?? '') ?? '#2563eb';
        $secondary = ColorEngine::normalize($colors['secondary'] ?? '') ?? '#0f172a';
        $accent = ColorEngine::normalize($colors['accent'] ?? '') ?? '#f59e0b';
        [$ph, $ps] = ColorEngine::toHsl($primary);
        [$nh, $ns] = ColorEngine::toHsl($secondary);
        $hsl = fn (float $h, float $s, float $l) => ColorEngine::fromHsl($h, $s, $l);

        if ($mode === 'dark') {
            $p = [
                'bg'        => $hsl($ph, min($ps, 30), 7),
                'surface'   => $hsl($ph, min($ps, 26), 11),
                'surface-2' => $hsl($ph, min($ps, 24), 15),
                'text'      => $hsl($nh, min($ns, 12), 80),
                'heading'   => $hsl($nh, min($ns, 10), 96),
                'muted'     => $hsl($nh, min($ns, 10), 64),
                'border'    => $hsl($ph, min($ps, 20), 21),
                'success'   => '#4ade80',
                'error'     => '#f87171',
            ];
            $p['footer-bg'] = $hsl($ph, min($ps, 30), 4);
            $p['page-outer'] = $hsl($ph, min($ps, 30), 3);
            $p['primary-light'] = ColorEngine::mix($primary, $p['bg'], 0.78);
            $shadow = ['rgba(0, 0, 0, 0.35)', 'rgba(0, 0, 0, 0.55)'];
        } else {
            $tint = $mode === 'tint';
            $p = [
                'bg'        => $tint ? ColorEngine::mix($primary, '#ffffff', 0.955) : '#ffffff',
                'surface'   => $tint ? '#ffffff' : ColorEngine::mix($primary, '#ffffff', 0.97),
                'surface-2' => ColorEngine::mix($primary, '#ffffff', $tint ? 0.9 : 0.935),
                'text'      => $hsl($nh, min($ns, 22), 24),
                'heading'   => $hsl($nh, min($ns, 30), 12),
                'muted'     => $hsl($nh, min($ns, 14), 42),
                'border'    => $hsl($tint ? $ph : $nh, min($tint ? $ps : $ns, 26), 88),
                'success'   => '#15803d',
                'error'     => '#b91c1c',
            ];
            $p['footer-bg'] = ColorEngine::luminance($secondary) < 0.06 ? $secondary : ColorEngine::shades($secondary)[900];
            $p['page-outer'] = ColorEngine::mix($secondary, '#ffffff', 0.9);
            $p['primary-light'] = ColorEngine::mix($primary, '#ffffff', 0.87);
            $shadow = [ColorEngine::rgba($hsl($nh, 40, 12), 0.07), ColorEngine::rgba($hsl($nh, 40, 8), 0.16)];
        }

        $p['primary'] = $primary;
        $p['secondary'] = $secondary;
        $p['accent'] = $accent;
        $p['link'] = $primary;
        $p['primary-hover'] = ColorEngine::hover($primary);
        $p['primary-dark'] = ColorEngine::mix($primary, '#000000', 0.28);
        $p['primary-contrast'] = ColorEngine::bestText($primary);
        $p['secondary-contrast'] = ColorEngine::bestText($secondary);
        $p['accent-contrast'] = ColorEngine::bestText($accent);
        // The accent as a text colour (small labels): the same hue, as dark or light as it must be to reach
        // 4.5:1 on every page background of this palette (page, card and alternate section).
        $p['accent-text'] = $accent;
        foreach ([$p['surface-2'], $p['surface'], $p['bg']] as $behind) {
            $p['accent-text'] = ColorEngine::fixContrast($p['accent-text'], $behind);
        }
        $p['footer-text'] = ColorEngine::luminance($p['footer-bg']) < 0.18 ? $hsl($nh, min($ns, 14), 80) : $hsl($nh, min($ns, 25), 20);
        $p['overlay'] = $hsl($nh, min($ns, 40), 8);
        $p['on-overlay'] = '#ffffff';
        $p['whatsapp'] = '#25d366';
        $p['whatsapp-contrast'] = '#ffffff';
        $p['shadow-color'] = $shadow[0];
        $p['shadow-color-strong'] = $shadow[1];
        return $p;
    }

    private function classes(array $t, array $choices, string $presetId): array
    {
        return [
            'theme-' . $presetId,
            'bg-' . $choices['background'],
            'layout-' . $t['layout'],
            'btn-style-' . $t['button-style'],
            'btn-hover-' . $t['button-hover'],
            'icons-' . $t['icon-style'],
            'images-' . $t['image-style'],
            'anim-' . $t['animation-level'],
            'anim-type-' . $t['animation-type'],
        ];
    }

    // -----------------------------------------------------------------
    // Output
    // -----------------------------------------------------------------

    /** ":root { --… }" for a resolved theme. */
    public function css(array $resolved): string
    {
        $t = $resolved['tokens'];
        $vars = [];
        $skip = ['font-heading', 'font-body', 'font-devanagari', 'layout', 'button-style', 'button-hover', 'button-gradient',
                 'button-size', 'button-uppercase', 'button-weight', 'icon-style', 'image-style', 'animation-level', 'animation-type', 'animation-duration'];
        foreach ($t as $name => $value) {
            if (!in_array($name, $skip, true)) {
                $vars[$name] = $value;
            }
        }
        foreach (['primary', 'secondary', 'accent'] as $brand) {
            foreach (ColorEngine::shades($t[$brand]) as $step => $hex) {
                $vars["{$brand}-{$step}"] = $hex;
            }
        }

        $custom = $resolved['custom_fonts'];
        $vars['font-heading'] = $this->fonts->stack($t['font-heading'], $t['font-devanagari'], $custom);
        $vars['font-body'] = $this->fonts->stack($t['font-body'], $t['font-devanagari'], $custom);

        [$py, $px, $fs] = match ($t['button-size']) {
            'sm'    => ['.55rem', '1.05rem', '.9rem'],
            'lg'    => ['1rem', '1.9rem', '1.075rem'],
            default => ['.8rem', '1.45rem', '1rem'],
        };
        $vars['btn-py'] = $py;
        $vars['btn-px'] = $px;
        $vars['btn-fs'] = $fs;
        $vars['btn-weight'] = $t['button-weight'];
        $vars['btn-transform'] = $t['button-uppercase'] === '1' ? 'uppercase' : 'none';
        $vars['btn-ls'] = $t['button-uppercase'] === '1' ? '.06em' : '0';
        $vars['btn-bg'] = $t['button-gradient'] === '1' ? 'linear-gradient(135deg, var(--primary), var(--accent))' : 'var(--primary)';
        $vars['anim-duration'] = (int) $t['animation-duration'] . 'ms';
        $vars['anim-distance'] = $t['animation-level'] === 'rich' ? '40px' : '18px';

        $lines = [];
        foreach ($vars as $name => $value) {
            $lines[] = "  --{$name}: {$value};";
        }
        return ":root {\n" . implode("\n", $lines) . "\n}\n";
    }

    /**
     * The visitor-toggle palette: a dark version of a light/tint theme, or a light
     * version of a dark theme, built from the same brand colours.
     * Applied when <html data-scheme="alt"> (set by the site's light/dark button).
     */
    public function altCss(array $resolved): string
    {
        $mode = $resolved['choices']['background'] === 'dark' ? 'light' : 'dark';
        $p = $this->palette($resolved['colors'], $mode);
        $p['link'] = ColorEngine::fixContrast($p['primary'], $p['bg']);
        $keys = ['bg', 'surface', 'surface-2', 'text', 'heading', 'muted', 'border', 'success', 'error', 'link',
                 'footer-bg', 'footer-text', 'page-outer', 'primary-light', 'shadow-color', 'shadow-color-strong', 'accent-text'];
        $lines = [];
        foreach ($keys as $k) {
            $lines[] = "  --{$k}: {$p[$k]};";
        }
        $lines[] = '  color-scheme: ' . ($mode === 'dark' ? 'dark' : 'light') . ';';
        return ":root[data-scheme=\"alt\"] {\n" . implode("\n", $lines) . "\n}\n";
    }

    /** Font id => weights the page needs, for FontLibrary::css(). */
    public function fontUses(array $resolved): array
    {
        $t = $resolved['tokens'];
        $uses = [];
        $uses[$t['font-heading']] = [(int) $t['weight-heading']];
        $uses[$t['font-body']] = array_merge($uses[$t['font-body']] ?? [], [(int) $t['weight-body'], (int) $t['weight-bold'], (int) $t['button-weight']]);
        return array_map(fn ($w) => array_values(array_unique($w)), $uses);
    }

    /**
     * WCAG AA checks with a suggested fix for each failure.
     * fix = ['field' => 'overrides[text]' | 'colors[primary]', 'value' => '#…']
     */
    public function contrastReport(array $resolved): array
    {
        $t = $resolved['tokens'];
        $checks = [
            ['text', 'Body text on background', 'text', 'bg', ColorEngine::AA_NORMAL],
            ['muted', 'Muted text on background', 'muted', 'bg', ColorEngine::AA_NORMAL],
            ['heading', 'Headings on background', 'heading', 'bg', ColorEngine::AA_LARGE],
            ['button', 'Button text on primary', 'primary-contrast', 'primary', ColorEngine::AA_NORMAL],
            ['link', 'Links / primary text on background', 'link', 'bg', ColorEngine::AA_NORMAL],
            ['card', 'Text on cards', 'text', 'surface', ColorEngine::AA_NORMAL],
            ['footer', 'Footer text', 'footer-text', 'footer-bg', ColorEngine::AA_NORMAL],
        ];
        $report = [];
        foreach ($checks as [$key, $label, $fg, $bg, $target]) {
            $ratio = ColorEngine::contrast($t[$fg], $t[$bg]);
            $row = [
                'key' => $key, 'label' => $label, 'fg' => $t[$fg], 'bg' => $t[$bg],
                'ratio' => round($ratio, 2), 'target' => $target, 'pass' => $ratio >= $target, 'fix' => null,
            ];
            if (!$row['pass']) {
                if ($key === 'button') {
                    $best = ColorEngine::bestText($t['primary'], '#000000', '#ffffff');
                    $row['fix'] = ColorEngine::contrast($best, $t['primary']) >= $target
                        ? ['field' => 'overrides[primary-contrast]', 'value' => $best, 'label' => "Use {$best} text"]
                        : ['field' => 'colors[primary]', 'value' => ColorEngine::fixContrast($t['primary'], '#ffffff', $target), 'label' => 'Darken primary'];
                } else {
                    $value = ColorEngine::fixContrast($t[$fg], $t[$bg], $target);
                    $row['fix'] = ['field' => "overrides[{$fg}]", 'value' => $value, 'label' => "Use {$value}"];
                }
            }
            $report[] = $row;
        }
        return $report;
    }

    private function px(string $length): float
    {
        if (preg_match('/^(\d*\.?\d+)px$/', $length, $m)) {
            return (float) $m[1];
        }
        if (preg_match('/^(\d*\.?\d+)r?em$/', $length, $m)) {
            return (float) $m[1] * 16;
        }
        return 16.0;
    }
}
