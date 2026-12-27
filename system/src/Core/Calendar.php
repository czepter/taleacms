<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Builder\Collections;
use Talea\Builder\Presets;

/**
 * Events that keep themselves current (2.11): a collection made from a preset with a 'calendar' entry (events) knows its
 * start, end, place, repetition, capacity and registration deadline by its fields.
 *
 *  - Lists show what is upcoming and archive the past by the Collection list period (Collections::periodCondition).
 *  - A repeating event rolls forward on its own: when an occurrence ends, the hourly job ('events') moves its start and
 *    end to the next one until the repetition ends – one item per series, always showing the next date.
 *  - iCal: /<collection>.ics subscribes to the whole calendar, /<collection>/<item>.ics adds one event (RRULE for a series).
 *  - Registration is a Form in the item template: its submissions are enquiries from the item page; with a capacity
 *    the form closes when full, with a deadline when it passes, and always when the event has ended. The server checks
 *    it again when the form is sent (Front\Forms).
 *
 * The calculations are pure static functions and unit-tested; run() and the database helpers wrap them.
 */
final class Calendar
{
    /** A repetition (the English option stored in the choice field) => [PHP interval, iCalendar RRULE]. */
    public const array REPEATS = [
        'daily' => ['P1D', 'FREQ=DAILY'],
        'weekly' => ['P1W', 'FREQ=WEEKLY'],
        'every 2 weeks' => ['P2W', 'FREQ=WEEKLY;INTERVAL=2'],
        'monthly' => ['P1M', 'FREQ=MONTHLY'],
        'yearly' => ['P1Y', 'FREQ=YEARLY'],
    ];

    /** The placeholders values() adds (not the internal _registration): Collections::knownKeys, guarded by a unit test. */
    public const array KEYS = ['when', 'where', 'event_status', 'ical', 'places_left_line', 'places_left', 'course_status', 'waiting_list'];

    /** Roles of calendar fields; the preset maps each to a field key and the field must still have one of the types. */
    private const array ROLES = [
        'start' => ['datetime', 'date'], 'end' => ['datetime', 'date'], 'place' => ['text'], 'address' => ['text'], 'summary' => ['lines', 'text'],
        'online' => ['link'], 'repeat' => ['radio', 'text'], 'repeat_until' => ['date', 'datetime'], 'capacity' => ['number'], 'registration_until' => ['datetime', 'date'],
        'registration' => ['radio', 'text'], 'waiting_list' => ['radio', 'text'], 'seats_per_registration' => ['number'],
    ];

    /**
     * The calendar fields of a collection: role => field key (or '' when the field is not there); null when the
     * collection is not a calendar (not made from such a preset, or its start field is gone).
     *
     * @return array<string, string>|null
     */
    public static function fields(array $collection): ?array
    {
        $preset = Presets::of($collection);
        $map = is_array($preset['calendar'] ?? null) ? $preset['calendar'] : null;
        if ($map === null) {
            return null;
        }
        $out = [];
        foreach (self::ROLES as $role => $types) {
            $key = (string) ($map[$role] ?? '');
            $out[$role] = $key !== '' ? (Presets::field($collection, (string) $collection['preset'], $key, $types) ?? '') : '';
        }

        return $out['start'] !== '' ? $out : null;
    }

    /**
     * The fields registration relies on: key => type of every field of the collection that the preset's calendar maps to a role
     * (and that is still there). Empty for a collection without a calendar preset.
     *
     * @return array<string, string>
     */
    public static function protectedKeys(array $collection): array
    {
        $map = Presets::of($collection)['calendar'] ?? null;
        if (!is_array($map)) {
            return [];
        }
        $mapped = array_filter(array_map('strval', array_intersect_key($map, self::ROLES)), fn (string $key): bool => $key !== '');
        $out = [];
        foreach ((array) ($collection['fields'] ?? []) as $f) {
            if (in_array($f['key'] ?? '', $mapped, true)) {
                $out[(string) $f['key']] = (string) ($f['type'] ?? '');
            }
        }

        return $out;
    }

