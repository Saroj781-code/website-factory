<?php
declare(strict_types=1);

namespace Engine;

use Twig\Markup;

/**
 * Items (ItemRepository rows) → template-ready views for an "items" field.
 *
 * Pure: gets rows, categories and an image resolver; touches no database.
 * Field value: {source: all|featured|category, category: "<id>", limit: 0-100 (0 = all), sort}.
 */
final class ItemPresenter
{
    public const SOURCES = ['all' => 'All items', 'featured' => 'Featured only', 'category' => 'One category'];
    public const SORTS = ['manual' => 'Manual order', 'price_asc' => 'Price: low to high', 'price_desc' => 'Price: high to low', 'newest' => 'Newest first', 'name' => 'Name A–Z'];
    public const MAX_LIMIT = 100;
    /** Item types that can have detail pages => the section type that lists them. */
    public const SECTION_FOR_TYPE = ['product' => 'products', 'service' => 'services', 'menu' => 'menu', 'team' => 'team'];

    /** @var array<int, array> category id => row */
    private array $categories = [];

    /**
     * @param array    $items      all item rows of the site (decoded: images, cta, extra)
     * @param array    $categories all item_categories rows of the site
     * @param callable $image      fn(string $value): ImageRef|string
     * @param array    $info       prepared Business info (whatsapp/phone hrefs)
     */
    public function __construct(
        private readonly array $items,
        array $categories,
        private readonly mixed $image,
        private readonly array $info,
        private readonly Placeholders $ph,
        private readonly mixed $itemUrl = null, // fn(array $row): ?string — detail page URL, null when off
    ) {
        foreach ($categories as $c) {
            $this->categories[(int) $c['id']] = $c;
        }
    }

    public static function normalizeConfig(mixed $value, array $default = []): array
    {
        $v = is_array($value) ? $value : [];
        $d = $default + ['source' => 'all', 'category' => '', 'limit' => 0, 'sort' => 'manual'];
        $source = (string) ($v['source'] ?? $d['source']);
        $sort = (string) ($v['sort'] ?? $d['sort']);
        $limit = $v['limit'] ?? $d['limit'];
        return [
            'source'   => isset(self::SOURCES[$source]) ? $source : 'all',
            'category' => preg_match('/^\d+$/', (string) ($v['category'] ?? $d['category'])) ? (string) ($v['category'] ?? $d['category']) : '',
            'limit'    => is_numeric($limit) ? max(0, min(self::MAX_LIMIT, (int) $limit)) : 0,
            'sort'     => isset(self::SORTS[$sort]) ? $sort : 'manual',
        ];
    }

    /**
     * @return array{items: array, categories: array} items + the categories they belong to (in category order),
     *         so templates can show a flat list or group by category.
     */
    public function present(string $type, array $config): array
    {
        $config = self::normalizeConfig($config);
        $rows = array_values(array_filter($this->items, function ($i) use ($type, $config) {
            if ($i['type'] !== $type || $i['status'] === 'hidden') {
                return false;
            }
            return match ($config['source']) {
                'featured' => (bool) $i['is_featured'],
                'category' => (string) $i['category_id'] === $config['category'],
                default    => true,
            };
        }));

        usort($rows, match ($config['sort']) {
            'price_asc'  => fn ($a, $b) => [self::effectivePrice($a) ?? PHP_FLOAT_MAX, $a['sort']] <=> [self::effectivePrice($b) ?? PHP_FLOAT_MAX, $b['sort']],
            'price_desc' => fn ($a, $b) => [self::effectivePrice($b) ?? -1, $a['sort']] <=> [self::effectivePrice($a) ?? -1, $b['sort']],
            'newest'     => fn ($a, $b) => [$b['created_at'], (int) $b['id']] <=> [$a['created_at'], (int) $a['id']],
            'name'       => fn ($a, $b) => strnatcasecmp($a['name'], $b['name']),
            default      => fn ($a, $b) => [(int) $a['sort'], (int) $a['id']] <=> [(int) $b['sort'], (int) $b['id']],
        });
        if ($config['limit'] > 0) {
            $rows = array_slice($rows, 0, $config['limit']);
        }

        $views = array_map(fn ($i) => $this->view($i), $rows);

        // Groups in category order; uncategorized last.
        $groups = [];
        foreach ($views as $v) {
            $key = $v['category_id'] ?? 0;
            $groups[$key] ??= [
                'id'    => $key,
                'name'  => $v['category'],
                'slug'  => $key ? (string) $this->categories[$key]['slug'] : 'other',
                'sort'  => $key ? (int) $this->categories[$key]['sort'] : PHP_INT_MAX,
                'items' => [],
            ];
            $groups[$key]['items'][] = $v;
        }
        usort($groups, fn ($a, $b) => [$a['sort'], $a['id']] <=> [$b['sort'], $b['id']]);

        return ['items' => $views, 'categories' => $groups];
    }

    /** One item's template view (detail pages). */
    public function one(array $i): array
    {
        return $this->view($i);
    }

