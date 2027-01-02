<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Core\Antispam;
use Talea\Core\Whitespace;
use Talea\Builder\Build;
use Talea\Builder\Context;
use Talea\Builder\Element;
use Talea\Builder\FormAttributes;
use Talea\Builder\FormLogic;
use Talea\Builder\FormNews;

/**
 * Enquiry / contact form: its fields and what happens after sending. It lives in a form's own build (Builder\FormRecords) and
 * pages place it (Elements\FormEmbed); written inside another build it renders as itself until that build is published.
 * It is sent to /form (Front\Forms): the server takes the fields from the published build
 * (not from the browser), verifies them, saves the enquiry ("Admin → Enquiries") and sends a notification e-mail.
 * Protection without cookies and CAPTCHA (Core\Antispam), so the page with the form stays in the cache.
 */
final class Form extends Element
{
    public const string TYPE = 'form';
    public const string EXTENSION = 'enquiries';
    public const string NAME = 'Form fields';
    public const string DESCRIPTION = 'The fields of a form and what happens after sending – submitted messages are in Enquiries and arrive by email. Also a quiz or a quote calculator. It lives in a form of Enquiries → Forms; pages place it with the Form element, and one written inside a page becomes such a form when the page is published.';
    /** Pages place a form (Elements\FormEmbed); the fields are edited in the form builder (docs/specs/form-builder.md). */
    public const bool OFFERED = false;
    public const string ICON = 'form';
    public const string GROUP = 'Dynamic';
    public const array HTML_TAGS = ['form'];

    /** Form field types. */
    public const array FIELD_TYPES = ['text' => 'text', 'email' => 'email', 'tel' => 'phone', 'textarea' => 'longer text', 'select' => 'choice from a list',
        'radio' => 'single choice (radio buttons)', 'checkboxes' => 'several choices (checkboxes)', 'date' => 'date', 'number' => 'number', 'file' => 'attachment (file)',
        'checkbox' => 'checkbox (consent)', 'news' => 'checkbox (news sign-up, optional – one per form)', 'hidden' => 'hidden value (e.g. the product the form is about)', 'basket' => 'enquiry basket (products added with Add to enquiry)',
        'step' => 'new step (a multi-step form – the label is the step title)', 'estimate' => 'price estimate (adds up the prices of the answers)',
        'timerange' => 'time range (from – to, counts as hours)'];

    /** How a radio, checkboxes or number field looks: a list (default), tiles with an image or an icon per option, or a slider (number). */
    public const array DISPLAYS = ['list' => 'list', 'image_tiles' => 'tiles with an image', 'icon_tiles' => 'tiles with an icon', 'slider' => 'slider (number)'];

    /** An option with a price for the estimate (2.12): "Label | 1200" – the visitor sees and sends only the label. */
    private const string PRICED_OPTION = '/^(.*?)\s*\|\s*(-?\d[\d \x{a0}]*(?:[.,]\d+)?)\s*$/u';

    /** Phone in the pattern attribute (the browser reads it with the v flag – parentheses, slash and hyphen in the class must be escaped). */
    public const string PHONE_PATTERN = '[+\\(\\)\\d\\s\\/.\\-]{6,30}';

