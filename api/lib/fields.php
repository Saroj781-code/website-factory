<?php
declare(strict_types=1);
defined('WF_API') || exit;

/**
 * What the onboarding form asks, by part and business type, and the cleaning of what comes back.
 * Labels are lang keys "f.<key>" (lib/lang.php). Everything is stored as plain text; the admin
 * panel checks it again with its own rules before it reaches a site.
 */
final class OnboardingFields
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** key => [type, max length, required]. Types: text tel email url textarea select:<a|b|c> */
    private const DETAILS = [
        'name'     => ['text', 120, true],
        'tagline'  => ['text', 160, false],
        'phone'    => ['tel', 20, true],
        'phone2'   => ['tel', 20, false],
        'whatsapp' => ['tel', 20, false],
        'email'    => ['email', 150, false],
        'address'  => ['textarea', 300, false],
        'city'     => ['text', 80, false],
        'pincode'  => ['text', 12, false],
        'map_link' => ['url', 500, false],
    ];

    private const SOCIAL = [
        'facebook'  => ['url', 300, false],
        'instagram' => ['url', 300, false],
        'youtube'   => ['url', 300, false],
        'google'    => ['url', 500, false],
        'website'   => ['url', 300, false],
    ];

    private const EXTRA = [
        'restaurant' => [
            'cuisines'      => ['text', 200, false],
            'food_type'     => ['select:veg|nonveg|both', 10, false],
            'delivery'      => ['select:yes|no', 5, false],
            'delivery_note' => ['text', 200, false],
        ],
        'salon' => [
            'services_list' => ['textarea', 1500, false],
            'for_whom'      => ['select:ladies|gents|unisex', 10, false],
            'home_service'  => ['select:yes|no', 5, false],
        ],
        'clinic' => [
            'doctors'      => ['textarea', 1500, false],
            'specialities' => ['textarea', 800, false],
            'emergency'    => ['select:yes|no', 5, false],
        ],
        'gym' => [
            'facilities' => ['textarea', 800, false],
            'batches'    => ['textarea', 800, false],
            'plans_list' => ['textarea', 1000, false],
        ],
        'shop' => [
            'categories' => ['textarea', 800, false],
            'brands'     => ['textarea', 600, false],
            'delivery'   => ['select:yes|no', 5, false],
        ],
        'isp' => [
            'plans_list'    => ['textarea', 1500, false],
            'areas'         => ['textarea', 1500, false],
            'support_hours' => ['text', 120, false],
        ],
        '*' => [
            'services_list' => ['textarea', 1500, false],
            'areas'         => ['textarea', 800, false],
        ],
    ];

    /** At the end of "extra" for every business type. */
    private const COMMON_EXTRA = [
        'about' => ['textarea', 1200, false],
        'notes' => ['textarea', 1200, false],
    ];

    /** The Excel templates offered for the price list: business type => item types (files in onboarding/templates/). */
    public const TEMPLATES = [
        'restaurant' => ['menu'],
        'salon'      => ['service'],
        'clinic'     => ['service'],
        'gym'        => ['plan', 'service'],
        'shop'       => ['product'],
        'isp'        => ['plan'],
        'automobile' => ['service', 'product'],
        'realestate' => ['service'],
        'agency'     => ['service'],
    ];

    /** @return array<string, array{0: string, 1: int, 2: bool}> the text fields of one part */
    public static function of(string $part, string $businessType): array
    {
        return match ($part) {
            'details' => self::DETAILS,
            'social'  => self::SOCIAL,
            'extra'   => (self::EXTRA[$businessType] ?? self::EXTRA['*']) + self::COMMON_EXTRA,
            default   => [],
        };
    }

    /**
     * Clean what the form sent for the parts this link asks for. Unknown keys are dropped.
     * @param bool $final true on submit: required fields must be filled
     * @return array{0: array, 1: array<string, string>} [clean data, field => lang key of the problem]
     */
    public static function clean(array $posted, array $token, bool $final): array
    {
        $data = [];
        $errors = [];
        foreach (['details', 'social', 'extra'] as $part) {
            if (!in_array($part, $token['parts'], true)) {
                continue;
            }
            foreach (self::of($part, $token['type']) as $key => [$type, $max, $required]) {
                $value = self::text($posted[$key] ?? '', $max, $type === 'textarea');
                if ($value === '') {
                    if ($required && $final) {
                        $errors[$key] = 'e.required';
                    }
                    $data[$key] = '';
                    continue;
                }
                $problem = match (true) {
                    $type === 'tel'   => preg_match('/^\+?[0-9][0-9\s\-()]{6,18}$/', $value) && strlen((string) preg_replace('/\D/', '', $value)) >= 8 ? '' : 'e.phone',
                    $type === 'email' => filter_var($value, FILTER_VALIDATE_EMAIL) ? '' : 'e.email',
                    $type === 'url'   => self::url($value) !== '' ? '' : 'e.url',
                    str_starts_with($type, 'select:') => in_array($value, explode('|', substr($type, 7)), true) ? '' : 'e.choice',
                    default => '',
                };
                if ($problem !== '') {
                    $errors[$key] = $problem;
                }
                $data[$key] = $type === 'url' && $problem === '' ? self::url($value) : $value;
            }
        }
        if (in_array('hours', $token['parts'], true)) {
            $hours = [];
            foreach (self::DAYS as $day) {
                $row = is_array($posted['hours'][$day] ?? null) ? $posted['hours'][$day] : [];
                $open = self::time($row['open'] ?? '');
                $close = self::time($row['close'] ?? '');
                $closed = !empty($row['closed']);
                if (!$closed && ($open === '') !== ($close === '')) {
                    $errors['hours'] = 'e.hours';
                }
                $hours[$day] = ['closed' => $closed, 'open' => $closed ? '' : $open, 'close' => $closed ? '' : $close];
            }
            $data['hours'] = $hours;
            $data['hours_note'] = self::text($posted['hours_note'] ?? '', 200, false);
        }
        return [$data, $errors];
    }

    /** Plain text: no tags, no control characters, trimmed, cut to length. */
    public static function text(mixed $value, int $max, bool $multiline): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = strip_tags(str_replace("\0", '', $value));
        $value = (string) preg_replace($multiline ? '/[^\P{C}\n]+/u' : '/\p{C}+/u', ' ', str_replace(["\r\n", "\r"], "\n", $value));
        $value = $multiline ? (string) preg_replace('/\n{3,}/', "\n\n", $value) : (string) preg_replace('/\s+/u', ' ', $value);
        return mb_substr(trim($value), 0, $max);
    }

    /** A http(s) link ("instagram.com/x" gets https://), or ''. */
    private static function url(string $value): string
    {
        if (!preg_match('#^https?://#i', $value)) {
            $value = 'https://' . ltrim($value, '/');
        }
        $host = parse_url($value, PHP_URL_HOST);
        return filter_var($value, FILTER_VALIDATE_URL) && is_string($host) && str_contains($host, '.') ? $value : '';
    }

    private static function time(mixed $value): string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) ? $value : '';
    }
}
