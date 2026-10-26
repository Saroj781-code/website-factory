<?php
declare(strict_types=1);

/**
 * The rules of prospecting, all editable in Settings (app_settings "prospecting"):
 *   lead score (0–100) · category → blueprint · what counts as "no real website".
 * Pure functions over a prospect's fields — nothing here reads or writes prospects.
 */
final class ProspectRules
{
    public const LABELS = ['hot' => 'Hot', 'warm' => 'Warm', 'cold' => 'Cold', 'no_contact' => 'No contact', 'excluded' => 'Excluded'];
    public const LABEL_COLORS = ['hot' => 'danger', 'warm' => 'warning', 'cold' => 'secondary', 'no_contact' => 'light', 'excluded' => 'dark'];

    /** Countries whose restaurants get the Gulf blueprint. */
    public const GULF = ['SA', 'AE', 'QA', 'OM', 'KW', 'BH'];

    private const COUNTRIES = [
        'india' => 'IN', 'bharat' => 'IN', 'saudi arabia' => 'SA', 'saudi' => 'SA', 'ksa' => 'SA', 'kingdom of saudi arabia' => 'SA',
        'united arab emirates' => 'AE', 'uae' => 'AE', 'emirates' => 'AE', 'qatar' => 'QA', 'oman' => 'OM', 'kuwait' => 'KW', 'bahrain' => 'BH',
        'nepal' => 'NP', 'bangladesh' => 'BD', 'sri lanka' => 'LK', 'united states' => 'US', 'usa' => 'US', 'united kingdom' => 'GB', 'uk' => 'GB',
    ];

    public static function defaults(): array
    {
        return [
            'weights' => ['no_website' => 40, 'social_only' => 30, 'rating' => 15, 'reviews' => 10, 'blueprint' => 15,
                          'broken_site' => 25, 'no_https' => 10], // from the website check (Phase 6A-5)
            'rating_min' => 4.0,
            'reviews_min' => 30,
            'hot' => 70,
            'warm' => 40,
            // A "website" on one of these is a listing or a social page, not the business's own site.
            'social_domains' => ['facebook.com', 'fb.com', 'fb.me', 'instagram.com', 'justdial.com', 'sulekha.com', 'indiamart.com', 'tradeindia.com', 'linktr.ee',
                'wa.me', 'whatsapp.com', 'business.site', 'g.page', 'google.com', 'goo.gl', 'youtube.com', 'x.com', 'twitter.com', 'zomato.com', 'swiggy.com',
                'magicpin.in', 'practo.com', 'olx.in', 'tripadvisor.com', 'tripadvisor.in'],
            // Checked first: a category with one of these never gets a blueprint by itself.
            'no_blueprint' => ['lodge', 'resort', 'guest house', 'guesthouse', 'homestay', 'home stay', 'inn', 'hostel',
                'dance academy', 'music academy', 'cricket academy', 'sports academy', 'football academy', 'badminton academy'],
            // A category that is exactly one of these (nothing else in it) gets no blueprint either: "Hotel" alone is
            // usually a place to stay and is looked at by hand, while "Hotel & Restaurant" still matches the rules below.
            'no_blueprint_exact' => ['hotel', 'hotels'],
            // First rule with a matching keyword wins. "blueprint" '' = use the blueprint of that name (see blueprintKeys()).
            'categories' => [
                ['id' => 'restaurant', 'label' => 'Restaurant', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['restaurant', 'cafe', 'café', 'dhaba', 'hotel', 'bakery', 'sweet shop', 'sweets', 'biryani', 'tiffin', 'fast food', 'food court', 'mess', 'eatery']],
                ['id' => 'salon', 'label' => 'Salon', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['salon', 'beauty parlour', 'beauty parlor', 'parlour', 'spa', 'barber', 'makeup', 'hair', 'nail']],
                // Before Clinic: "City Hospital & Diagnostic Centre" is a hospital.
                ['id' => 'hospital', 'label' => 'Hospital', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['hospital', 'nursing home', 'multispeciality', 'multi-speciality', 'multi speciality', 'multispecialty', 'multi-specialty', 'medical college']],
                // Education: a play school before a school ("Little Stars Play School"), a college before a school
                // ("… School and College", "… Coaching Academy").
                ['id' => 'playschool', 'label' => 'Play School', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['play school', 'playschool', 'play-school', 'preschool', 'pre-school', 'pre school', 'kindergarten', 'montessori', 'day care', 'daycare', 'creche', 'crèche']],
                ['id' => 'college', 'label' => 'College / Institute', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['college', 'university', 'institute', 'coaching', 'tuition', 'tutorial', 'training centre', 'training center', 'nursing college', 'iti']],
                ['id' => 'school', 'label' => 'School', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['school', 'public school', 'high school', 'vidyalaya', 'vidyalay', 'vidya mandir', 'convent', 'shishu mandir']],
                ['id' => 'clinic', 'label' => 'Clinic', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['clinic', 'doctor', 'dentist', 'dental', 'diagnostic', 'physiotherapy', 'physiotherapist', 'pathology']],
                ['id' => 'gym', 'label' => 'Gym', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['gym', 'fitness', 'yoga', 'zumba', 'crossfit', 'pilates']],
                // Before Shop: "Mobile Repair", "AC Service Centre" are local services (Shop has "mobile", "electronics").
                ['id' => 'services', 'label' => 'Local services', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['plumber', 'plumbing', 'electrician', 'electrical works', 'electrical contractor', 'repair', 'repairing', 'service centre', 'service center',
                               'ac service', 'ac repair', 'air conditioner', 'refrigerator', 'washing machine', 'ro service', 'water purifier', 'carpenter', 'carpentry',
                               'painter', 'painting contractor', 'pest control', 'cctv installation', 'inverter', 'appliance']],
                ['id' => 'shop', 'label' => 'Shop', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['shop', 'store', 'kirana', 'grocery', 'mobile', 'electronics', 'boutique', 'garment', 'garments', 'hardware', 'supermarket', 'mart',
                               'pharmacy', 'medical store', 'chemist', 'medicals']],
                ['id' => 'isp', 'label' => 'Internet Provider', 'blueprint' => '', 'gulf_blueprint' => '',
                 'keywords' => ['internet', 'broadband', 'isp', 'wifi', 'wi-fi', 'fiber', 'fibre']],
            ],
            'purge_months' => 0, // 0 = never delete Lost / Do-not-contact automatically
        ];
    }

