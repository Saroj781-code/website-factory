<?php
declare(strict_types=1);
defined('WF_API') || exit;

/**
 * The code in a demo link: ?r=<code>-<tag>. The code (10 characters) names the prospect's demo in the
 * admin panel; the tag is a short HMAC of it, so nobody can report views for codes that were never issued.
 * The admin makes the pair (includes/ProspectDemo.php holds the same lines).
 */
final class DemoCode
{
    public static function tag(string $code, string $secret): string
    {
        return substr(hash_hmac('sha256', 'demo|' . $code, $secret), 0, 6);
    }

    /** @return ?string the code when "<code>-<tag>" is genuine */
    public static function read(string $r, string $secret): ?string
    {
        if (!preg_match('/^([a-z0-9]{10})-([a-f0-9]{6})$/', $r, $m)) {
            return null;
        }
        return hash_equals(self::tag($m[1], $secret), $m[2]) ? $m[1] : null;
    }
}

/**
 * Onboarding link = "<payload>.<signature>", both base64url.
 *   payload   JSON: i token id (32 hex) · e expiry (unix time) · b business type · n business name
 *             · r region (IN / SA) · p parts of the form asked for
 *   signature HMAC-SHA256 of the payload text with the shared secret
 * The admin panel makes it (includes/Onboarding.php holds the same few lines); this app only checks it.
 * Nothing about a link is stored here until the client opens it.
 */
final class OnboardingToken
{
    public const PARTS = ['details', 'hours', 'social', 'logo', 'photos', 'menu', 'extra'];

    /** @return array{0: ?array, 1: string} [payload, problem] problem: '' | 'bad' | 'expired' */
    public static function read(string $token, string $secret): array
    {
        if (strlen($token) > 2000 || !preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})$/', $token, $m)) {
            return [null, 'bad'];
        }
        $body = self::decode($m[1]);
        $expected = self::encode(hash_hmac('sha256', $m[1], $secret, true));
        if ($body === '' || !hash_equals($expected, $m[2])) {
            return [null, 'bad'];
        }
        $p = json_decode($body, true);
        if (!is_array($p) || !preg_match('/^[a-f0-9]{32}$/', (string) ($p['i'] ?? '')) || !is_int($p['e'] ?? null)) {
            return [null, 'bad'];
        }
        if ($p['e'] < time()) {
            return [null, 'expired'];
        }
        return [[
            'id'     => (string) $p['i'],
            'expiry' => (int) $p['e'],
            'type'   => preg_replace('/[^a-z]/', '', strtolower((string) ($p['b'] ?? ''))) ?: 'agency',
            'name'   => mb_substr(trim((string) ($p['n'] ?? '')), 0, 120),
            'region' => ($p['r'] ?? 'IN') === 'SA' ? 'SA' : 'IN',
            'parts'  => array_values(array_intersect(self::PARTS, (array) ($p['p'] ?? self::PARTS))) ?: self::PARTS,
        ], ''];
    }

    /** For this app's own tests; the admin makes real links. */
    public static function make(array $payload, string $secret): string
    {
        $body = self::encode((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $body . '.' . self::encode(hash_hmac('sha256', $body, $secret, true));
    }

    /**
     * Proof that a POST comes from the form this app served for this link (changes every day,
     * yesterday's still works). The signed link itself must be sent with every POST as well.
     */
    public static function formKey(string $tokenId, string $secret, int $daysAgo = 0): string
    {
        return hash_hmac('sha256', 'form|' . $tokenId . '|' . gmdate('Y-m-d', time() - 86400 * $daysAgo), $secret);
    }

    public static function formKeyValid(string $given, string $tokenId, string $secret): bool
    {
        return hash_equals(self::formKey($tokenId, $secret), $given) || hash_equals(self::formKey($tokenId, $secret, 1), $given);
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
