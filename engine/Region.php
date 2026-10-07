<?php
declare(strict_types=1);

namespace Engine;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Country settings of a site (sites.settings_json → region, default India): money format,
 * phone rules, timezone, postal code, the country / currency in structured data, and the
 * wording that differs per country (WhatsApp order text, legal templates).
 *
 * One region is "current" while a site is rendered or edited (Region::set), so Money,
 * BusinessHours, UrlRules and PhoneRules need no extra parameters.
 */
final class Region
{
    public const DEFAULT = 'IN';

    private const REGIONS = [
        'IN' => [
            'label'         => 'India',
            'country'       => 'IN',
            'country_name'  => 'India',
            'currency'      => 'INR',
            'currency_name' => 'Indian Rupees (₹)',
            'symbol'        => '₹',
            'timezone'      => 'Asia/Kolkata',
            'utc_offset'    => '330', // minutes, for browsers without Intl time zones
            'dial'          => '91',
            'og_locale'     => 'en_IN',
            'postal_label'  => 'PIN code',
            'postal_regex'  => '/^[1-9]\d{5}$/',
            'postal_hint'   => 'PIN code is 6 digits.',
            'postal_example' => '753001',
            'phone_example' => '98765 43210',
            'privacy_law'   => 'the Digital Personal Data Protection Act, 2023',
            'law'           => 'the laws of India',
            'refund_method' => 'by UPI / bank transfer',
            'order_text'    => 'Hi, mujhe *{name}* order karna hai{price}.',
            'enquire_text'  => 'Hi, mujhe *{name}* ke baare mein jaankari chahiye.',
        ],
        'SA' => [
            'label'         => 'Saudi Arabia',
            'country'       => 'SA',
            'country_name'  => 'Saudi Arabia',
            'currency'      => 'SAR',
            'currency_name' => 'Saudi Riyals (SAR)',
            'symbol'        => 'SAR ',
            'timezone'      => 'Asia/Riyadh',
            'utc_offset'    => '180',
            'dial'          => '966',
            'og_locale'     => 'en_US',
            'postal_label'  => 'Postal code',
            'postal_regex'  => '/^\d{5}$/',
            'postal_hint'   => 'Postal code is 5 digits.',
            'postal_example' => '34441',
            'phone_example' => '+966 53 123 4567',
            'privacy_law'   => 'the Personal Data Protection Law (PDPL) of Saudi Arabia',
            'law'           => 'the laws of the Kingdom of Saudi Arabia',
            'refund_method' => 'by bank transfer',
            'order_text'    => 'Hi, I would like to order *{name}*{price}.',
            'enquire_text'  => 'Hi, I would like to know more about *{name}*.',
        ],
    ];

    private static ?self $current = null;

    private function __construct(public readonly string $code, private readonly array $r)
    {
    }

    public static function get(string $code): self
    {
        $code = isset(self::REGIONS[$code]) ? $code : self::DEFAULT;
        return new self($code, self::REGIONS[$code]);
    }

    /** Region of a sites row (settings_json → region). */
    public static function of(array $site): self
    {
        $settings = is_array($site['settings_json'] ?? null) ? $site['settings_json'] : json_decode((string) ($site['settings_json'] ?? ''), true);
        return self::get((string) ($settings['region'] ?? self::DEFAULT));
    }

    /** code => label, for the site form. */
    public static function options(): array
    {
        return array_map(fn (array $r) => $r['label'], self::REGIONS);
    }

    public static function set(self $region): void
    {
        self::$current = $region;
    }

    public static function current(): self
    {
        return self::$current ??= self::get(self::DEFAULT);
    }

    /** A config value: country, currency, symbol, timezone, dial, og_locale, postal_*, law … */
    public function __get(string $key): string
    {
        return (string) ($this->r[$key] ?? '');
    }

