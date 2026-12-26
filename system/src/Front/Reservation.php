<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Builder\Elements\Reservation as Element;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Captcha;
use Talea\Core\Language;
use Talea\Core\ReservationFlow;
use Talea\Core\ReservationMails;
use Talea\Core\ReservationPublic;
use Talea\Core\Reservations;
use Talea\Core\Response;

/**
 * The public side of table reservations (Core\ReservationFlow), mirroring Front\Booking:
 *  - GET /_reservation/days?area=&party=         the state of each day (open | full | soon | closed), JSON, no personal data;
 *  - GET /_reservation/times?area=&party=&day=   the times of a day (free | full) and what to say about them, JSON;
 *  - POST /_reservation                          the reservation: JSON for the script (201 ok, 409 full, 422 invalid, 429 limit, 500 error), else
 *                                                a page (a redirect to the guest page, or the form again with the reason). The element comes from
 *                                                the PUBLISHED build; protected by Core\Antispam (signed time, honeypot, no cookies), the CAPTCHA when
 *                                                the site has one, and limits per address and per e-mail address (docs/specs/guessing-limits.md);
 *  - /_reservation/cancel/<token>                the guest page: the state, the calendar file, cancelling a table, withdrawing an open request
 *                                                (GET shows, POST acts – a link a mail client prefetches must not cancel anything);
 *  - /_reservation/ics/<token>                   the calendar file of a confirmed table.
 * The cancel page and the calendar file are not behind the feature flag: guests who reserved keep their links after it is switched off.
 */
final class Reservation
{
    /** Reservations one address may make in an hour, per e-mail address in an hour, and tries (any answer) per address in ten minutes. */
    private const int LIMIT = 10;
    private const int PER_EMAIL = 3;
    private const int TRIES = 60;
    /** Availability questions per address in a minute. */
    private const int QUERY_LIMIT = 120;
    /** Token pages: requests per address in 15 minutes, and per link in an hour. */
    private const int TOKEN_PER_ADDRESS = 60;
    private const int TOKEN_PER_LINK = 30;

    public function __construct(private readonly App $app, private readonly ?PageFrame $frame = null)
    {
    }

