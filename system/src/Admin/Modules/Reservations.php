<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Core\Booking;
use Talea\Core\BookingRules;
use Talea\Core\Hours;
use Talea\Core\ReservationAreas;
use Talea\Core\ReservationDay;
use Talea\Core\ReservationFlow;
use Talea\Core\Reservations as Tables;
use Talea\Core\Response;

/**
 * Table reservations (Core\Reservations, ReservationFlow): the day list with the open requests, a reservation entered by hand
 * (phone, walk-in) with the overbook warning, and – for administrators – the set-up: areas with their rules and hours and the days
 * off. Every write goes through Core\ReservationFlow / ReservationAreas (the same code the public flow and Claude use).
 *
 * Reservations hold personal data: a user needs the permission for this section (like Bookings). The set-up is the administrator's.
 */
final class Reservations extends Module
{
    public const string IDENT = 'reservations';
    public const string NAME = 'Reservations';
    public const string GROUP = 'Enquiries';
    public const string ICON = 'booking';
    public const string TABLE = 'reservations';
    public const string EXTENSION = 'reservations';

    /** A note that names an allergy or an intolerance is marked in the list (a word match, never a promise). */
    private const string ALLERGY = '/allerg|intoleran|gluten|lact?ose|laktose|nuss|\bnuts?\b|peanut|celiac|coeliac|z[öo]liak|shellfish/iu';

    /** Seconds the "Marked as no-show" notice stays (image/admin.js). */
    private const int UNDO_MS = 8000;

    /* ---------- the day list ---------- */

    protected function actionList(): Response
    {
        $date = $this->dateParam();
        $area = $this->areaFilter();
        $hide = $this->request->get('hide') !== '0';
        $search = $this->request->get('search');
        $now = new \DateTimeImmutable();
        $areas = Tables::areas($this->db);

        return $this->view('day', 'Reservations', ['date' => $date, 'today' => $now->format('Y-m-d'), 'area' => $area, 'hide' => $hide, 'search' => $search, 'areas' => $areas,
            'summary' => ReservationDay::summary($this->db, $date, $area === '' ? null : $area),
            'rows' => ReservationDay::forDay($this->db, $date, $area === '' ? null : $area, $hide, $search),
            'open' => ReservationDay::openRequests($this->db), 'undo' => $this->undoRow(), 'isAdmin' => $this->app->auth()->isAdmin(), 'multi' => count($areas) > 1]);
    }

    /** The requests that wait for an answer, over all days. */
    protected function actionRequests(): Response
    {
        return $this->view('requests', 'Open requests', ['rows' => ReservationDay::requests($this->db, null, 200), 'multi' => count(Tables::areas($this->db)) > 1]);
    }

    /** The no-show the notice offers to take back: only one that is still a no-show. @return array<string, mixed>|null */
    private function undoRow(): ?array
    {
        $id = $this->idParam('undo');
        $row = $id > 0 ? Tables::find($this->db, $id) : null;

        return $row !== null && in_array($row['status'], ['no_show', 'done'], true) ? $row : null;
    }

    private function dateParam(): string
    {
        $value = $this->request->post('date') !== '' ? $this->request->post('date') : $this->request->get('date');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false && date('Y-m-d', (int) strtotime($value)) === $value ? $value : date('Y-m-d');
    }

    /** The area filter of the list: a public id of an existing area, or ''. */
    private function areaFilter(): string
    {
        $value = $this->request->post('area') !== '' ? $this->request->post('area') : $this->request->get('area');

        return $value !== '' && ReservationAreas::find($this->db, $value) !== null ? $value : '';
    }

    /** Where an action returns to: the day with the filters the form carried. @param array<string, scalar> $extra @return array<string, scalar> */
    private function returnParams(string $date, array $extra = []): array
    {
        return array_filter(['date' => $date, 'area' => $this->areaFilter(), 'search' => $this->request->post('search'), 'hide' => $this->request->post('hide') === '0' ? '0' : ''] + $extra, fn ($v): bool => $v !== '');
    }

