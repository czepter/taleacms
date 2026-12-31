<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\ErrorReport;
use Talea\Core\Events;
use Talea\Core\Language;
use Talea\Core\Mail;
use Talea\Core\Registrations;
use Talea\Core\Response;
use Talea\Builder\SiteParts;
use Talea\Builder\Components;
use Talea\Builder\Elements\Form;
use Talea\Builder\Build;
use Talea\Builder\FormLogic;

/**
 * Submission of a builder form (POST /form). Fields and recipient are taken from the PUBLISHED build by source and
 * element id – the visitor cannot add a field or change the recipient. Result: an enquiry in tl_enquiries, an e-mail
 * notification and a return to the page with a result code (?form=<id>&result=ok|field|limit|too_fast|verification).
 */
final class Forms
{
    /** How many messages one IP address can send in 10 minutes. */
    private const int LIMIT = 5;

    /**
     * The same submission within this time is a repeat (a double click, a POST sent again): it gets the first answer and nothing
     * else happens. A second one waits this long for the first to be stored. Typed text shorter than this alone does not say
     * who sent it.
     */
    private const int REPEAT_MINUTES = 10;
    private const int REPEAT_WAIT = 10;
    private const int REPEAT_TEXT = 30;

    /** The result code on the page for the state a course registration got. */
    private const array RESULTS = ['confirmed' => 'registered', 'waiting' => 'request', 'waitlisted' => 'waitlisted'];

    /** Refusals of the bot protection after which image/captcha.js puts the entries back – a chosen file it cannot, so the page says so (&file=1). */
    private const array REFUSED = ['captcha', 'verification', 'too_fast', 'limit', 'expired'];

    /**
     * Where a lead came from (2.3): the first page of the visit, its campaign and the site that sent the visitor. The cookie
     * bar fills these fields only when the visitor allowed marketing (views/front/cookies.php); otherwise they stay empty.
     */
    public const string ATTRIBUTION_FIELDS = '<input type="hidden" name="tl_landing" value=""><input type="hidden" name="tl_campaign" value=""><input type="hidden" name="tl_referrer" value="">';

    /**
     * The attribution a form sent, checked: [first page (a path on the site), campaign (utm_* query), referring site (host)].
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function attribution(\Talea\Core\Request $r): array
    {
        $landing = $r->post('tl_landing');
        $landing = preg_match('#^/[^\s\\\\<>"]{0,254}$#', $landing) && !str_starts_with($landing, '//') ? $landing : '';
        $campaign = self::campaign('https://site.invalid/?' . $r->post('tl_campaign'), 'https://site.invalid');
        $referrer = strtolower($r->post('tl_referrer'));

        return [$landing, $campaign, preg_match('/^[a-z0-9.-]{3,100}$/', $referrer) ? $referrer : ''];
    }

    /** This request kept the memory of its submission; it goes again when something after it fails. */
    private bool $remembered = false;

    public function __construct(private readonly App $app)
    {
    }

