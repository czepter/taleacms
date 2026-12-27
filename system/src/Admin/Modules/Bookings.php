<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Core\Booking;
use Talea\Core\BookingRequests;
use Talea\Core\EnquiryDelivery;
use Talea\Core\Response;

/**
 * Online booking of appointments (3.0, Core\Booking): the upcoming bookings by day with filters, the detail with done /
 * did not come / cancel, a manual booking (a customer who phoned), and – for administrators – the set-up: services, people
 * with their weekly hours and days off, and the settings (lead time, horizon, cancel deadline, reminder).
 *
 * Bookings hold personal data: a user needs the permission for this section (like Enquiries); they follow the enquiry
 * retention and Core\PersonalData finds and erases them.
 */
final class Bookings extends Module
{
    public const string IDENT = 'bookings';
    public const string NAME = 'Bookings';
    public const string GROUP = 'Enquiries';
    public const string ICON = 'booking';
    public const string TABLE = 'bookings';
    public const string EXTENSION = 'bookings'; // a feature (3.2): off on new installs, switched on by 0073 where a site uses it

    protected function actionList(): Response
    {
        $view = in_array($this->request->get('view'), ['today', 'past', 'all'], true) ? $this->request->get('view') : 'upcoming';
        $filter = match ($view) {
            'today' => ['from' => date('Y-m-d'), 'to' => date('Y-m-d'), 'status' => ''],
            'past' => ['from' => date('Y-m-d', strtotime('-30 days')), 'to' => date('Y-m-d', strtotime('-1 day')), 'status' => ''],
            'all' => ['from' => '', 'to' => '', 'status' => ''],
            default => ['from' => date('Y-m-d'), 'to' => date('Y-m-d', strtotime('+30 days')), 'status' => 'active'],
        };
        $filter['staff'] = $this->idParam('staff', 'booking_staff');
        $filter['service'] = $this->idParam('service', 'booking_services');
        $filter['staff_public'] = $filter['staff'] > 0 ? $this->publicId($filter['staff'], 'booking_staff') : '';
        $filter['service_public'] = $filter['service'] > 0 ? $this->publicId($filter['service'], 'booking_services') : '';
        if (isset(Booking::STATUSES[$this->request->get('status')])) {
            $filter['status'] = $this->request->get('status');
        }
        // multisite: "all sites" merges the bookings of every set-up site (people and services are per site, so those filters do not apply)
        $sites = $this->request->get('sites') === 'all' ? Sites::inboxSites($this->app) : [];
        if ($sites !== []) {
            $bookings = [];
            foreach ($sites as $site) {
                foreach (Booking::list($this->db->forSite($site['prefix']), ['staff' => 0, 'service' => 0] + $filter + ['limit' => 500]) as $b) {
                    $bookings[] = $b + ['site_id' => $site['site_id']];
                }
            }
            usort($bookings, fn (array $a, array $b): int => [$a['starts_at'], $a['site_id'], $a['id']] <=> [$b['starts_at'], $b['site_id'], $b['id']]);
            $bookings = array_slice($bookings, 0, 500);
        } else {
            $bookings = Booking::list($this->db, $filter + ['limit' => 500]);
        }
        $byDay = [];
        foreach ($bookings as $b) {
            $byDay[substr((string) $b['starts_at'], 0, 10)][] = $b;
        }
        if ($view === 'past' || $view === 'all') {
            krsort($byDay);
        }
        $s = $this->app->settings();

        return $this->view('list', 'Bookings', ['byDay' => $byDay, 'shown' => $view, 'filter' => $filter, 'services' => Booking::services($this->db, false), 'staff' => Booking::staff($this->db, false),
            'settings' => ['lead' => $s->int('booking_lead_hours'), 'horizon' => $s->int('booking_horizon_days'), 'cancel' => $s->int('booking_cancel_hours'), 'reminder' => $s->int('booking_reminder_hours'), 'hold' => $s->int('booking_hold_hours')],
            'waiting' => BookingRequests::waitingCount($this->db),
            'passed' => BookingRequests::passedCount($this->db),
            // the requests to confirm beside the agenda: the next ones that still lie ahead
            'requests' => BookingRequests::waiting($this->db, 8),
            'sites' => array_column($sites, null, 'site_id'), 'sitesFilter' => Sites::inboxFilter($this->app, $sites !== []),
            'months' => $s->int('enquiries_months'), 'expiry' => $s->get('enquiries_expiry') === 'anonymise' ? 'anonymise' : 'delete', 'isAdmin' => $this->app->auth()->isAdmin()]);
    }

