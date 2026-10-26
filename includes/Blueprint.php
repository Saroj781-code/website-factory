<?php
declare(strict_types=1);

use Engine\ItemTypes;
use Engine\LayoutRegistry;
use Engine\MediaProcessor;
use Engine\SchemaForm;
use Engine\SectionRegistry;
use Engine\StockPhotos;
use Engine\UrlRules;

/**
 * Blueprints: a whole starter site as one JSON document — website type, pages, sections (type,
 * variant, style, sample content), theme, header / footer settings, item categories with a few
 * sample items, region and the stock photo folder.
 *
 *   fromSite()  site → blueprint. Everything that identifies the business is taken out
 *               (name, phones, e-mail, address, links, handles, logo, own photos, tracking);
 *               names become {business} / {city} placeholders, own photos become stock photos.
 *   audit()     the final check: nothing of the client may be left. fromSite() refuses to
 *               return a blueprint that does not pass.
 *   renderData() blueprint → rows for Engine\Renderer (preview without creating a site).
 *   apply()     blueprint → pages, sections, items and design of a (new) site; stock photos are
 *               copied into its Media library and the sample texts are remembered, so the
 *               publish checklist can tell which ones were never changed.
 */
final class Blueprint
{
    public const FORMAT = 1;
    public const MAX_CATEGORIES = 8;
    public const ITEMS_PER_CATEGORY = 4;
    /** Sample texts shorter than this are too generic to nag about ("Our menu"). */
    private const SAMPLE_MIN_CHARS = 20;

    /** Words of a business name that say what it is, not who it is. */
    private const GENERIC_WORDS = ['restaurant', 'restaurants', 'cafe', 'café', 'kitchen', 'foods', 'food', 'hotel', 'bakery', 'sweets', 'salon', 'spa',
        'beauty', 'parlour', 'parlor', 'studio', 'clinic', 'hospital', 'dental', 'care', 'health', 'gym', 'fitness', 'shop', 'store', 'stores', 'mart',
        'market', 'traders', 'enterprises', 'centre', 'center', 'services', 'service', 'solutions', 'agency', 'internet', 'broadband', 'networks',
        'network', 'realty', 'properties', 'motors', 'auto', 'garden', 'house', 'home', 'world', 'point', 'corner', 'express',
        'royal', 'new', 'the', 'and', 'sons', 'brothers', 'family', 'india', 'indian', 'sri', 'shree', 'shri', 'demo', 'test', 'sample',
        // everyday words: in a name they identify nobody, and replacing them would wreck ordinary sentences
        'after', 'before', 'with', 'from', 'your', 'best', 'good', 'fresh', 'phase', 'delete', 'client', 'private', 'limited', 'company', 'group',
        'city', 'town', 'local', 'daily', 'quick', 'happy', 'more', 'only', 'first', 'next', 'time', 'place', 'life', 'style', 'plus'];

    /**
     * Name words that are also everyday words ("Spice Garden", "Glow"): only the capitalised word is
     * the business ("Step inside Glow"), not "a natural glow".
     */
    private const COMMON_NAME_WORDS = ['spice', 'glow', 'pearl', 'bloom', 'fresh', 'urban', 'classic', 'elite', 'prime', 'star', 'green', 'golden', 'silver', 'smile', 'shine'];

    private const HONORIFICS = ['dr', 'mr', 'mrs', 'ms', 'miss', 'shri', 'smt', 'prof', 'chef', 'er', 'adv', 'kumar', 'kumari', 'devi'];

    /** Fields that hold local facts no text cleaning can recognise: section type => field => what to put there. */
    private const LOCAL_FIELDS = ['coverage' => ['areas' => 'list'], 'map' => ['landmark' => 'blank'], 'testimonials' => ['location' => 'blank']];
    private const LOCAL_ITEM_FIELDS = ['testimonial' => ['location']];

    private const PEOPLE_SECTIONS = ['testimonials' => 'Customer name', 'team' => 'Team member'];
    private const PEOPLE_ITEMS = ['testimonial' => 'Customer name', 'team' => 'Team member'];

    // ------------------------------------------------------------------ site → blueprint

    /**
     * @return array{blueprint: ?array, problems: array<int, array{where: string, what: string, text: string}>, report: array<string, int>}
     *         blueprint is null when the final check found client data (problems lists it)
     */
    public static function fromSite(array $site, string $name): array
    {
        $siteId = (int) $site['id'];
        $snap = VersionRepository::snapshot($siteId);
        $report = ['texts_changed' => 0, 'photos_kept' => 0, 'photos_replaced' => 0, 'photos_removed' => 0, 'sections_dropped' => 0, 'items' => 0];
        ['identity' => $identity, 'text' => $text, 'image' => $image, 'folder' => $folder] = self::cleaner($site, $snap, $report);
        $businessType = (string) $site['business_type'];

        // Categories and a few sample items per item type
        $catName = [];
        foreach ($snap['categories'] as $c) {
            $catName[(int) $c['id']] = (string) $c['name'];
        }
        [$categories, $items] = self::sampleItems($snap, $text, $image);
        $report['items'] = count($items);
        $keptCategories = array_column($categories, 'name');

        // Pages and sections
        $registry = SectionRegistry::instance();
        $form = new SchemaForm();
        $pages = [];
        foreach ($snap['pages'] as $p) {
            if (($p['status'] ?? 'published') !== 'published') {
                continue;
            }
            $sections = [];
            foreach ($snap['sections'] as $s) {
                if ((int) $s['page_id'] !== (int) $p['id']) {
                    continue;
                }
                $clean = self::cleanSection($s, $text, $image, $catName, $keptCategories, $report);
                if ($clean === null) {
                    $report['sections_dropped']++;
                    continue;
                }
                $sections[] = $clean;
            }
            $pages[] = [
                'title' => $text((string) $p['title']), 'slug' => (string) $p['slug'], 'type' => (string) ($p['type'] ?? 'normal'),
                'in_menu' => (int) $p['in_menu'], 'sections' => $sections,
            ];
        }

        // Design and layout settings (never: domain, tracking, SEO texts, logo)
        $theme = SiteRepository::theme($site);
        unset($theme['custom_fonts']); // font files uploaded for this client
        $settings = SiteRepository::settings($site);
        $layouts = LayoutRegistry::instance();
        $keep = ['region' => (string) ($settings['region'] ?? Engine\Region::DEFAULT)];
        foreach (['header', 'footer', 'elements'] as $part) {
            if (!isset($settings[$part])) {
                continue;
            }
            $fields = $layouts->fields($part);
            $values = $form->normalize($fields, is_array($settings[$part]['settings'] ?? null) ? $settings[$part]['settings'] : []);
            $values = self::mapFields($fields, $values, function (string $type, mixed $v, array $f) use ($text, $image) {
                return $f['name'] === 'credit_url' ? $v : self::scrubValue($type, $v, $f, $text, $image, [], [], null); // the agency's own link stays
            });
            $keep[$part] = ['variant' => (string) ($settings[$part]['variant'] ?? ''), 'settings' => $values];
        }
        $seo = $settings['seo'] ?? [];
        $keep['seo'] = array_intersect_key(is_array($seo) ? $seo : [], array_flip(['title_pattern', 'home_title', 'delay_tracking']));
        if (isset($settings['publish']['detail'])) {
            $keep['publish'] = ['detail' => $settings['publish']['detail']];
        }

        $blueprint = [
            'format'        => self::FORMAT,
            'name'          => $name,
            'business_type' => $businessType,
            'website_type'  => (string) $site['website_type'],
            'region'        => $keep['region'],
            'stock_folder'  => $folder,
            // the site's own design style first, then the ones that suit its type
            'styles'        => StylePlan::clean(array_merge(array_filter([SiteStyle::of($site)]), StylePlan::BY_TYPE[$businessType] ?? [])),
            'palettes'      => CategoryLook::clean(array_merge(array_filter([CategoryLook::of($site)]), CategoryLook::forType($businessType))),
            'theme'         => $theme,
            'preset_layer'  => ThemePresetRepository::layerFor($theme),
            'settings'      => $keep,
            'pages'         => $pages,
            'categories'    => $categories,
            'items'         => $items,
            'form'          => null, // form preset: reserved for the forms module
            'created'       => date('c'),
        ];
        $problems = self::audit($blueprint, $identity);
        return ['blueprint' => $problems ? null : $blueprint, 'problems' => $problems, 'report' => $report];
    }