    /** @param array<string, mixed> $element whether the refused send carried a file in one of the form's file fields */
    private static function fileSent(array $element): bool
    {
        foreach ($element['content']['fields'] as $i => $f) {
            if ($f['type'] === 'file' && (int) ($_FILES[Form::fieldName($f, $i)]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                return true;
            }
        }

        return false;
    }

    /**
     * A request over post_max_size: PHP dropped the whole body, so there is no form, no source and no `back` to read. The form named itself
     * in its address (Core\FormUploads); the visitor goes back to the page they came from (the Referer, only from this site) with the result
     * code and nothing is stored or sent. A request that names no form goes to the page without a code.
     */
    private function bodyTooLarge(): Response
    {
        $r = $this->app->request;
        $referer = $r->referer();
        $path = str_starts_with($referer, $r->origin() . '/') ? (string) parse_url($referer, PHP_URL_PATH) : '';
        $back = preg_match('#^/[^\s\\\\]*$#', $path) && !str_starts_with($path, '//') ? $path : $this->app->url('');
        $id = $r->get('form');
        if (preg_match('/^[a-z0-9]{3,16}$/', $id) !== 1) {
            return Response::redirect($back, 303);
        }

        return Response::redirect($back . '?form=' . $id . '&result=too_large#form-' . $id, 303);
    }

    public function process(): Response
    {
        $r = $this->app->request;
        if (!$r->isPost()) {
            return new Response('', 405, ['Allow' => 'POST']);
        }
        if (\Talea\Core\Files::bodyTooLarge($r)) {
            return $this->bodyTooLarge();
        }
        $posted = $r->post('source'); // as the page printed it (public ids): the antispam signature covers this form
        $source = self::internalSource($this->app->db(), $posted);
        $back = $r->post('back');
        $back = preg_match('#^/[^\s\\\\]*$#', $back) && !str_starts_with($back, '//') ? $back : $this->app->url('');
        $element = $this->element($source, $r->post('element'));
        if ($element === null) {
            return Response::redirect($back, 303);
        }
        $redirectUri = fn (string $result, int $field = -1): Response => Response::redirect($back . '?form=' . rawurlencode($element['id']) . '&result=' . $result . ($field >= 0 ? '&field=' . $field : '')
            . (in_array($result, self::REFUSED, true) && self::fileSent($element) ? '&file=1' : '') . '#' . Form::anchor($element), 303);
        $antispam = new Antispam($this->app->db(), $this->app->settings());
        $fingerprint = $this->fingerprint($antispam, $element, $source, $back);
        if ($fingerprint === '') {
            return $this->accept($antispam, $element, $source, $posted, $back, $redirectUri, '');
        }
        // the second click waits until the first is stored; a lock it cannot get does not stop it – rather twice than lost
        $db = $this->app->db();
        $lock = $db->prefix . 'form-' . $fingerprint;
        $locked = $db->lock($lock, self::REPEAT_WAIT);
        try {
            // before every check: the first one used up the personal link, took the last seat or filled the limit
            $first = $antispam->recall($fingerprint, 'form_sent', self::REPEAT_MINUTES);
            if ($first !== null) {
                return $this->answer($element, $back, $redirectUri, $first, FormLogic::evaluate($element['content'], $this->answers($element['content']['fields'])));
            }

            return $this->accept($antispam, $element, $source, $posted, $back, $redirectUri, $fingerprint);
        } catch (\Throwable $e) {
            if ($this->remembered) {
                $antispam->forget($fingerprint, 'form_sent'); // the visitor saw an error: sending it again is processed again
            }
            throw $e;
        } finally {
            if ($locked) {
                $db->unlock($lock);
            }
        }
    }

    /**
     * What this submission is, to recognise a repeat of it: a keyed hash of the form, the place, the visitor and every answer
     * (not the signed time of the page, so the same content from a reloaded page is still a repeat). '' = not recognisable:
     * choices, numbers and short texts alone may be the same from two people behind one address – rather an enquiry twice
     * than one lost.
     *
     * @param array<string, mixed> $element
     */
    private function fingerprint(Antispam $antispam, array $element, string $source, string $back): string
    {
        $r = $this->app->request;
        $link = ($element['content']['access'] ?? 'open') === 'link' ? $r->post('link') : '';
        $recognisable = $link !== '';
        $typed = 0;
        $answers = [];
        foreach ($element['content']['fields'] as $i => $f) {
            if ($f['type'] === 'step' || $f['type'] === 'estimate') {
                continue;
            }
            $name = Form::fieldName($f, $i);
            if ($f['type'] === 'file') {
                $file = $_FILES[$name] ?? [];
                $tmp = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
                $uploaded = $tmp !== '' && is_uploaded_file($tmp);
                $answers[] = [$file['name'] ?? '', $file['error'] ?? UPLOAD_ERR_NO_FILE, $uploaded ? hash_file('sha256', $tmp) : ''];
                $recognisable = $recognisable || $uploaded;
                continue;
            }
            $answers[] = in_array($f['type'], ['checkboxes', 'timerange'], true) ? $r->postList($name) : $r->post($name);
            $recognisable = $recognisable || (in_array($f['type'], ['email', 'tel'], true) && $r->post($name) !== '');
            $typed += in_array($f['type'], ['text', 'textarea'], true) ? mb_strlen($r->post($name)) : 0;
        }
        if (!$recognisable && $typed < self::REPEAT_TEXT) {
            return '';
        }

        return hash_hmac('sha256', serialize([$source, $element['id'], $back, Language::siteColumn(), Antispam::limitKey($r, $this->app->settings()), $link,
            $r->post('save_draft'), $r->post('seats'), $answers]), $antispam->key());
    }

    /**
     * The answers as sent, by field position, for the rules and the estimate (FormLogic).
     *
     * @param list<array<string, mixed>> $fields
     * @return array<int, string|list<string>>
     */
    private function answers(array $fields): array
    {
        $r = $this->app->request;
        $answers = [];
        foreach ($fields as $i => $f) {
            $answers[$i] = match ($f['type']) {
                'checkboxes' => array_values(array_intersect(Form::options($f), $r->postList(Form::fieldName($f, $i)))),
                // a time range arrives as two times; both empty = no answer, anything else is checked in accept()
                'timerange' => ($times = array_map('trim', $r->postList(Form::fieldName($f, $i)))) === [] || implode('', $times) === '' ? '' : implode('-', $times),
                default => trim($r->post(Form::fieldName($f, $i))),
            };
        }

        return $answers;
    }

    /**
     * Where a stored submission sends the visitor, the first time and when it comes again. $enquiry 0 = a collection item.
     *
     * @param array<string, mixed> $element
     * @param array<string, mixed> $calculation FormLogic::evaluate
     */
    private function answer(array $element, string $back, \Closure $redirectUri, int $enquiry = 0, array $calculation = []): Response
    {
        if ($enquiry > 0) {
            $stored = $this->app->db()->one('SELECT public_id, seat_state FROM {enquiries} WHERE enquiry_id = ? AND deleted_at IS NULL', [$enquiry]);
            if (!empty($stored['seat_state'])) {
                return $redirectUri(self::RESULTS[$stored['seat_state']] ?? 'ok'); // a repeated course registration
            }
            if (!empty($calculation['after_contact'])) {
                // the result shows at the form by a signed link; the thank-you page does not apply
                return $stored === null ? $redirectUri('ok')
                    : Response::redirect(FormResult::url($this->app, $back, $element, (string) $stored['public_id'], $calculation['variant']), 303);
            }
        }
        $thankYouUrl = self::thankYouPage($this->app->request, (string) ($element['content']['thank_you_page'] ?? ''), (string) $element['content']['name']);

        return $thankYouUrl !== null ? Response::redirect($thankYouUrl, 303) : $redirectUri('ok');
    }

    /**
     * Checks a submission, stores it and sends what follows from it.
     *
     * @param array<string, mixed> $element
     */
    private function accept(Antispam $antispam, array $element, string $source, string $posted, string $back, \Closure $redirectUri, string $fingerprint): Response
    {
        $r = $this->app->request;
        $link = null; // a form for personal links is sent only with the token of a link made for this very form (Core\FormLinks)
        if (($element['content']['access'] ?? 'open') === 'link') {
            $formId = (int) ($element['form_id'] ?? 0); // a form that is no record (written inside a page) has no links: it refuses everyone
            if ($formId <= 0 || ($link = \Talea\Core\FormLinks::find($this->app->db(), $r->post('link'), $formId)) === null) {
                return $redirectUri('verification');
            }
            if ($r->post('save_draft') === '1' && !empty($element['content']['link_save'])) {
                // a draft of the person with the link: kept as a new version of their history, nothing is checked or sent, the link stays open;
                // the consent is not part of it (FormLinks::PREFILLABLE) – it counts only with the final send
                $answers = [];
                foreach ($element['content']['fields'] as $i => $f) {
                    if ((string) ($f['key'] ?? '') !== '' && in_array($f['type'], \Talea\Core\FormLinks::PREFILLABLE, true)) {
                        $answers[(string) $f['key']] = match ($f['type']) {
                            'checkboxes' => $r->postList(Form::fieldName($f, $i)),
                            'timerange' => implode('', $times = array_map('trim', $r->postList(Form::fieldName($f, $i)))) === '' ? '' : implode('-', $times),
                            default => mb_substr($r->post(Form::fieldName($f, $i)), 0, 5000),
                        };
                    }
                }
                \Talea\Core\FormLinks::saveDraft($this->app->db(), $link, $element['content']['fields'], $answers);

                return $redirectUri('saved');
            }
        }
        $reason = $antispam->reason($r, 'form|' . $posted . '|' . $element['id']);
        if ($reason === 'robot') {
            return $redirectUri('ok'); // the robot does not learn that it failed
        }
        if ($reason !== null) {
            // a too-fast submission (autofill) and a form open too long have their own message: waiting a moment or sending again is enough, no need to reload the page
            return $redirectUri($reason === 'too_fast' ? 'too_fast' : ($reason === 'expired' ? 'expired' : 'verification'));
        }
        if ($antispam->count(Antispam::limitKey($r, $this->app->settings()), 'form', 0, 10) >= self::LIMIT) {
            return $redirectUri('limit');
        }
        // an event's registration (2.11): the server checks again that it is still open – the page may be older than the last place.
        // A course (not repeating) is also placed by seats under a lock below; here only what is certain without it is refused.
        $course = null; // [collection, item, rules]
        if (preg_match('/^collection:(\d+)$/', $source, $m) && ($found = \Talea\Core\Calendar::itemForSubmission($this->app->db(), (int) $m[1], $back)) !== null) {
            if (($rules = Registrations::rules($this->app->db(), $found[0], $found[1])) !== null) {
                $course = [$found[0], $found[1], $rules];
                $early = Registrations::decide($rules, Registrations::taken($this->app->db(), (int) $found[1]['item_id']), 1, date('Y-m-d H:i'));
                if ($early === 'closed' || $early === 'full') {
                    return $redirectUri($early);
                }
            } elseif (($state = \Talea\Core\Calendar::values($this->app->db(), $found[0], $found[1], fn (string $p): string => $p, date('Y-m-d H:i'))['_registration'][0]) !== 'open') {
                return $redirectUri($state === 'full' ? 'full' : 'closed');
            }
        }
        if (empty($element['content']['no_captcha']) && !\Talea\Core\Captcha::accepted($this->app->settings(), \Talea\Core\Captcha::verify($this->app->settings(), $r))) {
            return $redirectUri('captcha');
        }

        $data = [];
        $email = '';
        $attachments = [];
        $uploads = []; // label => [temporary file, name]: what a form that adds to a collection stores as images and files
        // multi-step forms and calculators (2.12): a field whose condition is not met is neither checked nor sent, and the
        // estimate is computed here from the answers – never taken from the browser
        $fields = $element['content']['fields'];
        $answers = $this->answers($fields);
        $calculation = FormLogic::evaluate($element['content'], $answers);
        $visible = $calculation['visible'];
        $types = []; // the type of every $data entry, for the mapping to a CRM or a sheet (2.13, Core\EnquiryDelivery)
        // the first estimate field is the form's result (FormLogic::evaluate, Front\FormResult); another one would store it twice
        $firstEstimate = array_search('estimate', array_column($fields, 'type'), true);
        $newsWording = ''; // the news box, when it was ticked
        $collectionEmailLabels = [];
        $collectionRawLabels = [];
        if (($element['content']['destination'] ?? 'enquiry') === 'collection'
            && ($targetCollection = \Talea\Core\CollectionSubmission::collection($this->app->db(), $element['content'])) !== null) {
            $collectionByKey = array_column((array) $targetCollection['fields'], null, 'key');
            foreach ((array) ($element['content']['mapping'] ?? []) as $row) {
                $colField = $collectionByKey[(string) ($row['target'] ?? '')] ?? null;
                if (!is_array($colField)) {
                    continue;
                }
                $isEmailTarget = \Talea\Builder\Collections::isEmailField($targetCollection, $colField);
                $isLinkTarget = ($colField['type'] ?? '') === 'link';
                if (!$isEmailTarget && !$isLinkTarget) {
                    continue;
                }
                $template = (string) ($row['template'] ?? '');
                if ($isEmailTarget && preg_match('/^\s*\{([^{}]{1,200})\}\s*$/u', $template, $m) === 1) {
                    $collectionEmailLabels[mb_strtolower(trim($m[1]))] = true;
                } elseif (preg_match_all('/\{([^{}]{1,200})\}/u', $template, $all) > 0) {
                    foreach ($all[1] as $label) {
                        $collectionRawLabels[mb_strtolower(trim($label))] = true;
                    }
                }
            }
        }
        foreach ($element['content']['fields'] as $i => $field) {
            // the estimate is stored even when a rule hides it: the result link needs it (Front\FormResult)
            if ($field['type'] === 'step' || ($field['type'] === 'estimate' && $i !== $firstEstimate) || (!($visible[$i] ?? true) && !($field['type'] === 'estimate' && $calculation['after_contact']))) {
                continue;
            }
            $types[] = $field['type'];
            $name = Form::fieldName($field, $i);
            if ($field['type'] === 'estimate') {
                $variant = FormResult::variant($element['content'], $calculation['variant']);
                $data[] = [$field['label'], $variant === null ? $calculation['shown'] : $variant['heading'] . ($variant['show_amount'] ? "\n" . $calculation['shown'] : ''), 'name' => $name];
                if ($calculation['lines'] !== []) {
                    $data[] = [t('Breakdown'), implode("\n", FormResult::lines($element['content'], $calculation['lines']))];
                    $types[] = 'info';
                }
                continue;
            }
            if ($field['type'] === 'timerange') {
                $range = (string) $answers[$i];
                if (($range !== '' && FormLogic::value($field, $range) === null) || ($field['required'] && $range === '')) {
                    return $redirectUri('field', $i);
                }
                $data[] = [$field['label'], str_replace('-', ' – ', $range), 'name' => $name];
                continue;
            }
            if ($field['type'] === 'file') {
                $file = $_FILES[$name] ?? null;
                $error = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
                if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                    return $redirectUri('file_large', $i); // over upload_max_filesize: PHP kept the rest of the form, the visitor only has to choose a smaller file
                }
                $uploaded = is_array($file) && $error === UPLOAD_ERR_OK && is_uploaded_file((string) $file['tmp_name']);
                $extension = $uploaded ? strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) : '';
                // the content counts, not the name: a CV must be what its extension says, and no attachment may be HTML, a script or a program
                $mime = $uploaded ? \Talea\Core\Files::mime((string) $file['tmp_name']) : '';
                if ($uploaded && (int) $file['size'] > \Talea\Core\FormUploads::limits()[0]) {
                    return $redirectUri('file_large', $i);
                }
                if ($uploaded && (!Form::attachmentAllowed($field, $extension, $mime) || \Talea\Core\Files::forbiddenContent((string) $file['tmp_name']))) {
                    return $redirectUri('file_type', $i);
                }
                if (!$uploaded && $field['required']) {
                    return $redirectUri('file_required', $i);
                }
                $data[] = [$field['label'], $uploaded ? mb_substr(basename((string) $file['name']), 0, 120) . ' (' . \Talea\Core\Files::size((int) $file['size']) . ')' : '', 'name' => $name];
                if ($uploaded) {
                    $attachments[count($data) - 1] = [(string) $file['tmp_name'], $extension];
                    $uploads[(string) $field['label']] = [(string) $file['tmp_name'], (string) $file['name']];
                }
                continue;
            }
            if ($field['type'] === 'basket') {
                // the enquiry basket (2.11): every line is rebuilt from the products in the database, nothing the visitor typed
                $lines = \Talea\Builder\Products::basketLines($this->app->db(), mb_substr($r->post($name), 0, 20000), $this->app);
                if ($lines === null || ($field['required'] && $lines === [])) {
                    return $redirectUri('field', $i);
                }
                $data[] = [$field['label'], implode("\n", $lines), 'name' => $name];
                continue;
            }
            if ($field['type'] === 'hidden') {
                // the form's own value, never the visitor's (2.3) – except when that value is a placeholder ({{nazev}} in a job's
                // item template, 2.11): the item page filled it and sent it back as a hidden input, so it is taken from the request,
                // but only as short plain text (tags and control characters removed) and only in that case
                $own = mb_substr(trim((string) ($field['value'] ?? '')), 0, 300);
                $data[] = [$field['label'], preg_match(\Talea\Builder\Collections::PLACEHOLDER_PATTERN, $own) === 1
                    ? mb_substr(trim(strip_tags((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $r->post($name)))), 0, 300) : $own, 'name' => $name];
                continue;
            }
            if ($field['type'] === 'checkboxes') {
                $ticked = array_values(array_intersect(Form::options($field), $r->postList($name)));
                if ($field['required'] && $ticked === []) {
                    return $redirectUri('field', $i);
                }
                $data[] = [$field['label'], implode(', ', $ticked), 'name' => $name];
                continue;
            }
            $labelKey = mb_strtolower(trim((string) ($field['label'] ?? '')));
            if ($field['type'] === 'email' || (in_array($field['type'], ['text', 'textarea'], true) && isset($collectionEmailLabels[$labelKey]))) {
                $rawEmail = $r->postRaw($name);
                $value = $rawEmail === '' ? '' : (Mail::isValidAddress($rawEmail) && mb_strlen($rawEmail) <= 190 ? $rawEmail : null);
            } elseif (in_array($field['type'], ['text', 'textarea'], true) && isset($collectionRawLabels[$labelKey])) {
                $value = mb_substr($r->postRaw($name), 0, $field['type'] === 'textarea' ? 5000 : 300);
            } else {
                $value = trim(str_replace("\r\n", "\n", $r->post($name)));
                $value = match ($field['type']) {
                    'textarea' => mb_substr($value, 0, 5000),
                    'tel' => $value === '' || preg_match('/^[+()\d\s\/.-]{6,30}$/', $value) ? $value : null,
                    'select', 'radio' => $value === '' || in_array($value, Form::options($field), true) ? $value : null,
                    'date' => $value === '' || (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) ? $value : null,
                    'number' => $value === '' || preg_match('/^-?\d{1,12}([.,]\d{1,6})?$/', $value) ? $value : null,
                    'checkbox', 'news' => $value === '1' ? t('yes') : '',
                    default => mb_substr(str_replace("\n", ' ', $value), 0, 300),
                };
            }
            if ($value === null || ($field['required'] && $value === '' && $field['type'] !== 'news')) {
                return $redirectUri('field', $i);
            }
            if ($field['type'] === 'email' && $email === '') {
                $email = $value;
            }
            if ($field['type'] === 'news' && $value !== '' && $newsWording === '') {
                $newsWording = (string) $field['label']; // the box was ticked: the wording the person saw is the proof
            }
            $data[] = [$field['label'], $value, 'name' => $name];
        }
        $antispam->write(Antispam::limitKey($r, $this->app->settings()), 'form', 0);
        // the link is taken now, so two submissions with the same link cannot both go through; a failed one gives it back
        if ($link !== null && !\Talea\Core\FormLinks::claim($this->app->db(), $link)) {
            return $redirectUri('verification');
        }
        $ticked = []; // the consent the person gave: the checkboxes they ticked, as worded
        foreach ($data as $n => $d) {
            if (($types[$n] ?? '') === 'checkbox' && $d[1] !== '') {
                $ticked[] = (string) $d[0];
            }
        }
        $consent = implode("\n", $ticked);
        if (($element['content']['destination'] ?? 'enquiry') === 'collection') {
            return $this->addToCollection($antispam, $element, $data, $uploads, $back, $redirectUri, $fingerprint, $link, $consent);
        }
        // a gated download (2.11, Core\Documents): the enquiry records which file the visitor got
        $gatedFile = $email !== '' ? \Talea\Core\Documents::gatedFile($element['content']) : '';
        if ($gatedFile !== '') {
            $data[] = [t('File sent by e-mail'), \Talea\Core\Documents::fileName($gatedFile)];
            $types[] = 'info';
        }
        // attachments outside public folders (storage/ is not reachable from the web); only a signed-in user can download
        // them in Enquiries
        $notStored = 0;
        foreach ($attachments as $index => [$tmp, $extension]) {
            $path = date('Y/m') . '/' . bin2hex(random_bytes(12)) . '.' . $extension;
            if (self::storeFile($tmp, TALEA_ROOT . '/storage/attachments/' . $path)) {
                $data[$index][2] = $path;
            } else {
                // the enquiry is kept and says so: in its detail, the notification and everything that gets its fields
                $data[$index][1] = t('%s – the file could not be stored', $data[$index][1]);
                $notStored++;
            }
        }
        if ($notStored > 0) {
            $this->attachmentsNotStored((string) $element['id'], $notStored);
        }

