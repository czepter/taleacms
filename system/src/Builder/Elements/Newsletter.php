<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Core\Antispam;
use Talea\Builder\Context;
use Talea\Builder\Element;

/**
 * Subscription to news by e-mail (the Newsletter extension). The address is saved only after confirmation via the link in the e-mail
 * (double opt-in); the subscriber list can be exported from the admin to a mailing tool.
 */
final class Newsletter extends Element
{
    public const string TYPE = 'newsletter_signup';
    public const string NAME = 'Newsletter sign-up';
    public const string DESCRIPTION = 'An e-mail field with subscription confirmation – you will find the addresses under Subscribers in the administration.';
    public const string ICON = 'newsletter_signup';
    public const string GROUP = 'Dynamic';
    public const string EXTENSION = 'newsletter_signup';
    public const array HTML_TAGS = ['form'];

    public static function properties(): array
    {
        return [
            'button_text' => ['type' => 'text', 'label' => 'Button', 'default' => t('Subscribe'), 'max' => 40],
            'consent' => ['type' => 'text', 'label' => 'Text below the field', 'default' => t('We only send news and offers. You can unsubscribe with one click in every e-mail.'), 'max' => 300],
        ];
    }

    public static function baseCss(): string
    {
        return '.tl-newsletter { display: grid; gap: var(--tl-space-xs); max-width: 32rem; }
.tl-newsletter-row { display: flex; flex-wrap: wrap; gap: var(--tl-space-xs); }
.tl-newsletter input[type="email"] { flex: 1 1 14rem; min-width: 0; padding: 0.65em 0.9em; border: 1px solid var(--tl-color-line); border-radius: var(--tl-radius); background: var(--tl-color-background); color: inherit; font: inherit; }
.tl-newsletter button { padding: 0.65em 1.2em; border: 0; border-radius: var(--tl-radius); background: var(--tl-color-primary); color: var(--tl-color-on-primary); font: inherit; font-weight: 600; cursor: pointer; }
.tl-newsletter small { color: var(--tl-color-muted); }
.tl-newsletter-notice { margin: 0; font-weight: 600; }';
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        $o = $p['content'];
        $r = $k->app->request;
        $id = 'nl-' . $p['id'];
        // anchor for the return after sending: the element id (anchor or style), otherwise its own
        $anchor = preg_match('/ id="([^"]*)"/', $a, $m) ? $m[1] : $id;
        // the answer belongs to the sign-up that was sent (Front\Endpoints names its anchor), not to every sign-up of the page
        $result = $r->get('signup') === $anchor ? $r->get('subscription') : '';
        $message = match ($result) {
            'ok' => t('Thank you! We have sent you an e-mail with a link – click it to confirm your subscription.'),
            'error' => t('Please check the e-mail address.'),
            'expired' => t('The form has expired. Reload the page and try again.'),
            'too_fast' => t('The form was sent before we could check that a person is sending it. Please wait a moment and send it again.'),
            'verification' => t('The form could not be verified. Reload the page and try again.'),
            'limit' => t('Too many attempts in a row. Please try again in a moment.'),
            'captcha' => t('Please confirm that you are not a robot and send the form again.'),
            default => '',
        };
        $antispam = new Antispam($k->app->db(), $k->app->settings());
        if ($anchor === $id) {
            $a = ' id="' . e($id) . '"' . $a;
        }

        return '<form' . Text::withClass($a, 'tl-newsletter') . ' method="post" action="' . e($k->url('subscribe')) . '">'
            . ($message !== '' ? '<p class="tl-newsletter-notice" role="status"' . ($result !== 'ok' ? ' tabindex="-1"' : '') . '>' . e($message) . '</p>' : '') // a refusal takes the focus (image/answer.js)
            . '<label class="tl-reader-only" for="' . e($id) . '-email">' . e(t('Your e-mail')) . '</label>'
            . '<div class="tl-newsletter-row"><input type="email" id="' . e($id) . '-email" name="email" autocomplete="email" required maxlength="190" placeholder="' . e(t('you@example.com')) . '">'
            . '<button type="submit">' . e($o['button_text']) . '</button></div>'
            . Form::captcha($k)
            . ($o['consent'] !== '' ? '<small>' . e($o['consent']) . '</small>' : '')
            . '<input type="hidden" name="back" value="' . e($k->app->url($r->path())) . '"><input type="hidden" name="anchor" value="' . e($anchor) . '">' . \Talea\Front\Forms::ATTRIBUTION_FIELDS
            . $antispam->fields('subscribe') . '</form>';
    }
}
