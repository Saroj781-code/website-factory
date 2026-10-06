<?php
declare(strict_types=1);

use Engine\OgImage;
use Engine\Seo;

/**
 * Publish checklist: is the site ready to go live? Checks the content (Business info, SEO, legal
 * pages, demo mode) and a real build (ExportChecker: links, placeholders, headings, alt text …).
 *
 *   error   blocks nothing, but an export with errors cannot be marked LIVE
 *   warning lowers the score
 * Score: 100 − 20 per error − 5 per warning (0–100). Every item has a Fix link.
 */
final class PublishChecklist
{
    private const ERROR_POINTS = 20;
    private const WARNING_POINTS = 5;

    /**
     * Build a throw-away copy into exports/{slug}/_check/ and evaluate it.
     * @return array{score: int, errors: array, warnings: array, passed: array}
     */
    public static function run(array $site): array
    {
        $dir = ExportRepository::scratchDir($site);
        try {
            $m = ExportRepository::buildOnly($site, $dir);
        } catch (Throwable $e) {
            return self::result([['level' => 'error', 'message' => 'The site cannot be built: ' . $e->getMessage(), 'fix' => admin_url('pages.php', ['site' => $site['id']])]], []);
        }
        return self::evaluate($site, $m['data'], $dir, $m['report']);
    }