        $db = $this->app->db();
        [$landing, $visitCampaign, $referrer] = self::attribution($r);
        // the campaign of the page with the form, otherwise the campaign the visit started with (with consent, 2.3)
        $campaign = self::campaign($r->referer(), $r->origin()) ?: $visitCampaign;
        // what the form was about (2.12): the item, page or pop-up it was on – looked up here, never taken from the request
        $about = EnquiryTopic::find($db, $source, $back);
        $row = [
            'created_at' => date('Y-m-d H:i:s'), 'form' => mb_substr((string) $element['content']['name'], 0, 120), 'source' => $source, 'element' => $element['id'],
            'page' => mb_substr($back, 0, 255), 'topic' => $about, 'landing_page' => $landing, 'referrer' => $referrer, 'campaign' => $campaign, 'email' => $email, 'data' => (string) json_encode($data, JSON_UNESCAPED_UNICODE), 'status' => 0,
            'form_id' => isset($element['form_id']) ? (int) $element['form_id'] : null,
        ];
        $seatState = null;
        if ($course === null) {
            $idp = $db->insert('enquiries', $row);
        } else {
            // a course: the seats of the registration (a posted count, never above what one registration may bring or what the course holds),
            // decided and written under the lock of the course, so two registrations cannot both take the last seat
            [$collection, $item, $rules] = $course;
            $seats = max(1, min($rules['max_seats'], $rules['capacity'] > 0 ? $rules['capacity'] : PHP_INT_MAX, (int) $r->post('seats')));
            $lock = Registrations::lockFor($db, (int) $item['item_id']);
            if (!$db->lock($lock, 5)) {
                self::removeAttachments($data);

                return $redirectUri('busy');
            }
            $answer = null;
            $late = null;
            try {
                $verdict = Registrations::verdict($db, $rules, (int) $item['item_id'], $email, $seats, date('Y-m-d H:i'));
                if ($verdict === 'already') {
                    // nothing is stored and the page answers as it would a new registration (it must not tell who is registered); the address is told by mail
                    $verdict = Registrations::decide($rules, Registrations::taken($db, (int) $item['item_id']), $seats, date('Y-m-d H:i'));
                    if (in_array($verdict, ['confirmed', 'waiting', 'waitlisted'], true)) {
                        $values = Registrations::mailValues($collection, $item, Registrations::nameOf($element, (string) json_encode($data, JSON_UNESCAPED_UNICODE)), $seats);
                        $late = fn () => Language::runWith(Language::siteColumn() !== '' ? Language::siteColumn() : Language::defaults($this->app->settings()), fn () => \Talea\Core\Messages::send($this->app, 'course_already', Language::siteColumn(), $email, $values)); // after the lock
                        $answer = self::RESULTS[$verdict];
                    }
                }
                if ($answer === null && !in_array($verdict, ['confirmed', 'waiting', 'waitlisted'], true)) {
                    $answer = $verdict; // full | closed: nothing is stored
                }
                if ($answer === null) {
                    $idp = $db->insert('enquiries', $row + ['item_id' => (int) $item['item_id'], 'seats' => $seats, 'language' => Language::siteColumn()]);
                    $seatState = Registrations::place($this->app, $collection, $item, $idp, $seats, $email);
                }
            } finally {
                $db->unlock($lock);
            }
            if ($late !== null) {
                Registrations::send([$late]);
            }
            if ($answer !== null) {
                self::removeAttachments($data); // nothing is stored, so no file either

                return $redirectUri($answer);
            }
        }
        // remembered before the spam check, the mail and the rest, which may take longer than a second click waits; a course
        // registration with an address has its own answer for the same person (Registrations::verdict)
        if ($course === null || $email === '') {
            $this->remember($antispam, $fingerprint, $idp);
        }
        if ($link !== null) {
            \Talea\Core\FormLinks::finish($db, $link, 0, $consent);
        }
        Events::record($db, 'enquiry.received', 'info', t('Form “%s” sent from %s', mb_substr((string) $element['content']['name'], 0, 80), mb_substr($back, 0, 120)),
            ['enquiry' => $idp, 'form' => (string) $element['id'], 'source' => $source]); // the form and the page, never the sender
        \Talea\Core\Triage::afterSubmit($this->app, $idp); // what is certain is sorted at once (a job application, 2.12)
        $spam = \Talea\Core\Triage::spam($this->app, $idp);
        if (!$spam) {
            \Talea\Core\EnquiryStatus::endWaitingOfAddress($db, $email, $idp); // a new enquiry from the address is the customer's answer – spam in their name is not
        }
        if ($newsWording !== '' && $email !== '' && !$spam) {
            // a tick on the news box only sends the confirmation e-mail (double opt-in); the wording, the page and the form are the proof
            (new Subscription($this->app))->fromForm($email, $newsWording, $back, (string) $element['content']['name'], $source);
        }
        // spam the assistant recognised is kept under the Spam filter and sends nothing; the sender sees the usual thank-you
        if (!$spam) {
            $this->notify($idp, $element, $data, $email, $campaign, $about, $types, $seatState === 'waiting' ? t('Request:') . ' ' : '');
            \Talea\Core\Webhook::enquiryReceived($this->app, $idp, (string) $element['content']['name'], $data, $email, $back, $campaign, $landing, $referrer, (string) $element['id'], $about);
            // a sheet and the CRM (2.13): through the connector queue, never while the visitor waits
            \Talea\Core\EnquiryDelivery::enquiryReceived($this->app, $idp, $source, (string) $element['content']['name'], $about, $email, $back, \Talea\Core\EnquiryDelivery::fields($data, $types));
            if ($gatedFile !== '') {
                \Talea\Core\Documents::sendGated($this->app, $email, $gatedFile); // a signed link that works for a week
            }
            if ($course !== null) {
                // the registration mail replaces the form's own auto-reply (no double mail)
                Registrations::welcome($this->app, $course[0], $course[1], (string) $seatState, $email, Language::siteColumn(), Registrations::nameOf($element, (string) json_encode($data, JSON_UNESCAPED_UNICODE)), $seats);
            } elseif (!empty($element['content']['confirmation']) && $email !== '') {
                // confirmation to the sender: the thank-you text, the next steps (2.12) and the form name – or the owner's own text,
                // which repeats only answers that cannot carry someone else's words (Front\FormMail): the form cannot be abused to
                // send out other people's texts
                $siteSettings = $this->app->settings();
                $resultBlock = $calculation['after_contact'] ? FormResult::mailBlock($element['content'], $answers, $calculation) : '';
                $nextSteps = NextSteps::text($this->app, $element['content']);
                $extra = ['site name' => $siteSettings->get('site_name'), 'next steps' => $nextSteps, 'result' => $resultBlock];
                $own = trim((string) ($element['content']['confirmation_text'] ?? ''));
                $body = $own !== '' ? FormMail::fill($own, $data, $types, true, $extra)
                    : $element['content']['thank_you'] . ($resultBlock !== '' ? "\n\n" . $resultBlock : '') . ($nextSteps !== '' ? "\n\n" . $nextSteps : '');
                $subject = trim((string) ($element['content']['confirmation_subject'] ?? ''));
                $replyTo = trim((string) ($element['content']['confirmation_reply_to'] ?? ''));
                Mail::send($siteSettings, $email, $subject !== '' ? FormMail::subject(FormMail::fill($subject, $data, $types, true, $extra)) : t('Confirmation: %s', $siteSettings->get('site_name')),
                    $body . "\n\n—\n" . $siteSettings->get('site_name') . "\n" . rtrim($siteSettings->get('site_url') ?: $r->origin(), '/'), '',
                    array_filter(['From-Name' => trim((string) ($element['content']['confirmation_sender'] ?? '')), 'Reply-To' => count(Mail::addresses($replyTo)) === 1 ? $replyTo : '']));
            }
        }
        if ($course !== null) {
            return $redirectUri(self::RESULTS[$seatState] ?? 'ok'); // the page says which
        }