    /** An error naming the first protected field that $newFields drop (or whose key changed) or give another type; null when fine. */
    public static function refuseProtected(array $collection, array $newFields): ?string
    {
        $new = [];
        foreach ($newFields as $f) {
            $new[(string) ($f['key'] ?? '')] = (string) ($f['type'] ?? '');
        }
        $protected = self::protectedKeys($collection);
        foreach ((array) ($collection['fields'] ?? []) as $f) {
            $key = (string) ($f['key'] ?? '');
            if (!isset($protected[$key])) {
                continue;
            }
            if (!isset($new[$key])) {
                return t('The field “%s” is used by registration and cannot be removed.', (string) $f['label']);
            }
            if ($new[$key] !== $protected[$key]) {
                return t('The type of the field “%s” is used by registration and cannot be changed.', (string) $f['label']);
            }
        }

        return null;
    }

    /** When an occurrence ends: its end, or its start without one; a whole day lasts until 23:59 ("Y-m-d H:i"). */
    public static function endsAt(string $start, string $end): string
    {
        $last = $end !== '' ? $end : $start;

        return strlen($last) === 10 ? $last . ' 23:59' : $last;
    }

    /**
     * The next occurrence of a repeating event whose occurrence has ended: start and end moved by whole repetitions until
     * it has not ended at $now. null = nothing to move (not repeating, not ended yet, or the next start is after the
     * repetition's last day – the event then stays in the past).
     *
     * @return array{0: string, 1: string}|null [start, end] in the same form as given (a whole day stays a day)
     */
    public static function nextOccurrence(string $start, string $end, string $repeat, string $until, string $now): ?array
    {
        if (!isset(self::REPEATS[$repeat]) || $start === '' || self::endsAt($start, $end) >= $now) {
            return null;
        }
        $format = fn (string $v): string => strlen($v) === 10 ? 'Y-m-d' : 'Y-m-d H:i';
        $interval = new \DateInterval(self::REPEATS[$repeat][0]);
        $first = new \DateTimeImmutable($start);
        $firstEnd = $end !== '' ? new \DateTimeImmutable($end) : null;
        for ($i = 1; $i <= 1000; $i++) {
            // always counted from this date, so that the 31st of a month does not drift to the 28th after February
            $s = self::add($first, $interval, $i);
            $e = $firstEnd !== null ? self::add($firstEnd, $interval, $i) : null;
            $startText = $s->format($format($start));
            if ($until !== '' && substr($startText, 0, 10) > substr($until, 0, 10)) {
                return null;
            }
            $endText = $e?->format($format($end)) ?? '';
            if (self::endsAt($startText, $endText) >= $now) {
                return [$startText, $endText];
            }
        }

        return null;
    }

    /** $times repetitions after a date; a month or a year that has no such day ends on its last day (31 Jan → 28 Feb). */
    private static function add(\DateTimeImmutable $from, \DateInterval $interval, int $times): \DateTimeImmutable
    {
        if ($interval->m === 0 && $interval->y === 0) {
            return $from->add(new \DateInterval('P' . ($interval->d * $times) . 'D'));
        }
        $months = ($interval->m + 12 * $interval->y) * $times;
        $day = (int) $from->format('j');
        $target = $from->modify('first day of +' . $months . ' month');

        return $target->setDate((int) $target->format('Y'), (int) $target->format('n'), min($day, (int) $target->format('t')));
    }

    /**
     * Whether a registration form is open: 'closed' after the event ended or its deadline passed, 'full' when the
     * capacity is taken, otherwise 'open'. A capacity of 0 or none = unlimited.
     */
    public static function registrationState(int $capacity, int $registered, string $deadline, string $endsAt, string $now): string
    {
        $deadlinePassed = $deadline !== '' && self::endsAt($deadline, '') < $now; // a deadline day lasts until 23:59

        return match (true) {
            $endsAt < $now || $deadlinePassed => 'closed',
            $capacity > 0 && $registered >= $capacity => 'full',
            default => 'open',
        };
    }