    protected function actionDetail(): Response
    {
        $b = Booking::find($this->db, $this->idParam());
        if ($b === null) {
            return $this->error('The booking does not exist.', 404);
        }

        $free = [];
        if ($b['status'] === 'pending' && ($service = Booking::service($this->db, (int) $b['service_id'])) !== null) {
            // the free times of the next days for this person, to propose from (no lead time, the booking's own hold ignored)
            $now = new \DateTimeImmutable();
            for ($i = 0; $i < 21 && count($free) < 30; $i++) {
                $day = $now->modify('+' . $i . ' days')->format('Y-m-d');
                foreach (array_keys(Booking::availability($this->app, $service, (int) $b['staff_id'], $day, $now, true, (int) $b['id'])) as $time) {
                    $free[] = $day . ' ' . $time;
                }
            }
        }

        return $this->view('detail', t('Booking') . ' – ' . $b['name'], ['b' => $b, 'deadline' => Booking::cancelDeadline($this->app->settings(), $b),
            'proposals' => Booking::proposals($this->db, (int) $b['id']), 'free' => array_slice($free, 0, 60)]);
    }

    /** Accept a pending booking: it becomes confirmed and the customer gets the confirmation. */
    protected function actionConfirm(): Response
    {
        $id = $this->idParam();
        $b = $this->request->isPost() ? Booking::find($this->db, $id) : null;
        if ($b === null) {
            return $this->back();
        }
        $error = Booking::confirm($this->app, $b, 'admin');

        return $this->back($error ?? ((string) $b['email'] !== '' ? 'The booking is accepted and the customer got the confirmation.' : 'The booking is accepted.'), 'detail', ['id' => $this->publicId($id)], $error === null ? 'ok' : 'error');
    }

    /** Decline a pending booking: the time is free again, the customer is told (with the optional message). */
    protected function actionDecline(): Response
    {
        $id = $this->idParam();
        $b = $this->request->isPost() ? Booking::find($this->db, $id) : null;
        if ($b === null) {
            return $this->back();
        }
        $done = Booking::decline($this->app, $b, $this->request->post('message'), 'admin');
        if ($done) {
            $this->app->session->noteKept('saved', 'booking-decline:' . $this->publicId($id));
        }

        return $this->back($done ? 'The request is declined and the customer was told by e-mail.' : 'Only a booking waiting for confirmation can be declined.', 'detail', ['id' => $this->publicId($id)], $done ? 'ok' : 'error');
    }

    /** Propose one to three other times: the customer picks one with the link in the e-mail. */
    protected function actionPropose(): Response
    {
        $id = $this->idParam();
        $b = $this->request->isPost() ? Booking::find($this->db, $id) : null;
        if ($b === null) {
            return $this->back();
        }
        $error = Booking::propose($this->app, $b, array_map('strval', $this->request->postList('slots')), $this->request->post('message'), 'admin');
        if ($error === null) {
            $this->app->session->noteKept('saved', 'booking-propose:' . $this->publicId($id));
        }

        return $this->back($error ?? 'The other times were sent to the customer.', 'detail', ['id' => $this->publicId($id)], $error === null ? 'ok' : 'error');
    }