    /** The reservation of the id parameter on a POST, or null (a request that is gone, or a GET). @return array<string, mixed>|null */
    private function target(): ?array
    {
        $id = $this->request->isPost() ? $this->idParam() : 0;

        return $id > 0 ? Tables::find($this->db, $id) : null;
    }

    private function gone(string $date): Response
    {
        return $this->back('This reservation can no longer be changed. The list was refreshed.', '', $this->returnParams($date), 'error');
    }

    /* ---------- what the team does with one reservation ---------- */

    protected function actionArrived(): Response
    {
        return $this->mark('done');
    }

    protected function actionNoShow(): Response
    {
        return $this->mark('no_show');
    }

    private function mark(string $status): Response
    {
        $r = $this->target();
        $date = $this->dateParam();
        if ($r === null || !Tables::setStatus($this->app, (int) $r['id'], $status)) {
            return $this->gone($date);
        }

        // the list shows "Marked as no-show." / "Marked as arrived." with an Undo button (a slip of the finger)
        return $this->back('', '', $this->returnParams($date, ['undo' => (string) $r['public_id']]));
    }

    protected function actionUndo(): Response
    {
        $r = $this->target();
        $date = $this->dateParam();

        return $r !== null && Tables::undoStatus($this->app, (int) $r['id']) ? $this->back('The reservation is confirmed again.', '', $this->returnParams($date)) : $this->gone($date);
    }

    protected function actionCancel(): Response
    {
        $r = $this->target();
        $date = $this->dateParam();
        if ($r === null || !ReservationFlow::cancel($this->app, (int) $r['id'])) {
            return $this->gone($date);
        }

        return $this->back((string) $r['email'] !== '' ? t('The reservation of %s is cancelled. The guest got an e-mail.', (string) $r['name']) : t('The reservation of %s is cancelled.', (string) $r['name']), '', $this->returnParams($date));
    }

    protected function actionDecline(): Response
    {
        $r = $this->target();
        $date = $this->dateParam();
        if ($r === null || !ReservationFlow::decline($this->app, (int) $r['id'])) {
            return $this->back('This request is no longer open. The list was refreshed.', $this->request->post('from') === 'requests' ? 'requests' : '', $this->request->post('from') === 'requests' ? [] : $this->returnParams($date), 'error');
        }

        return $this->back(t('The request of %s is declined.', (string) $r['name']), $this->request->post('from') === 'requests' ? 'requests' : '', $this->request->post('from') === 'requests' ? [] : $this->returnParams($date));
    }

    /** Accepts an open request; with no seats left the person is asked once more (the same form with force). */
    protected function actionAccept(): Response
    {
        $r = $this->target();
        $date = $this->dateParam();
        $from = $this->request->post('from') === 'requests';
        $home = fn (string $text, string $type = 'ok'): Response => $this->back($text, $from ? 'requests' : '', $from ? [] : $this->returnParams($date), $type);
        if ($r === null) {
            return $home('This request is no longer open. The list was refreshed.', 'error');
        }
        $result = ReservationFlow::accept($this->app, (int) $r['id'], $this->request->postBool('force'));
        switch ($result['result'] ?? '') {
            case 'ok':
                return $home((string) $r['email'] !== '' ? t('Accepted. %s gets the confirmation by e-mail.', (string) $r['name']) : t('Accepted.'));
            case 'full':
                $start = (string) $r['starts_at'];

                return $this->view('overbook', 'Accept the request', ['r' => $r, 'warning' => $this->overbookText($r, substr($start, 0, 10), substr($start, 11, 5), (int) $r['party_size'], (int) $r['id']),
                    'action' => $this->url('accept'), 'fields' => ['id' => $r['public_id'], 'date' => $date, 'from' => $from ? 'requests' : '', 'area' => $this->areaFilter(), 'force' => '1'], 'button' => t('Accept anyway'),
                    'back' => $from ? $this->url('requests') : $this->url('', $this->returnParams($date))]);
            case 'invalid':
                return $home(($result['reason'] ?? '') === 'expired' ? 'The time to answer this request has run out.' : 'This request is no longer open. The list was refreshed.', 'error');
            default:
                return $home('The request could not be accepted. Try again.', 'error');
        }
    }

