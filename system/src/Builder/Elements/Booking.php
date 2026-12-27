<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Builder\Context;
use Talea\Builder\Element;
use Talea\Builder\Renderer;
use Talea\Core\Antispam;
use Talea\Core\Booking as Bookings;
use Talea\Front\Cache;

/**
 * Online booking of an appointment (3.0, Core\Booking): the visitor picks a service, a person (or anyone), a day and a
 * free time, leaves a name, e-mail and phone and agrees to the processing. Sent to /_booking (Front\Booking).
 *
 * The server renders a plain form that works without image/web.js: the services and people as radio buttons and a
 * select of the next free times of the chosen service (?booking=<id>&service=<service> reloads it for another service).
 * With the script the select becomes a small month calendar of days with free times (/_booking/days) and the times of
 * the chosen day (/_booking/slots).
 */
final class Booking extends Element
{
    public const string TYPE = 'booking';
    public const string NAME = 'Booking';
    public const string DESCRIPTION = 'Online booking of an appointment: a service, a person, a day and a free time – the bookings are in Bookings and arrive by e-mail.';
    public const string ICON = 'form';
    public const string GROUP = 'Dynamic';
    public const string EXTENSION = 'bookings';
    public const array HTML_TAGS = ['form'];

    /** What the form shows of a single service (nothing to choose): the slim variants leave out the heading, the description or both. */
    public const array SINGLE_SERVICE = ['' => 'heading, name and description', 'no_heading' => 'name and description', 'no_description' => 'heading and name', 'name' => 'only the name', 'none' => 'nothing'];

    /** How many of the next free times the plain form offers. */
    private const int FALLBACK_SLOTS = 40;

    public static function properties(): array
    {
        return [
            'service' => ['type' => 'number', 'label' => 'Service (id from Bookings → Services; 0 = the visitor chooses)', 'default' => 0, 'min' => 0, 'max' => 1000000],
            'single_service' => ['type' => 'choice', 'label' => 'When there is only one service, show', 'default' => '', 'options' => self::SINGLE_SERVICE],
            'staff_member' => ['type' => 'number', 'label' => 'Person (id from Bookings → People; 0 = the visitor chooses, or anyone)', 'default' => 0, 'min' => 0, 'max' => 1000000],
            'button_text' => ['type' => 'text', 'label' => 'Button text', 'default' => t('Book the appointment'), 'max' => 80],
            'thank_you' => ['type' => 'text', 'label' => 'Thank-you message', 'default' => t('Thank you, your appointment is booked. A confirmation with the details and a cancel link is on its way to your e-mail.'), 'max' => 400],
            'thank_you_page' => ['type' => 'link', 'label' => 'After booking, go to a page (empty = thank-you message in place of the form; a request that still needs confirmation always shows its message)', 'default' => ''],
            'consent' => ['type' => 'text', 'label' => 'Consent text (a required checkbox)', 'default' => t('I agree to the processing of my personal data for the purpose of this appointment.'), 'max' => 300],
        ];
    }