    /**
     * Registrations of one occurrence: enquiries sent from the item's page (any language version) since the previous
     * occurrence of a series ended – a weekly class counts its own week.
     */
    public static function registered(Db $db, array $collection, array $item, array $fields): int
    {
        $data = (array) ($item['data'] ?? []);
        $start = (string) ($data[$fields['start']] ?? '');
        $repeat = $fields['repeat'] !== '' ? (string) ($data[$fields['repeat']] ?? '') : '';
        $since = '1970-01-01 00:00:00';
        if (isset(self::REPEATS[$repeat]) && $start !== '') {
            $previous = (new \DateTimeImmutable($start))->sub(new \DateInterval(self::REPEATS[$repeat][0]));
            $since = $previous->format(strlen($start) === 10 ? 'Y-m-d 23:59:59' : 'Y-m-d H:i:s');
        }

        if (!isset(self::REPEATS[$repeat]) && isset($item['item_id']) && Registrations::course($collection, $item) !== null) {
            return Registrations::taken($db, (int) $item['item_id']);
        }

        return (int) $db->value("SELECT COUNT(*) FROM {enquiries} WHERE deleted_at IS NULL AND category <> 'spam' AND source = ? AND (page LIKE ? OR page LIKE ?) AND created_at > ?",
            ['collection:' . (int) $collection['collection_id'], '%/' . $collection['slug'] . '/' . $item['slug'], '%/' . $collection['slug'] . '/' . $item['slug'] . '?%', $since]);
    }

    /**
     * Placeholders of an event for the item page and lists: {{event_status}} (empty, or "This event has ended."),
     * {{ical}} (adds it to a calendar), {{places_left}} (with a capacity) and the internal _registration state the Form
     * element reads (a key outside the placeholder pattern, so no text can use it).
     *
     * @param callable(string): string $url
     * @param array<string, int>|null $precomputedCounts preloaded seat counts for this course (Registrations::countsMany); ignored for repeating events
     * @return array<string, array{0: string, 1: string}|array{0: string, 1: string, 2: int, 3: bool, 4: bool}> [value, type]; _registration is [state, 'text', seats per registration, is a course, has a waiting list]
     */
    public static function values(Db $db, array $collection, array $item, callable $url, string $now, ?array $precomputedCounts = null): array
    {
        $fields = self::fields($collection);
        if ($fields === null) {
            return [];
        }
        $data = (array) ($item['data'] ?? []);
        $get = fn (string $role): string => $fields[$role] !== '' ? (string) ($data[$fields[$role]] ?? '') : '';
        $start = $get('start');
        $endsAt = $start !== '' ? self::endsAt($start, $get('end')) : '9999-12-31 23:59';
        $capacity = (int) $get('capacity');
        // a course (not repeating): how many people one registration may bring, the waiting list and where the course stands
        $course = isset($item['item_id']) ? Registrations::course($collection, $item) : null;
        $registered = match (true) {
            $capacity <= 0 || !isset($item['item_id']) => 0,
            $course !== null && $precomputedCounts !== null => (int) ($precomputedCounts['taken'] ?? 0),
            $course !== null => Registrations::taken($db, (int) $item['item_id']),
            default => self::registered($db, $collection, $item, $fields),
        };
        $state = self::registrationState($capacity, $registered, $get('registration_until'), $endsAt, $now);

        $place = implode(', ', array_filter([$get('place'), $get('address')]));
        $maxSeats = $course === null ? 1 : ($course['capacity'] > 0 ? min($course['max_seats'], $course['capacity']) : $course['max_seats']);
        $standing = $course !== null ? self::courseStatus($start, $get('end'), $now) : '';
        // full with the waiting list open: the next registration would be waitlisted (unlimited capacity never waitlists)
        $waiting = $course !== null && $course['capacity'] > 0 && Registrations::decide($course, $registered, 1, $now) === 'waitlisted'
            ? t('Full · waiting list open') : '';

        return [
            'when' => [self::when($start, $get('end')), 'text'],
            'where' => [$place !== '' ? $place : ($get('online') !== '' ? t('Online') : ''), 'text'],
            'event_status' => [$endsAt < $now ? t('This event has ended.') : ($state === 'full' && $waiting === '' ? t('This event is fully booked.') : ''), 'text'],
            'ical' => [$collection['detail'] && ($item['slug'] ?? '') !== '' ? $url($collection['slug'] . '/' . $item['slug'] . '.ics') : '', 'link'],
            'places_left_line' => [$capacity > 0 ? t('%d places left', max(0, $capacity - $registered)) : '', 'text'],
            'places_left' => [$capacity > 0 ? (string) max(0, $capacity - $registered) : '', 'text'],
            'course_status' => [$standing, 'text'],
            'waiting_list' => [$waiting, 'text'],
            '_registration' => [$state, 'text', $maxSeats, $course !== null, $course !== null && $course['waiting_list']],
        ];
    }

