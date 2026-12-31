<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Builder\Context;
use Talea\Builder\Element;
use Talea\Core\Antispam;
use Talea\Core\Privacy;
use Talea\Core\ReservationMails;
use Talea\Core\ReservationPublic;
use Talea\Core\Reservations;

/**
 * Table reservation (Core\Reservations): a guest picks how many people, a day and a time and leaves a name and an e-mail. Sent to /_reservation
 * (Front\Reservation). The server renders a plain form that works without image/reservation.js: the party and the day are fields, the free times
 * of the chosen day are radio chips, and a button "Show free times" asks the server again after the party or the day changed (a POST to
 * /_reservation with step=times: nothing is reserved, nothing personal is put into an address). With the script the times follow the party and
 * the day as they change (GET /_reservation/days and /times) and the form is sent without leaving the page.
 */
final class Reservation extends Element
{
    public const string TYPE = 'reservation';
    public const string NAME = 'Table reservation';
    public const string DESCRIPTION = 'Table reservation: how many people, a day and a time. Guests reserve in an area of Reservations; the reservations arrive by e-mail and in the day list.';
    public const string ICON = 'form';
    public const string GROUP = 'Dynamic';
    public const string EXTENSION = 'reservations';
    public const array HTML_TAGS = ['form'];

    /** The number of people a form starts with (kept inside what the area allows). */
    private const int DEFAULT_PARTY = 2;

    public static function properties(): array
    {
        return [
            'area' => ['type' => 'text', 'label' => 'Area (public id from Reservations → Areas; empty = the first active area)', 'default' => '', 'max' => 36],
            'choose_area' => ['type' => 'boolean', 'label' => 'Let guests choose the area (when there are several active)', 'default' => false],
            'button_text' => ['type' => 'text', 'label' => 'Button text', 'default' => t('Reserve a table'), 'max' => 80],
            'request_button_text' => ['type' => 'text', 'label' => 'Button text for a request (large parties)', 'default' => t('Request a table'), 'max' => 80],
        ];
    }

