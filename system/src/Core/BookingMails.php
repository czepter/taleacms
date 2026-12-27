<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Front\Company;
use Talea\Front\FormMail;

/**
 * The e-mails of appointment bookings (Core\Booking decides when). To the customer: Core\Messages with their own overridable texts (ids
 * booking_*), in the language the booking was made in. To the business: plain sentences in the site's default language. Everything goes
 * through Core\Mail::send (the queue) and says there until when it holds; Booking withdraws what an answer or a cancellation overtakes.
 */
final class BookingMails
{
    /** What the customer's messages of a booking carry while they wait in the queue (Mail::withdraw). @param array<string, mixed> $booking */
    public static function ref(array $booking): string
    {
        return 'booking:' . (int) $booking['id'];
    }

    /** The same for the messages to the business. @param array<string, mixed> $booking */
    public static function staffRef(array $booking): string
    {
        return 'booking-staff:' . (int) $booking['id'];
    }

    /** The final word on a booking (cancelled, declined): nothing overtakes it; not caught up after the appointment, unless it was given only then. @param array<string, mixed> $booking @return array{expires?: int} */
    private static function untilOver(array $booking): array
    {
        $end = (int) strtotime((string) $booking['ends_at']);

        return $end > time() ? ['expires' => $end] : [];
    }

    /**
     * After an attempt to send: one that failed may have waited for the mail server while another request cancelled or answered
     * the booking, which then found nothing to withdraw.
     *
     * @param array<string, mixed> $booking as it was when the message was written
     */
    private static function sent(App $app, array $booking, string $ref, bool $sent): bool
    {
        if (!$sent && $app->db()->value('SELECT status FROM {bookings} WHERE id = ?', [(int) $booking['id']]) !== $booking['status']) {
            Mail::withdraw($app->db(), $ref);
        }

        return $sent;
    }

    /** Runs a callback with the site texts in the customer's language version. @template T @param callable(): T $fn @return T */
    private static function inLanguage(App $app, array $booking, callable $fn): mixed
    {
        $language = (string) ($booking['language'] ?? '');

        return Language::runWith($language !== '' ? $language : Language::defaults($app->settings()), $fn);
    }

    /** The absolute address of a booking link (site_url, or the origin of the request). */
    public static function absolute(App $app, string $path): string
    {
        $s = $app->settings();

        return rtrim($s->get('site_url') !== '' ? $s->get('site_url') : $app->request->origin(), '/') . $app->url($path);
    }

    /** The place of the appointment: the company name and address from Business details. */
    public static function place(Settings $s): string
    {
        return implode(', ', array_filter([$s->get('company_name'), ...Company::address($s)]));
    }

    /**
     * The lines every customer e-mail shares: the service, the person, when, where.
     *
     * @return list<string>
     */
    private static function details(App $app, array $booking): array
    {
        $s = $app->settings();
        $lines = [t('Service') . ': ' . (string) ($booking['service'] ?? ''), t('With') . ': ' . (string) ($booking['staff'] ?? ''), t('When') . ': ' . Booking::when((string) $booking['starts_at'], (string) $booking['ends_at'])];
        if (self::place($s) !== '') {
            $lines[] = t('Where') . ': ' . self::place($s);
        }

        return $lines;
    }

    /**
     * Mails a customer message (Core\Messages) in their language: the details block, the date and the name stand in the placeholders.
     * Only a name that passed FormMail::isName goes in; the holder's own `$extra` ({message}, links, times) is added by the caller.
     *
     * @param array<string, string> $extra
     * @param array{expires?: int, cancel_until?: int} $queue see Messages::send()
     * @param bool $open false = the final word (untilOver); true = holds until the booking is cancelled or answered, and until it starts when $queue says nothing else
     */
    private static function mail(App $app, array $booking, string $id, array $extra = [], array $queue = [], bool $open = true): bool
    {
        if (($booking['email'] ?? '') === '') {
            return false;
        }

        if ($open) {
            $queue += ['ref' => self::ref($booking), 'expires' => (int) strtotime((string) $booking['starts_at'])];
        }

        return self::sent($app, $booking, self::ref($booking), self::inLanguage($app, $booking, fn (): bool => Messages::send($app, $id, (string) ($booking['language'] ?? ''), (string) $booking['email'], $extra + [
            'name' => FormMail::isName(trim((string) $booking['name'])) ? trim((string) $booking['name']) : '',
            'appointment' => implode("\n", self::details($app, $booking)),
            'service' => (string) ($booking['service'] ?? ''),
            'date' => format_date((string) $booking['starts_at'], true),
        ], [], $queue)));
    }

