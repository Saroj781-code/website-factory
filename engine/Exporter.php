<?php
declare(strict_types=1);

namespace Engine;

use RuntimeException;

/**
 * Writes a site as static files. Rendering is Renderer's job only — this class decides
 * where each page goes and copies exactly the files the written HTML refers to.
 *
 *   index.html                    home
 *   about/index.html              other pages (clean URLs, no .htaccess needed)
 *   products/masala-box/index.html detail pages (item types switched on in Publish)
 *   404.html                      links from the absolute base path (served at any depth)
 *   uploads/…, assets/…           only the variants / fonts / files that are referenced
 *
 * Pure apart from the file system: the caller loads the site data.
 */
final class Exporter
{
    /** Only files under these folders may be copied into an export. */
    private const COPYABLE = ['uploads/', 'assets/', 'stock/'];

    public function __construct(private readonly string $appRoot, private readonly Renderer $renderer)
    {
    }

    /**
     * @param array{site: array, info: array, pages: array, sections: array<int, array>, media: array, items: array,
     *              categories: array, preset: ?array} $data  sections = page id => section rows
     * @return array{pages: array<int, array{path: string, title: string}>, files: string[], bytes: int, log: string[]}
     */
    public function build(array $data, string $outDir, string $basePath = '/'): array
    {
        $outDir = rtrim(str_replace('\\', '/', $outDir), '/');
        if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
            throw new RuntimeException("Cannot create {$outDir}.");
        }
        $log = [];
        $written = [];
        $pages = array_values(array_filter($data['pages'], fn ($p) => ($p['status'] ?? 'published') === 'published'));
        if (!$pages) {
            throw new RuntimeException('The site has no published pages.');
        }
        $home = null;
        foreach ($pages as $p) {
            if ($p['slug'] === 'home') {
                $home = $p;
            }
        }
        $homeSections = $home ? ($data['sections'][(int) $home['id']] ?? []) : [];
        $args = [$data['preset'], $data['media'], $data['items'], $data['categories']];

        // 1. Pages
        foreach ($pages as $page) {
            $dir = ExportUrls::pageDir($page);
            $html = $this->renderer->withUrls(ExportUrls::atDepth(substr_count($dir, '/')))
                ->render($data['site'], $data['info'], $pages, $page, $data['sections'][(int) $page['id']] ?? [], ...[...$args, $homeSections]);
            $written[] = $this->write($outDir, $dir . 'index.html', $html, (string) $page['title']);
        }
        $log[] = count($pages) . ' page(s) written';

        // 2. Detail pages of the item types switched on in Publish
        $detail = $this->renderer->detailTypes($data['site']);
        $count = 0;
        foreach ($data['items'] as $item) {
            $segment = $detail[$item['type']] ?? null;
            if ($segment === null || $item['status'] === 'hidden') {
                continue;
            }
            $html = $this->renderer->withUrls(ExportUrls::atDepth(2))
                ->renderItem($data['site'], $data['info'], $pages, $homeSections, $item, ...$args);
            $written[] = $this->write($outDir, "{$segment}/{$item['slug']}/index.html", $html, (string) $item['name']);
            $count++;
        }
        if ($detail) {
            $log[] = "{$count} detail page(s) written (" . implode(', ', array_keys($detail)) . ')';
        }

        // 3. 404 page — absolute links from the base path
        $html = $this->renderer->withUrls(ExportUrls::fromBase($basePath))
            ->renderNotFound($data['site'], $data['info'], $pages, $homeSections, ...$args);
        $written[] = $this->write($outDir, '404.html', $html, 'Page not found');

