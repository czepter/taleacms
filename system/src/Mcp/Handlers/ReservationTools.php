<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Admin\ChangeLog;
use Talea\Core\Booking;
use Talea\Core\ReservationAreas;
use Talea\Core\ReservationDay;
use Talea\Core\ReservationFlow;
use Talea\Core\ReservationPublic;
use Talea\Core\Reservations;
use Talea\Mcp\Untrusted;

/**
 * MCP tools for table reservations (Core\Reservations, ReservationFlow, ReservationAreas): the free times of a day, the reservations
 * themselves – personal data, read only with the Reservations section and logged like bookings –, the set-up of an area (administrators),
 * an entry by hand, and the answers to open requests. Part of Mcp\Tools. They exist only while the Reservations feature is on
 * (Catalog extension `reservations`) and need the Reservations section; the answers of the core (ok | full | invalid | error) go through as they are.
 *
 * @phpstan-ignore trait.unused
 */
trait ReservationTools
{
    /** The feature and the section: reservations hold guests' personal data. $admin: the set-up is the administrator's. */
    private function requireReservations(bool $admin = false): void
    {
        if (!Reservations::isOn($this->app->settings())) {
            throw new \DomainException('Table reservations are switched off on this site. An administrator switches them on in the administration under Features (Table reservations), or with update_settings by adding "reservations" to extensions – ask the user first.');
        }
        if (!$this->app->auth()->hasModule('reservations')) {
            throw new \DomainException('Reservations are handled only by users with the Reservations section – they hold personal data of guests.');
        }
        if ($admin && !$this->app->auth()->isAdmin()) {
            throw new \DomainException('The set-up of the reservation areas is changed by administrators.');
        }
    }

