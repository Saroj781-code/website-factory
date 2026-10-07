<?php
declare(strict_types=1);

final class MediaRepository
{
    public const FOLDER_PATTERN = '/^[\p{L}\p{N} _-]{1,60}$/u';

    public static function find(int $id): ?array
    {
        $row = DB::one('SELECT * FROM media WHERE id = ?', [$id]);
        return $row ? self::decode($row) : null;
    }

    /** A media row of this site, or null. */
    public static function findForSite(int $siteId, int $id): ?array
    {
        $row = self::find($id);
        return $row && (int) $row['site_id'] === $siteId ? $row : null;
    }

    public static function findByHash(int $siteId, string $hash): ?array
    {
        $row = DB::one('SELECT * FROM media WHERE site_id = ? AND hash = ? ORDER BY id LIMIT 1', [$siteId, $hash]);
        return $row ? self::decode($row) : null;
    }

    /** The same image in the library of any other site (its files still there) — to copy instead of processing it again. */
    public static function findAnyByHash(string $hash, int $exceptSiteId): ?array
    {
        foreach (DB::all('SELECT * FROM media WHERE hash = ? AND site_id <> ? ORDER BY id DESC LIMIT 5', [$hash, $exceptSiteId]) as $row) {
            $m = self::decode($row);
            if (is_file(APP_ROOT . '/' . $m['path']) && !array_filter($m['variants'], fn ($v) => !is_file(APP_ROOT . '/' . $v['path']))) {
                return $m;
            }
        }
        return null;
    }

    /** @param array{folder?:string, q?:string} $filters */
    public static function forSite(int $siteId, array $filters = []): array
    {
        $where = ['site_id = ?'];
        $params = [$siteId];
        if (($filters['folder'] ?? '') !== '') {
            $where[] = 'folder = ?';
            $params[] = $filters['folder'];
        }
        if (($filters['q'] ?? '') !== '') {
            $like = '%' . like_escape($filters['q']) . '%';
            $where[] = '(filename LIKE ? OR alt LIKE ?)';
            array_push($params, $like, $like);
        }
        return array_map([self::class, 'decode'], DB::all('SELECT * FROM media WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC, id DESC', $params));
    }

    /** id => row, for Renderer (media:ID images). */
    public static function map(int $siteId): array
    {
        $out = [];
        foreach (DB::all('SELECT * FROM media WHERE site_id = ?', [$siteId]) as $row) {
            $out[(int) $row['id']] = self::decode($row);
        }
        return $out;
    }

    /** @return string[] */
    public static function folders(int $siteId): array
    {
        return array_column(DB::all("SELECT DISTINCT folder FROM media WHERE site_id = ? AND folder IS NOT NULL AND folder <> '' ORDER BY folder", [$siteId]), 'folder');
    }

    public static function create(int $siteId, array $file, string $originalName, string $folder = ''): int
    {
        return DB::insert('media', [
            'site_id'       => $siteId,
            'kind'          => $file['kind'],
            'filename'      => mb_substr(basename($originalName), 0, 255),
            'path'          => $file['path'],
            'mime'          => $file['mime'],
            'size'          => $file['size'],
            'width'         => $file['width'],
            'height'        => $file['height'],
            'variants_json' => json_encode($file['variants'], JSON_UNESCAPED_SLASHES),
            'hash'          => $file['hash'] !== '' ? $file['hash'] : null,
            'folder'        => $folder !== '' ? $folder : null,
        ]);
    }

    /** After crop / replace: new file facts, same id (so media:ID references keep working). */
    public static function updateFile(int $id, array $file, ?string $originalName = null): void
    {
        $data = [
            'kind'          => $file['kind'],
            'path'          => $file['path'],
            'mime'          => $file['mime'],
            'size'          => $file['size'],
            'width'         => $file['width'],
            'height'        => $file['height'],
            'variants_json' => json_encode($file['variants'], JSON_UNESCAPED_SLASHES),
            'hash'          => $file['hash'] !== '' ? $file['hash'] : null,
        ];
        if ($originalName !== null) {
            $data['filename'] = mb_substr(basename($originalName), 0, 255);
        }
        DB::update('media', $data, ['id' => $id]);
    }

