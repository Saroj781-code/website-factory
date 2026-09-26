<?php
declare(strict_types=1);

use Engine\ItemTypes;
use Engine\Money;
use Engine\PhoneRules;
use Engine\SchemaForm;
use Engine\UrlRules;

/**
 * The item edit form: SchemaForm fields for the common columns (only those the type uses),
 * checks beyond SchemaForm (prices, SKU, images, button), and the save payload.
 * Shared by the edit page and the importer.
 */
final class ItemForm
{
    public const PRICE_MAX = 999999999;
    public const IMAGES_MAX = 10;

    /** @return array<string, array> group => SchemaForm fields ("main" and "side") */
    public static function fields(string $type, array $categoryOptions): array
    {
        $t = ItemTypes::instance();
        $n = fn (string $f) => $t->name($type, $f);
        $uses = fn (string $f) => $t->uses($type, $f);

        $main = [['name' => 'name', 'type' => 'text', 'label' => $n('name'), 'required' => true, 'max' => 200]];
        if ($uses('short')) {
            $main[] = ['name' => 'short', 'type' => 'textarea', 'label' => $n('short'), 'max' => 300, 'rows' => 2];
        }
        if ($uses('long')) {
            $main[] = ['name' => 'long', 'type' => 'richtext', 'label' => $n('long'), 'max' => 5000];
        }
        if ($uses('images')) {
            $main[] = ['name' => 'images', 'type' => 'gallery', 'label' => $n('images'), 'max_items' => self::IMAGES_MAX,
                       'help' => 'The first image is the main one.'];
        }

        $side = [['name' => 'status', 'type' => 'select', 'label' => 'Status', 'options' => ItemTypes::STATUSES, 'default' => 'active']];
        if ($uses('featured')) {
            $side[] = ['name' => 'is_featured', 'type' => 'toggle', 'label' => $n('featured') . ' (for “Featured only” lists)'];
        }
        if ($uses('category')) {
            $side[] = ['name' => 'category_id', 'type' => 'select', 'label' => $n('category'), 'options' => ['' => '— Uncategorized —'] + $categoryOptions];
            $side[] = ['name' => 'new_category', 'type' => 'text', 'label' => 'or new category', 'max' => 150, 'placeholder' => 'Type a name to create it'];
        }
        if ($uses('price')) {
            $side[] = ['name' => 'price', 'type' => 'text', 'label' => $n('price'), 'max' => 20, 'placeholder' => '1499'];
        }
        if ($uses('discount')) {
            $side[] = ['name' => 'discount_price', 'type' => 'text', 'label' => $n('discount'), 'max' => 20,
                       'help' => 'Optional. Shown as the price, with the regular price struck through and “% off”.'];
        }
        if ($uses('sku')) {
            $side[] = ['name' => 'sku', 'type' => 'text', 'label' => $n('sku'), 'max' => 60];
        }
        if ($uses('cta')) {
            $side[] = ['name' => 'cta_type', 'type' => 'select', 'label' => $n('cta'), 'options' => ItemTypes::CTA_TYPES];
            $side[] = ['name' => 'cta_label', 'type' => 'text', 'label' => 'Button text', 'max' => 40, 'placeholder' => 'Empty = automatic',
                       'show_if' => ['cta_type' => ['whatsapp', 'enquire', 'call', 'link']]];
            $side[] = ['name' => 'cta_value', 'type' => 'text', 'label' => 'Link / phone', 'max' => 500,
                       'help' => 'Link: https://… or /page. Call: empty = Business info phone.', 'show_if' => ['cta_type' => ['call', 'link']]];
        }
        $side[] = ['name' => 'slug', 'type' => 'text', 'label' => 'Slug', 'max' => 150, 'help' => 'Empty = made from the name.'];

        return ['main' => $main, 'side' => $side];
    }

    /** Form values of a new item. */
    public static function defaults(string $type): array
    {
        $cta = ItemTypes::instance()->get($type)['cta_default'];
        return ['status' => 'active', 'cta_type' => $cta['type'], 'cta_label' => $cta['label'], 'cta_value' => $cta['value']];
    }

    /** Stored item → form values. */
    public static function values(array $item): array
    {
        return [
            'name' => $item['name'], 'slug' => $item['slug'], 'short' => (string) ($item['short_description'] ?? ''),
            'long' => (string) ($item['description'] ?? ''), 'images' => $item['images'],
            'status' => $item['status'], 'is_featured' => (bool) $item['is_featured'],
            'category_id' => (string) ($item['category_id'] ?? ''), 'new_category' => '',
            'price' => self::plainPrice($item['price']), 'discount_price' => self::plainPrice($item['discount_price']),
            'sku' => (string) ($item['sku'] ?? ''),
            'cta_type' => (string) ($item['cta']['type'] ?? 'none'), 'cta_label' => (string) ($item['cta']['label'] ?? ''),
            'cta_value' => (string) ($item['cta']['value'] ?? ''),
        ];
    }