    /* ---------- a reservation by hand ---------- */

    protected function actionNew(): Response
    {
        return $this->entryForm(['date' => $this->dateParam(), 'time' => '', 'party' => '2', 'area' => $this->areaFilter(), 'name' => '', 'email' => '', 'phone' => '', 'note' => '', 'source' => 'phone']);
    }

    /** @param array<string, string> $old @param array{warning?: string, error?: string, times?: list<string>} $answer */
    private function entryForm(array $old, array $answer = [], ?array $reservation = null): Response
    {
        return $this->view('form', $reservation === null ? 'Add reservation' : 'Edit reservation', ['old' => $old, 'areas' => Tables::areas($this->db), 'r' => $reservation, 'warning' => $answer['warning'] ?? '',
            'error' => $answer['error'] ?? '', 'times' => $answer['times'] ?? [], 'sources' => ['phone' => 'By phone', 'walk_in' => 'Walk-in', 'manual' => 'Entered by hand']]);
    }

    protected function actionCreate(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        $r = $this->request;
        $area = ReservationAreas::find($this->db, $r->post('area'));
        $old = ['date' => $r->post('date'), 'time' => $r->post('time'), 'party' => $r->post('party'), 'area' => $r->post('area'), 'name' => $r->post('name'), 'email' => $r->post('email'), 'phone' => $r->post('phone'),
            'note' => $r->post('note'), 'source' => $r->post('source')];
        $result = ReservationFlow::book($this->app, ['area_id' => (int) ($area['id'] ?? 0), 'slot' => $old['date'] . ' ' . $old['time'], 'party_size' => $old['party'], 'name' => $old['name'], 'email' => $old['email'],
            'phone' => $old['phone'], 'note' => $old['note'], 'source' => $old['source'], 'by' => 'admin', 'force' => $r->postBool('force')]);
        if (($result['result'] ?? '') === 'ok') {
            $booked = $result['reservation'];

            return $this->back((string) $booked['email'] !== '' ? 'The reservation is saved and the guest got the confirmation by e-mail.' : 'The reservation is saved.', '', ['date' => substr((string) $booked['starts_at'], 0, 10)]);
        }

        return $this->entryForm($old, $this->answer($result, $area, $old['date'], $old['time'], (int) $old['party']));
    }

    protected function actionEdit(): Response
    {
        $r = Tables::find($this->db, $this->idParam());
        if ($r === null || !in_array($r['status'], ['pending', 'confirmed'], true)) {
            return $this->error('The reservation does not exist.', 404);
        }

        return $this->entryForm(['date' => substr((string) $r['starts_at'], 0, 10), 'time' => substr((string) $r['starts_at'], 11, 5), 'party' => (string) $r['party_size']], [], $r);
    }

    /** Moves a reservation to another time or party size (Core\Reservations::change). */
    protected function actionUpdate(): Response
    {
        $r = $this->target();
        if ($r === null || !in_array($r['status'], ['pending', 'confirmed'], true)) {
            return $this->gone($this->dateParam());
        }
        $old = ['date' => $this->request->post('date'), 'time' => $this->request->post('time'), 'party' => $this->request->post('party')];
        $result = Tables::change($this->app, (int) $r['id'], $old['date'] . ' ' . $old['time'], $this->request->postInt('party'), $this->request->postBool('force'));
        if (($result['result'] ?? '') === 'ok') {
            return $this->back('Saved.', '', ['date' => $old['date']]);
        }

        return $this->entryForm($old, $this->answer($result, Tables::area($this->db, (int) $r['area_id']), $old['date'], $old['time'], (int) $old['party'], $r), $r);
    }

