<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Front\FormMail;

/**
 * Every text a visitor or customer reads from courses, bookings and table reservations is a message with a template the owner may change
 * (docs/superpowers/specs/2026-10-30-course-registration-design.md, "Customisable messages").
 *
 * - The template is built from t() in the language of the message, so a translation (and, for bookings, today's sentences)
 *   keeps working: nothing changes until someone edits a text.
 * - An override is a setting: `message_<id>_<part>` for the default language, `…_<language>` for a language version. Empty = the template.
 * - Placeholders use the syntax of Front\FormMail ({name}, {name|fallback}). Only the placeholders of the message are filled;
 *   a link whose placeholder the owner removed is added at the end.
 * - Callers pass only values that may stand in a mail to a visitor: a name that passed FormMail::isName, the holder's own
 *   {message}, and data of the site. Nothing else a visitor typed.
 */
final class Messages
{
    /** The longest own text of a message. */
    public const int MAX = 5000;

    /** @var array<string, array{group: string, kind: string, placeholders: list<string>, links: list<string>}> */
    public const array CATALOGUE = [
        'course_registered' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'dates', 'schedule', 'place', 'seats', 'site name'], 'links' => []],
        'course_request' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'dates', 'schedule', 'place', 'seats', 'site name'], 'links' => []],
        'course_waitlisted' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'dates', 'schedule', 'place', 'seats', 'site name'], 'links' => []],
        'course_confirmed' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'dates', 'schedule', 'place', 'seats', 'site name'], 'links' => []],
        'course_declined' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'message', 'site name'], 'links' => []],
        'course_moved_up' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'dates', 'schedule', 'place', 'seats', 'site name'], 'links' => []],
        'course_cancelled' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'message', 'site name'], 'links' => []],
        'course_course_cancelled' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'dates', 'message', 'site name'], 'links' => ['take-over links']],
        'course_already' => ['group' => 'courses', 'kind' => 'mail', 'placeholders' => ['name', 'course', 'site name'], 'links' => []],
        'course_thanks_registered' => ['group' => 'courses', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'course_thanks_request' => ['group' => 'courses', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'course_thanks_waitlisted' => ['group' => 'courses', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'course_full' => ['group' => 'courses', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'course_closed' => ['group' => 'courses', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'course_take_over' => ['group' => 'courses', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        // {date} is the start of the appointment ("2 Nov 2026 10:00"), {appointment} the service, person, time and place lines
        'booking_confirmation' => ['group' => 'bookings', 'kind' => 'mail', 'placeholders' => ['name', 'appointment', 'service', 'date', 'cancel deadline', 'site name'], 'links' => ['cancel link', 'calendar link']],
        'booking_pending' => ['group' => 'bookings', 'kind' => 'mail', 'placeholders' => ['name', 'appointment', 'service', 'date', 'site name'], 'links' => []],
        'booking_declined' => ['group' => 'bookings', 'kind' => 'mail', 'placeholders' => ['name', 'appointment', 'service', 'date', 'message', 'site name'], 'links' => []],
        'booking_proposal' => ['group' => 'bookings', 'kind' => 'mail', 'placeholders' => ['name', 'appointment', 'service', 'date', 'times', 'message', 'site name'], 'links' => ['choose link']],
        'booking_cancelled' => ['group' => 'bookings', 'kind' => 'mail', 'placeholders' => ['name', 'appointment', 'service', 'date', 'site name'], 'links' => []],
        'booking_reminder' => ['group' => 'bookings', 'kind' => 'mail', 'placeholders' => ['name', 'appointment', 'service', 'date', 'site name'], 'links' => []],
        'booking_thanks' => ['group' => 'bookings', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'booking_pending_thanks' => ['group' => 'bookings', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'booking_cancel_page' => ['group' => 'bookings', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        // table reservations (Core\ReservationMails): {people} = "4 people", {phone} = the phone of the business, else the site e-mail, {deadline} = when an open request is answered at the latest
        'reservation_confirmation' => ['group' => 'reservations', 'kind' => 'mail', 'placeholders' => ['name', 'weekday', 'date', 'time', 'people', 'area', 'phone', 'site name'], 'links' => ['cancel link', 'calendar link']],
        'reservation_request' => ['group' => 'reservations', 'kind' => 'mail', 'placeholders' => ['name', 'weekday', 'date', 'time', 'people', 'area', 'deadline', 'phone', 'site name'], 'links' => ['withdraw link']],
        'reservation_accepted' => ['group' => 'reservations', 'kind' => 'mail', 'placeholders' => ['name', 'weekday', 'date', 'time', 'people', 'area', 'phone', 'site name'], 'links' => ['cancel link', 'calendar link']],
        'reservation_declined' => ['group' => 'reservations', 'kind' => 'mail', 'placeholders' => ['name', 'weekday', 'date', 'time', 'people', 'area', 'phone', 'site name'], 'links' => ['booking link']],
        'reservation_expired' => ['group' => 'reservations', 'kind' => 'mail', 'placeholders' => ['name', 'weekday', 'date', 'time', 'people', 'area', 'phone', 'site name'], 'links' => ['booking link']],
        'reservation_cancelled' => ['group' => 'reservations', 'kind' => 'mail', 'placeholders' => ['name', 'weekday', 'date', 'time', 'people', 'area', 'phone', 'site name'], 'links' => ['booking link']],
        'reservation_thanks' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'reservation_thanks_details' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => ['weekday', 'date', 'time', 'people', 'area', 'email', 'phone', 'site name'], 'links' => []],
        'reservation_request_thanks' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'reservation_request_details' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => ['weekday', 'date', 'time', 'people', 'area', 'deadline', 'email', 'phone', 'site name'], 'links' => []],
        'reservation_accepted_page' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'reservation_declined_page' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'reservation_expired_page' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'reservation_withdrawn_page' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'reservation_cancel_page' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => [], 'links' => []],
        'reservation_cancel_late' => ['group' => 'reservations', 'kind' => 'page', 'placeholders' => ['phone', 'site name'], 'links' => []],
    ];

    /** The built-in text of a part ('subject' | 'body') in the current language; '' for the subject of a page text. */
    public static function template(string $id, string $part): string
    {
        $hello = t('Hello {name|there},') . "\n\n";
        $subject = match ($id) {
            'course_registered' => t('You are registered: {course}'),
            'course_request' => t('We have your request: {course}'),
            'course_waitlisted' => t('Waiting list: {course}'),
            'course_confirmed' => t('Confirmed: {course}'),
            'course_already' => t('Already registered: {course}'),
            'course_declined' => t('Your request: {course}'),
            'course_moved_up' => t('A seat for you: {course}'),
            'course_cancelled' => t('Cancelled: your registration for {course}'),
            'course_course_cancelled' => t('Cancelled: {course}'),
            'booking_confirmation' => t('Your appointment on %s – %s', '{date}', '{site name}'),
            'booking_pending' => t('We received your request for %s – %s', '{date}', '{site name}'),
            'booking_declined' => t('Your request for %s – %s', '{date}', '{site name}'),
            'booking_proposal' => t('Other times for your request – %s', '{site name}'),
            'booking_cancelled' => t('Your appointment on %s was cancelled – %s', '{date}', '{site name}'),
            'booking_reminder' => t('Reminder: your appointment on %s – %s', '{date}', '{site name}'),
            'reservation_confirmation' => t('Your reservation at %s on %s, %s', '{site name}', '{date}', '{time}'),
            'reservation_request' => t('Your request at %s: %s, %s (not yet confirmed)', '{site name}', '{date}', '{time}'),
            'reservation_accepted' => t('Confirmed: your table at %s on %s, %s', '{site name}', '{date}', '{time}'),
            'reservation_declined' => t('Your request at %s on %s: unfortunately not possible', '{site name}', '{date}'),
            'reservation_expired' => t('Your request at %s on %s was not confirmed', '{site name}', '{date}'),
            'reservation_cancelled' => t('Your reservation at %s on %s was cancelled', '{site name}', '{date}'),
            default => '',
        };
        if ($part === 'subject') {
            return $subject;
        }

        return match ($id) {
            'course_registered' => $hello . t('you are registered for {course}: {seats} from {dates}, {schedule}, {place}.') . "\n\n" . t('Contract and payment are arranged on site.'),
            'course_request' => $hello . t('we have your request for {course}: {seats} from {dates}, {schedule}, {place}.') . "\n\n" . t('Your seat is held. We will confirm it by e-mail.'),
            'course_waitlisted' => $hello . t('you are on the waiting list for {course}: {seats} from {dates}, {schedule}, {place}.') . "\n\n" . t('We will e-mail you as soon as a seat is free.'),
            'course_confirmed' => $hello . t('your registration for {course} is confirmed: {seats} from {dates}, {schedule}, {place}.') . "\n\n" . t('Contract and payment are arranged on site.'),
            'course_declined' => $hello . t('unfortunately we cannot offer you a seat in {course}.') . "\n\n{message}",
            'course_moved_up' => $hello . t('a seat in {course} is free for you: {seats} from {dates}, {schedule}, {place}.') . "\n\n" . t('If you no longer want it, please tell us by replying to this e-mail.'),
            'course_cancelled' => $hello . t('your registration for {course} has been cancelled.') . "\n\n{message}",
            'course_course_cancelled' => $hello . t('we are sorry, {course} ({dates}) is cancelled.') . "\n\n{message}\n\n{take-over links}",
            'course_thanks_registered' => t('You are registered. We have sent the details to your e-mail address.'),
            'course_thanks_request' => t('We have your request. Your seat is held; we will confirm it by e-mail.'),
            'course_thanks_waitlisted' => t('You are on the waiting list. We will e-mail you as soon as a seat is free.'),
            'course_full' => t('This course is full. Join the waiting list and we will e-mail you when a seat is free.'),
            'course_closed' => t('Registration for this course has closed.'),
            'course_already' => $hello . t('we already have a registration with this e-mail address for {course}. If you want to change it, please contact us.'),
            'course_take_over' => t('We register you with the details of your cancelled registration.'),
            // the sentences of Core\Booking and Front\Booking, so their translations (and today's mails) carry over
            'booking_confirmation' => t('Thank you, your appointment is booked.') . "\n\n{appointment}"
                . "\n\n" . t('Add it to your calendar: %s', '{calendar link}')
                . "\n\n" . t('If you cannot come, cancel the appointment by %s with this link: %s', '{cancel deadline}', '{cancel link}'),
            'booking_pending' => t('Thank you, we have received your request for an appointment. We will check it and get back to you – it is not confirmed yet.') . "\n\n{appointment}",
            'booking_declined' => t('Unfortunately we cannot offer you the requested time. We are sorry.') . "\n\n{message}\n\n{appointment}",
            'booking_proposal' => t('Unfortunately we cannot offer you the requested time, but these times are free:') . "\n\n{times}\n\n{message}"
                . "\n\n" . t('Pick one with this link: %s', '{choose link}')
                . "\n\n" . t('Your original request:') . "\n{appointment}",
            'booking_cancelled' => t('We are sorry – we had to cancel your appointment. Please book another time on our site, or contact us.') . "\n\n{appointment}",
            'booking_reminder' => t('A reminder of your appointment with us.') . "\n\n{appointment}",
            'booking_thanks' => t('Thank you, your appointment is booked. A confirmation with the details and a cancel link is on its way to your e-mail.'),
            'booking_pending_thanks' => t('Thank you, we have received your request and will get back to you soon. A note is on its way to your e-mail.'),
            'booking_cancel_page' => t('Your appointment is cancelled. You are welcome to book another time.'),
            // table reservations: the sentences of Ida's guest flow
            'reservation_confirmation' => $hello . t('your table for {people} is reserved: {weekday}, {date} at {time}.') . "\n\n"
                . t('If anything changes, please cancel here: %s. This helps us give the table to other guests. See you soon!', '{cancel link}')
                . "\n\n" . t('Add it to your calendar: %s', '{calendar link}'),
            'reservation_request' => $hello . t('we have received your request for {people} on {weekday}, {date} at {time}. It is not confirmed yet. You will hear from us by {deadline}.') . "\n\n"
                . t('No need any more? Withdraw it here: %s', '{withdraw link}'),
            'reservation_accepted' => $hello . t('it works: your table for {people} on {weekday}, {date} at {time} is reserved.') . "\n\n"
                . t('If anything changes, please cancel here: %s. See you soon!', '{cancel link}')
                . "\n\n" . t('Add it to your calendar: %s', '{calendar link}'),
            'reservation_declined' => $hello . t('unfortunately we cannot offer you a table for {people} on {weekday}, {date} at {time}. Nothing is reserved.') . "\n\n"
                . t('Feel free to pick another date: %s. Or call us: {phone}.', '{booking link}'),
            'reservation_expired' => $hello . t('we did not manage to answer your request for {date}, {time} in time. Nothing is reserved.') . "\n\n"
                . t('Call us ({phone}) or choose a new date: %s. We are sorry.', '{booking link}'),
            'reservation_cancelled' => $hello . t('we are sorry, we had to cancel your reservation for {people} on {weekday}, {date} at {time}.') . "\n\n"
                . t('Please book another time on our site: %s, or call us: {phone}.', '{booking link}'),
            'reservation_thanks' => t('Your table is reserved.'),
            'reservation_thanks_details' => t('{weekday}, {date} at {time} for {people}. We have sent you a confirmation to {email}.'),
            'reservation_request_thanks' => t('Your request has reached us.'),
            'reservation_request_details' => t('{weekday}, {date} at {time} for {people}. The table is not confirmed yet. You will get an answer by {deadline} at {email}.'),
            'reservation_accepted_page' => t('Your table is confirmed.'),
            'reservation_declined_page' => t('This request was not accepted. Nothing is reserved.'),
            'reservation_expired_page' => t('This request has expired. Nothing is reserved.'),
            'reservation_withdrawn_page' => t('Your request is withdrawn. Nothing is reserved.'),
            'reservation_cancel_page' => t('Your reservation is cancelled. We hope to see you again soon.'),
            'reservation_cancel_late' => t('Online cancelling is no longer possible. Please call us: {phone}.'),
            default => '',
        };
    }

    /** The name of a message in the settings screen. */
    public static function title(string $id): string
    {
        return match ($id) {
            'course_registered' => t('Registered'), 'course_request' => t('Request received'), 'course_waitlisted' => t('On the waiting list'),
            'course_confirmed' => t('Confirmed'), 'course_declined' => t('Declined'), 'course_moved_up' => t('Moved up from the waiting list'),
            'course_cancelled' => t('Registration cancelled'), 'course_course_cancelled' => t('Course cancelled, other courses offered'), 'course_already' => t('Already registered'),
            'course_thanks_registered' => t('Thank you: registered'), 'course_thanks_request' => t('Thank you: request'), 'course_thanks_waitlisted' => t('Thank you: waiting list'),
            'course_full' => t('Course full'), 'course_closed' => t('Registration closed'), 'course_take_over' => t('Taking over a seat'),
            'booking_confirmation' => t('Appointment confirmed'), 'booking_pending' => t('Request received'), 'booking_declined' => t('Request declined'),
            'booking_proposal' => t('Other times proposed'), 'booking_cancelled' => t('Appointment cancelled by us'), 'booking_reminder' => t('Reminder'),
            'booking_thanks' => t('Thank you: booked'), 'booking_pending_thanks' => t('Thank you: request'), 'booking_cancel_page' => t('Appointment cancelled on the cancel page'),
            'reservation_confirmation' => t('Table reserved'), 'reservation_request' => t('Request received'), 'reservation_accepted' => t('Request accepted'),
            'reservation_declined' => t('Request declined'), 'reservation_expired' => t('Request ran out without an answer'), 'reservation_cancelled' => t('Reservation cancelled by us'),
            'reservation_thanks' => t('Thank you: reserved'), 'reservation_thanks_details' => t('Thank you: reserved, the details'), 'reservation_request_thanks' => t('Thank you: request'),
            'reservation_request_details' => t('Thank you: request, the details'), 'reservation_accepted_page' => t('Request accepted, on the guest page'), 'reservation_declined_page' => t('Request declined, on the guest page'),
            'reservation_expired_page' => t('Request ran out, on the guest page'), 'reservation_withdrawn_page' => t('Request withdrawn'), 'reservation_cancel_page' => t('Reservation cancelled on the cancel page'),
            'reservation_cancel_late' => t('Too late to cancel online'),
            default => $id,
        };
    }

    /** The parts of a message: a mail has a subject and a text, a page only a text. @return list<string> */
    public static function parts(string $id): array
    {
        return (self::CATALOGUE[$id]['kind'] ?? '') === 'mail' ? ['subject', 'body'] : ['body'];
    }

    /** The message, part and language a settings key stands for (`message_<id>_<part>[_<language>]`); null when it is none. @return array{id: string, part: string, language: string}|null */
    public static function parseKey(string $key): ?array
    {
        if (preg_match('/^message_([a-z_]+)_(subject|body)(?:_(' . Language::TAG . '))?$/D', $key, $m) !== 1 || !isset(self::CATALOGUE[$m[1]]) || !in_array($m[2], self::parts($m[1]), true)) {
            return null;
        }

        return ['id' => $m[1], 'part' => $m[2], 'language' => $m[3] ?? ''];
    }

    /** The own texts that are set (key => text): the messages that differ from their template. @return array<string, string> */
    public static function overrides(Settings $s): array
    {
        $out = [];
        foreach ($s->db()->pairs('SELECT name, value FROM {settings}') as $key => $value) {
            if (self::parseKey((string) $key) !== null && trim((string) $value) !== '') {
                $out[(string) $key] = (string) $value;
            }
        }
        ksort($out);

        return $out;
    }

    /** Whether at least one message group is active (short-circuits before querying collections when bookings or reservations is enabled). */
    public static function hasAny(Db $db, Settings $s): bool
    {
        return Extensions::isEnabled($s, 'bookings') || Extensions::isEnabled($s, 'reservations') || self::hasCourseCollection($db);
    }

    /** The groups the Messages screen offers: courses once a collection is a calendar, bookings while the feature is on. @return list<string> */
    public static function groups(Db $db, Settings $s): array
    {
        $groups = [];
        if (self::hasCourseCollection($db)) {
            $groups[] = 'courses';
        }
        if (Extensions::isEnabled($s, 'bookings')) {
            $groups[] = 'bookings';
        }
        if (Extensions::isEnabled($s, 'reservations')) {
            $groups[] = 'reservations';
        }

        return $groups;
    }

    /** Whether any collection is a calendar (reads only preset and fields, never the template build blobs). */
    private static function hasCourseCollection(Db $db): bool
    {
        foreach ($db->all("SELECT preset, fields FROM {collections} WHERE preset <> ''") as $row) {
            $row['fields'] = json_decode((string) $row['fields'], true) ?: [];
            if (Calendar::fields($row) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Example values for a test mail: in brackets, never a realistic person or figure. @return array<string, string> */
    public static function sample(string $id): array
    {
        $values = [];
        foreach ([...self::CATALOGUE[$id]['placeholders'], ...self::CATALOGUE[$id]['links']] as $name) {
            $values[$name] = $name === 'name' ? '[Participant’s name]' : '[' . ucfirst($name) . ']';
        }
        unset($values['site name']);

        return $values;
    }

    /** Is the value the template of its language (a form filled with it, or a client that sends it back unchanged)? Then it is no own text. */
    public static function isTemplate(Settings $s, string $key, string $value): bool
    {
        $m = self::parseKey($key);

        return $m !== null && str_replace("\r\n", "\n", trim($value)) === Language::runWith($m['language'] !== '' ? $m['language'] : Language::defaults($s), fn (): string => trim(self::template($m['id'], $m['part'])));
    }

    /** The setting that holds an own text: `message_<id>_<part>`, with `_<language>` for a language version. */
    public static function key(string $id, string $part, string $language = ''): string
    {
        return 'message_' . $id . '_' . $part . ($language !== '' ? '_' . $language : '');
    }

    /**
     * The text to send or show: the own text of that language, for the default language the base key, else the translated template.
     * `$language` '' = the default language of the site (so is its own code).
     */
    public static function text(Settings $s, string $id, string $part, string $language): string
    {
        $default = Language::defaults($s);
        $language = $language === $default ? '' : $language;
        $own = trim($s->get(self::key($id, $part, $language)));

        return $own !== '' ? $own : Language::runWith($language !== '' ? $language : $default, fn (): string => self::template($id, $part));
    }

    /**
     * Fills the placeholders of the message with `$values` (name => text; a missing or empty value takes the {name|fallback}),
     * leaves everything else as it is, and (for a body, not a subject) adds each link whose placeholder is not in the text at the end.
     *
     * @param array<string, string> $values
     */
    public static function fill(string $text, array $values, string $id, bool $appendLinks = true): string
    {
        $m = self::CATALOGUE[$id];
        $links = [];
        foreach ($m['links'] as $link) {
            $value = trim($values[$link] ?? '');
            if ($appendLinks && $value !== '' && !self::mentions($text, $link)) {
                $links[] = $value;
            }
        }
        $known = [];
        foreach ([...$m['placeholders'], ...$m['links']] as $name) {
            $known[$name] = ($values[$name] ?? '');
        }
        // a link that was not given keeps its placeholder visible instead of vanishing silently; one given as '' (nothing to link) vanishes
        $known = array_filter($known, fn (string $v, string $name): bool => $v !== '' || !in_array($name, $m['links'], true) || array_key_exists($name, $values), ARRAY_FILTER_USE_BOTH);
        $text = FormMail::fill($text, [], [], true, $known);
        $text = rtrim((string) preg_replace("/\n{3,}/", "\n\n", $text)); // an empty {message} or link leaves no gap
        foreach ($links as $link) {
            $text = rtrim($text) . "\n\n" . $link;
        }

        return $text;
    }

    /** An error text naming the first placeholder the message does not have, else null. */
    public static function check(string $id, string $value): ?string
    {
        $m = self::CATALOGUE[$id] ?? null;
        if ($m === null) {
            return t('Unknown message.');
        }
        $allowed = array_map('mb_strtolower', [...$m['placeholders'], ...$m['links']]);
        preg_match_all(FormMail::TOKEN, $value, $found);
        foreach ($found[1] as $name) {
            if (!in_array(mb_strtolower(trim($name)), $allowed, true)) {
                return t('Unknown placeholder {%s}. Available: %s', trim($name), $allowed === [] ? t('none') : '{' . implode('}, {', [...$m['placeholders'], ...$m['links']]) . '}');
            }
        }

        return null;
    }

    /**
     * Mails a message to a person in their language: subject and body filled, the site signature added.
     *
     * @param array<string, string> $values   see fill(); 'site name' is added here
     * @param array<string, string> $headers
     * @param array{ref?: string, expires?: int, cancel_until?: int} $queue 'ref' and 'expires' as in Mail::send(); 'cancel_until' = the moment
     *        (Unix time) the {cancel link} works until: sent later, right away or from the queue, the message is the one of afterDeadline()
     */
    public static function send(App $app, string $id, string $language, string $to, array $values, array $headers = [], array $queue = []): bool
    {
        $s = $app->settings();
        $values += ['site name' => $s->get('site_name')];
        // ponytail: the signature address is the setting site_url, else the origin of the request (as Core\BookingMails::absolute)
        $site = rtrim($s->get('site_url') !== '' ? $s->get('site_url') : $app->request->origin(), '/');
        $default = Language::defaults($s);

        return (bool) Language::runWith($language !== '' ? $language : $default, function () use ($s, $id, $language, $to, $values, $headers, $site, $queue): bool {
            $make = fn (string $subject, string $body, array $values): array => ['subject' => FormMail::subject(self::fill($subject, $values, $id, false)),
                'text' => self::fill($body, $values, $id) . "\n\n—\n" . $values['site name'] . "\n" . $site];
            [$subject, $body] = [self::text($s, $id, 'subject', $language), self::text($s, $id, 'body', $language)];
            if (isset($queue['cancel_until'])) {
                $queue['late'] = ['from' => $queue['cancel_until']] + $make(array_intersect(self::CANCELLING, self::names($subject)) === [] ? $subject : self::template($id, 'subject'),
                    self::afterDeadline($body, t('If you cannot come, please contact us: %s', self::contact($s))), ['cancel link' => ''] + $values);
                unset($queue['cancel_until']);
            }
            $mail = $make($subject, $body, $values);

            return Mail::send($s, $to, $mail['subject'], $mail['text'], '', $headers, queue: $queue);
        });
    }

    /** The placeholders of a message that offer to cancel online. */
    private const array CANCELLING = ['cancel link', 'cancel deadline'];

    /**
     * The text of a message, the template or the owner's own, once online cancelling has closed: the first paragraph with one of the CANCELLING
     * placeholders gives way to $contact, further ones go. The whole paragraph, because the words around the placeholder offer the same ("Plans
     * changed? You can cancel here:"), and a paragraph that leads to it with a colon goes too. What else such a paragraph said by a placeholder
     * (the appointment, the date) is kept as a line of its own. A text without these placeholders gets $contact at the end, where fill() would add the link.
     */
    private static function afterDeadline(string $text, string $contact): string
    {
        $kept = [];
        $cut = '';
        $place = null;
        foreach (preg_split('/\R\h*\R\s*/u', $text) ?: [$text] as $paragraph) {
            if (array_intersect(self::CANCELLING, self::names($paragraph)) === []) {
                $kept[] = $paragraph;
                continue;
            }
            if ($kept !== [] && str_ends_with(rtrim(end($kept)), ':') && count($kept) - 1 !== $place) {
                $cut .= array_pop($kept);
            }
            $cut .= $paragraph;
            if ($place === null) {
                $place = count($kept);
                $kept[] = $contact;
            }
        }
        if ($place === null) {
            return implode("\n\n", [...$kept, $contact]);
        }
        $lost = array_diff(self::names($cut), self::names(implode("\n", $kept)), self::CANCELLING, ['calendar link', 'name', 'phone', 'site name']); // fill() adds the calendar link
        if (in_array('appointment', [...$lost, ...self::names(implode("\n", $kept))], true)) {
            $lost = array_diff($lost, ['service', 'date']); // {appointment} says both
        }
        if ($lost !== []) {
            array_splice($kept, $place, 0, ['{' . implode('}, {', $lost) . '}']);
        }

        return implode("\n\n", $kept);
    }

    /** How to reach the business: its phone and e-mail (Business details), else the address an answer to its e-mails goes to. */
    private static function contact(Settings $s): string
    {
        $email = array_find([$s->get('company_email'), $s->get('mail_reply_to'), $s->get('mail_from'), $s->get('site_email')], fn (string $address): bool => trim($address) !== '');

        return implode(', ', array_filter([trim($s->get('company_phone')), trim((string) $email)]));
    }

    /** The names of the placeholders in a text, in lower case. @return list<string> */
    private static function names(string $text): array
    {
        preg_match_all(FormMail::TOKEN, $text, $found);

        return array_values(array_unique(array_map(fn (string $n): string => mb_strtolower(trim($n)), $found[1])));
    }

    private static function mentions(string $text, string $name): bool
    {
        return in_array($name, self::names($text), true);
    }
}
