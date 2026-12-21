<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Front\Company;
use Talea\Front\FormMail;

/**
 * The mails of table reservations. To the guest: Core\Messages with their own overridable texts (ids reservation_*), in the language
 * the reservation was made in. To the team: plain sentences in the site's default language. Everything goes through Core\Mail::send
 * (the queue). Callers send AFTER the write that made the reservation – never under the area lock (Core\ReservationFlow).
 *
 * The guest link is one page, "/_reservation/cancel/<token>" (cancel a table, withdraw an open request, see the state);
 * "/_reservation/ics/<token>" is the calendar file. The public routes (stage C) answer both, whatever the feature flag says.
 */
final class ReservationMails
{
    public const string CANCEL_PATH = '_reservation/cancel/';

    public const string ICS_PATH = '_reservation/ics/';

    /** The absolute address of a path of this site (site_url, or the origin of the request). */
    public static function absolute(App $app, string $path): string
    {
        $s = $app->settings();

        return rtrim($s->get('site_url') !== '' ? $s->get('site_url') : $app->request->origin(), '/') . $app->url($path);
    }

    /** The guest link of a token: 'cancel' (the page) or 'ics' (the calendar file). */
    public static function link(App $app, string $kind, string $token): string
    {
        return self::absolute($app, ($kind === 'ics' ? self::ICS_PATH : self::CANCEL_PATH) . $token);
    }

    /** The page the guest reserved on, else the home page: where "choose another time" leads. @param array<string, mixed> $r */
    public static function bookingLink(App $app, array $r): string
    {
        $site = $app->settings();

        // page_path is stored without the language prefix (Kernel strips it): the link goes back into the reservation's own version
        return rtrim($site->get('site_url') !== '' ? $site->get('site_url') : $app->request->origin(), '/')
            . $app->urlIn(ltrim((string) ($r['page_path'] ?? ''), '/'), (string) ($r['language'] ?? ''));
    }

    /** Runs a callback with the site texts in the guest's language. @template T @param callable(): T $fn @return T */
    public static function inLanguage(App $app, array $r, callable $fn): mixed
    {
        $language = (string) ($r['language'] ?? '');

        return Language::runWith($language !== '' ? $language : Language::defaults($app->settings()), $fn);
    }

    /** How many people: "1 person", "4 people". */
    public static function people(int $n): string
    {
        return $n === 1 ? t('1 person') : t('%d people', $n);
    }

    /** The phone of the business, else the site e-mail (what a guest is told to call or write when nothing can be done online). */
    public static function contact(Settings $s): string
    {
        return trim($s->get('company_phone')) !== '' ? trim($s->get('company_phone')) : trim($s->get('site_email'));
    }

    /**
     * The values of the placeholders of the reservation messages, in the current language (call inside inLanguage()). A name goes in only when it
     * passed FormMail::isName.
     *
     * @param array<string, mixed> $r a reservation row
     * @return array<string, string>
     */
    public static function values(App $app, array $r): array
    {
        $s = $app->settings();
        $start = new \DateTimeImmutable((string) $r['starts_at']);

        return ['name' => FormMail::isName(trim((string) $r['name'])) ? trim((string) $r['name']) : '', 'weekday' => t($start->format('l')), 'date' => format_date($start), 'time' => $start->format('H:i'),
            'people' => self::people((int) $r['party_size']), 'deadline' => ($r['hold_until'] ?? null) !== null ? format_date((string) $r['hold_until'], true) : '', 'phone' => self::contact($s),
            'area' => (string) ($r['area'] ?? ''), 'email' => (string) $r['email'], 'site name' => $s->get('site_name')];
    }

    /**
     * The text of a page message of the reservation, filled (the success and the state pages of the guest flow, stage C).
     *
     * @param array<string, mixed> $r a reservation row
     */
    public static function pageText(App $app, string $id, array $r): string
    {
        return self::inLanguage($app, $r, fn (): string => Messages::fill(Messages::text($app->settings(), $id, 'body', (string) ($r['language'] ?? '')), self::values($app, $r), $id));
    }

    /** @param array<string, mixed> $r @param array<string, string> $extra */
    private static function guest(App $app, array $r, string $id, array $extra = []): bool
    {
        if (trim((string) ($r['email'] ?? '')) === '') {
            return false;
        }

        return self::inLanguage($app, $r, fn (): bool => Messages::send($app, $id, (string) ($r['language'] ?? ''), (string) $r['email'], $extra + self::values($app, $r)));
    }

    /** Confirmed table: the cancel link and the calendar file. @param array<string, mixed> $r */
    public static function confirmation(App $app, array $r, string $token): bool
    {
        return self::guest($app, $r, 'reservation_confirmation', ['cancel link' => self::link($app, 'cancel', $token), 'calendar link' => self::link($app, 'ics', $token)]);
    }

    /** An open request was received: not confirmed, no calendar file, a link to withdraw it. @param array<string, mixed> $r */
    public static function requestReceived(App $app, array $r, string $token): bool
    {
        return self::guest($app, $r, 'reservation_request', ['withdraw link' => self::link($app, 'cancel', $token)]);
    }