    /**
     * Up to MAX_CATEGORIES categories × ITEMS_PER_CATEGORY items per item type, items with photos first.
     * @return array{0: array, 1: array} [categories, items]
     */
    private static function sampleItems(array $snap, callable $text, callable $image): array
    {
        $types = ItemTypes::instance();
        $form = new SchemaForm();
        $byType = [];
        foreach ($snap['items'] as $row) {
            $i = ItemRepository::decodeRow($row);
            if ($i['status'] === 'hidden') {
                continue;
            }
            $byType[$i['type']][(int) ($i['category_id'] ?? 0)][] = $i;
        }
        $catRows = [];
        foreach ($snap['categories'] as $c) {
            $catRows[(int) $c['id']] = $c;
        }
        $categories = [];
        $items = [];
        foreach ($byType as $type => $groups) {
            uksort($groups, fn ($a, $b) => [(int) ($catRows[$a]['sort'] ?? PHP_INT_MAX), $a] <=> [(int) ($catRows[$b]['sort'] ?? PHP_INT_MAX), $b]);
            $taken = 0;
            foreach ($groups as $catId => $list) {
                if ($taken >= self::MAX_CATEGORIES) {
                    break;
                }
                $taken++;
                $catName = isset($catRows[$catId]) ? (string) $catRows[$catId]['name'] : '';
                if ($catName !== '') {
                    $categories[] = ['type' => $type, 'name' => $text($catName), 'image' => $image((string) ($catRows[$catId]['image'] ?? ''), $catName . ' || ' . implode(' | ', array_column($list, 'name')))];
                }
                usort($list, fn ($a, $b) => [empty($a['images']), !$a['is_featured'], (int) $a['sort'], (int) $a['id']] <=> [empty($b['images']), !$b['is_featured'], (int) $b['sort'], (int) $b['id']]);
                // Uncategorised types (FAQs, reviews) are one list: take two rows' worth.
                $limit = $catName === '' && count($groups) === 1 ? self::ITEMS_PER_CATEGORY * 2 : self::ITEMS_PER_CATEGORY;
                foreach (array_slice($list, 0, $limit) as $n => $i) {
                    $extraFields = $types->extra($type);
                    $extra = self::mapFields($extraFields, $form->normalize($extraFields, $i['extra']), fn (string $t, mixed $v, array $f) => in_array($f['name'], self::LOCAL_ITEM_FIELDS[$type] ?? [], true) ? '' : self::scrubValue($t, $v, $f, $text, $image, [], [], null));
                    $cta = is_array($i['cta']) ? $i['cta'] : [];
                    $items[] = [
                        'type'           => $type,
                        'category'       => $catName !== '' ? $text($catName) : '',
                        'name'           => isset(self::PEOPLE_ITEMS[$type]) ? self::PEOPLE_ITEMS[$type] . ' ' . ($n + 1) : $text((string) $i['name']),
                        'short'          => $text((string) ($i['short_description'] ?? '')),
                        'long'           => $text((string) ($i['description'] ?? '')),
                        'price'          => $i['price'],
                        'discount_price' => $i['discount_price'],
                        'images'         => array_values(array_unique(array_filter(array_map(fn ($v) => $image((string) $v, '', false), $i['images'])))),
                        'cta'            => ['type' => (string) ($cta['type'] ?? ''), 'label' => $text((string) ($cta['label'] ?? '')), 'value' => ''],
                        'extra'          => $extra,
                        'featured'       => (int) $i['is_featured'],
                        'status'         => (string) $i['status'],
                    ];
                }
            }
        }
        return [$categories, $items];
    }

    /**
     * The cleaning tools for one site: who the business is, a text cleaner and an image cleaner.
     * $report counts what they change.
     * @return array{identity: array, text: callable, image: callable, folder: string}
     */
    private static function cleaner(array $site, array $snap, array &$report): array
    {
        $siteId = (int) $site['id'];
        $media = MediaRepository::map($siteId);
        $info = SiteRepository::info($siteId);
        $client = DB::one('SELECT name, business_name, phone, alt_phone, email, city FROM clients WHERE id = ?', [(int) $site['client_id']]) ?? [];
        $identity = self::identity($site, $info, $client);
        $identity['people'] = self::people($snap);
        $businessType = (string) $site['business_type'];
        $folder = is_dir(APP_ROOT . '/stock/' . $businessType) ? $businessType : '';
        $pool = $folder !== '' ? array_map(fn ($f) => 'stock/' . $folder . '/' . basename($f), glob(APP_ROOT . "/stock/{$folder}/*.{jpg,jpeg,png,webp}", GLOB_BRACE) ?: []) : [];
        sort($pool);
        $stock = StockPhotos::hashes(APP_ROOT);
        $next = 0;
        $swapped = [];
        // $hint: words that say what the photo shows (a category and its dishes), to pick a fitting stock photo.
        // $substitute false: an own photo is dropped, not replaced (sample items: a random dish photo misleads).
        $image = function (string $value, string $hint = '', bool $substitute = true) use ($media, $stock, $pool, &$next, &$swapped, &$report): string {
            $value = trim($value);
            if ($value === '') {
                return '';
            }
            if (preg_match('#^(stock|assets)/#', $value)) {
                return $value;
            }
            $m = ($id = UrlRules::mediaId($value)) ? ($media[$id] ?? null) : null;
            if ($m && !empty($m['hash']) && isset($stock[$m['hash']])) {
                $report['photos_kept']++;
                return $stock[$m['hash']]; // a stock photo already: keep it as such
            }
            if (!$m || !$pool || !$substitute) { // an own photo (or a link) and nothing to put in its place
                $report['photos_removed']++;
                return '';
            }
            if ($hint !== '') { // a category photo: only a stock photo whose name fits, never a random dish
                $fit = $swapped[$value . '|' . $hint] ??= self::pickStock($pool, $hint, $swapped) ?? '';
                $report[$fit === '' ? 'photos_removed' : 'photos_replaced']++;
                return $fit;
            }
            $report['photos_replaced']++;
            return $swapped[$value] ??= $pool[$next++ % count($pool)]; // the same own photo always becomes the same stock photo
        };
        $text = function (string $value) use ($identity, &$report): string {
            $clean = self::scrub($value, $identity);
            $report['texts_changed'] += $clean !== $value ? 1 : 0;
            return $clean;
        };
        return ['identity' => $identity, 'text' => $text, 'image' => $image, 'folder' => $folder];
    }

