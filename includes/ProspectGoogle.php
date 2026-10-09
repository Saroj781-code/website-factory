<?php
declare(strict_types=1);

/**
 * What a prospect has from Google, and what is its own (Phase 6A-5).
 *
 *   google_fetched_at   when the Google data came (import or the last Refresh). 30 days later the
 *                       prospect shows "Expired"; nothing is changed by itself. The choice is
 *                       Refresh (one API call) or Clear Google fields.
 *   own_fields          fields edited or confirmed by hand. They are the user's own data: a Refresh
 *                       does not overwrite them and Clear leaves them. Name, phone and WhatsApp
 *                       become own by themselves once the business has answered (Replied, Meeting, Won).
 *   Clear               empties address, PIN, coordinates, rating, reviews, website, Maps link and the
 *                       phone unless they are own. The name and the place id always stay.
 */
final class ProspectGoogle
{
    public const DAYS = 30;
    public const WARN_DAYS = 7;
    /** Fields a place of Google fills. */
    public const FIELDS = ['name', 'phone', 'address', 'city', 'state', 'pincode', 'lat', 'lng', 'rating', 'review_count', 'website', 'maps_url', 'closed'];
    /** Emptied by "Clear Google fields" unless own. */
    public const CLEARED = ['phone', 'address', 'pincode', 'lat', 'lng', 'rating', 'review_count', 'website', 'maps_url'];
    /** Offered as "I confirmed this myself" on the prospect's page. */
    public const CONFIRMABLE = ['name' => 'Name', 'phone' => 'Phone', 'whatsapp' => 'WhatsApp', 'address' => 'Address', 'website' => 'Website'];
    /** The business answered: these are known from the conversation. */
    public const ON_REPLY = ['name', 'phone', 'whatsapp'];
    public const REPLY_STAGES = ['replied', 'meeting', 'won'];

    /** @return string[] */
    public static function own(array $p): array
    {
        return array_values(array_filter(explode(',', (string) ($p['own_fields'] ?? ''))));
    }

    /** Has data from Google that is not its own? */
    public static function hasGoogleData(array $p): bool
    {
        return ($p['google_fetched_at'] ?? null) !== null;
    }

    public static function expiresAt(array $p): ?int
    {
        return self::hasGoogleData($p) ? strtotime((string) $p['google_fetched_at']) + self::DAYS * 86400 : null;
    }

    /** '' | fresh | expiring (7 days or less) | expired */
    public static function state(array $p, ?int $now = null): string
    {
        $at = self::expiresAt($p);
        if ($at === null) {
            return '';
        }
        $now ??= time();
        return $at <= $now ? 'expired' : ($at - $now <= self::WARN_DAYS * 86400 ? 'expiring' : 'fresh');
    }

    /** Add fields to the own list (kept in the order of ProspectRepository::FIELDS). */
    public static function markOwn(array $p, array $fields, string $note = ''): void
    {
        $own = array_values(array_intersect(ProspectRepository::FIELDS, array_unique(array_merge(self::own($p), $fields))));
        if ($own === self::own($p)) {
            return;
        }
        DB::update('prospects', ['own_fields' => $own ? implode(',', $own) : null], ['id' => (int) $p['id']]);
        if ($note !== '') {
            ProspectRepository::log((int) $p['id'], 'updated', $note);
        }
    }

    /** The checkboxes of the prospect's page: exactly these confirmable fields are own (others stay as they are). */
    public static function setConfirmed(array $p, array $ticked): void
    {
        $keep = array_diff(self::own($p), array_keys(self::CONFIRMABLE));
        $own = array_values(array_intersect(ProspectRepository::FIELDS, array_merge($keep, array_intersect(array_keys(self::CONFIRMABLE), $ticked))));
        DB::update('prospects', ['own_fields' => $own ? implode(',', $own) : null], ['id' => (int) $p['id']]);
        ProspectRepository::log((int) $p['id'], 'updated', 'Confirmed by hand: ' . ($own ? implode(', ', $own) : 'nothing'));
    }