    /** Saved settings over the defaults. */
    public static function settings(): array
    {
        $saved = AppSettings::get('prospecting', []);
        $s = array_replace(self::defaults(), is_array($saved) ? $saved : []);
        $s['weights'] = array_replace(self::defaults()['weights'], is_array($s['weights']) ? $s['weights'] : []);
        $s['categories'] = self::withNewRules(is_array($s['categories']) ? $s['categories'] : [], self::defaults()['categories']);
        return $s;
    }

    /**
     * Saved category rules plus the rules added to the defaults since they were saved (e.g. Hospital),
     * each at its default position. A keyword that moved to a new rule is taken out of the saved rule
     * it used to be in, so the new rule is not only first but also the only one.
     */
    public static function withNewRules(array $saved, array $defaults): array
    {
        $have = array_column($saved, null, 'id');
        $new = array_values(array_filter($defaults, fn ($r) => !isset($have[$r['id']])));
        if (!$new) {
            return $saved;
        }
        $moved = array_merge(...array_column($new, 'keywords'));
        $out = [];
        foreach ($defaults as $rule) {
            if (isset($have[$rule['id']])) {
                $have[$rule['id']]['keywords'] = array_values(array_diff((array) $have[$rule['id']]['keywords'], $moved));
                $out[] = $have[$rule['id']];
            } else {
                $out[] = $rule;
            }
        }
        return $out;
    }

    /**
     * The blueprint each category rule points at when none was chosen in Settings:
     * the saved blueprint of that name, else the built-in one of that business type.
     * @return array<string, array{0: string, 1: string}> rule id => [blueprint key, gulf blueprint key]
     */
    public static function blueprintKeys(array $settings): array
    {
        static $byName = null, $byType = null;
        if ($byName === null) {
            $byName = [];
            $byType = [];
            foreach (BlueprintRepository::all() as $b) {
                $byName[mb_strtolower($b['name'])] ??= $b['key'];
                $byType[$b['business_type'] . '|' . $b['region']] ??= $b['key'];
                $byType[$b['business_type']] ??= $b['key'];
            }
        }
        $exists = fn (string $key) => $key !== '' && BlueprintRepository::find($key) !== null;
        $out = [];
        foreach ($settings['categories'] as $rule) {
            $label = mb_strtolower((string) $rule['label']);
            $own = $exists((string) $rule['blueprint']) ? $rule['blueprint'] : ($byName[$label] ?? $byType[$rule['id']] ?? '');
            $gulf = $exists((string) $rule['gulf_blueprint']) ? $rule['gulf_blueprint'] : ($byName[$label . ' (gulf)'] ?? $byType[$rule['id'] . '|SA'] ?? $own);
            $out[(string) $rule['id']] = [(string) $own, (string) $gulf];
        }
        return $out;
    }

