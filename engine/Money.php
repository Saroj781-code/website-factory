<?php
declare(strict_types=1);

namespace Engine;

/** Rupee formatting in the Indian system (1,00,000) and price parsing for imports. */
final class Money
{
    /** 100000 → "₹1,00,000"; 1499.5 → "₹1,499.50"; null/'' → '' */
    public static function inr(mixed $amount, bool $symbol = true): string
    {
        if ($amount === null || $amount === '' || !is_numeric($amount)) {
            return '';
        }
        $amount = round((float) $amount, 2);
        $negative = $amount < 0;
        $amount = abs($amount);
        $whole = (string) (int) floor($amount);
        $paise = (int) round(($amount - floor($amount)) * 100);

        // Last 3 digits, then groups of 2: 12,34,56,789
        $last3 = substr($whole, -3);
        $rest = substr($whole, 0, -3);
        $grouped = $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3 : $last3;
        $text = $grouped . ($paise > 0 ? sprintf('.%02d', $paise) : '');
        return ($negative ? '-' : '') . ($symbol ? '₹' : '') . $text;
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
        $v = trim(str_ireplace(['₹', 'rs.', 'rs', 'inr', '/-', ','], '', $value));
        $v = preg_replace('/\s+/u', '', $v) ?? '';
        if ($v === '') {
            return null;
        }
        return is_numeric($v) && (float) $v >= 0 ? round((float) $v, 2) : false;
    }
}
