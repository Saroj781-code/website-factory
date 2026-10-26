<?php
declare(strict_types=1);

use Engine\Region;
use Engine\UrlRules;

/**
 * Showcase demos: one public sample site per blueprint, for social-media posts.
 *
 *   - made-up names ("Demo Care Clinic"), under the client "Saroj Digital Showcase"
 *   - every number on them is the agency's own (Settings → Pitch → your phone): phone, WhatsApp, and with
 *     them the emergency bar, the booking buttons and the bottom bar. After an export every page is
 *     searched for any other number (leaks()).
 *   - status Demo (badge, noindex, "sample images" note) but no view beacon — that is for prospects' demos
 *   - a banner at the top and a call-to-action above the footer: "want a website like this? WhatsApp us"
 *   - the Hospital site has no insurance / scheme list: a sample claim of empanelment is not shown in public
 *   - exported together into one ZIP, each site in its own {slug}/ folder of the demo domain
 */
final class Showcase
{
    public const CLIENT = 'Saroj Digital Showcase';
    public const CITY = 'Brahmapur';
    public const ADDRESS = 'Brahmapur, Odisha';
    /** slug => [site name, blueprint name, the word in "Mujhe … jaisi website chahiye"] */
    public const TARGETS = [
        'hospital-demo'   => ['Demo Multispeciality Hospital', 'Hospital', 'Hospital'],
        'clinic-demo'     => ['Demo Care Clinic', 'Clinic', 'Clinic'],
        'gym-demo'        => ['Demo Fitness Studio', 'Gym', 'Gym'],
        'restaurant-demo' => ['Demo Spice Kitchen', 'Restaurant', 'Restaurant'],
        'salon-demo'      => ['Demo Glow Salon', 'Salon', 'Salon'],
        'shop-demo'       => ['Demo Mart', 'Shop', 'Shop'],
        'isp-demo'        => ['Demo Fiber Net', 'Internet Provider', 'Internet Provider'],
        'playschool-demo' => ['Demo Little Steps Play School', 'Play School', 'Play School'],
        'school-demo'     => ['Demo Public School', 'School', 'School'],
        'college-demo'    => ['Demo College of Science & Management', 'College / Institute', 'College'],
        'services-demo'   => ['Demo Home Services', 'Local Services', 'Home services'],
    ];
    /** Names for blueprint items still called "Sample product N" (a public sample shows real-looking products). */
    private const PRODUCTS = [
        ['Cotton kurta', 'Soft cotton, everyday fit, five colours'], ['Linen shirt', 'Breathable linen for hot days'],
        ['Printed saree', 'Light georgette with a printed border'], ['Denim jacket', 'Classic blue denim, all sizes'],
        ['Ceramic mug set', 'Set of four, microwave safe'], ['Scented candle', 'Jasmine and sandalwood, 30 hours'],
        ['Brass diya set', 'Set of five, hand-polished'], ['Cushion cover', 'Hand-block printed cotton, 16 × 16 in'],
    ];

    /** Localities of Brahmapur (the showcase city) for coverage lists. */
    private const AREAS = ['Gandhi Nagar', 'Gate Bazar', 'Ambapua', 'Lanjipalli', 'Gosaninuagaon', 'Courtpeta', 'Bada Bazar', 'Haladiapadar'];
    private const BANNER = 'Ye ek sample website hai — apne business ke liye aisi website chahiye? WhatsApp karein';
    private const CTA_HEADING = 'Apne business ke liye aisi website chahiye?';
    private const CTA_TEXT = 'Ye ek sample website hai. Aapke naam, photos, timings aur WhatsApp button ke saath aisi hi website ban sakti hai.';

    /** The agency's own number, as typed in Settings → Pitch. */
    public static function phone(): string
    {
        return trim((string) Pitch::settings()['my_phone']);
    }

    /** '' when the showcase can be made, otherwise why not. */
    public static function blocker(): string
    {
        $phone = self::phone();
        $digits = (string) preg_replace('/\D/', '', $phone);
        return match (true) {
            $phone === '' => 'Settings → Pitch has no phone number of yours.',
            in_array(substr($digits, -10), ['9000000000', '9999999999', '0000000000'], true) => 'Settings → Pitch still has a test phone number.',
            UrlRules::whatsappNumber($phone) === '' => 'Your phone number in Settings → Pitch is not a number WhatsApp can use.',
            default => '',
        };
    }