    /** "₹" / "SAR" — for form labels. */
    public function currencyLabel(): string
    {
        return trim($this->r['symbol']);
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone($this->r['timezone']));
    }

    /**
     * India: ₹1,00,000 / ₹1,499.50 (lakh grouping). Elsewhere: SAR 5 / SAR 1.50 / SAR 1,250.
     * Decimals only when the amount has a fraction.
     */
    public function money(mixed $amount, bool $symbol = true): string
    {
        if ($amount === null || $amount === '' || !is_numeric($amount)) {
            return '';
        }
        $amount = round((float) $amount, 2);
        $negative = $amount < 0;
        $amount = abs($amount);
        $whole = (string) (int) floor($amount);
        $fraction = (int) round(($amount - floor($amount)) * 100);
        if ($this->code === 'IN') { // last 3 digits, then groups of 2: 12,34,56,789
            $last3 = substr($whole, -3);
            $rest = substr($whole, 0, -3);
            $grouped = $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3 : $last3;
        } else {
            $grouped = number_format((float) $whole, 0, '.', ',');
        }
        return ($negative ? '-' : '') . ($symbol ? $this->r['symbol'] : '') . $grouped . ($fraction > 0 ? sprintf('.%02d', $fraction) : '');
    }

    /** mobile | landline | tollfree, or null when not a valid number of this country. */
    public function phoneKind(string $value): ?string
    {
        if ($this->code === 'IN') {
            return PhoneRules::indian($value);
        }
        $value = trim($value);
        if ($value === '' || !preg_match('/^\+?[0-9\s\-().]{6,20}$/', $value)) {
            return null;
        }
        $digits = $this->national(preg_replace('/\D+/', '', $value) ?? '');
        return match (true) {
            (bool) preg_match('/^5\d{8}$/', $digits)            => PhoneRules::MOBILE,   // 5X XXX XXXX
            (bool) preg_match('/^1[1-7]\d{7}$/', $digits)       => PhoneRules::LANDLINE, // 013 XXX XXXX
            (bool) preg_match('/^(800\d{7}|9200\d{5})$/', $digits) => PhoneRules::TOLL_FREE,
            default                                             => null,
        };
    }

    /** Digits for wa.me (country code first, no "+"). */
    public function whatsappNumber(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if ($this->code === 'IN') {
            if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
                $digits = substr($digits, 1);
            }
            return strlen($digits) === 10 ? '91' . $digits : $digits;
        }
        $national = $this->national($digits);
        return preg_match('/^5\d{8}$/', $national) ? $this->r['dial'] . $national : $digits;
    }

    /**
     * For tel: links — always dialable from anywhere: "+919876543210", "+966535886561", a landline with its
     * area code ("0671-2000003" → "+916712000003"). Toll-free numbers only work inside the country and a
     * number that cannot be read is not guessed at: both stay as their digits (with a leading + when typed).
     */
    public function telNumber(string $display): string
    {
        $display = trim($display);
        $digits = preg_replace('/\D+/', '', $display) ?? '';
        $plain = (str_starts_with($display, '+') ? '+' : '') . $digits;
        $kind = $this->phoneKind($display);
        if ($kind === null || $kind === PhoneRules::TOLL_FREE) {
            return $plain;
        }
        if ($this->code === 'IN') {
            $national = strlen($digits) === 12 && str_starts_with($digits, '91') ? substr($digits, 2) : ltrim($digits, '0');
            return strlen($national) === 10 ? '+91' . $national : $plain;
        }
        return '+' . $this->r['dial'] . $this->national($digits);
    }

    /** "+966-535886561" for structured data; the number as typed when it cannot be read. */
    public function internationalPhone(string $display): string
    {
        $digits = preg_replace('/\D+/', '', $display) ?? '';
        if ($this->code === 'IN') {
            return preg_match('/^(?:91|0)?([6-9]\d{9})$/', $digits, $m) ? '+91-' . $m[1] : trim($display);
        }
        $national = $this->national($digits);
        return $this->phoneKind($display) !== null && !str_starts_with($national, '800') && !str_starts_with($national, '9200')
            ? '+' . $this->r['dial'] . '-' . $national
            : trim($display);
    }

    public function postalValid(string $value): bool
    {
        return (bool) preg_match($this->r['postal_regex'], $value);
    }

    /** Pre-filled WhatsApp message of an item's order / enquiry button. */
    public function orderText(string $name, string $priceLabel): string
    {
        return str_replace(['{name}', '{price}'], [$name, $priceLabel !== '' ? " ({$priceLabel})" : ''], $this->r['order_text']);
    }

    public function enquireText(string $name): string
    {
        return str_replace('{name}', $name, $this->r['enquire_text']);
    }

    /** Number without the country code / trunk zero. */
    private function national(string $digits): string
    {
        $dial = $this->r['dial'];
        if (str_starts_with($digits, '00' . $dial)) {
            $digits = substr($digits, 2 + strlen($dial));
        } elseif (str_starts_with($digits, $dial) && strlen($digits) > 10) {
            $digits = substr($digits, strlen($dial));
        }
        return strlen($digits) === 10 && str_starts_with($digits, '0') && !str_starts_with($digits, '0800') ? substr($digits, 1) : $digits;
    }
}