    /** Done, did not come, or cancel (the customer gets an e-mail). */
    protected function actionStatus(): Response
    {
        $id = $this->idParam();
        $b = $this->request->isPost() ? Booking::find($this->db, $id) : null;
        if ($b === null) {
            return $this->back();
        }
        $status = $this->request->post('status');
        if ($status === 'cancelled') {
            return $this->back(Booking::cancel($this->app, $b, 'admin') ? ((string) $b['email'] !== '' ? 'The booking is cancelled and the customer was told by e-mail.' : 'The booking is cancelled.') : 'Only a confirmed booking can be cancelled.', 'detail', ['id' => $this->publicId($id)], 'ok');
        }

        return $this->back(Booking::setStatus($this->app, $b, $status) ? 'Saved.' : 'Only a confirmed booking can be marked.', 'detail', ['id' => $this->publicId($id)]);
    }

    /** Blanks the person in one booking and keeps the row (Core\Booking::anonymise). */
    protected function actionAnonymise(): Response
    {
        $id = $this->idParam();
        if ($this->request->isPost()) {
            Booking::anonymise($this->app, $id);
        }

        return $this->back('The booking was anonymised – the row stays for statistics without the person.', 'detail', ['id' => $this->publicId($id)]);
    }

    /**
     * A manual booking: a customer who phoned or walked in. What a refused save left in the session is shown once; without it
     * the form starts from ?enquiry=<public id>. Opening the form writes nothing.
     */
    protected function actionNew(): Response
    {
        $refused = $this->app->session->get('booking_form');
        $this->app->session->remove('booking_form'); // never in the next customer's booking

        return $this->view('new', 'New booking', ['services' => Booking::services($this->db), 'staff' => Booking::staff($this->db), 'old' => is_array($refused) ? $refused : $this->fromEnquiry()]);
    }

    /**
     * Name, e-mail and phone of the enquiry in the address – for a person who may open Enquiries, never of a spam, trashed or
     * anonymised one.
     *
     * @return array{name?: string, email?: string, phone?: string}
     */
    private function fromEnquiry(): array
    {
        $id = isset($this->kernel->modules()[Enquiries::IDENT]) ? $this->idParam('enquiry', 'enquiries', true) : 0;
        $enquiry = $id > 0 ? $this->db->one("SELECT source, element, email, data FROM {enquiries} WHERE enquiry_id = ? AND deleted_at IS NULL AND anonymised_at IS NULL AND category <> 'spam'", [$id]) : null;

        return $enquiry === null ? [] : EnquiryDelivery::person($this->db, $enquiry);
    }

    protected function actionCreate(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        $r = $this->request;
        $input = ['service_id' => $this->idParam('service', 'booking_services'), 'staff_id' => $this->idParam('staff_member', 'booking_staff'), 'slot' => trim($r->post('day')) . ' ' . trim($r->post('time')), 'name' => $r->post('name'), 'email' => $r->post('email'),
            'phone' => $r->post('phone'), 'note' => $r->post('note'), 'source' => 'admin', 'language' => '', 'by' => 'admin'];
        [$booking, $error] = Booking::book($this->app, $input);
        if ($booking === null) {
            $this->app->session->set('booking_form', ['service' => $r->post('service'), 'staff_member' => $r->post('staff_member'), 'day' => $r->post('day'), 'time' => $r->post('time'), 'name' => $input['name'], 'email' => $input['email'], 'phone' => $input['phone'], 'note' => $input['note']]);

            return $this->back(match ($error) {
                'taken' => 'This time is not free for the chosen person – pick another time.',
                'service' => 'Choose a service.',
                'slot' => 'Enter the day as YYYY-MM-DD and the time as HH:MM.',
                'email' => 'Enter a valid e-mail address, or leave it empty.',
                'phone' => 'Enter a valid phone number, or leave it empty.',
                default => 'Enter the name of the customer.',
            }, 'new', [], 'error');
        }
        $this->app->session->set('booking_form', null);

        return $this->back((string) $booking['email'] !== '' ? 'The booking is saved and the confirmation was sent to the customer.' : 'The booking is saved.', 'detail', ['id' => $this->publicId((int) $booking['id'])]);
    }

    /* ---------- the set-up (administrators) ---------- */

    private function adminOnly(): ?Response
    {
        return $this->app->auth()->isAdmin() ? null : $this->error('Only an administrator changes the booking set-up.', 403);
    }

