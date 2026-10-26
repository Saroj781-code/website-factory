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

        // --- Hospitals and clinics: nothing that reads like a promise about treatment
        $sections = [];
        foreach ($data['pages'] as $p) {
            foreach ($data['sections'][(int) $p['id']] ?? [] as $s) {
                if ((int) $s['is_enabled']) {
                    $sections[] = $s + ['page_title' => (string) $p['title']];
                }
            }
        }
        if (in_array($site['business_type'] ?? '', self::MEDICAL_TYPES, true)) {
            $claims = self::medicalClaims(self::pages($dir));
            $check(!$claims, 'warning', 'Words that read like a medical promise (' . implode(', ', array_map(fn ($w, $n) => "“{$w}”" . ($n > 1 ? " ×{$n}" : ''), array_keys($claims), $claims))
                . ') — a hospital or clinic should not claim to be the best or to guarantee a cure.', $url('pages.php'), 'No medical promises in the text');
            $beforeAfter = array_filter($sections, fn ($s) => $s['type'] === 'before-after');
            $check(!$beforeAfter, 'warning', 'A “Before / after” section is on a medical site — patient before/after pictures should not be shown.', $url('pages.php'), 'No patient before/after pictures');
        }
        // Schools, play schools, colleges: no result or placement promises; children's photos and names only with consent.
        if (in_array($site['business_type'] ?? '', self::EDUCATION_TYPES, true)) {
            $claims = self::educationClaims(self::pages($dir));
            $check(!$claims, 'warning', 'Words that read like a promise about results or jobs (' . implode(', ', array_map(fn ($w, $n) => "“{$w}”" . ($n > 1 ? " ×{$n}" : ''), array_keys($claims), $claims))
                . ') — a school or college should not claim 100% placement, a guaranteed job or admission, or to be rank 1 / the best.', $url('pages.php'), 'No promises about results or jobs');
        }
        if (in_array($site['business_type'] ?? '', self::CHILDREN_TYPES, true)) {
            $children = self::childrenContent($sections, $data);
            if ($children && empty(SiteRepository::settings($site)['children_consent'])) {
                $items[] = ['level' => 'warning', 'message' => 'Photos or names of children may be on the site (' . implode('; ', array_slice($children, 0, 4)) . (count($children) > 4 ? '; …' : '')
                    . '). Were the parents asked? Tick “Parents’ permission taken” on this page once they agreed — or remove those photos and names.', 'fix' => $url('publish.php') . '#children-consent'];
            } elseif ($children) {
                $passed[] = 'Parents’ permission for children’s photos and names';
            }
        }
        // Insurers, TPAs and schemes / board affiliation / approvals as text chips: a wrong claim must never go live.
        $unconfirmed = []; // kind => page titles
        foreach ($sections as $s) {
            $c = json_decode((string) ($s['content_json'] ?? ''), true) ?: [];
            if ($s['type'] === 'brands' && ($s['variant'] ?? '') === 'v3' && array_filter((array) ($c['chips'] ?? []), fn ($chip) => trim((string) ($chip['text'] ?? '')) !== '')) {
                $kind = isset(self::CHIP_KINDS[$c['chips_kind'] ?? '']) ? $c['chips_kind'] : 'insurance';
                if (empty($c['confirmed'])) {
                    $unconfirmed[$kind][] = $s['page_title'];
                } else {
                    $passed[] = ucfirst(self::CHIP_KINDS[$kind][0]) . ' confirmed by the client';
                }
            }
        }
        foreach ($unconfirmed as $kind => $pages) {
            [$what, $who, $claim] = self::CHIP_KINDS[$kind];
            $items[] = ['level' => 'error', 'message' => "The {$what} is not confirmed (" . implode(', ', array_unique($pages))
                . "): get the {$who}’s written confirmation for every name, remove the ones that are not true ({$claim}), then tick “Confirmed by the client” in that section.", 'fix' => $url('pages.php')];
        }

        // --- Blueprint sample content that was never changed
        $samples = Blueprint::remainingSamples($site, $data);
        if ($samples['texts']) {
            $items[] = ['level' => 'warning', 'message' => 'Sample text abhi bhi hai (' . count($samples['texts']) . '): ' . self::list($samples['texts']), 'fix' => $url('pages.php')];
        }
        if ($samples['items']) {
            $items[] = ['level' => 'warning', 'message' => "{$samples['items']} sample item(s) from the blueprint are still in the Content tab — replace them with the real ones.", 'fix' => $url('items.php')];
        }
        $people = SamplePeople::inSections($sections);
        $check(!$people, 'warning', 'Placeholder names in team or reviews (' . count($people) . '): ' . self::list($people)
            . ' — put in the real names (with the person’s OK), or remove those cards.', $url('pages.php'), 'Real names in team and reviews');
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

    /** Text chips (Brands section, "Text chips"): kind => [what, whose confirmation, what must be true]. */
    public const CHIP_KINDS = [
        'insurance'   => ['insurance / TPA / scheme list', 'hospital', 'not empanelled'],
        'affiliation' => ['board affiliation list', 'school', 'no affiliation'],
        'approval'    => ['list of approvals and recognition', 'institute', 'not approved'],
        'other'       => ['list of names', 'client', 'not true'],
    ];
    /** Business types whose texts are checked for promises about results and jobs. */
    public const EDUCATION_TYPES = ['playschool', 'school', 'college'];
    /** Business types where children's photos and names need the parents' permission. */
    public const CHILDREN_TYPES = ['playschool', 'school'];
    private const EDUCATION_CLAIMS = '/(?<![\w])(100\s?%\s*(?:placement|placements|results?|pass|selection)|guaranteed?\s+(?:job|jobs|placement|admission|selection|success|marks|results?)|job\s+guarantee|placement\s+guarantee|rank\s*(?:no\.?\s*)?1|no\.?\s?1|number\s+one|best|top\s*1)(?![\w])/iu';

    /** @return array<string, int> promise word => how often (built pages, legal pages left out) */
    public static function educationClaims(array $pages): array
    {
        return self::claims($pages, self::EDUCATION_CLAIMS);
    }

    /**
     * Where a school's site may show children: the client's own photos (not stock) in a gallery,
     * an achievements / stats / features block, a testimonial or a team card; and names in
     * achievement-like texts that are not marked "(Sample)".
     * @return string[] "Gallery (Home): 3 own photo(s)" …
     */
    public static function childrenContent(array $sections, array $data): array
    {
        $own = fn (string $ref) => $ref !== '' && !str_starts_with($ref, 'stock/') && !preg_match('#^https?://#i', $ref);
        $stockMedia = [];
        $hashes = Engine\StockPhotos::hashes(APP_ROOT);
        foreach ($data['media'] ?? [] as $m) { // library copies of stock photos (they come with the blueprint) are not children
            if (!empty($m['hash']) && isset($hashes[$m['hash']])) {
                $stockMedia['media:' . $m['id']] = true;
                $stockMedia[(string) $m['path']] = true;
            }
        }
        $found = [];
        foreach ($sections as $s) {
            if (!in_array($s['type'], ['gallery', 'stats', 'features', 'testimonials', 'team', 'about', 'hero'], true)) {
                continue;
            }
            $c = json_decode((string) ($s['content_json'] ?? ''), true) ?: [];
            $photos = 0;
            array_walk_recursive($c, function ($v, $k) use (&$photos, $own, $stockMedia) {
                if (is_string($v) && in_array($k, ['image', 'photo', 'bg_image'], true) || (is_int($k) && is_string($v) && preg_match('#^(media:\d+|uploads/)#', $v))) {
                    $photos += $own((string) $v) && !isset($stockMedia[$v]) ? 1 : 0;
                }
            });
            $label = ucfirst($s['type']) . ' (' . $s['page_title'] . ')';
            if ($photos) {
                $found[] = "{$label}: {$photos} own photo(s)";
            }
            if (in_array($s['type'], ['stats', 'features', 'testimonials'], true)) {
                $names = 0;
                array_walk_recursive($c, function ($v, $k) use (&$names) {
                    if (in_array($k, ['name', 'title', 'text', 'label'], true) && is_string($v) && preg_match('/\b(?:topper|rank|scored|secured|won|winner|medal|selected)\b/i', $v) && !str_contains($v, '(Sample)') && !str_starts_with($v, 'Sample')) {
                        $names++;
                    }
                });
                if ($names) {
                    $found[] = "{$label}: {$names} achievement(s) that may name a child";
                }
            }
        }
        return $found;
    }

    /** Business types whose texts are checked for medical promises. */
    public const MEDICAL_TYPES = ['hospital', 'clinic'];
    /** Promise words, as they would be read by a patient. Legal pages are not looked at ("we do not guarantee …"). */
    private const CLAIM_WORDS = '/(?<![\w])(best|no\.?\s?1|number\s+one|guaranteed?|guarantees|100\s?%|cures?|cured|painless|miracle|world[- ]class|side[- ]effect[- ]free|permanent\s+(?:cure|solution|relief))(?![\w])/iu';
    private const LEGAL_PATHS = '#^(privacy-policy|terms-and-conditions|refund-policy|disclaimer)/#';

    /**
     * @param array<string, string> $pages built pages: path => HTML
     * @return array<string, int> word => how often
     */
    public static function medicalClaims(array $pages): array
    {
        return self::claims($pages, self::CLAIM_WORDS);
    }

    /** @return array<string, int> */
    private static function claims(array $pages, string $pattern): array
    {
        $found = [];
        foreach ($pages as $path => $html) {
            if (preg_match(self::LEGAL_PATHS, $path)) {
                continue;
            }
            $main = preg_match('#<main\b.*?</main>#is', $html, $m) ? $m[0] : $html;
            $main = (string) preg_replace('#<(script|style|svg)\b.*?</\1>#is', ' ', $main);
            $text = html_entity_decode(strip_tags(str_replace('<', ' <', $main)), ENT_QUOTES | ENT_HTML5); // a tag is a word break
            if (preg_match_all($pattern, $text, $hits)) {
                foreach ($hits[1] as $w) {
                    $w = mb_strtolower((string) preg_replace('/\s+/', ' ', $w));
                    $found[$w] = ($found[$w] ?? 0) + 1;
                }
            }
        }
        return $found;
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
