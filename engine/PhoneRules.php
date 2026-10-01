<?php
declare(strict_types=1);

namespace Engine;

/**
 * Indian phone numbers as people actually type them:
 *   98765 43210 · +91 98765-43210 · 098765 43210   (mobile)
 *   0671-2000000 · +91 671 2000000                  (landline with STD code)
 *   1800 123 4567 · 1860-500-1234                    (toll-free)
 */
final class PhoneRules
{
    public const MOBILE = 'mobile';
    public const LANDLINE = 'landline';
    public const TOLL_FREE = 'tollfree';

    /** mobile | landline | tollfree, or null when not a valid number in the current site's country. */
    public static function kind(string $value): ?string
    {
        return Region::current()->phoneKind($value);
    }

    /** mobile | landline | tollfree, or null when not a valid Indian number. */
    public static function indian(string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || !preg_match('/^\+?[0-9\s\-().]{6,20}$/', $value)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (preg_match('/^(1800|1860)\d{6,7}$/', $digits)) {
            return self::TOLL_FREE;
        }
        // Drop the country code / trunk prefix.
        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) !== 10) {
            return null;
        }
        // Written as STD code + number ("0671-2000000", "+91 671 2000000")? Then it is a landline,
        // even when the STD code starts with 6–9 (Odisha 06xx, Bihar 06xx …) like mobiles do.
        $groups = preg_split('/[\s\-().]+/', preg_replace('/^\+?91(?=[\s\-(])/', '', trim($value)) ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($groups) >= 2) {
            $first = strlen(ltrim($groups[0], '0'));
            if ($first >= 2 && $first <= 4) {
                return self::LANDLINE;
            }
        }
        if (preg_match('/^[6-9]/', $digits)) {
            return self::MOBILE;
        }
        // Landline: STD code (2–4 digits, not starting with 0) + subscriber number = 10 digits.
        return preg_match('/^[1-5]/', $digits) ? self::LANDLINE : null;
    }

    public static function isValid(string $value): bool
    {
        return self::kind($value) !== null;
    }
}
