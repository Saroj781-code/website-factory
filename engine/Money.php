<?php
declare(strict_types=1);

namespace Engine;

/** Price formatting in the site's currency (Region) and price parsing for imports. */
final class Money
{
    /** India: 100000 → "₹1,00,000"; 1499.5 → "₹1,499.50"; Saudi Arabia: "SAR 5", "SAR 1.50"; null/'' → '' */
    public static function inr(mixed $amount, bool $symbol = true): string
    {
        return Region::current()->money($amount, $symbol);
    }

    /** Same as inr(): the amount in the current site's currency ("₹1,499", "SAR 1.50"). */
    public static function format(mixed $amount, bool $symbol = true): string
    {
        return Region::current()->money($amount, $symbol);
    }

    /** Whole-number percentage saved, rounded down (never over-promise): 999 → 849 = 15 */
    public static function discountPercent(mixed $price, mixed $sale): int
    {
        if (!is_numeric($price) || !is_numeric($sale) || (float) $price <= 0 || (float) $sale >= (float) $price) {
            return 0;
        }
        return (int) floor(((float) $price - (float) $sale) / (float) $price * 100);
    }

    /** "₹1,499", "Rs. 1499.00", "1,00,000", "INR 250" → float; '' → null; garbage → false */
    public static function parse(string $value): float|false|null
    {
        $v = trim(str_ireplace(['₹', 'rs.', 'rs', 'inr', 'sar', 'sr', '﷼', '/-', ','], '', $value));
        $v = preg_replace('/\s+/u', '', $v) ?? '';
        if ($v === '') {
            return null;
        }
        return is_numeric($v) && (float) $v >= 0 ? round((float) $v, 2) : false;
    }
}