    /**
     * What a refused save shows: the overbook warning ("At 19:00 40 of 60 seats are taken…") with the free times nearby, or the reason.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed>|null $area
     * @param array<string, mixed>|null $own the reservation that moves (its own seats do not count twice)
     * @return array{warning?: string, error?: string, times?: list<string>}
     */
    private function answer(array $result, ?array $area, string $date, string $time, int $party, ?array $own = null): array
    {
        if (($result['result'] ?? '') === 'full' && $area !== null) {
            return ['warning' => $this->overbookText($own === null ? ['area_id' => $area['id']] : $own, $date, $time, $party, (int) ($own['id'] ?? 0)),
                'times' => array_map(fn (string $slot): string => substr($slot, 11, 5), (array) ($result['times'] ?? []))];
        }

        return ['error' => $this->problem((string) ($result['field'] ?? ''), (string) ($result['reason'] ?? ($result['result'] ?? '')))];
    }

    /**
     * "At 19:00 40 of 60 seats are taken. With this reservation it would be 44. Enter it anyway?" from the real figures: the seats taken
     * at that time without the reservation itself, and its party on top.
     *
     * @param array<string, mixed> $r a reservation row (its area), or ['area_id' => …]
     */
    private function overbookText(array $r, string $date, string $time, int $party, int $exclude = 0): string
    {
        $area = Tables::area($this->db, (int) $r['area_id']);
        if ($area === null) {
            return t('There are not enough free seats at this time. Enter it anyway?');
        }
        $occupancy = ReservationDay::occupancy($this->db, $area, $date, $time);
        $taken = $occupancy['taken'];
        $own = $exclude > 0 ? Tables::find($this->db, $exclude) : null;
        if ($own !== null && in_array($own['status'], ['pending', 'confirmed', 'done'], true) && (string) $own['starts_at'] < date('Y-m-d H:i:s', strtotime($date . ' ' . $time . ' +' . $area['duration_min'] . ' minutes')) && (string) $own['ends_at'] > $date . ' ' . $time . ':00') {
            $taken = max(0, $taken - (int) $own['party_size']);
        }

        return t('At %s %d of %d seats are taken. With this reservation it would be %d. Enter it anyway?', $time, $taken, $occupancy['capacity'], $taken + $party);
    }

    /** The sentence for a refused entry (field and reason of the core's answer). */
    private function problem(string $field, string $reason): string
    {
        return match (true) {
            $field === 'name' => t('Enter the name of the guest.'),
            $field === 'email' => t('Enter a valid e-mail address, or leave it empty.'),
            $field === 'phone' => t('Enter a valid phone number, or leave it empty.'),
            $field === 'area' => t('Choose an area.'),
            $field === 'party_size' => t('The party size is not allowed for this area.'),
            $field === 'slot' && $reason === 'format' => t('Enter the day as YYYY-MM-DD and the time as HH:MM.'),
            $field === 'slot' && $reason === 'closed' => t('We are closed at this time.'),
            $field === 'slot' && $reason === 'too_soon_for_request' => t('There is too little time left to answer this request.'),
            $field === 'slot' => t('This time cannot be used.'),
            $field === 'status' && $reason === 'expired' => t('The time to answer this request has run out.'),
            $field === 'status' => t('This reservation can no longer be changed. The list was refreshed.'),
            default => t('The reservation could not be saved. Try again.'),
        };
    }

    /* ---------- the set-up (administrators) ---------- */

    private function adminOnly(): ?Response
    {
        return $this->app->auth()->isAdmin() ? null : $this->error('Only an administrator changes the reservation set-up.', 403);
    }

    protected function actionAreas(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $areas = Tables::areas($this->db, false);

        return $this->view('areas', 'Areas and days off', ['areas' => $areas, 'previews' => array_column(array_map(fn (array $a): array => [$a['public_id'], $this->preview($a)], $areas), 1, 0),
            'offs' => ReservationAreas::offs($this->db), 'names' => array_column($areas, 'name', 'public_id')]);
    }

