<?php
declare(strict_types=1);

namespace Engine;

/**
 * Discovers section packages in sections/{type}/ and validates their schema.
 *
 * A package is: schema.json + one {variant}.twig per variant + optional style.css
 * and preview.png. Adding a folder is all it takes to add a section type —
 * broken packages are skipped and reported, never fatal.
 */
final class SectionRegistry
{
    public const FIELD_TYPES = ['text', 'textarea', 'richtext', 'number', 'select', 'toggle', 'image', 'gallery', 'cta', 'repeater', 'color', 'date', 'heading', 'items', 'html', 'document'];
    public const CTA_TYPES = ['whatsapp' => 'WhatsApp', 'call' => 'Call', 'link' => 'Link', 'scroll' => 'Scroll to section'];

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]*$/';
    private const TYPE_PATTERN = '/^[a-z][a-z0-9-]*$/';
    private const VARIANT_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';
    private const HARDCODED_COLOR = '/#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?)\s*\(/';

    private static ?self $instance = null;

    /** @var array<string, array> type => definition */
    private array $sections = [];
    /** @var array<string, string[]> type => fatal problems (package skipped) */
    private array $errors = [];
    /** @var array<string, string[]> type => non-fatal problems */
    private array $warnings = [];

    public function __construct(private readonly string $dir)
    {
        $this->scan();
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(APP_ROOT . '/sections');
    }

    /** @return array<string, array> */
    public function all(): array
    {
        return $this->sections;
    }

    public function has(string $type): bool
    {
        return isset($this->sections[$type]);
    }

    public function get(string $type): ?array
    {
        return $this->sections[$type] ?? null;
    }

    public function hasVariant(string $type, string $variant): bool
    {
        return isset($this->sections[$type]['variants'][$variant]);
    }

    public function firstVariant(string $type): string
    {
        return (string) array_key_first($this->sections[$type]['variants'] ?? []);
    }

    /** Twig name of a variant template, e.g. "@sections/hero/v1.twig". */
    public function template(string $type, string $variant): string
    {
        return "@sections/{$type}/{$variant}.twig";
    }

    public function css(string $type): string
    {
        return $this->sections[$type]['css'] ?? '';
    }

    public function js(string $type): string
    {
        return $this->sections[$type]['js'] ?? '';
    }

    /**
     * Preview image for the "Add section" dialog: previews/{variant}.png, else preview.png.
     * (sections/ is not web-accessible; admin/section-preview.php serves the file.)
     */
    public function previewFile(string $type, string $variant = ''): ?string
    {
        if (!$this->has($type)) {
            return null;
        }
        foreach ([$variant !== '' && $this->hasVariant($type, $variant) ? "{$this->dir}/{$type}/previews/{$variant}.png" : '', "{$this->dir}/{$type}/preview.png"] as $file) {
            if ($file !== '' && is_file($file)) {
                return $file;
            }
        }
        return null;
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function warnings(): array
    {
        return $this->warnings;
    }

    private function scan(): void
    {
        $dirs = glob($this->dir . '/*', GLOB_ONLYDIR) ?: [];
        sort($dirs);
        foreach ($dirs as $path) {
            $type = basename($path);
            if (str_starts_with($type, '_') || str_starts_with($type, '.')) {
                continue; // private helpers, e.g. sections/_shared
            }
            if (!preg_match(self::TYPE_PATTERN, $type)) {
                $this->errors[$type] = ['Folder name must be lowercase letters, numbers and hyphens.'];
                continue;
            }
            [$definition, $problems, $warnings] = self::loadPackage($type, $path);
            if ($warnings) {
                $this->warnings[$type] = $warnings;
            }
            if ($problems) {
                $this->errors[$type] = $problems;
            } else {
                $this->sections[$type] = $definition;
            }
        }
    }

    /**
     * Load and validate one package folder (also used for layouts/headers and layouts/footers).
     * @return array{0: array, 1: string[], 2: string[]} [definition, fatal problems, warnings]
     */
    /** Validate a standalone SchemaForm field list (item types, etc.). @return string[] problems */
    public static function validateFieldList(array $fields, string $context = 'fields'): array
    {
        $problems = [];
        if (!array_is_list($fields)) {
            return ["{$context} must be an array."];
        }
        self::validateFields($fields, [], $context, false, $problems);
        return $problems;
    }

    public static function loadPackage(string $type, string $path): array
    {
        $problems = [];
        $warnings = [];
        $definition = self::load($type, $path, $problems, $warnings);
        return [$definition, $problems, $warnings];
    }

    private static function load(string $type, string $path, array &$problems, array &$warnings): array
    {
        $schemaFile = $path . '/schema.json';
        if (!is_file($schemaFile)) {
            $problems[] = 'schema.json is missing.';
            return [];
        }
        $schema = json_decode((string) file_get_contents($schemaFile), true);
        if (!is_array($schema)) {
            $problems[] = 'schema.json is not valid JSON: ' . json_last_error_msg();
            return [];
        }

        if (!is_string($schema['label'] ?? null) || $schema['label'] === '') {
            $problems[] = '"label" is required.';
        }

        $variants = $schema['variants'] ?? null;
        if (!is_array($variants) || !$variants || array_is_list($variants)) {
            $problems[] = '"variants" must be an object like {"v1": "Description"}.';
            $variants = [];
        }
        foreach ($variants as $key => $label) {
            if (!preg_match(self::VARIANT_PATTERN, (string) $key)) {
                $problems[] = "Variant key \"{$key}\" is invalid.";
            } elseif (!is_file("{$path}/{$key}.twig")) {
                $problems[] = "Template {$key}.twig is missing.";
            }
        }

        $fields = $schema['fields'] ?? null;
        if (!is_array($fields) || !array_is_list($fields)) {
            $problems[] = '"fields" must be an array.';
            $fields = [];
        }
        self::validateFields($fields, array_map('strval', array_keys($variants)), 'fields', true, $problems);

        $css = '';
        if (is_file($path . '/style.css')) {
            $css = (string) file_get_contents($path . '/style.css');
            if (preg_match(self::HARDCODED_COLOR, self::stripCssComments($css))) {
                $warnings[] = 'style.css contains a hard-coded colour — use var(--...) theme tokens instead.';
            }
        }

        // Optional script.js: inlined once per page when the section type is used.
        $js = '';
        if (is_file($path . '/script.js')) {
            $js = (string) file_get_contents($path . '/script.js');
            if (stripos($js, '</script') !== false) {
                $problems[] = 'script.js must not contain "</script" (it is inlined into the page).';
            }
        }

        return [
            'type'        => $type,
            'label'       => (string) ($schema['label'] ?? $type),
            // single-page menu: a short title, and whether the type is listed there without its own menu label
            'menu_title'  => is_string($schema['menu_title'] ?? null) && $schema['menu_title'] !== '' ? $schema['menu_title'] : (string) ($schema['label'] ?? $type),
            'in_menu'     => ($schema['in_menu'] ?? true) !== false,
            'description' => (string) ($schema['description'] ?? ''),
            'variants'    => array_map('strval', $variants),
            'fields'      => $fields,
            'css'         => $css,
            'js'          => $js,
            'hide_if_empty' => array_values(array_filter((array) ($schema['hide_if_empty'] ?? []), 'is_string')),
            'requires_info' => array_values(array_filter((array) ($schema['requires_info'] ?? []), 'is_string')),
            'expire'        => isset($schema['expire']['list'], $schema['expire']['date']) ? ['list' => (string) $schema['expire']['list'], 'date' => (string) $schema['expire']['date']] : null,
        ];
    }

    private static function validateFields(array $fields, array $variantKeys, string $ctx, bool $allowRepeater, array &$problems): void
    {
        $seen = [];
        foreach ($fields as $i => $field) {
            $where = "{$ctx}[{$i}]";
            if (!is_array($field)) {
                $problems[] = "{$where} must be an object.";
                continue;
            }
            $name = $field['name'] ?? '';
            $type = $field['type'] ?? '';
            $where = "{$ctx}.{$name}";

            if (!is_string($name) || !preg_match(self::NAME_PATTERN, $name)) {
                $problems[] = "{$ctx}[{$i}]: \"name\" must be snake_case.";
                continue;
            }
            if (isset($seen[$name])) {
                $problems[] = "{$where}: duplicate field name.";
            }
            $seen[$name] = true;

            if (!in_array($type, self::FIELD_TYPES, true)) {
                $problems[] = "{$where}: unknown type \"{$type}\".";
                continue;
            }
            if (!is_string($field['label'] ?? null) || $field['label'] === '') {
                $problems[] = "{$where}: \"label\" is required.";
            }
            if (isset($field['variants']) && (!is_array($field['variants']) || array_diff($field['variants'], $variantKeys))) {
                $problems[] = "{$where}: \"variants\" must list existing variant keys.";
            }

            switch ($type) {
                case 'select':
                    $options = $field['options'] ?? null;
                    if (!is_array($options) || !$options || array_is_list($options)) {
                        $problems[] = "{$where}: \"options\" must be an object like {\"value\": \"Label\"}.";
                    } elseif (isset($field['default']) && !array_key_exists((string) $field['default'], $options)) {
                        $problems[] = "{$where}: default is not one of the options.";
                    }
                    break;
                case 'number':
                    foreach (['min', 'max', 'default'] as $k) {
                        if (isset($field[$k]) && !is_int($field[$k]) && !is_float($field[$k])) {
                            $problems[] = "{$where}: \"{$k}\" must be a number.";
                        }
                    }
                    break;
                case 'heading':
                    if (!$allowRepeater) {
                        $problems[] = "{$where}: headings can't be used inside a repeater.";
                    }
                    break;
                case 'color':
                    if (isset($field['default']) && $field['default'] !== '' && ColorEngine::normalize((string) $field['default']) === null) {
                        $problems[] = "{$where}: default must be a hex colour.";
                    }
                    break;
                case 'cta':
                    $ctaType = $field['default']['type'] ?? 'link';
                    if (isset($field['default']) && (!is_array($field['default']) || !isset(self::CTA_TYPES[$ctaType]))) {
                        $problems[] = "{$where}: default must be {label, type, value} with a valid type.";
                    }
                    break;
                case 'items':
                    if (!$allowRepeater) {
                        $problems[] = "{$where}: an items list can't be used here.";
                    } elseif (!is_string($field['item_type'] ?? null) || !ItemTypes::instance()->has($field['item_type'])) {
                        $problems[] = "{$where}: \"item_type\" must be a known item type (blueprints/item-types).";
                    }
                    break;
                case 'repeater':
                    if (!$allowRepeater) {
                        $problems[] = "{$where}: repeaters cannot be nested.";
                        break;
                    }
                    if (!is_array($field['fields'] ?? null) || !$field['fields'] || !array_is_list($field['fields'])) {
                        $problems[] = "{$where}: repeater needs a \"fields\" array.";
                        break;
                    }
                    if (isset($field['default']) && (!is_array($field['default']) || !array_is_list($field['default']))) {
                        $problems[] = "{$where}: repeater default must be a list of items.";
                    }
                    self::validateFields($field['fields'], $variantKeys, $where, false, $problems);
                    break;
            }
        }
    }

    private static function stripCssComments(string $css): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', $css);
    }
}
