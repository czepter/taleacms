<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Personal data requests (2.14): someone writes "what do you have about me" or "delete me". The administrator enters the
 * e-mail address once and sees everything the site keeps about it, can give it to the person as a file (the right of
 * access and portability) or erase it (the right to erasure) – instead of searching enquiries, subscribers and queues
 * one by one on each site.
 *
 *  - Found: enquiries with the address as the sender or as the whole value of a field (not an address that merely contains it, and not a
 *    note that mentions it), the subscription and its pending
 *    sync to the mailing service, e-mails still in the outgoing queue, testimonial requests, bookings of appointments
 *    (3.0, Core\Booking), table reservations (Core\Reservations), the member account of the site's member login (Core\Members), and an account of the administration
 *    (shown only – accounts are removed in Users, never here).
 *  - Erasing deletes the enquiries with their attachments, the subscriber with the newsletter queue rows, the pending
 *    e-mails and the testimonial requests; when a mailing service is connected, the address is also removed there
 *    through the usual queue. A published testimonial stays – it is content the person agreed to publish; the result
 *    names it so the administrator can remove it too.
 *  - The change log and the event keep only a masked address and the counts, never the address itself.
 *  - The undo journal of Claude sessions (Core\AgentJournal) does not journal these tables; entries an older release
 *    journaled are redacted on erasure (3.3.2), so undoing a session never brings erased data back.
 */
