<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The state of an enquiry: 0 new, 1 read, 2 resolved and, since #364, 3 waiting for the customer – set by the person who answered
 * ("After replying" under the drafted reply, or MCP update_enquiry), shown as a tab of its own with the days it waits. It is still
 * open work (every count of open enquiries is "status <> 2"). The mark ends when the enquiry is resolved, moved back, sorted as
 * spam, anonymised, when the person marks "Customer answered" and when a new enquiry comes from the same address. The only writer of
 * status 3 and of `waiting_since`.
 */
final class EnquiryStatus
{
    public const int NEW = 0;
    public const int READ = 1;
    public const int RESOLVED = 2;
    public const int WAITING = 3;

    /** The names MCP uses. */
    public const array NAMES = ['new' => self::NEW, 'read' => self::READ, 'resolved' => self::RESOLVED, 'waiting' => self::WAITING];

    /**
     * Gives enquiries a state. Waiting remembers since when (an enquiry that already waits keeps its day); any other state clears it.
     *
     * @param list<int> $ids
     */
    public static function set(Db $db, array $ids, int $status): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === [] || !in_array($status, self::NAMES, true)) {
            return 0;
        }
        $in = implode(',', $ids);
        if ($status === self::WAITING) {
            // the day is assigned first: a later assignment sees the new status in MySQL, the old one elsewhere – the order keeps both right
            return $db->run('UPDATE {enquiries} SET waiting_since = CASE WHEN status = ' . self::WAITING . ' AND waiting_since IS NOT NULL THEN waiting_since ELSE ? END, status = ' . self::WAITING
                . ' WHERE enquiry_id IN (' . $in . ')', [date('Y-m-d H:i:s')])->rowCount();
        }

        return $db->run('UPDATE {enquiries} SET status = ?, waiting_since = NULL WHERE enquiry_id IN (' . $in . ')', [$status])->rowCount();
    }

    /** The customer answered, or the reason to wait is gone (spam, anonymised): back to read. @param list<int> $ids */
    public static function endWaiting(Db $db, array $ids): void
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids !== []) {
            $db->run('UPDATE {enquiries} SET status = ' . self::READ . ', waiting_since = NULL WHERE status = ' . self::WAITING . ' AND enquiry_id IN (' . implode(',', $ids) . ')');
        }
    }

    /** A new enquiry came from this address: the ones that waited for its answer are answered (the new one is the answer). */
    public static function endWaitingOfAddress(Db $db, string $email, int $except): void
    {
        if ($email !== '') {
            $db->run('UPDATE {enquiries} SET status = ' . self::READ . ', waiting_since = NULL WHERE status = ' . self::WAITING . ' AND LOWER(email) = LOWER(?) AND enquiry_id <> ?', [$email, $except]);
        }
    }

    /** Whole days since the given moment, at least 0. */
    public static function days(?string $since): int
    {
        return $since === null || $since === '' ? 0 : max(0, (int) floor((time() - (int) strtotime($since)) / 86400));
    }
}