    public static function baseCss(): string
    {
        return '.tl-reservation { display: grid; gap: var(--tl-space-m, 1.25rem); color: var(--tl-on, currentColor); --tl-form-focus: var(--tl-on); }
.tl-reservation, .tl-reservation-done { scroll-margin-top: 6rem; }
.tl-reservation fieldset { display: grid; gap: var(--tl-space-2xs, 0.5rem); min-inline-size: 0; margin: 0; padding: 0; border: 0; }
.tl-reservation legend { margin-block-end: var(--tl-space-2xs, 0.5rem); padding: 0; font-weight: 600; }
.tl-reservation-stepper { display: flex; align-items: center; gap: var(--tl-space-xs, 0.75rem); }
.tl-reservation-stepper input { box-sizing: border-box; inline-size: 5rem; min-block-size: 2.75rem; text-align: center; }
.tl-reservation-stepper button { display: grid; place-items: center; inline-size: 2.75rem; block-size: 2.75rem; padding: 0; border: 1px solid var(--tl-color-line, #c9c9c9); border-radius: var(--tl-radius, 0.5rem); background: var(--tl-color-background, #fff); color: var(--tl-card-text, currentColor); font: inherit; font-size: 1.4em; line-height: 1; cursor: pointer; }
.tl-reservation-chips { display: flex; flex-wrap: wrap; gap: var(--tl-space-2xs, 0.5rem); }
.tl-reservation-chip { position: relative; display: grid; align-content: center; justify-items: center; min-block-size: 2.75rem; min-inline-size: 2.75rem; padding: 0.35em 0.9em; border: 1px solid var(--tl-color-line, #c9c9c9); border-radius: var(--tl-radius, 0.5rem); background: var(--tl-color-background, #fff); color: var(--tl-color-text, #1a1a1a); cursor: pointer; text-align: center; }
.tl-reservation-chip input { position: absolute; inset: 0; margin: 0; opacity: 0; cursor: inherit; }
.tl-reservation-chip:has(:checked) { border-color: var(--tl-color-primary, #1a56db); background: var(--tl-color-primary, #1a56db); color: var(--tl-color-on-primary, #fff); box-shadow: var(--tl-sel-ring, none); }
.tl-reservation-chip:has(:checked:not(:disabled)) > span { text-decoration: underline 2px; text-underline-offset: 0.25em; }
.tl-reservation-chip:has(:focus-visible), .tl-reservation-stepper button:focus-visible { outline: 3px solid var(--tl-on, var(--tl-color-primary, #1a56db)); outline-offset: var(--tl-focus-offset, 2px); }
:where(.tl-reservation) :focus-visible { outline-color: var(--tl-on, var(--tl-accent, #1f4fe0)); outline-offset: var(--tl-focus-offset, 2px); }
.tl-reservation-chip:has(:disabled) { border-style: dashed; background: var(--tl-closed-ground, transparent); color: var(--tl-closed-on, var(--tl-on, color-mix(in oklch, var(--tl-color-text, #1a1a1a) 72%, var(--tl-color-background, #fff)))); cursor: not-allowed; }
.tl-reservation-chip small { font-size: var(--tl-step--1, 0.85em); }
.tl-reservation-suggested { border-color: var(--tl-color-primary, #1a56db); border-width: 2px; }
.tl-reservation-days { align-items: stretch; }
.tl-reservation-date { box-sizing: border-box; min-block-size: 2.75rem; padding: 0.4em 0.7em; border: 1px solid var(--tl-field-line, color-mix(in oklab, var(--tl-color-text, #1a1a1a) 60%, var(--tl-color-background, #fff))); border-radius: var(--tl-radius, 0.5rem); background: var(--tl-color-background, #fff); color: var(--tl-card-text, currentColor); font: inherit; }
.tl-reservation-group { display: grid; gap: var(--tl-space-3xs, 0.35rem); }
.tl-reservation-group-title { margin: 0; color: var(--tl-on, var(--tl-color-muted, #595959)); font-size: var(--tl-step--1, 0.85em); font-weight: 600; }
.tl-reservation-times { display: grid; gap: var(--tl-space-xs, 0.75rem); min-block-size: 2.75rem; }
.tl-reservation-skeleton { display: block; inline-size: 4.5rem; block-size: 2.75rem; border-radius: var(--tl-radius, 0.5rem); background: color-mix(in oklch, var(--tl-color-text, #1a1a1a) 10%, var(--tl-color-background, #fff)); animation: tl-reservation-pulse 1.2s ease-in-out infinite; }
@keyframes tl-reservation-pulse { 50% { opacity: 0.45; } }
@media (prefers-reduced-motion: reduce) { .tl-reservation-skeleton { animation: none; } }
.tl-reservation-hint, .tl-reservation-consent, .tl-reservation-message { margin: 0; color: var(--tl-on, var(--tl-color-muted, #595959)); font-size: var(--tl-step--1, 0.9em); }
.tl-reservation-message { color: var(--tl-on, var(--tl-color-text, #1a1a1a)); }
.tl-reservation-consent a, .tl-reservation-hint a, .tl-reservation-message a, .tl-reservation-empty a { -webkit-text-fill-color: var(--tl-on, var(--tl-link, currentColor)); text-decoration-color: var(--tl-on, var(--tl-link, currentColor)); }
.tl-reservation-summary { margin: 0; font-weight: 600; }
.tl-reservation-request { margin: 0; padding: var(--tl-space-xs, 0.75rem); border-radius: var(--tl-radius, 0.5rem); background: var(--tl-card-soft, var(--tl-color-primary-soft, #e8effc)); color: var(--tl-card-text, var(--tl-color-text, #1a1a1a)); }
.tl-reservation .tl-field { display: grid; gap: var(--tl-space-2xs, 0.5rem); margin: 0; }
.tl-reservation .tl-field > label { font-weight: 600; }
.tl-reservation .tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-reservation .tl-field textarea, .tl-reservation-stepper input { box-sizing: border-box; inline-size: 100%; min-block-size: 2.75rem; padding: 0.6em 0.9em; border: 1px solid var(--tl-field-line, color-mix(in oklab, var(--tl-color-text, #1a1a1a) 60%, var(--tl-color-background, #fff))); border-radius: var(--tl-radius, 0.5rem); background: var(--tl-color-background, #fff); color: var(--tl-color-text, #1a1a1a); font: inherit; }
.tl-reservation .tl-field input:focus-visible, .tl-reservation .tl-field textarea:focus-visible, .tl-reservation-stepper input:focus-visible, .tl-reservation-date:focus-visible, .tl-reservation summary:focus-visible { outline: 3px solid var(--tl-on, var(--tl-color-primary, #1a56db)); outline-offset: var(--tl-focus-offset, 2px); }
.tl-reservation .tl-field :is(input, textarea)[aria-invalid="true"]:not([type="checkbox"]):not([type="radio"]) { border-color: color-mix(in oklch, #b3261e 80%, var(--tl-color-text, #1a1a1a)); box-shadow: 0 0 0 1px color-mix(in oklch, #b3261e 80%, var(--tl-color-text, #1a1a1a)), var(--tl-error-halo, 0 0 #0000), var(--tl-autofill, 0 0 #0000); }
.tl-reservation ::placeholder { color: var(--tl-color-muted, #595959); opacity: 1; }
.tl-reservation :autofill { --tl-autofill: inset 0 0 0 100vmax light-dark(#e8f0fe, color-mix(in srgb, rgb(70 90 126) 40%, var(--tl-color-background, #fff))); box-shadow: var(--tl-autofill); }
.tl-reservation .tl-required { color: var(--tl-mark-on, var(--tl-on, var(--tl-color-primary, #1a56db))); background-color: var(--tl-mark-ground, transparent); box-shadow: 0 0 0 0.15em var(--tl-mark-ground, transparent); }
.tl-reservation summary { min-block-size: 2.75rem; display: flex; align-items: center; cursor: pointer; font-weight: 600; }
.tl-reservation-error, .tl-reservation-done { margin: 0; padding: var(--tl-space-m, 1.25rem); border-radius: var(--tl-radius, 0.5rem); }
.tl-reservation .tl-reservation-error { padding: var(--tl-error-pad, 0); background: var(--tl-error-bg, none); color: color-mix(in oklch, #b3261e 60%, var(--tl-color-text, #1a1a1a)); font-size: var(--tl-step--1, 0.9em); }
.tl-reservation > .tl-reservation-error { padding: var(--tl-space-xs, 0.75rem); background: color-mix(in oklch, #b3261e 10%, var(--tl-color-background, #fff)); }
.tl-reservation-done { display: grid; gap: var(--tl-space-xs, 0.75rem); background: var(--tl-card-soft, var(--tl-color-primary-soft, #e8effc)); color: var(--tl-card-text, var(--tl-color-text, #1a1a1a)); }
.tl-reservation-done h2, .tl-reservation-done p { margin: 0; }
.tl-reservation-actions { display: flex; flex-wrap: wrap; gap: var(--tl-space-xs, 0.75rem); }
.tl-reservation-empty { margin: 0; color: var(--tl-on, var(--tl-color-muted, #595959)); }
.tl-reservation-offline { margin: 0; padding: var(--tl-space-xs, 0.75rem); border-radius: var(--tl-radius, 0.5rem); background: color-mix(in oklch, #b3261e 10%, var(--tl-color-background, #fff)); color: var(--tl-card-text, currentColor); }
.tl-reservation [hidden] { display: none !important; }';
    }

    /* ---------- texts ---------- */

    /** The short day for chips and the summary line: "Fri, 26.12." (the weekday from the dictionary, the day and month as numbers). */
    public static function dayLabel(\DateTimeInterface $d): string
    {
        $weekday = match ((int) $d->format('N')) {
            1 => t('Mon'), 2 => t('Tue'), 3 => t('Wed'), 4 => t('Thu'), 5 => t('Fri'), 6 => t('Sat'), default => t('Sun'),
        };

        return $weekday . ', ' . $d->format('j.n.');
    }

    /** "Fri, 26.12. · 19:00 · 4 people" (the time only once one is chosen). */
    public static function summary(string $day, string $time, int $party): string
    {
        return implode(' · ', array_filter([self::dayLabel(new \DateTimeImmutable($day)), $time, ReservationMails::people($party)]));
    }

    /** A contact (phone, else the site e-mail) as a link inside already escaped text: the text carries {{contact}} where it goes. */
    public static function withContact(string $escaped, string $contact): string
    {
        if ($contact === '') {
            return $escaped;
        }
        if (str_contains($contact, '@')) {
            $mailto = \Talea\Core\Mail::mailtoAddress($contact);
            $replacement = $mailto !== '' ? '<a href="mailto:' . e($mailto) . '">' . e($contact) . '</a>' : e($contact);
        } else {
            $href = 'tel:' . preg_replace('/[^+\d]/', '', $contact);
            $replacement = '<a href="' . e($href) . '">' . e($contact) . '</a>';
        }

        return str_replace('{{contact}}', $replacement, $escaped);
    }

    /** "up to 2 hours": the lead time in whole hours (at least one). */
    public static function leadSpan(int $leadMin): string
    {
        $hours = max(1, (int) ceil($leadMin / 60));

        return $hours === 1 ? t('1 hour') : t('%d hours', $hours);
    }

    /**
     * The text for an answer of Core\Reservations that is not ok: the field it belongs to and a sentence for the guest (no personal data).
     *
     * @param array<string, mixed> $result invalid | error
     * @param array<string, mixed> $area
     * @return array{field: string, message: string}
     */
    public static function problem(array $result, array $area, string $contact): array
    {
        $field = (string) ($result['field'] ?? '');
        $reason = (string) ($result['reason'] ?? '');
        $call = $contact !== '' ? ' ' . t('Please call us: %s', $contact) : '';
        $message = match ($field . '/' . $reason) {
            'slot/closed' => t('We are closed on this day.'),
            'slot/too_soon' => t('You can reserve online until %s before.', self::leadSpan((int) $area['lead_min'])) . ($contact !== '' ? ' ' . t('For today, please call us: %s.', $contact) : ''),
            'slot/too_far' => t('We take reservations up to %d days ahead.', (int) $area['horizon_days']),
            'slot/too_soon_for_request' => t('It is too short notice to ask for a table. Please choose a later time.') . $call,
            'slot/off_grid', 'slot/format' => t('Please choose a time from the list.'),
            'party_size/too_large' => $contact !== '' ? t('For more than %d people we reserve by phone: %s.', (int) $area['max_party'], $contact) : t('For more than %d people please contact us.', (int) $area['max_party']),
            'party_size/too_small', 'party_size/format' => t('Please choose how many people are coming.'),
            'name/required' => t('Please enter your name.'),
            'email/required', 'email/format' => t('That does not look like an e-mail address. Please check it again.'),
            'phone/required' => t('Please enter a phone number.'),
            'phone/format' => t('Phone number, for example +44 20 7946 0958.'),
            'form/too_fast' => t('The form was sent before we could check that a person is sending it. Please wait a moment and send it again.'),
            'form/captcha' => t('Please confirm that you are not a robot and send the form again.'),
            'form/limit' => t('Too many reservations have come from your address in a short time. Please try again later.'),
            'form/verification' => t('The form could not be verified. Reload the page and try again.'),
            'form/expired' => t('The form was open too long. Your entries are still there, please send it again.'),
            default => t('That did not work. Your entries are still there. Please try again.'),
        };

        return ['field' => in_array($field, ['slot', 'party_size', 'name', 'email', 'phone', 'form'], true) ? $field : 'form', 'message' => $message];
    }

    /**
     * The sentence for a full answer: someone was faster, with the nearest free times, or the day is full.
     *
     * @param array<string, mixed> $result full: times ("Y-m-d H:i"), next_day
     */
    public static function fullMessage(array $result, string $day, string $time): string
    {
        $times = array_map(fn (string $t): string => substr($t, 11, 5), array_values((array) ($result['times'] ?? [])));
        if ($times !== []) {
            return count($times) === 1 ? t('Someone was just faster: %s is now full. Still free: %s.', $time, $times[0])
                : t('Someone was just faster: %s is now full. Still free: %s and %s.', $time, $times[0], $times[1]);
        }

        return self::dayFullMessage($day, isset($result['next_day']) ? (string) $result['next_day'] : null);
    }

    /** "On Fri, 26.12. we are fully booked. There are free seats again on Sat, 27.12." */
    public static function dayFullMessage(string $day, ?string $next): string
    {
        $label = self::dayLabel(new \DateTimeImmutable($day));

        return $next !== null ? t('On %s we are fully booked. There are free seats again on %s.', $label, self::dayLabel(new \DateTimeImmutable($next))) : t('On %s we are fully booked.', $label);
    }

    /* ---------- the form ---------- */

    /** The anchor the page returns to: the same as the id the form gets when rendered. */
    public static function anchor(array $p): string
    {
        return $p['anchor'] ?? (!empty($p['style']) ? 's-' . $p['id'] : 'reservation-' . $p['id']);
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        // free tables that cannot be read are not offered: no element, and the page is not cached
        return \Talea\Front\Cache::readable(fn (): string => self::element($p, $a, $k)) ?? \Talea\Builder\Renderer::broken($p, $k);
    }

    /** @param array<string, mixed> $p */
    private static function element(array $p, string $a, Context $k): string
    {
        $o = $p['content'];
        $areas = Reservations::areas($k->app->db(), true);
        $area = ReservationPublic::pickArea($areas, (string) ($o['area'] ?? ''));
        if ($area === null) {
            return $k->editor ? '<div' . Text::withClass($a, 'tl-reservation-empty') . '><p>' . e(t('Add an area in Administration → Reservations; the form appears here.')) . '</p></div>' : '';
        }
        if (!$k->editor) {
            $k->withoutCache = true; // the free times change with every reservation
        }

        return self::form($k, $p, $a, $area, [], $areas);
    }

    /**
     * The form. $input is what the guest has already entered (the answer page after a refusal or "Show free times"): party, day, time, name, email,
     * phone, note, area (public id), back (the page path) and 'problem' (field + message of a refusal, or null).
     *
     * @param array<string, mixed> $area the configured area (the guest's own choice, when the element offers one, is $input['area'])
     * @param array<string, mixed> $input
     * @param list<array<string, mixed>>|null $areas active areas when already loaded by the caller
     */
    public static function form(Context $k, array $p, string $a, array $area, array $input, ?array $areas = null): string
    {
        $app = $k->app;
        $o = $p['content'];
        $areas ??= !empty($o['choose_area']) ? Reservations::areas($app->db()) : [];
        $choose = !empty($o['choose_area']) && count($areas) > 1;
        foreach ($choose ? $areas : [] as $candidate) {
            if ($candidate['public_id'] === (string) ($input['area'] ?? '')) {
                $area = $candidate;
            }
        }
        $contact = ReservationMails::contact($app->settings());
        $now = new \DateTimeImmutable();
        $party = max((int) $area['min_party'], min((int) $area['max_party'], (int) ($input['party'] ?? self::DEFAULT_PARTY)));
        $horizon = max(0, min(366, (int) $area['horizon_days']));
        $first = $now->format('Y-m-d');
        $last = $now->modify('+' . $horizon . ' days')->format('Y-m-d');
        $state = ReservationPublic::formState($app, $area, $party, (string) ($input['day'] ?? ''), $now);
        $day = $state['day'];
        $states = $state['days'];
        $times = $state['times'];
        $nextDay = $state['next_day'];
        $time = (string) ($input['time'] ?? '');
        $problem = is_array($input['problem'] ?? null) ? $input['problem'] : null;
        $notice = '';
        if ($time !== '' && !in_array(['time' => $time, 'state' => 'free'], $times, true)) {
            $time = '';
            $notice = t('Please choose the time again.');
        }
        $name = 'res-' . $p['id'];
        $id = str_contains($a, ' id="') ? '' : ' id="' . e(self::anchor($p)) . '"';
        $needsRequest = $area['confirm_from_party'] !== null && $party >= (int) $area['confirm_from_party'];
        $error = fn (string $field): string => $problem !== null && $problem['field'] === $field ? ' aria-invalid="true" aria-describedby="' . $name . '-' . $field . '-error"' : ' aria-describedby="' . $name . '-' . $field . '-error"';
        $fieldError = fn (string $field): string => '<span class="tl-reservation-error" id="' . $name . '-' . $field . '-error"' . ($problem !== null && $problem['field'] === $field ? ' role="alert">' . e($problem['message']) : ' hidden>') . '</span>';
        $back = (string) ($input['back'] ?? $app->request->path());
        $html = $problem !== null && $problem['field'] === 'form' ? '<p class="tl-reservation-error" role="alert">' . e($problem['message']) . '</p>' : '';
        $html .= '<div class="tl-reservation-live" role="status" aria-live="polite">' . e($notice) . '</div>';

        // 0. the area, when the guest may choose
        if ($choose) {
            $html .= '<fieldset class="tl-reservation-areas"><legend>' . e(t('Where would you like to sit?')) . '</legend><div class="tl-reservation-chips">';
            foreach ($areas as $candidate) {
                $html .= '<label class="tl-reservation-chip"><input type="radio" name="area" value="' . e($candidate['public_id']) . '"' . ($candidate['public_id'] === $area['public_id'] ? ' checked' : '') . '><span>' . e($candidate['name']) . '</span></label>';
            }
            $html .= '</div></fieldset>';
        }

        // 1. the party
        $max = (int) $area['max_party'];
        $html .= '<fieldset class="tl-reservation-party"><legend>' . e(t('How many people?')) . '</legend><div class="tl-reservation-stepper">'
            . '<button class="tl-reservation-minus" type="button" aria-label="' . e(t('Fewer people')) . '" hidden>−</button>'
            . '<input id="' . $name . '-party" name="party_size" type="number" inputmode="numeric" min="' . (int) $area['min_party'] . '" max="' . $max . '" value="' . $party . '" required aria-label="' . e(t('How many people?')) . '"' . ($contact !== '' ? ' aria-describedby="' . $name . '-party-hint"' : '') . '>'
            . '<button class="tl-reservation-plus" type="button" aria-label="' . e(t('More people')) . '" hidden>+</button></div>'
            . $fieldError('party_size')
            . ($contact !== '' ? '<p class="tl-reservation-hint" id="' . $name . '-party-hint">' . self::withContact(e(t('For more than %d people we reserve by phone: %s.', $max, '{{contact}}')), $contact) . '</p>' : '')
            . '</fieldset>';

        // 2. the day: the next days as chips (closed ones are disabled and say so), any other day through the date field
        $inChips = isset($states[$day]);
        $html .= '<fieldset class="tl-reservation-day"><legend>' . e(t('Date')) . '</legend><div class="tl-reservation-chips tl-reservation-days">';
        foreach ($states as $d => $state) {
            $html .= '<label class="tl-reservation-chip"><input type="radio" name="day" value="' . $d . '"' . ($inChips && $d === $day ? ' checked' : '') . ($state === 'closed' ? ' disabled' : '') . '><span>' . e(self::dayLabel(new \DateTimeImmutable($d))) . '</span>'
                . ($state === 'closed' ? '<small>' . e(t('closed')) . '</small>' : ($state === 'full' ? '<small>' . e(t('full')) . '</small>' : '')) . '</label>';
        }
        $html .= '<label class="tl-reservation-chip"><input type="radio" name="day" value="other"' . (!$inChips ? ' checked' : '') . '><span>' . e(t('Another date')) . '</span></label>'
            . '<input class="tl-reservation-date" type="date" name="day_other" min="' . $first . '" max="' . $last . '" value="' . (!$inChips ? $day : '') . '" aria-label="' . e(t('Another date')) . '"></div>'
            . '</fieldset>';

        // 3. the time
        $html .= '<fieldset class="tl-reservation-time"><legend>' . e(t('Choose a time')) . '</legend><div class="tl-reservation-times" id="' . $name . '-times" aria-live="polite">'
            . self::timesHtml($app, $area, $times, $day, $party, $time, $contact, $now, $nextDay) . '</div>' . $fieldError('slot')
            . '<p class="tl-reservation-refresh"><button class="tl-button" type="submit" name="step" value="times" formnovalidate>' . e(t('Show free times')) . '</button></p></fieldset>';

        // 4. the contact
        $phoneRequired = (bool) $area['phone_required'];
        $html .= '<fieldset class="tl-reservation-contact"><legend>' . e(t('Your details')) . '</legend>'
            . '<p class="tl-field"><label for="' . $name . '-name">' . e(t('What may we call you?')) . ' <span class="tl-required" aria-hidden="true">*</span></label><input id="' . $name . '-name" name="name" type="text" autocomplete="name" maxlength="150" required value="' . e((string) ($input['name'] ?? '')) . '"' . $error('name') . '>' . $fieldError('name') . '</p>'
            . '<p class="tl-field"><label for="' . $name . '-email">' . e(t('Your e-mail')) . ' <span class="tl-required" aria-hidden="true">*</span></label><input id="' . $name . '-email" name="email" type="email" autocomplete="email" maxlength="190" required value="' . e((string) ($input['email'] ?? '')) . '"' . $error('email') . '>' . $fieldError('email') . '</p>'
            . '<p class="tl-field"><label for="' . $name . '-phone">' . e(t('Phone')) . ($phoneRequired ? ' <span class="tl-required" aria-hidden="true">*</span>' : ' <small>' . e(t('(optional)')) . '</small>') . '</label><input id="' . $name . '-phone" name="phone" type="tel" autocomplete="tel" maxlength="30" pattern="' . Form::PHONE_PATTERN . '" title="' . e(t('Phone number, for example +44 20 7946 0958.')) . '"' . ($phoneRequired ? ' required' : '') . ' value="' . e((string) ($input['phone'] ?? '')) . '"' . $error('phone') . '>' . $fieldError('phone') . '</p>'
            . '<details class="tl-reservation-note"' . ((string) ($input['note'] ?? '') !== '' ? ' open' : '') . '><summary>' . e(t('Note (allergies, high chair, occasion)')) . '</summary><p class="tl-field"><textarea name="note" rows="3" maxlength="1000" aria-label="' . e(t('Note (allergies, high chair, occasion)')) . '">' . e((string) ($input['note'] ?? '')) . '</textarea></p></details>'
            . '</fieldset>';

        // 5. the summary, the hint for a request and the button
        $book = (string) ($o['button_text'] ?? '') !== '' ? (string) $o['button_text'] : t('Reserve a table');
        $request = (string) ($o['request_button_text'] ?? '') !== '' ? (string) $o['request_button_text'] : t('Request a table');
        $policy = Privacy::policyUrl($app->settings());
        $antispam = new Antispam($app->db(), $app->settings());
        $k->types['button'] = true; // the button looks like the Button element
        $source = $k->source;

        return '<form' . Text::withClass($a, 'tl-reservation') . $id . ' method="post" action="' . e($k->url('_reservation')) . '" data-reservation="' . e($p['id']) . '" data-area="' . e((string) $area['public_id']) . '" data-days-url="' . e($k->url('_reservation/days')) . '" data-slots="' . e($k->url('_reservation/times')) . '"'
            . ' data-request-from="' . ($area['confirm_from_party'] ?? '') . '">'
            . '<input type="hidden" name="source" value="' . e($source) . '"><input type="hidden" name="element" value="' . e($p['id']) . '"><input type="hidden" name="back" value="' . e($back) . '">'
            . $antispam->fields('reservation|' . $source . '|' . $p['id'])
            . $html
            . Form::captcha($k)
            . '<p class="tl-reservation-summary" aria-live="polite">' . e(self::summary($day, $time, $party)) . '</p>'
            . '<p class="tl-reservation-request"' . ($needsRequest ? '' : ' hidden') . '>' . e(t('From %d people you request the table. We will confirm whether it works.', (int) ($area['confirm_from_party'] ?? 0))) . '</p>'
            . '<p class="tl-reservation-consent">' . e(t('We use your details only for this reservation.')) . ($policy !== '' ? ' <a href="' . e($policy) . '" target="_blank">' . e(t('Privacy policy')) . '</a>' : '') . '</p>'
            . '<p class="tl-field"><button class="tl-button tl-button--primary" type="submit" data-book="' . e($book) . '" data-request="' . e($request) . '">' . e($needsRequest ? $request : $book) . '</button></p></form>';
    }

    /**
     * What to say about the times of a day besides the chips: closed, a full day (and the next free day), or that some times are inside the lead time.
     *
     * @param array<string, mixed> $area
     * @param list<array{time: string, state: string}> $times
     * @param string|false|null $next precomputed next open day (null = none in horizon), or false to look it up
     * @return array{message: string, next: ?string}
     */
    public static function timesNote(\Talea\Core\App $app, array $area, array $times, string $day, int $party, string $contact, \DateTimeImmutable $now, string|false|null $next = false): array
    {
        $shown = array_filter($times, fn (array $t): bool => $t['state'] !== 'soon');
        $free = array_filter($shown, fn (array $t): bool => $t['state'] === 'free');
        $next = $free === [] ? ($next === false ? ReservationPublic::nextOpenDay($app, $area, $day, $party, $now) : $next) : null;
        $lead = self::problem(['field' => 'slot', 'reason' => 'too_soon'], $area, $contact)['message'];
        $message = match (true) {
            $times === [] => t('We are closed on this day.'),
            $shown === [] => $lead,
            $free === [] => self::dayFullMessage($day, $next),
            count($shown) < count($times) => $lead,
            default => '',
        };

        return ['message' => $message, 'next' => $next];
    }

    /**
     * The inside of the time block for one day: groups of chips (full ones disabled, marked "full" and named "19:30, full"), or the reason there are none
     * (closed, full day with the next free day, inside the lead time). image/reservation.js builds the same structure from /_reservation/times.
     *
     * @param array<string, mixed> $area
     * @param list<array{time: string, state: string}> $times
     * @param string|false|null $next precomputed next open day (null = none in horizon), or false to look it up
     */
    public static function timesHtml(\Talea\Core\App $app, array $area, array $times, string $day, int $party, string $selected, string $contact, \DateTimeImmutable $now, string|false|null $next = false): string
    {
        $shown = array_values(array_filter($times, fn (array $t): bool => $t['state'] !== 'soon'));
        $note = self::timesNote($app, $area, $times, $day, $party, $contact, $now, $next);
        $groups = [];
        foreach ($shown as $t) {
            $groups[ReservationPublic::group($t['time'])][] = $t;
        }
        $titles = ['morning' => t('Morning'), 'lunch' => t('Lunch'), 'evening' => t('Evening')];
        $html = '';
        foreach (['morning', 'lunch', 'evening'] as $g) {
            if (!isset($groups[$g])) {
                continue;
            }
            $html .= '<div class="tl-reservation-group">' . (count($groups) > 1 ? '<p class="tl-reservation-group-title" id="res-' . $g . '">' . e($titles[$g]) . '</p>' : '') . '<div class="tl-reservation-chips"' . (count($groups) > 1 ? ' role="group" aria-labelledby="res-' . $g . '"' : '') . '>';
            foreach ($groups[$g] as $t) {
                $full = $t['state'] === 'full';
                $html .= '<label class="tl-reservation-chip"' . ($full ? ' title="' . e(t('At %s all seats are taken. Please choose another time.', $t['time'])) . '"' : '') . '><input type="radio" name="time" value="' . e($t['time']) . '"'
                    . ($full ? ' disabled aria-label="' . e($t['time'] . ', ' . t('full')) . '"' : ($t['time'] === $selected ? ' checked' : '')) . '><span>' . e($t['time']) . '</span>' . ($full ? '<small>' . e(t('full')) . '</small>' : '') . '</label>';
            }
            $html .= '</div></div>';
        }
        if ($note['message'] !== '') {
            $html .= '<p class="tl-reservation-message">' . e($note['message']) . '</p>'
                . ($note['next'] !== null ? '<p><button class="tl-button" type="submit" name="next_day" value="' . e($note['next']) . '" formnovalidate>' . e(t('Show next free day')) . '</button></p>' : '');
        }

        return $html;
    }
}
