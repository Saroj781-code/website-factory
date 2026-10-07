<?php
declare(strict_types=1);

namespace Engine;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Opening hours and holiday mode, always in the time of the site's country (Engine\Region:
 * Asia/Kolkata, Asia/Riyadh …) — never the visitor's or the server's timezone.
 *
 * hours_json, current format:
 *   {"mon": {"closed": false, "slots": [["09:00","13:00"], ["16:00","21:00"]]}, ..., "sun": {"closed": true, "slots": []}}
 * A slot whose closing time is not after its opening time runs past midnight: ["18:00","02:00"] on
 * Friday is open Friday 6 PM until Saturday 2 AM — the hours after midnight belong to Friday's row.
 * Older sites stored free text per day ({"mon": "9 AM – 9 PM"}); that still displays as-is.
 * holiday_json: {"on": true, "message": "Closed for Diwali", "until": "2026-10-05"}
 */
final class BusinessHours
{
    public const TIMEZONE = 'Asia/Kolkata';
    public const DAYS = ['mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday', 'sat' => 'Saturday', 'sun' => 'Sunday'];
    public const MAX_SLOTS = 2;

    /** @return array<string, array{closed: bool, slots: array<int, array{0:string,1:string}>, text: string}> */
    public static function normalize(mixed $hours): array
    {
        $hours = is_array($hours) ? $hours : [];
        $out = [];
        foreach (array_keys(self::DAYS) as $day) {
            $d = $hours[$day] ?? null;
            if (is_string($d)) { // legacy free text
                $out[$day] = ['closed' => false, 'slots' => [], 'text' => trim($d)];
                continue;
            }
            $slots = [];
            foreach ((array) ($d['slots'] ?? []) as $slot) {
                if (is_array($slot) && self::isTime($slot[0] ?? '') && self::isTime($slot[1] ?? '')) {
                    $slots[] = [(string) $slot[0], (string) $slot[1]];
                }
            }
            $out[$day] = ['closed' => !empty($d['closed']), 'slots' => array_slice($slots, 0, self::MAX_SLOTS), 'text' => ''];
        }
        return $out;
    }

    /** The slot ends on the next day ("18:00" – "02:00"). */
    public static function overnight(array $slot): bool
    {
        return (string) $slot[1] < (string) $slot[0];
    }

    /**
     * Slots of one day as the Business info form may save them, or the reason they cannot be saved.
     * @param array<int, array{0: string, 1: string}> $slots
     */
    public static function slotsProblem(array $slots): string
    {
        foreach ($slots as $n => $slot) {
            if (!self::isTime($slot[0] ?? '') || !self::isTime($slot[1] ?? '') || $slot[0] === $slot[1]) {
                return 'give an opening and a different closing time';
            }
            if (self::overnight($slot) && $n < count($slots) - 1) {
                return 'only the last slot of a day can run past midnight';
            }
        }
        if (count($slots) === 2 && $slots[0][1] > $slots[1][0]) {
            return 'the second slot must start after the first ends';
        }
        return '';
    }

    public static function isTime(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value);
    }

    /** "9:00 AM – 1:00 PM, 4:00 PM – 9:00 PM", "Closed", legacy text, or '' when not set. */
    public static function label(array $day): string
    {
        if ($day['text'] !== '') {
            return $day['text'];
        }
        if ($day['closed']) {
            return 'Closed';
        }
        // Non-breaking spaces inside a slot: a line may only break between slots (after ", ").
        // A dash allows a break after it even before a no-break space, so a word joiner follows it.
        return implode(', ', array_map(fn ($s) => self::time12($s[0]) . self::NBSP . '–' . self::WJ . self::NBSP . self::time12($s[1]), $day['slots']));
    }

    /** Word joiner: invisible, forbids a line break on either side. */
    public const WJ = "\u{2060}";

    /** No-break space: keeps "9:00 AM" and "9:00 AM – 1:00 PM" on one line. */
    public const NBSP = "\u{00A0}";

    public static function time12(string $hhmm): string
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return sprintf('%d:%02d%s%s', ($h % 12) ?: 12, $m, self::NBSP, $h < 12 ? 'AM' : 'PM');
    }

    public static function now(): DateTimeImmutable
    {
        return Region::current()->now(); // the site's country (Asia/Kolkata by default)
    }

    /**
     * Open / closed right now (the site's country time). The browser repeats this check for exported
     * sites (layouts/site.js, same rules), so a static page never shows a stale status.
     * @return array{state: string, label: string} state: open | closed | holiday | unknown (no hours set)
     */
    public static function status(array $week, bool $holiday = false, ?DateTimeImmutable $now = null): array
    {
        if ($holiday) {
            return ['state' => 'holiday', 'label' => 'Closed today'];
        }
        $hasHours = array_filter($week, fn ($d) => $d['text'] === '' && ($d['closed'] || $d['slots']));
        if (!$hasHours) {
            return ['state' => 'unknown', 'label' => ''];
        }
        $now ??= self::now();
        $keys = array_keys(self::DAYS);
        $todayIndex = (int) $now->format('N') - 1;
        $time = $now->format('H:i');
        $slotsOf = fn (int $index) => $week[$keys[$index]]['closed'] ? [] : $week[$keys[$index]]['slots'];
        // Still open from yesterday evening? (yesterday's slot that runs past midnight)
        foreach ($slotsOf(($todayIndex + 6) % 7) as $slot) {
            if (self::overnight($slot) && $time < $slot[1]) {
                return ['state' => 'open', 'label' => 'Open now · closes at ' . self::time12($slot[1])];
            }
        }
        foreach ($slotsOf($todayIndex) as $slot) {
            [$open, $close] = $slot;
            if ($time >= $open && (self::overnight($slot) || $time < $close)) {
                return ['state' => 'open', 'label' => 'Open now · closes at ' . self::time12($close)];
            }
        }
        // Next opening: later today, tomorrow, or a named day within the week.
        for ($i = 0; $i < 7; $i++) {
            $day = $week[$keys[($todayIndex + $i) % 7]];
            if ($day['closed']) {
                continue;
            }
            foreach ($day['slots'] as [$open]) {
                if ($i > 0 || $open > $time) {
                    $when = match ($i) { 0 => '', 1 => 'tomorrow ', default => self::DAYS[$keys[($todayIndex + $i) % 7]] . ' ' };
                    return ['state' => 'closed', 'label' => 'Closed now · opens ' . $when . 'at ' . self::time12($open)];
                }
            }
        }
        return ['state' => 'closed', 'label' => 'Closed now'];
    }

    /** Compact hours for the browser: {"mon": [["09:00","13:00"]], "sun": []} (closed days = []). */
    public static function compact(array $week): array
    {
        $out = [];
        foreach ($week as $day => $d) {
            $out[$day] = $d['closed'] || $d['text'] !== '' ? [] : $d['slots'];
        }
        return $out;
    }

    /** Holiday mode is on and (if an end date is set) today in India is on or before it. */
    public static function holidayActive(array $holiday, ?DateTimeImmutable $now = null): bool
    {
        if (empty($holiday['on'])) {
            return false;
        }
        $until = (string) ($holiday['until'] ?? '');
        return $until === '' || ($now ?? self::now())->format('Y-m-d') <= $until;
    }
}