    /** Where a course stands: "Starts 4 November" before the first session, "Running since 7 October" after it, empty once it ended or without a start. */
    public static function courseStatus(string $start, string $end, string $now): string
    {
        if ($start === '' || self::endsAt($start, $end) < $now) {
            return '';
        }

        return $start > $now ? t('Starts %s', format_date(substr($start, 0, 10))) : t('Running since %s', format_date(substr($start, 0, 10)));
    }

    /**
     * The date range for visitors: "2. 11. 2026 17:00–19:00" on one day, "2. 11. 2026 – 4. 11. 2026" over several, the
     * start alone without an end.
     */
    public static function when(string $start, string $end): string
    {
        if ($start === '') {
            return '';
        }
        $from = Collections::formatDateTime($start);
        if ($end === '' || $end === $start) {
            return $from;
        }
        if (substr($end, 0, 10) === substr($start, 0, 10)) {
            return strlen($end) > 10 ? $from . '–' . substr($end, 11, 5) : $from;
        }

        return $from . ' – ' . Collections::formatDateTime($end);
    }

    /**
     * The registration state of the item page a form was sent from (Front\Forms): null when the source is not an event
     * item page, otherwise open | full | closed.
     */
    public static function stateForSubmission(Db $db, int $idk, string $back): ?string
    {
        $found = self::itemForSubmission($db, $idk, $back);

        return $found === null ? null : self::values($db, $found[0], $found[1], fn (string $p): string => $p, date('Y-m-d H:i'))['_registration'][0];
    }

    /** The calendar collection and its visible item that the page a form was sent from shows (data decoded), or null. @return array{0: array, 1: array}|null */
    public static function itemForSubmission(Db $db, int $idk, string $back): ?array
    {
        $collection = Collections::byId($db, $idk);
        if ($collection === null || ($fields = self::fields($collection)) === null
            || preg_match('#/' . preg_quote((string) $collection['slug'], '#') . '/([a-z0-9-]{1,160})/?(?:\?.*)?$#', $back, $m) !== 1) {
            return null;
        }
        $item = $db->one('SELECT * FROM {collection_items} WHERE collection_id = ? AND slug = ? AND visible = TRUE AND deleted_at IS NULL ORDER BY CASE WHEN language = ? THEN 0 ELSE 1 END, item_id LIMIT 1', [$idk, $m[1], Language::siteColumn()]); // the version of the page's language first
        if ($item === null) {
            return null;
        }
        $item['data'] = json_decode((string) $item['data'], true) ?: [];

        return [$collection, $item];
    }

    /**
     * The hourly job: repeating events whose occurrence ended move to their next one. Each move is recorded in the change
     * log and the page cache is cleared when something moved.
     */
    public static function run(App $app): string
    {
        $db = $app->db();
        $now = date('Y-m-d H:i');
        $moved = 0;
        foreach (Collections::meta($db) as $collection) {
            $fields = self::fields($collection);
            if ($fields === null || $fields['repeat'] === '') {
                continue;
            }
            foreach ($db->all("SELECT item_id, name, data FROM {collection_items} WHERE collection_id = ? AND deleted_at IS NULL AND " . $db->dialect()->jsonExtract('data', '$.' . $fields['repeat']) . " <> ''", [(int) $collection['collection_id']]) as $r) {
                $data = json_decode((string) $r['data'], true) ?: [];
                $get = fn (string $role): string => $fields[$role] !== '' ? (string) ($data[$fields[$role]] ?? '') : '';
                $next = self::nextOccurrence($get('start'), $get('end'), $get('repeat'), $get('repeat_until'), $now);
                if ($next === null) {
                    continue;
                }
                $data[$fields['start']] = $next[0];
                if ($fields['end'] !== '' && $next[1] !== '') {
                    $data[$fields['end']] = $next[1];
                }
                $db->update('collection_items', ['data' => (string) json_encode($data, JSON_UNESCAPED_UNICODE)], ['item_id' => (int) $r['item_id']]);
                \Talea\Admin\ChangeLog::write($app, 'collections', 'event_next', $r['name'] . ': ' . $next[0]);
                $moved++;
            }
        }
        if ($moved > 0) {
            \Talea\Front\Cache::clear();
        }

        return 'moved ' . $moved;
    }

