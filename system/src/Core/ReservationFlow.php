<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Table reservations as the screens, the public flow and Claude use them: every action is the write of Core\Reservations followed by the
 * mails that belong to it, so a guest or the team gets the same answer whoever acted. The mails are sent after the locked write has
 * returned (never under the area lock) and a mail that fails is queued by Core\Mail – the write stands either way.
 * The feature flag is not checked here (screens, routes and tools do); guest links keep working with the feature off.
 */
final class ReservationFlow
{
    /** Where a reservation entered by the team came from. */
    public const array OPERATOR_SOURCES = ['manual', 'phone', 'walk_in'];

    /* ---------- creating ---------- */

    /**
     * Reserves seats (Reservations::create) and mails: a confirmed table gets the confirmation (cancel link, calendar link) and tells the team
     * (when the area's mail is on); an open request gets "request received" (withdraw link) and ALWAYS tells the team. An entry by the team
     * ('by' = admin | claude) mails the guest the confirmation when an address was typed (unless 'notify_guest' is false) and nobody else.
     * The plain token is in ['reservation']['token'] – this answer is the only place it exists.
     *
     * @param array<string, mixed> $input see Reservations::create(); 'page_path' = the page of the form (for "choose another time"), 'notify_guest' (team only)
     * @return array<string, mixed> as Reservations::create()
     */
    public static function book(App $app, array $input, ?\DateTimeImmutable $now = null): array
    {
        $operator = in_array($input['by'] ?? '', ['admin', 'claude'], true);
        if ($operator && !in_array($input['source'] ?? '', self::OPERATOR_SOURCES, true)) {
            $input['source'] = 'manual';
        }
        $result = Reservations::create($app, $input, $now);
        if (($result['result'] ?? '') !== 'ok') {
            return $result;
        }
        $r = $result['reservation'];
        $token = (string) $r['token'];
        if ($operator) {
            if ((string) $r['email'] !== '' && ($input['notify_guest'] ?? true) !== false) {
                ReservationMails::confirmation($app, $r, $token);
            }
        } elseif ($r['status'] === 'pending') {
            ReservationMails::requestReceived($app, $r, $token);
            ReservationMails::notifyTeam($app, $r, 'request');
        } else {
            ReservationMails::confirmation($app, $r, $token);
            ReservationMails::notifyTeam($app, $r, 'new');
        }

        return $result;
    }

    /* ---------- the team ---------- */

    /**
     * The team accepts an open request (Reservations::confirm) and the guest gets the confirmation with a calendar file. The guest link is
     * renewed for the mail (only a hash is stored); the link of the first mail keeps working.
     *
     * @return array<string, mixed> as Reservations::confirm()
     */
    public static function accept(App $app, int $id, bool $force = false, string $by = 'admin', ?\DateTimeImmutable $now = null): array
    {
        $result = Reservations::confirm($app, $id, $force, $by, $now);
        if (($result['result'] ?? '') === 'ok') {
            ReservationMails::withdraw($app, $id, false);
            $token = Reservations::renewToken($app->db(), $id);
            ReservationMails::accepted($app, Reservations::find($app->db(), $id) ?? $result['reservation'], $token);
        }

        return $result;
    }

    /** The team declines an open request; the guest is told that nothing is reserved. */
    public static function decline(App $app, int $id, string $by = 'admin'): bool
    {
        if (!Reservations::decline($app, $id, $by)) {
            return false;
        }
        ReservationMails::withdraw($app, $id);
        if (($r = Reservations::find($app->db(), $id)) !== null) {
            ReservationMails::declined($app, $r);
        }

        return true;
    }

    /** The team cancels a table (the guest gets the cancellation); an open request is declined instead. */
    public static function cancel(App $app, int $id, string $by = 'admin'): bool
    {
        if ((string) (Reservations::find($app->db(), $id)['status'] ?? '') === 'pending') {
            return self::decline($app, $id, $by); // never confirmed: the guest is told that nothing is reserved, not that a table was cancelled
        }
        if (!Reservations::cancel($app, $id, $by)) {
            return false;
        }
        ReservationMails::withdraw($app, $id);
        if (($r = Reservations::find($app->db(), $id)) !== null) {
            ReservationMails::cancelledByTeam($app, $r);
        }

        return true;
    }

    /* ---------- the guest, by the token of the link ---------- */

    /** The last moment a guest may cancel online: cancel_hours before the table starts (that moment still counts). Pure. */
    public static function cancelDeadline(\DateTimeImmutable $start, int $cancelHours): \DateTimeImmutable
    {
        return $start->modify('-' . max(0, $cancelHours) . ' hours');
    }

    /**
     * What the guest page shows for a link: the state (confirmed | pending | declined | expired | cancelled | withdrawn | done | no_show; an open
     * request whose hold ran out is "expired" before the job swept it), whether the table can still be cancelled online (only until
     * cancel_hours before it starts) and whether an open request can be withdrawn (any time while it is open), and what to tell a guest who is
     * too late (the phone of the business, else the site e-mail). Null for an unknown link.
     *
     * @return array{state: string, can_cancel: bool, cancel_deadline: ?string, can_withdraw: bool, contact: string, reservation: array<string, mixed>}|null
     */
    public static function state(App $app, string $token, ?\DateTimeImmutable $now = null): ?array
    {
        $now ??= new \DateTimeImmutable();
        $r = Reservations::byToken($app->db(), $token);
        if ($r === null) {
            return null;
        }
        $area = Reservations::area($app->db(), (int) $r['area_id']);
        $state = Reservations::isExpired($r, $now) ? 'expired' : (string) $r['status'];
        $deadline = $area === null ? null : self::cancelDeadline(new \DateTimeImmutable((string) $r['starts_at'], $now->getTimezone()), (int) $area['cancel_hours']);

        return ['state' => $state, 'can_cancel' => $state === 'confirmed' && $deadline !== null && $now <= $deadline, 'cancel_deadline' => $deadline?->format('Y-m-d H:i:s'),
            'can_withdraw' => $state === 'pending', 'contact' => ReservationMails::contact($app->settings()),
            'reservation' => array_diff_key($r, ['id' => 1, 'area_id' => 1, 'token_hash' => 1, 'token_hash_old' => 1, 'cancelled_by' => 1, 'source' => 1, 'anonymised_at' => 1, 'expired_notified_at' => 1])];
    }

