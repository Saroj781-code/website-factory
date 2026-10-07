<?php
declare(strict_types=1);

/**
 * Who looked at their demo (Phase 6A-3).
 *
 * An exported demo reports "opened" / "button pressed" to the api app (api/t.php) for visitors who
 * came through the prospect's own link. "Sync views" pulls those events here with the same signed
 * requests as the onboarding sync, adds them to the prospect and deletes them on the server.
 * Nothing about the visitor exists anywhere: an event is a demo code, a kind, a page and a time.
 *
 * prospects.views_json: {"2026-10-08": {"views": 3, "pages": {"home": 2, "menu": 1}, "clicks": {"whatsapp": 1}}, …}
 */
final class ProspectViews
{
    public const AUTO_MINUTES = 15;
    public const CLICKS = ['whatsapp' => 'WhatsApp', 'call' => 'Call', 'directions' => 'Directions', 'menu' => 'Menu'];

    public static function ready(): bool
    {
        static $ready = null;
        if ($ready === null) {
            try { // the columns of migration 013 — a plain SELECT, not SHOW COLUMNS
                DB::all('SELECT first_viewed_at, last_viewed_at, view_count, view_days, views_json, followups_sent FROM prospects LIMIT 0');
                $ready = ProspectDemo::ready();
            } catch (PDOException $e) {
                $ready = false;
            }
        }
        return $ready;
    }

    /** Where exported demos send their beacon: the api app's t.php. '' when the api app is not set up in config.php. */
    public static function beaconUrl(): string
    {
        return class_exists('Onboarding') && Onboarding::problem() === '' ? rtrim((string) ONBOARDING_URL, '/') . '/t.php' : '';
    }

    /**
     * Pull the events from the api app, add them to their prospects, delete them on the server.
     * @return array{events: int, prospects: int, viewed: string[], unknown: int} viewed: businesses that opened their demo for the first time
     */
    public static function sync(int $timeout = 60): array
    {
        $res = OnboardingSync::api('events', [], $timeout);
        if (empty($res['ok'])) {
            throw new RuntimeException('Sync of demo views failed: ' . ($res['error'] ?? 'unexpected answer') . ' (is api/schema-002-tracking.sql run on the server?)');
        }
        $byCode = [];
        foreach ((array) $res['events'] as $e) {
            if (is_array($e) && preg_match('/^[a-z0-9]{10}$/', (string) ($e['code'] ?? ''))) {
                $byCode[$e['code']][] = $e;
            }
        }
        $result = ['events' => count((array) $res['events']), 'prospects' => 0, 'viewed' => [], 'unknown' => 0];
        foreach ($byCode as $code => $events) {
            $p = DB::one('SELECT * FROM prospects WHERE demo_code = ?', [$code]);
            if (!$p) {
                $result['unknown'] += count($events); // a prospect that was deleted since
                continue;
            }
            if (self::apply($p, $events)) {
                $result['viewed'][] = (string) $p['name'];
            }
            $result['prospects']++;
        }
        // Stored here: now they can go from the server (events that arrived meanwhile have a higher id and stay).
        if ((int) ($res['upto'] ?? 0) > 0) {
            OnboardingSync::api('events_purge', ['file' => (string) (int) $res['upto']], $timeout);
        }
        AppSettings::set('views_sync', ['at' => date('Y-m-d H:i:s'), 'ok' => true, 'events' => $result['events']]);
        return $result;
    }