        // 4. Old addresses → small pages that forward to the new one (never over a real page)
        $siteUrl = Seo::siteUrl($data['site']);
        $moved = 0;
        foreach ($data['redirects'] ?? [] as $r) {
            if ($r['to'] === null) {
                continue;
            }
            $file = str_ends_with($r['from'], '/') ? $r['from'] . 'index.html' : $r['from'];
            if (is_file("{$outDir}/{$file}")) {
                continue;
            }
            $depth = substr_count($file, '/');
            $external = (bool) preg_match('#^https?://#i', $r['to']);
            $href = $external ? $r['to'] : (str_repeat('../', $depth) . $r['to'] ?: './');
            $canonical = $external ? $r['to'] : ($siteUrl !== '' ? $siteUrl . $r['to'] : '');
            $written[] = $this->write($outDir, $file, self::redirectPage($href, $canonical, (string) $data['site']['name']), 'Moved: /' . $r['from']);
            $moved++;
        }
        if ($moved) {
            $log[] = "{$moved} redirect page(s) for old addresses";
        }

        // 5. Copy every local file the HTML refers to (and fonts referenced from inline CSS)
        $files = [];
        $bytes = 0;
        foreach ($written as $w) {
            foreach (self::references((string) file_get_contents("{$outDir}/{$w['path']}"), $siteUrl) as $ref) {
                $path = self::resolve($w['path'], $ref, $basePath);
                if ($path === null || isset($files[$path])) {
                    continue;
                }
                $src = "{$this->appRoot}/{$path}";
                if (!self::copyable($path) || !is_file($src)) {
                    continue; // reported by ExportChecker as a broken link
                }
                @mkdir(dirname("{$outDir}/{$path}"), 0775, true);
                copy($src, "{$outDir}/{$path}");
                $files[$path] = true;
                $bytes += (int) filesize($src);
            }
        }
        $log[] = count($files) . ' file(s) copied (' . number_format($bytes / 1048576, 1) . ' MB)';

        // 6. sitemap.xml + robots.txt
        $demo = ($data['site']['status'] ?? '') === 'demo';
        $listed = $this->sitemap($outDir, $written, $demo ? '' : $siteUrl, $basePath, $demo);
        $log[] = match (true) {
            $demo           => 'robots.txt blocks search engines (demo site, no sitemap)',
            $siteUrl !== '' => "sitemap.xml with {$listed} address(es), robots.txt",
            default         => 'robots.txt (no sitemap: set the domain in Publish settings)',
        };