    /**
     * One section row, cleaned: null for a type that is not installed or cannot be cleaned (free HTML).
     * @return ?array{type: string, variant: string, visibility: string, is_enabled: int, content: array, style: array, custom_css: string}
     */
    private static function cleanSection(array $s, callable $text, callable $image, array $catName, array $keptCategories, array &$report): ?array
    {
        $def = SectionRegistry::instance()->get((string) $s['type']);
        if ($def === null || $s['type'] === 'custom-html') { // free HTML cannot be cleaned reliably
            return null;
        }
        $form = new SchemaForm();
        $content = $form->normalize($def['fields'], json_decode((string) ($s['content_json'] ?? ''), true) ?: []);
        $content = self::mapFields($def['fields'], $content, function (string $type, mixed $v, array $f) use ($text, $image, $catName, $keptCategories, $s, &$report) {
            if ($how = self::LOCAL_FIELDS[$s['type']][$f['name']] ?? null) {
                $lines = count(array_filter(array_map('trim', explode("\n", (string) $v))));
                $report['texts_changed'] += $lines > 0 ? 1 : 0;
                return $how === 'list' && $lines > 0 ? implode("\n", array_map(fn ($k) => 'Area ' . $k, range(1, min($lines, 8)))) : '';
            }
            return self::scrubValue($type, $v, $f, $text, $image, $catName, $keptCategories, self::PEOPLE_SECTIONS[$s['type']] ?? null);
        });
        $styleFields = Engine\SectionStyle::fields();
        $style = $form->normalize($styleFields, json_decode((string) ($s['style_json'] ?? ''), true) ?: []);
        $style = self::mapFields($styleFields, $style, fn (string $type, mixed $v, array $f) => self::scrubValue($type, $v, $f, $text, $image, [], [], null));
        return [
            'type' => (string) $s['type'], 'variant' => (string) $s['variant'], 'visibility' => (string) ($s['visibility'] ?? 'all'),
            'is_enabled' => (int) $s['is_enabled'], 'content' => $content, 'style' => $style, 'custom_css' => (string) ($s['custom_css'] ?? ''),
        ];
    }

    /**
     * One section of a site as a saved block (Phase 7A-2): cleaned like a blueprint and put through
     * the same final check. Item lists lose their category (ids differ in every site).
     * @return array{block: ?array, problems: array, report: array<string, int>} block null when client data is left
     */
    public static function blockFromSection(array $site, array $section, string $name): array
    {
        $snap = VersionRepository::snapshot((int) $site['id']);
        $report = ['texts_changed' => 0, 'photos_kept' => 0, 'photos_replaced' => 0, 'photos_removed' => 0, 'sections_dropped' => 0, 'items' => 0];
        ['identity' => $identity, 'text' => $text, 'image' => $image] = self::cleaner($site, $snap, $report);
        $clean = self::cleanSection($section, $text, $image, [], [], $report);
        if ($clean === null) {
            return ['block' => null, 'report' => $report, 'problems' => [['where' => 'Section', 'what' => 'Cannot be saved as a block',
                'text' => 'Free HTML cannot be checked for client data — copy it by hand, or use “Copy to another site”.']]];
        }
        $block = ['name' => $name, 'section' => $clean];
        $problems = self::audit($block, $identity);
        return ['block' => $problems ? null : $block, 'problems' => $problems, 'report' => $report];
    }
    /**
     * The stock photo whose file name fits the hint best, one that is not in use yet; null when none fits.
     * Hint: "Category name || dish | dish …" — only the category's own name decides ("Indian Breads" with
     * five chicken parottas is bread; "Breakfast" matches nothing and stays without a photo). Among photos
     * that fit the name, the dishes break the tie.
     */
    private static function pickStock(array $pool, string $hint, array $used): ?string
    {
        [$title, $rest] = array_map(fn ($t) => ' ' . mb_strtolower((string) preg_replace('/[^\p{L}]+/u', ' ', $t)) . ' ', explode('||', $hint . '||', 3));
        $best = null;
        $bestScore = 0;
        foreach ($pool as $path) {
            if (in_array($path, $used, true)) {
                continue;
            }
            $name = pathinfo($path, PATHINFO_FILENAME);
            $phrase = ' ' . str_replace('-', ' ', $name); // "butter chicken"
            $words = explode('-', $name);
            $thing = mb_strlen(end($words)) >= 4 ? ' ' . rtrim(end($words), 's') : "\0"; // "dosa", "bread"
            $score = 8 * substr_count($title, $phrase) + 4 * substr_count($title, $thing) + 2 * min(1, substr_count($rest, $phrase)) + min(2, substr_count($rest, $thing));
            if (substr_count($title, $phrase) + substr_count($title, $thing) > 0 && $score > $bestScore) {
                [$best, $bestScore] = [$path, $score];
            }
        }
        return $best;
    }

    /** One field value, cleaned for a blueprint. */
    private static function scrubValue(string $type, mixed $v, array $f, callable $text, callable $image, array $catName, array $keptCategories, ?string $person): mixed
    {
        switch ($type) {
            case 'text':
            case 'textarea':
                return $person !== null && $f['name'] === 'name' ? $person : $text((string) $v);
            case 'richtext':
            case 'html':
                return $text((string) preg_replace('#</?a\b[^>]*>#i', '', (string) $v)); // links go, their words stay
            case 'image':
                return $image((string) $v);
            case 'gallery':
                return array_values(array_unique(array_filter(array_map(fn ($x) => $image((string) $x), (array) $v))));
            case 'cta':
                $v = is_array($v) ? $v : [];
                $value = (string) ($v['value'] ?? '');
                // Own numbers and links go: WhatsApp / call buttons then use Business info.
                $keepValue = ($v['type'] ?? '') === 'scroll' ? $value : '';
                return ['label' => $text((string) ($v['label'] ?? '')), 'type' => (string) ($v['type'] ?? ''), 'value' => $keepValue];
            case 'items':
                $v = is_array($v) ? $v : [];
                $name = $catName[(int) ($v['category'] ?? 0)] ?? '';
                // The category is remembered by name; ids differ in every site.
                $v['category'] = in_array($name, $keptCategories, true) ? $name : '';
                if ($v['category'] === '' && ($v['source'] ?? '') === 'category') {
                    $v['source'] = 'all';
                }
                return $v;
            default:
                return $v; // select, toggle, number, color, date
        }
    }

    // ------------------------------------------------------------------ cleaning + final check