    /** The restaurant accepted the request (the token is the renewed one, Reservations::renewToken). @param array<string, mixed> $r */
    public static function accepted(App $app, array $r, string $token): bool
    {
        return self::guest($app, $r, 'reservation_accepted', ['cancel link' => self::link($app, 'cancel', $token), 'calendar link' => self::link($app, 'ics', $token)]);
    }

    /** @param array<string, mixed> $r */
    public static function declined(App $app, array $r): bool
    {
        return self::guest($app, $r, 'reservation_declined', ['booking link' => self::bookingLink($app, $r)]);
    }

    /** @param array<string, mixed> $r */
    public static function expired(App $app, array $r): bool
    {
        return self::guest($app, $r, 'reservation_expired', ['booking link' => self::bookingLink($app, $r)]);
    }

    /** The team cancelled. @param array<string, mixed> $r */
    public static function cancelledByTeam(App $app, array $r): bool
    {
        return self::guest($app, $r, 'reservation_cancelled', ['booking link' => self::bookingLink($app, $r)]);
    }

    /**
     * The team is told: 'new' (a reservation; only when the area's mail is on), 'request' (an open request: always), 'cancelled' (the guest
     * cancelled; only when the area's mail is on) or 'withdrawn' (the guest took back a request: always). To the address of the area, else the
     * site e-mail; in the default language of the site, Reply-To is the guest.
     *
     * @param array<string, mixed> $r a reservation row
     */
    public static function notifyTeam(App $app, array $r, string $what): bool
    {
        $s = $app->settings();
        $area = Reservations::area($app->db(), (int) $r['area_id']);
        if ($area === null || (!in_array($what, ['request', 'withdrawn'], true) && !$area['notify'])) {
            return false;
        }
        $to = $area['notify_email'] !== null && filter_var($area['notify_email'], FILTER_VALIDATE_EMAIL) !== false ? (string) $area['notify_email'] : trim($s->get('site_email'));
        if ($to === '') {
            return false;
        }

        return Language::runWith(Language::defaults($s), function () use ($app, $r, $what, $to, $area): bool {
            $start = new \DateTimeImmutable((string) $r['starts_at']);
            $when = format_date($start) . ' ' . $start->format('H:i');
            $people = self::people((int) $r['party_size']);
            $lines = [t('Area') . ': ' . $area['name'], t('When') . ': ' . $when, t('People') . ': ' . $people, t('Guest') . ': ' . (string) $r['name'],
                t('Email') . ': ' . ((string) $r['email'] !== '' ? (string) $r['email'] : '—'), t('Phone') . ': ' . ((string) $r['phone'] !== '' ? (string) $r['phone'] : '—')];
            if ((string) $r['note'] !== '') {
                $lines[] = t('Note') . ': ' . (string) $r['note'];
            }
            $text = implode("\n", $lines);
            if ($what === 'request') {
                $text .= "\n\n" . t('The table is not confirmed. Accept or decline the request by %s.', ($r['hold_until'] ?? null) !== null ? format_date((string) $r['hold_until'], true) : '—');
            }
            $text .= "\n\n—\n" . t('The reservations of the day in the administration: %s', self::absolute($app, 'admin.php?module=reservations&date=' . $start->format('Y-m-d')));
            $subject = match ($what) {
                'request' => t('Request waiting for your answer: %s, %s', $when, $people),
                'cancelled' => t('Reservation cancelled: %s, %s', $when, $people),
                'withdrawn' => t('Request withdrawn: %s, %s', $when, $people),
                default => t('New reservation: %s, %s', $when, $people),
            };

            return Mail::send($app->settings(), $to, FormMail::subject($subject), $text, '', (string) $r['email'] !== '' ? ['Reply-To' => (string) $r['email']] : []);
        });
    }

    /**
     * The calendar file of a reservation (not for an open request: the caller asks for a confirmed one).
     *
     * @param array<string, mixed> $r a reservation row (find())
     */
    public static function ics(App $app, array $r, string $token): string
    {
        $s = $app->settings();
        $host = (string) (parse_url($s->get('site_url') !== '' ? $s->get('site_url') : $app->request->origin(), PHP_URL_HOST) ?: 'talea.invalid');
        $place = implode(', ', array_filter([$s->get('company_name'), ...Company::address($s)]));
        $cancel = self::link($app, 'cancel', $token);
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Talea//Reservation//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'BEGIN:VEVENT', 'UID:talea-reservation-' . (string) $r['public_id'] . '@' . $host, 'DTSTAMP:' . Calendar::utc((string) $r['created_at']),
            'DTSTART:' . Calendar::utc((string) $r['starts_at']), 'DTEND:' . Calendar::utc((string) $r['ends_at']),
            'SUMMARY:' . Calendar::escape(t('Table at %s', $s->get('site_name')))];
        if ($place !== '') {
            $lines[] = 'LOCATION:' . Calendar::escape($place);
        }
        $lines[] = 'DESCRIPTION:' . Calendar::escape(self::people((int) $r['party_size']) . "\n" . $cancel);
        $lines[] = 'URL:' . Calendar::escape($cancel);
        if (in_array($r['status'], ['cancelled', 'declined', 'withdrawn', 'expired'], true)) {
            $lines[] = 'STATUS:CANCELLED';
        }
        array_push($lines, 'END:VEVENT', 'END:VCALENDAR');

        return implode("\r\n", array_map(Calendar::fold(...), $lines)) . "\r\n";
    }
}
