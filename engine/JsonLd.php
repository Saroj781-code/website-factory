<?php
declare(strict_types=1);

namespace Engine;

/**
 * schema.org structured data (JSON-LD) for search engines: the business (per business type),
 * breadcrumbs, and products / menu items on detail pages. Absolute URLs only — without a
 * domain the URL properties are left out.
 */
final class JsonLd
{
    /** Business type (Options::BUSINESS_TYPES) → schema.org type. */
    public const TYPES = [
        'restaurant' => 'Restaurant',
        'salon'      => 'BeautySalon',
        'clinic'     => 'MedicalClinic',
        'hospital'   => 'Hospital',
        'playschool' => 'Preschool',
        'school'     => 'School',
        'college'    => 'CollegeOrUniversity',
        'gym'        => 'ExerciseGym',
        'automobile' => 'AutomotiveBusiness',
        'isp'        => 'LocalBusiness',
        'shop'       => 'Store',
        'realestate' => 'RealEstateAgent',
        'agency'     => 'ProfessionalService',
        'services'   => 'HomeAndConstructionBusiness',
    ];

    private const DAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];

    /**
     * @param array  $info    Renderer's prepared Business info (phones, email, hours_week, social, branches …)
     * @param array  $raw     raw site_info row (street address, lat/lng)
     * @param array  $seo     Seo::settings()
     * @param string $siteUrl Seo::siteUrl() ('' without a domain)
     * @param string $image   absolute share image URL, $logo absolute logo URL ('' when none)
     */
    public static function business(array $site, array $info, array $raw, array $seo, string $siteUrl, string $description, string $image, string $logo): array
    {
        $type = self::TYPES[(string) ($site['business_type'] ?? '')] ?? 'LocalBusiness';
        $node = ['@context' => 'https://schema.org', '@type' => $type];
        if ($siteUrl !== '') {
            $node['@id'] = $siteUrl . '#business';
            $node['url'] = $siteUrl;
        }
        $node['name'] = (string) $site['name'];
        $node += array_filter([
            'description' => $description,
            'image'       => $image ?: $logo,
            'logo'        => $logo,
            'telephone'   => self::phone($info['phone']['display'] ?? ''),
            'email'       => $info['email']['display'] ?? '',
            'priceRange'  => $seo['price_range'],
            'servesCuisine' => $type === 'Restaurant' ? $seo['cuisine'] : '',
        ]);
        if ($address = self::address((string) ($raw['address'] ?? ''), (string) $info['city'], (string) $info['pincode'])) {
            $node['address'] = $address;
        }
        if (is_numeric($raw['lat'] ?? null) && is_numeric($raw['lng'] ?? null)) {
            $node['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => (float) $raw['lat'], 'longitude' => (float) $raw['lng']];
        }
        if ($hours = self::hours($info['hours_week'] ?? [])) {
            $node['openingHoursSpecification'] = $hours;
        }
        if ($info['social']) {
            $node['sameAs'] = array_values(array_column($info['social'], 'url'));
        }
        foreach ($info['branches'] as $b) {
            $node['department'][] = array_filter([
                '@type'     => $type,
                'name'      => $b['name'],
                'address'   => $b['address'] !== '' ? ['@type' => 'PostalAddress', 'streetAddress' => $b['address'], 'addressCountry' => Region::current()->country] : null,
                'telephone' => self::phone($b['phone']['display'] ?? ''),
            ]);
        }
        return $node;
    }

    /** @param array<int, array{name: string, url: string}> $trail  absolute URLs, home first */
    public static function breadcrumb(array $trail): array
    {
        $items = [];
        foreach (array_values($trail) as $i => $t) {
            $items[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $t['name'], 'item' => $t['url']];
        }
        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /**
     * Product (shop items) or MenuItem (restaurant menu) with its price. Null without a price:
     * Google requires an offer for product results.
     * @param array    $view   ItemPresenter view
     * @param string[] $images absolute image URLs
     */
    public static function item(array $view, string $url, array $images, string $description): ?array
    {
        if ($view['price'] === null) {
            return null;
        }
        $menu = $view['type'] === 'menu';
        $offer = array_filter([
            '@type'         => 'Offer',
            'price'         => number_format((float) $view['price'], 2, '.', ''),
            'priceCurrency' => Region::current()->currency,
            'availability'  => 'https://schema.org/' . ($view['out_of_stock'] ? 'OutOfStock' : 'InStock'),
            'url'           => $url,
        ]);
        $node = array_filter([
            '@context'    => 'https://schema.org',
            '@type'       => $menu ? 'MenuItem' : 'Product',
            'name'        => (string) $view['name'],
            'description' => $description,
            'image'       => $images ?: null,
            'sku'         => $menu ? '' : (string) $view['sku'],
            'url'         => $url,
            'category'    => (string) $view['category'],
            'offers'      => $offer,
        ]);
        if ($menu && ($diet = ['veg' => 'VegetarianDiet'][$view['extra']['diet'] ?? ''] ?? null)) {
            $node['suitableForDiet'] = 'https://schema.org/' . $diet;
        }
        return $node;
    }

    /** <script type="application/ld+json"> blocks — "<" is escaped, so text cannot end the script. */
    public static function scripts(array $nodes): string
    {
        $out = '';
        foreach (array_filter($nodes) as $node) {
            $json = json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
            $out .= '<script type="application/ld+json">' . $json . "</script>\n";
        }
        return $out;
    }

    private static function address(string $street, string $city, string $pincode): ?array
    {
        $street = trim((string) preg_replace('/\s+/u', ' ', $street));
        if ($street === '' && $city === '') {
            return null;
        }
        return array_filter([
            '@type'           => 'PostalAddress',
            'streetAddress'   => $street,
            'addressLocality' => $city,
            'postalCode'      => $pincode,
            'addressCountry'  => Region::current()->country,
        ]);
    }

    /** Days with the same time slots are grouped into one specification. */
    private static function hours(array $week): array
    {
        $groups = [];
        foreach (self::DAYS as $key => $day) {
            $d = $week[$key] ?? null;
            if (!$d || $d['closed'] || !$d['slots']) {
                continue;
            }
            foreach ($d['slots'] as [$open, $close]) {
                $groups["{$open}-{$close}"]['days'][] = $day;
                $groups["{$open}-{$close}"]['slot'] = [$open, $close];
            }
        }
        $out = [];
        foreach ($groups as $g) {
            $out[] = ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $g['days'], 'opens' => $g['slot'][0], 'closes' => $g['slot'][1]];
        }
        return $out;
    }

    /** "+91 98765 43210" style; the displayed number when it cannot be read. */
    private static function phone(string $display): string
    {
        return trim($display) === '' ? '' : Region::current()->internationalPhone($display);
    }
}
