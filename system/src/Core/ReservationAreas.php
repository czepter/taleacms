<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Admin\ChangeLog;

/**
 * The set-up of table reservations: areas with their rules, their hours per weekday (several shifts) and the days off.
 * Every write validates, applies the defaults of a new area and answers like Core\Reservations:
 *  ['result' => 'ok', 'area' => row, 'warnings' => [...]] or ['result' => 'invalid', 'field' => …, 'reason' => …].
 * The core does not check the feature flag; the screens, the routes and Claude's tools do.
 */
final class ReservationAreas
{
    /** What a new area gets for a field that is not given (the defaults of the product; the table's own defaults differ). */
    public const array DEFAULTS = ['capacity' => 20, 'max_per_slot' => null, 'slot_step_min' => 30, 'duration_min' => 90, 'min_party' => 1, 'max_party' => 12, 'confirm_from_party' => 7,
        'lead_min' => 60, 'horizon_days' => 60, 'cancel_hours' => 1, 'phone_required' => false, 'notify' => true, 'notify_email' => null, 'active' => true, 'sort_order' => 0];

    /** The grids an area offers (minutes between two start times). */
    public const array STEPS = [15, 30, 60];

    /** The way an area reads: the row of its public id, or null. @return array<string, mixed>|null */
    public static function find(Db $db, string $publicId): ?array
    {
        $row = $db->byPublicId('reservation_areas', $publicId);

        return $row === null ? null : Reservations::areaRow($row);
    }

    /**
     * Creates an area ($publicId null) or changes one. A field that is not given is the default (new) or stays (change); an empty
     * max_per_slot / confirm_from_party means "no limit" / "never a request". The weekly hours may go along as 'hours'
     * (see saveHours()). Warnings: 'capacity_below_existing' (date, taken, capacity) for upcoming days that already hold more seats than the new capacity.
     *
     * @param array<string, mixed> $input name, active, capacity, max_per_slot, slot_step_min, duration_min, min_party, max_party, confirm_from_party, lead_min, horizon_days, cancel_hours, phone_required, notify, notify_email, sort_order, hours
     * @return array<string, mixed>
     */
    public static function saveArea(App $app, array $input, ?string $publicId = null): array
    {
        $db = $app->db();
        $current = $publicId === null ? null : self::find($db, $publicId);
        if ($publicId !== null && $current === null) {
            return self::invalid('area', 'unknown');
        }
        $checked = self::normalize($input, $current);
        if (isset($checked['result'])) {
            return $checked;
        }
        $row = $checked['row'];
        $name = $row['name'];
        $week = $checked['week'];
        $warnings = [];
        if ($current === null) {
            $id = $db->insert('reservation_areas', $row);
        } else {
            $id = (int) $current['id'];
            $db->update('reservation_areas', $row, ['id' => $id]);
            if ($row['capacity'] < (int) $current['capacity']) {
                $warnings = ReservationDay::overCapacity($db, $id, $row['capacity'], $row['duration_min']);
            }
        }
        if ($week !== null) {
            self::writeHours($db, $id, $week);
        }
        ChangeLog::write($app, 'reservations', $current === null ? 'area_create' : 'area_update', $name);
        \Talea\Front\Cache::clear();

        return ['result' => 'ok', 'area' => Reservations::area($db, $id), 'warnings' => $warnings];
    }