    /** The WhatsApp link with "Mujhe {category} jaisi website chahiye". */
    public static function whatsappLink(string $category): string
    {
        return 'https://wa.me/' . UrlRules::whatsappNumber(self::phone()) . '?text=' . rawurlencode("Mujhe {$category} jaisi website chahiye");
    }

    /** @return array<string, array{name: string, blueprint: ?array, category: string, site: ?array, url: string}> */
    public static function targets(): array
    {
        $byName = [];
        foreach (BlueprintRepository::all() as $b) {
            $byName[mb_strtolower($b['name'])] ??= $b;
        }
        $domain = ProspectDemo::settings()['domain'];
        $out = [];
        foreach (self::TARGETS as $slug => [$name, $blueprint, $category]) {
            $out[$slug] = ['name' => $name, 'blueprint' => $byName[mb_strtolower($blueprint)] ?? null, 'category' => $category,
                           'site' => DB::one('SELECT * FROM sites WHERE slug = ?', [$slug]), 'url' => $domain . '/' . $slug . '/'];
        }
        return $out;
    }

    public static function clientId(): int
    {
        $id = (int) DB::value('SELECT id FROM clients WHERE name = ? OR business_name = ? ORDER BY id LIMIT 1', [self::CLIENT, self::CLIENT]);
        return $id ?: ClientRepository::create([
            'name' => self::CLIENT, 'business_name' => self::CLIENT, 'phone' => mb_substr(self::phone(), 0, 20), 'alt_phone' => '', 'email' => '',
            'city' => self::CITY, 'address' => self::ADDRESS, 'gst_no' => '', 'notes' => 'Public sample sites, one per blueprint (admin/showcase.php).',
        ]);
    }

    /**
     * Make one showcase site from its blueprint.
     * @return array{site_id: int, slug: string, seconds: float}
     */
    public static function create(string $slug): array
    {
        $target = self::targets()[$slug] ?? throw new RuntimeException('Not a showcase site.');
        if (($why = self::blocker()) !== '') {
            throw new RuntimeException($why);
        }
        if ($target['site']) {
            throw new RuntimeException('This site exists already.');
        }
        $blueprint = BlueprintRepository::find((string) ($target['blueprint']['key'] ?? '')) ?? throw new RuntimeException('Its blueprint was not found.');
        $started = microtime(true);
        ['id' => $siteId, 'slug' => $made] = SiteRepository::create([
            'client_id' => self::clientId(), 'name' => $target['name'], 'slug' => $slug,
            'business_type' => $blueprint['business_type'], 'website_type' => $blueprint['website_type'], 'package' => 'basic', 'status' => 'demo',
        ]);
        try {
            if ($made !== $slug) {
                throw new RuntimeException("The address /{$slug}/ is taken.");
            }
            Blueprint::apply($blueprint, $siteId, (string) $target['blueprint']['key']);
            if (($look = CategoryLook::defaultFor($blueprint, (string) $target['name'])) !== '') {
                CategoryLook::apply($siteId, $look, null, false); // each sample shows its category's default look
            } elseif (($style = StylePlan::defaultFor($blueprint)) !== '') {
                SiteStyle::apply($siteId, $style, true, null, null, false);
            }
            Region::set(Region::get('IN'));
            self::dress($siteId, $target['category']);
            $site = SiteRepository::find($siteId);
            $keys = in_array($site['business_type'], Engine\LegalTemplates::REFUND_DEFAULT, true) ? ['privacy', 'terms', 'refund'] : ['privacy', 'terms'];
            PageRepository::createLegal($site, $keys, false);
        } catch (Throwable $e) {
            SiteRepository::delete($siteId); // no half sites
            throw $e;
        }
        return ['site_id' => $siteId, 'slug' => $slug, 'seconds' => round(microtime(true) - $started, 1)];
    }

    /** Everything that makes a blueprint site a showcase site. Safe to run again on an existing one ("Refresh"). */
    /**
     * The category's default look on a showcase site: palette, its fonts and its style (a version is saved first);
     * a blueprint without palettes gets its default style. @return string what was applied, '' = nothing
     */
    public static function lookDefault(string $slug): string
    {
        $t = self::targets()[$slug] ?? null;
        if (!$t || !$t['site'] || !$t['blueprint']) {
            throw new RuntimeException('This site was not made yet.');
        }
        $bp = BlueprintRepository::find((string) $t['blueprint']['key']);
        $adminId = (int) (current_admin()['id'] ?? 0) ?: null;
        if ($bp && ($look = CategoryLook::defaultFor($bp, (string) $t['name'])) !== '') {
            $r = CategoryLook::apply((int) $t['site']['id'], $look, $adminId);
            $p = CategoryLook::get($look);
            return $p['name'] . ' · ' . (Engine\FontLibrary::instance()->pairs()[$p['fonts']]['label'] ?? $p['fonts']) . ($r['style'] !== '' ? ' · ' . Engine\DesignStyles::get($r['style'])['name'] : '');
        }
        $style = $bp ? StylePlan::defaultFor($bp) : '';
        if ($style === '') {
            return '';
        }
        SiteStyle::apply((int) $t['site']['id'], $style, true, $adminId);
        return (string) Engine\DesignStyles::get($style)['name'];
    }

