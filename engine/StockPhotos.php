<?php
declare(strict_types=1);

namespace Engine;

/**
 * Sample photos from stock/{business-type}/ (see stock/CREDITS.md). When one is added to a site's
 * Media library its row keeps the sha1 of the original file (media.hash), so library images that
 * are stock photos can be recognised: the demo note and the publish checklist use this.
 */
final class StockPhotos
{
    /** @var array<string, string>|null sha1 => stock file */
    private static ?array $hashes = null;

    /** @return array<string, string> sha1 => path relative to the app root */
    public static function hashes(string $root): array
    {
        if (self::$hashes === null) {
            self::$hashes = [];
            foreach (glob($root . '/stock/*/*.{jpg,jpeg,png,webp}', GLOB_BRACE) ?: [] as $file) {
                self::$hashes[(string) sha1_file($file)] = substr(str_replace('\\', '/', $file), strlen($root) + 1);
            }
        }
        return self::$hashes;
    }

    /**
     * Path stems ("uploads/site-6/2026/09/1321393ba12e973f") of library images that are stock
     * photos — every variant of such an image starts with its stem.
     * @param array<int, array> $media media rows (MediaRepository::map)
     * @return string[]
     */
    public static function stems(array $media, string $root): array
    {
        $hashes = self::hashes($root);
        $out = [];
        foreach ($media as $m) {
            if (!empty($m['hash']) && isset($hashes[$m['hash']])) {
                $out[] = (string) preg_replace('/\.[a-z0-9]+$/i', '', (string) $m['path']);
            }
        }
        return $out;
    }

    /** Does this HTML (or list of files) show any of these stock images? */
    public static function used(array $stems, string $haystack): int
    {
        $n = 0;
        foreach ($stems as $stem) {
            $n += str_contains($haystack, $stem) ? 1 : 0;
        }
        return $n;
    }
}
