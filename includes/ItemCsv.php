<?php
declare(strict_types=1);

use Engine\ItemTypes;
use Engine\UrlRules;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * CSV / Excel for items: columns of a type, reading files (encoding + delimiter detection),
 * guessing the column mapping, and turning a file row into ItemForm input.
 * Export and import use the same column keys, so an exported file imports back.
 */
final class ItemCsv
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_ROWS = 5000;

    /** Header words people use (lowercase, letters/digits only) → column key. */
    private const SYNONYMS = [
        'name' => ['name', 'naam', 'title', 'item', 'itemname', 'product', 'productname', 'dish', 'dishname', 'service', 'servicename', 'question', 'plan', 'planname'],
        'category' => ['category', 'categories', 'cat', 'group', 'section', 'type', 'shreni', 'vibhag'],
        'short_description' => ['short', 'shortdescription', 'summary', 'subtitle', 'tagline', 'details'],
        'description' => ['description', 'desc', 'longdescription', 'about', 'answer', 'content', 'vivaran', 'review', 'text'],
        'price' => ['price', 'rate', 'mrp', 'amount', 'cost', 'daam', 'keemat', 'kimat', 'rs', 'inr', 'fees', 'fee', 'charges'],
        'discount_price' => ['discountprice', 'discount', 'saleprice', 'offerprice', 'offer', 'sellingprice', 'specialprice', 'dealprice'],
        'sku' => ['sku', 'code', 'itemcode', 'productcode', 'id'],
        'images' => ['image', 'images', 'photo', 'photos', 'picture', 'img', 'imageurl'],
        'status' => ['status', 'visible', 'available', 'availability', 'stock', 'instock'],
        'featured' => ['featured', 'popular', 'bestseller', 'special', 'highlight'],
        'button_type' => ['buttontype', 'button', 'cta', 'ctatype'],
        'button_label' => ['buttonlabel', 'buttontext', 'ctalabel', 'ctatext'],
        'button_value' => ['buttonvalue', 'buttonlink', 'link', 'url', 'ctalink'],
    ];

    /** key => label, in file order. */
    public static function columns(string $type): array
    {
        $t = ItemTypes::instance();
        $u = fn (string $f) => $t->uses($type, $f);
        $cols = ['name' => $t->name($type, 'name')];
        $u('category') && $cols['category'] = $t->name($type, 'category');
        $u('short') && $cols['short_description'] = $t->name($type, 'short');
        $u('long') && $cols['description'] = $t->name($type, 'long');
        $u('price') && $cols['price'] = $t->name($type, 'price');
        $u('discount') && $cols['discount_price'] = $t->name($type, 'discount');
        $u('sku') && $cols['sku'] = $t->name($type, 'sku');
        $u('images') && $cols['images'] = $t->name($type, 'images') . ' (links, | between)';
        $cols['status'] = 'Status';
        $u('featured') && $cols['featured'] = $t->name($type, 'featured');
        if ($u('cta')) {
            $cols['button_type'] = 'Button type';
            $cols['button_label'] = 'Button text';
            $cols['button_value'] = 'Button link / phone';
        }
        foreach ($t->extra($type) as $f) {
            $cols['extra_' . $f['name']] = $f['label'];
        }
        return $cols;
    }

    // -----------------------------------------------------------------
    // Export
    // -----------------------------------------------------------------

    /** One item as a row of strings, in columns() order. */
    public static function exportRow(string $type, array $item, array $categoryNames): array
    {
        $extraFields = [];
        foreach (ItemTypes::instance()->extra($type) as $f) {
            $extraFields['extra_' . $f['name']] = $f;
        }
        $row = [];
        foreach (array_keys(self::columns($type)) as $key) {
            $row[] = match ($key) {
                'name'              => $item['name'],
                'category'          => $categoryNames[(int) $item['category_id']] ?? '',
                'short_description' => (string) ($item['short_description'] ?? ''),
                'description'       => (string) ($item['description'] ?? ''),
                'price'             => ItemForm::plainPrice($item['price']),
                'discount_price'    => ItemForm::plainPrice($item['discount_price']),
                'sku'               => (string) ($item['sku'] ?? ''),
                'images'            => implode(' | ', $item['images']),
                'status'            => $item['status'],
                'featured'          => $item['is_featured'] ? 'yes' : '',
                'button_type'       => (string) ($item['cta']['type'] ?? ''),
                'button_label'      => (string) ($item['cta']['label'] ?? ''),
                'button_value'      => (string) ($item['cta']['value'] ?? ''),
                default             => self::exportExtra($extraFields[$key], $item['extra'][$extraFields[$key]['name']] ?? null),
            };
        }
        return $row;
    }

    private static function exportExtra(array $f, mixed $value): string
    {
        return match ($f['type']) {
            'toggle' => $value ? 'yes' : '',
            'select' => (string) $value,
            default  => is_scalar($value) ? (string) $value : '',
        };
    }

    /** Excel-safe CSV cell: formulas are neutralised (=, +, -, @ at the start). */
    public static function csvCell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) && !is_numeric($value) ? "'" . $value : $value;
    }

    // -----------------------------------------------------------------
    // Reading files
    // -----------------------------------------------------------------

    /**
     * @return array{headers: string[], rows: array<int, string[]>} rows keep their file row number as key
     * @throws RuntimeException
     */
    public static function read(string $path, string $originalName): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $rows = match ($ext) {
            'xlsx'       => self::readXlsx($path),
            'csv', 'txt' => self::readCsv((string) file_get_contents($path)),
            default      => throw new RuntimeException('Upload a .csv or .xlsx file (old .xls: open it in Excel and “Save as” .xlsx or CSV).'),
        };

        // Header = the first non-empty row.
        $headers = null;
        $data = [];
        foreach ($rows as $n => $row) {
            $row = array_map(fn ($v) => trim((string) $v), $row);
            if (!array_filter($row, fn ($v) => $v !== '')) {
                continue;
            }
            if ($headers === null) {
                $headers = $row;
                continue;
            }
            $data[$n] = $row;
            if (count($data) > self::MAX_ROWS) {
                throw new RuntimeException('The file has more than ' . self::MAX_ROWS . ' rows. Split it into smaller files.');
            }
        }
        if ($headers === null) {
            throw new RuntimeException('The file is empty.');
        }
        if (!$data) {
            throw new RuntimeException('The file has a header row but no data rows.');
        }
        // Unnamed columns get a letter name; every row gets the header's width.
        $width = max(count($headers), ...array_map('count', $data));
        for ($i = 0; $i < $width; $i++) {
            if (($headers[$i] ?? '') === '') {
                $headers[$i] = 'Column ' . self::letter($i);
            }
        }
        ksort($headers);
        foreach ($data as $n => $row) {
            $data[$n] = array_slice(array_pad($row, $width, ''), 0, $width);
        }
        return ['headers' => array_values($headers), 'rows' => $data];
    }

    /** @return array<int, array> file row number (1-based) => cells */
    private static function readCsv(string $bytes): array
    {
        $bytes = self::toUtf8($bytes);
        $bytes = str_replace(["\r\n", "\r"], "\n", $bytes);
        $firstLine = strtok($bytes, "\n") ?: '';
        $delimiter = ',';
        $best = 0;
        foreach ([',', ';', "\t", '|'] as $d) {
            $count = count(str_getcsv($firstLine, $d, '"', ''));
            if ($count > $best) {
                [$best, $delimiter] = [$count, $d];
            }
        }
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $bytes);
        rewind($fh);
        $rows = [];
        $n = 0;
        while (($row = fgetcsv($fh, null, $delimiter, '"', '')) !== false) {
            $rows[++$n] = $row === [null] ? [] : $row;
        }
        fclose($fh);
        return $rows;
    }

    /** UTF-8 (with/without BOM), UTF-16 LE/BE (Excel "Unicode text"), else Windows-1252. */
    public static function toUtf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return substr($bytes, 3);
        }
        if (str_starts_with($bytes, "\xFF\xFE")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE');
        }
        if (str_starts_with($bytes, "\xFE\xFF")) {
            return mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        return mb_check_encoding($bytes, 'UTF-8') ? $bytes : mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }

    private static function readXlsx(string $path): array
    {
        $reader = new XlsxReader();
        try {
            $reader->open($path);
        } catch (Throwable) {
            throw new RuntimeException('Could not open the Excel file. Is it a real .xlsx file?');
        }
        $rows = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $n = 0;
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[++$n] = array_map([self::class, 'cellText'], $row->toArray());
                    if ($n > self::MAX_ROWS + 50) {
                        break; // read() reports "too many rows"
                    }
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }
        return $rows;
    }

    private static function cellText(mixed $v): string
    {
        return match (true) {
            $v instanceof DateTimeInterface => $v->format('Y-m-d'),
            is_float($v)                    => floor($v) === $v && abs($v) < 1e15 ? (string) (int) $v : rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.'),
            is_bool($v)                     => $v ? 'yes' : '',
            default                         => (string) $v,
        };
    }

    private static function letter(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    // -----------------------------------------------------------------
    // Mapping
    // -----------------------------------------------------------------

    /** @return string[] column index => key ('' = ignore); each key used once. */
    public static function guess(array $headers, string $type): array
    {
        $columns = self::columns($type);
        $extraLabels = [];
        foreach (ItemTypes::instance()->extra($type) as $f) {
            $extraLabels[self::norm($f['name'])] = 'extra_' . $f['name'];
            $extraLabels[self::norm($f['label'])] = 'extra_' . $f['name'];
            foreach ($f['import_as'] ?? [] as $alias) { // other headers people use: "Arabic name", "kcal"
                $extraLabels[self::norm($alias)] = 'extra_' . $f['name'];
            }
        }
        $map = [];
        $used = [];
        foreach ($headers as $i => $h) {
            $n = self::norm($h);
            $bare = (string) preg_replace('/(inr|rs|sar|aed|usd)$/', '', $n); // "Price (SAR)" → "price"
            $key = isset($columns[$h]) ? $h : ''; // exact key, e.g. from our own export
            if ($key === '') {
                foreach (self::SYNONYMS as $k => $words) {
                    if (isset($columns[$k]) && (in_array($n, $words, true) || ($bare !== '' && in_array($bare, $words, true)))) {
                        $key = $k;
                        break;
                    }
                }
            }
            if ($key === '' && isset($extraLabels[$n])) {
                $key = $extraLabels[$n];
            }
            if ($key === '' && ($label = array_search($h, $columns, true)) !== false) {
                $key = $label; // header equal to a column label
            }
            $map[$i] = $key !== '' && !isset($used[$key]) ? $key : '';
            $used[$key] = true;
        }
        return $map;
    }

    public static function norm(string $s): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s)) ?? '';
    }

    // -----------------------------------------------------------------
    // Row → ItemForm input
    // -----------------------------------------------------------------

    /**
     * Turn one file row into ItemForm POST-shaped input, starting from $base (defaults for a new
     * item, or the existing item's values for an update — unmapped columns keep their values).
     * @param array<string,string> $cells key => cell text (mapped columns only)
     * @return array{0: array post, 1: array extraPost, 2: string[] problems}
     */
    public static function toInput(string $type, array $cells, array $base, array $baseExtra, array $categoryOptions): array
    {
        $post = $base;
        $extra = $baseExtra;
        $problems = [];
        $types = ItemTypes::instance();

        foreach ($cells as $key => $text) {
            $text = trim($text);
            switch ($key) {
                case 'name':
                    $post['name'] = $text;
                    break;
                case 'category':
                    $post['category_id'] = '';
                    $post['new_category'] = '';
                    if ($text !== '') {
                        $match = array_search(self::norm($text), array_map([self::class, 'norm'], $categoryOptions), true);
                        $match !== false ? $post['category_id'] = (string) $match : $post['new_category'] = $text;
                    }
                    break;
                case 'short_description':
                    $post['short'] = $text;
                    break;
                case 'description':
                    // Plain text becomes paragraphs; HTML is cleaned by the richtext sanitizer.
                    $post['long'] = $text === '' || str_contains($text, '<') ? $text
                        : implode('', array_map(fn ($p) => '<p>' . nl2br(htmlspecialchars(trim($p), ENT_QUOTES, 'UTF-8'), false) . '</p>', preg_split('/\n\s*\n/', $text)));
                    break;
                case 'price':
                case 'discount_price':
                case 'sku':
                    $post[$key] = $text;
                    break;
                case 'images':
                    $list = array_values(array_filter(array_map('trim', preg_split('/\s*[|\n]\s*/', $text) ?: []), fn ($v) => $v !== ''));
                    foreach ($list as $img) {
                        if (!UrlRules::isImage($img)) {
                            $problems[] = "Image “{$img}” is not a https:// link or a media:ID.";
                        }
                    }
                    $post['images'] = array_values(array_filter($list, fn ($v) => UrlRules::isImage($v)));
                    break;
                case 'status':
                    $status = self::status($text);
                    $status === null ? $problems[] = "Status “{$text}” — use active, hidden or out of stock." : $post['status'] = $status;
                    break;
                case 'featured':
                    $post['is_featured'] = self::yes($text) ? '1' : '0';
                    break;
                case 'button_type':
                    if ($text !== '') {
                        $ctaType = self::option($text, ItemTypes::CTA_TYPES);
                        $ctaType === null ? $problems[] = "Button type “{$text}” — use: " . implode(', ', array_keys(ItemTypes::CTA_TYPES)) . '.' : $post['cta_type'] = $ctaType;
                    }
                    break;
                case 'button_label':
                    $post['cta_label'] = $text;
                    break;
                case 'button_value':
                    $post['cta_value'] = $text;
                    break;
                default:
                    $name = substr($key, 6); // extra_
                    foreach ($types->extra($type) as $f) {
                        if ($f['name'] !== $name) {
                            continue;
                        }
                        if ($f['type'] === 'select') {
                            $opt = $text === '' ? (string) ($f['default'] ?? array_key_first($f['options'])) : self::option($text, $f['options']);
                            $opt === null ? $problems[] = "{$f['label']} “{$text}” — use one of: " . implode(', ', $f['options']) . '.' : $extra[$name] = $opt;
                        } elseif ($f['type'] === 'toggle') {
                            $extra[$name] = self::yes($text) ? '1' : '0';
                        } else {
                            $extra[$name] = $text;
                        }
                    }
            }
        }
        return [$post, $extra, $problems];
    }

    private static function status(string $text): ?string
    {
        $n = self::norm($text);
        return match (true) {
            $n === '' || in_array($n, ['active', 'yes', 'y', '1', 'show', 'visible', 'available', 'instock', 'haan', 'on'], true) => 'active',
            in_array($n, ['hidden', 'hide', 'no', 'n', '0', 'inactive', 'draft', 'off', 'nahi'], true) => 'hidden',
            in_array($n, ['outofstock', 'oos', 'soldout', 'unavailable', 'notavailable', 'khatam'], true) => 'out_of_stock',
            default => null,
        };
    }

    private static function yes(string $text): bool
    {
        return in_array(self::norm($text), ['1', 'yes', 'y', 'true', 'haan', 'ha', 'on', 'featured'], true);
    }

    /** Option key from a key or label, ignoring case, spaces and punctuation ("Non veg" → non_veg). */
    private static function option(string $text, array $options): ?string
    {
        $n = self::norm($text);
        foreach ($options as $key => $label) {
            if ($n === self::norm((string) $key) || $n === self::norm((string) $label)) {
                return (string) $key;
            }
        }
        return null;
    }
}
