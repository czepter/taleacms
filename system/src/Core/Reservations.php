<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Admin\ChangeLog;

/**
 * Table reservations for restaurants and bars: a guest reserves seats in an AREA (dining room, terrace, bar) for a day and a time.
 * The rule is "seats at the same time": an area has a capacity, and at no moment may the parties that sit there together
 * exceed it. No table plan, no waiting list, no mails here – this is the core the screens, the mails and Claude stand on.
 *
 *  - The rule is pure (fits(), freeSeats(), slots()) and unit tested without a database. Times are the site's wall-clock
 *    times; they are compared on the real timeline, so a day with a clock change counts true durations.
 *  - Every write that occupies seats (create, confirm, change) takes one named lock per area (Db::lock), reads the reservations
 *    again under it, checks, writes ONE statement (autocommit, so it is visible when the lock is released) and releases the lock.
 *    No FOR UPDATE and no transaction: the lock is the same on MySQL, PostgreSQL and SQLite, so two guests asking for the last
 *    seats are served one after the other and the second learns the area is full. A lock that times out is an error, never "full".
 *    The slow part of "full" (the alternative times) is computed after the lock is released.
 *  - A pending reservation (a big party that needs the restaurant's answer) holds its seats until hold_until, at most until
 *    it starts; then the seats are free again and closeExpired() marks it expired.
 *  - A reservation is personal data: it follows the enquiry retention (purge()), Core\PersonalData finds and erases it.
 */
final class Reservations
{
    /** The Table reservations feature is on (Core\Extensions 'reservations'); independent of Bookings. */
    public static function isOn(Settings $settings): bool
    {
        return Extensions::isEnabled($settings, 'reservations');
    }

    /** status => label (the screens translate it with t()) */
    public const array STATUSES = ['pending' => 'waiting for confirmation', 'confirmed' => 'confirmed', 'declined' => 'declined', 'expired' => 'expired without an answer', 'cancelled' => 'cancelled', 'withdrawn' => 'withdrawn by the guest', 'no_show' => 'did not come', 'done' => 'done'];

    /** A pending request holds its seats for this long, but never later than HOLD_BEFORE_START_HOURS before it starts. */
    public const int HOLD_HOURS = 48;

    public const int HOLD_BEFORE_START_HOURS = 2;

    /** A request needs at least this long to be answered; with less time left it cannot be made (the guest is asked to phone). */
    public const int MIN_ANSWER_HOURS = 1;

    /** The largest party somebody of the team may enter by hand. */
    public const int MAX_PARTY_MANUAL = 500;

    /** Seconds to wait for the area lock. */
    public const int LOCK_TIMEOUT = 5;

    public const string SLOT_PATTERN = '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})$/';

    /**
     * Tests only: called with a stage name – 'write' after the capacity was read and checked and before the write (inside the lock;
     * widens the race window), 'alternatives' when the alternative times are computed (after the lock). Production never sets it.
     */
    public static ?\Closure $probe = null;

    /* ---------- the rule (pure) ---------- */

    /**
     * The reservations that occupy seats now: confirmed or done, or pending with a hold that has not run out.
     *
     * @param list<array<string, mixed>> $existing starts_at, ends_at, party_size, status, hold_until
     * @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: int}> start, end, party
     */
    private static function blocking(array $existing, \DateTimeZone $tz, \DateTimeImmutable $now): array
    {
        $out = [];
        foreach ($existing as $r) {
            $status = (string) ($r['status'] ?? '');
            $holds = $status === 'confirmed' || $status === 'done'
                || ($status === 'pending' && !empty($r['hold_until']) && new \DateTimeImmutable((string) $r['hold_until'], $tz) > $now);
            if ($holds) {
                $out[] = [new \DateTimeImmutable((string) $r['starts_at'], $tz), new \DateTimeImmutable((string) $r['ends_at'], $tz), (int) $r['party_size']];
            }
        }

        return $out;
    }

    /**
     * Until when a request for $start made at $now holds its seats: the earlier of now + HOLD_HOURS and start - HOLD_BEFORE_START_HOURS;
     * null when that leaves less than MIN_ANSWER_HOURS to answer. Pure.
     */
    public static function holdUntil(\DateTimeImmutable $now, \DateTimeImmutable $start): ?\DateTimeImmutable
    {
        $hold = min($now->modify('+' . self::HOLD_HOURS . ' hours'), $start->modify('-' . self::HOLD_BEFORE_START_HOURS . ' hours'));

        return $hold->getTimestamp() - $now->getTimestamp() >= self::MIN_ANSWER_HOURS * 3600 ? $hold : null;
    }

    /** A pending request whose hold has run out: it is expired even if closeExpired() has not marked it yet. @param array<string, mixed> $row */
    public static function isExpired(array $row, \DateTimeImmutable $now): bool
    {
        return ($row['status'] ?? '') === 'expired'
            || (($row['status'] ?? '') === 'pending' && !empty($row['hold_until']) && new \DateTimeImmutable((string) $row['hold_until'], $now->getTimezone()) <= $now);
    }

