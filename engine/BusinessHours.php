<?php
declare(strict_types=1);

namespace Engine;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Opening hours and holiday mode, always in Indian time (Asia/Kolkata) —
 * never the visitor's or the server's timezone.
 *
 * hours_json, current format:
 *   {"mon": {"closed": false, "slots": [["09:00","13:00"], ["16:00","21:00"]]}, ..., "sun": {"closed": true, "slots": []}}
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
        return implode(', ', array_map(fn ($s) => self::time12($s[0]) . ' – ' . self::time12($s[1]), $day['slots']));
    }

    public static function time12(string $hhmm): string
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));
        return sprintf('%d:%02d %s', ($h % 12) ?: 12, $m, $h < 12 ? 'AM' : 'PM');
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(self::TIMEZONE));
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