    /** The confirmation to the customer, in their language: the details, the .ics link and the cancel link with its deadline. */
    public static function sendConfirmation(App $app, array $booking): bool
    {
        if (($booking['token'] ?? '') === '') {
            return false;
        }

        $deadline = Booking::cancelDeadline($app->settings(), $booking);

        return self::mail($app, $booking, 'booking_confirmation', [
            'calendar link' => self::absolute($app, '_booking/ics/' . $booking['token']),
            'cancel link' => self::absolute($app, '_booking/cancel/' . $booking['token']),
            'cancel deadline' => format_date($deadline, true),
        ], ['cancel_until' => $deadline->getTimestamp()]);
    }

    /** The customer is told that the business cancelled. */
    public static function sendCancelled(App $app, array $booking): bool
    {
        return self::mail($app, $booking, 'booking_cancelled', [], self::untilOver($booking), false);
    }

    /** The reminder before the appointment, in the customer's language. */
    public static function sendReminder(App $app, array $booking): bool
    {
        return self::mail($app, $booking, 'booking_reminder');
    }

    /**
     * The business is told about a new or a cancelled booking: the person's e-mail, or the site e-mail when they have
     * none. In the site's default language, with a link to the booking in the administration.
     */
    public static function notifyStaff(App $app, array $booking, string $what): bool
    {
        $s = $app->settings();
        $recipient = filter_var((string) ($booking['staff_email'] ?? ''), FILTER_VALIDATE_EMAIL) !== false ? (string) $booking['staff_email'] : $s->get('site_email');
        if ($recipient === '') {
            return false;
        }

        return self::sent($app, $booking, self::staffRef($booking), Language::runWith(Language::defaults($s), function () use ($app, $booking, $what, $recipient, $s): bool {
            $customer = [t('Customer') . ': ' . (string) $booking['name'], t('Email') . ': ' . (string) $booking['email'], t('Phone') . ': ' . ((string) $booking['phone'] !== '' ? (string) $booking['phone'] : '—')];
            if ((string) $booking['note'] !== '') {
                $customer[] = t('Note') . ': ' . (string) $booking['note'];
            }
            $text = implode("\n", self::details($app, $booking)) . "\n\n" . implode("\n", $customer)
                . "\n\n—\n" . t('The booking in the administration: %s', self::absolute($app, 'admin.php?module=bookings&action=detail&id=' . $app->db()->publicId('bookings', (int) $booking['id'])));
            $when = Booking::when((string) $booking['starts_at'], (string) $booking['ends_at']);
            $subject = match ($what) {
                'cancelled' => t('Booking cancelled: %s, %s', (string) $booking['service'], $when),
                'pending' => t('Request waiting for your answer: %s, %s', (string) $booking['service'], $when),
                'hold_expired' => t('Still waiting for your answer: %s, %s', (string) $booking['service'], $when),
                'accepted' => t('The customer accepted the proposed time: %s, %s', (string) $booking['service'], $when),
                default => t('New booking: %s, %s', (string) $booking['service'], $when),
            };
            if ($what === 'pending' || $what === 'hold_expired') {
                $text .= "\n" . (BookingRequests::timePassed($booking) ? t('Its time has passed – propose other times or decline it there.') : t('Accept it, decline it or propose other times there.'));
            }

            return Mail::send($s, $recipient, $subject, $text, '', (string) $booking['email'] !== '' ? ['Reply-To' => (string) $booking['email']] : [],
                queue: self::untilOver($booking) + ($what === 'cancelled' ? [] : ['ref' => self::staffRef($booking)]));
        }));
    }

    /** The acknowledgement to the customer after a request: not a confirmation – the provider still has to say yes. */
    public static function sendPending(App $app, array $booking): bool
    {
        return self::mail($app, $booking, 'booking_pending');
    }

    /** The decline to the customer, with the provider's personal message when there is one. */
    public static function sendDeclined(App $app, array $booking, string $message): bool
    {
        return self::mail($app, $booking, 'booking_declined', ['message' => $message], self::untilOver($booking), false);
    }

    /**
     * The proposal to the customer: the other times and the link where they pick one.
     *
     * @param list<array{id: int, starts_at: string, ends_at: string}> $proposals
     */
    public static function sendProposal(App $app, array $booking, array $proposals, string $message): bool
    {
        if (($booking['token'] ?? '') === '') {
            return false;
        }

        return self::mail($app, $booking, 'booking_proposal', [
            'times' => implode("\n", array_map(fn (array $p): string => '– ' . Booking::when($p['starts_at'], $p['ends_at']), $proposals)),
            'message' => $message,
            'choose link' => self::absolute($app, '_booking/choose/' . $booking['token']),
        ], ['expires' => max(array_map(fn (array $p): int => (int) strtotime($p['starts_at']), $proposals))]);
    }
}