    /**
     * The most seats occupied at one moment of [start, end): the sum only changes where a reservation starts, so the start and
     * every start strictly inside are the only moments to look at. Intervals are half-open: one ending at the start does not overlap.
     *
     * @param list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: int}> $blocks
     */
    private static function peak(array $blocks, \DateTimeImmutable $start, \DateTimeImmutable $end): int
    {
        $points = [$start];
        foreach ($blocks as [$bStart]) {
            if ($bStart > $start && $bStart < $end) {
                $points[] = $bStart;
            }
        }
        $peak = 0;
        foreach ($points as $t) {
            $sum = 0;
            foreach ($blocks as [$bStart, $bEnd, $party]) {
                if ($bStart <= $t && $t < $bEnd) {
                    $sum += $party;
                }
            }
            $peak = max($peak, $sum);
        }

        return $peak;
    }

    /**
     * Whether a party fits: at every moment of the stay the parties already there plus this one stay within the capacity, and
     * (with $maxPerSlot) fewer than that many reservations already start at the same moment.
     *
     * @param list<array<string, mixed>> $existing rows with starts_at, ends_at ('Y-m-d H:i:s' wall clock), party_size, status, hold_until
     */
    public static function fits(array $existing, \DateTimeImmutable $start, int $durationMin, int $party, int $capacity, ?int $maxPerSlot, \DateTimeImmutable $now): bool
    {
        $blocks = self::blocking($existing, $start->getTimezone(), $now);
        if ($maxPerSlot !== null) {
            $same = 0;
            foreach ($blocks as [$bStart]) {
                $same += $bStart->getTimestamp() === $start->getTimestamp() ? 1 : 0;
            }
            if ($same >= $maxPerSlot) {
                return false;
            }
        }

        return $party + self::peak($blocks, $start, $start->modify('+' . $durationMin . ' minutes')) <= $capacity;
    }

    /**
     * The seats taken at the busiest moment of a stay (the occupancy of "Friday 19:00: 60 seats, 14 taken").
     *
     * @param list<array<string, mixed>> $existing
     */
    public static function seatsTaken(array $existing, \DateTimeImmutable $start, int $durationMin, \DateTimeImmutable $now): int
    {
        return self::peak(self::blocking($existing, $start->getTimezone(), $now), $start, $start->modify('+' . $durationMin . ' minutes'));
    }

    /**
     * The seats still free for the whole stay (capacity minus the busiest moment of it); "x of y seats".
     *
     * @param list<array<string, mixed>> $existing
     */
    public static function freeSeats(array $existing, \DateTimeImmutable $start, int $durationMin, int $capacity, \DateTimeImmutable $now): int
    {
        $blocks = self::blocking($existing, $start->getTimezone(), $now);

        return max(0, $capacity - self::peak($blocks, $start, $start->modify('+' . $durationMin . ' minutes')));
    }

    /**
     * The starting moments of one day on the grid of the area: stepped on the real timeline inside every range, the stay
     * must end inside the range ("24:00" = midnight).
     *
     * @param list<array{0: string, 1: string}> $ranges
     * @return list<\DateTimeImmutable>
     */
    private static function grid(array $ranges, string $day, \DateTimeZone $tz, int $durationMin, int $stepMin): array
    {
        $out = [];
        if ($durationMin <= 0 || $stepMin <= 0) {
            return $out;
        }
        $midnight = new \DateTimeImmutable($day . ' 00:00', $tz);
        $dayEnd = Hours::moment($midnight, 1440);
        foreach ($ranges as [$from, $to]) {
            if (($extent = Hours::extent($from, $to)) === null) {
                continue;
            }
            // a night runs past midnight: a stay that starts before it may end after it; what starts after it is the next day's
            $rangeEnd = Hours::moment($midnight, $extent[1]);
            for ($t = Hours::moment($midnight, $extent[0]); $t < $dayEnd && $t->modify('+' . $durationMin . ' minutes') <= $rangeEnd; $t = $t->modify('+' . $stepMin . ' minutes')) {
                $out[] = $t;
            }
        }

        return $out;
    }