    /**
     * On opening the Prospects page or the dashboard: sync when the last try is older than 15 minutes.
     * Short timeout, and a failure only leaves a note — the page must open either way.
     * @return ?array the sync result, or null when it was not time yet / not possible
     */
    public static function autoSync(): ?array
    {
        if (!self::ready() || self::beaconUrl() === '') {
            return null;
        }
        $last = AppSettings::get('views_sync', []);
        $tried = strtotime((string) ($last['tried'] ?? $last['at'] ?? '')) ?: 0;
        if ($tried > time() - self::AUTO_MINUTES * 60) {
            return null;
        }
        AppSettings::set('views_sync', ['tried' => date('Y-m-d H:i:s')] + (is_array($last) ? $last : []));
        try {
            return self::sync(5);
        } catch (Throwable $e) {
            AppSettings::set('views_sync', ['tried' => date('Y-m-d H:i:s'), 'ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)] + (is_array($last) ? $last : []));
            return null;
        }
    }

    /** When views were last pulled, and whether the last try worked. @return array{at: string, ok: bool, error: string} */
    public static function status(): array
    {
        $s = AppSettings::get('views_sync', []);
        return ['at' => (string) ($s['at'] ?? ''), 'ok' => (bool) ($s['ok'] ?? true), 'error' => (string) ($s['error'] ?? '')];
    }

    /**
     * Add events to a prospect. The first view moves it to "Viewed" (from New / Demo ready / Sent).
     * @param array<int, array{event: string, target: ?string, page: ?string, created_at: string}> $events
     * @return bool true when this was the first time the demo was opened
     */
    public static function apply(array $p, array $events): bool
    {
        $days = self::days($p);
        $touched = [];
        $first = $p['first_viewed_at'];
        $last = $p['last_viewed_at'];
        foreach ($events as $e) {
            $time = strtotime((string) ($e['created_at'] ?? ''));
            if (!$time) {
                continue;
            }
            $day = date('Y-m-d', $time);
            $days[$day] ??= ['views' => 0, 'pages' => [], 'clicks' => []];
            if (($e['event'] ?? '') === 'view') {
                $page = substr((string) preg_replace('/[^a-z0-9\-\/]+/', '', (string) ($e['page'] ?? '')), 0, 80) ?: 'home';
                $days[$day]['views']++;
                $days[$day]['pages'][$page] = ($days[$day]['pages'][$page] ?? 0) + 1;
            } elseif (($e['event'] ?? '') === 'click' && isset(self::CLICKS[$e['target'] ?? ''])) {
                $days[$day]['clicks'][$e['target']] = ($days[$day]['clicks'][$e['target']] ?? 0) + 1;
            } else {
                continue;
            }
            $touched[$day] = true;
            $stamp = date('Y-m-d H:i:s', $time);
            $first = $first === null || $stamp < $first ? $stamp : $first;
            $last = $last === null || $stamp > $last ? $stamp : $last;
        }
        if (!$touched) {
            return false;
        }
        ksort($days);
        $days = array_slice($days, -120, null, true); // four months of days is plenty
        $wasFirst = $p['first_viewed_at'] === null;
        DB::update('prospects', [
            'first_viewed_at' => $first, 'last_viewed_at' => $last,
            'view_count' => array_sum(array_column($days, 'views')),
            'view_days' => count(array_filter($days, fn ($d) => $d['views'] > 0 || $d['clicks'])),
            'views_json' => json_encode($days, JSON_UNESCAPED_SLASHES),
        ], ['id' => (int) $p['id']]);

        // The timeline gets one line per day; a later sync of the same day replaces that day's line.
        foreach (array_keys($touched) as $day) {
            DB::run("DELETE FROM prospect_events WHERE prospect_id = ? AND type = 'view' AND detail LIKE ?", [(int) $p['id'], like_escape(self::dayLabel($day)) . '%']);
            ProspectRepository::log((int) $p['id'], 'view', self::dayLabel($day) . ': ' . self::summary($days[$day]), ['day' => $day]);
        }
        if ($wasFirst && in_array($p['stage'], ['new', 'demo_ready', 'sent'], true)) {
            ProspectRepository::setStage($p, 'viewed');
        }
        return $wasFirst;
    }

    /** @return array<string, array{views: int, pages: array<string, int>, clicks: array<string, int>}> */
    public static function days(array $p): array
    {
        $days = json_decode((string) ($p['views_json'] ?? ''), true);
        $out = [];
        foreach (is_array($days) ? $days : [] as $day => $d) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $day) && is_array($d)) {
                $out[$day] = ['views' => (int) ($d['views'] ?? 0), 'pages' => (array) ($d['pages'] ?? []), 'clicks' => (array) ($d['clicks'] ?? [])];
            }
        }
        return $out;
    }

    /** "3 views · pages: home, privacy-policy · pressed WhatsApp, Directions" */
    public static function summary(array $day): string
    {
        $parts = [$day['views'] . ' view' . ($day['views'] === 1 ? '' : 's')];
        if ($day['pages']) {
            arsort($day['pages']);
            $parts[] = 'pages: ' . implode(', ', array_slice(array_keys($day['pages']), 0, 6));
        }
        if ($day['clicks']) {
            $parts[] = 'pressed ' . implode(', ', array_map(fn ($k, $n) => (self::CLICKS[$k] ?? $k) . ($n > 1 ? " ×{$n}" : ''), array_keys($day['clicks']), $day['clicks']));
        }
        return implode(' · ', $parts);
    }

    private static function dayLabel(string $day): string
    {
        return 'Demo opened on ' . date('d M Y', (int) strtotime($day));
    }

    /** All clicks of a prospect, summed. @return array<string, int> */
    public static function clicks(array $p): array
    {
        $sum = [];
        foreach (self::days($p) as $d) {
            foreach ($d['clicks'] as $k => $n) {
                $sum[$k] = ($sum[$k] ?? 0) + (int) $n;
            }
        }
        return $sum;
    }

    /** Businesses that opened their demo today, latest first. */
    public static function today(): array
    {
        return DB::all('SELECT * FROM prospects WHERE last_viewed_at >= ? ORDER BY last_viewed_at DESC LIMIT 30', [date('Y-m-d 00:00:00')]);
    }
}