    /**
     * The blueprint for a business, from its category (its name when it has no category).
     * @return array{key: ?string, rule: string} key null = "No blueprint"; rule: the label that matched, '' when none
     */
    public static function blueprintFor(string $category, string $name, string $country, ?array $settings = null): array
    {
        $settings ??= self::settings();
        $text = trim($category) !== '' ? $category : $name;
        $whole = trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $category)));
        $exact = array_map(fn ($k) => trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', (string) $k))), (array) ($settings['no_blueprint_exact'] ?? []));
        if (($whole !== '' && in_array($whole, $exact, true)) || self::hasKeyword($text, $settings['no_blueprint'])) {
            return ['key' => null, 'rule' => ''];
        }
        $keys = self::blueprintKeys($settings);
        foreach ($settings['categories'] as $rule) {
            if (self::hasKeyword($text, (array) $rule['keywords'])) {
                [$own, $gulf] = $keys[(string) $rule['id']] ?? ['', ''];
                $key = in_array($country, self::GULF, true) ? $gulf : $own;
                return ['key' => $key !== '' ? $key : null, 'rule' => (string) $rule['label']];
            }
        }
        return ['key' => null, 'rule' => ''];
    }

    /** A keyword as a whole word (or phrase) anywhere in the text. */
    private static function hasKeyword(string $text, array $keywords): bool
    {
        $text = ' ' . mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)) . ' ';
        foreach ($keywords as $k) {
            $k = trim(mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', (string) $k)));
            if ($k !== '' && (str_contains($text, ' ' . $k . ' ') || str_contains($text, ' ' . $k . 's '))) {
                return true;
            }
        }
        return false;
    }

    /** none | social | own */
    public static function websiteKind(string $website, ?array $settings = null): string
    {
        $website = trim($website);
        if ($website === '') {
            return 'none';
        }
        $host = strtolower((string) parse_url(preg_match('#^https?://#i', $website) ? $website : 'https://' . $website, PHP_URL_HOST));
        $host = (string) preg_replace('/^www\./', '', $host);
        if ($host === '') {
            return 'none';
        }
        foreach (($settings ?? self::settings())['social_domains'] as $d) {
            $d = strtolower(trim((string) $d));
            if ($d !== '' && ($host === $d || str_ends_with($host, '.' . $d))) {
                return 'social';
            }
        }
        return 'own';
    }

    /**
     * @param array $p prospect fields: phone, website, website_status, rating, review_count, closed, blueprint_key
     * @return array{score: int, label: string, parts: array<int, array{0: string, 1: int}>}
     */
    public static function score(array $p, ?array $settings = null): array
    {
        $s = $settings ?? self::settings();
        if (!empty($p['closed'])) {
            return ['score' => 0, 'label' => 'excluded', 'parts' => [['Permanently closed', 0]]];
        }
        if (trim((string) ($p['phone'] ?? '')) === '' && trim((string) ($p['whatsapp'] ?? '')) === '') {
            return ['score' => 0, 'label' => 'no_contact', 'parts' => [['No phone number', 0]]];
        }
        $w = $s['weights'];
        $parts = [];
        $kind = self::websiteKind((string) ($p['website'] ?? ''), $s);
        if ($kind === 'none') {
            $parts[] = ['No website', (int) $w['no_website']];
        } elseif ($kind === 'social') {
            $parts[] = ['Only a social page / listing as website', (int) $w['social_only']];
        } elseif (($p['website_status'] ?? null) === 'broken') {
            $parts[] = ['Its website does not open', (int) $w['broken_site']];
        } elseif (($p['website_status'] ?? null) === 'no_https') {
            $parts[] = ['Its website has no https', (int) $w['no_https']];
        } else {
            $parts[] = ['Has its own website', 0];
        }
        $rating = $p['rating'] ?? null;
        if ($rating !== null && $rating !== '' && (float) $rating >= (float) $s['rating_min']) {
            $parts[] = ['Rating ' . number_format((float) $rating, 1) . ' (≥ ' . number_format((float) $s['rating_min'], 1) . ')', (int) $w['rating']];
        }
        $reviews = $p['review_count'] ?? null;
        if ($reviews !== null && $reviews !== '' && (int) $reviews >= (int) $s['reviews_min']) {
            $parts[] = [(int) $reviews . ' reviews (≥ ' . (int) $s['reviews_min'] . ')', (int) $w['reviews']];
        }
        if (!empty($p['blueprint_key'])) {
            $parts[] = ['A blueprint fits its category', (int) $w['blueprint']];
        }
        $score = max(0, min(100, array_sum(array_column($parts, 1))));
        return ['score' => $score, 'label' => $score >= (int) $s['hot'] ? 'hot' : ($score >= (int) $s['warm'] ? 'warm' : 'cold'), 'parts' => $parts];
    }

    /** "Saudi Arabia" / "sa" / "" → "SA" / "SA" / "IN". An unknown name → IN as well. */
    public static function countryCode(string $value): string
    {
        $v = mb_strtolower(trim($value));
        if ($v === '') {
            return 'IN';
        }
        if (isset(self::COUNTRIES[$v])) {
            return self::COUNTRIES[$v];
        }
        return preg_match('/^[a-z]{2}$/', $v) ? strtoupper($v) : 'IN';
    }

    /** Digits of a phone number without country code or leading zero — the same number always gives the same key. */
    public static function phoneKey(string $phone, string $country): ?string
    {
        $d = ltrim((string) preg_replace('/\D/', '', $phone), '0');
        if (strlen($d) < 7) {
            return null;
        }
        $national = ['IN' => 10, 'SA' => 9, 'AE' => 9, 'QA' => 8, 'OM' => 8, 'KW' => 8, 'BH' => 8][$country] ?? 10;
        return strlen($d) > $national ? substr($d, -$national) : $d;
    }

    public static function nameKey(string $name, string $city): string
    {
        $norm = fn (string $s) => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
        return mb_substr($norm($name) . '|' . $norm($city), 0, 190);
    }
}