    /**
     * Put a media row into another site's library: the target's image with the same hash when it
     * has one, otherwise a file copy (original + variants, already processed). @return int target media id
     */
    public static function copyToSite(array $m, int $targetSiteId): int
    {
        if (!empty($m['hash']) && ($existing = self::findByHash($targetSiteId, $m['hash']))) {
            return (int) $existing['id'];
        }
        $ext = pathinfo($m['path'], PATHINFO_EXTENSION);
        $base = sprintf('uploads/site-%d/%s/%s', $targetSiteId, date('Y/m'), bin2hex(random_bytes(8)));
        $dir = APP_ROOT . '/' . dirname($base);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create the upload folder.');
        }
        $copy = function (string $from, string $to): void {
            if (!str_starts_with($from, 'uploads/site-') || str_contains($from, '..') || !is_file(APP_ROOT . '/' . $from)) {
                throw new RuntimeException('Source image file is missing.');
            }
            copy(APP_ROOT . '/' . $from, APP_ROOT . '/' . $to);
        };
        $copy($m['path'], "{$base}.{$ext}");
        $variants = [];
        foreach ($m['variants'] as $v) {
            $vPath = "{$base}-{$v['w']}.webp";
            $copy($v['path'], $vPath);
            $variants[] = array_merge($v, ['path' => $vPath]);
        }
        $id = self::create($targetSiteId, [
            'kind' => $m['kind'], 'path' => "{$base}.{$ext}", 'mime' => $m['mime'], 'size' => $m['size'],
            'width' => $m['width'], 'height' => $m['height'], 'variants' => $variants, 'hash' => (string) ($m['hash'] ?? ''),
        ], $m['filename'], (string) ($m['folder'] ?? ''));
        if (!empty($m['alt'])) {
            self::updateMeta($id, $m['alt'], (string) ($m['folder'] ?? ''));
        }
        return $id;
    }

    public static function updateVariants(int $id, array $variants): void
    {
        DB::update('media', ['variants_json' => json_encode(array_values($variants), JSON_UNESCAPED_SLASHES)], ['id' => $id]);
    }

    public static function updateMeta(int $id, string $alt, string $folder): void
    {
        DB::update('media', ['alt' => $alt !== '' ? $alt : null, 'folder' => $folder !== '' ? $folder : null], ['id' => $id]);
    }

    public static function delete(int $id): void
    {
        DB::delete('media', ['id' => $id]);
    }

    /** Small preview URL for admin (400px WebP when there is one). */
    public static function thumbUrl(array $m): string
    {
        $path = $m['variants'][0]['path'] ?? $m['path'];
        return url($path) . '?v=' . (strtotime((string) ($m['updated_at'] ?? '')) ?: 1);
    }

    /** "media:ID" => thumbnail URL, for SchemaForm image/gallery fields. */
    public static function thumbMap(int $siteId): array
    {
        $out = [];
        foreach (self::map($siteId) as $id => $m) {
            $out["media:{$id}"] = self::thumbUrl($m);
        }
        return $out;
    }

    /** JSON shape used by the library and picker. */
    public static function toJson(array $m): array
    {
        return [
            'id'       => (int) $m['id'],
            'ref'      => 'media:' . $m['id'],
            'kind'     => $m['kind'] ?? 'image',
            'name'     => $m['filename'],
            'alt'      => (string) ($m['alt'] ?? ''),
            'folder'   => (string) ($m['folder'] ?? ''),
            'width'    => $m['width'] !== null ? (int) $m['width'] : null,
            'height'   => $m['height'] !== null ? (int) $m['height'] : null,
            'size'     => (int) $m['size'],
            'thumb'    => self::thumbUrl($m),
            'url'      => url($m['path']) . '?v=' . (strtotime((string) ($m['updated_at'] ?? '')) ?: 1),
            'variants' => array_map(fn ($v) => ['w' => (int) $v['w'], 'size' => (int) ($v['size'] ?? 0)], $m['variants']),
            'created'  => format_date($m['created_at'], 'd M Y'),
        ];
    }

    private static function decode(array $row): array
    {
        $variants = json_decode((string) ($row['variants_json'] ?? ''), true);
        $row['variants'] = is_array($variants) ? $variants : [];
        return $row;
    }
}