    public static function baseCss(): string
    {
        return '.tl-booking { display: grid; gap: var(--tl-space-m); color: var(--tl-on, currentColor); --tl-form-focus: var(--tl-on); }
.tl-booking, .tl-booking-done { scroll-margin-top: 6rem; }
.tl-booking fieldset { display: grid; gap: var(--tl-space-2xs); margin: 0; padding: 0; border: 0; }
.tl-booking legend { margin-block-end: var(--tl-space-2xs); padding: 0; font-weight: 600; }
.tl-booking-options { display: grid; gap: var(--tl-space-2xs); }
.tl-booking-options label { display: flex; gap: var(--tl-space-xs); align-items: flex-start; padding: 0.6em 0.9em; border: 1px solid var(--tl-color-line); border-radius: var(--tl-radius); cursor: pointer; color: var(--tl-on, currentColor); }
.tl-booking-options label:has(:checked) { border-color: var(--tl-color-primary); background: var(--tl-card-soft, var(--tl-color-primary-soft)); color: var(--tl-card-text, currentColor); }
.tl-booking-options input { margin-block-start: 0.3em; accent-color: var(--tl-color-primary); }
.tl-booking-options small, .tl-booking-service small { display: block; color: var(--tl-on, var(--tl-color-muted)); }
.tl-booking-options label:has(:checked) small { color: var(--tl-card-text, var(--tl-color-muted)); }
.tl-booking-service { margin: 0; }
.tl-booking-calendar { display: grid; gap: var(--tl-space-xs); }
.tl-booking-month { display: flex; align-items: center; justify-content: space-between; gap: var(--tl-space-xs); font-weight: 600; color: var(--tl-on, currentColor); }
.tl-booking-month button { padding: 0.3em 0.7em; border: 1px solid var(--tl-color-line); border-radius: var(--tl-radius); background: var(--tl-color-background); color: var(--tl-card-text, currentColor); font: inherit; cursor: pointer; }
.tl-booking-days { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; }
.tl-booking-days span, .tl-booking-days button { display: grid; place-items: center; min-height: 2.4em; border: 0; border-radius: var(--tl-radius); background: none; color: inherit; font: inherit; }
.tl-booking-days span { color: var(--tl-on, var(--tl-color-muted)); font-size: var(--tl-step--1); }
.tl-booking-days button { background: var(--tl-card-surface, var(--tl-color-surface)); color: var(--tl-card-text, currentColor); cursor: pointer; }
.tl-booking-days button:disabled { background: none; color: var(--tl-on, var(--tl-color-muted)); cursor: default; text-decoration: line-through; }
.tl-booking-days button[aria-pressed="true"], .tl-booking-times button[aria-pressed="true"] { background: var(--tl-color-primary); color: var(--tl-color-on-primary); box-shadow: var(--tl-sel-ring, none); }
.tl-booking-days button[aria-pressed="true"]:not(:disabled), .tl-booking-times button[aria-pressed="true"] { text-decoration: underline 2px; text-underline-offset: 0.25em; }
.tl-booking-times { display: flex; flex-wrap: wrap; gap: var(--tl-space-2xs); }
.tl-booking-times button { padding: 0.5em 0.9em; border: 1px solid var(--tl-color-line); border-radius: var(--tl-radius); background: var(--tl-color-background); color: var(--tl-card-text, currentColor); font: inherit; cursor: pointer; }
:where(.tl-booking) :focus-visible { outline-color: var(--tl-on, var(--tl-accent, #1f4fe0)); outline-offset: var(--tl-focus-offset, 2px); }
.tl-booking-options label:has(:checked) :focus-visible { outline-color: var(--tl-card-text, var(--tl-accent, #1f4fe0)); outline-offset: 2px; }
.tl-booking-days button:focus-visible, .tl-booking-times button:focus-visible { z-index: 1; box-shadow: var(--tl-focus-halo, none); }
.tl-booking-days button[aria-pressed="true"]:focus-visible, .tl-booking-times button[aria-pressed="true"]:focus-visible { box-shadow: var(--tl-focus-selected, var(--tl-sel-ring, none)); }
.tl-booking-selected { margin: 0; font-weight: 600; }
.tl-booking-step:disabled, .tl-booking [type="submit"]:disabled { opacity: .55; cursor: not-allowed; }
.tl-booking .tl-field { display: grid; gap: var(--tl-space-2xs); margin: 0; }
.tl-booking .tl-field > label { font-weight: 600; }
.tl-booking .tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-booking .tl-field select, .tl-booking .tl-field textarea { box-sizing: border-box; width: 100%; padding: 0.7em 0.9em; border: 1px solid var(--tl-field-line, color-mix(in oklab, var(--tl-color-text) 60%, var(--tl-color-background))); border-radius: var(--tl-radius); background: var(--tl-color-background); color: var(--tl-color-text); font: inherit; }
.tl-booking .tl-field :is(input, select, textarea):user-invalid:not([type="checkbox"]):not([type="radio"]) { border-color: color-mix(in oklch, #c4281c 80%, var(--tl-color-text)); box-shadow: 0 0 0 1px color-mix(in oklch, #c4281c 80%, var(--tl-color-text)), var(--tl-error-halo, 0 0 #0000), var(--tl-autofill, 0 0 #0000); }
.tl-booking ::placeholder { color: var(--tl-color-muted); opacity: 1; }
.tl-booking :autofill { --tl-autofill: inset 0 0 0 100vmax light-dark(#e8f0fe, color-mix(in srgb, rgb(70 90 126) 40%, var(--tl-color-background))); box-shadow: var(--tl-autofill); }
.tl-booking .tl-field-consent label { display: flex; gap: var(--tl-space-xs); align-items: flex-start; font-weight: 400; }
.tl-booking .tl-field-consent input { margin-block-start: 0.3em; accent-color: var(--tl-color-primary); }
.tl-booking .tl-required { color: var(--tl-mark-on, var(--tl-on, var(--tl-color-primary))); background-color: var(--tl-mark-ground, transparent); box-shadow: 0 0 0 0.15em var(--tl-mark-ground, transparent); }
.tl-booking .tl-field-policy { -webkit-text-fill-color: var(--tl-on, var(--tl-link, currentColor)); text-decoration-color: var(--tl-on, var(--tl-link, currentColor)); }
.tl-booking-error, .tl-booking-done { margin: 0; padding: var(--tl-space-m); border-radius: var(--tl-radius); }
.tl-booking-done { background: var(--tl-card-soft, var(--tl-color-primary-soft)); color: var(--tl-card-text, var(--tl-color-text)); }
.tl-booking-error { background: color-mix(in oklch, #c4281c 12%, var(--tl-color-background)); color: color-mix(in oklch, #c4281c 60%, var(--tl-color-text)); }
.tl-booking-empty { margin: 0; color: var(--tl-on, var(--tl-color-muted)); }
.tl-booking [hidden] { display: none !important; }' . "\n" . Form::selectCss('.tl-booking .tl-field'); // the display of the calendar, the times and the fallback field would otherwise beat the hidden attribute
    }

    /** The anchor the page returns to after sending: the same as the id the form gets when rendered. */
    public static function anchor(array $p): string
    {
        return $p['anchor'] ?? (!empty($p['style']) ? 's-' . $p['id'] : 'booking-' . $p['id']);
    }

    /** The message after sending by the code in the url (?booking=<id>&result=<code>) – the text never comes from the url. */
    public static function messages(string $code): string
    {
        return match ($code) {
            'taken' => t('Sorry, this time has just been taken. Please choose another one.'),
            'slot' => t('Please choose a day and a time.'),
            'service' => t('Please choose a service.'),
            'name' => t('Please fill in your name.'),
            'email' => t('Enter a valid e-mail address.'),
            'phone' => t('Phone number, for example +44 20 7946 0958.'),
            'consent' => t('Please tick the consent.'),
            'limit' => t('Too many bookings have come from your address in a short time. Please try again later.'),
            'too_fast' => t('The form was sent before we could check that a person is sending it. Please wait a moment and send it again.'),
            'captcha' => t('Please confirm that you are not a robot and send the form again.'),
            'expired' => t('The form was open too long. Your entries are still there, please send it again.'),
            default => t('The form could not be verified. Reload the page and try again.'),
        };
    }

    /**
     * The service and the person the element fixes – only while they are switched on; one switched off later is not fixed any more
     * (the form offers the others). The form (render) and the booking (Front\Booking::process) both ask here, so they never disagree.
     *
     * @param array<string, mixed> $content
     * @param list<array<string, mixed>>|null $services already loaded active services (avoids reloading them)
     * @param list<array<string, mixed>>|null $staff already loaded active staff (avoids reloading them)
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    public static function fixed(\Talea\Core\Db $db, array $content, ?array $services = null, ?array $staff = null): array
    {
        $serviceId = (int) ($content['service'] ?? 0);
        $staffId = (int) ($content['staff_member'] ?? 0);
        $fixedService = null;
        if ($serviceId > 0) {
            if ($services !== null) {
                foreach ($services as $s) {
                    if ($s['id'] === $serviceId && ($s['active'] ?? true)) {
                        $fixedService = $s;
                        break;
                    }
                }
            } else {
                $fixedService = Bookings::service($db, $serviceId, true);
            }
        }
        $fixedStaff = null;
        if ($staffId > 0) {
            if ($staff !== null) {
                foreach ($staff as $m) {
                    if ($m['id'] === $staffId && ($m['active'] ?? true)) {
                        $fixedStaff = $m;
                        break;
                    }
                }
            } else {
                $fixedStaff = Bookings::member($db, $staffId, true);
            }
        }

        return [$fixedService, $fixedStaff];
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        // free times that cannot be read are not offered: no element, and the page is not cached
        return Cache::readable(fn (): string => self::form($p, $a, $k)) ?? Renderer::broken($p, $k);
    }

    /** @param array<string, mixed> $p */
    private static function form(array $p, string $a, Context $k): string
    {
        $o = $p['content'];
        $r = $k->app->request;
        $db = $k->app->db();
        $result = $r->get('booking') === $p['id'] ? $r->get('result') : '';
        $id = str_contains($a, ' id="') ? '' : ' id="' . e(self::anchor($p)) . '"';
        if ($result === 'pending') { // a service that needs the provider's confirmation: a request, not a booking (3.3)
            return '<div' . Text::withClass($a, 'tl-booking-done') . $id . ' role="status" data-sent="' . e(t('Booking')) . '"><p>' . e(Bookings::pendingThanks($k->app->settings())) . '</p></div>';
        }
        if ($result === 'ok') {
            return '<div' . Text::withClass($a, 'tl-booking-done') . $id . ' role="status" data-sent="' . e(t('Booking')) . '"><p>' . e($o['thank_you'] === \Talea\Core\Messages::template('booking_thanks', 'body') ? \Talea\Core\Messages::text($k->app->settings(), 'booking_thanks', 'body', \Talea\Core\Language::siteColumn()) : $o['thank_you']) . '</p></div>';
        }
        $services = Bookings::services($db);
        $staff = Bookings::staff($db);
        $serviceKeys = [];
        foreach ($services as $s) {
            $serviceKeys[$s['id']] = (string) $s['public_id'];
        }
        $offeredServices = [];
        foreach ($staff as $m) {
            foreach ($m['services'] as $sid) {
                $offeredServices[$sid] = true;
            }
        }
        [$fixedService, $fixedStaff] = self::fixed($db, $o, $services, $staff);
        if ($fixedService !== null) {
            $services = [$fixedService];
        }
        $services = array_values(array_filter($services, fn (array $s): bool => isset($offeredServices[$s['id']])));
        if ($services === []) {
            return $k->editor ? '<div' . Text::withClass($a, 'tl-booking-empty') . '><p>' . e(t('Add a service and a person who offers it in Administration → Bookings; the form appears here.')) . '</p></div>' : '';
        }
        // the plain form (no script) shows the next free times of one service: the only one, the fixed one, or the one asked for
        $asked = $r->get('booking') === $p['id'] ? $db->internalId('booking_services', $r->get('service')) : 0;
        $chosen = $asked > 0 ? $asked : (count($services) === 1 ? $services[0]['id'] : 0);
        $serviceKey = fn (int $id): string => $serviceKeys[$id] ?? $db->publicId('booking_services', $id); // what the page shows: public ids, never the row numbers
        $chosenService = null;
        foreach ($services as $s) {
            if ($s['id'] === $chosen) {
                $chosenService = $s;
            }
        }
        if (!$k->editor) {
            $k->withoutCache = true; // the free times change with every booking
        }
        $html = $result !== '' ? '<p class="tl-booking-error" role="alert" tabindex="-1">' . e(self::messages($result)) . '</p>' : ''; // tabindex: image/answer.js puts the focus on it
        $name = 'r-' . $p['id'];

        // 1. the service – a single one is plain text (or, slim, less or nothing), there is nothing to choose
        $serviceText = fn (array $s, bool $description = true): string => '<span>' . e($s['name']) . '<small>' . e(implode(' · ', array_filter([t('%d min', $s['duration_min']), $s['price_text']])))
            . ($description && $s['description'] !== '' ? ' – ' . e($s['description']) : '') . '</small></span>';
        $serviceInput = fn (array $s, string $type): string => '<input type="' . $type . '" name="service" value="' . (string) $s['public_id'] . '"' . ($type === 'radio' ? ' required' : '')
            . (!empty($s['requires_confirmation']) ? ' data-confirmation="1"' : '');
        if (count($services) === 1) {
            $s = $services[0];
            $show = $o['single_service'] ?? '';
            $heading = in_array($show, ['', 'no_description'], true);
            $html .= ($heading ? '<fieldset class="tl-booking-step" data-step="service"><legend>' . e(t('Service')) . '</legend>' : '') . $serviceInput($s, 'hidden') . '>'
                . ($show !== 'none' ? '<p class="tl-booking-service">' . $serviceText($s, in_array($show, ['', 'no_heading'], true)) . '</p>' : '')
                . ($heading ? '</fieldset>' : '');
        } else {
            $html .= '<fieldset class="tl-booking-step" data-step="service"><legend>' . e(t('Service')) . '</legend><div class="tl-booking-options">';
            foreach ($services as $s) {
                $html .= '<label>' . $serviceInput($s, 'radio') . ($s['id'] === ($chosenService['id'] ?? 0) ? ' checked' : '') . '>' . $serviceText($s) . '</label>';
            }
            $html .= '</div></fieldset>';
        }

        // 2. the person – only when there is a choice
        $offering = array_values(array_filter($staff, fn (array $m): bool => array_intersect($m['services'], array_column($services, 'id')) !== []));
        if ($fixedStaff !== null) {
            $html .= '<input type="hidden" name="staff" value="' . (string) $fixedStaff['public_id'] . '">';
        } elseif (count($offering) > 1) {
            $html .= '<fieldset class="tl-booking-step" data-step="person"><legend>' . e(t('Who')) . '</legend><div class="tl-booking-options">'
                . '<label><input type="radio" name="staff" value="0" checked><span>' . e(t('Anyone available')) . '</span></label>';
            foreach ($offering as $m) {
                $html .= '<label data-services="' . e(implode(',', array_map($serviceKey, $m['services']))) . '"><input type="radio" name="staff" value="' . (string) $m['public_id'] . '"><span>' . e($m['name']) . '</span></label>';
            }
            $html .= '</div></fieldset>';
        } else {
            $html .= '<input type="hidden" name="staff" value="0">';
        }

        // 3. the day and the time: the calendar (script) and the plain select
        $html .= '<fieldset class="tl-booking-step" data-step="time"><legend>' . e(t('Day and time')) . '</legend>'
            . '<div class="tl-booking-calendar" data-calendar hidden></div>'
            . '<div class="tl-booking-times" data-times hidden></div>'
            . '<p class="tl-booking-selected" data-selected hidden></p>'
            . '<div class="tl-field" data-no-script>';
        if ($chosenService !== null) {
            $options = '';
            $staffId = $fixedStaff !== null ? $fixedStaff['id'] : 0;
            foreach (Bookings::nextSlots($k->app, $chosenService, $staffId, self::FALLBACK_SLOTS, staff: $staff) as $slot) {
                $options .= '<option value="' . e($slot) . '">' . e(format_date($slot, true)) . '</option>';
            }
            $html .= '<label for="' . $name . '-slot">' . e(t('Free times')) . ' <span class="tl-required" aria-hidden="true">*</span></label>'
                . ($options === '' ? '<p class="tl-booking-empty">' . e(t('There are no free times at the moment. Please contact us.')) . '</p><select id="' . $name . '-slot" name="slot" hidden></select>'
                    : '<select id="' . $name . '-slot" name="slot" required><option value="">' . e(t('— choose —')) . '</option>' . $options . '</select>');
        } else {
            $html .= '<select name="slot" hidden></select><button class="tl-button" type="submit" formmethod="get" formaction="' . e($k->app->url($r->path())) . '" name="booking" value="' . e($p['id']) . '">' . e(t('Show free times')) . '</button>';
        }
        $html .= '</div></fieldset>';

        // 4. the contact – off, with the booking button, while "Show free times" is there: it sends the form by GET, and a disabled field
        // is not sent, so the name and e-mail stay out of the address (the script switches both on)
        $off = $chosenService === null && !$k->editor ? ' disabled' : '';
        $html .= '<fieldset class="tl-booking-step" data-step="contact"' . $off . '><legend>' . e(t('Your details')) . '</legend>'
            . '<p class="tl-field"><label for="' . $name . '-name">' . e(t('Your name')) . ' <span class="tl-required" aria-hidden="true">*</span></label><input id="' . $name . '-name" name="name" type="text" autocomplete="name" maxlength="150" required></p>'
            . '<p class="tl-field"><label for="' . $name . '-email">' . e(t('Your e-mail')) . ' <span class="tl-required" aria-hidden="true">*</span></label><input id="' . $name . '-email" name="email" type="email" autocomplete="email" maxlength="190" required></p>'
            . '<p class="tl-field"><label for="' . $name . '-phone">' . e(t('Phone')) . '</label><input id="' . $name . '-phone" name="phone" type="tel" autocomplete="tel" maxlength="30" pattern="' . Form::PHONE_PATTERN . '" title="' . e(t('Phone number, for example +44 20 7946 0958.')) . '"></p>'
            . '<p class="tl-field"><label for="' . $name . '-note">' . e(t('Note')) . '</label><textarea id="' . $name . '-note" name="note" rows="3" maxlength="1000"></textarea></p>'
            . '<p class="tl-field tl-field-consent"><label><input type="checkbox" name="consent" value="1" required> <span>' . e($o['consent']) . ' <span class="tl-required" aria-hidden="true">*</span></span></label>'
            . (($policy = \Talea\Core\Privacy::policyUrl($k->app->settings())) !== '' ? ' <a class="tl-field-policy" href="' . e($policy) . '" target="_blank">' . e(t('Privacy policy')) . '</a>' : '') . '</p>'
            . '</fieldset>';

        // a service that needs confirmation is requested, not booked: the default button says so (the script follows the chosen service)
        $buttonText = $o['button_text'];
        $buttonData = '';
        if ($o['button_text'] === t('Book the appointment') && array_filter($services, fn (array $s): bool => !empty($s['requires_confirmation'])) !== []) {
            $buttonData = ' data-request="' . e(t('Request this time')) . '" data-book="' . e($o['button_text']) . '"';
            $selected = $chosenService ?? ($fixedService !== null || count($services) === 1 ? $services[0] : null);
            $buttonText = $selected !== null && !empty($selected['requires_confirmation']) ? t('Request this time') : $buttonText;
        }
        $antispam = new Antispam($db, $k->app->settings());
        $k->types['button'] = true; // the button looks like the Button element

        return '<form' . Text::withClass($a, 'tl-booking') . $id . ' method="post" action="' . e($k->url('_booking')) . '" data-booking="' . e($p['id']) . '" data-days-url="' . e($k->url('_booking/days')) . '" data-slots="' . e($k->url('_booking/slots')) . '">'
            . '<input type="hidden" name="source" value="' . e($k->source) . '"><input type="hidden" name="element" value="' . e($p['id']) . '">'
            . '<input type="hidden" name="back" value="' . e($k->app->url($r->path())) . '">'
            . $antispam->fields('booking|' . $k->source . '|' . $p['id'])
            . $html
            . Form::captcha($k)
            . '<p class="tl-field"><button class="tl-button tl-button--primary" type="submit"' . $buttonData . $off . '>' . e($buttonText) . '</button></p></form>';
    }
}