    /* ---------- iCalendar (RFC 5545) ---------- */

    /**
     * An iCalendar file of events: each with its date (a whole day as DATE, a time in UTC), place, description, address
     * and – for a series – RRULE. $events: [item, absolute url].
     *
     * @param list<array{0: array<string, mixed>, 1: string}> $events
     */
    public static function ics(array $collection, array $events, string $name, string $host): string
    {
        $fields = self::fields($collection) ?? [];
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Talea//Events//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:' . self::escape($name)];
        foreach ($events as [$item, $url]) {
            $data = (array) ($item['data'] ?? []);
            $get = fn (string $role): string => ($fields[$role] ?? '') !== '' ? trim(html_entity_decode(strip_tags((string) ($data[$fields[$role]] ?? '')), ENT_QUOTES | ENT_HTML5)) : '';
            $start = $get('start');
            if ($start === '') {
                continue;
            }
            $end = $get('end');
            $wholeDay = strlen($start) === 10;
            $event = ['BEGIN:VEVENT', 'UID:talea-' . ($item['public_id'] ?? '') . '@' . $host, 'DTSTAMP:' . self::utc((string) ($item['updated_at'] ?? $item['created_at'] ?? 'now'))];
            if ($wholeDay) {
                $event[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', $start);
                $event[] = 'DTEND;VALUE=DATE:' . (new \DateTimeImmutable(substr($end !== '' ? $end : $start, 0, 10)))->modify('+1 day')->format('Ymd');
            } else {
                $event[] = 'DTSTART:' . self::utc($start);
                if ($end !== '') {
                    $event[] = 'DTEND:' . self::utc(strlen($end) === 10 ? $end . ' 23:59' : $end);
                }
            }
            $repeat = $get('repeat');
            if (isset(self::REPEATS[$repeat])) {
                $until = $get('repeat_until');
                $event[] = 'RRULE:' . self::REPEATS[$repeat][1] . ($until !== '' ? ';UNTIL=' . ($wholeDay ? str_replace('-', '', substr($until, 0, 10)) : self::utc(substr($until, 0, 10) . ' 23:59')) : '');
            }
            $event[] = 'SUMMARY:' . self::escape((string) $item['name']);
            $place = implode(', ', array_filter([$get('place'), $get('address')]));
            if ($place !== '' || $get('online') !== '') {
                $event[] = 'LOCATION:' . self::escape($place !== '' ? $place : $get('online'));
            }
            $description = implode("\n\n", array_filter([$get('summary'), $url]));
            if ($description !== '') {
                $event[] = 'DESCRIPTION:' . self::escape($description);
            }
            if ($url !== '') {
                $event[] = 'URL:' . self::escape($url);
            }
            $event[] = 'END:VEVENT';
            array_push($lines, ...$event);
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines)) . "\r\n";
    }

    /** A local date and time as UTC in the iCalendar form 20261102T160000Z. */
    public static function utc(string $local): string
    {
        return (new \DateTimeImmutable($local))->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    /** TEXT values: backslash, semicolon, comma and line breaks escaped (RFC 5545 3.3.11). */
    public static function escape(string $text): string
    {
        return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\,', '\n', '\n', '\n'], $text);
    }

    /** Lines longer than 75 octets continue on the next line after a space, never inside a UTF-8 character. */
    public static function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }
        $out = '';
        $current = '';
        foreach (mb_str_split($line) as $char) {
            if (strlen($current) + strlen($char) > ($out === '' ? 75 : 74)) {
                $out .= ($out === '' ? '' : "\r\n ") . $current;
                $current = '';
            }
            $current .= $char;
        }

        return $out . "\r\n " . $current;
    }
}
