<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * What the team sees of a day: the reservations of one day, how full it is, the open requests, and the answer to "Friday 19:00:
 * 60 seats, 14 taken" under the settings form. Reads only; the writes are Core\Reservations and Core\ReservationFlow.
 */
final class ReservationDay
{
    /** Statuses the day list hides with "Hide cancelled". */
    public const array INACTIVE = ['cancelled', 'declined', 'expired', 'withdrawn'];

    /** The reservations that hold seats right now, as a condition on the alias r: confirmed or done, or a request whose hold has not run out. */
    private const string HOLDING = "(r.status IN ('confirmed', 'done') OR (r.status = 'pending' AND r.hold_until > ?))";

    /** How many requests wait for an answer, over ALL days: the hold has not run out and the table is still to come. */
    public static function openRequests(Db $db, ?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        try {
            return (int) $db->value("SELECT COUNT(*) FROM {reservations} WHERE status = 'pending' AND hold_until > ? AND starts_at > ?", [$now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')]);
        } catch (\Throwable) {
            return 0; // before the migration
        }
    }

    /**
     * The requests that wait for an answer, the nearest table first (the list at the top of the day list).
     *
     * @return list<array<string, mixed>>
     */
    public static function requests(Db $db, ?\DateTimeImmutable $now = null, int $limit = 50): array
    {
        $now ??= new \DateTimeImmutable();

        return self::rows($db, "r.status = 'pending' AND r.hold_until > ? AND r.starts_at > ?", [$now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')], max(1, $limit));
    }

    /** Active reservations (holding seats) that overlap [$from, $to) ('Y-m-d H:i:s'), of one area or of all (null). */
    public static function countActive(Db $db, ?int $areaId, string $from, string $to, ?\DateTimeImmutable $now = null): int
    {
        $now ??= new \DateTimeImmutable();
        $params = [$now->format('Y-m-d H:i:s'), $to, $from];
        if ($areaId !== null) {
            $params[] = $areaId;
        }

        return (int) $db->value('SELECT COUNT(*) FROM {reservations} r WHERE ' . self::HOLDING . ' AND r.starts_at < ? AND r.ends_at > ?' . ($areaId === null ? '' : ' AND r.area_id = ?'), $params);
    }

    /**
     * The reservations of one day ('YYYY-MM-DD'), by time. $hideCancelled drops cancelled, declined, expired and withdrawn ones; $search is a part of the name.
     *
     * @return list<array<string, mixed>> the reservation row (public_id, starts_at, ends_at, party_size, name, email, phone, note, status, hold_until, source, language, created_at)
     *         with area (public id), area_name and expired (a request whose hold ran out, not yet swept)
     */
    public static function forDay(Db $db, string $date, ?string $areaPublicId = null, bool $hideCancelled = true, string $search = '', ?\DateTimeImmutable $now = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            return [];
        }
        $now ??= new \DateTimeImmutable();
        $where = ['r.starts_at >= ?', 'r.starts_at < ?'];
        $params = [$date . ' 00:00:00', (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d 00:00:00')];
        if ($areaPublicId !== null) {
            $where[] = 'a.public_id = ?';
            $params[] = $areaPublicId;
        }
        if ($hideCancelled) {
            $where[] = "r.status NOT IN ('" . implode("', '", self::INACTIVE) . "')";
        }
        if (trim($search) !== '') {
            $where[] = $db->dialect()->likeInsensitive('r.name');
            $params[] = '%' . addcslashes(trim($search), '%_\\') . '%';
        }
        $out = [];
        foreach (self::rows($db, implode(' AND ', $where), $params, 1000) as $row) {
            $row['expired'] = Reservations::isExpired($row, $now);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Reservations over a range of days (for Claude): $from and $to are days ('Y-m-d', both included), $status is 'active' (open requests, confirmed and done),
     * 'all' or one status of Reservations::STATUSES; $search is a part of the name, e-mail address or phone number. The nearest first.
     *
     * @return list<array<string, mixed>> as forDay(), with the integer 'id' too
     */
    public static function between(Db $db, string $from, string $to, ?string $areaPublicId = null, string $status = 'active', string $search = '', int $limit = 100, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $where = ['r.starts_at >= ?', 'r.starts_at < ?'];
        $params = [$from . ' 00:00:00', (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00')];
        if ($areaPublicId !== null) {
            $where[] = 'a.public_id = ?';
            $params[] = $areaPublicId;
        }
        if ($status === 'active') {
            $where[] = "r.status IN ('pending', 'confirmed', 'done')";
        } elseif ($status !== 'all') {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if (trim($search) !== '') {
            $like = $db->dialect();
            $where[] = '(' . implode(' OR ', array_map(fn (string $c): string => $like->likeInsensitive($c), ['r.name', 'r.email', 'r.phone'])) . ')';
            array_push($params, ...array_fill(0, 3, '%' . addcslashes(trim($search), '%_\\') . '%'));
        }
        $out = [];
        foreach (self::rows($db, implode(' AND ', $where), $params, max(1, min(500, $limit))) as $row) {
            $row['expired'] = Reservations::isExpired($row, $now);
            $out[] = $row;
        }

        return $out;
    }

    /**
     * How full a day is, per area: the reservations that hold seats (confirmed, done, a request still held), the guests in all of them,
     * and the busiest moment ("42 of 60 seats taken · 18 reservations": taken = peak, the seats at the same time).
     *
     * @return list<array{area: string, name: string, capacity: int, reservations: int, guests: int, taken: int}>
     */
    public static function summary(Db $db, string $date, ?string $areaPublicId = null, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $tz = $now->getTimezone();
        $areas = Reservations::areas($db, false);
        if ($areaPublicId !== null) {
            $areas = array_values(array_filter($areas, fn (array $area): bool => $area['public_id'] === $areaPublicId));
        }
        if ($areas === []) {
            return [];
        }
        $from = $date . ' 00:00:00';
        $to = (new \DateTimeImmutable($date, $tz))->modify('+1 day')->format('Y-m-d 00:00:00');
        $params = [$from, $to];
        $areaFilter = '';
        if ($areaPublicId !== null) {
            $areaFilter = ' AND area_id = ?';
            $params[] = (int) $areas[0]['id'];
        }
        $hasAny = [];
        $byArea = [];
        foreach ($db->all('SELECT area_id, starts_at, ends_at, party_size, status, hold_until FROM {reservations} WHERE starts_at >= ? AND starts_at < ?' . $areaFilter . ' ORDER BY starts_at, id', $params) as $r) {
            $areaId = (int) $r['area_id'];
            $hasAny[$areaId] = true;
            if (in_array($r['status'], ['pending', 'confirmed', 'done'], true)) {
                $byArea[$areaId][] = $r;
            }
        }
        $out = [];
        foreach ($areas as $area) {
            $areaId = (int) $area['id'];
            if (!$area['active'] && !isset($hasAny[$areaId])) {
                continue;
            }
            $rows = $byArea[$areaId] ?? [];
            $holding = array_values(array_filter($rows, fn (array $r): bool => $r['status'] !== 'pending' || ($r['hold_until'] !== null && new \DateTimeImmutable((string) $r['hold_until'], $tz) > $now)));
            $peak = 0;
            foreach ($holding as $r) {
                $peak = max($peak, Reservations::seatsTaken($holding, new \DateTimeImmutable((string) $r['starts_at'], $tz), (int) $area['duration_min'], $now));
            }
            $out[] = ['area' => (string) $area['public_id'], 'name' => (string) $area['name'], 'capacity' => (int) $area['capacity'], 'reservations' => count($holding),
                'guests' => array_sum(array_map(fn (array $r): int => (int) $r['party_size'], $holding)), 'taken' => $peak];
        }

        return $out;
    }

    /**
     * "Friday 19:00: 60 seats, 14 taken": the seats of an area, those taken for a stay that starts at the time, and what is left.
     *
     * @param array<string, mixed> $area an area row
     * @return array{capacity: int, taken: int, free: int}
     */
    public static function occupancy(Db $db, array $area, string $date, string $time, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $start = new \DateTimeImmutable($date . ' ' . $time, $now->getTimezone());
        $existing = Reservations::existing($db, (int) $area['id'], $start->modify('-1 day')->format('Y-m-d 00:00:00'), $start->modify('+2 days')->format('Y-m-d 00:00:00'));
        $taken = Reservations::seatsTaken($existing, $start, (int) $area['duration_min'], $now);

        return ['capacity' => (int) $area['capacity'], 'taken' => $taken, 'free' => max(0, (int) $area['capacity'] - $taken)];
    }

    /**
     * Upcoming days whose reservations already hold more seats than a lowered capacity: the first such moment of each day.
     *
     * @return list<array{type: string, date: string, taken: int, capacity: int}>
     */
    public static function overCapacity(Db $db, int $areaId, int $capacity, int $durationMin, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $tz = $now->getTimezone();
        $rows = $db->all("SELECT starts_at, ends_at, party_size, status, hold_until FROM {reservations} WHERE area_id = ? AND status IN ('pending', 'confirmed', 'done') AND ends_at > ? ORDER BY starts_at, id LIMIT 2000", [$areaId, $now->format('Y-m-d H:i:s')]);
        $out = [];
        foreach ($rows as $r) {
            $start = new \DateTimeImmutable((string) $r['starts_at'], $tz);
            $day = $start->format('Y-m-d');
            if (isset($out[$day])) {
                continue;
            }
            $taken = Reservations::seatsTaken($rows, $start, $durationMin, $now);
            if ($taken > $capacity) {
                $out[$day] = ['type' => 'capacity_below_existing', 'date' => $day, 'taken' => $taken, 'capacity' => $capacity];
            }
        }

        return array_values($out);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(Db $db, string $where, array $params, int $limit): array
    {
        $rows = $db->all('SELECT r.id, r.public_id, r.starts_at, r.ends_at, r.party_size, r.name, r.email, r.phone, r.note, r.status, r.hold_until, r.source, r.language, r.cancelled_by, r.created_at, r.anonymised_at, '
            . 'a.public_id AS area, a.name AS area_name FROM {reservations} r LEFT JOIN {reservation_areas} a ON a.id = r.area_id WHERE ' . $where . ' ORDER BY r.starts_at, r.id LIMIT ' . $limit, $params);

        return array_map(fn (array $r): array => ['id' => (int) $r['id'], 'party_size' => (int) $r['party_size']] + $r, $rows);
    }
}