    /** Everything that identifies this business or its client. */
    private static function identity(array $site, array $info, array $client): array
    {
        $names = array_filter([trim((string) $site['name']), trim((string) ($client['business_name'] ?? '')), trim((string) ($client['name'] ?? ''))], fn ($n) => mb_strlen($n) >= 3);
        $words = [];
        foreach ($names as $n) {
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $n) ?: [] as $w) {
                if (mb_strlen($w) >= 4 && !in_array(mb_strtolower($w), self::GENERIC_WORDS, true)) {
                    $words[mb_strtolower($w)] = $w;
                }
            }
        }
        $address = trim((string) ($info['address'] ?? ''));
        $parts = array_filter(array_map('trim', preg_split('/[,\n]+/', $address) ?: []), fn ($p) => mb_strlen($p) >= 6);
        $cities = array_unique(array_filter([trim((string) ($info['city'] ?? '')), trim((string) ($info['client_city'] ?? '')), trim((string) ($client['city'] ?? ''))], fn ($c) => mb_strlen($c) >= 3));
        $handles = [];
        foreach ((array) ($info['social_json'] ?? []) as $network => $s) {
            $url = is_array($s) ? (string) ($s['url'] ?? '') : (string) $s;
            $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
            if (mb_strlen($path) >= 4) {
                $handles[] = basename($path);
            }
        }
        $domain = (string) parse_url((string) ($site['domain'] ?? ''), PHP_URL_HOST);
        return [
            'names'   => array_values($names),
            'words'   => array_values($words),
            'address' => array_values(array_unique(array_filter(array_merge($address !== '' ? [$address] : [], $parts)))),
            'cities'  => array_values($cities),
            'pincode' => trim((string) ($info['pincode'] ?? '')),
            'handles' => array_values(array_unique(array_filter(array_merge($handles, $domain !== '' ? [$domain] : [])))),
            'slug'    => (string) $site['slug'],
        ];
    }

    /**
     * Names of team members and reviewers, and their words ("Ritika Das" → also "Ritika"): the name
     * fields become "Team member", but other texts mention them too.
     * @return string[] longest first
     */
    private static function people(array $snap): array
    {
        $names = [];
        foreach ($snap['sections'] as $sec) {
            if (isset(self::PEOPLE_SECTIONS[$sec['type']])) {
                foreach ((array) ((json_decode((string) ($sec['content_json'] ?? ''), true) ?: [])['items'] ?? []) as $row) {
                    $names[] = is_array($row) ? (string) ($row['name'] ?? '') : '';
                }
            }
        }
        foreach ($snap['items'] as $i) {
            if (isset(self::PEOPLE_ITEMS[$i['type']])) {
                $names[] = (string) $i['name'];
            }
        }
        $out = [];
        foreach ($names as $name) {
            $name = trim($name);
            if (mb_strlen($name) >= 3) {
                $out[$name] = true;
            }
            foreach (preg_split('/[^\p{L}]+/u', $name) ?: [] as $w) {
                $lower = mb_strtolower($w);
                if (mb_strlen($w) >= 3 && $w !== $lower && !in_array($lower, self::HONORIFICS, true) && !in_array($lower, self::GENERIC_WORDS, true)) {
                    $out[$w] = true;
                }
            }
        }
        $out = array_map('strval', array_keys($out));
        usort($out, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return $out;
    }

    /** Pattern for one word of the business name; everyday words only match as written in the name. */
    private static function wordPattern(string $w): string
    {
        $common = in_array(mb_strtolower($w), self::COMMON_NAME_WORDS, true);
        return '/(?<![\p{L}\p{N}{])' . preg_quote($common ? mb_convert_case($w, MB_CASE_TITLE) : $w, '/') . '(?![\p{L}\p{N}}])/u' . ($common ? '' : 'i');
    }

    /** Take the business out of a text: placeholders for name / city / address, nothing for contacts and links. */
    private static function scrub(string $value, array $id): string
    {
        if (trim($value) === '') {
            return $value;
        }
        $v = $value;
        $v = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '{email}', $v);
        $v = (string) preg_replace('#\b(?:https?://|www\.)[^\s<>"\')]+#i', '', $v);
        $v = (string) preg_replace_callback('/(?<![\w.#])\+?\d[\d\s\-().]{7,}\d(?!\w)/', fn ($m) => strlen((string) preg_replace('/\D/', '', $m[0])) >= 9 ? '{phone}' : $m[0], $v);
        foreach ($id['handles'] as $h) {
            $v = str_ireplace(['@' . $h, $h], '', $v);
        }
        $v = (string) preg_replace('/(?<![\w.{])@[A-Za-z0-9_.]{3,}/', '', $v);
        $byLength = fn (array $list) => (usort($list, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a)) ? $list : $list);
        foreach ($byLength($id['address']) as $a) {
            $v = str_ireplace($a, '{address}', $v);
        }
        foreach ($byLength($id['names']) as $n) {
            $v = str_ireplace($n, '{business}', $v);
        }
        foreach ($id['words'] as $w) {
            $v = (string) preg_replace(self::wordPattern($w), '{business}', $v);
        }
        foreach ($id['people'] ?? [] as $p) { // names are written with a capital: "Rose", not "rose"
            $v = (string) preg_replace('/(?<![\p{L}{])' . preg_quote($p, '/') . '(?![\p{L}}])/u', 'the team', $v);
        }
        $v = (string) preg_replace('/\bthe team(?:\s+the team)+/u', 'the team', $v);
        $v = (string) preg_replace_callback('/(^|[.!?]\s+|<p>|<li>)the team\b/u', fn ($m) => $m[1] . 'The team', $v);
        foreach ($byLength($id['cities']) as $c) {
            $v = (string) preg_replace('/(?<![\p{L}{])' . preg_quote($c, '/') . '(?![\p{L}}])/iu', '{city}', $v);
        }
        if (strlen($id['pincode']) >= 5) {
            $v = str_replace($id['pincode'], '', $v);
        }
        // "{address}, {address}" and "{business} {business}" after several parts matched
        $v = (string) preg_replace('/(\{(?:address|business|city)\})(?:[\s,&]+\1)+/', '$1', $v);
        return (string) preg_replace('/[ \t]{2,}/', ' ', $v);
    }

    /**
     * The final check of a blueprint: no own media, phone numbers, e-mail addresses, links,
     * social handles, or the business's name / address / city anywhere in it.
     * @return array<int, array{where: string, what: string, text: string}>
     */
    public static function audit(array $blueprint, array $id): array
    {
        $problems = [];
        $flag = function (string $where, string $what, string $text) use (&$problems) {
            $problems[] = ['where' => $where, 'what' => $what, 'text' => mb_strimwidth(trim(strip_tags($text)), 0, 90, '…')];
        };
        $walk = function (mixed $node, string $path) use (&$walk, $flag, $id) {
            if (is_array($node)) {
                foreach ($node as $k => $child) {
                    $walk($child, $path === '' ? (string) $k : $path . ' › ' . $k);
                }
                return;
            }
            if (!is_string($node) || $node === '') {
                return;
            }
            $isCss = str_ends_with($path, 'custom_css');
            if (str_ends_with($path, 'credit_url') || preg_match('/^(created|name)$/', $path)) {
                return; // the agency's own footer link; the blueprint's own name is checked below
            }
            if (preg_match('/ › (type|variant|item_type)$/', $path)) {
                return; // identifiers of this app ("before-after", "v2"), never typed by anyone
            }
            if (preg_match('/media:\d+/', $node) || stripos($node, 'uploads/') !== false) {
                $flag($path, 'Own media file', $node);
            }
            if (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $node)) {
                $flag($path, 'E-mail address', $node);
            }
            if (preg_match('#(?:https?://|www\.)[^\s<>"\')]+#i', $node)) {
                $flag($path, 'Link (URL)', $node);
            }
            if (!$isCss && preg_match_all('/(?<![\w.#])\+?\d[\d\s\-().]{7,}\d(?!\w)/', $node, $m)) {
                foreach ($m[0] as $number) {
                    if (strlen((string) preg_replace('/\D/', '', $number)) >= 9) {
                        $flag($path, 'Phone number', $number);
                    }
                }
            }
            if (!$isCss && preg_match('/(?<![\w.{])@[A-Za-z0-9_.]{3,}/', $node, $m)) {
                $flag($path, 'Social handle', $m[0]);
            }
            foreach ($id['handles'] as $h) {
                if (stripos($node, $h) !== false) {
                    $flag($path, 'Social handle / domain', $h);
                }
            }
            foreach ($id['names'] as $n) {
                if (mb_stripos($node, $n) !== false) {
                    $flag($path, 'Business / client name', $n);
                }
            }
            foreach ($id['words'] as $w) {
                if (preg_match(self::wordPattern($w), $node)) {
                    $flag($path, 'Business / client name', $w);
                }
            }
            foreach ($id['people'] ?? [] as $p) {
                if (preg_match('/(?<![\p{L}{])' . preg_quote($p, '/') . '(?![\p{L}}])/u', $node)) {
                    $flag($path, 'Person name (team / reviewer)', $p);
                }
            }
            foreach ($id['address'] as $a) {
                if (mb_stripos($node, $a) !== false) {
                    $flag($path, 'Address', $a);
                }
            }
            foreach ($id['cities'] as $c) {
                if (preg_match('/(?<![\p{L}{])' . preg_quote($c, '/') . '(?![\p{L}}])/iu', $node)) {
                    $flag($path, 'City', $c);
                }
            }
        };
        foreach (array_diff_key($blueprint, ['name' => 1, 'created' => 1, 'format' => 1]) as $key => $part) {
            $walk($part, (string) $key);
        }
        // The blueprint's own name must not be the client's either.
        foreach (array_merge($id['names'], $id['words']) as $n) {
            if (mb_stripos((string) ($blueprint['name'] ?? ''), $n) !== false) {
                $flag('Name', 'Business / client name', $n);
            }
        }
        // One line per finding is enough.
        return array_values(array_intersect_key($problems, array_unique(array_map(fn ($p) => implode('|', $p), $problems))));
    }

    // ------------------------------------------------------------------ copy to another client's site

    /**
     * What identifies a business in its own texts — for SectionCopier, when a section or page goes
     * to a site of ANOTHER client. Unlike a blueprint, a copy keeps its texts; only this business's
     * own name, numbers, e-mail and address are swapped for placeholders, which the target site
     * fills from its own Business info.
     */
    public static function copyGuard(array $site): array
    {
        $siteId = (int) $site['id'];
        $info = SiteRepository::info($siteId);
        $client = DB::one('SELECT name, business_name, phone, alt_phone, email, city FROM clients WHERE id = ?', [(int) $site['client_id']]) ?? [];
        $guard = self::identity($site, $info, $client);
        $guard['people'] = self::people(VersionRepository::snapshot($siteId));

        $core = fn (mixed $number): string => strlen($d = (string) preg_replace('/\D/', '', (string) $number)) >= 9 ? substr($d, -9) : ''; // without country code / leading 0
        $phones = [];
        $list = $info['phones_json'] ?? [];
        foreach (is_array($list) ? $list : (json_decode((string) $list, true) ?: []) as $p) {
            $phones[] = $core(is_array($p) ? ($p['number'] ?? '') : $p);
        }
        $phones[] = $core($client['phone'] ?? '');
        $phones[] = $core($client['alt_phone'] ?? '');
        $guard['whatsapp'] = $core($info['whatsapp'] ?? '');
        $guard['phones'] = array_values(array_unique(array_filter($phones)));
        $guard['emails'] = array_values(array_unique(array_filter(array_map(fn ($e) => mb_strtolower(trim((string) $e)), [$info['email'] ?? '', $client['email'] ?? '']))));
        return $guard;
    }

    /** The source business's own name, numbers, e-mail, address and city → {business} {phone} {whatsapp} {email} {address} {city}. */
    public static function guardText(string $value, array $g): string
    {
        if (trim($value) === '') {
            return $value;
        }
        $v = $value;
        foreach ($g['emails'] as $e) {
            $v = str_ireplace($e, '{email}', $v);
        }
        $number = fn (string $core): string => '/(?<![\w.#{])(?:\+|00)?[\d\s\-().]{0,8}?' . implode('[\s\-().]*', str_split($core)) . '(?!\d)/';
        if ($g['whatsapp'] !== '' && !in_array($g['whatsapp'], $g['phones'], true)) {
            $v = (string) preg_replace($number($g['whatsapp']), '{whatsapp}', $v);
        }
        foreach ($g['phones'] as $core) {
            $v = (string) preg_replace($number($core), '{phone}', $v);
        }
        $byLength = fn (array $list) => (usort($list, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a)) ? $list : $list);
        foreach ($byLength($g['address']) as $a) {
            $v = str_ireplace($a, '{address}', $v);
        }
        foreach ($byLength($g['names']) as $n) {
            $v = str_ireplace($n, '{business}', $v);
        }
        foreach ($g['words'] as $w) {
            $v = (string) preg_replace(self::wordPattern($w), '{business}', $v);
        }
        foreach ($byLength($g['cities']) as $c) {
            $v = (string) preg_replace('/(?<![\p{L}{])' . preg_quote($c, '/') . '(?![\p{L}}])/iu', '{city}', $v);
        }
        return (string) preg_replace('/(\{(?:address|business|city)\})(?:[\s,&]+\1)+/', '$1', $v);
    }

    /**
     * What guardText cannot replace and a person should look at: staff / reviewer names, other
     * phone numbers, e-mail addresses, links and social handles.
     * @return string[] e.g. 'staff or reviewer name “Ritika”'
     */
    public static function guardLeftovers(string $value, array $g): array
    {
        $text = trim(strip_tags($value));
        if ($text === '') {
            return [];
        }
        $found = [];
        foreach ($g['people'] ?? [] as $p) {
            if (preg_match('/(?<![\p{L}{])' . preg_quote($p, '/') . '(?![\p{L}}])/u', $text)) {
                $found['p'] ??= 'staff or reviewer name “' . $p . '”'; // the longest match is enough
            }
        }
        if (preg_match_all('/(?<![\w.#{])\+?\d[\d\s\-().]{7,}\d(?!\w)/', $text, $m)) {
            foreach ($m[0] as $n) {
                if (strlen((string) preg_replace('/\D/', '', $n)) >= 9) {
                    $found[] = 'phone number “' . trim($n) . '”';
                }
            }
        }
        if (preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $text, $m)) {
            foreach ($m[0] as $e) {
                $found[] = 'e-mail “' . $e . '”';
            }
        }
        if (preg_match_all('#(?:https?://|www\.)[^\s<>"\')]+#i', $value, $m)) {
            foreach ($m[0] as $u) {
                $found[] = 'link “' . mb_strimwidth($u, 0, 60, '…') . '”';
            }
        }
        if (preg_match_all('/(?<![\w.{])@[A-Za-z0-9_.]{3,}/', $text, $m)) {
            foreach ($m[0] as $h) {
                $found[] = 'social handle “' . $h . '”';
            }
        }
        return array_values(array_unique($found));
    }

    /** Fields that hold local facts (service areas, a landmark, a reviewer's locality): section type => field names. */
    public static function localFields(string $sectionType): array
    {
        return array_keys(self::LOCAL_FIELDS[$sectionType] ?? []);
    }

    // ------------------------------------------------------------------ validation (import)
    /**
     * Check and clean a blueprint from outside (JSON import): known section types only, every
     * value through the same cleaning as the editor, images only from stock/.
     * @return array{0: ?array, 1: string[]} [blueprint, errors]
     */
    public static function validate(mixed $data): array
    {
        if (!is_array($data) || (int) ($data['format'] ?? 0) !== self::FORMAT || !is_array($data['pages'] ?? null)) {
            return [null, ['This is not a Website Factory blueprint (format ' . self::FORMAT . ').']];
        }
        $errors = [];
        $registry = SectionRegistry::instance();
        $form = new SchemaForm();
        $types = ItemTypes::instance();
        $image = fn (string $v) => preg_match('#^stock/[A-Za-z0-9/_\-. ]+\.(jpe?g|png|webp)$#i', $v) && !str_contains($v, '..') ? $v : '';
        $fix = fn (string $type, mixed $v, array $f) => match ($type) {
            'image'   => $image((string) $v),
            'gallery' => array_values(array_filter(array_map(fn ($x) => $image((string) $x), (array) $v))),
            default   => $v,
        };
        $out = [
            'format'        => self::FORMAT,
            'name'          => mb_substr(trim(strip_tags((string) ($data['name'] ?? 'Imported blueprint'))), 0, 100) ?: 'Imported blueprint',
            'business_type' => array_key_exists((string) ($data['business_type'] ?? ''), Options::BUSINESS_TYPES) ? (string) $data['business_type'] : 'agency',
            'website_type'  => array_key_exists((string) ($data['website_type'] ?? ''), Options::WEBSITE_TYPES) ? (string) $data['website_type'] : 'single',
            'region'        => array_key_exists((string) ($data['region'] ?? ''), Engine\Region::options()) ? (string) $data['region'] : Engine\Region::DEFAULT,
            'stock_folder'  => preg_match('/^[a-z0-9-]{1,30}$/', (string) ($data['stock_folder'] ?? '')) ? (string) $data['stock_folder'] : '',
            'styles'        => StylePlan::clean((array) ($data['styles'] ?? [])), // suitable design styles, first = default
            'palettes'      => CategoryLook::clean((array) ($data['palettes'] ?? [])), // category palettes, first = default
            'theme'         => Engine\ThemeCompiler::instance()->sanitize(is_array($data['theme'] ?? null) ? $data['theme'] : [])[0],
            'preset_layer'  => null,
            'settings'      => [],
            'pages'         => [],
            'categories'    => [],
            'items'         => [],
            'form'          => null,
            'created'       => date('c'),
        ];
        unset($out['theme']['custom_fonts']);
        if (preg_match('/^custom-/', (string) ($out['theme']['preset'] ?? ''))) {
            $out['theme']['preset'] = (string) ($data['preset_layer']['base_preset'] ?? Engine\ThemeCompiler::DEFAULT_PRESET); // saved presets do not travel
        }
        $layouts = LayoutRegistry::instance();
        foreach (['header', 'footer', 'elements'] as $part) {
            $src = $data['settings'][$part] ?? null;
            if (is_array($src)) {
                [$values] = $form->clean($layouts->fields($part), is_array($src['settings'] ?? null) ? $src['settings'] : []);
                $out['settings'][$part] = ['variant' => preg_replace('/[^a-z0-9-]/', '', (string) ($src['variant'] ?? '')), 'settings' => self::mapFields($layouts->fields($part), $values, $fix)];
            }
        }
        $seo = Engine\Seo::settings(['seo' => is_array($data['settings']['seo'] ?? null) ? $data['settings']['seo'] : []]);
        $out['settings']['seo'] = ['title_pattern' => $seo['title_pattern'], 'home_title' => $seo['home_title'], 'delay_tracking' => $seo['delay_tracking']];
        $out['settings']['region'] = $out['region'];
        foreach ((array) ($data['settings']['publish']['detail'] ?? []) as $type => $d) {
            if ($types->get((string) $type) && is_array($d)) {
                $out['settings']['publish']['detail'][$type] = ['on' => !empty($d['on']), 'segment' => slugify((string) ($d['segment'] ?? ''), 40) ?: $type];
            }
        }

        foreach (array_slice($data['pages'], 0, 30) as $p) {
            $slug = slugify((string) ($p['slug'] ?? ''), 60);
            if (!is_array($p) || $slug === '') {
                continue;
            }
            $sections = [];
            foreach (array_slice((array) ($p['sections'] ?? []), 0, 40) as $s) {
                $def = is_array($s) ? $registry->get((string) ($s['type'] ?? '')) : null;
                if ($def === null || ($s['type'] ?? '') === 'custom-html') {
                    $errors[] = 'Section type "' . mb_substr((string) ($s['type'] ?? '?'), 0, 40) . '" is not available here — skipped.';
                    continue;
                }
                $variant = $registry->hasVariant($s['type'], (string) ($s['variant'] ?? '')) ? (string) $s['variant'] : $registry->firstVariant($s['type']);
                // Items fields carry a category *name* here; clean() would drop it, so keep it aside.
                $rawContent = is_array($s['content'] ?? null) ? $s['content'] : [];
                [$content] = $form->clean($def['fields'], $rawContent);
                foreach ($def['fields'] as $f) {
                    if ($f['type'] === 'items' && is_array($rawContent[$f['name']] ?? null)) {
                        $content[$f['name']]['category'] = mb_substr(trim(strip_tags((string) ($rawContent[$f['name']]['category'] ?? ''))), 0, 150);
                    }
                }
                [$style] = $form->clean(Engine\SectionStyle::fields(), is_array($s['style'] ?? null) ? $s['style'] : []);
                $sections[] = [
                    'type' => (string) $s['type'], 'variant' => $variant,
                    'visibility' => in_array($s['visibility'] ?? '', ['all', 'desktop', 'mobile'], true) ? $s['visibility'] : 'all',
                    'is_enabled' => empty($s['is_enabled']) ? 0 : 1,
                    'content' => self::mapFields($def['fields'], $content, $fix),
                    'style' => self::mapFields(Engine\SectionStyle::fields(), $style, $fix),
                    'custom_css' => Engine\CssSanitizer::clean(mb_substr((string) ($s['custom_css'] ?? ''), 0, Engine\CssSanitizer::MAX_LENGTH)),
                ];
            }
            $out['pages'][] = [
                'title' => mb_substr(trim(strip_tags((string) ($p['title'] ?? ucfirst($slug)))), 0, 200), 'slug' => $slug,
                'type' => in_array($p['type'] ?? '', ['normal', 'legal'], true) ? $p['type'] : 'normal', 'in_menu' => empty($p['in_menu']) ? 0 : 1, 'sections' => $sections,
            ];
        }
        if (!array_filter($out['pages'], fn ($p) => $p['slug'] === 'home')) {
            return [null, ['The blueprint has no "home" page.']];
        }
        foreach (array_slice((array) ($data['categories'] ?? []), 0, 100) as $c) {
            if (is_array($c) && $types->get((string) ($c['type'] ?? '')) && trim((string) ($c['name'] ?? '')) !== '') {
                $out['categories'][] = ['type' => (string) $c['type'], 'name' => ItemCategoryRepository::cleanName((string) $c['name']), 'image' => $image((string) ($c['image'] ?? ''))];
            }
        }
        foreach (array_slice((array) ($data['items'] ?? []), 0, 400) as $i) {
            if (!is_array($i) || !$types->get((string) ($i['type'] ?? '')) || trim((string) ($i['name'] ?? '')) === '') {
                continue;
            }
            $extraFields = $types->extra((string) $i['type']);
            [$extra] = $form->clean($extraFields, is_array($i['extra'] ?? null) ? $i['extra'] : []);
            $cta = is_array($i['cta'] ?? null) ? $i['cta'] : [];
            $out['items'][] = [
                'type' => (string) $i['type'], 'category' => ItemCategoryRepository::cleanName((string) ($i['category'] ?? '')),
                'name' => mb_substr(trim(strip_tags((string) $i['name'])), 0, 200),
                'short' => mb_substr(trim(strip_tags((string) ($i['short'] ?? ''))), 0, 300),
                'long' => Engine\Sanitizer::richtext((string) ($i['long'] ?? '')),
                'price' => is_numeric($i['price'] ?? null) ? (float) $i['price'] : null,
                'discount_price' => is_numeric($i['discount_price'] ?? null) ? (float) $i['discount_price'] : null,
                'images' => array_values(array_filter(array_map(fn ($x) => $image((string) $x), array_slice((array) ($i['images'] ?? []), 0, 8)))),
                'cta' => ['type' => array_key_exists((string) ($cta['type'] ?? ''), ItemTypes::CTA_TYPES) ? (string) $cta['type'] : '', 'label' => mb_substr(trim(strip_tags((string) ($cta['label'] ?? ''))), 0, 60), 'value' => ''],
                'extra' => self::mapFields($extraFields, $extra, $fix),
                'featured' => empty($i['featured']) ? 0 : 1,
                'status' => in_array($i['status'] ?? '', ['active', 'out_of_stock'], true) ? $i['status'] : 'active',
            ];
        }
        // An imported file gets the same final check for contacts and links (it has no business to compare with).
        foreach (self::audit($out, ['names' => [], 'words' => [], 'address' => [], 'cities' => [], 'pincode' => '', 'handles' => [], 'slug' => '']) as $p) {
            $errors[] = "{$p['what']} in {$p['where']}: {$p['text']}";
            $fatal = true;
        }
        return [isset($fatal) ? null : $out, array_values(array_unique($errors))];
    }

    // ------------------------------------------------------------------ blueprint → preview / site

    /**
     * Rows for Engine\Renderer, straight from the JSON (no site needed). Stock photos render
     * from stock/; the business is a neutral sample.
     */
    public static function renderData(array $bp, string $key): array
    {
        $catIds = [];
        $categories = [];
        foreach ($bp['categories'] as $n => $c) {
            $id = $n + 1;
            $catIds[$c['type'] . '|' . $c['name']] = $id;
            $categories[] = ['id' => $id, 'site_id' => 0, 'type' => $c['type'], 'name' => $c['name'], 'slug' => slugify($c['name'], 120) ?: 'c' . $id,
                             'sort' => $n, 'status' => 'active', 'image' => $c['image'] ?? ''];
        }
        $items = [];
        foreach ($bp['items'] as $n => $i) {
            $items[] = [
                'id' => $n + 1, 'site_id' => 0, 'type' => $i['type'], 'category_id' => $catIds[$i['type'] . '|' . $i['category']] ?? null,
                'name' => $i['name'], 'slug' => (slugify($i['name'], 150) ?: 'item') . '-' . ($n + 1), 'short_description' => $i['short'], 'description' => $i['long'],
                'price' => $i['price'], 'discount_price' => $i['discount_price'], 'sku' => null, 'images' => $i['images'], 'cta' => $i['cta'],
                'extra' => $i['extra'], 'is_featured' => $i['featured'], 'status' => $i['status'], 'sort' => $n, 'seo_json' => null,
            ];
        }
        $registry = SectionRegistry::instance();
        $pages = [];
        $sections = [];
        $sid = 0;
        foreach ($bp['pages'] as $n => $p) {
            $pid = $n + 1;
            $pages[] = ['id' => $pid, 'site_id' => 0, 'slug' => $p['slug'], 'title' => $p['title'], 'type' => $p['type'], 'in_menu' => $p['in_menu'],
                        'sort' => $n, 'status' => 'published', 'seo_json' => null];
            foreach ($p['sections'] as $s) {
                $def = $registry->get($s['type']);
                if ($def === null) {
                    continue;
                }
                $content = self::mapFields($def['fields'], $s['content'], function (string $type, mixed $v, array $f) use ($catIds) {
                    if ($type === 'date' && is_string($v)) {
                        return Engine\SchemaForm::date($v);
                    }
                    if ($type === 'items' && is_array($v)) {
                        $v['category'] = (string) ($catIds[$f['item_type'] . '|' . ($v['category'] ?? '')] ?? '');
                    }
                    return $v;
                });
                $sections[$pid][] = ['id' => ++$sid, 'page_id' => $pid, 'type' => $s['type'], 'variant' => $s['variant'], 'sort' => $sid, 'is_enabled' => $s['is_enabled'],
                                     'visibility' => $s['visibility'], 'content_json' => json_encode($content), 'style_json' => json_encode($s['style']), 'custom_css' => $s['custom_css']];
            }
        }
        $settings = $bp['settings'];
        $settings['region'] = $bp['region'];
        return [
            'site'       => ['id' => 0, 'client_id' => 0, 'name' => 'Your Business Name', 'slug' => 'blueprint-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($key)),
                             'business_type' => $bp['business_type'], 'website_type' => $bp['website_type'], 'status' => 'draft', 'domain' => null,
                             'theme_json' => json_encode($bp['theme']), 'settings_json' => json_encode($settings)],
            'info'       => ['tagline' => 'Your tagline goes here', 'phones_json' => [['label' => '', 'number' => $bp['region'] === 'SA' ? '+966 50 000 0000' : '90000 00000']],
                             'whatsapp' => $bp['region'] === 'SA' ? '+966 50 000 0000' : '90000 00000', 'email' => 'hello@example.com', 'address' => 'Your street address',
                             'city' => 'Your City', 'client_city' => '', 'pincode' => '', 'hours_json' => [], 'holiday_json' => [], 'social_json' => [], 'branches_json' => []],
            'pages'      => $pages,
            'sections'   => $sections,
            'media'      => [],
            'items'      => $items,
            'categories' => $categories,
            'preset'     => $bp['preset_layer'] ?? null,
        ];
    }

    /**
     * Fill a (new, empty) site from a blueprint.
     * @return array{pages: int, sections: int, items: int, photos: int}
     */
    public static function apply(array $bp, int $siteId, string $key): array
    {
        return DB::transaction(function () use ($bp, $siteId, $key) {
            // 1. Stock photos → this site's Media library ("stock/x.jpg" → "media:12")
            $photos = 0;
            $bp = self::importStock($bp, $siteId, $photos);

            // 2. Design and layout
            $site = SiteRepository::find($siteId);
            $theme = $bp['theme'];
            if (preg_match('/^custom-/', (string) ($theme['preset'] ?? '')) && ThemePresetRepository::layerFor($theme) === null) {
                $theme['preset'] = (string) ($bp['preset_layer']['base_preset'] ?? Engine\ThemeCompiler::DEFAULT_PRESET);
            }
            SiteRepository::saveTheme($siteId, $theme);
            $settings = array_replace(SiteRepository::settings($site), $bp['settings']);
            $settings['seo'] = array_replace($settings['seo'] ?? [], SiteRepository::settings($site)['seo'] ?? [], $bp['settings']['seo'] ?? []);

            // 3. Categories and sample items
            $catIds = [];
            foreach ($bp['categories'] as $c) {
                $id = ItemCategoryRepository::ensure($siteId, $c['type'], $c['name']);
                $catIds[$c['type'] . '|' . $c['name']] = $id;
                if (($c['image'] ?? '') !== '' && UrlRules::isMediaRef($c['image'])) {
                    ItemCategoryRepository::setImage($id, $c['image']);
                }
            }
            $sampleItems = [];
            foreach ($bp['items'] as $i) {
                ItemRepository::save($siteId, $i['type'], [
                    'name' => $i['name'], 'slug' => '', 'category_id' => $catIds[$i['type'] . '|' . $i['category']] ?? null, 'short' => $i['short'], 'long' => $i['long'],
                    'price' => $i['price'], 'discount_price' => $i['discount_price'], 'sku' => '', 'images' => array_values(array_filter($i['images'])),
                    'cta' => $i['cta']['type'] !== '' ? $i['cta'] : ['type' => 'none'], 'extra' => $i['extra'], 'is_featured' => $i['featured'], 'status' => $i['status'],
                ]);
                $sampleItems[] = self::hash($i['name']);
            }

            // 4. Pages and sections (replacing the default pages of a new site)
            DB::delete('pages', ['site_id' => $siteId]);
            $registry = SectionRegistry::instance();
            $sampleTexts = [];
            $sections = 0;
            foreach ($bp['pages'] as $p) {
                $pageId = PageRepository::create($siteId, $p['title'], $p['slug'], (bool) $p['in_menu'], $p['type']);
                foreach ($p['sections'] as $s) {
                    $def = $registry->get($s['type']);
                    if ($def === null) {
                        continue;
                    }
                    $content = self::mapFields($def['fields'], $s['content'], function (string $type, mixed $v, array $f) use ($catIds, &$sampleTexts) {
                        if ($type === 'date' && is_string($v)) {
                            return Engine\SchemaForm::date($v); // sample notices dated around the day the site is made
                        }
                        if ($type === 'items' && is_array($v)) {
                            $v['category'] = (string) ($catIds[$f['item_type'] . '|' . ($v['category'] ?? '')] ?? '');
                            if ($v['category'] === '' && ($v['source'] ?? '') === 'category') {
                                $v['source'] = 'all';
                            }
                        } elseif (in_array($type, ['text', 'textarea', 'richtext'], true) && self::isSampleWorthy((string) $v)) {
                            $sampleTexts[] = self::hash((string) $v);
                        }
                        return $v;
                    });
                    $id = SectionRepository::create($pageId, $s['type'], $s['variant'], $content);
                    SectionRepository::saveAll($id, $content, $s['style'], $s['visibility'], $s['custom_css']);
                    if (!$s['is_enabled']) {
                        SectionRepository::update($id, ['is_enabled' => 0]);
                    }
                    $sections++;
                }
            }

            // 5. Remember what was sample content (publish checklist: "Sample text abhi bhi hai")
            $settings['blueprint'] = ['key' => $key, 'name' => (string) $bp['name'], 'applied' => date('c'),
                                      'texts' => array_values(array_unique($sampleTexts)), 'items' => array_values(array_unique($sampleItems))];
            SiteRepository::saveSettings($siteId, $settings);
            return ['pages' => count($bp['pages']), 'sections' => $sections, 'items' => count($bp['items']), 'photos' => $photos];
        });
    }

    /**
     * Every "stock/x.jpg" in the data becomes a "media:12" of this site's Media library (folder
     * "Samples"; a photo that is already there, by hash, is used again).
     */
    public static function importStock(array $data, int $siteId, int &$photos = 0): array
    {
        $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        preg_match_all('#"(stock/[^"]+\.(?:jpe?g|png|webp))"#i', $json, $m);
        $processor = new MediaProcessor(APP_ROOT);
        $map = [];
        foreach (array_unique($m[1]) as $path) {
            $file = APP_ROOT . '/' . $path;
            if (str_contains($path, '..') || !is_file($file)) {
                $map['"' . $path . '"'] = '""'; // photo not in this installation's stock library
                continue;
            }
            $hash = MediaProcessor::hash($file);
            $existing = MediaRepository::findByHash($siteId, $hash);
            if ($existing) {
                $id = (int) $existing['id'];
            } elseif ($twin = MediaRepository::findAnyByHash($hash, $siteId)) {
                // Another site has this stock photo in all its sizes already: copying the files takes a moment, resizing takes seconds.
                $id = MediaRepository::copyToSite(['folder' => 'Samples', 'filename' => basename($path), 'alt' => ''] + $twin, $siteId);
            } else {
                $id = MediaRepository::create($siteId, $processor->process($file, basename($path), $siteId), basename($path), 'Samples');
            }
            $map['"' . $path . '"'] = '"media:' . $id . '"';
            $photos++;
        }
        return $map ? json_decode(strtr($json, $map), true) : $data;
    }

    /**
     * Add a saved block (saved_blocks row, see blockFromSection) to a page as a new section at the end.
     * Its texts count as sample content for the publish checklist.
     * @return int new section id
     */
    public static function applyBlock(array $block, int $siteId, int $pageId): int
    {
        $def = SectionRegistry::instance()->get((string) $block['section_type']) ?? throw new InvalidArgumentException('This block’s section type is not installed.');
        $variant = SectionRegistry::instance()->hasVariant($block['section_type'], (string) $block['variant']) ? (string) $block['variant'] : SectionRegistry::instance()->firstVariant($block['section_type']);
        $form = new SchemaForm();
        return DB::transaction(function () use ($block, $siteId, $pageId, $def, $variant, $form) {
            $data = self::importStock(['content' => json_decode((string) ($block['content_json'] ?? ''), true) ?: [], 'style' => json_decode((string) ($block['style_json'] ?? ''), true) ?: []], $siteId);
            $sampleTexts = [];
            $content = self::mapFields($def['fields'], $form->normalize($def['fields'], $data['content']), function (string $type, mixed $v) use (&$sampleTexts) {
                if ($type === 'items' && is_array($v)) {
                    $v['category'] = ''; // categories belong to the site the block came from
                    $v['source'] = ($v['source'] ?? '') === 'category' ? 'all' : ($v['source'] ?? 'all');
                } elseif (in_array($type, ['text', 'textarea', 'richtext'], true) && self::isSampleWorthy((string) $v)) {
                    $sampleTexts[] = self::hash((string) $v);
                }
                return $v;
            });
            $id = SectionRepository::create($pageId, (string) $block['section_type'], $variant, $content);
            SectionRepository::saveAll($id, $content, $form->normalize(Engine\SectionStyle::fields(), $data['style']), 'all', Engine\CssSanitizer::clean((string) ($block['custom_css'] ?? '')));

            $site = SiteRepository::find($siteId);
            $settings = SiteRepository::settings($site);
            $mark = is_array($settings['blueprint'] ?? null) ? $settings['blueprint'] : ['key' => 'blocks', 'name' => 'Saved blocks', 'applied' => date('c'), 'texts' => [], 'items' => []];
            $mark['texts'] = array_values(array_unique(array_merge((array) ($mark['texts'] ?? []), $sampleTexts)));
            $settings['blueprint'] = $mark;
            SiteRepository::saveSettings($siteId, $settings);
            return $id;
        });
    }

    // ------------------------------------------------------------------ sample content still there?

    /**
     * Blueprint sample content that was never changed.
     * @param array $data ExportRepository::data()
     * @return array{texts: string[], items: int} texts: "Hero › Heading (Home)"
     */
    public static function remainingSamples(array $site, array $data): array
    {
        $marker = SiteRepository::settings($site)['blueprint'] ?? null;
        if (!is_array($marker)) {
            return ['texts' => [], 'items' => 0];
        }
        $texts = array_flip((array) ($marker['texts'] ?? []));
        $itemNames = array_flip((array) ($marker['items'] ?? []));
        $registry = SectionRegistry::instance();
        $found = [];
        foreach ($data['pages'] as $p) {
            foreach ($data['sections'][(int) $p['id']] ?? [] as $s) {
                $def = $registry->get((string) $s['type']);
                if ($def === null || !(int) $s['is_enabled']) {
                    continue;
                }
                $content = json_decode((string) ($s['content_json'] ?? ''), true) ?: [];
                self::mapFields($def['fields'], (new SchemaForm())->normalize($def['fields'], $content), function (string $type, mixed $v, array $f) use ($texts, $def, $p, &$found) {
                    if (in_array($type, ['text', 'textarea', 'richtext'], true) && isset($texts[self::hash((string) $v)])) {
                        $found[] = $def['label'] . ' › ' . $f['label'] . ' (' . $p['title'] . ')';
                    }
                    return $v;
                });
            }
        }
        $items = 0;
        foreach ($data['items'] as $i) {
            $items += $i['status'] !== 'hidden' && isset($itemNames[self::hash((string) $i['name'])]) ? 1 : 0;
        }
        return ['texts' => array_values(array_unique($found)), 'items' => $items];
    }

    private static function isSampleWorthy(string $value): bool
    {
        return mb_strlen(trim(strip_tags($value))) >= self::SAMPLE_MIN_CHARS;
    }

    private static function hash(string $value): string
    {
        return substr(sha1(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', strip_tags($value))))), 0, 16);
    }

    // ------------------------------------------------------------------ helper

    /**
     * Apply $fn to every value of a content array, following the field schema (repeaters are
     * walked row by row). $fn(string $type, mixed $value, array $field): mixed
     */
    public static function mapFields(array $fields, array $content, callable $fn): array
    {
        foreach ($fields as $f) {
            $name = $f['name'] ?? null;
            if ($name === null || ($f['type'] ?? '') === 'heading' || !array_key_exists($name, $content)) {
                continue;
            }
            if ($f['type'] === 'repeater') {
                $content[$name] = array_values(array_map(fn ($row) => self::mapFields($f['fields'], is_array($row) ? $row : [], $fn), (array) $content[$name]));
            } else {
                $content[$name] = $fn($f['type'], $content[$name], $f);
            }
        }
        return $content;
    }
}