    /**
     * The start times of one day a party can be seated: on the grid, outside the days off, after the lead time and within the
     * horizon (not for the team: $operator), and fitting the capacity. Pure.
     *
     * @param list<array{0: string, 1: string}> $ranges the hours of the day, "HH:MM" from and to
     * @param list<array{0: string, 1: string}> $off blocked intervals 'Y-m-d H:i:s'
     * @param list<array<string, mixed>> $existing reservations (any day – the rule ignores the irrelevant ones)
     * @param array<string, mixed> $area an area row (capacity, max_per_slot, slot_step_min, duration_min, lead_min, horizon_days)
     * @return list<string> "HH:MM"
     */
    public static function slots(array $ranges, array $off, array $existing, array $area, string $day, int $party, \DateTimeImmutable $now, bool $operator = false): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || strtotime($day) === false) {
            return [];
        }
        $tz = $now->getTimezone();
        if (!$operator && $day > $now->modify('+' . max(0, (int) $area['horizon_days']) . ' days')->format('Y-m-d')) {
            return [];
        }
        $earliest = $operator ? null : $now->modify('+' . max(0, (int) $area['lead_min']) . ' minutes');
        $duration = (int) $area['duration_min'];
        $max = isset($area['max_per_slot']) ? (int) $area['max_per_slot'] : null;
        $out = [];
        foreach (self::grid($ranges, $day, $tz, $duration, (int) $area['slot_step_min']) as $t) {
            if (($earliest !== null && $t < $earliest) || self::overlapsOff($off, $t, $t->modify('+' . $duration . ' minutes'), $tz)
                || !self::fits($existing, $t, $duration, $party, (int) $area['capacity'], $max, $now)) {
                continue;
            }
            $out[] = $t->format('H:i');
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /** @param list<array{0: string, 1: string}> $off */
    private static function overlapsOff(array $off, \DateTimeImmutable $start, \DateTimeImmutable $end, \DateTimeZone $tz): bool
    {
        foreach ($off as [$from, $to]) {
            if ($start < new \DateTimeImmutable($to, $tz) && $end > new \DateTimeImmutable($from, $tz)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The hours of one area on one day: its own weekly hours (a closed day of the site is closed for the area too), or the
     * site's opening hours with their exceptions when the area has none of its own.
     *
     * @param array<int, list<array{0: string, 1: string}>> $own
     * @param array<string, list<array{0: string, 1: string}>> $site
     * @param list<array<string, mixed>> $exceptions
     * @return list<array{0: string, 1: string}>
     */
    public static function dayRanges(array $own, array $site, array $exceptions, \DateTimeImmutable $date): array
    {
        return Booking::dayRanges($own, $site, $exceptions, $date);
    }

    /* ---------- set-up ---------- */

    /** @return array<string, mixed> the row with its numbers as numbers */
    public static function areaRow(array $r): array
    {
        $nullable = fn (string $k): ?int => $r[$k] === null ? null : (int) $r[$k];

        return ['id' => (int) $r['id'], 'public_id' => (string) $r['public_id'], 'name' => (string) $r['name'], 'active' => (int) $r['active'] === 1, 'capacity' => (int) $r['capacity'],
            'max_per_slot' => $nullable('max_per_slot'), 'slot_step_min' => (int) $r['slot_step_min'], 'duration_min' => (int) $r['duration_min'], 'min_party' => (int) $r['min_party'],
            'max_party' => (int) $r['max_party'], 'confirm_from_party' => $nullable('confirm_from_party'), 'lead_min' => (int) $r['lead_min'], 'horizon_days' => (int) $r['horizon_days'],
            'cancel_hours' => (int) $r['cancel_hours'], 'phone_required' => (int) $r['phone_required'] === 1, 'sort_order' => (int) $r['sort_order'],
            'notify_email' => ($r['notify_email'] ?? '') === '' ? null : (string) $r['notify_email'], 'notify' => (int) ($r['notify'] ?? 1) === 1];
    }

    /** @return array<string, mixed>|null */
    public static function area(Db $db, int $id, bool $activeOnly = false): ?array
    {
        $row = $id > 0 ? $db->one('SELECT * FROM {reservation_areas} WHERE id = ?' . ($activeOnly ? ' AND active = TRUE' : ''), [$id]) : null;

        return $row === null ? null : self::areaRow($row);
    }

    /** @return list<array<string, mixed>> */
    public static function areas(Db $db, bool $activeOnly = true): array
    {
        $rows = $db->all('SELECT * FROM {reservation_areas}' . ($activeOnly ? ' WHERE active = TRUE' : '') . ' ORDER BY sort_order, name, id');

        return array_map(self::areaRow(...), $rows);
    }

    /**
     * The weekly hours of an area: weekday (1–7) => shifts; [] when it has none (the site's hours apply).
     *
     * @return array<int, list<array{0: string, 1: string}>>
     */
    public static function hours(Db $db, int $areaId): array
    {
        $out = [];
        foreach ($db->all('SELECT weekday, time_from, time_to FROM {reservation_hours} WHERE area_id = ? ORDER BY weekday, time_from', [$areaId]) as $r) {
            $out[(int) $r['weekday']][] = [(string) $r['time_from'], (string) $r['time_to']];
        }

        return $out;
    }

    /**
     * Days off of an area and of all areas that touch [from, to).
     *
     * @return list<array{0: string, 1: string}> 'Y-m-d H:i:s'
     */
    private static function offs(Db $db, int $areaId, string $from, string $to): array
    {
        return array_map(fn (array $o): array => [(string) $o['off_from'], (string) $o['off_to']],
            $db->all('SELECT off_from, off_to FROM {reservation_off} WHERE (area_id IS NULL OR area_id = ?) AND off_to > ? AND off_from < ?', [$areaId, $from, $to]));
    }

    /**
     * What counts for seats around a window (one day wider on both sides): the reservations that may still hold seats.
     *
     * @return list<array<string, mixed>>
     */
    public static function existing(Db $db, int $areaId, string $from, string $to, int $exclude = 0): array
    {
        return $db->all("SELECT starts_at, ends_at, party_size, status, hold_until FROM {reservations} WHERE area_id = ? AND id <> ? AND status IN ('pending', 'confirmed', 'done') AND ends_at > ? AND starts_at < ? ORDER BY starts_at, id",
            [$areaId, $exclude, $from, $to]);
    }

    /**
     * What the calculation needs for a span of days, loaded once.
     *
     * @param array<string, mixed> $area
     * @return array{week: array<int, list<array{0: string, 1: string}>>, site: array<string, list<array{0: string, 1: string}>>, exceptions: list<array<string, mixed>>, off: list<array{0: string, 1: string}>, existing: list<array<string, mixed>>}
     */
    public static function calendar(App $app, array $area, string $fromDay, string $toDay, int $exclude = 0): array
    {
        $db = $app->db();
        $from = (new \DateTimeImmutable($fromDay))->modify('-1 day')->format('Y-m-d 00:00:00');
        $to = (new \DateTimeImmutable($toDay))->modify('+2 days')->format('Y-m-d 00:00:00');

        return ['week' => self::hours($db, (int) $area['id']), 'site' => Hours::week($app->settings()), 'exceptions' => Hours::exceptions($db, false, true),
            'off' => self::offs($db, (int) $area['id'], $from, $to), 'existing' => self::existing($db, (int) $area['id'], $from, $to, $exclude)];
    }

    /**
     * Reuses the weekly hours and site exceptions of an already-loaded calendar for another span of days.
     *
     * @param array{week: array<int, list<array{0: string, 1: string}>>, site: array<string, list<array{0: string, 1: string}>>, exceptions: list<array<string, mixed>>, off: list<array{0: string, 1: string}>, existing: list<array<string, mixed>>} $cal
     * @param array<string, mixed> $area
     * @return array{week: array<int, list<array{0: string, 1: string}>>, site: array<string, list<array{0: string, 1: string}>>, exceptions: list<array<string, mixed>>, off: list<array{0: string, 1: string}>, existing: list<array<string, mixed>>}
     */
    public static function calendarRange(Db $db, array $cal, array $area, string $fromDay, string $toDay, int $exclude = 0): array
    {
        $from = (new \DateTimeImmutable($fromDay))->modify('-1 day')->format('Y-m-d 00:00:00');
        $to = (new \DateTimeImmutable($toDay))->modify('+2 days')->format('Y-m-d 00:00:00');

        return ['week' => $cal['week'], 'site' => $cal['site'], 'exceptions' => $cal['exceptions'],
            'off' => self::offs($db, (int) $area['id'], $from, $to), 'existing' => self::existing($db, (int) $area['id'], $from, $to, $exclude)];
    }

    /** @return list<array{0: string, 1: string}> */
    public static function rangesOf(array $cal, \DateTimeImmutable $date): array
    {
        return self::dayRanges($cal['week'], $cal['site'], $cal['exceptions'], $date);
    }

    /**
     * The free start times of one day from a loaded calendar.
     *
     * @param array<string, mixed> $area
     * @return list<string> "HH:MM"
     */
    public static function slotsFor(array $cal, array $area, string $day, int $party, \DateTimeImmutable $now, bool $operator): array
    {
        $date = new \DateTimeImmutable($day, $now->getTimezone());
        $from = $date->modify('-1 day')->format('Y-m-d 00:00:00');
        $to = $date->modify('+2 days')->format('Y-m-d 00:00:00');
        $near = array_values(array_filter($cal['existing'], fn (array $r): bool => (string) $r['ends_at'] > $from && (string) $r['starts_at'] < $to));

        return self::slots(self::rangesOf($cal, $date), $cal['off'], $near, $area, $day, $party, $now, $operator);
    }

    /* ---------- validation ---------- */

    /** The reason a time cannot be used, or null: closed | too_soon | too_far | off_grid (the last three apply to guests only). */
    private static function timeReason(array $cal, array $area, \DateTimeImmutable $start, bool $operator, \DateTimeImmutable $now): ?string
    {
        $tz = $start->getTimezone();
        $day = $start->format('Y-m-d');
        $duration = (int) $area['duration_min'];
        $end = $start->modify('+' . $duration . ' minutes');
        $ranges = self::rangesOf($cal, new \DateTimeImmutable($day, $tz));
        $inside = false;
        $midnight = new \DateTimeImmutable($day . ' 00:00', $tz);
        foreach ($ranges as [$from, $to]) {
            $extent = Hours::extent($from, $to);
            $inside = $inside || ($extent !== null && $start >= Hours::moment($midnight, $extent[0]) && $end <= Hours::moment($midnight, $extent[1]));
        }
        if (!$inside || self::overlapsOff($cal['off'], $start, $end, $tz)) {
            return 'closed';
        }
        if ($operator) {
            return null;
        }
        if ($start < $now->modify('+' . max(0, (int) $area['lead_min']) . ' minutes')) {
            return 'too_soon';
        }
        if ($day > $now->modify('+' . max(0, (int) $area['horizon_days']) . ' days')->format('Y-m-d')) {
            return 'too_far';
        }
        foreach (self::grid($ranges, $day, $tz, $duration, (int) $area['slot_step_min']) as $t) {
            if ($t->getTimestamp() === $start->getTimestamp()) {
                return null;
            }
        }

        return 'off_grid';
    }

    private static function partyReason(array $area, int $party, bool $operator): ?string
    {
        if ($party < 1 || (!$operator && $party < (int) $area['min_party'])) {
            return 'too_small';
        }

        return $party > ($operator ? self::MAX_PARTY_MANUAL : (int) $area['max_party']) ? 'too_large' : null;
    }

    private static function slotTime(string $slot, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        if (!preg_match(self::SLOT_PATTERN, $slot, $m) || strtotime($slot) === false) {
            return null;
        }
        [$y, $mo, $d] = array_map('intval', explode('-', $m[1]));

        return checkdate($mo, $d, $y) ? new \DateTimeImmutable($slot, $tz) : null;
    }

    private static function invalid(string $field, string $reason): array
    {
        return ['result' => 'invalid', 'field' => $field, 'reason' => $reason];
    }

    /* ---------- the lock ---------- */

    /**
     * Runs a write that occupies seats under the lock of the area: lock, the function, unlock. The function writes one statement, so it
     * needs no transaction (and on SQLite a transaction that has read cannot become a writer once another connection committed). A lock
     * that cannot be had in time is an error ('lock'), a failing write too ('save'); nothing is thrown. A caller must never hold a
     * transaction of its own around create(), confirm() or change(): the lock would be released before that transaction commits, and a
     * second request could read the seats before the write is visible.
     *
     * @param callable(Db): array<string, mixed> $fn
     * @return array<string, mixed>
     */
    private static function locked(Db $db, int $areaId, callable $fn): array
    {
        $name = 'reservation-area-' . $db->prefix . $areaId; // sites of one database share the lock space
        try {
            if (!$db->lock($name, self::LOCK_TIMEOUT)) {
                return ['result' => 'error', 'reason' => 'lock'];
            }
        } catch (\Throwable) {
            return ['result' => 'error', 'reason' => 'lock'];
        }
        try {
            return $fn($db);
        } catch (\Throwable) {
            return ['result' => 'error', 'reason' => 'save'];
        } finally {
            $db->unlock($name);
        }
    }

    /* ---------- reservations ---------- */

    /**
     * Reserves seats. See the class comment for the lock; the answer is one of
     *  ['result' => 'ok', 'reservation' => row + 'token' (the plain token, only here)],
     *  ['result' => 'full', 'times' => up to two free times of the day nearest to the wish, 'next_day' => the next day with a free time (only when the day has none)],
     *  ['result' => 'invalid', 'field' => area|slot|party_size|name|email|phone, 'reason' => …] or ['result' => 'error', 'reason' => 'lock'|'save'].
     *
     * @param array<string, mixed> $input area_id, slot "YYYY-MM-DD HH:MM", party_size, name, email, phone, note, source, language, by (customer | admin | claude), force (the team only: skips the capacity)
     * @return array<string, mixed>
     */
    public static function create(App $app, array $input, ?\DateTimeImmutable $now = null): array
    {
        $db = $app->db();
        $now ??= new \DateTimeImmutable();
        $by = in_array($input['by'] ?? '', ['admin', 'claude'], true) ? (string) $input['by'] : 'customer';
        $operator = $by !== 'customer';
        $area = self::area($db, (int) ($input['area_id'] ?? 0), true);
        if ($area === null) {
            return self::invalid('area', 'unknown');
        }
        $start = self::slotTime(trim((string) ($input['slot'] ?? '')), $now->getTimezone());
        if ($start === null) {
            return self::invalid('slot', 'format');
        }
        $partyInput = $input['party_size'] ?? null;
        if (!is_numeric($partyInput) || (int) $partyInput != $partyInput) {
            return self::invalid('party_size', 'format');
        }
        $party = (int) $partyInput;
        if (($reason = self::partyReason($area, $party, $operator)) !== null) {
            return self::invalid('party_size', $reason);
        }
        $name = mb_substr(trim(strip_tags((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($input['name'] ?? '')))), 0, 150);
        if ($name === '') {
            return self::invalid('name', 'required');
        }
        $email = trim((string) ($input['email'] ?? ''));
        if ($email === '' && !$operator) {
            return self::invalid('email', 'required');
        }
        if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190)) {
            return self::invalid('email', 'format');
        }
        $phone = trim((string) ($input['phone'] ?? ''));
        if ($phone === '' && !$operator && $area['phone_required']) {
            return self::invalid('phone', 'required');
        }
        if ($phone !== '' && !preg_match('/^[+()\d\s\/.-]{6,30}$/', $phone)) {
            return self::invalid('phone', 'format');
        }
        $day = $start->format('Y-m-d');
        $cal = self::calendar($app, $area, $day, $day);
        if (($reason = self::timeReason($cal, $area, $start, $operator, $now)) !== null) {
            return self::invalid('slot', $reason);
        }
        $force = $operator && !empty($input['force']);
        $pending = !$operator && $area['confirm_from_party'] !== null && $party >= (int) $area['confirm_from_party'];
        $hold = $pending ? self::holdUntil($now, $start) : null;
        if ($pending && $hold === null) {
            return self::invalid('slot', 'too_soon_for_request');
        }
        $token = bin2hex(random_bytes(16));
        $duration = (int) $area['duration_min'];
        $result = self::locked($db, (int) $area['id'], function (Db $db) use ($area, $start, $party, $duration, $now, $force, $pending, $hold, $token, $name, $email, $phone, $input): array {
            // read again under the lock: what another request wrote a moment ago counts now
            $from = $start->modify('-1 day')->format('Y-m-d 00:00:00');
            $existing = self::existing($db, (int) $area['id'], $from, $start->modify('+2 days')->format('Y-m-d 00:00:00'));
            if (!$force && !self::fits($existing, $start, $duration, $party, (int) $area['capacity'], $area['max_per_slot'], $now)) {
                return ['result' => 'full'];
            }
            if (self::$probe !== null) {
                (self::$probe)('write');
            }
            $id = $db->insert('reservations', ['area_id' => (int) $area['id'], 'starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $start->modify('+' . $duration . ' minutes')->format('Y-m-d H:i:s'),
                'party_size' => $party, 'name' => $name, 'email' => $email, 'phone' => mb_substr($phone, 0, 40), 'note' => mb_substr(trim(strip_tags((string) ($input['note'] ?? ''))), 0, 1000),
                'status' => $pending ? 'pending' : 'confirmed', 'token_hash' => hash('sha256', $token), 'hold_until' => $hold?->format('Y-m-d H:i:s'),
                'cancelled_by' => '', 'source' => mb_substr((string) ($input['source'] ?? ''), 0, 255), 'page_path' => self::pagePath((string) ($input['page_path'] ?? '')),
                'language' => preg_match('/^' . Language::TAG . '$/D', (string) ($input['language'] ?? '')) ? (string) $input['language'] : '', 'created_at' => $now->format('Y-m-d H:i:s')]);

            return ['result' => 'ok', 'id' => $id];
        });
        if (($result['result'] ?? '') === 'full') {
            return self::full($app, $area, $start, $party, $now, $operator);
        }
        if (($result['result'] ?? '') !== 'ok') {
            return $result;
        }
        $reservation = self::find($db, (int) $result['id']) ?? [];
        $reservation['token'] = $token;
        if ($operator) {
            ChangeLog::write($app, $by === 'claude' ? 'claude' : 'reservations', 'create', self::label($area, $start));
        }

        return ['result' => 'ok', 'reservation' => $reservation];
    }

    /** The page a reservation was made on: a local path ("/reservation"), else '' (the home page). */
    private static function pagePath(string $path): string
    {
        return preg_match('~^/[^\s\\<>"\'?#]*$~u', $path) === 1 && !str_starts_with($path, '//') ? mb_substr($path, 0, 255) : '';
    }

    /** What a reservation is called in the change log: the area and the time, never the guest. */
    private static function label(array $area, \DateTimeImmutable|string $start): string
    {
        return trim((string) $area['name'] . ' ' . ($start instanceof \DateTimeImmutable ? $start->format('Y-m-d H:i') : substr($start, 0, 16)));
    }

    /**
     * The answer "full": up to two free times of the day nearest to the wish, and – only when the day has none – the next day
     * (within the horizon, at most a year) with a free time for the party.
     *
     * @param array<string, mixed> $area
     * @return array{result: string, times: list<string>, next_day: ?string}
     */
    private static function full(App $app, array $area, \DateTimeImmutable $start, int $party, \DateTimeImmutable $now, bool $operator, int $exclude = 0): array
    {
        if (self::$probe !== null) {
            (self::$probe)('alternatives');
        }
        $day = $start->format('Y-m-d');
        $days = max(0, min(366, (int) $area['horizon_days']));
        $cal = self::calendar($app, $area, $day, (new \DateTimeImmutable($day))->modify('+' . $days . ' days')->format('Y-m-d'), $exclude);
        $tz = $start->getTimezone();
        $free = self::slotsFor($cal, $area, $day, $party, $now, $operator);
        usort($free, fn (string $a, string $b): int => abs((new \DateTimeImmutable($day . ' ' . $a, $tz))->getTimestamp() - $start->getTimestamp()) <=> abs((new \DateTimeImmutable($day . ' ' . $b, $tz))->getTimestamp() - $start->getTimestamp()) ?: strcmp($a, $b));
        $times = array_slice($free, 0, 2);
        sort($times);
        $next = null;
        if ($times === []) {
            for ($i = 1; $i <= $days && $next === null; $i++) {
                $d = (new \DateTimeImmutable($day))->modify('+' . $i . ' days')->format('Y-m-d');
                $next = self::slotsFor($cal, $area, $d, $party, $now, $operator) !== [] ? $d : null;
            }
        }

        return ['result' => 'full', 'times' => array_map(fn (string $t): string => $day . ' ' . $t, $times), 'next_day' => $next];
    }

    /**
     * The team accepts a pending request: under the area lock the seats are checked again (the hold may have run out and the
     * seats been taken; the row is read again under the lock); force skips the capacity. Result: ok | full | invalid (field 'status', reason 'state') | error.
     *
     * @return array<string, mixed>
     */
    public static function confirm(App $app, int $id, bool $force = false, string $by = 'admin', ?\DateTimeImmutable $now = null): array
    {
        $db = $app->db();
        $now ??= new \DateTimeImmutable();
        $r = self::find($db, $id); // only to find the area: the row is read again under the lock
        $area = $r === null ? null : self::area($db, (int) $r['area_id']);
        if ($r === null || $area === null) {
            return self::invalid('status', 'state');
        }
        $result = self::locked($db, (int) $area['id'], function (Db $db) use ($area, $id, $force, $now): array {
            $r = self::find($db, $id);
            if ($r === null || ($r['status'] !== 'pending' && $r['status'] !== 'expired')) {
                return self::invalid('status', 'state');
            }
            if (self::isExpired($r, $now)) {
                return self::invalid('status', 'expired');
            }
            $start = new \DateTimeImmutable((string) $r['starts_at'], $now->getTimezone());
            $duration = (int) (((new \DateTimeImmutable((string) $r['ends_at'], $now->getTimezone()))->getTimestamp() - $start->getTimestamp()) / 60);
            $existing = self::existing($db, (int) $area['id'], $start->modify('-1 day')->format('Y-m-d 00:00:00'), $start->modify('+2 days')->format('Y-m-d 00:00:00'), $id);
            if (!$force && !self::fits($existing, $start, $duration, (int) $r['party_size'], (int) $area['capacity'], $area['max_per_slot'], $now)) {
                return ['result' => 'full', 'start' => $start, 'party' => (int) $r['party_size']];
            }
            if (self::$probe !== null) {
                (self::$probe)('write');
            }
            if ($db->run("UPDATE {reservations} SET status = 'confirmed', hold_until = NULL WHERE id = ? AND status = 'pending' AND hold_until > ?", [$id, $now->format('Y-m-d H:i:s')])->rowCount() === 0) {
                return self::invalid('status', 'expired');
            }

            return ['result' => 'ok'];
        });
        if (($result['result'] ?? '') === 'full') {
            return self::full($app, $area, $result['start'], $result['party'], $now, true, $id);
        }
        if (($result['result'] ?? '') !== 'ok') {
            return $result;
        }
        $reservation = self::find($db, $id) ?? [];
        ChangeLog::write($app, $by === 'claude' ? 'claude' : 'reservations', 'confirm', self::label($area, (string) ($reservation['starts_at'] ?? $r['starts_at'])));

        return ['result' => 'ok', 'reservation' => $reservation];
    }

    /**
     * The team moves a pending or confirmed reservation to another time or party size: the validations of an entry by hand (hours and
     * days off apply, lead time, horizon and grid do not), under the area lock (the row is read again there), the seats of the
     * reservation itself not counted twice. A pending request keeps its hold, but at most until HOLD_BEFORE_START_HOURS before the new
     * start; a request whose hold has run out is expired (invalid, field status), one left with less than MIN_ANSWER_HOURS of answer
     * time cannot be moved there (invalid, field slot, reason too_soon_for_request).
     *
     * @return array<string, mixed> as create()
     */
    public static function change(App $app, int $id, string $slot, int $party, bool $force = false, ?\DateTimeImmutable $now = null): array
    {
        $db = $app->db();
        $now ??= new \DateTimeImmutable();
        $r = self::find($db, $id); // only to find the area: the row is read again under the lock
        $area = $r === null ? null : self::area($db, (int) $r['area_id']);
        if ($r === null || $area === null || !in_array($r['status'], ['pending', 'confirmed'], true)) {
            return self::invalid('status', 'state');
        }
        $start = self::slotTime(trim($slot), $now->getTimezone());
        if ($start === null) {
            return self::invalid('slot', 'format');
        }
        if (($reason = self::partyReason($area, $party, true)) !== null) {
            return self::invalid('party_size', $reason);
        }
        $day = $start->format('Y-m-d');
        if (($reason = self::timeReason(self::calendar($app, $area, $day, $day, $id), $area, $start, true, $now)) !== null) {
            return self::invalid('slot', $reason);
        }
        $duration = (int) $area['duration_min'];
        $result = self::locked($db, (int) $area['id'], function (Db $db) use ($area, $id, $start, $party, $duration, $force, $now): array {
            $r = self::find($db, $id);
            if ($r === null || !in_array($r['status'], ['pending', 'confirmed'], true)) {
                return self::invalid('status', 'state');
            }
            if (self::isExpired($r, $now)) {
                return self::invalid('status', 'expired');
            }
            $hold = null;
            if ($r['status'] === 'pending' && $r['hold_until'] !== null) {
                $limit = $start->modify('-' . self::HOLD_BEFORE_START_HOURS . ' hours')->format('Y-m-d H:i:s');
                $hold = min((string) $r['hold_until'], $limit);
                if ((new \DateTimeImmutable($hold, $now->getTimezone()))->getTimestamp() - $now->getTimestamp() < self::MIN_ANSWER_HOURS * 3600) {
                    return self::invalid('slot', 'too_soon_for_request');
                }
            }
            $existing = self::existing($db, (int) $area['id'], $start->modify('-1 day')->format('Y-m-d 00:00:00'), $start->modify('+2 days')->format('Y-m-d 00:00:00'), $id);
            if (!$force && !self::fits($existing, $start, $duration, $party, (int) $area['capacity'], $area['max_per_slot'], $now)) {
                return ['result' => 'full'];
            }
            if (self::$probe !== null) {
                (self::$probe)('write');
            }
            if ($db->run("UPDATE {reservations} SET starts_at = ?, ends_at = ?, party_size = ?, hold_until = ? WHERE id = ? AND status IN ('pending', 'confirmed')",
                [$start->format('Y-m-d H:i:s'), $start->modify('+' . $duration . ' minutes')->format('Y-m-d H:i:s'), $party, $hold, $id])->rowCount() === 0) {
                return self::invalid('status', 'state');
            }

            return ['result' => 'ok'];
        });
        if (($result['result'] ?? '') === 'full') {
            return self::full($app, $area, $start, $party, $now, true, $id);
        }
        if (($result['result'] ?? '') !== 'ok') {
            return $result;
        }
        ChangeLog::write($app, 'reservations', 'change', self::label($area, $start));

        return ['result' => 'ok', 'reservation' => self::find($db, $id) ?? []];
    }

    /** The team declines a pending request. */
    public static function decline(App $app, int $id, string $by): bool
    {
        $done = $app->db()->run("UPDATE {reservations} SET status = 'declined', hold_until = NULL, cancelled_at = NOW(), cancelled_by = ? WHERE id = ? AND status = 'pending'", [mb_substr($by, 0, 10), $id])->rowCount() > 0;

        return self::logged($app, $id, $by, 'decline', $done);
    }

    /** Cancels a pending or confirmed reservation: its seats are free at once (no lock – freeing cannot overbook). */
    public static function cancel(App $app, int $id, string $by): bool
    {
        $done = $app->db()->run("UPDATE {reservations} SET status = 'cancelled', hold_until = NULL, cancelled_at = NOW(), cancelled_by = ? WHERE id = ? AND status IN ('pending', 'confirmed')", [mb_substr($by, 0, 10), $id])->rowCount() > 0;

        return self::logged($app, $id, $by, 'cancel', $done);
    }

    /** Marks a confirmed reservation done (arrived) or did not come. */
    public static function setStatus(App $app, int $id, string $status): bool
    {
        if (!in_array($status, ['done', 'no_show'], true)) {
            return false;
        }
        $done = $app->db()->run("UPDATE {reservations} SET status = ? WHERE id = ? AND status = 'confirmed'", [$status, $id])->rowCount() > 0;

        return self::logged($app, $id, 'admin', $status, $done);
    }

    /**
     * Takes back "arrived" or "did not come": the reservation is confirmed again (the toast "Undo", a slip of the finger). No capacity check: the
     * stay is over or running and the team decides; a no-show freed the seats only for the rest of the evening.
     */
    public static function undoStatus(App $app, int $id): bool
    {
        $done = $app->db()->run("UPDATE {reservations} SET status = 'confirmed' WHERE id = ? AND status IN ('done', 'no_show')", [$id])->rowCount() > 0;

        return self::logged($app, $id, 'admin', 'undo', $done);
    }

    /** The guest takes back an open request (any time): the seats it held are free at once. */
    public static function withdraw(App $app, int $id): bool
    {
        return $app->db()->run("UPDATE {reservations} SET status = 'withdrawn', hold_until = NULL, cancelled_at = NOW(), cancelled_by = 'customer' WHERE id = ? AND status = 'pending'", [$id])->rowCount() > 0;
    }

    private static function logged(App $app, int $id, string $by, string $action, bool $done): bool
    {
        if ($done && $by !== 'customer') {
            $r = self::find($app->db(), $id);
            ChangeLog::write($app, $by === 'claude' ? 'claude' : 'reservations', $action, $r === null ? '' : trim((string) $r['area'] . ' ' . substr((string) $r['starts_at'], 0, 16)));
        }

        return $done;
    }

    /** Pending requests whose hold ran out become expired (their seats were free since the hold ended). Returns how many. */
    public static function closeExpired(Db $db, ?\DateTimeImmutable $now = null): int
    {
        return $db->run("UPDATE {reservations} SET status = 'expired' WHERE status = 'pending' AND hold_until <= " . ($now === null ? 'NOW()' : '?'), $now === null ? [] : [$now->format('Y-m-d H:i:s')])->rowCount();
    }

    /** @return array<string, mixed>|null the reservation with the name of its area */
    public static function find(Db $db, int $id): ?array
    {
        return $id > 0 ? $db->one('SELECT r.*, a.name AS area FROM {reservations} r LEFT JOIN {reservation_areas} a ON a.id = r.area_id WHERE r.id = ?', [$id]) : null;
    }

    /** The reservation of a guest's token (the cancel link). @return array<string, mixed>|null */
    public static function byToken(Db $db, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $id = $db->value('SELECT id FROM {reservations} WHERE token_hash = ? OR token_hash_old = ?', [$hash, $hash]);

        return $id === null ? null : self::find($db, (int) $id);
    }

    /**
     * A new guest link for a reservation (the restaurant accepted a request: the mail needs the link and only a hash is stored). The previous
     * link keeps working. Returns the plain token, which leaves here once, for the mail.
     */
    public static function renewToken(Db $db, int $id): string
    {
        $token = bin2hex(random_bytes(16));
        $db->run('UPDATE {reservations} SET token_hash_old = token_hash, token_hash = ? WHERE id = ?', [hash('sha256', $token), $id]);

        return $token;
    }

    /* ---------- personal data ---------- */

    /**
     * Reservations past the enquiry retention (enquiries_months): deleted, or – with enquiries_expiry = anonymise – kept as rows
     * without the person. Called by the background clean-up (Core\Notifications). Returns the count.
     */
    public static function purge(App $app): int
    {
        $s = $app->settings();
        $months = $s->int('enquiries_months');
        if ($months <= 0) {
            return 0;
        }
        if ($s->get('enquiries_expiry') === 'anonymise') {
            return $app->db()->run("UPDATE {reservations} SET name = '', email = '', phone = '', note = '', anonymised_at = NOW() WHERE anonymised_at IS NULL AND ends_at < NOW() - INTERVAL ? MONTH", [$months])->rowCount();
        }

        return $app->db()->run('DELETE FROM {reservations} WHERE ends_at < NOW() - INTERVAL ? MONTH', [$months])->rowCount();
    }

    /** Blanks the person in one reservation and keeps the row. */
    public static function anonymise(App $app, int $id): bool
    {
        $done = $app->db()->run("UPDATE {reservations} SET name = '', email = '', phone = '', note = '', anonymised_at = NOW() WHERE id = ? AND anonymised_at IS NULL", [$id])->rowCount() > 0;
        if ($done) {
            ChangeLog::write($app, 'reservations', 'anonymise');
        }

        return $done;
    }
}
