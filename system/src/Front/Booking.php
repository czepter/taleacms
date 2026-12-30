<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Builder\Elements\Booking as Element;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Booking as Bookings;
use Talea\Core\Captcha;
use Talea\Core\Response;

/**
 * The public side of online booking (3.0, Core\Booking):
 *  - GET /_booking/days?service=&staff=&month=  the days of a month with a free time (JSON, no personal data);
 *  - GET /_booking/slots?service=&staff=&day=   the free times of a day (JSON);
 *  - POST /_booking                              the booking itself – protected like the forms (Core\Antispam, the CAPTCHA
 *                                                when the site has one, a limit per address), the element taken from the
 *                                                PUBLISHED build, back to the page with a result code;
 *  - /_booking/cancel/<token>                    the customer's cancel page (GET shows it, POST cancels – a link a mail
 *                                                client prefetches must not cancel anything);
 *  - /_booking/choose/<token>                    the page where the customer picks one of the times the provider proposed
 *                                                for a request (3.3; GET lists them, POST picks one);
 *  - /_booking/ics/<token>                       the appointment for the customer's calendar.
 */
final class Booking
{
    /** Bookings one address may make in an hour, and availability questions in a minute. */
    private const int LIMIT = 5;
    private const int QUERY_LIMIT = 120;

    public function __construct(private readonly App $app)
    {
    }

    /** /_booking/days and /_booking/slots */
    public function availability(string $what): Response
    {
        $r = $this->app->request;
        $antispam = new Antispam($this->app->db(), $this->app->settings());
        $visitor = Antispam::limitKey($r, $this->app->settings());
        if ($antispam->count($visitor, 'booking_query', 0, 1) >= self::QUERY_LIMIT) {
            return Response::json(['error' => 'limit'], 429);
        }
        $antispam->write($visitor, 'booking_query', 0);

        // unreadable data offers no time: the script gets an error, not an empty or a full calendar
        return Cache::readable(fn (): Response => $this->freeTimes($what)) ?? Response::json(['error' => 'unavailable'], 503);
    }

    private function freeTimes(string $what): Response
    {
        $r = $this->app->request;
        $service = Bookings::service($this->app->db(), $this->app->db()->internalId('booking_services', $r->get('service')), true);
        $staffId = $this->app->db()->internalId('booking_staff', $r->get('staff')); // 0 = anyone
        if ($service === null) {
            return Response::json(['error' => 'service'], 404);
        }
        $headers = ['Cache-Control' => 'no-store'];
        if ($what === 'days') {
            $days = Bookings::days($this->app, $service, $staffId, $r->get('month'));

            return new Response((string) json_encode(['month' => $r->get('month'), 'days' => $days]), 200, $headers + ['Content-Type' => 'application/json; charset=utf-8']);
        }
        $slots = Bookings::availability($this->app, $service, $staffId, $r->get('day'));

        return new Response((string) json_encode(['day' => $r->get('day'), 'slots' => array_keys($slots)]), 200, $headers + ['Content-Type' => 'application/json; charset=utf-8']);
    }