    protected function actionServices(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $id = $this->idParam('id', 'booking_services');
        $staff = Booking::staff($this->db, false);
        if ($id === 0 && $this->request->get('new') === '') {
            return $this->view('services', 'Services', ['services' => Booking::services($this->db, false), 'staff' => $staff]);
        }
        // one service on its own page: the form, with the times of each person for it
        $service = $id > 0 ? Booking::service($this->db, $id) : [];
        if ($service === null) {
            return $this->error('The service does not exist.', 404);
        }
        $hours = [];
        foreach ($staff as $m) {
            $own = $id > 0 ? Booking::hours($this->db, $m['id'], $id) : [];
            $hours[$m['id']] = array_map(fn (int $d): string => \Talea\Core\Hours::rangesText($own[$d] ?? []), array_combine(array_keys(Booking::WEEKDAYS), array_keys(Booking::WEEKDAYS)));
        }

        return $this->view('service_edit', $service === [] ? 'New service' : (string) $service['name'], ['s' => $service, 'staff' => $staff, 'hours' => $hours,
            'ownHours' => $id > 0 && (int) $this->db->value('SELECT COUNT(*) FROM {booking_hours} WHERE service_id = ?', [$id]) > 0]);
    }

    protected function actionServiceSave(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        if (!$this->request->isPost()) {
            return $this->back('', 'services');
        }
        $r = $this->request;
        $id = $this->idParam('id', 'booking_services');
        $form = $r->post('id') !== '' && $id > 0 ? ['id' => $r->post('id')] : ['new' => 1];
        // the times of the service: per person who offers it, fields named by the person's public id; "person" = everyone's weekly hours
        $staff = $staffHours = [];
        foreach ($r->postList('staff') as $uuid) {
            if (($staffId = $this->db->internalId('booking_staff', $uuid)) > 0) {
                $staff[] = $staffId;
                foreach (array_keys(Booking::WEEKDAYS) as $d) {
                    $staffHours[$staffId][$d] = $r->post('hours_' . $uuid . '_' . $d);
                }
            }
        }
        if ($r->post('hours_mode') !== 'own') {
            $staffHours = [];
        } elseif (implode('', array_merge([], ...array_values($staffHours))) === '') {
            return $this->back('Enter times for at least one day, or choose "When the person works".', 'services', $form, 'error');
        }
        $result = Booking::saveService($this->app, ['name' => $r->post('name'), 'duration_min' => $r->postInt('duration_min'), 'buffer_min' => $r->postInt('buffer_min'), 'price_text' => $r->post('price_text'),
            'description' => $r->post('description'), 'active' => $r->postBool('active'), 'requires_confirmation' => $r->postBool('requires_confirmation'), 'sort_order' => $r->postInt('sort_order'), 'staff' => $staff, 'staff_hours' => $staffHours], $id);

        return is_string($result) ? $this->back($result, 'services', $form, 'error') : $this->back('The service is saved.', 'services');
    }

    protected function actionServiceDelete(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $error = $this->request->isPost() ? Booking::deleteService($this->app, $this->idParam('id', 'booking_services')) : null;

        return $this->back($error ?? 'The service is deleted.', 'services', [], $error === null ? 'ok' : 'error');
    }

    protected function actionStaff(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }

        return $this->view('staff', 'People', ['staff' => Booking::staff($this->db, false), 'services' => Booking::services($this->db, false), 'offs' => Booking::offs($this->db, null)]);
    }

    protected function actionStaffEdit(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $id = $this->idParam('id', 'booking_staff');
        $member = $id > 0 ? Booking::member($this->db, $id) : [];
        if ($member === null) {
            return $this->error('The person does not exist.', 404);
        }
        $days = array_combine(array_keys(Booking::WEEKDAYS), array_keys(Booking::WEEKDAYS));
        $text = fn (array $hours): array => array_map(fn (int $d): string => \Talea\Core\Hours::rangesText($hours[$d] ?? []), $days);

        return $this->view('staff_edit', $member === [] ? 'New person' : (string) $member['name'], ['m' => $member, 'services' => Booking::services($this->db, false),
            'hours' => $text($id > 0 ? Booking::hours($this->db, $id) : []), 'ownHours' => $id > 0 ? array_keys(Booking::serviceHours($this->db, $id)) : [],
            'offs' => $id > 0 ? Booking::offs($this->db, $id) : [], 'siteWeek' => \Talea\Core\Hours::week($this->app->settings()),
            'users' => $this->db->pairs("SELECT public_id, CASE WHEN name = '' THEN username ELSE name END FROM {users} WHERE blocked = FALSE ORDER BY 2"), 'userPublicId' => $id > 0 ? $this->publicId((int) ($member['user_id'] ?? 0), 'users') : '']);
    }

    protected function actionStaffSave(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        if (!$this->request->isPost()) {
            return $this->back('', 'staff');
        }
        $r = $this->request;
        $hours = [];
        foreach (array_keys(Booking::WEEKDAYS) as $d) {
            $hours[$d] = $r->post('hours_' . $d);
        }
        // the times of one service are kept on the service's page (service_save)
        $services = array_values(array_filter(array_map(fn (string $uuid): int => $this->db->internalId('booking_services', $uuid), $r->postList('services'))));
        $id = $this->idParam('id', 'booking_staff');
        $result = Booking::saveStaff($this->app, ['name' => $r->post('name'), 'email' => $r->post('email'), 'active' => $r->postBool('active'), 'user_id' => $this->idParam('user_id', 'users'), 'sort_order' => $r->postInt('sort_order'),
            'services' => $services, 'hours' => $hours], $id);
        if (is_string($result)) {
            return $this->back($result, 'staff_edit', $id > 0 ? ['id' => $this->publicId($id, 'booking_staff')] : [], 'error');
        }

        return $this->back('The person is saved.', 'staff_edit', ['id' => $this->publicId((int) $result['id'], 'booking_staff')]);
    }

    protected function actionStaffDelete(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $error = $this->request->isPost() ? Booking::deleteStaff($this->app, $this->idParam('id', 'booking_staff')) : null;

        return $this->back($error ?? 'The person is removed.', 'staff', [], $error === null ? 'ok' : 'error');
    }

    /** A day off for one person (from their form) or for everyone (from the People list). */
    protected function actionOffSave(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $staffId = $this->idParam('staff_id', 'booking_staff');
        $error = $this->request->isPost() ? Booking::saveOff($this->app, $staffId, $this->request->post('off_from'), $this->request->post('off_to'), $this->request->post('note')) : null;

        return $this->back($error ?? 'The day off is saved.', $staffId > 0 ? 'staff_edit' : 'staff', $staffId > 0 ? ['id' => $this->publicId($staffId, 'booking_staff')] : [], $error === null ? 'ok' : 'error');
    }

    protected function actionOffDelete(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        $staffId = $this->idParam('staff_id', 'booking_staff');
        if ($this->request->isPost()) {
            Booking::deleteOff($this->app, $this->request->postInt('id'));
        }

        return $this->back('The day off is removed.', $staffId > 0 ? 'staff_edit' : 'staff', $staffId > 0 ? ['id' => $this->publicId($staffId, 'booking_staff')] : []);
    }

    /** Lead time, horizon, cancel deadline and the reminder. */
    protected function actionSettings(): Response
    {
        if (($refused = $this->adminOnly()) !== null) {
            return $refused;
        }
        if ($this->request->isPost()) {
            $s = $this->app->settings();
            foreach (['booking_lead_hours' => 'lead', 'booking_horizon_days' => 'horizon', 'booking_cancel_hours' => 'cancel', 'booking_reminder_hours' => 'reminder', 'booking_hold_hours' => 'hold'] as $key => $field) {
                $s->set($key, Booking::settingValue($key, $this->request->postInt($field)));
            }
            \Talea\Admin\ChangeLog::write($this->app, 'bookings', 'settings', '');
        }

        return $this->back('Booking settings saved.');
    }
}