    /**
     * The checked columns of an area from what a person, Claude or an archive gives: a field that is not given is the default (a new area,
     * $current null) or stays. Pure; the import of an archive uses it too.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $current
     * @return array<string, mixed> ['row' => columns, 'week' => weekly hours or null when not given] or ['result' => 'invalid', 'field' => …, 'reason' => …]
     */
    public static function normalize(array $input, ?array $current = null): array
    {
        $get = fn (string $key): mixed => array_key_exists($key, $input) ? $input[$key] : ($current !== null && array_key_exists($key, $current) ? $current[$key] : (self::DEFAULTS[$key] ?? null));
        $name = mb_substr(trim(strip_tags((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $get('name')))), 0, 150);
        if ($name === '') {
            return self::invalid('name', 'required');
        }
        $numbers = [];
        foreach (['capacity' => [1, 5000], 'duration_min' => [15, 720], 'min_party' => [1, 500], 'max_party' => [1, 500], 'lead_min' => [0, 60 * 24 * 30],
            'horizon_days' => [0, 730], 'cancel_hours' => [0, 720], 'sort_order' => [-100000, 100000]] as $key => [$min, $max]) {
            $v = $get($key);
            if (!is_numeric($v) || (int) $v != $v || (int) $v < $min || (int) $v > $max) {
                return self::invalid($key, is_numeric($v) && (int) $v == $v ? 'range' : 'format');
            }
            $numbers[$key] = (int) $v;
        }
        $nullable = [];
        foreach (['max_per_slot' => [1, 1000], 'confirm_from_party' => [2, 500]] as $key => [$min, $max]) {
            $v = $get($key);
            if ($key === 'confirm_from_party' && $current === null && !array_key_exists($key, $input) && (int) $v > $numbers['max_party']) {
                $v = null; // the default of 7 people does not apply to an area that takes fewer online
            }
            if ($v === null || $v === '') {
                $nullable[$key] = null;
                continue;
            }
            if (!is_numeric($v) || (int) $v != $v || (int) $v < $min || (int) $v > $max) {
                return self::invalid($key, is_numeric($v) && (int) $v == $v ? 'range' : 'format');
            }
            $nullable[$key] = (int) $v;
        }
        $step = $get('slot_step_min');
        if (!is_numeric($step) || !in_array((int) $step, self::STEPS, true)) {
            return self::invalid('slot_step_min', 'choice');
        }
        if ($numbers['min_party'] > $numbers['max_party']) {
            return self::invalid('min_party', 'above_max_party');
        }
        if ($nullable['confirm_from_party'] !== null && ($nullable['confirm_from_party'] > $numbers['max_party'] || $nullable['confirm_from_party'] < $numbers['min_party'])) {
            return self::invalid('confirm_from_party', 'range'); // above the online maximum it would never apply
        }
        $email = trim((string) ($get('notify_email') ?? ''));
        if ($email !== '' && (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190)) {
            return self::invalid('notify_email', 'format');
        }
        $week = null;
        if (array_key_exists('hours', $input)) {
            $week = is_array($input['hours']) ? self::parseWeek($input['hours']) : 'format';
            if (is_string($week)) {
                return self::invalid('hours', $week);
            }
        }
        $row = $numbers + $nullable + ['name' => $name, 'slot_step_min' => (int) $step, 'phone_required' => self::flag($get('phone_required')), 'notify' => self::flag($get('notify')),
            'active' => self::flag($get('active')), 'notify_email' => $email === '' ? null : $email];

        return ['row' => $row, 'week' => $week];
    }

    /**
     * Removes an area that has no reservation; one that has any is switched off instead (its reservations and links keep working).
     *
     * @return array<string, mixed> ['result' => 'ok', 'action' => 'deleted' | 'deactivated'] or invalid (area, unknown)
     */
    public static function deleteArea(App $app, string $publicId): array
    {
        $db = $app->db();
        $area = self::find($db, $publicId);
        if ($area === null) {
            return self::invalid('area', 'unknown');
        }
        $id = (int) $area['id'];
        if ((int) $db->value('SELECT COUNT(*) FROM {reservations} WHERE area_id = ?', [$id]) > 0) {
            $db->update('reservation_areas', ['active' => 0], ['id' => $id]);
            ChangeLog::write($app, 'reservations', 'area_deactivate', (string) $area['name']);
            $action = 'deactivated';
        } else {
            self::atomic($db, function (Db $db) use ($id): void {
                $db->delete('reservation_off', ['area_id' => $id]);
                $db->delete('reservation_hours', ['area_id' => $id]);
                $db->delete('reservation_areas', ['id' => $id]);
            });
            ChangeLog::write($app, 'reservations', 'area_delete', (string) $area['name']);
            $action = 'deleted';
        }
        \Talea\Front\Cache::clear();

        return ['result' => 'ok', 'action' => $action];
    }

