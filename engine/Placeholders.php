<?php
declare(strict_types=1);

namespace Engine;

/**
 * Replaces {business}, {phone} ... in section content with Business info values.
 *
 * Plain str_replace over a fixed whitelist — content is never evaluated as a
 * template. Unknown {tokens} are left as they are.
 */
final class Placeholders
{
    public const KEYS = ['business', 'phone', 'whatsapp', 'email', 'address', 'city', 'tagline', 'year'];

    /** @var array<string,string> "{key}" => value */
    private array $map = [];

    /** @param array<string,string> $values key => value, keys outside KEYS are ignored */
    public function __construct(array $values)
    {
        foreach (self::KEYS as $key) {
            $this->map['{' . $key . '}'] = (string) ($values[$key] ?? '');
        }
    }

    /** For plain-text fields. Output is escaped later by Twig. */
    public function text(string $value): string
    {
        return str_contains($value, '{') ? strtr($value, $this->map) : $value;
    }

    /** For already-sanitized HTML. Inserted values are HTML-escaped. */
    public function html(string $html): string
    {
        if (!str_contains($html, '{')) {
            return $html;
        }
        $escaped = array_map(fn ($v) => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $this->map);
        return strtr($html, $escaped);
    }
}
