<?php
declare(strict_types=1);

/**
 * Client onboarding links (Phase 7B). The form itself is the separate api/ app on the hosting;
 * the admin only makes signed links for it and, later, pulls what the client sent ("Sync").
 *
 * config.php:  ONBOARDING_URL     where the api app lives, e.g. https://api.example.com (no trailing slash)
 *              ONBOARDING_SECRET  the same long random text as 'secret' in api/config.php
 */
final class Onboarding
{
    /** Parts of the form (api/lib/token.php has the same list). */
    public const PARTS = [
        'details' => 'Business details (name, phones, e-mail, address)',
        'hours'   => 'Opening hours',
        'social'  => 'Social media and links',
        'logo'    => 'Logo',
        'photos'  => 'Photos (max 20)',
        'menu'    => 'Menu / price list file (with our Excel sheet)',
        'extra'   => 'About the business (questions for its business type)',
    ];

    public const STATUSES = ['sent' => 'Sent', 'submitted' => 'Filled in', 'synced' => 'Synced', 'applied' => 'Applied', 'cancelled' => 'Cancelled'];
    public const DEFAULT_DAYS = 14;
    public const MAX_DAYS = 60;

    /** '' when links can be made, otherwise what is missing in config.php. */
    public static function problem(): string
    {
        if (!defined('ONBOARDING_URL') || !preg_match('#^https?://[^\s/]+#i', (string) ONBOARDING_URL)) {
            return 'ONBOARDING_URL is not set in config.php (the address of the api app, e.g. https://api.example.com).';
        }
        if (!defined('ONBOARDING_SECRET') || strlen((string) ONBOARDING_SECRET) < 32) {
            return 'ONBOARDING_SECRET is not set in config.php (at least 32 characters, the same as in api/config.php).';
        }
        return '';
    }

    public static function tableReady(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { // a plain SELECT, not SHOW COLUMNS / information_schema
                DB::all('SELECT id FROM onboarding_links LIMIT 0');
                $ready = true;
            } catch (PDOException $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /**
     * A new link for a site.
     * @param string[] $parts keys of PARTS
     * @return array the onboarding_links row, with 'url'
     */
    public static function create(array $site, array $parts, int $days): array
    {
        $parts = array_values(array_intersect(array_keys(self::PARTS), $parts)) ?: array_keys(self::PARTS);
        $days = max(1, min(self::MAX_DAYS, $days));
        $expires = time() + $days * 86400;
        $tokenId = bin2hex(random_bytes(16));
        $id = DB::insert('onboarding_links', [
            'site_id' => (int) $site['id'], 'token_id' => $tokenId, 'fields_json' => json_encode($parts),
            'expires_at' => date('Y-m-d H:i:s', $expires), 'status' => 'sent',
        ]);
        return self::withUrl(DB::one('SELECT * FROM onboarding_links WHERE id = ?', [$id]), $site);
    }

    /** Links of a site, newest first, each with its 'url' (the token is signed again from the row). */
    public static function forSite(array $site): array
    {
        return array_map(
            fn ($row) => self::withUrl($row, $site),
            DB::all('SELECT * FROM onboarding_links WHERE site_id = ? ORDER BY id DESC', [(int) $site['id']])
        );
    }

    public static function find(int $siteId, int $id): ?array
    {
        return DB::one('SELECT * FROM onboarding_links WHERE id = ? AND site_id = ?', [$id, $siteId]);
    }

    /** A link is taken back: the client can still open it until it expires, but what is sent through it is never synced. */
    public static function cancel(int $id): void
    {
        DB::update('onboarding_links', ['status' => 'cancelled'], ['id' => $id]);
    }

    public static function isOpen(array $row): bool
    {
        return $row['status'] === 'sent' && strtotime((string) $row['expires_at']) > time();
    }

    private static function withUrl(array $row, array $site): array
    {
        $row['parts'] = json_decode((string) ($row['fields_json'] ?? ''), true) ?: array_keys(self::PARTS);
        $row['url'] = self::problem() === '' ? rtrim((string) ONBOARDING_URL, '/') . '/onboarding/?t=' . self::token([
            'i' => (string) $row['token_id'],
            'e' => (int) strtotime((string) $row['expires_at']),
            'b' => (string) $site['business_type'],
            'n' => mb_substr((string) $site['name'], 0, 120),
            'r' => Engine\Region::of($site)->code,
            'p' => $row['parts'],
        ]) : '';
        return $row;
    }

    /** "<payload>.<HMAC-SHA256>", both base64url — read by api/lib/token.php. */
    private static function token(array $payload): string
    {
        $encode = fn (string $bytes) => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $body = $encode((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $body . '.' . $encode(hash_hmac('sha256', $body, (string) ONBOARDING_SECRET, true));
    }
}