final class PersonalData
{
    /** The address as stored: trimmed, lower case; null when it is not an e-mail address. */
    public static function normalise(string $email): ?string
    {
        $email = mb_strtolower(trim($email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
    }

    /** j***@example.com – enough to recognise a request in the log, not enough to read the address. */
    public static function mask(string $email): string
    {
        [$local, $domain] = explode('@', $email, 2) + [1 => ''];

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }

    /**
     * Does the enquiry belong to the address? The sender's address, or a field whose whole value is the address (a colleague's e-mail
     * field) – compared exactly, ignoring case and spaces. A longer address that contains it (xjane@example.com) or a note that only
     * mentions it does not belong to the person.
     *
     * @param array<string, mixed> $enquiry a row of find() with the decoded 'data'
     */
    public static function belongsTo(array $enquiry, string $email): bool
    {
        $same = static fn (mixed $value): bool => is_string($value) && mb_strtolower(trim($value)) === $email;
        if ($same($enquiry['email'] ?? '')) {
            return true;
        }
        $found = false;
        array_walk_recursive($enquiry['data'], static function (mixed $value) use ($same, &$found): void {
            $found = $found || $same($value);
        });

        return $found;
    }

    /**
     * Everything the site keeps about the address.
     *
     * @return array{enquiries: list<array<string, mixed>>, subscriber: ?array<string, mixed>, sync: list<array<string, mixed>>, mail: list<array<string, mixed>>, testimonials: list<array<string, mixed>>, bookings: list<array<string, mixed>>, reservations: list<array<string, mixed>>, member: ?array<string, mixed>, account: ?array<string, mixed>}
     */
    public static function find(Db $db, string $email): array
    {
        $like = '%' . addcslashes($email, '%_\\') . '%';
        $subscriber = $db->one('SELECT subscriber_id, email, status, source, campaign, landing_page, created_at, confirmed_at, sync, language, consent_text, consent_page, consent_form FROM {subscribers} WHERE LOWER(email) = ?', [$email]);
        try {
            $bookings = $db->all('SELECT b.id, b.public_id, b.starts_at, b.ends_at, b.name, b.email, b.phone, b.note, b.status, b.created_at, s.name AS service, p.name AS staff FROM {bookings} b LEFT JOIN {booking_services} s ON s.id = b.service_id LEFT JOIN {booking_staff} p ON p.id = b.staff_id WHERE LOWER(b.email) = ? ORDER BY b.id', [$email]);
        } catch (\Throwable) {
            $bookings = []; // before the 3.0 migration
        }

        try {
            $reservations = $db->all('SELECT r.id, r.public_id, r.starts_at, r.ends_at, r.party_size, r.name, r.email, r.phone, r.note, r.status, r.created_at, a.name AS area FROM {reservations} r LEFT JOIN {reservation_areas} a ON a.id = r.area_id WHERE LOWER(r.email) = ? ORDER BY r.id', [$email]);
        } catch (\Throwable) {
            $reservations = []; // before the reservations migration
        }

        try {
            $member = $db->one('SELECT member_id, public_id, email, name, created_at, confirmed_at, last_login_at FROM {members} WHERE email = ?', [$email]);
            if ($member !== null) {
                $member['groups'] = array_column($db->all('SELECT g.name FROM {member_group_links} l JOIN {member_groups} g ON g.group_id = l.group_id WHERE l.member_id = ? ORDER BY g.name', [(int) $member['member_id']]), 'name');
            }
        } catch (\Throwable) {
            $member = null; // before the member login migration
        }

        return [
            // the sender's address, or the address typed into a field of the form (a colleague's e-mail field): LIKE only narrows the rows, belongsTo decides
            'enquiries' => array_values(array_filter(array_map(fn (array $r): array => ['data' => json_decode((string) $r['data'], true) ?: []] + $r,
                $db->all('SELECT enquiry_id, public_id, created_at, form, page, topic, email, data, campaign, landing_page, referrer FROM {enquiries} WHERE LOWER(email) = ? OR LOWER(data) LIKE ? ORDER BY enquiry_id', [$email, $like])),
                fn (array $r): bool => self::belongsTo($r, $email))),
            'subscriber' => $subscriber,
            // `remove:N` (a removal from an earlier mailing service) is a removal to the person
            'sync' => array_map(fn (array $r): array => ['action' => explode(':', (string) $r['action'])[0]] + $r,
                $db->all('SELECT action, created_at, attempts FROM {subscription_queue} WHERE LOWER(email) = ?', [$email])),
            'mail' => $db->all('SELECT mail_id, subject, created_at, sent_at FROM {mail} WHERE LOWER(recipient) = ? ORDER BY mail_id', [$email]),
            'testimonials' => $db->all('SELECT id, enquiry_id, created_at, used_at, item_id, consent FROM {form_links} WHERE LOWER(email) = ? ORDER BY id', [$email]),
            'bookings' => $bookings,
            'reservations' => $reservations,
            'member' => $member,
            'account' => $db->one('SELECT user_id, name, email FROM {users} WHERE LOWER(email) = ?', [$email]),
        ];
    }

    /** How many records of each kind – for the screen, for Claude and for the log (no content). @return array<string, int> */
    public static function counts(array $found): array
    {
        return [
            'enquiries' => count($found['enquiries']),
            'subscriber' => $found['subscriber'] !== null ? 1 : 0,
            'sync' => count($found['sync']),
            'mail' => count($found['mail']),
            'testimonials' => count($found['testimonials']),
            'bookings' => count($found['bookings']),
            'reservations' => count($found['reservations']),
            'member' => $found['member'] !== null ? 1 : 0,
            'account' => $found['account'] !== null ? 1 : 0,
        ];
    }

    /** The file for the person: what was found, readable JSON, with the date and the site. */
    public static function export(App $app, string $email): string
    {
        $found = self::find($app->db(), $email);
        unset($found['account']['user_id'], $found['member']['member_id']);
        \Talea\Admin\ChangeLog::write($app, 'enquiries', 'personal_data_export', self::mask($email));

        return (string) json_encode(['site' => $app->settings()->get('site_name'), 'email' => $email, 'exported_at' => date('c')] + $found,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Erases what the site keeps about the address (see the class comment); returns the counts of what was removed and
     * the ids of published testimonial items that stay. The address is remembered as a fingerprint (Core\Suppression): a restore of an
     * older backup erases the person again, and `backups_kept_days` tells how long backups made before may still hold the data
     * (keptDays(): the longest a copy lives, local or off site; 0 = off-site copies are kept indefinitely).
     *
     * @return array{erased: array<string, int>, kept_testimonials: list<int>, backups_kept_days: int}
     */
    public static function erase(App $app, string $email): array
    {
        $db = $app->db();
        $found = self::find($db, $email);
        $erased = array_diff_key(self::counts($found), ['account' => 0, 'sync' => 0]);
        self::purge($db, $found, $app, $email);
        Suppression::add($db, $email, Suppression::ERASED);
        $kept = array_values(array_filter(array_map('intval', array_column($found['testimonials'], 'item_id'))));
        \Talea\Admin\ChangeLog::write($app, 'enquiries', 'personal_data_erase', self::mask($email) . ' ' . (string) json_encode($erased));
        Events::record($db, 'personal_data.erased', 'info', t('Personal data of one address were erased on request.'), $erased);

        return ['erased' => $erased, 'kept_testimonials' => $kept, 'backups_kept_days' => self::keptDays(RemoteBackup::isOn($app->settings()), $app->settings()->int('remote_backup_keep_days'))];
    }

    /**
     * How long a backup made before an erasure may still hold the data: the age limit of the backups on this server, or the retention of the
     * off-site copies when they are switched on and live longer. 0 = never deleted (the off-site retention is 0 = keep them all).
     */
    public static function keptDays(bool $offsiteOn, int $offsiteDays): int
    {
        if (!$offsiteOn) {
            return Backup::MAX_AGE_DAYS;
        }

        return $offsiteDays <= 0 ? 0 : max(Backup::MAX_AGE_DAYS, $offsiteDays);
    }

    /** The sentence that tells it, for the result of an erasure in the administration. */
    public static function keptText(int $days): string
    {
        return $days === 0
            ? t('Backups made before, including the copies kept off site, may still hold the data indefinitely; a restore of such a backup erases the person again.')
            : t('Backups made before may still hold the data for up to %d days; a restore of such a backup erases the person again.', $days);
    }

    /**
     * Erases a person again after a restore brought their data back (Core\RestoreGuard): only what was stored up to $erasedAt, never data
     * the person gave later. No mail, no change of a waiting list, no message to a mailing service – the first erasure did that.
     *
     * @return int how many records were removed
     */
    public static function eraseAgain(Db $db, string $email, string $erasedAt): int
    {
        $found = self::olderThan(self::find($db, $email), $erasedAt);
        $count = array_sum(array_diff_key(self::counts($found), ['account' => 0, 'sync' => 0]));
        if ($count > 0) {
            self::purge($db, $found, null, $email);
        }

        return $count;
    }

    /** A person who unsubscribed leaves the list again after a restore: the subscription stored up to $at goes. @return int rows removed (0 or 1) */
    public static function unsubscribeAgain(Db $db, string $email, string $at): int
    {
        $subscriber = $db->one('SELECT subscriber_id FROM {subscribers} WHERE LOWER(email) = ? AND created_at <= ?', [$email, $at]);
        if ($subscriber === null) {
            return 0;
        }
        $db->delete('newsletter_queue', ['subscriber_id' => (int) $subscriber['subscriber_id']]);
        $db->delete('subscribers', ['subscriber_id' => (int) $subscriber['subscriber_id']]);

        return 1;
    }

    /**
     * What was stored up to a moment: the records of find() that were made at or before it.
     *
     * @param array<string, mixed> $found
     * @return array<string, mixed>
     */
    private static function olderThan(array $found, string $at): array
    {
        $old = static fn (array $row): bool => (string) ($row['created_at'] ?? '') <= $at;
        foreach (['enquiries', 'sync', 'mail', 'testimonials', 'bookings', 'reservations'] as $kind) {
            $found[$kind] = array_values(array_filter($found[$kind], $old));
        }
        foreach (['subscriber', 'member'] as $kind) {
            $found[$kind] = $found[$kind] !== null && $old($found[$kind]) ? $found[$kind] : null;
        }
        $found['account'] = null; // an account of the administration is never erased here

        return $found;
    }

    /**
     * Removes the records of find() and the address from the journal of Claude sessions. With an app the follow-ups of an erasure on request run: the waiting list moves up and a mailing service
     * is told; without one (a restore erasing again) only the rows and files go.
     *
     * @param array<string, mixed> $found
     */
    private static function purge(Db $db, array $found, ?App $app, string $email): void
    {
        \Talea\Admin\Modules\Enquiries::deleteAttachments($found['enquiries'] === [] ? [] : $db->all('SELECT data FROM {enquiries} WHERE enquiry_id IN (' . implode(',', array_map('intval', array_column($found['enquiries'], 'enquiry_id'))) . ')'));
        $seats = Registrations::heldItems($db, array_map('intval', array_column($found['enquiries'], 'enquiry_id')));
        foreach (array_column($found['enquiries'], 'enquiry_id') as $id) {
            $db->delete('enquiries', ['enquiry_id' => (int) $id]);
        }
        if ($app !== null) {
            Registrations::refill($app, $seats); // their seats free: the waiting list moves up
        }
        if ($found['subscriber'] !== null) {
            if ($app !== null && (int) $found['subscriber']['status'] === 1) {
                Newsletter::enqueue($app, (string) $found['subscriber']['email'], 'remove'); // gone from the mailing service too
            }
            $db->delete('newsletter_queue', ['subscriber_id' => (int) $found['subscriber']['subscriber_id']]);
            $db->delete('subscribers', ['subscriber_id' => (int) $found['subscriber']['subscriber_id']]);
        }
        foreach (array_column($found['mail'], 'mail_id') as $id) {
            $db->delete('mail', ['mail_id' => (int) $id]);
        }
        foreach (array_column($found['testimonials'], 'id') as $id) {
            $db->delete('form_links', ['id' => (int) $id]);
        }
        foreach (array_column($found['bookings'], 'id') as $id) {
            $db->delete('bookings', ['id' => (int) $id]); // upcoming ones too – the person asked to be forgotten
        }
        foreach (array_column($found['reservations'], 'id') as $id) {
            $db->delete('reservations', ['id' => (int) $id]);
        }
        if ($found['member'] !== null) {
            $db->delete('members', ['member_id' => (int) $found['member']['member_id']]); // sessions, sign-in links and group memberships go with it
        }
        AgentJournal::forget($db, $email);
    }
}