    /* ---------- hours ---------- */

    /**
     * Replaces the weekly hours of an area. $week: weekday (1 = Monday … 7 = Sunday, or an English name) => shifts, each "17:00-22:00"
     * (a text may hold several: "11:30-14:30, 17-22"), or a list of [from, to] pairs. A day without shifts is closed; no hours at all = the site's hours apply.
     *
     * @param array<int|string, mixed> $week
     * @return array<string, mixed>
     */
    public static function saveHours(App $app, string $publicId, array $week): array
    {
        $area = self::find($app->db(), $publicId);
        if ($area === null) {
            return self::invalid('area', 'unknown');
        }
        $parsed = self::parseWeek($week);
        if (is_string($parsed)) {
            return self::invalid('hours', $parsed);
        }
        self::writeHours($app->db(), (int) $area['id'], $parsed);
        ChangeLog::write($app, 'reservations', 'hours', (string) $area['name']);
        \Talea\Front\Cache::clear();

        return ['result' => 'ok', 'hours' => Reservations::hours($app->db(), (int) $area['id'])];
    }

    /**
     * @param array<int|string, mixed> $week
     * @return array<int, list<array{0: string, 1: string}>>|string the checked hours, or the reason: format | order | overlap
     */
    private static function parseWeek(array $week): array|string
    {
        $names = array_map('strtolower', Booking::WEEKDAYS);
        $out = [];
        foreach ($week as $day => $shifts) {
            $weekday = is_int($day) || ctype_digit((string) $day) ? (int) $day : (int) array_search(strtolower((string) $day), $names, true);
            if ($weekday < 1 || $weekday > 7) {
                return 'format';
            }
            if (is_string($shifts)) {
                $shifts = Hours::parseRanges($shifts);
            }
            if (!is_array($shifts)) {
                return 'format';
            }
            $ranges = [];
            foreach ($shifts as $shift) {
                if (is_string($shift)) {
                    $shift = Hours::parseRanges($shift);
                    $shift = is_array($shift) && count($shift) === 1 ? $shift[0] : null;
                }
                if (!is_array($shift) || count($shift) !== 2 || !isset($shift[0], $shift[1])) {
                    return 'format';
                }
                $pair = Hours::parseRanges((string) $shift[0] . '-' . (string) $shift[1]);
                if ($pair === null || count($pair) !== 1) {
                    return 'format';
                }
                [$from, $to] = $pair[0];
                if ($to > '24:00') {
                    return 'format';
                }
                if (Hours::extent($from, $to) === null) {
                    return 'order'; // a night ("18:00-02:00") and a closing at midnight ("18:00-00:00") are hours; "17-9" and "9-9" are none
                }
                $ranges[] = [$from, $to === '00:00' ? '24:00' : $to];
            }
            usort($ranges, fn (array $a, array $b): int => strcmp($a[0], $b[0]));
            foreach ($ranges as $i => $r) {
                if ($i > 0 && Hours::minutes($r[0]) < (Hours::extent(...$ranges[$i - 1])[1] ?? 0)) {
                    return 'overlap';
                }
            }
            if ($ranges !== []) {
                $out[$weekday] = $ranges;
            }
        }
        ksort($out);

        return $out;
    }

    /** @param array<int, list<array{0: string, 1: string}>> $week */
    private static function writeHours(Db $db, int $areaId, array $week): void
    {
        self::atomic($db, function (Db $db) use ($areaId, $week): void {
            $db->delete('reservation_hours', ['area_id' => $areaId]);
            foreach ($week as $weekday => $ranges) {
                foreach ($ranges as [$from, $to]) {
                    $db->insert('reservation_hours', ['area_id' => $areaId, 'weekday' => $weekday, 'time_from' => $from, 'time_to' => $to]);
                }
            }
        });
    }

    /* ---------- days off ---------- */