    private function visitor(): string
    {
        return Antispam::scopedKey($this->app->db(), Antispam::visitorKey($this->app->request, $this->app->settings()), true);
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = 200): Response
    {
        return new Response((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $status, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    private function wantsJson(): bool
    {
        return str_contains((string) ($this->app->request->serverValues()['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    /* ---------- the free tables ---------- */

    /** /_reservation/days and /_reservation/times */
    public function availability(string $what): Response
    {
        $r = $this->app->request;
        $db = $this->app->db();
        if (Antispam::tally($this->visitor(), 'reservation-query', 60) > self::QUERY_LIMIT) {
            return $this->json(['error' => 'limit'], 429);
        }

        // unreadable data offers no time: the script says that the free times could not be loaded
        return Cache::readable(fn (): Response => $this->freeTables($what)) ?? $this->json(['error' => 'unavailable'], 503);
    }

    private function freeTables(string $what): Response
    {
        $r = $this->app->request;
        $db = $this->app->db();
        $area = ReservationPublic::area($db, $r->get('area'));
        if ($area === null) {
            return $this->json(['error' => 'area'], 404);
        }
        $now = new \DateTimeImmutable();
        $party = max((int) $area['min_party'], min((int) $area['max_party'], $r->getInt('party', 2)));
        $first = $now->format('Y-m-d');
        $last = $now->modify('+' . max(0, min(366, (int) $area['horizon_days'])) . ' days')->format('Y-m-d');
        if ($what === 'days') {
            $days = ReservationPublic::days($this->app, $area, $first, $last, $party, $now);

            return $this->json(['party' => $party, 'labels' => ['closed' => t('closed'), 'full' => t('full')], 'days' => $days, 'first_open' => array_search('open', $days, true) ?: null]);
        }
        $day = $r->get('day');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || strtotime($day) === false || $day < $first || $day > $last) {
            return $this->json(['error' => 'day'], 422);
        }
        $times = ReservationPublic::times($this->app, $area, $day, $party, $now);
        $contact = ReservationMails::contact($this->app->settings());
        $note = Element::timesNote($this->app, $area, $times, $day, $party, $contact, $now);
        $list = [];
        foreach ($times as $t) {
            if ($t['state'] === 'soon') {
                continue; // inside the lead time: not offered, the note says why
            }
            $list[] = ['time' => $t['time'], 'state' => $t['state'], 'group' => ReservationPublic::group($t['time']),
                'name' => $t['state'] === 'full' ? $t['time'] . ', ' . t('full') : $t['time'], 'title' => $t['state'] === 'full' ? t('At %s all seats are taken. Please choose another time.', $t['time']) : ''];
        }

        return $this->json(['day' => $day, 'party' => $party, 'times' => $list, 'groups' => ['morning' => t('Morning'), 'lunch' => t('Lunch'), 'evening' => t('Evening')],
            'full_label' => t('full'), 'message' => $note['message'], 'next_day' => $note['next'], 'next_label' => $note['next'] !== null ? Element::dayLabel(new \DateTimeImmutable($note['next'])) : '',
            'summary' => Element::summary($day, '', $party)]);
    }

    /* ---------- reserving ---------- */

    /** POST /_reservation */
    public function process(): Response
    {
        $r = $this->app->request;
        $db = $this->app->db();
        if (!$r->isPost()) {
            return new Response('', 405, ['Allow' => 'POST']);
        }
        $json = $this->wantsJson();
        $posted = $r->post('source'); // public ids, as printed (the antispam signature covers this)
        $source = Forms::internalSource($db, $posted);
        $back = $r->post('back');
        $back = preg_match('#^/[^\s\\\\?]*$#', $back) === 1 && !str_starts_with($back, '//') ? $back : '/';
        $element = Forms::findElement($db, $source, $r->post('element'), Element::TYPE);
        if ($element === null) {
            return $json ? $this->json(['result' => 'invalid', 'field' => 'form', 'reason' => 'element'], 404) : Response::redirect($this->app->url(ltrim($back, '/')), 303);
        }
        $o = $element['content'];
        $content = (string) ($o['area'] ?? '');
        $chosen = !empty($o['choose_area']) ? $r->post('area') : '';
        $area = ReservationPublic::area($db, $chosen !== '' ? $chosen : $content);
        if ($area === null) {
            return $json ? $this->json(['result' => 'error', 'reason' => 'area'], 404) : Response::redirect($this->app->url(ltrim($back, '/')), 303);
        }
        $contact = ReservationMails::contact($this->app->settings());
        $input = $this->input($area, $back, $chosen);
        $answer = fn (array $problem, int $status): Response => $this->refusal($json, $element, $posted, $input, $area, $problem, $status);
        if (Antispam::tally($this->visitor(), 'reservation-try', 600) > self::TRIES) {
            return $answer(['field' => 'form', 'message' => Element::problem(['field' => 'form', 'reason' => 'limit'], $area, $contact)['message'], 'reason' => 'limit'], 429);
        }
        if (!$json && ($r->post('step') === 'times' || $r->post('next_day') !== '')) { // "Show free times" / "Show next free day" without the script: ask again, reserve nothing
            return $this->formPage($element, $posted, $input, $area, null, 200);
        }
        $antispam = new Antispam($db, $this->app->settings());
        $reason = $antispam->reason($r, 'reservation|' . $posted . '|' . $element['id']);
        if ($reason === 'robot') { // the robot does not learn that it failed
            return $json ? $this->json(['result' => 'ok', 'status' => 'confirmed'], 201) : Response::redirect($this->app->url(ltrim($back, '/')), 303);
        }
        if ($reason !== null) {
            $code = $reason === 'too_fast' ? 'too_fast' : ($reason === 'expired' ? 'expired' : 'verification');

            return $answer(Element::problem(['field' => 'form', 'reason' => $code], $area, $contact) + ['reason' => $code], 422);
        }
        $email = strtolower(trim($input['email']));
        $emailKey = Antispam::scopedKey($db, $email, true);
        $visitor = Antispam::limitKey($r, $this->app->settings());
        if ($antispam->count($visitor, 'reservation', 0, 60) >= self::LIMIT
            || (filter_var($email, FILTER_VALIDATE_EMAIL) !== false && Antispam::tally($emailKey, 'reservation-email', 3600, false) >= self::PER_EMAIL)) {
            return $answer(Element::problem(['field' => 'form', 'reason' => 'limit'], $area, $contact) + ['reason' => 'limit'], 429);
        }
        if (!Captcha::accepted($this->app->settings(), Captcha::verify($this->app->settings(), $r))) {
            return $answer(Element::problem(['field' => 'form', 'reason' => 'captcha'], $area, $contact) + ['reason' => 'captcha'], 422);
        }
        $slot = $input['day'] . ' ' . $input['time'];
        $result = ReservationFlow::book($this->app, ['area_id' => $area['id'], 'slot' => $slot, 'party_size' => $r->post('party_size'), 'name' => $input['name'], 'email' => $input['email'], 'phone' => $input['phone'],
            'note' => $input['note'], 'source' => 'web', 'page_path' => $back, 'language' => Language::siteColumn(), 'by' => 'customer']);
        switch ($result['result'] ?? '') {
            case 'ok':
                $antispam->write($visitor, 'reservation', 0);
                Antispam::tally($emailKey, 'reservation-email', 3600);

                return $this->created($json, $result['reservation'], $area, $posted);
            case 'full':
                $problem = ['field' => 'slot', 'reason' => 'full', 'message' => Element::fullMessage($result, $input['day'], $input['time'])];
                if ($json) {
                    return $this->json(['result' => 'full', 'field' => 'slot', 'message' => $problem['message'], 'times' => array_values((array) ($result['times'] ?? [])), 'next_day' => $result['next_day'] ?? null], 409);
                }
                $input['time'] = '';

                return $this->formPage($element, $posted, $input, $area, $problem, 409);
            case 'invalid':
                $problem = Element::problem($result, $area, $contact) + ['reason' => (string) ($result['reason'] ?? '')];

                return $answer($problem, 422);
            default:
                return $answer(Element::problem(['field' => 'form', 'reason' => 'save'], $area, $contact) + ['reason' => (string) ($result['reason'] ?? 'save')], 500);
        }
    }

    /**
     * What the guest typed, kept in the shape the form takes it back in.
     *
     * @param array<string, mixed> $area
     * @return array{party: int, day: string, time: string, name: string, email: string, phone: string, note: string, area: string, back: string}
     */
    private function input(array $area, string $back, string $chosen): array
    {
        $r = $this->app->request;
        $day = $r->post('day') === 'other' ? $r->post('day_other') : $r->post('day');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $r->post('next_day')) === 1) {
            $day = $r->post('next_day');
        }
        $time = $r->post('time');

        return ['party' => $r->postInt('party_size', 2), 'day' => $day, 'time' => preg_match('/^\d{2}:\d{2}$/D', $time) === 1 ? $time : '', 'name' => $r->post('name'), 'email' => trim($r->post('email')),
            'phone' => trim($r->post('phone')), 'note' => $r->post('note'), 'area' => $chosen, 'back' => $back];
    }

    /**
     * The answer to a refusal: JSON with the field and the sentence, or the form again with what was typed.
     *
     * @param array<string, mixed> $element
     * @param array<string, mixed> $input
     * @param array<string, mixed> $area
     * @param array<string, mixed> $problem field, message, reason
     */
    private function refusal(bool $json, array $element, string $posted, array $input, array $area, array $problem, int $status): Response
    {
        if ($json) {
            return $this->json(['result' => match ($status) { 500 => 'error', 429 => 'limit', default => 'invalid' }, 'field' => $problem['field'], 'reason' => $problem['reason'] ?? '', 'message' => $problem['message']], $status);
        }

        return $this->formPage($element, $posted, $input, $area, $problem, $status);
    }

    /**
     * A page with the form (only the page frame around it): after "Show free times" or a refusal.
     *
     * @param array<string, mixed> $element
     * @param array<string, mixed> $input
     * @param array<string, mixed> $area
     * @param array<string, mixed>|null $problem
     */
    private function formPage(array $element, string $posted, array $input, array $area, ?array $problem, int $status): Response
    {
        if ($this->frame === null) {
            return new Response('', 500);
        }
        $ctx = $this->frame->context();
        $ctx->source = $posted;
        $ctx->types['reservation'] = true;
        $form = Element::form($ctx, $element, '', $area, $input + ['problem' => $problem]);
        $title = t('Reserve a table');
        $response = $this->frame->page($title, '<header class="listing-header"><h1>' . e($title) . '</h1></header>' . $form
            . '<p><a href="' . e($this->app->url(ltrim((string) $input['back'], '/'))) . '">' . e(t('Back to the page')) . '</a></p>', ['noindex' => true], $status);

        return new Response($response->body, $response->status, $response->headers + ['Cache-Control' => 'private, no-store']);
    }

    /**
     * A reservation was made: the script gets 201 with what to show, a plain form is sent on to the guest page (so a reload reserves nothing again).
     *
     * @param array<string, mixed> $reservation with the plain token
     * @param array<string, mixed> $area
     */
    private function created(bool $json, array $reservation, array $area, string $posted): Response
    {
        $token = (string) $reservation['token'];
        $page = $this->app->url(ReservationMails::CANCEL_PATH . $token);
        if (!$json) {
            return new Response('', 303, ['Location' => $page . '?done=1', 'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        $row = $reservation + ['area' => (string) $area['name']];
        $pending = $row['status'] === 'pending';
        $actions = $pending ? [['kind' => 'withdraw', 'label' => t('Withdraw request'), 'url' => $page]]
            : [['kind' => 'ics', 'label' => t('Add to calendar'), 'url' => $this->app->url(ReservationMails::ICS_PATH . $token)], ['kind' => 'cancel', 'label' => t('Cancel reservation'), 'url' => $page]];
        $when = new \DateTimeImmutable((string) $row['starts_at']);

        return $this->json(['result' => 'ok', 'status' => $row['status'], 'title' => ReservationMails::pageText($this->app, $pending ? 'reservation_request_thanks' : 'reservation_thanks', $row),
            'text' => ReservationMails::pageText($this->app, $pending ? 'reservation_request_details' : 'reservation_thanks_details', $row),
            'summary' => Element::summary($when->format('Y-m-d'), $when->format('H:i'), (int) $row['party_size']), 'actions' => $actions,
            'reservation' => ['id' => (string) $row['public_id'], 'starts_at' => (string) $row['starts_at'], 'party_size' => (int) $row['party_size']]], 201);
    }

    /* ---------- the guest page ---------- */

    /**
     * The page of one link: the state of the reservation, the calendar file and the one thing the guest may do – cancel a table (until the area's
     * deadline), withdraw an open request. GET shows, POST acts.
     *
     * @return array{0: string, 1: string, 2: int} heading, content HTML, HTTP status
     */
    public function guestPage(string $token): array
    {
        $r = $this->app->request;
        if (Antispam::tally($this->visitor(), 'reservation-token', 900) > self::TOKEN_PER_ADDRESS || Antispam::tally(Antispam::scopedKey($this->app->db(), $token, true), 'reservation-link', 3600) > self::TOKEN_PER_LINK) {
            return [t('Too many requests'), '<p>' . e(t('Too many requests have come from your address in a short time. Please try again later.')) . '</p>', 429];
        }
        $s = ReservationFlow::state($this->app, $token);
        if ($s === null) {
            return [t('Reservation not found'), '<p>' . e(t('This link does not belong to any reservation. It may have been removed already.')) . '</p>', 404];
        }
        $notice = '';
        if ($r->isPost() && in_array($r->post('action'), ['cancel', 'withdraw'], true)) {
            $reason = (new Antispam($this->app->db(), $this->app->settings()))->reason($r, 'reservation-guest|' . $token);
            if ($reason !== null) { // a robot, a form from before, or sent before a person could have read it: nothing is done
                $notice = '<p class="tl-reservation-error" role="alert">' . e($reason === 'too_fast' ? t('The form was sent before we could check that a person is sending it. Please wait a moment and send it again.') : t('The form could not be verified. Reload the page and try again.')) . '</p>';
            } else {
                $answer = $r->post('action') === 'cancel' ? ReservationFlow::cancelByToken($this->app, $token) : ReservationFlow::withdrawByToken($this->app, $token);
                $s = ReservationFlow::state($this->app, $token) ?? $s;
                if (($answer['result'] ?? '') !== 'ok' && ($answer['reason'] ?? '') === 'cancel_deadline') {
                    $notice = ''; // the late text below says it
                }
            }
        }

        return $this->stateContent($token, $s, $notice);
    }

    /**
     * @param array<string, mixed> $s ReservationFlow::state()
     * @return array{0: string, 1: string, 2: int}
     */
    private function stateContent(string $token, array $s, string $notice): array
    {
        $row = $s['reservation'] + ['area' => (string) ($s['reservation']['area'] ?? '')];
        $text = fn (string $id): string => e(ReservationMails::pageText($this->app, $id, $row));
        $page = $this->app->url(ReservationMails::CANCEL_PATH . $token);
        $again = '<p><a class="tl-button" href="' . e($this->app->urlIn(ltrim((string) ($row['page_path'] ?? ''), '/'), (string) ($row['language'] ?? ''))) . '">' . e(t('Choose another time')) . '</a></p>';
        $box = fn (string $title, string $body): string => $notice . '<div class="tl-reservation-done"><h2>' . $title . '</h2>' . $body . '</div>';
        $form = fn (string $action, string $label): string => '<form method="post" action="' . e($page) . '"><input type="hidden" name="action" value="' . $action . '">'
            . (new Antispam($this->app->db(), $this->app->settings()))->fields('reservation-guest|' . $token)
            . '<p><button class="tl-button" type="submit">' . e($label) . '</button></p></form>';
        switch ($s['state']) {
            case 'confirmed':
                $accepted = Reservations::byToken($this->app->db(), $token)['token_hash_old'] ?? null; // a request the restaurant accepted
                $deadline = $s['cancel_deadline'] !== null ? format_date((string) $s['cancel_deadline'], true) : '';
                $actions = '<p class="tl-reservation-actions"><a class="tl-button" href="' . e($this->app->url(ReservationMails::ICS_PATH . $token)) . '">' . e(t('Add to calendar')) . '</a></p>'
                    . ($s['can_cancel'] ? $form('cancel', t('Cancel reservation')) . '<p class="tl-reservation-hint">' . e(t('You can cancel online until %s.', $deadline)) . '</p>' : '<p>' . $text('reservation_cancel_late') . '</p>');

                return [t('Your reservation'), $box($text($accepted !== null ? 'reservation_accepted_page' : 'reservation_thanks'), '<p>' . $text('reservation_thanks_details') . '</p>' . $actions), 200];
            case 'pending':
                return [t('Your request'), $box($text('reservation_request_thanks'), '<p>' . $text('reservation_request_details') . '</p>' . $form('withdraw', t('Withdraw request'))), 200];
            case 'declined':
                return [t('Your request'), $box($text('reservation_declined_page'), $again), 200];
            case 'expired':
                return [t('Your request'), $box($text('reservation_expired_page'), $again), 200];
            case 'withdrawn':
                return [t('Your request'), $box($text('reservation_withdrawn_page'), $again), 200];
            case 'cancelled':
                return [t('Your reservation'), $box($text('reservation_cancel_page'), $again), 200];
            default:
                return [t('Your reservation'), $box(e(t('This reservation has already taken place.')), ''), 200];
        }
    }

    /** /_reservation/ics/<token>: the calendar file of a confirmed table; null for an unknown link or an open request. */
    public function ics(string $token): ?Response
    {
        if (Antispam::tally($this->visitor(), 'reservation-token', 900) > self::TOKEN_PER_ADDRESS) {
            return new Response('', 429, ['Cache-Control' => 'no-store']);
        }
        $ics = ReservationFlow::ics($this->app, $token);
        $row = $ics === null ? null : Reservations::byToken($this->app->db(), $token);
        if ($ics === null || $row === null) {
            return null;
        }

        return new Response($ics, 200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'attachment; filename="reservation-' . $row['public_id'] . '.ics"', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
