<?php
declare(strict_types=1);

use Engine\PhoneRules;
use Engine\Region;
use Engine\UrlRules;

/**
 * A prospect's demo site (Phase 6A-2): its blueprint, filled with what we know about the business,
 * in Demo mode under https://preview…/{slug}/ for 30 days.
 *
 * Demo sites belong to one holding client ("Demo prospects") until the prospect is Won.
 * Settings (app_settings "demos"): domain, days.
 */
final class ProspectDemo
{
    public const DEFAULTS = ['domain' => 'https://preview.sarojdigital.in', 'days' => 30];
    /** Countries that have an Engine\Region (currency, phone rules, legal wording). */
    private const REGIONS = ['IN' => 'IN', 'SA' => 'SA'];

    public static function ready(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { // the columns of migration 012 — a plain SELECT, not SHOW COLUMNS
                DB::all('SELECT demo_code, demo_expires_at, sent_at, sent_count FROM prospects LIMIT 0');
                $ready = true;
            } catch (PDOException $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    public static function settings(): array
    {
        $saved = AppSettings::get('demos', []);
        $s = array_replace(self::DEFAULTS, is_array($saved) ? $saved : []);
        $s['domain'] = rtrim((string) $s['domain'], '/');
        $s['days'] = max(1, min(365, (int) $s['days']));
        return $s;
    }

    /** '' when a demo can be made for this prospect now, otherwise why not. Checked on the server for every demo. */
    public static function blocker(array $p): string
    {
        return match (true) {
            $p['stage'] === 'dnc' => 'Do not contact',
            in_array($p['stage'], ['won', 'lost'], true) => 'stage is ' . ProspectRepository::STAGES[$p['stage']],
            (int) $p['closed'] === 1 => 'permanently closed',
            $p['site_id'] !== null && SiteRepository::find((int) $p['site_id']) !== null => 'has a demo already',
            trim((string) $p['phone']) === '' && trim((string) $p['whatsapp']) === '' => 'no phone number',
            !isset(self::REGIONS[$p['country']]) => 'no region for ' . $p['country'] . ' yet (currency, phone and legal rules exist for India and Saudi Arabia)',
            $p['blueprint_key'] === null => 'no blueprint',
            BlueprintRepository::find((string) $p['blueprint_key']) === null => 'its blueprint no longer exists',
            default => '',
        };
    }

    /**
     * Make the demo site of a prospect.
     * $shuffle (Style shuffle): a design style from the blueprint's suitable list that differs from the last demo
     * of the same city and blueprint, with a hero option used least there; off = the blueprint's default style.
     * @return array{site_id: int, slug: string, seconds: float, style: string, hero: string}
     */
    public static function create(array $p, bool $shuffle = true): array
    {
        if (($why = self::blocker($p)) !== '') {
            throw new RuntimeException($why);
        }
        $started = microtime(true);
        $settings = self::settings();
        $blueprint = BlueprintRepository::find((string) $p['blueprint_key']);
        $regionCode = self::REGIONS[$p['country']];

        ['id' => $siteId, 'slug' => $slug] = SiteRepository::create([
            'client_id' => self::holdingClient(), 'name' => mb_substr((string) $p['name'], 0, 150), 'slug' => (string) $p['name'],
            'business_type' => $blueprint['business_type'], 'website_type' => $blueprint['website_type'], 'package' => 'basic', 'status' => 'demo',
        ]);
        try {
            Blueprint::apply($blueprint, $siteId, (string) $p['blueprint_key']);
            SamplePeople::fixSite($siteId); // "Trainer name 1", "Customer name" never go to a prospect
            $pick = ['style' => '', 'hero' => null];
            if ($suitable = StylePlan::forBlueprint($blueprint)) {
                $pick = $shuffle
                    ? StylePlan::pick($suitable, StylePlan::history(self::withDemo(), (string) $p['city'], (string) $p['blueprint_key'], $siteId))
                    : ['style' => $suitable[0], 'hero' => null];
                SiteStyle::apply($siteId, $pick['style'], true, null, $pick['hero'], false);
            }

            Region::set(Region::get($regionCode));
            $site = SiteRepository::find($siteId);
            $siteSettings = SiteRepository::settings($site);
            $siteSettings['region'] = $regionCode;
            $siteSettings['publish'] = ['base_path' => '/' . $slug . '/'] + (is_array($siteSettings['publish'] ?? null) ? $siteSettings['publish'] : []);
            $siteSettings['publish']['base_path'] = '/' . $slug . '/';
            if (($directions = UrlRules::directionsLink((string) $p['maps_url'])) !== '') {
                $siteSettings['directions_url'] = $directions;
            }
            SiteRepository::saveSettings($siteId, $siteSettings);
            DB::update('sites', ['domain' => $settings['domain']], ['id' => $siteId]);

            // Business info: what we know. A number that is not valid in its country is left out rather than shown wrong.
            $phone = trim((string) $p['phone']);
            $whatsapp = trim((string) $p['whatsapp']);
            if ($whatsapp === '' && $phone !== '' && PhoneRules::kind($phone) === PhoneRules::MOBILE) {
                $whatsapp = $phone; // a mobile number: the WhatsApp buttons use it
            }
            $stored = SiteRepository::info($siteId);
            SiteRepository::saveInfo($siteId, [
                'tagline' => (string) ($stored['tagline'] ?? ''), 'logo' => '', 'logo_dark' => '', 'favicon' => '',
                'phones' => $phone !== '' && PhoneRules::isValid($phone) ? [['label' => '', 'number' => $phone]] : [],
                'whatsapp' => $whatsapp !== '' && PhoneRules::kind($whatsapp) !== null ? $whatsapp : '', 'email' => '',
                'address' => (string) $p['address'], 'city' => (string) $p['city'],
                'pincode' => $p['pincode'] !== null && Region::current()->postalValid((string) $p['pincode']) ? (string) $p['pincode'] : '',
                'map_url' => '', 'lat' => (string) ($p['lat'] ?? ''), 'lng' => (string) ($p['lng'] ?? ''),
                'hours' => $stored['hours_json'], 'holiday' => ['on' => false, 'message' => '', 'until' => ''], 'social' => [], 'branches' => [],
            ]);
            $keys = in_array($site['business_type'], Engine\LegalTemplates::REFUND_DEFAULT, true) ? ['privacy', 'terms', 'refund'] : ['privacy', 'terms'];
            PageRepository::createLegal(SiteRepository::find($siteId), $keys, false);

            DB::update('prospects', [
                'site_id' => $siteId, 'demo_code' => $p['demo_code'] ?: self::code(),
                'demo_expires_at' => date('Y-m-d H:i:s', time() + $settings['days'] * 86400),
            ], ['id' => (int) $p['id']]);
            $styleNote = $pick['style'] !== '' ? ', style ' . (Engine\DesignStyles::get($pick['style'])['name'] ?? $pick['style']) . ($pick['hero'] ? ' (hero ' . $pick['hero'] . ')' : '') : '';
            ProspectRepository::log((int) $p['id'], 'demo', "Demo site made from “{$blueprint['name']}”{$styleNote}: /{$slug}/ (until " . date('d M Y', time() + $settings['days'] * 86400) . ')', ['site' => $siteId]);
            if ($p['stage'] === 'new') {
                ProspectRepository::setStage(ProspectRepository::find((int) $p['id']), 'demo_ready');
            }
        } catch (Throwable $e) {
            SiteRepository::delete($siteId); // no half demos
            throw $e;
        }
        return ['site_id' => $siteId, 'slug' => $slug, 'seconds' => round(microtime(true) - $started, 1),
                'style' => $pick['style'] !== '' ? (Engine\DesignStyles::get($pick['style'])['name'] ?? '') : '', 'hero' => (string) ($pick['hero'] ?? '')];
    }

    /** The link sent to the business: https://preview…/{slug}/?r=<code>. '' when it has no demo. */
    public static function link(array $p, ?array $site = null): string
    {
        $site ??= $p['site_id'] !== null ? SiteRepository::find((int) $p['site_id']) : null;
        if (!$site) {
            return '';
        }
        return self::settings()['domain'] . '/' . $site['slug'] . '/' . self::query($p);
    }

    /**
     * "?r=<code>-<tag>": the code names this prospect's demo, the tag is a short HMAC of it with the secret
     * shared with the api app (api/lib/token.php, DemoCode) — views are only counted for codes we issued.
     * Without that secret in config.php the link carries no code (nothing could be counted anyway).
     */
    public static function query(array $p): string
    {
        if (!$p['demo_code'] || Onboarding::problem() !== '') {
            return '';
        }
        return '?r=' . $p['demo_code'] . '-' . substr(hash_hmac('sha256', 'demo|' . $p['demo_code'], (string) ONBOARDING_SECRET), 0, 6);
    }

    public static function expired(array $p): bool
    {
        return $p['demo_expires_at'] !== null && strtotime((string) $p['demo_expires_at']) < time();
    }

    /** Prospects that have a demo site, with its slug. @return array<int, array> */
    public static function withDemo(): array
    {
        return DB::all(
            'SELECT p.*, s.slug AS site_slug, s.name AS site_name, s.status AS site_status
               FROM prospects p JOIN sites s ON s.id = p.site_id
              WHERE p.client_id IS NULL
              ORDER BY p.demo_expires_at IS NULL, p.demo_expires_at, p.id'
        );
    }

    /** Every site that is or was a prospect's demo (a Won prospect's site too). @return int[] */
    public static function siteIds(): array
    {
        return array_map('intval', array_column(DB::all('SELECT DISTINCT site_id FROM prospects WHERE site_id IS NOT NULL ORDER BY site_id'), 'site_id'));
    }

    /** The client all demo sites belong to until their prospect is Won. Made on first use. */
    public static function holdingClient(): int
    {
        $id = (int) AppSettings::get('demo_client_id', 0);
        if ($id && ClientRepository::find($id)) {
            return $id;
        }
        $id = ClientRepository::create(['name' => 'Demo prospects', 'business_name' => 'Demo prospects', 'phone' => '0000000000', 'alt_phone' => '', 'email' => '',
            'city' => '', 'address' => '', 'gst_no' => '', 'notes' => 'Holds the demo sites made for prospects (Prospects → Create demos). A site moves to its real client when the prospect is Won.']);
        AppSettings::set('demo_client_id', $id);
        return $id;
    }

    /** 10 characters, easy to read in a link (no 0/O, 1/l). */
    private static function code(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        do {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (DB::value('SELECT 1 FROM prospects WHERE demo_code = ?', [$code]));
        return $code;
    }

    // ------------------------------------------------------------------ combined export

    /** exports/_demos/<stamp>/ — one folder per demo, zipped together at the end. */
    public static function batchDir(string $stamp): string
    {
        if (!preg_match('/^\d{8}-\d{6}$/', $stamp)) {
            throw new InvalidArgumentException('Bad batch.');
        }
        return APP_ROOT . '/exports/_demos/' . $stamp;
    }

    /**
     * Build one demo into the batch (no export history, no version: demos are throw-away).
     * @return array{slug: string, pages: int, files: int, errors: int}
     */
    public static function exportInto(array $p, string $stamp): array
    {
        $site = $p['site_id'] !== null ? SiteRepository::find((int) $p['site_id']) : null;
        if (!$site) {
            throw new RuntimeException('no demo site');
        }
        if ($p['stage'] === 'dnc') {
            throw new RuntimeException('Do not contact');
        }
        $dir = self::batchDir($stamp) . '/' . $site['slug'];
        $manifest = ExportRepository::buildOnly($site, $dir);
        return ['slug' => $site['slug'], 'pages' => (int) $manifest['report']['stats']['pages'], 'files' => (int) $manifest['report']['stats']['files'], 'errors' => count($manifest['report']['errors'])];
    }

    /** ZIP of the whole batch: {slug}/… for every demo. @return array{file: string, bytes: int, demos: int} */
    public static function zipBatch(string $stamp): array
    {
        $dir = self::batchDir($stamp);
        $slugs = array_map('basename', glob($dir . '/*', GLOB_ONLYDIR) ?: []);
        if (!$slugs) {
            throw new RuntimeException('Nothing was exported.');
        }
        $file = APP_ROOT . '/exports/_demos/demos-' . $stamp . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the ZIP file.');
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $path) {
            if ($path->isFile()) {
                $zip->addFile($path->getPathname(), str_replace('\\', '/', substr($path->getPathname(), strlen($dir) + 1)));
            }
        }
        $zip->close();
        self::removeDir($dir); // the ZIP has everything; the built folders only take space
        $all = glob(APP_ROOT . '/exports/_demos/demos-*.zip') ?: []; // keep the newest five ZIPs
        rsort($all);
        array_map('unlink', array_slice($all, 5));
        return ['file' => 'exports/_demos/demos-' . $stamp . '.zip', 'bytes' => (int) filesize($file), 'demos' => count($slugs)];
    }

    private static function removeDir(string $dir): void
    {
        $norm = fn (string $path) => str_replace(chr(92), '/', $path);
        if (!is_dir($dir) || !str_starts_with($norm($dir), $norm(APP_ROOT) . '/exports/_demos/')) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $path) {
            $path->isDir() ? @rmdir($path->getPathname()) : @unlink($path->getPathname());
        }
        @rmdir($dir);
    }
}
