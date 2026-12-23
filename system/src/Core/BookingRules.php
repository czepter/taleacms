<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The two rules of Core\Booking that more than one path follows: when two appointments are too close (the free times offered
 * and the acceptance of a request), and when a confirmation leaves no room for a reminder.
 */
final class BookingRules
{
    /**
     * Whether a new booking and an existing one are too close: the buffer of a service is kept free after its appointment, so
     * the existing one keeps its own after it and the new one's must fit before it.
     */
    public static function collides(\DateTimeImmutable $start, \DateTimeImmutable $end, int $bufferMin, \DateTimeImmutable $bookedStart, \DateTimeImmutable $bookedEnd, int $bookedBufferMin): bool
    {
        return $start < $bookedEnd->modify('+' . $bookedBufferMin . ' minutes') && $end->modify('+' . $bufferMin . ' minutes') > $bookedStart;
    }

    /**
     * The bookings that occupy some people around a span of time (a pending one only while its hold lasts), each with the buffer
     * of its own service as it is now (a deleted service: none). The span is widened by a day, more than any buffer.
     *
     * @param list<int> $staffIds
     * @return array<int, list<array{0: string, 1: string, 2: int}>> staff id => start, end, buffer minutes
     */
    public static function booked(Db $db, array $staffIds, string $from, string $to, int $exclude): array
    {
        $out = array_fill_keys($staffIds, []);
        $rows = $db->all('SELECT b.staff_id, b.starts_at, b.ends_at, COALESCE(s.buffer_min, 0) AS buffer_min FROM {bookings} b LEFT JOIN {booking_services} s ON s.id = b.service_id WHERE b.staff_id IN (' . implode(',', $staffIds)
            . ') AND (b.status IN (\'confirmed\', \'done\') OR (b.status = \'pending\' AND b.hold_until > NOW())) AND b.id <> ? AND b.ends_at > ? AND b.starts_at < ?',
            [$exclude, date('Y-m-d H:i:s', strtotime($from . ' -1 day')), date('Y-m-d H:i:s', strtotime($to . ' +1 day'))]);
        foreach ($rows as $b) {
            $out[(int) $b['staff_id']][] = [(string) $b['starts_at'], (string) $b['ends_at'], (int) $b['buffer_min']];
        }

        return $out;
    }

    /** Whether another booking is too close to that time of the person – the rule Booking::free() applies when a visitor books (collides()). */
    public static function occupied(Db $db, int $staffId, string $start, string $end, int $bufferMin, int $exclude): bool
    {
        [$from, $to] = [new \DateTimeImmutable($start), new \DateTimeImmutable($end)];
        foreach (self::booked($db, [$staffId], $start, $end, $exclude)[$staffId] as [$bStart, $bEnd, $bBuffer]) {
            if (self::collides($from, $to, max(0, $bufferMin), new \DateTimeImmutable($bStart), new \DateTimeImmutable($bEnd), $bBuffer)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The reminded_at of a booking being confirmed: its own start when the reminder would follow the confirmation at once, so
     * that Booking::remind() leaves it out (Booking::reminderSent() tells this marker from a sent reminder, which is always before the start).
     */
    public static function noReminder(App $app, string $start): ?string
    {
        $hours = $app->settings()->int('booking_reminder_hours');

        return $hours > 0 && $start <= date('Y-m-d H:i:s', strtotime('+' . $hours . ' hours')) ? $start : null;
    }
}