    /**
     * The guest cancels a confirmed table: until cancel_hours before it starts (that moment included). After that: invalid, field 'cancel',
     * reason 'cancel_deadline', with 'contact' (the page shows the phone). Other answers: invalid reservation / not_found (no such link), reservation / state
     * (not a confirmed table: an open request is withdrawn, a past one cannot be cancelled). The team is told (when the area's mail is on).
     *
     * @return array<string, mixed>
     */
    public static function cancelByToken(App $app, string $token, ?\DateTimeImmutable $now = null): array
    {
        $s = self::state($app, $token, $now);
        if ($s === null) {
            return ['result' => 'invalid', 'field' => 'reservation', 'reason' => 'not_found'];
        }
        if ($s['state'] !== 'confirmed') {
            return ['result' => 'invalid', 'field' => 'reservation', 'reason' => 'state', 'state' => $s['state']];
        }
        if (!$s['can_cancel']) {
            return ['result' => 'invalid', 'field' => 'cancel', 'reason' => 'cancel_deadline', 'contact' => $s['contact']];
        }
        $id = (int) Reservations::byToken($app->db(), $token)['id'];
        if (!Reservations::cancel($app, $id, 'customer')) {
            return ['result' => 'invalid', 'field' => 'reservation', 'reason' => 'state', 'state' => 'cancelled'];
        }
        ReservationMails::withdraw($app, $id);
        if (($r = Reservations::find($app->db(), $id)) !== null) {
            ReservationMails::notifyTeam($app, $r, 'cancelled');
        }

        return ['result' => 'ok'];
    }

    /**
     * The guest takes back an open request – any time while it is open (status withdrawn). The team is told. Answers as cancelByToken().
     *
     * @return array<string, mixed>
     */
    public static function withdrawByToken(App $app, string $token, ?\DateTimeImmutable $now = null): array
    {
        $s = self::state($app, $token, $now);
        if ($s === null) {
            return ['result' => 'invalid', 'field' => 'reservation', 'reason' => 'not_found'];
        }
        if (!$s['can_withdraw']) {
            return ['result' => 'invalid', 'field' => 'reservation', 'reason' => 'state', 'state' => $s['state']];
        }
        $id = (int) Reservations::byToken($app->db(), $token)['id'];
        if (!Reservations::withdraw($app, $id)) {
            return ['result' => 'invalid', 'field' => 'reservation', 'reason' => 'state', 'state' => 'cancelled'];
        }
        ReservationMails::withdraw($app, $id);
        if (($r = Reservations::find($app->db(), $id)) !== null) {
            ReservationMails::notifyTeam($app, $r, 'withdrawn');
        }

        return ['result' => 'ok'];
    }

    /**
     * The calendar file of a confirmed (or done) reservation by its link; null for an unknown link or one that is not a table (an open request has none).
     */
    public static function ics(App $app, string $token): ?string
    {
        $r = Reservations::byToken($app->db(), $token);

        return $r === null || !in_array($r['status'], ['confirmed', 'done'], true) ? null : ReservationMails::ics($app, $r, $token);
    }

    /* ---------- the job ---------- */

    /**
     * Requests whose hold ran out become expired (Reservations::closeExpired) and each guest is told once: the marker expired_notified_at is
     * claimed with an UPDATE before the mail, so two runs at the same time or a repeated run send nothing twice. A request whose table time has
     * passed gets no mail. The mail of a request that was expired by the daily clean-up is sent here too.
     *
     * @return array{closed: int, mailed: int}
     */
    public static function closeExpired(App $app, ?\DateTimeImmutable $now = null): array
    {
        $db = $app->db();
        $now ??= new \DateTimeImmutable();
        $closed = Reservations::closeExpired($db, $now);
        $mailed = 0;
        $ids = $db->all("SELECT id FROM {reservations} WHERE status = 'expired' AND expired_notified_at IS NULL ORDER BY id LIMIT 50");
        foreach ($ids as $row) {
            $id = (int) $row['id'];
            if ($db->run('UPDATE {reservations} SET expired_notified_at = ? WHERE id = ? AND expired_notified_at IS NULL', [$now->format('Y-m-d H:i:s'), $id])->rowCount() === 0) {
                continue;
            }
            ReservationMails::withdraw($app, $id);
            $r = Reservations::find($db, $id);
            if ($r !== null && (string) $r['email'] !== '' && (string) $r['starts_at'] > $now->format('Y-m-d H:i:s')) {
                ReservationMails::expired($app, $r); // a mail that cannot be sent now is queued by Core\Mail
                $mailed++;
            }
        }

        return ['closed' => $closed, 'mailed' => $mailed];
    }

    /** The job (Core\Scheduler): requests that ran out. */
    public static function run(App $app): string
    {
        // no flag check: a request that ran out expires (and its guest is told) even while the feature is off; the guest links work then too
        $r = self::closeExpired($app);

        return 'closed ' . $r['closed'] . ', mailed ' . $r['mailed'];
    }
}
