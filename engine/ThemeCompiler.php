<?php
declare(strict_types=1);

namespace Engine;

/**
 * theme_json → ":root { --primary: …; }".
 *
 * A theme preset lives in themes/{preset}/tokens.json. A site's theme_json can
 * pick a preset and override single tokens:
 *   {"preset": "modern", "colors": {"primary": "#e11d48"}, "sizes": {"radius": "4px"}}
 * Every value is validated, so theme_json can never inject arbitrary CSS.
 * Unknown or invalid values fall back to the preset, then to the "modern" preset.
 */
final class ThemeCompiler
{
    public const DEFAULT_PRESET = 'modern';

    /** Token groups and the CSS variable prefix each one maps to. */
    private const GROUPS = [
        'colors'  => '',        // --primary, --text ...
        'fonts'   => 'font-',   // --font-heading, --font-body
        'sizes'   => '',        // --radius, --space-section, --container ...
        'shadows' => '',        // --shadow
    ];

    private const TOKEN_NAME = '/^[a-z][a-z0-9-]*$/';

    public function __construct(private readonly string $themesDir)
    {
    }

    /** @return string[] available preset names */
    public function presets(): array
    {
        $out = [];
        foreach (glob($this->themesDir . '/*/tokens.json') ?: [] as $file) {
            $out[] = basename(dirname($file));
        }
        return $out;
    }

    /** Resolved tokens (preset + overrides), grouped. */
    public function tokens(array $theme): array
    {
        $base = $this->loadPreset(self::DEFAULT_PRESET);
        $preset = is_string($theme['preset'] ?? null) && in_array($theme['preset'], $this->presets(), true)
            ? $theme['preset'] : self::DEFAULT_PRESET;
        $tokens = $this->merge($base, $this->loadPreset($preset));
        return $this->merge($tokens, $theme);
    }

    public function compile(array $theme): string
    {
        $lines = [];
        foreach ($this->tokens($theme) as $group => $values) {
            foreach ($values as $name => $value) {
                $lines[] = '  --' . self::GROUPS[$group] . $name . ': ' . $value . ';';
            }
        }
        return ":root {\n" . implode("\n", $lines) . "\n}\n";
    }

    private function loadPreset(string $preset): array
    {
        $file = $this->themesDir . '/' . $preset . '/tokens.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        return $this->merge(array_fill_keys(array_keys(self::GROUPS), []), is_array($data) ? $data : []);
    }

    /** Copy valid values from $overrides into $tokens. */
    private function merge(array $tokens, array $overrides): array
    {
        foreach (self::GROUPS as $group => $_) {
            $tokens[$group] ??= [];
            if (!is_array($overrides[$group] ?? null)) {
                continue;
            }
            foreach ($overrides[$group] as $name => $value) {
                if (is_string($name) && preg_match(self::TOKEN_NAME, $name) && is_string($value) && $this->isValid($group, $value)) {
                    $tokens[$group][$name] = trim($value);
                }
            }
        }
        return $tokens;
    }

    private function isValid(string $group, string $value): bool
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 200 || preg_match('/[;{}<>\\\\]|\/\*|url\s*\(|expression|@import/i', $value)) {
            return false;
        }
        return match ($group) {
            'colors'  => (bool) preg_match('/^(#[0-9a-fA-F]{3,8}|(rgb|hsl)a?\([0-9.,%\s\/]+\)|transparent|currentColor)$/', $value),
            'fonts'   => (bool) preg_match('/^[A-Za-z0-9 ,\'"\-]+$/', $value),
            'sizes'   => (bool) preg_match('/^[0-9a-z.%()+\-*\/,\s]+$/i', $value),
            'shadows' => (bool) preg_match('/^[0-9a-z.%()#,\-\s]+$/i', $value),
            default   => false,
        };
    }
}