    /** A day as YYYY-MM-DD, or the default. */
    private function reservationDay(mixed $value, string $default): string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? $value : $default;
    }

    /** The area an argument names (a public id), the first active one when it is left out; null when the site has none. @return array<string, mixed>|null */
    private function reservationArea(mixed $publicId, bool $activeOnly = true): ?array
    {
        $publicId = is_string($publicId) ? trim($publicId) : '';
        if ($publicId === '') {
            return ReservationPublic::area($this->app->db());
        }
        $area = ReservationAreas::find($this->app->db(), $publicId) ?? throw new \InvalidArgumentException('The area does not exist. Use reservation_availability for the areas.');
        if ($activeOnly && !$area['active']) {
            throw new \InvalidArgumentException('The area is switched off – it takes no reservations.');
        }

        return $area;
    }

    /** An area as Claude reads it: public id, its rules, its weekly hours and its days off. @param array<string, mixed> $area @return array<string, mixed> */
    private function reservationAreaOut(array $area): array
    {
        $db = $this->app->db();
        $hours = [];
        foreach (Reservations::hours($db, (int) $area['id']) as $weekday => $ranges) {
            $hours[strtolower(Booking::WEEKDAYS[$weekday])] = implode(', ', array_map(fn (array $r): string => $r[0] . '-' . $r[1], $ranges));
        }

        return ['id' => $area['public_id']] + array_diff_key($area, ['id' => 1, 'public_id' => 1])
            + ['hours' => $hours === [] ? 'the site\'s opening hours' : $hours, 'days_off' => array_map(fn (array $o): array => ['id' => $o['public_id'], 'for' => $o['area'] === null ? 'all areas' : 'this area', 'from' => $o['from'], 'to' => $o['to'], 'note' => $o['note']],
                ReservationAreas::offs($db, (string) $area['public_id']))];
    }

    /** reservation_availability */
    private function toolReservationAvailability(string $name, array $a): mixed
    {
        $this->requireReservations();
        $db = $this->app->db();
        $out = ['areas' => array_map(fn (array $area): array => $this->reservationAreaOut($area), Reservations::areas($db, false))];
        $area = $this->reservationArea($a['area'] ?? '');
        if ($area === null) {
            return $out + ['next' => 'No active area yet. An administrator creates one with save_reservation_area (name, capacity, hours), then a Table reservation element (type reservation) on a page.'];
        }
        $day = $this->reservationDay($a['date'] ?? null, date('Y-m-d'));
        $party = max(1, min(Reservations::MAX_PARTY_MANUAL, (int) ($a['party'] ?? 2)));
        $times = ReservationPublic::times($this->app, $area, $day, $party);

        return $out + ['area' => $area['public_id'], 'date' => $day, 'party' => $party,
            'day' => ReservationPublic::days($this->app, $area, $day, $day, $party)[$day] ?? 'closed',
            'times' => $times, 'free_times' => array_values(array_column(array_filter($times, fn (array $t): bool => $t['state'] === 'free'), 'time')),
            'next_free_day' => ReservationPublic::nextOpenDay($this->app, $area, $day, $party),
            'note' => 'day: open (a time is free) | full (times exist, none has seats) | soon (only times inside the lead time are left) | closed. A time is free, full or soon (inside the lead time – the team may still enter it by hand with create_reservation).'];
    }

    /** list_reservations */
    private function toolListReservations(string $name, array $a): mixed
    {
        $this->requireReservations();
        $db = $this->app->db();
        $status = (string) ($a['status'] ?? 'active');
        if (!in_array($status, ['active', 'all', 'open_requests', ...array_keys(Reservations::STATUSES)], true)) {
            // an unknown status would otherwise answer with nothing – or, passed on, with everything
            throw new \InvalidArgumentException('Unknown status "' . $status . '". Use active, all, open_requests, or one of: ' . implode(', ', array_keys(Reservations::STATUSES)) . '.');
        }
        $area = ($a['area'] ?? '') === '' ? null : $this->reservationArea($a['area'], false);
        $areaId = $area === null ? null : (string) $area['public_id'];
        $limit = max(1, min(200, (int) ($a['limit'] ?? 100)));
        $range = [];
        if ($status === 'open_requests') {
            // the requests that wait for an answer, over all days (the same list as "Open requests" in the administration)
            $rows = ReservationDay::requests($db, null, $limit);
            $rows = $areaId === null ? $rows : array_values(array_filter($rows, fn (array $r): bool => $r['area'] === $areaId));
        } else {
            $date = $this->reservationDay($a['date'] ?? null, '');
            $from = $date !== '' ? $date : $this->reservationDay($a['from'] ?? null, date('Y-m-d'));
            $to = $date !== '' ? $date : $this->reservationDay($a['to'] ?? null, date('Y-m-d', strtotime($from . ' +30 days')));
            $range = ['from' => $from, 'to' => $to];
            $rows = ReservationDay::between($db, $from, $to, $areaId, $status, (string) ($a['search'] ?? ''), $limit);
        }
        // reservations hold personal data: every read by Claude is in the change log, with how many it saw (as list_bookings)
        ChangeLog::write($this->app, 'claude', 'list_reservations', t('%d reservations read', count($rows)));

        $out = $range + ['status' => $status, 'count' => count($rows), 'reservations' => array_map(fn (array $r): array => [
            'id' => (int) $r['id'], 'area' => $r['area'], 'area_name' => $r['area_name'], 'starts_at' => substr((string) $r['starts_at'], 0, 16), 'ends_at' => substr((string) $r['ends_at'], 0, 16),
            'party_size' => (int) $r['party_size'], 'status' => $r['status'], 'answer_by' => $r['hold_until'] === null ? null : substr((string) $r['hold_until'], 0, 16), 'expired' => (bool) ($r['expired'] ?? Reservations::isExpired($r, new \DateTimeImmutable())),
            'name' => $r['name'], 'email' => $r['email'], 'phone' => $r['phone'], 'note' => $r['note'], 'source' => $r['source'], 'language' => $r['language'],
            'created_at' => substr((string) $r['created_at'], 0, 16), 'anonymised' => $r['anonymised_at'] !== null] + Untrusted::mark(['name', 'email', 'phone', 'note']), $rows)];
        if ($range !== [] && $range['from'] === $range['to']) {
            $out['summary'] = ReservationDay::summary($db, $range['from'], $areaId);
        }

        return $out + ['open_requests' => ReservationDay::openRequests($db),
            'note' => 'Personal data – use them only for what the user asks. A pending one is a request: confirm_reservation accepts it, cancel_reservation declines it (the guest is e-mailed either way, only when the user asks). create_reservation enters one taken by phone; arrived and no-show are marked in the administration.'];
    }

    /** save_reservation_area */
    private function toolSaveReservationArea(string $name, array $a): mixed
    {
        $this->requireReservations(true);
        $publicId = ($a['id'] ?? '') === '' ? null : (string) $a['id'];
        $fields = array_intersect_key($a, array_flip(['name', 'active', 'capacity', 'max_per_slot', 'slot_step_min', 'duration_min', 'min_party', 'max_party', 'confirm_from_party',
            'lead_min', 'horizon_days', 'cancel_hours', 'phone_required', 'notify', 'notify_email', 'sort_order', 'hours']));
        $result = ReservationAreas::saveArea($this->app, $fields, $publicId);
        if (($result['result'] ?? '') !== 'ok') {
            return $result;
        }
        $area = $result['area'];
        $warnings = $result['warnings'];
        $removed = [];
        foreach ((array) ($a['remove_days_off'] ?? []) as $offId) {
            if (ReservationAreas::removeOff($this->app, (string) $offId)) {
                $removed[] = (string) $offId;
            }
        }
        $added = [];
        foreach ((array) ($a['add_days_off'] ?? []) as $off) {
            $off = is_array($off) ? $off : [];
            $from = (string) ($off['from'] ?? '');
            $res = ReservationAreas::addOff($this->app, !empty($off['all_areas']) ? null : (string) $area['public_id'], $from, (string) ($off['to'] ?? ''), (string) ($off['note'] ?? ''), ($a['force'] ?? false) === true);
            if ($res['result'] === 'ok') {
                $added[] = ['id' => $res['off']['public_id'], 'from' => $res['off']['from'], 'to' => $res['off']['to'], 'reservations' => $res['reservations']];
            } elseif ($res['result'] === 'conflict') {
                // nothing was written for this day: the team cancels the reservations first, or Claude repeats the call with force
                $warnings[] = ['type' => 'day_off_conflict', 'from' => $from, 'reservations' => $res['count'], 'hint' => 'Not added: reservations fall into it. Cancel them (cancel_reservation) or inform the guests first, or repeat with force true if the user wants the day closed anyway.'];
            } else {
                $warnings[] = ['type' => 'day_off_invalid', 'from' => $from, 'field' => $res['field'], 'reason' => $res['reason']];
            }
        }
        // the area as it is now (hours and days off included)
        $area = ReservationAreas::find($this->app->db(), (string) $area['public_id']) ?? $area;

        return ['result' => 'ok', 'area' => $this->reservationAreaOut($area), 'warnings' => $warnings, 'days_off_added' => $added, 'days_off_removed' => $removed,
            'next' => $publicId === null ? 'Put a Table reservation element (type reservation) on a page – builder_schema elements ["reservation"] – and check the free times with reservation_availability.' : null];
    }

    /** The reservation an action names (the Reservations section and confirm = true), by the number the public id became. @return array<string, mixed> */
    private function reservationToAnswer(array $a, string $why): array
    {
        $this->requireReservations();
        if (($a['confirm'] ?? false) !== true) {
            throw new \InvalidArgumentException($why . ' needs confirm=true – only when the user asked for it.');
        }

        return Reservations::find($this->app->db(), (int) ($a['id'] ?? 0)) ?? throw new \InvalidArgumentException('The reservation does not exist. Use list_reservations.');
    }

    /** create_reservation */
    private function toolCreateReservation(string $name, array $a): mixed
    {
        $this->requireReservations();
        if (($a['confirm'] ?? false) !== true) {
            throw new \InvalidArgumentException('Entering a reservation needs confirm=true – only when the user asked for it (it may e-mail the guest).');
        }
        $area = $this->reservationArea($a['area'] ?? '');
        if ($area === null) {
            throw new \InvalidArgumentException('The site has no active reservation area yet (save_reservation_area).');
        }
        $source = in_array($a['source'] ?? '', ReservationFlow::OPERATOR_SOURCES, true) ? (string) $a['source'] : 'phone';
        $result = ReservationFlow::book($this->app, ['area_id' => (int) $area['id'], 'slot' => trim((string) ($a['date'] ?? '')) . ' ' . trim((string) ($a['time'] ?? '')), 'party_size' => $a['party'] ?? null,
            'name' => (string) ($a['name'] ?? ''), 'email' => (string) ($a['email'] ?? ''), 'phone' => (string) ($a['phone'] ?? ''), 'note' => (string) ($a['note'] ?? ''),
            'source' => $source, 'by' => 'claude', 'force' => ($a['force'] ?? false) === true, 'notify_guest' => ($a['notify_guest'] ?? true) !== false, 'language' => (string) ($a['language'] ?? '')]);
        if (($result['result'] ?? '') !== 'ok') {
            return $result + (($result['result'] ?? '') === 'full' ? ['hint' => 'Choose one of the times, or repeat with force true to overbook – only if the user wants it.'] : []);
        }
        $r = $result['reservation'];

        // the guest link (token) never leaves the server: it is in the mail to the guest
        return ['result' => 'ok', 'reservation' => ['id' => (int) $r['id'], 'area' => $area['public_id'], 'starts_at' => substr((string) $r['starts_at'], 0, 16), 'party_size' => (int) $r['party_size'],
            'name' => $r['name'], 'status' => $r['status'], 'guest_notified' => (string) $r['email'] !== '' && ($a['notify_guest'] ?? true) !== false]];
    }

    /** confirm_reservation */
    private function toolConfirmReservation(string $name, array $a): mixed
    {
        $r = $this->reservationToAnswer($a, 'Accepting a request');
        $result = ReservationFlow::accept($this->app, (int) $r['id'], ($a['force'] ?? false) === true, 'claude');
        if (($result['result'] ?? '') !== 'ok') {
            return $result + (($result['result'] ?? '') === 'full' ? ['hint' => 'The seats were taken meanwhile. Repeat with force true to accept anyway – only if the user wants it – or cancel_reservation to decline.'] : []);
        }

        return ['result' => 'ok', 'confirmed' => (int) $r['id'], 'guest_notified' => (string) $r['email'] !== ''];
    }

    /** cancel_reservation */
    private function toolCancelReservation(string $name, array $a): mixed
    {
        $r = $this->reservationToAnswer($a, 'Cancelling a reservation or declining a request');
        $action = (string) ($a['action'] ?? 'auto');
        if (!in_array($action, ['auto', 'cancel', 'decline'], true)) {
            throw new \InvalidArgumentException('action is auto (default), cancel or decline.');
        }
        // an open request is declined (the guest hears that nothing is reserved), a table is cancelled
        $decline = $action === 'decline' || ($action === 'auto' && $r['status'] === 'pending');
        if ($decline && $r['status'] !== 'pending') {
            throw new \DomainException('The reservation is ' . $r['status'] . ' – only an open request can be declined.');
        }
        $done = $decline ? ReservationFlow::decline($this->app, (int) $r['id'], 'claude') : ReservationFlow::cancel($this->app, (int) $r['id'], 'claude');
        if (!$done) {
            throw new \DomainException('The reservation is ' . $r['status'] . ' – only a confirmed table or an open request can be cancelled; it may have been answered meanwhile.');
        }

        return ['result' => 'ok', ($decline ? 'declined' : 'cancelled') => (int) $r['id'], 'guest_notified' => (string) $r['email'] !== ''];
    }
}
