<?php
declare(strict_types=1);

namespace Engine;

/**
 * Item types (service, product, menu …) from blueprints/item-types/{type}.json:
 *   label, plural, icon, sort
 *   uses:        which common fields apply (category, short, long, price, discount, images, sku, cta, featured)
 *   names:       optional label overrides for common fields ({"name": "Dish name"})
 *   cta_default: {"type": "whatsapp", "label": "Order on WhatsApp"}
 *   extra:       SchemaForm fields stored in items.extra_json
 * A new type is one new JSON file.
 */
final class ItemTypes
{
    public const USES = ['category', 'short', 'long', 'price', 'discount', 'images', 'sku', 'cta', 'featured'];
    public const CTA_TYPES = ['whatsapp' => 'WhatsApp order', 'enquire' => 'WhatsApp enquiry', 'call' => 'Call', 'link' => 'Link', 'none' => 'No button'];
    public const STATUSES = ['active' => 'Active', 'hidden' => 'Hidden', 'out_of_stock' => 'Out of stock'];

    private const DEFAULT_NAMES = [
        'name' => 'Name', 'category' => 'Category', 'short' => 'Short description', 'long' => 'Long description',
        'price' => 'Price (₹)', 'discount' => 'Discounted price (₹)', 'images' => 'Images', 'sku' => 'SKU / code',
        'cta' => 'Button', 'featured' => 'Featured',
    ];

    private static ?self $instance = null;
    private array $types = [];
    private array $errors = [];

    public function __construct(string $dir)
    {
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $key = basename($file, '.json');
            $data = json_decode((string) file_get_contents($file), true);
            $problems = [];
            if (!preg_match('/^[a-z][a-z0-9_-]*$/', $key)) {
                $problems[] = 'File name must be lowercase letters, numbers, - or _.';
            }
            if (!is_array($data) || !is_string($data['label'] ?? null)) {
                $problems[] = 'Invalid JSON or missing "label".';
            } else {
                $uses = $data['uses'] ?? [];
                if (!is_array($uses) || array_diff($uses, self::USES)) {
                    $problems[] = '"uses" may only contain: ' . implode(', ', self::USES) . '.';
                }
                $problems = array_merge($problems, SectionRegistry::validateFieldList($data['extra'] ?? [], 'extra'));
                if (isset($data['cta_default']['type']) && !isset(self::CTA_TYPES[$data['cta_default']['type']])) {
                    $problems[] = 'cta_default.type is not a known button type.';
                }
            }
            if ($problems) {
                $this->errors[$key] = $problems;
                continue;
            }
            $this->types[$key] = [
                'key'         => $key,
                'label'       => $data['label'],
                'plural'      => (string) ($data['plural'] ?? $data['label'] . 's'),
                'icon'        => (string) ($data['icon'] ?? 'box'),
                'sort'        => (int) ($data['sort'] ?? 99),
                'uses'        => array_values($data['uses'] ?? []),
                'names'       => array_merge(self::DEFAULT_NAMES, is_array($data['names'] ?? null) ? $data['names'] : []),
                'cta_default' => array_merge(['type' => 'none', 'label' => '', 'value' => ''], is_array($data['cta_default'] ?? null) ? $data['cta_default'] : []),
                'extra'       => $data['extra'] ?? [],
            ];
        }
        uasort($this->types, fn ($a, $b) => $a['sort'] <=> $b['sort']);
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(APP_ROOT . '/blueprints/item-types');
    }

    public function all(): array
    {
        return $this->types;
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    public function get(string $type): ?array
    {
        return $this->types[$type] ?? null;
    }

    public function uses(string $type, string $field): bool
    {
        return in_array($field, $this->types[$type]['uses'] ?? [], true);
    }

    public function name(string $type, string $field): string
    {
        // "Price (₹)" → the current site's currency.
        return str_replace('(₹)', '(' . Region::current()->currencyLabel() . ')', $this->types[$type]['names'][$field] ?? self::DEFAULT_NAMES[$field] ?? $field);
    }

    public function extra(string $type): array
    {
        return $this->types[$type]['extra'] ?? [];
    }

    public function errors(): array
    {
        return $this->errors;
    }
}
