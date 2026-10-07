<?php
declare(strict_types=1);

/**
 * Won → a real client (Phase 6A-3), in one step:
 *   a clients row from the prospect · its demo site moves to that client and stops being a demo
 *   (status Draft, no preview domain, base path "/", no expiry) · an onboarding link (Phase 7B) for
 *   the client's own details and photos · the prospect is Won and points at the client.
 */
final class ProspectConvert
{
    /** '' when the prospect can be converted, otherwise why not. */
    public static function blocker(array $p): string
    {
        return match (true) {
            $p['client_id'] !== null && ClientRepository::find((int) $p['client_id']) !== null => 'is a client already',
            $p['stage'] === 'dnc' => 'Do not contact',
            trim((string) $p['phone']) === '' && trim((string) $p['whatsapp']) === '' => 'no phone number (a client needs one)',
            default => '',
        };
    }

    /**
     * @return array{client_id: int, site_id: ?int, onboarding_url: string, note: string}
     */
    public static function run(array $p, string $package): array
    {
        if (($why = self::blocker($p)) !== '') {
            throw new RuntimeException($why);
        }
        $package = isset(Options::PACKAGES[$package]) ? $package : 'basic';
        $site = $p['site_id'] !== null ? SiteRepository::find((int) $p['site_id']) : null;

        $clientId = DB::transaction(function () use ($p, $site, $package) {
            $clientId = ClientRepository::create([
                'name' => mb_substr((string) $p['name'], 0, 150), 'business_name' => mb_substr((string) $p['name'], 0, 150),
                'phone' => mb_substr((string) ($p['phone'] ?: $p['whatsapp']), 0, 20), 'alt_phone' => '', 'email' => '',
                'city' => (string) ($p['city'] ?? ''), 'address' => mb_substr((string) ($p['address'] ?? ''), 0, 500), 'gst_no' => '',
                'notes' => 'Won from prospecting (' . date('d M Y') . ').' . ($p['notes'] ? "\n" . mb_substr((string) $p['notes'], 0, 1500) : ''),
            ]);
            if ($site) {
                $settings = SiteRepository::settings($site);
                $settings['publish'] = ['base_path' => '/'] + (is_array($settings['publish'] ?? null) ? $settings['publish'] : []);
                $settings['publish']['base_path'] = '/';
                SiteRepository::saveSettings((int) $site['id'], $settings);
                DB::update('sites', ['client_id' => $clientId, 'status' => 'draft', 'package' => $package, 'domain' => null], ['id' => (int) $site['id']]);
            }
            DB::update('prospects', ['client_id' => $clientId, 'demo_expires_at' => null, 'next_followup' => null], ['id' => (int) $p['id']]);
            return $clientId;
        });
        ProspectRepository::setStage(ProspectRepository::find((int) $p['id']), 'won');
        ProspectRepository::log((int) $p['id'], 'won', 'Converted to a client' . ($site ? '; its demo is now the client’s site (Draft, package ' . Options::label(Options::PACKAGES, $package) . ')' : ' (no demo site to hand over)'), ['client' => $clientId]);

        // The onboarding form, so the client can send their own details, logo and photos.
        $url = '';
        $note = '';
        if (!$site) {
            $note = 'There was no demo site — create a site for this client when you start.';
        } elseif (!Onboarding::tableReady() || Onboarding::problem() !== '') {
            $note = 'No onboarding link was made: the api app is not set up in config.php.';
        } else {
            $link = Onboarding::create(SiteRepository::find((int) $site['id']), array_keys(Onboarding::PARTS), Onboarding::DEFAULT_DAYS);
            $url = (string) $link['url'];
            ProspectRepository::log((int) $p['id'], 'won', 'Onboarding link made (works until ' . format_date($link['expires_at']) . ')');
        }
        return ['client_id' => $clientId, 'site_id' => $site ? (int) $site['id'] : null, 'onboarding_url' => $url, 'note' => $note];
    }

    /** The open onboarding link of a converted prospect's site ('' when there is none). */
    public static function onboardingUrl(array $p): string
    {
        $site = $p['site_id'] !== null && Onboarding::tableReady() ? SiteRepository::find((int) $p['site_id']) : null;
        foreach ($site ? Onboarding::forSite($site) : [] as $link) {
            if (Onboarding::isOpen($link) && $link['url'] !== '') {
                return (string) $link['url'];
            }
        }
        return '';
    }
}
