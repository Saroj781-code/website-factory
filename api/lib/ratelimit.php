<?php
declare(strict_types=1);
defined('WF_API') || exit;

/** Fixed-window counters in the rate_limits table. */
final class RateLimit
{
    /** [max hits, window in seconds] */
    public const RULES = [
        'view'     => [120, 600],   // per IP: opening the form
        'badtoken' => [15, 600],    // per IP: wrong / expired links
        'save'     => [240, 600],   // per IP: saving a step
        'upload'   => [80, 600],    // per IP: files
        'token-upload' => [60, 3600], // per link: files
        'sync'     => [600, 600],   // per IP: the admin's Sync (one request per file)
        'badsync'  => [10, 600],    // per IP: Sync requests with a wrong signature
    ];

    /** Count one hit. @return bool false when the limit is passed */
    public static function hit(string $rule, string $subject): bool
    {
        [$max, $window] = self::RULES[$rule];
        $bucket = substr($rule . ':' . $subject, 0, 80);
        ApiDb::run(
            'INSERT INTO rate_limits (bucket, hits, window_end) VALUES (?, 1, DATE_ADD(NOW(), INTERVAL ? SECOND))
             ON DUPLICATE KEY UPDATE
               hits = IF(window_end < NOW(), 1, hits + 1),
               window_end = IF(window_end < NOW(), DATE_ADD(NOW(), INTERVAL ? SECOND), window_end)',
            [$bucket, $window, $window]
        );
        if (random_int(1, 200) === 1) {
            ApiDb::run('DELETE FROM rate_limits WHERE window_end < DATE_SUB(NOW(), INTERVAL 1 DAY)');
        }
        return (int) (ApiDb::one('SELECT hits FROM rate_limits WHERE bucket = ?', [$bucket])['hits'] ?? 0) <= $max;
    }

    /** Has this subject already passed the limit? (no hit is counted) */
    public static function blocked(string $rule, string $subject): bool
    {
        $row = ApiDb::one('SELECT hits FROM rate_limits WHERE bucket = ? AND window_end >= NOW()', [substr($rule . ':' . $subject, 0, 80)]);
        return $row !== null && (int) $row['hits'] > self::RULES[$rule][0];
    }
}
