<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Mail;

/**
 * News subscription (Newsletter extension): sign-up from the News subscription element, confirmation and unsubscribe by
 * a link from the e-mail. An address counts as a subscriber only after confirmation (double opt-in). Whoever signs up
 * a second time only gets a new link – the site does not reveal to anyone whether the address is already on the list.
 */
final class Subscription
{
    private const int LIMIT = 5; // sign-ups from one address per 10 minutes

    public function __construct(private readonly App $app)
    {
    }

    /**
     * POST from the element: saves or renews an unconfirmed address and sends the link.
     *
     * @return string result for the element's message (ok | error | expired | too_fast | verification | limit | captcha)
     */
    public function subscribe(): string
    {
        $r = $this->app->request;
        $antispam = new Antispam($this->app->db(), $this->app->settings());
        $reason = $antispam->reason($r, 'subscribe');
        if ($reason === 'robot') {
            return 'ok';
        }
        if ($reason !== null) {
            // an old page, a send within the shortest time or a form that cannot be verified is not a wrong address
            return match ($reason) {
                'expired' => 'expired',
                'too_fast' => 'too_fast',
                default => 'verification',
            };
        }
        $visitor = Antispam::limitKey($r, $this->app->settings());
        if ($antispam->count($visitor, 'subscribe', 0, 10) >= self::LIMIT) {
            return 'limit';
        }
        if (!\Talea\Core\Captcha::accepted($this->app->settings(), \Talea\Core\Captcha::verify($this->app->settings(), $r))) {
            return 'captcha';
        }
        $antispam->write($visitor, 'subscribe', 0);
        $email = mb_strtolower(trim($r->post('email')));
        if (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'error';
        }
        [$landing, $visitCampaign] = Forms::attribution($r); // with the visitor's consent to marketing (2.3)
        $this->register($email, mb_substr($r->post('back'), 0, 255), Forms::campaign($r->referer(), $r->origin()) ?: $visitCampaign, $landing);

        return 'ok';
    }