    /**
     * @param array  $data   ExportRepository::data()
     * @param string $dir    the built site
     * @param array  $report ExportChecker::check() of $dir
     */
    public static function evaluate(array $site, array $data, string $dir, array $report): array
    {
        $siteId = (int) $site['id'];
        $url = fn (string $page, array $q = []) => admin_url($page, ['site' => $siteId] + $q);
        $info = $data['info'];
        $seo = Seo::settings(SiteRepository::settings($site));
        $siteUrl = Seo::siteUrl($site);
        $demo = ($site['status'] ?? '') === 'demo';
        $items = [];
        $passed = [];
        $check = function (bool $ok, string $level, string $message, string $fix, string $passedLabel) use (&$items, &$passed) {
            $ok ? $passed[] = $passedLabel : $items[] = ['level' => $level, 'message' => $message, 'fix' => $fix];
        };

        // --- Business info
        $phones = array_filter((array) ($info['phones_json'] ?? []), fn ($p) => trim((string) (is_array($p) ? ($p['number'] ?? '') : $p)) !== '');
        $check($phones || trim((string) ($info['whatsapp'] ?? '')) !== '' || trim((string) ($info['email'] ?? '')) !== '', 'error',
            'No phone, WhatsApp or email in Business info — visitors cannot contact the business.', $url('site-info.php'), 'Contact details');
        $check(trim((string) ($info['address'] ?? '')) !== '', 'warning', 'No address in Business info (needed for Google’s local results).', $url('site-info.php'), 'Address');
        $hasHours = false;
        foreach (Engine\BusinessHours::normalize($info['hours_json'] ?? []) as $d) {
            $hasHours = $hasHours || $d['slots'] || $d['closed'] || $d['text'] !== '';
        }
        $check($hasHours, 'warning', 'Opening hours are not set.', $url('site-info.php'), 'Opening hours');
        $check(trim((string) ($info['logo'] ?? '')) !== '', 'warning', 'No logo in Business info.', $url('site-info.php'), 'Logo');
        $check(is_file(APP_ROOT . "/uploads/site-{$siteId}/favicon/favicon-32.png"), 'warning', 'No favicon (browser tab icon) — upload one in Business info.', $url('site-info.php'), 'Favicon');

        // --- SEO
        $check($siteUrl !== '', 'warning', 'No domain — canonical links, sitemap.xml and share images need it.', $url('publish.php'), 'Domain');
        $check($seo['description'] !== '' || trim((string) ($info['tagline'] ?? '')) !== '', 'warning',
            'No default description (and no tagline) — pages have no meta description.', $url('seo.php'), 'Default description');
        $check($siteUrl === '' || (new OgImage(APP_ROOT))->find($siteId, 'site') !== null, 'warning',
            'The share image could not be made — pick one in the SEO tab.', $url('seo.php'), 'Share image');

        // Titles / descriptions of the built pages (not the 404 or redirect pages).
        $longTitles = $badDesc = [];
        foreach (self::pages($dir) as $rel => $html) {
            if (preg_match('/http-equiv="refresh"|<meta name="robots" content="noindex/i', $html)) {
                continue;
            }
            preg_match('#<title>(.*?)</title>#s', $html, $t);
            preg_match('#<meta name="description" content="([^"]*)"#', $html, $d);
            if (mb_strlen(html_entity_decode($t[1] ?? '', ENT_QUOTES | ENT_HTML5)) > Seo::TITLE_MAX) {
                $longTitles[] = '/' . preg_replace('#index\.html$#', '', $rel);
            }
            $len = mb_strlen(html_entity_decode($d[1] ?? '', ENT_QUOTES | ENT_HTML5));
            if ($len === 0 || $len > Seo::DESC_MAX) {
                $badDesc[] = '/' . preg_replace('#index\.html$#', '', $rel);
            }
        }
        $check(!$longTitles, 'warning', count($longTitles) . ' page title(s) longer than ' . Seo::TITLE_MAX . ' characters: ' . self::list($longTitles), $url('seo.php'), 'Title lengths');
        $check(!$badDesc, 'warning', count($badDesc) . ' page(s) with a missing or too long description: ' . self::list($badDesc), $url('seo.php'), 'Descriptions');

        // --- Legal pages
        $legal = [];
        foreach ($data['pages'] as $p) {
            if (($p['type'] ?? '') === 'legal' && ($p['status'] ?? 'published') === 'published') {
                $legal[$p['slug']] = true;
            }
        }
        $missing = [];
        foreach (['privacy' => 'Privacy policy', 'terms' => 'Terms'] as $key => $label) {
            if (!isset($legal[Engine\LegalTemplates::PAGES[$key][1]])) {
                $missing[] = $label;
            }
        }
        $check(!$missing, 'warning', 'Legal pages missing: ' . implode(', ', $missing) . '.', $url('pages.php') . '#legal', 'Legal pages');

        // --- Demo mode and sample photos
        $files = implode("
", self::files($dir));
        $stock = Engine\StockPhotos::used(Engine\StockPhotos::stems($data['media'], APP_ROOT), $files)
            + substr_count($files, "
stock/") + (str_starts_with($files, 'stock/') ? 1 : 0); // library copies + direct stock/ files
        if ($demo) {
            $items[] = ['level' => 'warning', 'message' => 'Demo mode is on: a "Demo website" badge shows and search engines are told not to index the site. Change the status before going live.', 'fix' => admin_url('sites.php', ['action' => 'edit', 'id' => $siteId])];
        } else {
            $check($stock === 0, 'warning', "{$stock} sample photo(s) from the stock library are still used — replace them with the client’s own.", $url('media.php'), 'Own photos');
        }

        // --- Blueprint sample content that was never changed
        $samples = Blueprint::remainingSamples($site, $data);
        if ($samples['texts']) {
            $items[] = ['level' => 'warning', 'message' => 'Sample text abhi bhi hai (' . count($samples['texts']) . '): ' . self::list($samples['texts']), 'fix' => $url('pages.php')];
        }
        if ($samples['items']) {
            $items[] = ['level' => 'warning', 'message' => "{$samples['items']} sample item(s) from the blueprint are still in the Content tab — replace them with the real ones.", 'fix' => $url('items.php')];
        }
        if (!$samples['texts'] && !$samples['items'] && isset(SiteRepository::settings($site)['blueprint'])) {
            $passed[] = 'Blueprint sample content replaced';
        }

        // --- The built site (ExportChecker), one line per kind of problem
        foreach (['errors' => 'error', 'warnings' => 'warning'] as $list => $level) {
            $groups = [];
            foreach ($report[$list] as $p) {
                $kind = self::kind($p['message']);
                $groups[$kind['label']] ??= ['count' => 0, 'files' => [], 'fix' => $kind['fix']];
                $groups[$kind['label']]['count']++;
                $groups[$kind['label']]['files'][] = '/' . preg_replace('#index\.html$#', '', $p['file']);
                $groups[$kind['label']]['example'] ??= $p['message'];
            }
            foreach ($groups as $label => $g) {
                $items[] = ['level' => $level, 'message' => "{$label} ({$g['count']}): " . $g['example'] . ' — ' . self::list(array_unique($g['files'])),
                            'fix' => $url($g['fix'])];
            }
        }
        if (!$report['errors'] && !$report['warnings']) {
            $passed[] = 'Links, images, headings and alt texts';
        }
        return self::result($items, $passed);
    }

    private static function result(array $items, array $passed): array
    {
        $errors = array_values(array_filter($items, fn ($i) => $i['level'] === 'error'));
        $warnings = array_values(array_filter($items, fn ($i) => $i['level'] === 'warning'));
        $score = max(0, 100 - self::ERROR_POINTS * count($errors) - self::WARNING_POINTS * count($warnings));
        return ['score' => $score, 'errors' => $errors, 'warnings' => $warnings, 'passed' => $passed];
    }

    /** ExportChecker message → group label + the admin page that fixes it. */
    private static function kind(string $message): array
    {
        return match (true) {
            str_starts_with($message, 'Placeholder')    => ['label' => 'Empty placeholder', 'fix' => 'site-info.php'],
            str_starts_with($message, 'Broken link'), str_starts_with($message, 'Link leaves') => ['label' => 'Broken link', 'fix' => 'pages.php'],
            str_starts_with($message, 'Address not in') => ['label' => 'Sitemap', 'fix' => 'publish.php'],
            str_contains($message, '<h1>')              => ['label' => 'Headings', 'fix' => 'pages.php'],
            str_contains($message, 'alt text')          => ['label' => 'Image alt text', 'fix' => 'media.php'],
            str_contains($message, 'KB (over')          => ['label' => 'Heavy page', 'fix' => 'pages.php'],
            str_starts_with($message, 'Duplicate id')   => ['label' => 'Duplicate id', 'fix' => 'pages.php'],
            str_starts_with($message, 'Missing <title>') => ['label' => 'Missing title', 'fix' => 'seo.php'],
            default                                     => ['label' => 'Build check', 'fix' => 'publish.php'],
        };
    }

    private static function list(array $paths): string
    {
        return implode(', ', array_slice($paths, 0, 4)) . (count($paths) > 4 ? ' +' . (count($paths) - 4) . ' more' : '');
    }

    /** @return array<string, string> relative path => HTML */
    private static function pages(string $dir): array
    {
        $out = [];
        foreach (self::files($dir) as $rel) {
            if (str_ends_with($rel, '.html') && $rel !== '404.html') {
                $out[$rel] = (string) file_get_contents("{$dir}/{$rel}");
            }
        }
        return $out;
    }

    /** @return string[] */
    private static function files(string $dir): array
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $out = [];
        if (!is_dir($dir)) {
            return $out;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            $out[] = substr(str_replace('\\', '/', $f->getPathname()), strlen($dir) + 1);
        }
        return $out;
    }
}