    protected function actionAreaEdit(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $area = ReservationAreas::find($this->db, $this->request->get('id'));
        if ($this->request->get('id') !== '' && $area === null) {
            return $this->error('The area does not exist.', 404);
        }

        $week = $area === null ? [] : Tables::hours($this->db, (int) $area['id']);

        return $this->areaForm($area ?? ['id' => 0, 'public_id' => ''] + ReservationAreas::DEFAULTS + ['name' => ''], array_map(fn (int $d): string => Hours::rangesText($week[$d] ?? []), array_combine(array_keys(Booking::WEEKDAYS), array_keys(Booking::WEEKDAYS))),
            $area === null ? '' : $this->preview($area));
    }

    /** @param array<string, mixed> $area @param array<int, string> $text the shifts of each weekday as typed */
    private function areaForm(array $area, array $text, string $preview, string $error = ''): Response
    {
        return $this->view('area_edit', $area['public_id'] === '' ? 'New area' : (string) $area['name'], ['a' => $area, 'hours' => $text, 'steps' => ReservationAreas::STEPS, 'preview' => $preview, 'error' => $error,
            'siteWeek' => Hours::week($this->app->settings())]);
    }

    protected function actionAreaSave(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        if (!$this->request->isPost()) {
            return $this->back('', 'areas');
        }
        $r = $this->request;
        $publicId = $r->post('id') === '' ? null : $r->post('id');
        $hours = [];
        foreach (array_keys(Booking::WEEKDAYS) as $d) {
            $hours[$d] = (string) ($r->postArray('hours')[$d] ?? '');
        }
        $number = fn (string $key): mixed => $r->post($key);
        $result = ReservationAreas::saveArea($this->app, ['name' => $r->post('name'), 'active' => $r->postBool('active'), 'capacity' => $number('capacity'), 'max_per_slot' => $number('max_per_slot'),
            'slot_step_min' => $number('slot_step_min'), 'duration_min' => $number('duration_min'), 'min_party' => $number('min_party'), 'max_party' => $number('max_party'),
            'confirm_from_party' => $number('confirm_from_party'), 'lead_min' => $number('lead_min'), 'horizon_days' => $number('horizon_days'), 'cancel_hours' => $number('cancel_hours'),
            'phone_required' => $r->postBool('phone_required'), 'notify' => $r->postBool('notify'), 'notify_email' => $r->post('notify_email'), 'hours' => $hours], $publicId);
        if (($result['result'] ?? '') !== 'ok') {
            $area = ['id' => 0, 'public_id' => (string) $publicId, 'name' => $r->post('name'), 'active' => $r->postBool('active'), 'phone_required' => $r->postBool('phone_required'), 'notify' => $r->postBool('notify'),
                'notify_email' => $r->post('notify_email')];
            foreach (['capacity', 'max_per_slot', 'slot_step_min', 'duration_min', 'min_party', 'max_party', 'confirm_from_party', 'lead_min', 'horizon_days', 'cancel_hours'] as $key) {
                $area[$key] = $r->post($key);
            }

            return $this->areaForm($area, $hours, '', $this->areaProblem((string) ($result['field'] ?? ''), (string) ($result['reason'] ?? '')));
        }
        foreach ((array) ($result['warnings'] ?? []) as $w) {
            if (($w['type'] ?? '') === 'capacity_below_existing') {
                $this->app->session->flash('warning', t('For %s there are already more reservations (%d) than the new capacity (%d). Existing reservations stay. Only no new ones are added.', format_date_long((string) $w['date']), (int) $w['taken'], (int) $w['capacity']));
                break; // the first day is enough: the list of them is on the day lists
            }
        }

        return $this->back('Settings saved. They apply to new reservations.', 'area_edit', ['id' => (string) $result['area']['public_id']]);
    }

    private function areaProblem(string $field, string $reason): string
    {
        return match (true) {
            $field === 'name' => t('Enter a name for the area.'),
            $field === 'hours' && $reason === 'order' => t('A shift must end after it starts, or run past midnight for no more than 18 hours in total.'),
            $field === 'hours' && $reason === 'overlap' => t('The shifts of one day must not overlap.'),
            $field === 'hours' => t('Enter the hours like 11:30-14:30, 17:00-22:00.'),
            $field === 'notify_email' => t('Enter a valid e-mail address, or leave it empty.'),
            $field === 'min_party' => t('The smallest party cannot be larger than the largest.'),
            $field === 'confirm_from_party' => t('Large parties must be between the smallest and the largest party, or empty.'),
            default => t('Check the numbers: one of them is empty, too large or too small.'),
        };
    }