    /**
     * Clean POSTed values of both groups + the type's extra fields.
     * @return array{0: array values, 1: array extra, 2: array errors, 3: array extraErrors}
     */
    public static function clean(SchemaForm $form, string $type, array $categoryOptions, array $post, array $extraPost): array
    {
        $groups = self::fields($type, $categoryOptions);
        [$values, $errors] = $form->clean(array_merge($groups['main'], $groups['side']), $post);
        [$extra, $extraErrors] = $form->clean(ItemTypes::instance()->extra($type), $extraPost);
        return [$values, $extra, $errors, $extraErrors];
    }

    /**
     * Checks beyond the field types, and the ItemRepository::save() payload.
     * $values must be cleaned; missing keys (fields the type doesn't use) are treated as empty.
     * A "new_category" is only reported here — the caller creates it after all checks pass.
     * @return array{0: array data, 1: array<string,string> errors}
     */
    public static function check(int $siteId, string $type, array $values, array $extra, ?int $id = null): array
    {
        $errors = [];
        $v = fn (string $k) => $values[$k] ?? '';

        $price = Money::parse((string) $v('price'));
        $sale = Money::parse((string) $v('discount_price'));
        foreach (['price' => $price, 'discount_price' => $sale] as $key => $amount) {
            if ($amount === false || ($amount !== null && $amount > self::PRICE_MAX)) {
                $errors[$key] = 'Enter an amount in rupees, like 1499 or 1,499.50.';
            }
        }
        if (is_float($sale) && !isset($errors['price'])) {
            if ($price === null) {
                $errors['discount_price'] = 'Enter the regular price too (the discounted price is shown against it).';
            } elseif (is_float($price) && $sale >= $price) {
                $errors['discount_price'] = 'The discounted price must be lower than the regular price.';
            }
        }

        $sku = trim((string) $v('sku'));
        if ($sku !== '' && DB::value('SELECT 1 FROM items WHERE site_id = ? AND type = ? AND sku = ? AND id <> ?', [$siteId, $type, $sku, (int) $id])) {
            $errors['sku'] = 'Another item already has this SKU.';
        }

        $categoryId = (string) $v('category_id') !== '' ? (int) $v('category_id') : null;
        if ($categoryId !== null) {
            $cat = ItemCategoryRepository::findForSite($siteId, $categoryId);
            if (!$cat || $cat['type'] !== $type) {
                $errors['category_id'] = 'Choose a category from the list.';
            }
        }

        $images = array_values((array) ($values['images'] ?? []));
        foreach ($images as $ref) {
            if (($mid = UrlRules::mediaId($ref)) && !MediaRepository::findForSite($siteId, $mid)) {
                $errors['images'] = 'One of the images is not in this site\'s media library.';
            }
        }
        foreach (ItemTypes::instance()->extra($type) as $f) {
            if ($f['type'] === 'image' && ($mid = UrlRules::mediaId((string) ($extra[$f['name']] ?? ''))) && !MediaRepository::findForSite($siteId, $mid)) {
                $errors['extra.' . $f['name']] = "{$f['label']}: that image is not in this site's media library.";
            }
        }

        $ctaType = (string) ($v('cta_type') ?: 'none');
        $ctaValue = trim((string) $v('cta_value'));
        if ($ctaType === 'link' && !UrlRules::isLink($ctaValue)) {
            $errors['cta_value'] = 'Enter a link like https://… or /page.';
        } elseif ($ctaType === 'call' && $ctaValue !== '' && !PhoneRules::isValid($ctaValue)) {
            $errors['cta_value'] = 'Enter a valid Indian phone number, or leave empty for the Business info phone.';
        }

        return [[
            'name'           => (string) $v('name'),
            'slug'           => (string) $v('slug'),
            'category_id'    => $categoryId,
            'short'          => (string) $v('short'),
            'long'           => (string) $v('long'),
            'price'          => is_float($price) ? $price : null,
            'discount_price' => is_float($sale) ? $sale : null,
            'sku'            => $sku,
            'images'         => $images,
            'cta'            => ['type' => $ctaType, 'label' => (string) $v('cta_label'), 'value' => in_array($ctaType, ['link', 'call'], true) ? $ctaValue : ''],
            'extra'          => $extra,
            'is_featured'    => !empty($values['is_featured']),
            'status'         => isset(ItemTypes::STATUSES[$v('status')]) ? $v('status') : 'active',
        ], $errors];
    }

    /** 1499.00 → "1499", 1499.50 → "1499.50" (for form inputs). */
    public static function plainPrice(mixed $amount): string
    {
        if ($amount === null || $amount === '') {
            return '';
        }
        $s = number_format((float) $amount, 2, '.', '');
        return str_ends_with($s, '.00') ? substr($s, 0, -3) : $s;
    }
}