    public static function dress(int $siteId, string $category): void
    {
        $site = SiteRepository::find($siteId) ?? throw new RuntimeException('Site not found.');
        // Items still named "Sample product N" (with "One line about the product"): real-looking names on a public sample
        $n = 0;
        foreach (ItemRepository::forSite($siteId) as $item) {
            if (preg_match('/^Sample product \d+$/i', (string) $item['name'])) {
                [$name, $short] = self::PRODUCTS[$n++ % count(self::PRODUCTS)];
                DB::update('items', ['name' => $name, 'short_description' => $short,
                    'slug' => ItemRepository::uniqueSlug($siteId, (string) $item['type'], slugify($name, 150) ?: 'item', (int) $item['id'])], ['id' => (int) $item['id']]);
            }
        }
        $phone = self::phone();
        $link = self::whatsappLink($category);

        // Publish: the demo domain, its own folder.
        $settings = SiteRepository::settings($site);
        $settings['region'] = 'IN';
        $settings['publish'] = ['base_path' => '/' . $site['slug'] . '/'] + (is_array($settings['publish'] ?? null) ? $settings['publish'] : []);
        $settings['publish']['base_path'] = '/' . $site['slug'] . '/';
        // Banner at the top (not sticky, can be closed); footer credit; the hospital's two numbers come from Business info.
        $elements = is_array($settings['elements']['settings'] ?? null) ? $settings['elements']['settings'] : [];
        $settings['elements'] = ['variant' => (string) ($settings['elements']['variant'] ?? ''), 'settings' => array_replace($elements, [
            'announce' => true, 'announce_text' => self::BANNER, 'announce_link' => $link, 'announce_bg' => '', 'announce_color' => '', 'announce_start' => '', 'announce_end' => '',
            'emergency_phone' => '', 'ambulance_phone' => '',
        ])];
        if (is_array($settings['footer']['settings'] ?? null)) {
            $settings['footer']['settings']['credit'] = true;
        }
        SiteRepository::saveSettings($siteId, $settings);
        DB::update('sites', ['domain' => ProspectDemo::settings()['domain'], 'status' => 'demo'], ['id' => $siteId]);

        // Business info: the agency's own number everywhere; sample opening hours.
        $stored = SiteRepository::info($siteId);
        $day = fn (string $from, string $to) => ['closed' => false, 'slots' => [[$from, $to]]];
        $hours = $site['business_type'] === 'hospital' ? array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], $day('09:00', '20:00')) + ['sun' => $day('09:00', '13:00')]
            : array_fill_keys(['mon', 'tue', 'wed', 'thu', 'fri', 'sat'], $day('10:00', '20:00')) + ['sun' => ['closed' => true, 'slots' => []]];
        SiteRepository::saveInfo($siteId, [
            'tagline' => (string) ($stored['tagline'] ?? ''), 'logo' => '', 'logo_dark' => '', 'favicon' => '',
            'phones' => [['label' => '', 'number' => $phone]], 'whatsapp' => $phone, 'email' => '',
            'address' => self::ADDRESS, 'city' => self::CITY, 'pincode' => '', 'map_url' => '', 'lat' => '', 'lng' => '',
            'hours' => $hours, 'holiday' => ['on' => false, 'message' => '', 'until' => ''], 'social' => [], 'branches' => [],
        ]);

        // Sections of the home page.
        $home = PageRepository::findBySlug($siteId, 'home') ?? (PageRepository::forSite($siteId)[0] ?? null);
        if (!$home) {
            return;
        }
        $hasCta = false;
        foreach (SectionRepository::forPage((int) $home['id']) as $s) {
            $c = SectionRepository::content($s);
            if ($s['type'] === 'brands' && ($s['variant'] ?? '') === 'v3') {
                SectionRepository::delete($s); // no sample list of insurers / schemes in public
            } elseif ($s['type'] === 'faq' && is_array($c['items'] ?? null)) {
                $kept = array_values(array_filter($c['items'], fn ($q) => !preg_match('/insurance|scheme|empanel|TPA|affiliat|AICTE|NAAC|approv|recogni/i', (string) ($q['question'] ?? '') . ' ' . (string) ($q['answer'] ?? ''))));
                if (count($kept) !== count($c['items'])) {
                    SectionRepository::saveContent((int) $s['id'], ['items' => $kept] + $c);
                }
            } elseif ($s['type'] === 'features' && is_array($c['items'] ?? null)) {
                $kept = array_values(array_filter($c['items'], fn ($f) => !preg_match('/cashless|TPA|insurance/i', (string) ($f['title'] ?? '') . ' ' . (string) ($f['text'] ?? ''))));
                if (count($kept) !== count($c['items'])) {
                    SectionRepository::saveContent((int) $s['id'], ['items' => $kept] + $c);
                }
            } elseif ($s['type'] === 'coverage' && preg_match('/^Area \d+$/m', (string) ($c['areas'] ?? ''))) {
                // "Area 1 … Area 8" never go public: localities of the showcase city instead
                SectionRepository::saveContent((int) $s['id'], ['areas' => implode("
", self::AREAS)] + $c);
            } elseif (in_array($s['type'], ['team', 'testimonials'], true) && is_array($c['items'] ?? null)) {
                $marked = SamplePeople::fixItems($c['items'], $s['type']);
                if ($marked !== $c['items']) { // "Trainer name 1" / "Customer name" / a bare "Team member" never go public
                    SectionRepository::saveContent((int) $s['id'], ['items' => $marked] + $c);
                }
            } elseif ($s['type'] === 'cta' && ($c['heading'] ?? '') === self::CTA_HEADING) {
                $hasCta = true;
                SectionRepository::saveContent((int) $s['id'], ['primary_cta' => ['label' => 'WhatsApp karein', 'type' => 'link', 'value' => $link]] + $c);
            }
        }
        if (!$hasCta) { // the last section, right above the footer
            SectionRepository::create((int) $home['id'], 'cta', 'v1', [
                'eyebrow' => 'Sample website', 'heading' => self::CTA_HEADING, 'text' => self::CTA_TEXT, 'image' => '', 'image_alt' => '',
                'primary_cta' => ['label' => 'WhatsApp karein', 'type' => 'link', 'value' => $link],
                'secondary_cta' => ['label' => '', 'type' => 'call', 'value' => ''],
            ]);
        }
    }

    // ------------------------------------------------------------------ export

    public static function batchDir(string $stamp): string
    {
        if (!preg_match('/^\d{8}-\d{6}$/', $stamp)) {
            throw new InvalidArgumentException('Bad batch.');
        }
        return APP_ROOT . '/exports/_showcase/' . $stamp;
    }

    /**
     * Build one showcase site into the batch and search it for foreign numbers.
     * @return array{slug: string, pages: int, files: int, errors: int, leaks: string[], beacon: bool}
     */
    public static function exportInto(string $slug, string $stamp): array
    {
        $site = self::targets()[$slug]['site'] ?? throw new RuntimeException('This site was not made yet.');
        $dir = self::batchDir($stamp) . '/' . $slug;
        $m = ExportRepository::buildOnly($site, $dir);
        $index = (string) @file_get_contents($dir . '/index.html');
        return ['slug' => $slug, 'pages' => (int) $m['report']['stats']['pages'], 'files' => (int) $m['report']['stats']['files'], 'errors' => count($m['report']['errors']),
                'leaks' => array_merge(self::leaks($dir, self::phone()), self::placeholdersLeft($dir)), 'beacon' => str_contains($index, 'data-track=')];
    }

    /**
     * Every phone number in the built pages that is not the agency's own: tel: and wa.me links,
     * "telephone" in structured data, and anything in the visible text that looks like a phone number.
     * @return string[] "page: where: number"
     */
    public static function leaks(string $dir, string $ownPhone): array
    {
        $own = substr((string) preg_replace('/\D/', '', $ownPhone), -10);
        $same = fn (string $number) => $own !== '' && substr((string) preg_replace('/\D/', '', $number), -10) === $own;
        $found = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!$file->isFile() || !in_array(strtolower($file->getExtension()), ['html', 'htm', 'json', 'xml', 'txt', 'webmanifest'], true)) {
                continue;
            }
            $page = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $html = (string) file_get_contents($file->getPathname());
            foreach (self::numbersIn($html) as [$where, $number]) {
                if (!$same($number)) {
                    $found[] = "{$page}: {$where}: {$number}";
                }
            }
        }
        return array_values(array_unique($found));
    }

    /** Placeholder text that was never filled in: {business}, “Your Business Name”, “Your City” … @return string[] "page: what" */
    public static function placeholdersLeft(string $dir): array
    {
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || !in_array(strtolower($file->getExtension()), ['html', 'xml', 'json', 'txt', 'webmanifest'], true)) {
                continue;
            }
            $page = str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1));
            $text = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/\{(business|phone|whatsapp|email|address|city|tagline|year|my_name|my_phone|price|demo_link)\}|Your Business Name|Your City|Your Tagline|' . SamplePeople::HTML_PATTERN . '|Service (?:one|two|three)|>\s*Area \d+\s*<|Sample product \d|One line about the product/i', $text, $m)) {
                foreach (array_unique($m[0]) as $hit) {
                    $found[] = "{$page}: placeholder “{$hit}”";
                }
            }
        }
        return $found;
    }

    /** @return array<int, array{0: string, 1: string}> [where, number] */
    public static function numbersIn(string $html): array
    {
        $out = [];
        if (preg_match_all('#href="tel:([^"]*)"#i', $html, $m)) {
            foreach ($m[1] as $n) { $out[] = ['call link', $n]; }
        }
        if (preg_match_all('#(?:wa\.me/|api\.whatsapp\.com/send\?phone=|whatsapp://send\?phone=)\+?(\d{6,15})#i', $html, $m)) {
            foreach ($m[1] as $n) { $out[] = ['WhatsApp link', $n]; }
        }
        if (preg_match_all('#"telephone"\s*:\s*"([^"]+)"#i', $html, $m)) {
            foreach ($m[1] as $n) { $out[] = ['structured data', $n]; }
        }
        // Visible text: +91 98765 43210, 098765-43210, 0674 2345678, 1800 123 4567 …
        $text = html_entity_decode(strip_tags((string) preg_replace('#<(script|style|svg)\b.*?</\1>#is', ' ', str_replace('<', ' <', $html))), ENT_QUOTES | ENT_HTML5);
        if (preg_match_all('/(?<![\d.,₹#\/-])(?:\+\d{1,3}[\s-]?)?(?:\(?0?\d{2,5}\)?[\s-]?)?\d{3,5}[\s-]?\d{4,5}(?![\d%])/u', $text, $m)) {
            foreach ($m[0] as $n) {
                $digits = (string) preg_replace('/\D/', '', $n);
                if (strlen($digits) >= 10 && strlen($digits) <= 13) { // a year range or a price is shorter
                    $out[] = ['text', trim($n)];
                }
            }
        }
        return $out;
    }

    /** @return array{file: string, bytes: int, sites: int} */
    public static function zipBatch(string $stamp): array
    {
        $dir = self::batchDir($stamp);
        $slugs = array_map('basename', glob($dir . '/*', GLOB_ONLYDIR) ?: []);
        if (!$slugs) {
            throw new RuntimeException('Nothing was exported.');
        }
        $file = APP_ROOT . '/exports/_showcase/showcase-' . $stamp . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the ZIP file.');
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $path) {
            if ($path->isFile()) {
                $zip->addFile($path->getPathname(), str_replace('\\', '/', substr($path->getPathname(), strlen($dir) + 1)));
            }
        }
        $zip->close();
        self::removeDir($dir);
        $all = glob(APP_ROOT . '/exports/_showcase/showcase-*.zip') ?: []; // the newest three are kept
        rsort($all);
        array_map('unlink', array_slice($all, 3));
        return ['file' => 'exports/_showcase/showcase-' . $stamp . '.zip', 'bytes' => (int) filesize($file), 'sites' => count($slugs)];
    }

    /** Batch folders left by an export that was not zipped (a site had a problem): gone after 10 minutes. */
    public static function removeStaleBatches(): int
    {
        $n = 0;
        foreach (glob(APP_ROOT . '/exports/_showcase/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (preg_match('/^\d{8}-\d{6}$/', basename($dir)) && filemtime($dir) < time() - 600) {
                self::removeDir($dir);
                $n++;
            }
        }
        return $n;
    }

    private static function removeDir(string $dir): void
    {
        $norm = str_replace('\\', '/', $dir);
        if (!is_dir($dir) || !preg_match('#/exports/_showcase/\d{8}-\d{6}$#', $norm)) {
            return; // only a batch folder of the showcase is ever removed
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $path) {
            $path->isDir() ? @rmdir($path->getPathname()) : @unlink($path->getPathname());
        }
        @rmdir($dir);
    }
}