    protected function actionAreaDelete(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $result = $this->request->isPost() ? ReservationAreas::deleteArea($this->app, $this->request->post('id')) : ['result' => 'invalid'];
        if (($result['result'] ?? '') !== 'ok') {
            return $this->back('The area does not exist.', 'areas', [], 'error');
        }

        return $this->back($result['action'] === 'deactivated' ? 'The area has reservations, so it is switched off instead. Its reservations and links keep working.' : 'The area is deleted.', 'areas');
    }

    /** A day off for one area or for all. With reservations on that day nothing is written until the person confirms. */
    protected function actionOffAdd(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        if (!$this->request->isPost()) {
            return $this->back('', 'areas');
        }
        $r = $this->request;
        $from = $r->post('off_from');
        $to = $r->post('off_to') === '' ? $from : $r->post('off_to');
        $area = $r->post('area') === '' ? null : $r->post('area');
        $result = ReservationAreas::addOff($this->app, $area, $from, $to, $r->post('note'), $r->postBool('force'));
        if (($result['result'] ?? '') === 'conflict') {
            return $this->view('off_conflict', 'Close this day?', ['count' => (int) $result['count'], 'fields' => ['area' => (string) $area, 'off_from' => $from, 'off_to' => $to, 'note' => $r->post('note'), 'force' => '1'],
                'list' => $this->url('', ['date' => substr($from, 0, 10)]), 'back' => $this->url('areas')]);
        }

        return ($result['result'] ?? '') === 'ok' ? $this->back('The day off is saved.', 'areas') : $this->back(($result['field'] ?? '') === 'area' ? 'The area does not exist.' : 'Enter the day as YYYY-MM-DD, or YYYY-MM-DD HH:MM for part of a day.', 'areas', [], 'error');
    }

    protected function actionOffRemove(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }

        return $this->back($this->request->isPost() && ReservationAreas::removeOff($this->app, $this->request->post('id')) ? 'The day off is removed.' : 'The day off does not exist.', 'areas');
    }

    /**
     * "Friday 19:00: 60 seats, 14 taken" from real data: the next shift that starts (today later on, else the coming days) and what it holds.
     *
     * @param array<string, mixed> $area
     */
    private function preview(array $area): string
    {
        $now = new \DateTimeImmutable();
        $week = Tables::hours($this->db, (int) $area['id']);
        $site = Hours::week($this->app->settings());
        $exceptions = Hours::exceptions($this->db);
        $offs = array_filter(ReservationAreas::offs($this->db, (string) $area['public_id']), fn (array $o): bool => $o['area'] === null || $o['area'] === $area['public_id']);
        for ($i = 0; $i < 21; $i++) {
            $day = $now->modify('+' . $i . ' days');
            foreach (BookingRules::openedRanges($week, $site, $exceptions, $day) as [$from]) { // what opens on the day, not the end of last night
                $start = new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $from, $now->getTimezone());
                $closed = false;
                foreach ($offs as $o) {
                    $closed = $closed || ($start >= new \DateTimeImmutable($o['from']) && $start < new \DateTimeImmutable($o['to']));
                }
                if ($start <= $now || $closed) {
                    continue;
                }
                $o = ReservationDay::occupancy($this->db, $area, $day->format('Y-m-d'), $from);

                return t('%s %s: %d seats, %d taken', t(Booking::WEEKDAYS[(int) $day->format('N')]), $from, $o['capacity'], $o['taken']);
            }
        }

        return '';
    }

    /* ---------- helpers for the views ---------- */

    /** Whether a note names an allergy. */
    public static function mentionsAllergy(string $note): bool
    {
        return preg_match(self::ALLERGY, $note) === 1;
    }

    /** The milliseconds the undo notice stays. */
    public static function undoMilliseconds(): int
    {
        return self::UNDO_MS;
    }
}
