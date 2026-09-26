<?php
declare(strict_types=1);

namespace Engine;

/**
 * The site "chrome": header, footer and always-available elements.
 * Each is a package in the same format as a section (schema.json + {variant}.twig +
 * style.css), living in layouts/headers, layouts/footers and layouts/elements.
 * Their settings are stored in sites.settings_json:
 *   {"header": {"variant": "v3", "settings": {...}}, "footer": {...}, "elements": {"settings": {...}}}
 */
final class LayoutRegistry
{
    public const PARTS = ['header' => 'headers', 'footer' => 'footers', 'elements' => 'elements'];

    private static ?self $instance = null;
    private array $packages = [];
    private array $errors = [];

    public function __construct(private readonly string $layoutsDir)
    {
        foreach (self::PARTS as $part => $dir) {
            [$definition, $problems] = SectionRegistry::loadPackage($part, "{$layoutsDir}/{$dir}");
            if ($problems) {
                $this->errors[$part] = $problems;
            } else {
                $this->packages[$part] = $definition;
            }
        }
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(APP_ROOT . '/layouts');
    }

    public function get(string $part): ?array
    {
        return $this->packages[$part] ?? null;
    }

    public function fields(string $part): array
    {
        return $this->packages[$part]['fields'] ?? [];
    }

    /** @return array<string,string> variant => label */
    public function variants(string $part): array
    {
        return $this->packages[$part]['variants'] ?? [];
    }

    public function hasVariant(string $part, string $variant): bool
    {
        return isset($this->packages[$part]['variants'][$variant]);
    }

    /** Variant to use: the site's choice, else the preset default, else the first one. */
    public function variant(string $part, string $chosen, string $presetDefault): string
    {
        foreach ([$chosen, $presetDefault] as $v) {
            if ($v !== '' && $this->hasVariant($part, $v)) {
                return $v;
            }
        }
        return (string) array_key_first($this->variants($part));
    }

    public function template(string $part, string $variant): string
    {
        return '@' . self::PARTS[$part] . "/{$variant}.twig";
    }

    /** CSS of header + footer + elements. */
    public function css(): string
    {
        return implode("\n", array_map(fn ($p) => $p['css'], $this->packages));
    }

    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Stored settings completed with defaults (for forms and comparisons).
     * Unlike clean(), a missing value means "default", not "empty".
     */
    public function normalize(array $stored, SchemaForm $form): array
    {
        $settings = [];
        foreach (array_keys($this->packages) as $part) {
            $variant = (string) ($stored[$part]['variant'] ?? '');
            $settings[$part] = [
                'variant'  => $this->hasVariant($part, $variant) ? $variant : '',
                'settings' => $form->normalize($this->fields($part), is_array($stored[$part]['settings'] ?? null) ? $stored[$part]['settings'] : []),
            ];
        }
        return $settings;
    }

    /**
     * Clean posted settings for all parts.
     * @return array{0: array, 1: array<string,string>} [settings_json array, errors keyed "part.path"]
     */
    public function clean(array $input, SchemaForm $form): array
    {
        $settings = [];
        $errors = [];
        foreach (array_keys(self::PARTS) as $part) {
            if (!isset($this->packages[$part])) {
                continue;
            }
            [$content, $partErrors] = $form->clean($this->fields($part), $input[$part]['settings'] ?? []);
            $variant = (string) ($input[$part]['variant'] ?? '');
            $settings[$part] = [
                'variant'  => $this->hasVariant($part, $variant) ? $variant : '',
                'settings' => $content,
            ];
            foreach ($partErrors as $path => $message) {
                $errors["{$part}.{$path}"] = $message;
            }
        }
        return [$settings, $errors];
    }
}
