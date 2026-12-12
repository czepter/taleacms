<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Booking requests that wait for the provider (Core\Booking answers them): which of them everyone counts as waiting, and the
 * closing of those nobody answered.
 */
final class BookingRequests
{
    /**
     * A request that waits for an answer and can still be accepted – the one condition of the menu badge, the Bookings screen
     * and Home, so their numbers agree.
     */
    public const string WAITING = "status = 'pending' AND starts_at > NOW()";

    /** How many requests wait for an answer (WAITING). */
    public static function waitingCount(Db $db): int
    {
        return (int) $db->value('SELECT COUNT(*) FROM {bookings} WHERE ' . self::WAITING);
    }

    /**
     * Requests whose time has started and are not closed yet: the day closeExpired() leaves the staff to propose other times or
     * to decline. They are not in WAITING, so the Bookings screen names them on their own.
     */
    public static function passedCount(Db $db): int
    {
        return (int) $db->value("SELECT COUNT(*) FROM {bookings} WHERE status = 'pending' AND starts_at <= NOW()");
    }

    /** The requests that wait for an answer (WAITING), the nearest appointment first. @return list<array<string, mixed>> */
    public static function waiting(Db $db, int $limit): array
    {
        return $db->all('SELECT b.*, s.name AS service, p.name AS staff FROM {bookings} b LEFT JOIN {booking_services} s ON s.id = b.service_id LEFT JOIN {booking_staff} p ON p.id = b.staff_id WHERE '
            . self::WAITING . ' ORDER BY b.starts_at, b.id LIMIT ' . max(1, $limit));
    }

    /** Whether the time of a booking has started: a request can then no longer be accepted, only declined or answered with other times. @param array<string, mixed> $booking */
    public static function timePassed(array $booking): bool
    {
        return (string) $booking['starts_at'] <= date('Y-m-d H:i:s');
    }

    /**
     * The hourly job (Booking::remind) closes requests nobody answered, silently: no e-mail to the customer, and it is no
     * refusal (status 'expired', never decline()). Closed is a request whose own time and every proposed one ended at least a
     * day ago – the day is for the staff, to propose other times or to decline it in person. One event per run.
     */
    public static function closeExpired(App $app): int
    {
        $db = $app->db();
        $dayAgo = date('Y-m-d H:i:s', strtotime('-1 day'));
        $over = "status = 'pending' AND ends_at <= ? AND NOT EXISTS (SELECT 1 FROM {booking_proposals} p WHERE p.booking_id = {bookings}.id AND p.ends_at > ?)";
        $count = 0;
        foreach ($db->all('SELECT id FROM {bookings} WHERE ' . $over . ' ORDER BY ends_at, id LIMIT 200', [$dayAgo, $dayAgo]) as $r) {
            $id = (int) $r['id'];
            $count += $db->transaction(function (Db $db) use ($id, $over, $dayAgo): int {
                $db->value('SELECT id FROM {bookings} WHERE id = ? FOR UPDATE', [$id]); // Booking::propose() takes the same lock first, so its new times count
                if ($db->run("UPDATE {bookings} SET status = 'expired', hold_until = NULL, cancelled_at = NOW() WHERE id = ? AND " . $over, [$id, $dayAgo, $dayAgo])->rowCount() === 0) {
                    return 0;
                }
                $db->delete('booking_proposals', ['booking_id' => $id]);

                return 1;
            });
        }
        if ($count > 0) {
            Events::record($db, 'booking.expired', 'info', t('Booking requests closed because their time passed without an answer: %d', $count), ['count' => $count]);
        }

        return $count;
    }
}