    /** After a Save: every field whose value was changed by hand is the user's own from now on. */
    public static function ownAfterEdit(array $before, array $row): void
    {
        if (!self::hasGoogleData($before)) {
            return;
        }
        $changed = [];
        foreach (ProspectRepository::FIELDS as $f) {
            if (array_key_exists($f, $row) && (string) ($row[$f] ?? '') !== (string) ($before[$f] ?? '') && !in_array($f, ['place_id', 'category', 'country'], true)) {
                $changed[] = $f;
            }
        }
        if ($changed) {
            self::markOwn($before, $changed);
        }
    }

    /** The business answered: name, phone and WhatsApp are known from the conversation now. */
    public static function onStage(array $p, string $stage): void
    {
        if (in_array($stage, self::REPLY_STAGES, true) && self::hasGoogleData($p)) {
            self::markOwn($p, self::ON_REPLY, 'Name, phone and WhatsApp count as confirmed (the business answered)');
        }
    }

    /**
     * Fresh data from Google for this place (one API call). Own fields are not touched.
     * @return string[] the fields that changed
     */
    public static function refresh(array $p): array
    {
        $params = ['category' => (string) $p['category'], 'city' => (string) $p['city'], 'state' => (string) $p['state'], 'country' => (string) $p['country']];
        $cells = array_combine(Places::MAP, Places::details((string) $p['place_id'], $params));
        return self::applyFresh($p, $cells);
    }

    /** @param array<string, string> $cells a Places::MAP row by field name. @return string[] changed fields */
    public static function applyFresh(array $p, array $cells): array
    {
        [$clean] = ProspectRepository::clean($cells + ['whatsapp' => (string) $p['whatsapp']]);
        $own = self::own($p);
        $row = array_intersect_key($p, array_flip(array_merge(ProspectRepository::FIELDS, ['phone_key', 'name_key'])));
        $changed = [];
        foreach (self::FIELDS as $f) {
            if (!in_array($f, $own, true) && (string) ($clean[$f] ?? '') !== (string) ($row[$f] ?? '')) {
                $row[$f] = $clean[$f];
                $changed[] = $f;
            }
        }
        $row['phone_key'] = ProspectRules::phoneKey((string) ($row['phone'] ?: $row['whatsapp']), (string) $row['country']);
        $row['name_key'] = ProspectRules::nameKey((string) $row['name'], (string) $row['city']);
        $row = ProspectRepository::rate($row, $p);
        ProspectRepository::update((int) $p['id'], $row + ['google_fetched_at' => date('Y-m-d H:i:s')],
            'Google data refreshed' . ($changed ? ': ' . implode(', ', $changed) . ' changed' : ' — nothing changed'));
        return $changed;
    }

    /**
     * Empty what came from Google and is not own. The name and the place id stay.
     * @return string[] the fields that were emptied
     */
    public static function clear(array $p): array
    {
        $own = self::own($p);
        $row = array_intersect_key($p, array_flip(array_merge(ProspectRepository::FIELDS, ['phone_key', 'name_key'])));
        $cleared = [];
        foreach (self::CLEARED as $f) {
            if (!in_array($f, $own, true) && $row[$f] !== null && $row[$f] !== '') {
                $row[$f] = null;
                $cleared[] = $f;
            }
        }
        $row['phone_key'] = ProspectRules::phoneKey((string) ($row['phone'] ?: $row['whatsapp']), (string) $row['country']);
        $row = ProspectRepository::rate($row, $p);
        ProspectRepository::update((int) $p['id'], $row + ['google_fetched_at' => null, 'website_status' => null, 'website_checked_at' => null],
            'Google fields cleared' . ($cleared ? ': ' . implode(', ', $cleared) : ' — there was nothing left to clear'));
        return $cleared;
    }
}