    /** Form attachments: allowed types and the maximum size of one file. */
    public const array ATTACHMENT_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'doc', 'docx', 'xls', 'xlsx', 'odt', 'ods', 'txt', 'zip', 'dwg', 'dxf'];
    public const int MAX_ATTACHMENT = 10 * 1024 * 1024;

    /** What a file field takes (#342): anything of the list above, or only what a CV can be – documents and pictures, checked by content. */
    public const array ACCEPT = ['any' => 'any attachment (PDF, image, document or ZIP)', 'cv' => 'a CV (PDF, Word, OpenDocument or an image)'];
    public const array CV_EXTENSIONS = ['pdf', 'doc', 'docx', 'odt', 'jpg', 'jpeg', 'png'];

    /** The content types a CV of each extension may have (docx and odt are ZIP containers, which older libmagic reports as such); compared in lower case. */
    private const array CV_CONTENT_TYPES = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/vnd.ms-office', 'application/cdfv2', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
    ];

    /** @return list<string> the extensions a file field takes */
    public static function attachmentExtensions(array $field): array
    {
        return ($field['accept'] ?? 'any') === 'cv' ? self::CV_EXTENSIONS : self::ATTACHMENT_EXTENSIONS;
    }

    /** May this file go into the field? The extension is on its list and, for a CV, the content type belongs to that extension. */
    public static function attachmentAllowed(array $field, string $extension, string $mimeType): bool
    {
        if (!in_array($extension, self::attachmentExtensions($field), true)) {
            return false;
        }

        return ($field['accept'] ?? 'any') !== 'cv' || in_array(strtolower($mimeType), self::CV_CONTENT_TYPES[$extension] ?? [], true);
    }

    /**
     * Names a field may not have, because the form posts something else under them: Front\Forms (source, element, link, back,
     * save_draft, seats; Form::render), Core\Antispam (website, as_time, as_signature), Forms::ATTRIBUTION_FIELDS (tl_*),
     * Core\Captcha::PROVIDERS (the response fields), POST /form-step (step) and the redirect after sending (form, result,
     * field; "result" is also an e-mail placeholder). Every name starting with tl_ or as_ is reserved too (fieldNameError).
     */
    public const array RESERVED_NAMES = ['source', 'element', 'link', 'back', 'save_draft', 'seats', 'website', 'as_time', 'as_signature',
        'tl_landing', 'tl_campaign', 'tl_referrer', 'g-recaptcha-response', 'h-captcha-response', 'cf-turnstile-response', 'step', 'form', 'result', 'field'];

    /** The shape of a technical name: a letter, then letters, digits, _ or - (no . space [ ], PHP rewrites them in $_POST keys), at most 40. */
    public const string NAME_PATTERN = '/^[a-z][a-z0-9_-]{0,39}$/';

    /** The name a field is posted, stored and delivered under: its technical name, else its key; the position only for a field with neither. */
    public static function fieldName(array $field, int $i): string
    {
        foreach (['name', 'key'] as $property) {
            if (is_string($field[$property] ?? null) && $field[$property] !== '') {
                return $field[$property];
            }
        }

        return 'p' . $i;
    }

    public static function properties(): array
    {
        return [
            'name' => ['type' => 'text', 'label' => 'Form name (in Enquiries and in the email)', 'default' => t('Enquiry'), 'max' => 120],
            // the editor shows each field as one row (summary = what the row says) and groups its settings (group): the options,
            // the price estimate and the condition – only the inspector reads summary and group, the saved build is the same
            'fields' => ['type' => 'items', 'label' => 'Form fields', 'max' => 40, 'summary' => ['label', 'type', 'required'], 'fields' => [
                // a stable id of the field (rules refer to it, so renaming the label breaks nothing); assigned by sanitizeElement, never shown
                'key' => ['type' => 'text', 'label' => 'Key', 'default' => '', 'max' => 5, 'hidden' => true],
                'label' => ['type' => 'text', 'label' => 'Label', 'default' => '', 'max' => 200],
                // the name the answer is posted, stored and delivered under (checked in sanitizeElement; empty = the key); the limit here is
                // above the 40 characters it may have, so that a too long name is reported and removed instead of cut short without a word
                'name' => ['type' => 'text', 'label' => 'Technical name (posted, stored and sent under this name; a–z, 0–9, _ and -; empty = automatic)', 'default' => '', 'max' => 80],
                'type' => ['type' => 'choice', 'label' => 'Type', 'default' => 'text', 'options' => self::FIELD_TYPES],
                'required' => ['type' => 'boolean', 'label' => 'Required', 'default' => false],
                'options' => ['type' => 'lines', 'label' => 'Choice options (one per line)', 'default' => '', 'max' => 2000, 'when' => ['type' => 'select'], 'group' => 'options'],
                'choices' => ['type' => 'lines', 'label' => 'Options (one per line)', 'default' => '', 'max' => 2000, 'when' => ['type' => 'radio'], 'group' => 'options'],
                'checkbox_options' => ['type' => 'lines', 'label' => 'Options to tick (one per line)', 'default' => '', 'max' => 2000, 'when' => ['type' => 'checkboxes'], 'group' => 'options'],
                'value' => ['type' => 'text', 'label' => 'Value sent with the form (not shown to the visitor)', 'default' => '', 'max' => 300, 'when' => ['type' => 'hidden'], 'group' => 'options'],
                'accept' => ['type' => 'choice', 'label' => 'Allowed files', 'default' => 'any', 'options' => self::ACCEPT, 'when' => ['type' => 'file'], 'group' => 'options'],
                // how the answers look: tiles (one image from Media or one icon key per option, same order) and the slider range of a number
                'display' => ['type' => 'choice', 'label' => 'Look of the answers', 'default' => 'list', 'options' => self::DISPLAYS, 'when' => ['type' => ['radio', 'checkboxes', 'number']], 'group' => 'options'],
                'option_media' => ['type' => 'lines', 'label' => 'Image (media/…) or icon name per option, one per line in the order of the options', 'default' => '', 'max' => 4000, 'when' => ['type' => ['radio', 'checkboxes']], 'group' => 'options'],
                'min' => ['type' => 'text', 'label' => 'Slider: lowest value', 'default' => '', 'max' => 12, 'when' => ['type' => 'number'], 'group' => 'options'],
                'max' => ['type' => 'text', 'label' => 'Slider: highest value', 'default' => '', 'max' => 12, 'when' => ['type' => 'number'], 'group' => 'options'],
                'step' => ['type' => 'text', 'label' => 'Slider: step', 'default' => '', 'max' => 12, 'when' => ['type' => 'number'], 'group' => 'options'],
                'advance' => ['type' => 'boolean', 'label' => 'Go to the next step when an option is chosen', 'default' => false, 'when' => ['type' => 'radio'], 'group' => 'options'],
                // a quote calculator (2.12): options carry their price ("Label | 1200"), a number field a price per unit, the estimate a base
                'unit_price' => ['type' => 'text', 'label' => 'Price per unit for the estimate (the number × this price)', 'default' => '', 'max' => 20, 'when' => ['type' => 'number'], 'group' => 'estimate'],
                'base_price' => ['type' => 'text', 'label' => 'Base price of the estimate', 'default' => '', 'max' => 20, 'when' => ['type' => 'estimate'], 'group' => 'estimate'],
                'currency' => ['type' => 'text', 'label' => 'Currency (older forms; use the unit after the amount)', 'default' => '', 'max' => 10, 'hidden' => true],
                'unit_prefix' => ['type' => 'text', 'label' => 'Unit before the amount (e.g. $)', 'default' => '', 'max' => 10, 'when' => ['type' => 'estimate'], 'group' => 'estimate'],
                'unit_suffix' => ['type' => 'text', 'label' => 'Unit after the amount (e.g. EUR, USD)', 'default' => '', 'max' => 10, 'when' => ['type' => 'estimate'], 'group' => 'estimate'],
                'range_below' => ['type' => 'number', 'label' => 'Range: percent below the amount (0 = none)', 'default' => 0, 'min' => 0, 'max' => 90, 'when' => ['type' => 'estimate'], 'group' => 'estimate'],
                'range_above' => ['type' => 'number', 'label' => 'Range: percent above the amount (0 = none)', 'default' => 0, 'min' => 0, 'max' => 90, 'when' => ['type' => 'estimate'], 'group' => 'estimate'],
                'round_to' => ['type' => 'number', 'label' => 'Round to a multiple of (0 = no rounding)', 'default' => 0, 'min' => 0, 'max' => 100000, 'when' => ['type' => 'estimate'], 'group' => 'estimate'],
                'minimum' => ['type' => 'text', 'label' => 'Lowest amount shown (empty = none)', 'default' => '', 'max' => 20, 'when' => ['type' => 'estimate'], 'group' => 'estimate'],
                // conditions (2.12): the field shows only when another field has a value
                'show_when_field' => ['type' => 'text', 'label' => 'Show only when the field labelled…', 'default' => '', 'max' => 200, 'group' => 'condition'],
                'show_when_value' => ['type' => 'text', 'label' => '…has this value (for options to tick: this one is ticked)', 'default' => '', 'max' => 200, 'group' => 'condition'],
            ], 'default' => [
                ['label' => t('Your name'), 'type' => 'text', 'required' => true, 'options' => ''],
                ['label' => t('Email'), 'type' => 'email', 'required' => true, 'options' => ''],
                ['label' => t('Phone'), 'type' => 'tel', 'required' => false, 'options' => ''],
                ['label' => t('How can we help you?'), 'type' => 'textarea', 'required' => true, 'options' => ''],
                ['label' => t('I agree to the processing of my personal data for the purpose of handling this enquiry.'), 'type' => 'checkbox', 'required' => true, 'options' => ''],
            ]],
            // rules and result variants (Builder\FormLogic); edited in its own overlay, not as a field
            'calculation' => ['type' => 'choice', 'label' => 'Show the estimate', 'default' => 'live', 'options' => ['live' => 'while answering', 'after_contact' => 'after the visitor sent their contact details']],
            'logic' => ['type' => 'form_logic', 'label' => 'Logic for a quiz or quote calculator. Options of radio, select and checkboxes fields may carry an amount ("Label | 1200"), a number field a unit_price, an estimate field adds them up to a total with an optional range (range_below/range_above in percent), rounding (round_to) and a minimum. "logic" holds rules and result variants: {"rules":[{"label":"…","match":"all|any","when":[{"field":"<field key>","op":"is|is_not|contains|not_contains|gt|lt|between|weekday|month|empty|not_empty","value":"…","to":"… (between)"}],"then":[{"do":"add|quantity|multiply|skip|show_when|result", …}]}],"results":[{"key":"…","heading":"…","text":"…","show_amount":true,"button_text":"","button_link":""}]} – add: {"do":"add","amount":100}, quantity (amount × the number in a field): {"do":"quantity","field":"<key>","amount":10}, multiply: {"do":"multiply","by":1.3}, skip: {"do":"skip","field":"<key>"} (the field is hidden when the rule holds), show_when: {"do":"show_when","field":"<key>"} (the field shows only when the rule holds), result: {"do":"result","variant":"<result key>"}. Fields are named by their key (get_build shows it), never by label. The "name" of a field is its technical name: the name the answer is posted, stored in Enquiries and delivered (webhook, list_enquiries, CSV) under, and the {name} placeholder of the e-mails – unique in the form, a–z, 0–9, _ and -, starting with a letter; empty means a name made from the label when the form is published, kept from then on; renaming it changes what outside systems receive. calculation "after_contact" shows the estimate only after the visitor sent their contact details (no amount is then in the page). Run it with try_form.', 'default' => ['rules' => [], 'results' => []]],
            // who may send: anyone who sees the form, or only a person with a personal link (Core\FormLinks, /_f/<token>)
            'access' => ['type' => 'choice', 'label' => 'Who can send it', 'default' => 'open', 'options' => ['open' => 'Anyone who sees the form', 'link' => 'Only people with a personal link']],
            'link_days' => ['type' => 'number', 'label' => 'A personal link works for (days)', 'default' => 30, 'min' => 1, 'max' => 365, 'when' => ['access' => 'link']],
            // the person may keep what they typed without sending it (Core\FormLinks::saveDraft): every save is kept, they can go back to one
            'link_save' => ['type' => 'boolean', 'label' => 'The person can save a draft and send it later (with a history of the saved versions)', 'default' => false, 'when' => ['access' => 'link']],
            // how the history names the drafts the site wrote (prefill): empty = "our suggestion", "-" = no mark
            'link_site_label' => ['type' => 'text', 'label' => 'Name of our own drafts in the history of saved versions (empty = “our suggestion”; a single dash = no name)', 'default' => '', 'max' => 60, 'when' => ['access' => 'link']],
            // a page of the site designed for this form (a Form placement on it): the link opens that page, hidden or not, instead of the plain one
            'link_page' => ['type' => 'link', 'label' => 'Page the link opens (a page with this form placed on it, may be hidden; empty = the form alone); {name} on it is the person the link is for', 'default' => '', 'when' => ['access' => 'link']],
            'link_subject' => ['type' => 'text', 'label' => 'Subject of the e-mail with the link (empty = form name: site name); {site name}', 'default' => '', 'max' => 200, 'when' => ['access' => 'link']],
            'link_text' => ['type' => 'lines', 'label' => 'Text of the e-mail with the link (empty = a short standard text); {link}, {days}, {site name}, {name}, {first name} and {Field label} (a suggested answer) are put in', 'default' => '', 'max' => 2000, 'when' => ['access' => 'link']],
            // where the answers go: an enquiry (default), or a hidden draft item of a collection (Core\CollectionSubmission)
            'destination' => ['type' => 'choice', 'label' => 'Where the answers go', 'default' => 'enquiry', 'options' => ['enquiry' => 'Enquiries', 'collection' => 'a collection (as a hidden draft item)']],
            'collection' => ['type' => 'text', 'label' => 'Collection (its ID from list_collections)', 'default' => '', 'max' => 110, 'when' => ['destination' => 'collection']],
            'item_name' => ['type' => 'text', 'label' => 'Name of the item; {Field label} puts in an answer', 'default' => '', 'max' => 200, 'when' => ['destination' => 'collection']],
            'mapping' => ['type' => 'items', 'label' => 'Fields of the item: per collection field a text with {Field label} for an answer. Fields a visitor can fill: text, lines, html (formatted text: the answer becomes paragraphs), number, date, datetime, radio, link; an image or file field takes only {label of an attachment field}; a gallery or an item field cannot be filled (the check before publishing and try_form say so).', 'max' => 30, 'summary' => ['target', 'template'], 'when' => ['destination' => 'collection'], 'fields' => [
                'target' => ['type' => 'text', 'label' => 'Collection field (its key)', 'default' => '', 'max' => 40],
                'template' => ['type' => 'text', 'label' => 'Content, e.g. {Your name}, {Your role}', 'default' => '', 'max' => 500],
            ], 'default' => []],
            'heading' => ['type' => 'text', 'label' => 'Heading above the fields (empty = none)', 'default' => '', 'max' => 200],
            'intro' => ['type' => 'lines', 'label' => 'Short text above the fields (empty = none)', 'default' => '', 'max' => 1000],
            'button_text' => ['type' => 'text', 'label' => 'Button text', 'default' => t('Send enquiry'), 'max' => 80],
            'thank_you' => ['type' => 'text', 'label' => 'Thank-you message', 'default' => t('Thank you, we have received your message. We will get back to you as soon as possible.'), 'max' => 400],
            'recipient' => ['type' => 'text', 'label' => 'Notification e-mails (several separated by commas; empty = site e-mail from Settings)', 'default' => '', 'max' => 190],
            'bcc' => ['type' => 'text', 'label' => 'Hidden copy (Bcc): e-mails separated by commas that the other recipients do not see', 'default' => '', 'max' => 190],
            'notification_subject' => ['type' => 'text', 'label' => 'Subject of the notification to you (empty = “form name: site name”); {Field label} or {technical name} puts in an answer', 'default' => '', 'max' => 200],
            // when: the inspector offers it only in live mode; note: what it says in its place otherwise (the server ignores a stored value then)
            'thank_you_page' => ['type' => 'link', 'label' => 'After sending, go to a page (empty = thank-you message in place of the form)', 'default' => '', 'when' => ['calculation' => 'live'],
                'note' => 'With the estimate after the contact details, the result shows at the form: no other page is opened after sending.'],
            'confirmation' => ['type' => 'boolean', 'label' => 'Send the sender a confirmation e-mail (thank-you only, without the message content)', 'default' => false],
            // the thank-you e-mail in the owner's words (Front\FormMail): empty = the thank-you message, the result and the next steps
            'confirmation_subject' => ['type' => 'text', 'label' => 'Subject of the thank-you e-mail (empty = “Confirmation: site name”)', 'default' => '', 'max' => 200, 'when' => ['confirmation' => true]],
            'confirmation_text' => ['type' => 'lines', 'label' => 'Text of the thank-you e-mail (empty = the thank-you message). {Field label} or {technical name} puts in an answer, {Field label|text} says what stands when it is empty; also {site name}, {next steps} and {result}. Only names, dates, numbers and chosen options are put in – never text the visitor wrote freely.', 'default' => '', 'max' => 4000, 'when' => ['confirmation' => true]],
            'confirmation_sender' => ['type' => 'text', 'label' => 'Sender name of the thank-you e-mail (empty = the site’s; the address stays the site’s)', 'default' => '', 'max' => 120, 'when' => ['confirmation' => true]],
            'confirmation_reply_to' => ['type' => 'text', 'label' => 'Replies to the thank-you e-mail go to (empty = as in Settings → Mail)', 'default' => '', 'max' => 190, 'when' => ['confirmation' => true]],
            // a gated download (2.11, Core\Documents): the file goes out as a signed link that works for a week
            'send_file' => ['type' => 'link', 'label' => 'After sending, e-mail this file to the visitor (a file from Media; the form needs an e-mail field). A file in Media stays reachable by its own address – this stops casual sharing, not a determined person.', 'default' => '', 'media' => 'file'],
            'no_captcha' => ['type' => 'boolean', 'label' => 'Without the extra spam check (CAPTCHA from Settings → Privacy and cookies)', 'default' => false],
            // what happens next (2.12, Front\NextSteps): shown with the thank-you and sent in the confirmation e-mail
            'next_steps' => ['type' => 'lines', 'label' => 'What happens next (one step per line, shown with the thank-you)', 'default' => '', 'max' => 2000],
            'reply_within_hours' => ['type' => 'number', 'label' => 'We reply within (working hours by the opening hours in Business details; 0 = not shown)', 'default' => 0, 'min' => 0, 'max' => \Talea\Front\NextSteps::MAX_HOURS],
            'who_replies' => ['type' => 'text', 'label' => 'Who replies (e.g. “Jana from the office”)', 'default' => '', 'max' => 120],
        ];
    }

    /**
     * Runs the logic of the form element $elementId of a build with answers given by field key (what try_form and the builder's try do).
     *
     * @param array<string, mixed> $answers field key => answer, untrusted (a list for checkboxes, "HH:MM-HH:MM" for a time range)
     * @return array{visible: list<string>, lines: list<array{label: string, amount: float}>, total: float, shown: string, variant: string, unknown_keys: list<string>}
     */
    public static function tryOut(array $build, string $elementId, array $answers): array
    {
        $form = Build::elementsOfType($build, static fn (string $class): bool => $class === self::class)[$elementId]
            ?? throw new \InvalidArgumentException('The form element is not in the build. Element ids are in get_build.');
        $content = $form['content'] ?? [];
        $keys = array_column($content['fields'] ?? [], 'key');
        $byIndex = [];
        $unknown = [];
        foreach ($answers as $key => $answer) {
            $index = array_search((string) $key, $keys, true);
            if ($index === false) {
                $unknown[] = (string) $key;
            } else {
                // answers are untrusted: only scalars count (a nested value is ignored)
                $byIndex[$index] = is_array($answer) ? array_map('strval', array_values(array_filter($answer, 'is_scalar'))) : (is_scalar($answer) ? (string) $answer : '');
            }
        }
        $result = FormLogic::evaluate($content, $byIndex);

        return [
            'visible' => array_map(static fn (int $i): string => (string) $keys[$i], array_keys(array_filter($result['visible']))),
            'lines' => array_map(static fn (array $line): array => ['label' => $line[0], 'amount' => $line[1]], $result['lines']),
            'total' => $result['total'], 'shown' => $result['shown'], 'variant' => $result['variant'], 'unknown_keys' => $unknown,
        ];
    }

    /** Every field gets a unique key /^k[a-z0-9]{4}$/: a valid unused one is kept, otherwise a new one is drawn. */
    public static function sanitizeElement(array $content, string $place, array &$errors): array
    {
        $used = [];
        // the technical names asked for: a key that is drawn never takes one of them
        $asked = [];
        foreach ($content['fields'] ?? [] as $i => $field) {
            $asked[$i] = strtolower(trim((string) ($field['name'] ?? '')));
        }
        foreach ($content['fields'] ?? [] as $i => $field) {
            $key = (string) ($field['key'] ?? '');
            if (preg_match('/^k[a-z0-9]{4}$/', $key) !== 1 || isset($used[$key])) {
                do {
                    $key = 'k' . substr(bin2hex(random_bytes(3)), 0, 4);
                } while (isset($used[$key]) || in_array($key, $asked, true));
            }
            $used[$key] = true;
            $content['fields'][$i]['key'] = $key;
            // per option one image from Media or one icon key; anything else is dropped (the tile then shows the label alone)
            $lines = [];
            foreach (explode("\n", (string) ($field['option_media'] ?? '')) as $n => $line) {
                $line = trim($line);
                if ($line !== '' && preg_match(Build::IMAGE_PATTERN, $line) !== 1 && !isset(\Talea\Builder\Icons::SET[$line])) {
                    $errors[$place . '.fields.' . $i . '.option_media'] = 'Option ' . ($n + 1) . ': use an image from Media (media/…) or an icon name.';
                    $line = '';
                }
                $lines[] = $line;
            }
            $content['fields'][$i]['option_media'] = rtrim(implode("\n", $lines));
        }
        // the technical names: a bad one is cleared (the field then uses its key) and reported, the field is kept
        $taken = [];
        foreach ($content['fields'] ?? [] as $i => $field) {
            $name = $asked[$i];
            $content['fields'][$i]['name'] = '';
            if ($name === '') {
                continue;
            }
            $problem = \Talea\Builder\FormFieldNames::problem($name, (string) $content['fields'][$i]['key'], $i, array_column($content['fields'], 'key'), $taken);
            if ($problem !== null) {
                $label = trim((string) ($field['label'] ?? ''));
                $errors[$place . '.fields.' . $i . '.name'] = ($label !== '' ? $label : t('Field %d', $i + 1)) . ': ' . t($problem); // the sentences are literals of FormFieldNames::problem(), translated here (admin dictionary)
                continue;
            }
            $taken[$name] = true;
            $content['fields'][$i]['name'] = $name;
        }
        if (($content['calculation'] ?? 'live') === 'after_contact' && !in_array('estimate', array_column($content['fields'] ?? [], 'type'), true)) {
            $errors[$place . '.calculation'] = 'Showing the estimate after the contact details needs an estimate field; it was set to "while answering".';
            $content['calculation'] = 'live';
        }
        $replyTo = trim((string) ($content['confirmation_reply_to'] ?? ''));
        if ($replyTo !== '' && count(\Talea\Core\Mail::addresses($replyTo)) !== 1) {
            $errors[$place . '.confirmation_reply_to'] = 'Replies to the thank-you e-mail need one valid e-mail address.';
            $content['confirmation_reply_to'] = '';
        }
        if (($content['destination'] ?? 'enquiry') === 'collection') {
            // the collection by its ID, or by its address (slug) as list_collections names it (Core\CollectionSubmission::collection)
            $named = (string) ($content['collection'] ?? '');
            if ((!\Talea\Core\Uuid::valid($named) && preg_match('/^[a-z0-9-]{1,110}$/', $named) !== 1) || trim((string) ($content['item_name'] ?? '')) === '') {
                $errors[$place . '.destination'] = 'A form that adds to a collection needs the collection (its ID) and a name for the item; it was set back to Enquiries.';
                $content['destination'] = 'enquiry';
            }
            $content['mapping'] = array_values(array_filter((array) ($content['mapping'] ?? []), static fn (mixed $row): bool => is_array($row)
                && preg_match(\Talea\Builder\Collections::KEY_PATTERN, (string) ($row['target'] ?? '')) === 1 && trim((string) ($row['template'] ?? '')) !== ''));
        } else {
            $content['collection'] = $content['item_name'] = '';
            $content['mapping'] = [];
        }
        $content['fields'] = FormNews::sanitize($content['fields'] ?? [], $place, $errors, ($content['destination'] ?? 'enquiry') === 'enquiry');
        $content['logic'] = FormLogic::sanitize($content['logic'] ?? null, $content['fields'], $place . '.logic', $errors);

        return $content;
    }

    public static function baseCss(): string
    {
        // the anchor after sending points to the form: an offset so that the heading above it is visible too and the sticky header does not cover it
        return '.tl-form { display: grid; gap: var(--tl-space-s); color: var(--tl-on, currentColor); --tl-form-focus: var(--tl-on); }
.tl-form, .tl-form-done { scroll-margin-top: 6rem; }
.tl-field { display: grid; gap: var(--tl-space-2xs); margin: 0; }
.tl-field > label { font-weight: 600; }
.tl-field input:not([type="checkbox"]):not([type="radio"]), .tl-field select, .tl-field textarea { box-sizing: border-box; width: 100%; padding: 0.7em 0.9em; border: 1px solid var(--tl-field-line, color-mix(in oklab, var(--tl-color-text) 60%, var(--tl-color-background))); border-radius: var(--tl-radius); background: var(--tl-color-background); color: var(--tl-color-text); font: inherit; }
.tl-field textarea { min-height: 8em; resize: vertical; }
.tl-field ::placeholder { color: var(--tl-color-muted); opacity: 1; }
/* the autofill tint of the browser, made opaque over the page colour: the same on the page, and a light section no longer shows through in dark mode */
.tl-field :autofill { --tl-autofill: inset 0 0 0 100vmax light-dark(#e8f0fe, color-mix(in srgb, rgb(70 90 126) 40%, var(--tl-color-background))); box-shadow: var(--tl-autofill); }
.tl-field :focus-visible { outline: 2px solid var(--tl-on, var(--tl-color-primary)); outline-offset: var(--tl-focus-offset, 1px); }
:where(.tl-form) :focus-visible { outline-color: var(--tl-on, var(--tl-accent, #1f4fe0)); outline-offset: var(--tl-focus-offset, 2px); }
.tl-field-consent label { display: flex; gap: var(--tl-space-xs); align-items: flex-start; }
.tl-field-consent input { margin-block-start: 0.3em; accent-color: var(--tl-color-primary); }
.tl-field input[type="file"]::file-selector-button { margin-inline-end: 0.8em; padding: 0.45em 1em; border: 1px solid var(--tl-color-line); border-radius: var(--tl-radius); background: var(--tl-field-surface, var(--tl-color-surface)); color: var(--tl-color-text); font: inherit; font-weight: 600; cursor: pointer; }
.tl-step { display: grid; gap: var(--tl-space-s); margin: 0; padding: 0; border: 0; }
.tl-step > legend { margin-bottom: var(--tl-space-xs); font-weight: 700; font-size: 1.1em; }
.tl-steps-navigation { display: flex; flex-wrap: wrap; gap: var(--tl-space-xs); align-items: center; }
.tl-steps-navigation span { margin-inline-end: auto; color: var(--tl-on, var(--tl-color-muted)); font-size: 0.9em; }
.tl-estimate { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.5em; padding: 0.75em 1em; border-radius: var(--tl-radius-m); background: var(--tl-card-surface, var(--tl-color-surface)); color: var(--tl-card-text, currentColor); }
.tl-estimate output { font-size: 1.4em; font-weight: 700; }
.tl-estimate small { flex-basis: 100%; }
.tl-basket { display: grid; gap: var(--tl-space-xs); margin: 0; padding: 0; list-style: none; }
.tl-basket li { display: flex; flex-wrap: wrap; align-items: center; gap: var(--tl-space-xs); padding: 0.5em 0.75em; border: 1px solid var(--tl-color-line); border-radius: var(--tl-radius-m); }
.tl-basket li > span { flex: 1 1 12rem; }
.tl-basket input { width: 5em; }
.tl-basket button { background: none; border: 0; color: inherit; text-decoration: underline; cursor: pointer; font: inherit; }
.tl-basket-empty { margin: 0; color: var(--tl-on, var(--tl-color-muted)); }
.tl-field-policy { display: inline-block; margin-inline-start: 1.6em; font-size: var(--tl-step--1); -webkit-text-fill-color: var(--tl-on, var(--tl-link, currentColor)); text-decoration-color: var(--tl-on, var(--tl-link, currentColor)); }
.tl-required { color: var(--tl-mark-on, var(--tl-on, var(--tl-color-primary))); background-color: var(--tl-mark-ground, transparent); box-shadow: 0 0 0 0.15em var(--tl-mark-ground, transparent); }
.tl-field fieldset { display: grid; gap: var(--tl-space-2xs); margin: 0; padding: 0; border: 0; }
.tl-field legend { margin-block-end: var(--tl-space-2xs); padding: 0; font-weight: 600; }
.tl-field fieldset label { display: flex; gap: var(--tl-space-xs); align-items: center; font-weight: 400; }
.tl-field fieldset input { accent-color: var(--tl-color-primary); }
.tl-field [aria-invalid="true"] { border-color: color-mix(in oklch, #c4281c 80%, var(--tl-color-text)) !important; box-shadow: 0 0 0 1px color-mix(in oklch, #c4281c 80%, var(--tl-color-text)), var(--tl-error-halo, 0 0 #0000), var(--tl-autofill, 0 0 #0000); }
/* a field the visitor has left wrong (an e-mail without @, a required field left empty) shows it once they interacted with it, not before */
.tl-field :is(input, select, textarea):user-invalid:not([type="checkbox"]):not([type="radio"]) { border-color: color-mix(in oklch, #c4281c 80%, var(--tl-color-text)); box-shadow: 0 0 0 1px color-mix(in oklch, #c4281c 80%, var(--tl-color-text)), var(--tl-error-halo, 0 0 #0000), var(--tl-autofill, 0 0 #0000); }
.tl-field-help { color: var(--tl-on, var(--tl-color-muted)); font-size: var(--tl-step--1); }
.tl-field-error { color: color-mix(in oklch, #c4281c 60%, var(--tl-color-text)); font-size: var(--tl-step--1); background: var(--tl-error-bg, none); padding: var(--tl-error-pad, 0); }
/* after a refused send image/captcha.js asks for a file again: it reads like a field error, bold and with a bar, not like help text */
.tl-file-again { display: block; margin-block-start: var(--tl-space-2xs); padding-inline-start: var(--tl-space-xs); border-inline-start: 3px solid color-mix(in oklch, #c4281c 80%, var(--tl-color-text)); color: color-mix(in oklch, #c4281c 60%, var(--tl-color-text)); font-size: var(--tl-step--1); font-weight: 600; background: var(--tl-error-bg, none); }
.tl-form-done, .tl-form-error { margin: 0; padding: var(--tl-space-m); border-radius: var(--tl-radius); }
.tl-form-note { margin: 0; padding: var(--tl-space-s) var(--tl-space-m); border-radius: var(--tl-radius); background: var(--tl-card-soft, var(--tl-color-primary-soft)); color: var(--tl-card-text, var(--tl-color-text)); }
.tl-form-actions { display: flex; flex-wrap: wrap; gap: var(--tl-space-s); align-items: center; }
.tl-form-history { font-size: var(--tl-step--1); }
.tl-form-history summary { cursor: pointer; }
.tl-form-history a { -webkit-text-fill-color: var(--tl-on, var(--tl-link, currentColor)); text-decoration-color: var(--tl-on, var(--tl-link, currentColor)); }
.tl-form-history ol { margin: var(--tl-space-2xs) 0 0; padding-inline-start: 1.5em; }
.tl-form-done { background: var(--tl-card-soft, var(--tl-color-primary-soft)); color: var(--tl-card-text, var(--tl-color-text)); }
.tl-form-error { background: color-mix(in oklch, #c4281c 12%, var(--tl-color-background)); color: color-mix(in oklch, #c4281c 60%, var(--tl-color-text)); }
.tl-form-done p + p, .tl-form-done ol + p { margin-block-start: var(--tl-space-s); }
.tl-form-done .tl-steps-heading { font-weight: 600; }
.tl-form-done ol { margin: var(--tl-space-2xs) 0 0; padding-inline-start: 1.5em; }
.tl-form-done .tl-result-image { display: block; max-inline-size: 100%; block-size: auto; border-radius: var(--tl-radius-m, 0.5rem); }
.tl-form-done .tl-result-heading { font-size: var(--tl-step-2, 1.5rem); line-height: 1.2; }
.tl-form-done .tl-result-amount { font-size: var(--tl-step-3, 2rem); line-height: 1.1; font-variant-numeric: tabular-nums; }
.tl-form-done .tl-result-breakdown { display: grid; gap: var(--tl-space-3xs, 0.25rem); margin: var(--tl-space-s) 0 0; padding: 0; list-style: none; font-variant-numeric: tabular-nums; }
.tl-form-done .tl-result-breakdown li { display: flex; justify-content: space-between; gap: var(--tl-space-m); border-block-end: 1px solid var(--tl-color-line); padding-block-end: var(--tl-space-3xs, 0.25rem); }
.tl-field .tl-tiles { grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); gap: var(--tl-space-xs); }
.tl-field .tl-tiles label { position: relative; flex-direction: column; justify-content: flex-start; padding: var(--tl-space-xs); border: 2px solid var(--tl-color-line); border-radius: var(--tl-radius-m); background: var(--tl-color-background); color: var(--tl-card-text, currentColor); text-align: center; cursor: pointer; }
.tl-tiles input { position: absolute; inset-block-start: 0.5rem; inset-inline-start: 0.5rem; z-index: 1; }
.tl-tiles label:has(input:checked) { border-color: var(--tl-color-primary); background: var(--tl-card-soft, var(--tl-color-primary-soft)); }
.tl-tiles label:has(input:focus-visible) { outline: 2px solid var(--tl-on, var(--tl-color-primary)); outline-offset: var(--tl-focus-offset, 2px); }
.tl-field .tl-tiles input:focus-visible { outline-color: var(--tl-card-text, var(--tl-color-primary)); outline-offset: 1px; }
.tl-tile-media { display: grid; place-items: center; inline-size: 100%; }
.tl-tile-media img { inline-size: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: var(--tl-radius); }
.tl-tile-media svg { inline-size: 2.5rem; block-size: 2.5rem; color: var(--tl-color-primary); }
.tl-range-row { display: flex; gap: var(--tl-space-xs); align-items: center; }
.tl-range-row input { flex: 1; accent-color: var(--tl-color-primary); }
.tl-range-row output { min-inline-size: 3em; font-weight: 700; text-align: end; }
.tl-field .tl-timerange-inputs { display: flex; flex-wrap: wrap; gap: var(--tl-space-s); }
.tl-field .tl-timerange-inputs label { flex-direction: column; align-items: stretch; gap: var(--tl-space-3xs, 0.15rem); }
.tl-form-layout, .tl-form-layout .tl-step { grid-template-columns: repeat(6, minmax(0, 1fr)); column-gap: var(--tl-space-m); }
.tl-form-layout > *, .tl-form-layout .tl-step > * { grid-column: 1 / -1; }
@media (min-width: 768px) { .tl-form-layout .tl-span-4 { grid-column: span 4; } .tl-form-layout .tl-span-3 { grid-column: span 3; } .tl-form-layout .tl-span-2 { grid-column: span 2; } }
.tl-form [hidden] { display: none !important; }' . "\n" . self::selectCss('.tl-field'); // the display of steps, fields and buttons above would otherwise beat the hidden attribute
    }

    /**
     * A dropdown drawn by the design system instead of the operating system's own list: the customizable select
     * (`appearance: base-select`) keeps the native control (keyboard, form value, validation, screen readers) and lets
     * the button, the list, the arrow and the check mark take the design tokens. A browser without it (Firefox) keeps its
     * own list. $scope is the selector of the field around the select.
     */
    public static function selectCss(string $scope): string
    {
        $select = $scope . ' select';

        return '@supports (appearance: base-select) {
' . $select . ', ' . $select . '::picker(select) { appearance: base-select; }
' . $select . ' { display: flex; align-items: center; justify-content: space-between; gap: var(--tl-space-xs); cursor: pointer; }
' . $select . ':has(> option[value=""]:checked) { color: var(--tl-color-muted); }
' . $select . '::picker-icon { color: var(--tl-color-muted); }
' . $select . ':open::picker-icon { rotate: 180deg; }
' . $select . '::picker(select) { box-sizing: border-box; min-inline-size: anchor-size(width); max-block-size: min(22rem, 60dvh); margin-block: var(--tl-space-3xs, 0.25rem); padding: var(--tl-space-3xs, 0.25rem); border: 1px solid var(--tl-color-line); border-radius: var(--tl-radius); background: var(--tl-color-background); color: var(--tl-color-text); font: inherit; box-shadow: var(--tl-shadow-m, 0 0.5rem 1.5rem color-mix(in oklch, var(--tl-color-text) 18%, transparent)); }
' . $select . ' option { display: flex; align-items: center; gap: var(--tl-space-xs); padding: 0.55em 0.75em; border-radius: calc(var(--tl-radius) / 1.5); color: var(--tl-color-text); cursor: pointer; }
' . $select . ' option:is(:hover, :focus-visible) { background: var(--tl-field-surface, var(--tl-color-surface)); }
' . $select . ' option:checked { background: var(--tl-color-primary-soft); color: var(--tl-color-primary); font-weight: 600; }
' . $select . ' option::checkmark { order: 1; margin-inline-start: auto; }
' . $select . ' option[value=""] { color: var(--tl-color-muted); font-weight: 400; }
}';
    }

    /** A field's width in columns of six (2, 3 or 4) as a class on its outermost tag; anything else leaves it full width. */
    private static function span(string $html, int $span): string
    {
        if ($html === '' || !in_array($span, [2, 3, 4], true)) {
            return $html;
        }
        $marked = preg_replace('/^<([a-z]+)\b([^>]*?)\bclass="/', '<$1$2class="tl-span-' . $span . ' ', $html, 1, $count);
        if ($count === 1) {
            return (string) $marked;
        }

        return (string) preg_replace('/^<([a-z]+)\b/', '<$1 class="tl-span-' . $span . '"', $html, 1);
    }

    /** Form anchor (where the page returns after sending): the same as the id the form gets when rendered. */
    public static function anchor(array $p): string
    {
        return $p['anchor'] ?? (!empty($p['style']) ? 's-' . $p['id'] : 'form-' . $p['id']);
    }

    /** How many people one registration of a course brings: 1 … $max (the server clamps the posted `seats` again). */
    private static function seatsField(int $max, string $element): string
    {
        $id = 'f-' . $element . '-seats';

        return '<p class="tl-field"><label for="' . $id . '"><span>' . e(t('How many people are coming?')) . '</span></label><select id="' . $id . '" name="seats">'
            . implode('', array_map(fn (int $n): string => '<option value="' . $n . '">' . e($n === 1 ? t('1 person') : t('%d people', $n)) . '</option>', range(1, $max))) . '</select>'
            . '<small class="tl-field-help">' . e(t('Up to %d per registration.', $max)) . '</small></p>';
    }

    /** The CAPTCHA widget when the site has one (2.6); in the editor only a note, the provider's script does not load there. */
    public static function captcha(Context $k): string
    {
        if (\Talea\Core\Captcha::provider($k->app->settings()) === null) {
            return '';
        }

        return $k->editor ? '<p class="tl-field tl-captcha"><small>' . e(t('CAPTCHA is checked here when the form is sent.')) . '</small></p>'
            : '<div class="tl-field">' . \Talea\Core\Captcha::widget($k->app->settings()) . '</div>';
    }

    /** Message after sending by the code in the url (?form=<id>&result=<code>) – the text never comes from the url. */
    public static function messages(string $code): string
    {
        return match ($code) {
            'field', 'file_large', 'file_type', 'file_required' => t('Please check the highlighted field.'),
            'too_large' => \Talea\Core\FormUploads::tooLarge(),
            'limit' => t('Too many messages have come from your address in a short time. Please try again later.'),
            'too_fast' => t('The form was sent before we could check that a person is sending it. Please wait a moment and send it again.'),
            'verification' => t('The form could not be verified. Reload the page and try again.'),
            'expired' => t('The form was open too long. Your entries are still there, please send it again.'),
            'captcha' => t('Please confirm that you are not a robot and send the form again.'),
            'full' => t('This event is fully booked.'),
            'closed' => t('Registration is closed.'),
            'busy' => t('Many people are registering right now. Please send the form again.'),
            default => t('The message could not be sent. Please try again.'),
        };
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        $o = $p['content'];
        $r = $k->app->request;
        $result = $r->get('form') === $p['id'] ? $r->get('result') : '';
        $id = str_contains($a, ' id="') ? '' : ' id="' . e(self::anchor($p)) . '"';
        $hasBasket = in_array('basket', array_column($o['fields'], 'type'), true);
        if (($screen = \Talea\Front\FormResult::html($k->app, $p, $k, $a)) !== null) {
            return $screen; // the result of a quiz or calculator that shows it after the contact details (signed link)
        }
        if ($result === 'ok') {
            // data-sent: image/web.js reports the conversion (the talea:form_sent event and dataLayer, when the site has it);
            // data-basket-sent: the enquiry basket was sent – the script empties it
            // after the thank-you text the next steps, the reply deadline and who replies (2.12, Front\NextSteps) when the form has them
            return '<div' . Text::withClass($a, 'tl-form-done') . $id . ' role="status" data-sent="' . e($o['name']) . '"' . ($hasBasket ? ' data-basket-sent' : '') . '><p>' . e($o['thank_you']) . '</p>'
                . \Talea\Front\NextSteps::html($k->app, $o) . '</div>';
        }
        // the registration form of an event (2.11, Core\Calendar): closed after the event or its deadline, or when it is full. A course
        // (not repeating) says it with the holder's texts, answers a registration with the thank-you text of its state and, when it is
        // full and has a waiting list, keeps the form for the waiting list.
        $reg = !$k->editor ? (array) ($k->item['_registration'] ?? []) : [];
        $registration = (string) ($reg[0] ?? '');
        [$isCourse, $waitlist] = [!empty($reg[3]), !empty($reg[4])];
        $page = fn (string $id): string => \Talea\Core\Messages::text($k->app->settings(), $id, 'body', \Talea\Core\Language::siteColumn());
        $thanks = ['registered' => 'course_thanks_registered', 'request' => 'course_thanks_request', 'waitlisted' => 'course_thanks_waitlisted'];
        if ($isCourse && isset($thanks[$result])) {
            return '<div' . Text::withClass($a, 'tl-form-done') . $id . ' role="status"><p>' . e($page($thanks[$result])) . '</p></div>';
        }
        $waitingList = $isCourse && $registration === 'full' && $waitlist;
        if ($registration === 'closed' || ($registration === 'full' && !$waitingList)) {
            $text = $isCourse && $registration === 'closed' ? $page('course_closed') : self::messages($registration);

            return '<div' . Text::withClass($a, 'tl-form-done') . $id . ' role="status"><p>' . e($text) . '</p></div>';
        }
        $k->types['button'] = true; // the form button looks like the Button element
        // a personal link: only its own form shows the person's answers and takes the link (Core\FormLinks)
        $forLink = $k->linkToken !== '' && ($k->linkForm === 0 || (int) ($p['form_id'] ?? 0) === $k->linkForm);
        $filled = $forLink ? $k->prefill : [];
        $canSave = $forLink && !empty($o['link_save']);
        $html = match (true) {
            $result === 'saved' && $canSave => '<p class="tl-form-note" role="status">' . e(t('Your draft is saved. You can come back with the same link and send it when it is ready.')) . '</p>',
            $result !== '' => '<p class="tl-form-error" role="alert" tabindex="-1">' . e(self::messages($result) . ($r->get('file') === '1' ? ' ' . t('Please choose your file again too.') : '')) . '</p>', // tabindex: image/answer.js puts the focus on it
            // only the person's own saved draft is announced; the site's suggestion (prefill by "site") comes without a note
            $filled !== [] && $k->prefillBy === 'person' => '<p class="tl-form-note">' . e(t('Your saved draft is filled in. Change what you like and send it when it is ready.')) . '</p>',
            default => '',
        };
        if ($canSave && count($k->linkDrafts) > 1) {
            // the history of drafts – our suggestion and what the person saved: each one can be loaded back into the form (?version=n)
            $items = '';
            foreach ($k->linkDrafts as $n => $draft) {
                $mark = trim((string) ($o['link_site_label'] ?? '')) ?: t('our suggestion');
                $when = e(format_date($draft['at'], true) . ($draft['by'] === 'site' && $mark !== '-' ? ' · ' . $mark : ''));
                $items .= '<li>' . ($n === $k->linkVersion ? '<strong aria-current="true">' . $when . '</strong>' : '<a href="' . e($k->app->url($r->path()) . '?version=' . $n) . '">' . $when . '</a>') . '</li>';
            }
            $html .= '<details class="tl-form-history"><summary>' . e(t('Saved versions (%d)', count($k->linkDrafts))) . '</summary><ol>' . $items . '</ol></details>';
        }
        $invalid = $result === 'field' || in_array($result, \Talea\Core\FormUploads::FILE_CODES, true) ? $r->getInt('field', -1) : -1;
        // a full course with a waiting list keeps its form: the holder's note on top, the button joins the list
        $html .= $waitingList ? '<p class="tl-form-note">' . e($page('course_full')) . '</p>' : '';
        $seatsField = $isCourse && (int) ($reg[2] ?? 1) > 1 ? self::seatsField((int) $reg[2], $p['id']) : '';
        [$steps, $stepTitle, $current] = [[], '', ''];
        $afterContact = ($o['calculation'] ?? 'live') === 'after_contact';
        [$logic, $targets] = self::logicForPage($o, $afterContact);
        // a live form whose rules choose a result variant: the variants wait hidden after the estimate (or after the last question)
        $variants = self::liveVariants($o, $logic, $k);
        $widths = \Talea\Builder\FormRecords::widths($o['widths'] ?? []);
        foreach ($o['fields'] as $i => $field) {
            if ($field['type'] === 'hidden') {
                // the value is the form's own (Front\Forms) and the visitor normally neither sees nor sends it; on a collection item
                // page it may have been filled from the item ({{nazev}} in a job's template, 2.11), so there it travels with the form –
                // the server takes it only when its own value is a placeholder, and only as short plain text
                $current .= $k->item !== null && (string) ($field['value'] ?? '') !== '' ? '<input type="hidden" name="' . e(self::fieldName($field, $i)) . '" value="' . e((string) $field['value']) . '">' : '';
                continue;
            }
            if ($field['type'] === 'step') {
                $steps[] = [$stepTitle, $current]; // a new step of a multi-step form (2.12)
                [$stepTitle, $current] = [(string) $field['label'], ''];
                continue;
            }
            if ($seatsField !== '' && in_array($field['type'], ['checkbox', 'news'], true)) {
                $current .= $seatsField; // before the consent checkbox
                $seatsField = '';
            }
            $one = match ($field['type']) {
                'basket' => self::basketField($field, $i, $p['id'], $i === $invalid, $k),
                'estimate' => self::estimateField($field, $o['fields'], $afterContact),
                default => self::fields($field, $i, $p['id'], $i === $invalid, \Talea\Core\Privacy::policyUrl($k->app->settings()), $k, !$afterContact,
                    in_array($field['type'], ['checkbox', 'news'], true) ? null : $filled[(string) ($field['key'] ?? '')] ?? null), // a consent is never filled in for the person (an older draft may hold one)
            };
            // a field a rule shows or skips (2.12): the script (data-logic) hides it as the answers change; without the script it is always shown
            $one = $one !== '' && isset($targets[$i]) ? '<div class="tl-condition" data-field="' . $i . '">' . $one . '</div>' : $one;
            // its width where the form is placed (Elements\FormEmbed): columns of six, on the outermost tag of the field
            $current .= self::span($one, (int) ($widths[(string) ($field['key'] ?? '')] ?? 0));
            if ($field['type'] === 'estimate' && $variants !== '') {
                $current .= $variants;
                $variants = '';
            }
        }
        $current .= $seatsField . $variants; // a form without a consent checkbox: after the last field
        if ($steps === []) {
            $html .= $current;
        } else {
            // a multi-step form (2.12): one fieldset per step; the script shows one at a time with Back and Next, without it they are all shown
            $steps[] = [$stepTitle, $current];
            $html .= '<div class="tl-form-steps" data-steps>' . implode('', array_map(fn (array $step, int $n): string => '<fieldset class="tl-step"><legend>'
                . e($step[0] !== '' ? $step[0] : t('Step %d', $n + 1)) . '</legend>' . $step[1] . '</fieldset>', $steps, array_keys($steps))) . '</div>';
        }
        $antispam = new Antispam($k->app->db(), $k->app->settings());

        // data-form: after an error image/forms.js puts back into the fields what the visitor filled in (only their browser keeps it)
        // a form with files names itself in its address: a request over post_max_size arrives empty (Core\FormUploads), and the total goes to the script
        $hasFiles = \Talea\Core\FormUploads::hasFileField($o);
        $files = $hasFiles ? ' enctype="multipart/form-data"' . (\Talea\Core\FormUploads::limits()[1] > 0 ? ' data-max-total="' . \Talea\Core\FormUploads::limits()[1] . '" data-too-large-total="' . e(\Talea\Core\FormUploads::tooLarge()) . '"' : '') : '';

        return '<form' . Text::withClass($a, $widths !== [] ? 'tl-form tl-form-layout' : 'tl-form') . $id . ' method="post" action="' . e($k->url('form') . ($hasFiles ? '?form=' . rawurlencode($p['id']) : '')) . '"' . $files . ' data-form="' . e($p['id']) . '"'
            . ' data-fields="' . e((string) json_encode(array_map(static fn (array $f, int $n): string => self::fieldName($f, $n), $o['fields'], array_keys($o['fields'])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"'
            . ($logic !== [] ? ' data-logic="' . e((string) json_encode($logic, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)) . '"' : '') . '>'
            . '<input type="hidden" name="source" value="' . e($k->source) . '"><input type="hidden" name="element" value="' . e($p['id']) . '">'
            . ($forLink ? '<input type="hidden" name="link" value="' . e($k->linkToken) . '">' : '')
            . '<input type="hidden" name="back" value="' . e($k->app->url($r->path())) . '">' . \Talea\Front\Forms::ATTRIBUTION_FIELDS
            . $antispam->fields('form|' . $k->source . '|' . $p['id'])
            . (trim((string) ($o['heading'] ?? '')) !== '' ? '<h2 class="tl-form-heading">' . e($o['heading']) . '</h2>' : '')
            . (trim((string) ($o['intro'] ?? '')) !== '' ? '<p class="tl-form-intro">' . nl2br(e($o['intro'])) . '</p>' : '')
            . $html
            . (empty($o['no_captcha']) ? self::captcha($k) : '')
            . '<p class="tl-field' . ($canSave ? ' tl-form-actions' : '') . '"><button class="tl-button tl-button--primary" type="submit">' . e($waitingList ? t('Join the waiting list') : $o['button_text']) . '</button>'
            // saving a draft sends nothing: no field is checked, the link stays open (Front\Forms, Core\FormLinks::saveDraft)
            . ($canSave ? '<button class="tl-button tl-button--outline" type="submit" name="save_draft" value="1" formnovalidate>' . e(t('Save draft')) . '</button>' : '')
            . '</p></form>';
    }

    /**
     * What the browser may know of the logic (data-logic of the form) and which fields a rule shows or skips. Rules that are not
     * broken, without labels; amounts and result variants only in a live form (add, quantity, result), multiply stays on the
     * server; a form that shows its result after the contact details carries no amount and no variant at all.
     *
     * @return array{0: array<string, mixed>, 1: array<int, true>} [data-logic or [], field index => true]
     */
    private static function logicForPage(array $o, bool $afterContact): array
    {
        $index = [];
        foreach ($o['fields'] as $i => $f) {
            if ((string) ($f['key'] ?? '') !== '') {
                $index[(string) $f['key']] = $i;
            }
        }
        $allowed = $afterContact ? ['skip', 'show_when'] : ['skip', 'show_when', 'add', 'quantity', 'result'];
        [$rules, $targets] = [[], []];
        foreach (FormLogic::rules($o) as $rule) {
            $then = [];
            foreach ($rule['then'] ?? [] as $action) {
                if (!in_array($action['do'] ?? '', $allowed, true)) {
                    continue;
                }
                unset($action['label']);
                $then[] = $action;
                if (in_array($action['do'], ['skip', 'show_when'], true) && isset($index[(string) ($action['field'] ?? '')])) {
                    $targets[$index[$action['field']]] = true;
                }
            }
            if ($then !== []) {
                $rules[] = ['match' => $rule['match'] ?? 'all', 'when' => $rule['when'] ?? [], 'then' => $then];
            }
        }
        $estimate = null;
        foreach ($o['fields'] as $f) {
            if ($f['type'] === 'estimate') {
                $estimate = $f;
                break;
            }
        }
        if ($rules === [] && ($afterContact || $estimate === null)) {
            return [[], $targets];
        }
        $logic = ['fields' => array_map(static fn (array $f): array => ['key' => (string) ($f['key'] ?? ''), 'type' => (string) $f['type']], array_values($o['fields'])), 'rules' => $rules];
        if (!$afterContact && $estimate !== null) {
            $logic['estimate'] = ['base' => self::price($estimate['base_price'] ?? ''), 'below' => (float) ($estimate['range_below'] ?? 0), 'above' => (float) ($estimate['range_above'] ?? 0),
                'round' => (float) ($estimate['round_to'] ?? 0), 'minimum' => self::price($estimate['minimum'] ?? ''),
                'prefix' => mb_substr(trim((string) ($estimate['unit_prefix'] ?? '')), 0, 10),
                'suffix' => mb_substr(trim((string) (($estimate['unit_suffix'] ?? '') !== '' ? $estimate['unit_suffix'] : ($estimate['currency'] ?? ''))), 0, 10)];
        }

        return [$logic, $targets];
    }

    /**
     * The result variants of a live form whose rules choose one (data-logic carries those rules): each one hidden, image/forms.js
     * shows the one the answers lead to, as Builder\FormLogic picks it on the server. Without the script none is shown.
     */
    private static function liveVariants(array $o, array $logic, Context $k): string
    {
        $used = [];
        foreach ($logic['rules'] ?? [] as $rule) {
            foreach ($rule['then'] as $action) {
                if ($action['do'] === 'result') {
                    $used[(string) $action['variant']] = true;
                }
            }
        }
        $html = '';
        foreach ($o['logic']['results'] ?? [] as $v) {
            $v = is_array($v) ? \Talea\Front\FormResult::variant($o, (string) ($v['key'] ?? '')) : null;
            if ($v === null || !isset($used[$v['key']])) {
                continue;
            }
            $link = '';
            if ($v['button_text'] !== '' && $v['button_link'] !== '') {
                $k->types['button'] = true;
                $link = '<p><a class="tl-button tl-button--primary" href="' . e($v['button_link']) . '">' . e($v['button_text']) . '</a></p>';
            }
            $html .= '<div class="tl-form-done tl-form-variant" data-variant="' . e($v['key']) . '"' . ($v['show_amount'] ? ' data-amount' : '') . ' hidden>'
                . ($v['image'] !== '' ? '<img class="tl-result-image" src="' . e($k->image($v['image'])) . '" alt="" loading="lazy">' : '')
                . ($v['heading'] !== '' ? '<p class="tl-result-heading"><strong>' . e($v['heading']) . '</strong></p>' : '')
                . ($v['text'] !== '' ? '<p>' . nl2br(e($v['text'])) . '</p>' : '') . $link . '</div>';
        }

        return $html === '' ? '' : '<div class="tl-field tl-form-variants" aria-live="polite">' . $html . '</div>';
    }

    /**
     * The enquiry basket field (2.11, Builder\Products): the products the visitor collected with Add to enquiry, which the
     * script keeps in the browser and writes into the hidden field as JSON. Without the script a product opened from Add to
     * enquiry (?product=collection/item&variant=…&quantity=…) is in it, checked like any basket line.
     */
    private static function basketField(array $field, int $i, string $element, bool $error, Context $k): string
    {
        $r = $k->app->request;
        $prefill = '[]';
        $list = '';
        if (preg_match('#^([a-z0-9-]{1,110})/([a-z0-9-]{1,160})$#', $r->get('product'), $m) === 1) {
            $line = ['c' => $m[1], 'i' => $m[2], 'v' => mb_substr($r->get('variant'), 0, 100), 'q' => max(1, min(9999, $r->getInt('quantity', 1)))];
            $lines = \Talea\Builder\Products::basketLines($k->app->db(), (string) json_encode([$line]), $k->app);
            if ($lines !== null && $lines !== []) {
                $row = $k->app->db()->one(
                    'SELECT p.item_id, p.name FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE k.slug = ? AND p.slug = ? AND p.visible = TRUE AND p.deleted_at IS NULL AND ' . \Talea\Core\Members::accessible($k->app, 'item', 'p.item_id') . ' ORDER BY p.item_id ASC LIMIT 1',
                    [$m[1], $m[2]],
                );
                if ($row !== null) {
                    if (\Talea\Core\Members::isGated($k->app->db(), 'item', (int) $row['item_id'])) {
                        $k->withoutCache = true;
                    }
                    $line['n'] = (string) $row['name'];
                    $prefill = (string) json_encode([$line], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $list = '<li>' . e($lines[0]) . '</li>';
                }
            }
        }
        $id = 'f-' . $element . '-' . $i;
        $star = $field['required'] ? ' <span class="tl-required" aria-hidden="true">*</span>' : '';
        $message = $error ? '<span class="tl-field-error" id="' . $id . '-error">' . e(t('Add at least one product to the enquiry.')) . '</span>' : '';

        return '<div class="tl-field tl-basket-field" id="poptavka"><span class="tl-caption" id="' . $id . '">' . e($field['label']) . $star . '</span>'
            . '<ul class="tl-basket" data-basket-list aria-labelledby="' . $id . '">' . $list . '</ul>'
            . '<p class="tl-basket-empty"' . ($list !== '' ? ' hidden' : '') . '>' . e(t('The enquiry is empty – add products with Add to enquiry.')) . '</p>'
            . '<input type="hidden" name="' . e(self::fieldName($field, $i)) . '" value="' . e($prefill) . '" data-basket-field' . ($field['required'] ? ' data-required' : '') . '>' . $message . '</div>';
    }

    private static function fields(array $field, int $i, string $element, bool $error = false, string $privacyPolicy = '', ?Context $k = null, bool $amounts = true, string|array|null $value = null): string
    {
        // what a personal link fills in (Core\FormLinks): the person sees it and may change it
        $given = is_array($value) ? array_map('strval', $value) : ($value !== null && $value !== '' ? [(string) $value] : []);
        $valueAttribute = $given !== [] && !is_array($value) ? ' value="' . e((string) $value) . '"' : '';
        $id = 'f-' . $element . '-' . $i;
        $displayName = e(self::fieldName($field, $i));
        $required = $field['required'] ? ' required' : '';
        $star = $field['required'] ? ' <span class="tl-required" aria-hidden="true">*</span>' : '';
        $labelText = e($field['label']);
        // a field the server rejected: marked and with a message that aria-describedby points to
        $marking = $error ? ' aria-invalid="true" aria-describedby="' . $id . '-error" autofocus' : '';
        $code = $k !== null && $field['type'] === 'file' ? \Talea\Core\FormUploads::fieldMessage($k->app->request->get('result')) : '';
        $message = $error ? '<span class="tl-field-error" id="' . $id . '-error">' . e($code !== '' ? $code : ($field['type'] === 'email' ? t('Enter a valid e-mail address.') : t('Please fill in this field correctly.'))) . '</span>' : '';
        if ($field['type'] === 'checkbox' || $field['type'] === 'news') {
            $link = $privacyPolicy !== '' ? ' <a class="tl-field-policy" href="' . e($privacyPolicy) . '" target="_blank" rel="noopener" aria-label="' . e(t('Privacy policy') . ' (' . t('open in a new window') . ')') . '">' . e(t('Privacy policy')) . ' <span aria-hidden="true">↗</span></a>' : '';

            return '<p class="tl-field tl-field-consent"><label><input type="checkbox" name="' . $displayName . '" value="1"' . ($given === ['1'] ? ' checked' : '') . $required . $marking . '> <span>' . $labelText . $star . '</span></label>' . $link . $message . '</p>';
        }
        if ($field['type'] === 'hidden') {
            return ''; // the value is the form's own (Front\Forms), the visitor neither sees nor sends it
        }
        if ($field['type'] === 'timerange') {
            // a personal link fills it in as "HH:MM-HH:MM" (Core\FormLinks::cleanPrefill)
            $range = explode('-', (string) ($given[0] ?? ''), 2);
            $time = fn (string $name, string $value): string => '<label><span>' . e($name) . '</span><input type="time" name="' . $displayName . '[]"'
                . ($value !== '' ? ' value="' . e($value) . '"' : '') . $required . $marking . '></label>';

            return '<div class="tl-field tl-timerange"><fieldset' . ($field['required'] ? ' aria-required="true"' : '') . '><legend>' . $labelText . $star . '</legend><div class="tl-timerange-inputs">'
                . $time(t('From'), $range[0]) . $time(t('To'), $range[1] ?? '') . '</div></fieldset>' . $message . '</div>';
        }
        if ($field['type'] === 'checkboxes' || $field['type'] === 'radio') {
            $multiple = $field['type'] === 'checkboxes';
            $display = (string) ($field['display'] ?? 'list');
            $tiles = in_array($display, ['image_tiles', 'icon_tiles'], true);
            $media = explode("\n", (string) ($field['option_media'] ?? ''));
            // an option's image or icon has the same line number as the option (its first line when a label repeats)
            $choices = $multiple ? 'checkbox_options' : 'choices';
            $line = [];
            foreach (explode("\n", (string) ($field[$choices] ?? '')) as $n => $text) {
                $label = array_key_first(self::optionPrices(['type' => $field['type'], $choices => $text]));
                if ($label !== null) {
                    $line += [(string) $label => $n];
                }
            }
            $options = '';
            $j = 0;
            foreach (self::optionPrices($field) as $m => $price) {
                $picture = '';
                if ($tiles) {
                    $source = trim($media[$line[(string) $m] ?? $j] ?? '');
                    $picture = match (true) {
                        $display === 'image_tiles' && preg_match(Build::IMAGE_PATTERN, $source) === 1 => '<span class="tl-tile-media"><img src="' . e($k?->image($source) ?? $source) . '" alt="" loading="lazy"></span>',
                        $display === 'icon_tiles' && isset(\Talea\Builder\Icons::SET[$source]) => '<span class="tl-tile-media">' . \Talea\Builder\Icons::svg($source) . '</span>',
                        default => '',
                    };
                }
                $checked = in_array((string) $m, $given, true) ? ' checked' : '';
                $input = $multiple
                    ? '<input type="checkbox" name="' . $displayName . '[]" value="' . e((string) $m) . '"' . ($amounts ? FormAttributes::priceData($price) : '') . $checked . $marking . '>'
                    : '<input type="radio" name="' . $displayName . '" value="' . e((string) $m) . '"' . ($amounts ? FormAttributes::priceData($price) : '') . $checked . ($j === 0 ? $required . $marking : '') . '>';
                $options .= '<label>' . $input . $picture . ($tiles ? '<span>' . e((string) $m) . '</span>' : ' ' . e((string) $m)) . '</label>';
                $j++;
            }
            $class = $tiles ? ' class="tl-tiles tl-tiles--' . ($display === 'image_tiles' ? 'image' : 'icon') . '"' : '';
            // required = at least one ticked; the browser cannot say that about a group, the server does (Front\Forms)
            $aria = $multiple && $field['required'] ? ' aria-required="true"' : '';
            $advance = !$multiple && !empty($field['advance']) ? ' data-advance' : '';

            return '<div class="tl-field' . ($multiple ? ' tl-field-checkboxes' : '') . '"><fieldset' . $class . $aria . $advance . '><legend>' . $labelText . $star . '</legend>' . $options . '</fieldset>' . $message . '</div>';
        }
        if ($field['type'] === 'number' && ($field['display'] ?? '') === 'slider') {
            $min = self::price($field['min'] ?? '');
            $max = self::price($field['max'] ?? '') ?: 100.0;
            $max = $max > $min ? $max : $min + 100;
            $step = self::price($field['step'] ?? '');
            $step = $step > 0 ? $step : 1.0;

            return '<p class="tl-field tl-range"><label for="' . $id . '">' . $labelText . $star . '</label><span class="tl-range-row"><input id="' . $id . '" name="' . $displayName . '" type="range" min="' . FormAttributes::number($min) . '" max="' . FormAttributes::number($max)
                . '" step="' . FormAttributes::number($step) . '" value="' . FormAttributes::number($min) . '"'
                . ($amounts && self::price($field['unit_price'] ?? '') != 0.0 ? ' data-price-per="' . self::price($field['unit_price']) . '"' : '') . $required . $marking
                . '><output for="' . $id . '">' . FormAttributes::number($min) . '</output></span>' . $message . '</p>';
        }
        $label = '<label for="' . $id . '">' . $labelText . $star . '</label>';
        $input = match ($field['type']) {
            'textarea' => '<textarea id="' . $id . '" name="' . $displayName . '" maxlength="5000"' . $required . $marking . '>' . e((string) ($given[0] ?? '')) . '</textarea>',
            'select' => '<select id="' . $id . '" name="' . $displayName . '"' . $required . $marking . '><option value="">' . e(t('— choose —')) . '</option>'
                . implode('', array_map(fn (string|int $m, float $price): string => '<option' . ($amounts ? FormAttributes::priceData($price) : '') . (in_array((string) $m, $given, true) ? ' selected' : '') . '>' . e((string) $m) . '</option>', array_keys($prices = self::optionPrices($field)), $prices)) . '</select>',
            'date' => '<input id="' . $id . '" name="' . $displayName . '" type="date"' . $valueAttribute . $required . $marking . '>',
            'number' => '<input id="' . $id . '" name="' . $displayName . '" type="number" step="any" inputmode="decimal"' . $valueAttribute
                . ($amounts && self::price($field['unit_price'] ?? '') != 0.0 ? ' data-price-per="' . self::price($field['unit_price']) . '"' : '') . $required . $marking . '>',
            'file' => '<input id="' . $id . '" name="' . $displayName . '" type="file" accept=".' . implode(',.', self::attachmentExtensions($field)) . '"' . $required . $marking
                // the browser checks the size before sending (image/forms.js): the text is the server's, with the limit of this server
                . ' data-max="' . \Talea\Core\FormUploads::limits()[0] . '" data-too-large="' . e(\Talea\Core\FormUploads::fieldMessage('file_large')) . '">'
                . '<small class="tl-field-help">' . e(($field['accept'] ?? 'any') === 'cv' ? t('Up to %d MB: PDF, Word, OpenDocument or an image.', (int) (self::MAX_ATTACHMENT / 1048576))
                    : t('Up to %d MB: PDF, image, document or ZIP.', (int) (self::MAX_ATTACHMENT / 1048576))) . '</small>',
            // phone: the same rule as on the server (Front\Forms), the browser checks it right away; the pattern is valid with the v flag too
            'tel' => '<input id="' . $id . '" name="' . $displayName . '" type="tel" autocomplete="tel" maxlength="30" pattern="' . self::PHONE_PATTERN . '" title="' . e(t('Phone number, for example +44 20 7946 0958.')) . '"' . $valueAttribute . $required . $marking . '>',
            default => '<input id="' . $id . '" name="' . $displayName . '" type="' . ($field['type'] === 'email' ? 'email" autocomplete="email' : 'text' . FormAttributes::autocomplete($field['label'])) . '" maxlength="300"' . $valueAttribute . $required . $marking . '>',
        };

        return '<p class="tl-field">' . $label . $input . $message . '</p>';
    }

    /** @return list<string> options of a select or radio buttons */
    public static function options(array $field): array
    {
        return array_keys(self::optionPrices($field));
    }

    /**
     * The options of a choice field with their prices for the estimate (2.12): label => price (0 without one).
     *
     * @return array<string, float>
     */
    public static function optionPrices(array $field): array
    {
        $text = match ($field['type'] ?? '') {
            'radio' => (string) ($field['choices'] ?? ''),
            'checkboxes' => (string) ($field['checkbox_options'] ?? ''),
            default => (string) ($field['options'] ?? ''),
        };
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $line = Whitespace::trim($line);
            $price = preg_match(self::PRICED_OPTION, $line, $m) === 1 ? self::price($m[2]) : null;
            $label = $price !== null ? Whitespace::trim($m[1]) : $line;
            if ($label !== '') {
                $out[$label] = $price ?? 0.0;
            }
        }

        return $out;
    }

    /**
     * The price estimate field (2.12): the label and the amount, which the script recalculates as the visitor answers;
     * without the script it shows the base price and the server computes the real estimate when the form is sent.
     *
     * @param list<array<string, mixed>> $fields
     */
    private static function estimateField(array $field, array $fields, bool $afterContact = false): string
    {
        if ($afterContact) {
            // the result comes with the answer to the contact details: nothing of the calculation is in the page
            return '<p class="tl-field tl-estimate-later">' . e(t('You will see your estimate after sending.')) . '</p>';
        }
        $base = self::price($field['base_price'] ?? '');
        $currency = mb_substr(trim((string) (($field['unit_suffix'] ?? '') !== '' ? $field['unit_suffix'] : ($field['currency'] ?? ''))), 0, 10);
        $prefix = mb_substr(trim((string) ($field['unit_prefix'] ?? '')), 0, 10);

        return '<p class="tl-field tl-estimate" data-estimate data-base="' . $base . '" data-currency="' . e($currency) . '"><span>' . e((string) $field['label']) . '</span> <output aria-live="polite">'
            . e(self::money($base, $currency, $prefix)) . '</output><small class="tl-field-help">' . e(t('An estimate from your answers – the final price follows in our reply.')) . '</small></p>';
    }

    /** A price written by the administrator ("1 200", "12,50") as a number; 0 when empty or not a number. */
    public static function price(mixed $value): float
    {
        $v = str_replace([' ', "\u{a0}", ','], ['', '', '.'], is_scalar($value) ? (string) $value : '');

        return is_numeric($v) ? (float) $v : 0.0;
    }

    /** An amount for visitors: whole numbers with the thousands separator of the language, an optional unit before and after it. */
    public static function money(float $amount, string $suffix, string $prefix = ''): string
    {
        $number = format_count($amount, abs($amount - round($amount)) < 0.005 ? 0 : 2);

        return trim($prefix . $number . ($suffix !== '' ? "\u{a0}" . $suffix : ''));
    }
}
