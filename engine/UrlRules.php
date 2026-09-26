<?php
declare(strict_types=1);

namespace Engine;

/**
 * Validation for URLs and paths that end up in href/src attributes.
 * Anything that could run script (javascript:, data:, vbscript:) is rejected.
 */
final class UrlRules
{
    private const IMAGE_EXT = 'jpe?g|png|webp|gif|svg|avif';

    /** Image: media library reference (media:123), https URL, or a local path under uploads/, stock/ or assets/. */
    public static function isImage(string $value): bool
    {
        if (self::isMediaRef($value) || self::isHttpUrl($value)) {
            return true;
        }
        return !str_contains($value, '..')
            && (bool) preg_match('#^(uploads|stock|assets)/[A-Za-z0-9/_\-. ]+\.(' . self::IMAGE_EXT . ')$#i', $value);
    }

    /** Link target: http(s) URL, site-relative path, #anchor, mailto: or tel:. */
    public static function isLink(string $value): bool
    {
        return self::isHttpUrl($value)
            || (bool) preg_match('#^/(?!/)[^\s<>"]*$#', $value)
            || (bool) preg_match('/^#[A-Za-z][A-Za-z0-9_-]*$/', $value)
            || (bool) preg_match('/^mailto:[^\s<>"@]+@[^\s<>"@]+$/', $value)
            || (bool) preg_match('/^tel:\+?[0-9\-\s()]{5,20}$/', $value);
    }

    public static function isMediaRef(string $value): bool
    {
        return (bool) preg_match('/^media:[1-9]\d{0,9}$/', $value);
    }

    public static function mediaId(string $value): ?int
    {
        return self::isMediaRef($value) ? (int) substr($value, 6) : null;
    }

    public static function isHttpUrl(string $value): bool
    {
        return (bool) preg_match('#^https?://#i', $value)
            && filter_var($value, FILTER_VALIDATE_URL) !== false
            && !preg_match('/[\s<>"]/', $value);
    }

    /**
     * Google Maps embed URL. Accepts the URL itself or the full <iframe> code
     * copied from Google Maps ("Share → Embed a map"). Returns '' if invalid.
     */
    public static function mapEmbed(string $value): string
    {
        $value = trim($value);
        if (stripos($value, '<iframe') !== false && preg_match('/\bsrc\s*=\s*["\']([^"\']+)["\']/i', $value, $m)) {
            $value = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (!self::isHttpUrl($value) || !str_starts_with(strtolower($value), 'https://')) {
            return '';
        }
        $host = strtolower((string) parse_url($value, PHP_URL_HOST));
        $path = (string) parse_url($value, PHP_URL_PATH);
        $googleHosts = ['www.google.com', 'google.com', 'maps.google.com'];
        return in_array($host, $googleHosts, true) && str_starts_with($path, '/maps') ? $value : '';
    }

    /**
     * YouTube (watch, youtu.be, shorts, embed) or Vimeo link → privacy-friendly embed URL
     * (autoplays after the visitor's click) and a thumbnail. Null if not recognised.
     * @return array{provider: string, id: string, embed: string, thumb: string}|null
     */
    public static function video(string $value): ?array
    {
        $value = trim($value);
        if (preg_match('#^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|embed/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})#', $value, $m)) {
            return ['provider' => 'youtube', 'id' => $m[1],
                    'embed' => "https://www.youtube-nocookie.com/embed/{$m[1]}?autoplay=1&rel=0",
                    'thumb' => "https://i.ytimg.com/vi/{$m[1]}/hqdefault.jpg"];
        }
        if (preg_match('#^https?://(?:www\.|player\.)?vimeo\.com/(?:video/)?(\d{6,12})#', $value, $m)) {
            return ['provider' => 'vimeo', 'id' => $m[1], 'embed' => "https://player.vimeo.com/video/{$m[1]}?autoplay=1&dnt=1", 'thumb' => ''];
        }
        return null;
    }

    /** Digits (and a leading +) only, for tel: links. */
    public static function phoneDigits(string $value): string
    {
        $value = trim($value);
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        return (str_starts_with($value, '+') ? '+' : '') . $digits;
    }

    /** International number for wa.me — 10-digit Indian mobiles get 91 prepended. */
    public static function whatsappNumber(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        return strlen($digits) === 10 ? '91' . $digits : $digits;
    }
}