        foreach ($written as $w) {
            $bytes += (int) filesize("{$outDir}/{$w['path']}");
        }
        return ['pages' => $written, 'files' => array_keys($files), 'bytes' => $bytes, 'log' => $log];
    }

    /** Pages that are not noindex / redirects, as absolute URLs. @return int number of URLs */
    private function sitemap(string $outDir, array $written, string $siteUrl, string $basePath, bool $demo = false): int
    {
        $urls = [];
        foreach ($written as $w) {
            if ($w['path'] === '404.html') {
                continue;
            }
            $head = (string) file_get_contents("{$outDir}/{$w['path']}", false, null, 0, 20000);
            if (preg_match('/<meta\s+name="robots"\s+content="[^"]*noindex|http-equiv="refresh"/i', $head)) {
                continue;
            }
            $urls[] = $siteUrl . (string) preg_replace('#(^|/)index\.html$#', '$1', $w['path']);
        }
        $robots = $demo ? "# Demo website — not for search engines.\nUser-agent: *\nDisallow: /\n" : "User-agent: *\nAllow: /\n";
        if ($siteUrl !== '') {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
            foreach ($urls as $u) {
                $xml .= '  <url><loc>' . htmlspecialchars($u, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc></url>\n";
            }
            file_put_contents("{$outDir}/sitemap.xml", $xml . "</urlset>\n");
            $robots .= "\nSitemap: {$siteUrl}sitemap.xml\n";
        }
        if (trim($basePath, '/') !== '') {
            $robots = "# Search engines read robots.txt only at the domain root (/robots.txt).\n# This site is in " . $basePath . " — copy these lines into the root robots.txt if you need them.\n" . $robots;
        }
        file_put_contents("{$outDir}/robots.txt", $robots);
        return $siteUrl !== '' ? count($urls) : 0;
    }

    /** Forwarding page for an old address (meta refresh + canonical; not indexed). */
    private static function redirectPage(string $href, string $canonical, string $siteName): string
    {
        $h = fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<title>Moved | {$h($siteName)}</title>\n"
            . "<meta name=\"robots\" content=\"noindex, follow\">\n"
            . ($canonical !== '' ? "<link rel=\"canonical\" href=\"{$h($canonical)}\">\n" : '')
            . "<meta http-equiv=\"refresh\" content=\"0; url={$h($href)}\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n</head>\n"
            . "<body style=\"font-family:system-ui,sans-serif;padding:2rem\">\n<p>This page has moved. <a href=\"{$h($href)}\">Continue to the new page</a>.</p>\n</body>\n</html>\n";
    }

    /**
     * Local URLs in a page: src, href, srcset, poster, CSS url() — and, with $siteUrl, absolute
     * links to the site itself (canonical, share image, structured data) as "/base/…" paths.
     * @return string[]
     */
    public static function references(string $html, string $siteUrl = ''): array
    {
        $refs = [];
        if ($siteUrl !== '') {
            $origin = (string) preg_replace('#^(https?://[^/]+).*$#i', '$1', $siteUrl);
            preg_match_all('#' . preg_quote($siteUrl, '#') . '[^"\'\s<>)\\\\]*#', $html, $m);
            foreach ($m[0] as $abs) {
                $refs[] = substr(html_entity_decode($abs, ENT_QUOTES | ENT_HTML5), strlen($origin)); // → "/base/…"
            }
        }
        preg_match_all('/\s(?:src|href|poster)="([^"]+)"/i', $html, $m);
        $refs = array_merge($refs, $m[1]);
        preg_match_all('/\ssrcset="([^"]+)"/i', $html, $m);
        foreach ($m[1] as $set) {
            foreach (explode(',', $set) as $candidate) {
                $refs[] = trim(preg_split('/\s+/', trim($candidate))[0] ?? '');
            }
        }
        preg_match_all('/url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)/i', $html, $m);
        $refs = array_merge($refs, $m[1]);
        return array_values(array_unique(array_filter(array_map(fn ($r) => html_entity_decode($r, ENT_QUOTES | ENT_HTML5), $refs), fn ($r) => self::isLocal($r))));
    }

    public static function isLocal(string $ref): bool
    {
        return $ref !== '' && !preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\#)#i', $ref);
    }

    /**
     * A reference inside $fromFile (export-relative, e.g. "about/index.html") → export-relative path
     * ("assets/x.css", "about/index.html"), or null when it leaves the export.
     */
    public static function resolve(string $fromFile, string $ref, string $basePath = '/'): ?string
    {
        $ref = (string) preg_replace('/[?#].*$/', '', $ref);
        $base = '/' . trim($basePath, '/');
        if (str_starts_with($ref, '/')) { // absolute: must be inside the base path (404.html)
            $prefix = rtrim($base, '/') . '/';
            if (!str_starts_with($ref, $prefix) && $ref !== rtrim($base, '/')) {
                return null;
            }
            $path = substr($ref, strlen($prefix));
        } else {
            $dir = dirname($fromFile);
            $path = ($dir === '.' ? '' : $dir . '/') . $ref;
        }
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if (!$parts) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = rawurldecode($seg);
        }
        $out = implode('/', $parts);
        return $out === '' || str_ends_with($ref, '/') || str_ends_with($path, '/') ? ($out === '' ? 'index.html' : $out . '/index.html') : $out;
    }

    private static function copyable(string $path): bool
    {
        foreach (self::COPYABLE as $dir) {
            if (str_starts_with($path, $dir)) {
                return !preg_match('/\.(php\d?|phtml|phar|htaccess|ini|env|sql)$/i', $path);
            }
        }
        return false;
    }

    /** @return array{path: string, title: string} */
    private function write(string $outDir, string $path, string $html, string $title): array
    {
        @mkdir(dirname("{$outDir}/{$path}"), 0775, true);
        file_put_contents("{$outDir}/{$path}", $html);
        return ['path' => $path, 'title' => $title];
    }
}