    /** POST /_booking */
    public function process(): Response
    {
        $r = $this->app->request;
        if (!$r->isPost()) {
            return new Response('', 405, ['Allow' => 'POST']);
        }
        $posted = $r->post('source'); // public ids, as printed (the antispam signature covers this)
        $source = Forms::internalSource($this->app->db(), $posted);
        $back = $r->post('back');
        $back = preg_match('#^/[^\s\\\\?]*$#', $back) && !str_starts_with($back, '//') ? $back : $this->app->url('');
        $element = Forms::findElement($this->app->db(), $source, $r->post('element'), Element::TYPE);
        if ($element === null) {
            return Response::redirect($back, 303);
        }
        $redirect = fn (string $result): Response => Response::redirect($back . '?booking=' . rawurlencode($element['id']) . '&result=' . $result . '#' . Element::anchor($element), 303);
        $antispam = new Antispam($this->app->db(), $this->app->settings());
        $reason = $antispam->reason($r, 'booking|' . $posted . '|' . $element['id']);
        if ($reason === 'robot') {
            return $redirect('ok'); // the robot does not learn that it failed
        }
        if ($reason !== null) {
            return $redirect($reason === 'too_fast' ? 'too_fast' : ($reason === 'expired' ? 'expired' : 'verification'));
        }
        $visitor = Antispam::limitKey($r, $this->app->settings());
        if ($antispam->count($visitor, 'booking', 0, 60) >= self::LIMIT) {
            return $redirect('limit');
        }
        if (!Captcha::accepted($this->app->settings(), Captcha::verify($this->app->settings(), $r))) {
            return $redirect('captcha');
        }
        if ($r->post('consent') !== '1') {
            return $redirect('consent');
        }
        $o = $element['content'];
        // the element may fix the service or the person – then the visitor's choice does not count; a fixed one that was switched
        // off is not fixed any more, exactly as the element renders the form (Element::fixed), so the visitor books what they were offered
        [$fixedService, $fixedStaff] = Element::fixed($this->app->db(), $o);
        $serviceId = $fixedService !== null ? $fixedService['id'] : $this->app->db()->internalId('booking_services', $r->post('service'));
        $staffId = $fixedStaff !== null ? $fixedStaff['id'] : $this->app->db()->internalId('booking_staff', $r->post('staff'));
        [$booking, $error] = Bookings::book($this->app, ['service_id' => $serviceId, 'staff_id' => $staffId, 'slot' => $r->post('slot'), 'name' => $r->post('name'), 'email' => $r->postRaw('email'),
            'phone' => $r->post('phone'), 'note' => $r->post('note'), 'source' => $back, 'language' => \Talea\Core\Language::siteColumn(), 'by' => 'customer']);
        if ($booking === null) {
            return $redirect($error === 'taken' ? 'taken' : (string) $error);
        }
        $antispam->write($visitor, 'booking', 0);
        Cache::clear(); // the free times on the page changed
        if ($booking['status'] === 'pending') { // a request still waiting for confirmation keeps its own message
            return $redirect('pending');
        }
        $thankYouUrl = Forms::thankYouPage($r, (string) ($o['thank_you_page'] ?? ''), t('Booking'));

        return $thankYouUrl !== null ? Response::redirect($thankYouUrl, 303) : $redirect('ok');
    }

    /**
     * The cancel page of a booking: GET shows the appointment and a button, POST cancels it – while the deadline allows.
     *
     * @return array{0: string, 1: string, 2: int} heading, content HTML, HTTP status
     */
    public function cancelPage(string $token): array
    {
        $booking = Bookings::byToken($this->app->db(), $token);
        if ($booking === null) {
            return [t('Appointment not found'), '<p>' . e(t('This link does not belong to any appointment. It may have been removed already.')) . '</p>', 404];
        }
        $s = $this->app->settings();
        $details = '<p>' . e((string) $booking['service']) . ' – ' . e((string) $booking['staff']) . '<br>' . e(Bookings::when((string) $booking['starts_at'], (string) $booking['ends_at'])) . '</p>';
        if ($booking['status'] === 'cancelled' || $booking['status'] === 'declined') {
            return [t('Appointment cancelled'), $details . '<p>' . e(t('This appointment is cancelled.')) . '</p>', 200];
        }
        if ($booking['status'] === 'expired') {
            return [t('Your request'), $details . '<p>' . e(t('This request is closed. Please contact us or choose a new time.')) . '</p>', 200];
        }
        if ($booking['status'] === 'pending') {
            return [t('Your request'), $details . '<p>' . e(t('We have your request and will get back to you. It is not confirmed yet.')) . '</p>', 200];
        }
        if ($booking['status'] !== 'confirmed') {
            return [t('Your appointment'), $details . '<p>' . e(t('This appointment has already taken place.')) . '</p>', 200];
        }
        $deadline = Bookings::cancelDeadline($s, $booking);
        if (new \DateTimeImmutable() > $deadline) {
            return [t('Your appointment'), $details . '<p>' . e(t('The appointment can no longer be cancelled online (the deadline was %s). Please contact us.', format_date($deadline, true))) . '</p>', 200];
        }
        if ($this->app->request->isPost() && $this->app->request->post('zrusit') === '1') {
            Bookings::cancel($this->app, $booking, 'customer');
            Cache::clear();

            return [t('Appointment cancelled'), $details . '<p>' . e(\Talea\Core\Messages::text($s, 'booking_cancel_page', 'body', \Talea\Core\Language::siteColumn())) . '</p>', 200];
        }

        return [t('Cancel the appointment?'), $details . '<form method="post" action="' . e($this->app->url('_booking/cancel/' . $token)) . '"><input type="hidden" name="zrusit" value="1">'
            . '<p><button class="tl-button tl-button--primary" type="submit">' . e(t('Yes, cancel the appointment')) . '</button></p>'
            . '<p>' . e(t('You can cancel online until %s.', format_date($deadline, true))) . '</p></form>', 200];
    }