    private function view(array $i): array
    {
        $types = ItemTypes::instance();
        $type = (string) $i['type'];
        $price = is_numeric($i['price'] ?? null) ? (float) $i['price'] : null;
        $sale = is_numeric($i['discount_price'] ?? null) ? (float) $i['discount_price'] : null;
        $hasSale = $sale !== null && $price !== null && $sale < $price;
        $shown = $hasSale ? $sale : ($price ?? $sale);
        $outOfStock = $i['status'] === 'out_of_stock';
        $catId = $i['category_id'] ? (int) $i['category_id'] : null;
        $category = $catId !== null && isset($this->categories[$catId]) ? (string) $this->categories[$catId]['name'] : '';

        $images = array_values(array_filter(array_map(fn ($v) => ($this->image)((string) $v), $i['images'])));

        // Extra fields: raw value + display text (option label for selects).
        $extra = [];
        $extraText = [];
        foreach ($types->extra($type) as $f) {
            $value = $i['extra'][$f['name']] ?? ($f['default'] ?? ($f['type'] === 'toggle' ? false : ''));
            $extra[$f['name']] = match ($f['type']) {
                'image'         => ($this->image)((string) $value),
                'text', 'textarea' => $this->ph->text((string) $value),
                default         => $value,
            };
            $extraText[$f['name']] = match ($f['type']) {
                'select' => (string) ($f['options'][(string) $value] ?? ''),
                'toggle' => $value ? $f['label'] : '',
                'image'  => '',
                default  => is_scalar($value) ? $this->ph->text((string) $value) : '',
            };
        }

        $name = $this->ph->text((string) $i['name']);
        return [
            'id'               => (int) $i['id'],
            'type'             => $type,
            'name'             => $name,
            'slug'             => (string) $i['slug'],
            'alt_lang'         => self::lang((string) ($extraText['name_alt'] ?? '')), // of the second-language name
            'url'              => $this->itemUrl ? ($this->itemUrl)($i) : null, // detail page, when switched on
            'short'            => $this->ph->text((string) ($i['short_description'] ?? '')),
            'long'             => new Markup($this->ph->html((string) ($i['description'] ?? '')), 'UTF-8'), // sanitized on save
            'sku'              => (string) ($i['sku'] ?? ''),
            'category_id'      => $catId !== null && $category !== '' ? $catId : null,
            'category'         => $category,
            'category_slug'    => $category !== '' ? (string) $this->categories[$catId]['slug'] : 'other',
            'price'            => $shown,
            'price_label'      => Money::inr($shown),
            'mrp'              => $hasSale ? $price : null,
            'mrp_label'        => $hasSale ? Money::inr($price) : '',
            'discount_percent' => $hasSale ? Money::discountPercent($price, $sale) : 0,
            'image'            => $images[0] ?? '',
            'images'           => $images,
            'thumb'            => $images[0] ?? $this->categoryImage($catId),
            'thumb_own'        => isset($images[0]),
            'featured'         => (bool) $i['is_featured'],
            'out_of_stock'     => $outOfStock,
            'extra'            => $extra,
            'extra_text'       => $extraText,
            'cta'              => $this->cta($i['cta'] ?: $types->get($type)['cta_default'] ?? [], $name, $shown, $outOfStock),
        ];
    }

    /** @var array<int, mixed> category id => ImageRef|'' (resolved once per category) */
    private array $categoryImages = [];

    /** The category's photo (item_categories.image): stands in for items without a photo of their own. */
    private function categoryImage(?int $catId): mixed
    {
        if ($catId === null || !isset($this->categories[$catId])) {
            return '';
        }
        return $this->categoryImages[$catId] ??= ($this->image)((string) ($this->categories[$catId]['image'] ?? ''));
    }

    /** Language code of a text by its script, for the lang attribute ('' for Latin). */
    private static function lang(string $text): string
    {
        return match (FontLibrary::detectScripts($text)[0] ?? '') {
            'arabic'     => 'ar',
            'devanagari' => 'hi',
            'oriya'      => 'or',
            default      => '',
        };
    }

    private function cta(array $cta, string $name, ?float $price, bool $outOfStock): array
    {
        $type = (string) ($cta['type'] ?? 'none');
        $label = $this->ph->text(trim((string) ($cta['label'] ?? '')));
        $value = trim((string) ($cta['value'] ?? ''));
        $href = '';
        $external = false;
        $wa = $this->info['whatsapp']['href'] ?? '';
        switch ($type) {
            case 'whatsapp':
                $text = Region::current()->orderText($name, $price !== null ? Money::format($price) : '');
                $href = $wa !== '' ? $wa . '?text=' . rawurlencode($text) : '';
                $external = true;
                $label = $label !== '' ? $label : 'Order on WhatsApp';
                break;
            case 'enquire':
                $text = Region::current()->enquireText($name);
                $href = $wa !== '' ? $wa . '?text=' . rawurlencode($text) : '';
                $external = true;
                $label = $label !== '' ? $label : 'Enquire';
                break;
            case 'call':
                $href = $value !== '' ? 'tel:' . UrlRules::phoneDigits($value) : ($this->info['phone']['href'] ?? '');
                $label = $label !== '' ? $label : 'Call now';
                break;
            case 'link':
                $href = UrlRules::isLink($value) ? $value : '';
                $external = UrlRules::isHttpUrl($value);
                $label = $label !== '' ? $label : 'View';
                break;
        }
        // Out of stock: no ordering, but enquiries / calls still work.
        if ($outOfStock && $type === 'whatsapp') {
            $label = 'Out of stock';
        }
        return [
            'type'     => $type,
            'label'    => $label,
            'href'     => $href,
            'external' => $external,
            'enabled'  => $type !== 'none' && $href !== '' && !($outOfStock && $type === 'whatsapp'),
            'icon'     => match ($type) { 'whatsapp', 'enquire' => 'whatsapp', 'call' => 'telephone', 'link' => 'arrow-right', default => '' },
        ];
    }

    private static function effectivePrice(array $i): ?float
    {
        $price = is_numeric($i['price'] ?? null) ? (float) $i['price'] : null;
        $sale = is_numeric($i['discount_price'] ?? null) ? (float) $i['discount_price'] : null;
        return $sale !== null && ($price === null || $sale < $price) ? $sale : $price;
    }
}