    /**
     * A tick on the news box of a form (Builder\FormNews): the address gets the confirmation link, like a sign-up from the element. The wording of
     * the box, the page and the form are kept as the proof of the consent; they are replaced when the person signs up again.
     */
    public function fromForm(string $email, string $wording, string $page, string $form, string $source): void
    {
        $email = mb_strtolower(trim($email));
        if (mb_strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        [$landing, $visitCampaign] = Forms::attribution($this->app->request);
        $this->register($email, mb_substr($page, 0, 255), Forms::campaign($this->app->request->referer(), $this->app->request->origin()) ?: $visitCampaign, $landing,
            ['consent_text' => mb_substr($wording, 0, 500), 'consent_page' => mb_substr($page, 0, 255), 'consent_form' => mb_substr($form, 0, 120)]);
    }

    /**
     * Saves or renews an unconfirmed address and sends the link. Silent about everything: an erased address gets nothing, an address that is already
     * subscribed gets nothing more, and nobody learns which.
     *
     * @param array<string, string> $proof the consent of a form: wording, page and form (empty for the sign-up element)
     */
    private function register(string $email, string $source, string $campaign, string $landing, array $proof = []): void
    {
        $db = $this->app->db();
        if (\Talea\Core\Suppression::has($db, $email, \Talea\Core\Suppression::ERASED)) {
            return; // erased on the person's request: nothing is written to this address, not even a confirmation (and nobody learns it)
        }
        $subscriber = $db->one('SELECT * FROM {subscribers} WHERE email = ?', [$email]);
        if ($subscriber !== null && (int) $subscriber['status'] === 1) {
            return; // already subscribed – we send nothing more
        }
        $token = bin2hex(random_bytes(16));
        if ($subscriber === null) {
            $db->insert('subscribers', ['email' => $email, 'token' => $token, 'created_at' => date('Y-m-d H:i:s'), 'source' => $source, 'campaign' => $campaign, 'landing_page' => $landing,
                'language' => \Talea\Core\Language::siteColumn()] + $proof);
        } else {
            // a new request is a new consent: the proof of the earlier one goes with it
            $db->update('subscribers', ['token' => $token, 'created_at' => date('Y-m-d H:i:s'), 'language' => \Talea\Core\Language::siteColumn()] + $proof + ['consent_text' => null, 'consent_page' => '', 'consent_form' => ''], ['subscriber_id' => (int) $subscriber['subscriber_id']]);
        }
        $siteSettings = $this->app->settings();
        $link = $this->address('subscribe?confirm=' . $token);
        Mail::send($siteSettings, $email, t('Confirm your subscription – %s', $siteSettings->get('site_name')),
            t('Hello,') . "\n\n" . t('to confirm your subscription to news from %s, click the link:', $siteSettings->get('site_name')) . "\n" . $link . "\n\n"
            . t('If you did not ask to subscribe, ignore this e-mail – without confirmation we will not send you anything.') . "\n");

    }

    /**
     * Link from the e-mail (?confirm= / ?unsubscribe=). Opening the link (GET) only shows a button – mail link scanners
     * (Safe Links etc.) would otherwise confirm the subscription or unsubscribe the subscriber on their own. The change
     * happens only on submission (POST), unsubscribing also with one click from the mail client (List-Unsubscribe-Post).
     *
     * @return array{0: string, 1: string} page title and content (HTML)
     */
    public function link(): array
    {
        $r = $this->app->request;
        $db = $this->app->db();
        $action = preg_match('/^[a-f0-9]{32}$/', $r->get('confirm')) ? 'confirm' : (preg_match('/^[a-f0-9]{32}$/', $r->get('unsubscribe')) ? 'unsubscribe' : '');
        $o = $action !== '' ? $db->one('SELECT * FROM {subscribers} WHERE token = ?', [$r->get($action)]) : null;
        if ($o === null) {
            return [t('The link is no longer valid'), '<p>' . e(t('The link is invalid or has already been used. If you want to receive news, please subscribe again.')) . '</p>'];
        }
        if (!$r->isPost()) {
            [$heading, $text, $button] = $action === 'confirm'
                ? [t('Confirm subscription'), t('Please confirm that you want to receive news at %s.', $o['email']), t('Confirm my subscription')]
                : [t('Unsubscribe'), t('Do you really no longer want to receive news at %s?', $o['email']), t('Unsubscribe')];

            return [$heading, '<p>' . e($text) . '</p><form method="post" action="' . e($this->app->url('subscribe') . '?' . $action . '=' . $o['token']) . '"><p><button class="button" type="submit">' . e($button) . '</button></p></form>'];
        }
        if ($action === 'unsubscribe') {
            \Talea\Core\Suppression::add($db, (string) $o['email'], \Talea\Core\Suppression::UNSUBSCRIBED); // a restore of an older backup must not put them back on the list
            $db->delete('subscribers', ['subscriber_id' => (int) $o['subscriber_id']]);
            if ((int) $o['status'] === 1) {
                \Talea\Core\Newsletter::enqueue($this->app, (string) $o['email'], 'remove'); // from the mailing service too
            }

            return [t('Unsubscribed'), '<p>' . e(t('We have removed %s from the subscriber list.', $o['email'])) . '</p>'];
        }
        if ((int) $o['status'] === 0) {
            // a confirmed subscription is a new decision of the person: what was kept about an earlier unsubscribing or a bounce is lifted
            \Talea\Core\Suppression::forget($db, (string) $o['email'], \Talea\Core\Suppression::UNSUBSCRIBED);
            \Talea\Core\Suppression::forget($db, (string) $o['email'], \Talea\Core\Suppression::BOUNCED);
            $db->update('subscribers', ['status' => 1, 'confirmed_at' => date('Y-m-d H:i:s')], ['subscriber_id' => (int) $o['subscriber_id']]);
            \Talea\Core\Newsletter::enqueue($this->app, (string) $o['email'], 'add'); // to the mailing service, sent by the background cleanup
        }

        return [t('Subscription confirmed'), '<p>' . e(t('Thank you, we will send news to %s. You can unsubscribe using the link in every e-mail.', $o['email'])) . '</p>'];
    }

    /**
     * Unsubscribe link for a newsletter and the subscriber export, in the language the person subscribed in (`subscribers.language`, '' = the
     * default; a version that is switched off falls back to it).
     */
    public static function unsubscribeLink(App $app, string $token, string $language): string
    {
        return (new self($app))->address('subscribe?unsubscribe=' . $token, $language);
    }

    /** @param ?string $language null = the language of this request */
    private function address(string $path, ?string $language = null): string
    {
        return rtrim($this->app->settings()->get('site_url') ?: $this->app->request->origin(), '/') . ($language === null ? $this->app->url($path) : $this->app->urlIn($path, $language));
    }
}