        return $this->answer($element, $back, $redirectUri, $idp, $calculation);
    }

    private function remember(Antispam $antispam, string $fingerprint, int $enquiry): void
    {
        if ($fingerprint !== '') {
            $antispam->remember($fingerprint, 'form_sent', $enquiry);
            $this->remembered = true;
        }
    }

    /** Takes back the files stored for an enquiry that was not stored after all. @param list<array<int|string, mixed>> $data */
    private static function removeAttachments(array $data): void
    {
        foreach (array_column($data, 2) as $path) {
            @unlink(TALEA_ROOT . '/storage/attachments/' . $path);
        }
    }

    /**
     * Moves an uploaded file to its place in storage/; false when the folder cannot be made or written to. Silenced on purpose: the
     * error handler turns a warning into an exception, and the whole enquiry would be lost with its file.
     */
    private static function storeFile(string $tmp, string $target): bool
    {
        $folder = dirname($target);

        return (is_dir($folder) || @mkdir($folder, 0775, true) || is_dir($folder)) && @move_uploaded_file($tmp, $target);
    }

    /** Typically wrong ownership of storage/ after a move to another server: an error event (and report) – how many, never a file name. */
    private function attachmentsNotStored(string $formId, int $files): void
    {
        error_log('Talea: ' . $files . ' file(s) of a form could not be written to storage/attachments – check that it is writable');
        ErrorReport::message($files . ' file(s) of a form could not be written to storage/attachments', 'error', ['fingerprint' => ['attachment-store']]);
        Events::record($this->app->db(), 'enquiry.attachment_failed', 'error',
            t('A file sent with a form could not be stored; the enquiry was saved without it. Check that the folder storage/attachments is writable.'),
            ['form' => $formId, 'files' => $files]);
    }

    /**
     * A form that adds to a collection (Core\CollectionSubmission): after the same checks as an enquiry, the answers become a hidden
     * draft item; nothing is stored as an enquiry. A person publishes it; the form's recipients are told it is waiting.
     *
     * @param list<array<int|string, mixed>> $data
     * @param array<string, array{0: string, 1: string}> $uploads
     */
    private function addToCollection(Antispam $antispam, array $element, array $data, array $uploads, string $back, \Closure $redirectUri, string $fingerprint, ?array $link = null, string $consent = ''): Response
    {
        $saved = \Talea\Core\CollectionSubmission::save($this->app, $element['content'], $data, $uploads, Language::siteColumn(), (int) ($element['form_id'] ?? 0),
            $link !== null ? \Talea\Core\FormLinks::fixed($link) : []);
        if (is_string($saved)) {
            if ($link !== null) {
                \Talea\Core\FormLinks::release($this->app->db(), $link);
                // what the person wrote is kept as their draft, so the link shows it again to correct, nothing typed is lost
                \Talea\Core\FormLinks::saveDraft($this->app->db(), $link, (array) $element['content']['fields'], self::answersByKey((array) $element['content']['fields'], $data));
            }

            // nothing is stored; the page asks to check the answers (the field that does not fit is marked)
            return str_starts_with($saved, 'field:') ? $redirectUri('field', (int) substr($saved, 6)) : $redirectUri('field');
        }
        $this->remember($antispam, $fingerprint, 0);
        if ($link !== null) {
            \Talea\Core\FormLinks::finish($this->app->db(), $link, $saved, $consent);
        }
        $siteSettings = $this->app->settings();
        [$to, $bcc] = self::recipients((string) $element['content']['recipient'], (string) ($element['content']['bcc'] ?? ''), $siteSettings->get('site_email'));
        if ($to !== []) {
            $db = $this->app->db();
            $collection = \Talea\Core\CollectionSubmission::collection($db, $element['content']);
            $url = rtrim($siteSettings->get('site_url') !== '' ? $siteSettings->get('site_url') : $this->app->request->origin(), '/')
                . $this->app->url('admin.php?module=collections&action=item&id=' . ($collection['public_id'] ?? '') . '&item=' . $db->publicId('collection_items', $saved));
            Mail::send($siteSettings, implode(', ', $to), t('%s: %s', $element['content']['name'], $siteSettings->get('site_name')),
                t("A new submission is waiting for your review. Nothing is published until you do.\n\n%s", $url), '', $bcc !== [] ? ['Bcc' => implode(', ', $bcc)] : []);
        }

        return $this->answer($element, $back, $redirectUri);
    }

    /**
     * The answers as [label, answer] pairs turned into form field key => answer, for a draft of a personal link (FormLinks::saveDraft
     * keeps only what a link can fill in).
     *
     * @param list<array<string, mixed>> $fields
     * @param list<array<int|string, mixed>> $data
     * @return array<string, string>
     */
    private static function answersByKey(array $fields, array $data): array
    {
        $answers = [];
        foreach ($data as $entry) {
            $field = \Talea\Core\FormLinks::field($fields, (string) $entry[0]);
            if ($field !== null && (string) ($field['key'] ?? '') !== '') {
                $answers[(string) $field['key']] ??= $field['type'] === 'timerange' ? str_replace(' – ', '-', (string) $entry[1]) : (string) $entry[1];
            }
        }

        return $answers;
    }

    /**
     * The thank-you page a form or booking element sends the visitor to, or null (empty or not allowed: the thank-you
     * message shows in place). A path on the site or an https:// address; ?sent=<name> reports the conversion to
     * analytics (image/web.js), just like the in-place thank-you.
     */
    public static function thankYouPage(\Talea\Core\Request $r, string $url, string $sent): ?string
    {
        // the browser reads „/\cizi.cz“ as //cizi.cz – a backslash in the thank-you page URL is rejected
        if ($url === '' || str_contains($url, '\\') || !(str_starts_with($url, '/') && !str_starts_with($url, '//') || preg_match('#^https://#', $url))) {
            return null;
        }
        // a URL on the site is the full path (including the language, /en/…), only the installation folder is added
        $url = str_starts_with($url, '/') ? $r->basePath() . $url : $url;

        return $url . (str_contains($url, '?') ? '&' : '?') . 'sent=' . rawurlencode($sent);
    }

    /**
     * The source a form carries (page:<uuid>, collection:<uuid>, popup:<uuid>, form:<uuid>, part:…) as the system stores it (with the
     * integer key). A page, collection, pop-up or form that is not a public id of an existing row gives '' – integer keys from outside
     * are never accepted.
     */
    public static function internalSource(\Talea\Core\Db $db, string $source): string
    {
        if (!preg_match('/^(page|collection|popup|form):(.*)$/s', $source, $m)) {
            return $source;
        }
        $id = $db->internalId(['page' => 'pages', 'collection' => 'collections', 'popup' => 'popups', 'form' => 'forms'][$m[1]], $m[2]);

        return $id > 0 ? $m[1] . ':' . $id : '';
    }

    /** Form from the published build of a page or site part. @return array<string, mixed>|null */
    private function element(string $source, string $id): ?array
    {
        return self::findElement($this->app->db(), $source, $id, Form::TYPE);
    }

    /**
     * An element of a given type from the PUBLISHED build the source names (a page, a site part, a collection template, a
     * pop-up, a form's own page), by its id – also inside a component. The forms and the booking (3.0, Front\Booking) take their
     * settings from here, never from the browser. Asked for a form, a placement (Elements\FormEmbed) counts too: it comes back as
     * the Form element of its published form (Builder\FormRecords::resolve), with the form's id in form_id.
     *
     * @return array<string, mixed>|null
     */
    public static function findElement(\Talea\Core\Db $db, string $source, string $id, string $type): ?array
    {
        $build = match (true) {
            (bool) preg_match('/^form:(\d+)$/', $source, $m) => \Talea\Builder\FormRecords::definitionBuild(Build::fromJson((string) $db->value('SELECT build FROM {forms} WHERE form_id = ?', [(int) $m[1]]))),
            (bool) preg_match('/^page:(\d+)$/', $source, $m) => Build::fromJson($db->value('SELECT build FROM {pages} WHERE page_id = ? AND visible = TRUE', [(int) $m[1]])),
            (bool) preg_match('/^part:([a-z]+):([a-z]{0,2})(?::([a-z0-9-]{1,40}))?$/', $source, $m) && isset(SiteParts::TYPES[$m[1]]) => SiteParts::build($db, $m[1], $m[2], false, $m[3] ?? ''),
            (bool) preg_match('/^collection:(\d+)$/', $source, $m) => Build::fromJson($db->value('SELECT build FROM {collections} WHERE collection_id = ? AND detail = TRUE', [(int) $m[1]])),
            (bool) preg_match('/^popup:(\d+)$/', $source, $m) => Build::fromJson($db->value('SELECT build FROM {popups} WHERE popup_id = ? AND active = TRUE', [(int) $m[1]])),
            default => null,
        };
        $form = $type === Form::TYPE;
        foreach ($id === '' ? [] : self::elements($db, $build, $form ? [Form::TYPE, \Talea\Builder\Elements\FormEmbed::TYPE] : $type) as $p) {
            if ($p['id'] === $id) {
                if ($p['type'] === \Talea\Builder\Elements\FormEmbed::TYPE) {
                    return \Talea\Builder\FormRecords::resolve($db, $p);
                }

                return $form && preg_match('/^form:(\d+)$/', $source, $m) ? $p + ['form_id' => (int) $m[1]] : $p;
            }
        }

        return null;
    }

    /**
     * Every element of a type in a build, also inside components (their published build, depth as when rendering), in
     * page order. The Forms overview in the admin lists the forms of the site with it.
     *
     * @param array<string, mixed>|null $build
     * @param string|list<string> $type one type or several
     * @param bool $components false = not inside components (each component's own build answers for them)
     * @return list<array<string, mixed>>
     */
    public static function elements(\Talea\Core\Db $db, ?array $build, string|array $type, bool $components = true): array
    {
        $found = [];
        $types = (array) $type;
        $walk = function (array $children, array $nesting = []) use (&$walk, &$found, $db, $types, $components): void {
            foreach ($children as $p) {
                if (!is_array($p)) {
                    continue;
                }
                if (in_array($p['type'] ?? '', $types, true) && ($p['id'] ?? '') !== '') {
                    $found[] = $p;
                }
                $walk($p['children'] ?? [], $nesting);
                $idm = $components && ($p['type'] ?? '') === \Talea\Builder\Elements\Component::TYPE ? (int) ($p['content']['component'] ?? 0) : 0;
                if ($idm > 0 && !in_array($idm, $nesting, true) && count($nesting) < Components::MAX_NESTING) {
                    $component = Components::byId($db, $idm);
                    $inner = $component === null ? null : Build::fromJson($component['build'] ?? $component['build_draft']);
                    $walk($inner['children'] ?? [], [...$nesting, $idm]);
                }
            }
        };
        $walk($build['children'] ?? []);

        return $found;
    }

    /** @param list<array{0:string, 1:string}> $data */
    public const array UTM = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content'];

    /**
     * Campaign from the URL of the page with the form (Referer header of the submission): only utm_* parameters, only
     * from the own site. No cookies and no storage in the browser – the campaign is recorded when the form is directly on
     * the page the ad leads to.
     */
    public static function campaign(string $referer, string $origin): string
    {
        $host = strtolower((string) parse_url($referer, PHP_URL_HOST));
        if ($host === '' || $host !== strtolower((string) parse_url($origin, PHP_URL_HOST))) {
            return '';
        }
        parse_str((string) parse_url($referer, PHP_URL_QUERY), $query);
        $utm = [];
        foreach (self::UTM as $key) {
            $value = is_string($query[$key] ?? null) ? trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $query[$key])) : '';
            if ($value !== '') {
                $utm[$key] = mb_substr($value, 0, 80);
            }
        }
        $campaign = http_build_query($utm);

        return strlen($campaign) <= 255 ? $campaign : '';
    }

    /** Human-readable campaign: „google / cpc / jarni-akce“ (source / medium / campaign, optionally keyword and content). */
    public static function campaignText(string $campaign): string
    {
        parse_str($campaign, $utm);

        return implode(' / ', array_filter(array_map(fn (string $k): string => is_string($utm[$k] ?? null) ? $utm[$k] : '', self::UTM), fn (string $h): bool => $h !== ''));
    }

    /** @param list<array{0: string, 1: string}> $data @param list<string> $types */
    private function notify(int $idp, array $element, array $data, string $email, string $campaign, string $about = '', array $types = [], string $subjectPrefix = ''): void
    {
        self::notifyHolder($this->app, $idp, $element, $data, $email, $campaign, $about, $types, $subjectPrefix);
    }

    /** The notification to the form's recipients about a new enquiry (also used for a seat taken over from a cancelled course). */
    public static function notifyHolder(App $app, int $idp, array $element, array $data, string $email, string $campaign, string $about = '', array $types = [], string $subjectPrefix = ''): void
    {
        $siteSettings = $app->settings();
        [$to, $bcc] = self::recipients((string) $element['content']['recipient'], (string) ($element['content']['bcc'] ?? ''), $siteSettings->get('site_email'));
        if ($to === []) {
            return; // the enquiry is saved in the administration even without an e-mail
        }
        $url = rtrim($siteSettings->get('site_url') !== '' ? $siteSettings->get('site_url') : $app->request->origin(), '/');
        // what it was about comes first (2.12): the reader knows the service or product before the message
        $text = ($about !== '' ? t('Topic') . ":\n" . $about . "\n\n" : '')
            . implode("\n\n", array_map(fn (array $d): string => $d[0] . ":\n" . $d[1], $data))
            . ($campaign !== '' ? "\n\n" . t('Campaign') . ":\n" . self::campaignText($campaign) : '')
            . "\n\n—\n" . t('Enquiry in the administration: %s', $url . $app->url('admin.php?module=enquiries&action=detail&id=' . $app->db()->publicId('enquiries', $idp)));
        $headers = ($email !== '' ? ['Reply-To' => $email] : []) + ($bcc !== [] ? ['Bcc' => implode(', ', $bcc)] : []);
        // the owner's own subject may name any answer (it goes to the owner); otherwise "<form>: <site>"
        $subject = trim((string) ($element['content']['notification_subject'] ?? ''));
        Mail::send($siteSettings, implode(', ', $to), $subject !== '' ? FormMail::subject($subjectPrefix . FormMail::fill($subject, $data, $types, false, ['site name' => $siteSettings->get('site_name')]))
            : $subjectPrefix . t('%s: %s', $element['content']['name'], $siteSettings->get('site_name')), $text, '', $headers);
    }

    /**
     * Who gets the notification: the visible recipients (they see each other, reply to all reaches them) and the hidden
     * ones (Bcc), each list separated by commas, semicolons or spaces, at most 5 addresses. Invalid addresses are skipped;
     * no valid visible one = the site e-mail; without the site e-mail the hidden ones become the visible ones.
     *
     * @return array{0: list<string>, 1: list<string>} [To, Bcc]
     */
    public static function recipients(string $visible, string $hidden, string $siteEmail): array
    {
        $list = function (string $field): array {
            $valid = [];
            foreach (array_diff(self::splitRecipients($field), self::invalidRecipients($field)) as $address) {
                $valid[strtolower($address)] ??= $address;
            }

            return $valid;
        };
        $to = $list($visible);
        if ($to === [] && Mail::addresses($siteEmail) !== []) {
            $to[strtolower($siteEmail)] = $siteEmail;
        }
        $bcc = array_diff_key($list($hidden), $to); // a visible recipient does not get a second, hidden copy
        if ($to === []) {
            [$to, $bcc] = [$bcc, []];
        }

        return [array_slice(array_values($to), 0, 5), array_slice(array_values($bcc), 0, 5)];
    }

    /** @return list<string> the parts of a recipient field, separated by commas, semicolons or spaces */
    private static function splitRecipients(string $field): array
    {
        return preg_split('/[\s,;]+/', $field, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * The parts of a recipient field that are no e-mail address, so recipients() skips them (Builder\Check::formRecipients).
     *
     * @return list<string>
     */
    public static function invalidRecipients(string $field): array
    {
        return array_values(array_unique(array_filter(self::splitRecipients($field), static fn (string $part): bool => Mail::addresses($part) === [])));
    }
}
