<?php
declare(strict_types=1);

namespace Engine;

use DOMDocument;
use DOMXPath;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Checks a finished export folder.
 * Errors: broken internal links / images, leftover "media:" or {placeholder} text, missing <title>,
 *         forbidden files (.php, .htaccess …), javascript: links, duplicate ids.
 * Warnings: page without exactly one <h1>, image without alt, heavy page, HTML parser complaints.
 */
final class ExportChecker
{
    private const MAX_PAGE_BYTES = 500 * 1024;
    private const FORBIDDEN = '/(\.(php\d?|phtml|phar|ini|env|sql|log|bak)$|(^|\/)\.htaccess$|(^|\/)\.git|(^|\/)admin\/|(^|\/)config)/i';
    private const PLACEHOLDERS = '/\{(business|phone|whatsapp|email|address|city|tagline|year)\}/';

    /** @return array{errors: array<int, array{file: string, message: string}>, warnings: array<int, array{file: string, message: string}>, stats: array} */
    public static function check(string $dir, string $basePath = '/', string $siteUrl = ''): array
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $errors = [];
        $warnings = [];
        $files = [];
        $bytes = 0;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($dir) + 1);
            $files[$rel] = true;
            $bytes += $f->getSize();
            if (preg_match(self::FORBIDDEN, $rel)) {
                $errors[] = ['file' => $rel, 'message' => 'This file must not be in a public export.'];
            }
        }

        $pages = array_values(array_filter(array_keys($files), fn ($f) => str_ends_with($f, '.html')));
        foreach ($pages as $page) {
            $html = (string) file_get_contents("{$dir}/{$page}");
            if (strlen($html) > self::MAX_PAGE_BYTES) {
                $warnings[] = ['file' => $page, 'message' => 'Page is ' . round(strlen($html) / 1024) . ' KB (over 500 KB).'];
            }
            // Leftovers that must never reach visitors.
            $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#s', '', $html) ?? $html;
            if (preg_match('/\bmedia:\d+/', $html)) {
                $errors[] = ['file' => $page, 'message' => 'Unresolved image reference "media:…" left in the page.'];
            }
            if (preg_match(self::PLACEHOLDERS, strip_tags($text), $m)) {
                $errors[] = ['file' => $page, 'message' => "Placeholder {$m[0]} was not filled in (empty in Business info?)."];
            }
            if (stripos($html, 'data-wf-preview') !== false || stripos($html, '/admin/') !== false) {
                $errors[] = ['file' => $page, 'message' => 'Admin / preview link found in the page.'];
            }

            // Every local link and file must exist.
            foreach (Exporter::references($html, $siteUrl) as $ref) {
                $target = Exporter::resolve($page, $ref, $basePath);
                if ($target === null) {
                    $errors[] = ['file' => $page, 'message' => "Link leaves the site folder: {$ref}"];
                } elseif (!isset($files[$target])) {
                    $errors[] = ['file' => $page, 'message' => "Broken link or missing file: {$ref}"];
                }
            }
            if (preg_match('/\shref="\s*javascript:/i', $html)) {
                $errors[] = ['file' => $page, 'message' => 'javascript: link found.'];
            }

            // Structure
            libxml_use_internal_errors(true);
            $doc = new DOMDocument();
            // Script bodies are left out: libxml's (HTML4) parser misreads "</span>" inside JS strings.
            $doc->loadHTML('<?xml encoding="UTF-8">' . preg_replace('#(<script\b[^>]*>).*?(</script>)#s', '$1$2', $html), LIBXML_NONET | LIBXML_COMPACT);
            $parseProblems = array_filter(libxml_get_errors(), fn ($e) => !str_contains($e->message, 'invalid in Entity') && !str_contains($e->message, 'Tag '));
            libxml_clear_errors();
            if ($parseProblems) {
                $first = reset($parseProblems);
                $warnings[] = ['file' => $page, 'message' => 'HTML parser: ' . trim($first->message) . ' (line ' . $first->line . ')' . (count($parseProblems) > 1 ? ' +' . (count($parseProblems) - 1) . ' more' : '')];
            }
            $xp = new DOMXPath($doc);
            if (trim((string) $xp->evaluate('string(//head/title)')) === '') {
                $errors[] = ['file' => $page, 'message' => 'Missing <title>.'];
            }
            $h1 = $xp->query('//h1')->length;
            $isRedirect = $xp->query('//meta[@http-equiv="refresh"]')->length > 0;
            if ($h1 !== 1 && !$isRedirect) {
                $warnings[] = ['file' => $page, 'message' => "Page has {$h1} <h1> headings (should be exactly 1)."];
            }
            $ids = [];
            foreach ($xp->query('//*[@id]') as $el) {
                $id = $el->getAttribute('id');
                if (isset($ids[$id]) && !$xp->query('ancestor::svg', $el)->length) {
                    $errors[] = ['file' => $page, 'message' => "Duplicate id=\"{$id}\"."];
                }
                $ids[$id] = true;
            }
            $noAlt = $xp->query('//img[not(@alt)]')->length;
            if ($noAlt) {
                $warnings[] = ['file' => $page, 'message' => "{$noAlt} image(s) without alt text."];
            }
        }

        // Every sitemap address must be a page of the export.
        if (isset($files['sitemap.xml'])) {
            preg_match_all('#<loc>([^<]+)</loc>#', (string) file_get_contents("{$dir}/sitemap.xml"), $m);
            foreach ($m[1] as $loc) {
                $loc = html_entity_decode($loc, ENT_XML1 | ENT_QUOTES);
                $path = $siteUrl !== '' && str_starts_with($loc, $siteUrl) ? substr($loc, strlen($siteUrl)) : null;
                $target = $path === null ? null : Exporter::resolve('index.html', $path === '' ? './' : $path, $basePath);
                if ($target === null || !isset($files[$target])) {
                    $errors[] = ['file' => 'sitemap.xml', 'message' => "Address not in the export: {$loc}"];
                }
            }
        }

        // One message per problem kind and page is enough.
        $unique = fn (array $list) => array_values(array_intersect_key($list, array_unique(array_map(fn ($x) => $x['file'] . '|' . $x['message'], $list))));
        return [
            'errors'   => $unique($errors),
            'warnings' => $unique($warnings),
            'stats'    => ['pages' => count($pages), 'files' => count($files), 'bytes' => $bytes],
        ];
    }
}
