<?php
declare(strict_types=1);

/**
 * Follow-ups after a pitch (Phase 6A-3).
 *   Day 3 and Day 7 after the first message, while the prospect is still "Sent" or "Viewed" and its demo is live.
 *   A follow-up date set by hand on the prospect's page counts too.
 *   When the demo's 30 days are over without a reply, the prospect goes to the "Decide" list:
 *   mark it Lost, send one more follow-up, or keep the demo 15 more days. Nothing happens by itself.
 */
final class ProspectFollowups
{
    /** follow-up number => days after the first pitch */
    public const DAYS = [1 => 3, 2 => 7];
    public const EXTEND_DAYS = 15;
    private const WAITING = ['sent', 'viewed'];

    /**
     * Prospects to follow up today, most overdue first.
     * @return array<int, array> prospects rows + 'due' (day3 | day7 | date), 'due_text'
     */
    public static function due(): array
    {
        if (!ProspectViews::ready()) {
            return [];
        }
        $out = [];
        $rows = DB::all(
            "SELECT * FROM prospects
              WHERE stage IN ('sent', 'viewed') AND sent_at IS NOT NULL AND site_id IS NOT NULL
                AND (demo_expires_at IS NULL OR demo_expires_at > NOW())
                AND ((followups_sent = 0 AND sent_at <= DATE_SUB(NOW(), INTERVAL ? DAY))
                  OR (followups_sent = 1 AND sent_at <= DATE_SUB(NOW(), INTERVAL ? DAY)))
              ORDER BY sent_at",
            [self::DAYS[1], self::DAYS[2]]
        );
        foreach ($rows as $p) {
            $n = (int) $p['followups_sent'] + 1;
            $days = (int) floor((time() - strtotime((string) $p['sent_at'])) / 86400);
            $out[(int) $p['id']] = $p + ['due' => 'day' . self::DAYS[$n], 'due_text' => 'Day ' . self::DAYS[$n] . " follow-up — pitched {$days} days ago"];
        }
        // A date set by hand: any prospect that is still in play.
        foreach (DB::all("SELECT * FROM prospects WHERE next_followup IS NOT NULL AND next_followup <= ? AND stage NOT IN ('won', 'lost', 'dnc') ORDER BY next_followup", [date('Y-m-d')]) as $p) {
            $out[(int) $p['id']] ??= $p + ['due' => 'date', 'due_text' => 'Follow-up date ' . format_date($p['next_followup'], 'd M') . ($p['next_followup'] < date('Y-m-d') ? ' (overdue)' : ' (today)')];
        }
        return array_values($out);
    }

    /** Demo expired, pitched (or at least made), no reply: for a decision by a person. */
    public static function decide(): array
    {
        if (!ProspectViews::ready()) {
            return [];
        }
        return DB::all(
            "SELECT p.*, s.slug AS site_slug FROM prospects p LEFT JOIN sites s ON s.id = p.site_id
              WHERE p.stage IN ('demo_ready', 'sent', 'viewed') AND p.demo_expires_at IS NOT NULL AND p.demo_expires_at <= NOW()
              ORDER BY p.demo_expires_at"
        );
    }

    /** Which follow-up template fits a prospect now: day7 once the first follow-up went out, else day3. */
    public static function kindFor(array $p): string
    {
        return (int) ($p['followups_sent'] ?? 0) >= 1 ? 'day7' : 'day3';
    }

    /** Keep an expired demo for 15 more days (its folder must still be on the server). */
    public static function extend(array $p): string
    {
        $until = date('Y-m-d H:i:s', time() + self::EXTEND_DAYS * 86400);
        DB::update('prospects', ['demo_expires_at' => $until], ['id' => (int) $p['id']]);
        ProspectRepository::log((int) $p['id'], 'demo', 'Demo kept ' . self::EXTEND_DAYS . ' more days (until ' . date('d M Y', strtotime($until)) . ')');
        return $until;
    }
}