    /**
     * Adds a day off: for one area, or for all ($areaPublicId null). From "YYYY-MM-DD" or "YYYY-MM-DD HH:MM" to the same (empty = the
     * whole day of the start). When active reservations fall into it and $force is false nothing is written and the answer is
     * ['result' => 'conflict', 'count' => n]: the team cancels them first or informs the guests, or adds the day anyway.
     *
     * @return array<string, mixed> ['result' => 'ok', 'off' => ['public_id' => …, 'from' => …, 'to' => …]] | conflict | invalid (area | range)
     */
    public static function addOff(App $app, ?string $areaPublicId, string $from, string $to, string $note = '', bool $force = false): array
    {
        $db = $app->db();
        $area = null;
        if ($areaPublicId !== null) {
            $area = self::find($db, $areaPublicId);
            if ($area === null) {
                return self::invalid('area', 'unknown');
            }
        }
        $range = Booking::offRange(substr(trim($from), 0, 16), substr(trim($to), 0, 16));
        if ($range === null) {
            return self::invalid('range', 'format');
        }
        $count = ReservationDay::countActive($db, $area === null ? null : (int) $area['id'], $range[0], $range[1]);
        if ($count > 0 && !$force) {
            return ['result' => 'conflict', 'count' => $count];
        }
        $id = $db->insert('reservation_off', ['area_id' => $area === null ? null : (int) $area['id'], 'off_from' => $range[0], 'off_to' => $range[1], 'note' => mb_substr(trim(strip_tags($note)), 0, 150)]);
        ChangeLog::write($app, 'reservations', 'off_create', trim((string) ($area['name'] ?? '') . ' ' . $range[0] . ' – ' . $range[1]));
        \Talea\Front\Cache::clear();

        return ['result' => 'ok', 'off' => ['public_id' => $db->publicId('reservation_off', $id), 'from' => $range[0], 'to' => $range[1]], 'reservations' => $count];
    }

    public static function removeOff(App $app, string $publicId): bool
    {
        $row = $app->db()->byPublicId('reservation_off', $publicId);
        if ($row === null || $app->db()->delete('reservation_off', ['id' => (int) $row['id']]) === 0) {
            return false;
        }
        ChangeLog::write($app, 'reservations', 'off_delete', substr((string) $row['off_from'], 0, 16));
        \Talea\Front\Cache::clear();

        return true;
    }

    /**
     * The days off of an area and of all areas, the nearest first.
     *
     * @return list<array{public_id: string, area: ?string, from: string, to: string, note: string}> area = its public id, null = all areas
     */
    public static function offs(Db $db, ?string $areaPublicId = null, bool $pastToo = false): array
    {
        $where = [];
        $params = [];
        if ($areaPublicId !== null) {
            $where[] = '(o.area_id IS NULL OR a.public_id = ?)';
            $params[] = $areaPublicId;
        }
        if (!$pastToo) {
            $where[] = 'o.off_to >= NOW()';
        }

        return array_map(fn (array $r): array => ['public_id' => (string) $r['public_id'], 'area' => $r['area'] === null ? null : (string) $r['area'], 'from' => (string) $r['off_from'], 'to' => (string) $r['off_to'], 'note' => (string) $r['note']],
            $db->all('SELECT o.public_id, o.off_from, o.off_to, o.note, a.public_id AS area FROM {reservation_off} o LEFT JOIN {reservation_areas} a ON a.id = o.area_id'
                . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY o.off_from, o.id LIMIT 500', $params));
    }

    /* ---------- helpers ---------- */

    /** In one transaction (inside the caller's, when it has one). */
    private static function atomic(Db $db, callable $fn): void
    {
        $db->pdo()->inTransaction() ? $fn($db) : $db->transaction($fn);
    }

    private static function flag(mixed $v): int
    {
        return $v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'true' || $v === 'yes' ? 1 : 0;
    }

    private static function invalid(string $field, string $reason): array
    {
        return ['result' => 'invalid', 'field' => $field, 'reason' => $reason];
    }
}