    /**
     * The page of the proposed times: GET lists them with a button each, POST picks one (a mail client that prefetches a
     * link must not choose anything).
     *
     * @return array{0: string, 1: string, 2: int} heading, content HTML, HTTP status
     */
    public function choosePage(string $token): array
    {
        $db = $this->app->db();
        $booking = Bookings::byToken($db, $token);
        if ($booking === null) {
            return [t('Appointment not found'), '<p>' . e(t('This link does not belong to any appointment. It may have been removed already.')) . '</p>', 404];
        }
        $proposals = $booking['status'] === 'pending' ? Bookings::proposals($db, (int) $booking['id']) : [];
        if ($proposals === []) {
            return [t('Your request'), '<p>' . e($booking['status'] === 'confirmed' ? t('Your appointment is confirmed – thank you.') : t('There is nothing to choose here any more. Please contact us.')) . '</p>', 200];
        }
        $r = $this->app->request;
        $message = '';
        if ($r->isPost() && $r->postInt('proposal') > 0) {
            $error = Bookings::acceptProposal($this->app, $booking, $r->postInt('proposal'));
            if ($error === null) {
                Cache::clear();

                return [t('Your appointment is confirmed'), '<p>' . e(t('Thank you, your appointment is confirmed. A confirmation is on its way to your e-mail.')) . '</p>', 200];
            }
            $message = '<p role="alert">' . e(t($error)) . '</p>';
            $booking = Bookings::byToken($db, $token) ?? $booking;
            $proposals = Bookings::proposals($db, (int) $booking['id']);
        }
        $form = '<form method="post" action="' . e($this->app->url('_booking/choose/' . $token)) . '"><ul>';
        foreach ($proposals as $p) {
            $form .= '<li><button class="tl-button tl-button--primary" type="submit" name="proposal" value="' . $p['id'] . '">' . e(Bookings::when($p['starts_at'], $p['ends_at'])) . '</button></li>';
        }

        return [t('Choose a time'), $message . '<p>' . e((string) $booking['service']) . ' – ' . e((string) $booking['staff']) . '</p><p>' . e(t('These times are free. Pick the one that suits you:')) . '</p>' . $form . '</ul></form>', 200];
    }

    /** /_booking/ics/<token> */
    public function ics(string $token): ?Response
    {
        $booking = Bookings::byToken($this->app->db(), $token);
        if ($booking === null) {
            return null;
        }

        return new Response(Bookings::ics($this->app, $booking, $token), 200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'attachment; filename="appointment-' . $this->app->db()->publicId('bookings', (int) $booking['id']) . '.ics"', 'Cache-Control' => 'no-store']);
    }
}
