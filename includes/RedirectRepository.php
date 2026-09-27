<?php
declare(strict_types=1);

/**
 * Old URLs that keep working (redirects table). Page / item rows are recorded automatically
 * when a slug changes and always point to the row's *current* address; manual rows point to a
 * path of the site or a full URL. The exporter writes a small meta-refresh page at each old path.
 */
final class RedirectRepository
{
    /** Remember an old path of a page / item (called when its slug changes). */
    public static function record(int $siteId, string $kind, int $refId, string $fromPath): void
    {
        $from = self::normalizePath($fromPath);
        if ($from === null || $from === '') {
            return;
        }
        DB::run(
            'INSERT INTO redirects (site_id, kind, ref_id, from_path, to_path) VALUES (?, ?, ?, ?, NULL)
             ON DUPLICATE KEY UPDATE kind = VALUES(kind), ref_id = VALUES(ref_id), to_path = NULL',
            [$siteId, $kind, $refId, $from]
        );
    }

    /** @return string|null error message */
    public static function addManual(int $siteId, string $from, string $to): ?string
    {
        $fromPath = self::normalizePath($from);
        if ($fromPath === null || $fromPath === '') {
            return 'Old address: a path inside the site like old-page/ or services.html (letters, numbers, - _ / .).';
        }
        $to = trim($to);
        if (Engine\UrlRules::isHttpUrl($to)) {
            $target = $to;
        } else {
            $target = self::normalizePath($to);
            if ($target === null) {
                return 'New address: a path of this site (contact/, or / for the home page) or a full https:// address.';
            }
            if ($target === $fromPath) {
                return 'The old and new address are the same.';
            }
        }
        DB::run(
            'INSERT INTO redirects (site_id, kind, ref_id, from_path, to_path) VALUES (?, \'manual\', NULL, ?, ?)
             ON DUPLICATE KEY UPDATE kind = \'manual\', ref_id = NULL, to_path = VALUES(to_path)',
            [$siteId, $fromPath, $target === '' ? '/' : $target]
        );
        return null;
    }

    public static function delete(int $siteId, int $id): void
    {
        DB::delete('redirects', ['id' => $id, 'site_id' => $siteId]);
    }

    public static function forSite(int $siteId): array
    {
        return DB::all('SELECT * FROM redirects WHERE site_id = ? ORDER BY created_at DESC, id DESC', [$siteId]);
    }

    /**
     * Redirects with their current target, for the exporter and the SEO tab.
     * 'to' is a site path ("about/", "" = home) or a full URL; null when the target is gone
     * (page deleted, item hidden, detail pages switched off).
     * @param array<string, string> $detail item type => URL folder (Renderer::detailTypes)
     * @return array<int, array{id: int, kind: string, from: string, to: ?string}>
     */
    public static function resolve(array $rows, array $pages, array $items, array $detail): array
    {
        $pageById = array_column($pages, null, 'id');
        $itemById = array_column($items, null, 'id');
        $out = [];
        foreach ($rows as $r) {
            $to = null;
            if ($r['kind'] === 'page' && ($p = $pageById[$r['ref_id']] ?? null) && ($p['status'] ?? 'published') === 'published') {
                $to = Engine\ExportUrls::pageDir($p);
            } elseif ($r['kind'] === 'item' && ($i = $itemById[$r['ref_id']] ?? null) && $i['status'] !== 'hidden' && isset($detail[$i['type']])) {
                $to = $detail[$i['type']] . '/' . $i['slug'] . '/';
            } elseif ($r['kind'] === 'manual') {
                $to = $r['to_path'] === '/' ? '' : (string) $r['to_path'];
            }
            $out[] = ['id' => (int) $r['id'], 'kind' => $r['kind'], 'from' => (string) $r['from_path'], 'to' => $to === $r['from_path'] ? null : $to];
        }
        // A target that is itself an old address: go straight to the final one (one hop for visitors).
        $byFrom = array_column($out, 'to', 'from');
        foreach ($out as &$r) {
            for ($hops = 0, $seen = [$r['from'] => true]; $r['to'] !== null && array_key_exists($r['to'], $byFrom) && $hops < 10; $hops++) {
                $next = $byFrom[$r['to']];
                if ($next === null || isset($seen[$r['to']])) {
                    break;
                }
                $seen[$r['to']] = true;
                $r['to'] = $next === $r['from'] ? null : $next; // a loop back to itself
            }
        }
        return $out;
    }

    /**
     * "/Old-Page" → "old-page/", "/services.html" → "services.html", "/" → "".
     * Null for anything that cannot be a static file path (queries, "..", .php …).
     */
    public static function normalizePath(string $path): ?string
    {
        $path = trim($path);
        if (preg_match('#^https?://[^/]+(/.*)?$#i', $path, $m)) {
            $path = $m[1] ?? '/'; // a full old URL was pasted
        }
        $path = strtolower(trim((string) preg_replace('/[?#].*$/', '', $path), '/'));
        if ($path === '') {
            return '';
        }
        if (strlen($path) > 200 || str_contains($path, '..') || !preg_match('#^[a-z0-9][a-z0-9._-]*(/[a-z0-9][a-z0-9._-]*)*$#', $path)) {
            return null;
        }
        if (preg_match('/\.[a-z0-9]{1,5}$/', $path)) {
            return preg_match('/\.html?$/', $path) ? $path : null; // only pages; never .php etc.
        }
        return $path . '/';
    }
}
