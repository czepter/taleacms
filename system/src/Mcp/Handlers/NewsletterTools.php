<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Admin\Modules\Media;
use Talea\Admin\Modules\Categories;
use Talea\Admin\Modules\Pages;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Front\SiteIdentity;
use Talea\Builder\SiteParts;
use Talea\Builder\DesignSystem;
use Talea\Builder\Library;
use Talea\Builder\Collections;
use Talea\Builder\Publisher;
use Talea\Builder\Build;
use Talea\Builder\HtmlConverter;

/**
 * MCP tools: newsletter (one method per tool, see Mcp\Catalog). Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait NewsletterTools
{
    /** list_newsletters */
    private function toolListNewsletters(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        if (!\Talea\Core\Extensions::isEnabled($this->app->settings(), 'newsletter_signup') || !$auth->hasModule('newsletters')) {
            throw new \DomainException('Newsletters need the Newsletter extension and a user with access to the Newsletters section.');
        }
        $mailing = \Talea\Core\Mailing::class;

        return ['newsletters' => array_map(fn (array $n): array => $this->newsletter($n), $mailing::all($db)),
            'confirmed_subscribers' => $mailing::confirmedCount($db), 'audiences' => $this->newsletterAudiences(), 'sending_problem' => $mailing::problem($this->app)];
    }

    /** draft_newsletter */
    private function toolDraftNewsletter(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        if (!\Talea\Core\Extensions::isEnabled($this->app->settings(), 'newsletter_signup') || !$auth->hasModule('newsletters')) {
            throw new \DomainException('Newsletters need the Newsletter extension and a user with access to the Newsletters section.');
        }
        $mailing = \Talea\Core\Mailing::class;
        $byId = fn (): array => $mailing::byId($db, (int) ($a['id'] ?? 0)) ?? throw new \InvalidArgumentException('The newsletter does not exist. Use list_newsletters.');

        $current = isset($a['id']) && (int) $a['id'] > 0 ? $byId() : null;
        $values = array_intersect_key($a, array_flip(['subject', 'preheader', 'intro', 'news_mode', 'news_count', 'news_ids', 'button_label', 'button_url', 'language', 'audience']));
        $notes = [];
        if (isset($a['copy_of']) && $a['copy_of'] !== '') {
            if ($current !== null) {
                throw new \InvalidArgumentException('Give id (to change a newsletter) or copy_of (to start a new draft from one), not both.');
            }
            ['id' => $id, 'notes' => $notes] = $mailing::duplicate($this->app, (int) $a['copy_of'], $values);
        } else {
            $id = $mailing::save($this->app, $values, (int) ($current['id'] ?? 0));
        }
        $n = (array) $mailing::byId($db, $id);

        return $this->newsletter($n) + ($notes === [] ? [] : ['notes' => $notes]) + ['text' => str_replace($mailing::UNSUBSCRIBE, '(unsubscribe link)', $mailing::render($this->app, $n)[1]),
            'audiences' => $this->newsletterAudiences(), 'sending_problem' => $mailing::problem($this->app)];
    }

    /** send_test_newsletter */
    private function toolSendTestNewsletter(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        if (!\Talea\Core\Extensions::isEnabled($this->app->settings(), 'newsletter_signup') || !$auth->hasModule('newsletters')) {
            throw new \DomainException('Newsletters need the Newsletter extension and a user with access to the Newsletters section.');
        }
        $mailing = \Talea\Core\Mailing::class;
        $byId = fn (): array => $mailing::byId($db, (int) ($a['id'] ?? 0)) ?? throw new \InvalidArgumentException('The newsletter does not exist. Use list_newsletters.');

        $n = $byId();
        $email = (string) ($auth->user()['email'] ?? '');
        if ($email === '') {
            throw new \DomainException('The connected user has no e-mail address – add one under My account in the admin.');
        }
        if (!$mailing::sendTest($this->app, $n, $email)) {
            throw new \DomainException('The test e-mail could not be sent: ' . \Talea\Core\Mail::$error);
        }

        return ['sent_to' => $email];
    }

    /** send_newsletter */
    private function toolSendNewsletter(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        if (!\Talea\Core\Extensions::isEnabled($this->app->settings(), 'newsletter_signup') || !$auth->hasModule('newsletters')) {
            throw new \DomainException('Newsletters need the Newsletter extension and a user with access to the Newsletters section.');
        }
        $mailing = \Talea\Core\Mailing::class;
        $byId = fn (): array => $mailing::byId($db, (int) ($a['id'] ?? 0)) ?? throw new \InvalidArgumentException('The newsletter does not exist. Use list_newsletters.');

        $n = $byId();
        if (!$auth->canPublish()) {
            throw new \DomainException('Sending to subscribers needs the publishing permission.');
        }
        if (!empty($a['unschedule'])) {
            if (!$mailing::unschedule($this->app, (int) $n['id'])) {
                $status = (string) ($mailing::byId($db, (int) $n['id'])['status'] ?? ''); // read now: cron may have started it a moment ago
                throw new \DomainException($status === 'sending'
                    ? 'It is already being sent, so the schedule can no longer be cancelled: stop it with pause_newsletter; a person cancels it in Newsletters in the administration.'
                    : 'The newsletter is not scheduled (it is ' . $status . ').');
            }
        } else {
            // the confirmation binds who it goes to and how many: the user was told both (list_newsletters, draft_newsletter)
            if ((string) ($a['audience'] ?? '') === '' || !is_int($a['recipients'] ?? null)) {
                throw new \InvalidArgumentException('Say who it goes to: audience (the newsletter\'s audience: ' . $n['audience'] . ') and recipients (how many subscribers the user was told it goes to – see audiences in list_newsletters).');
            }
            if ((string) $a['audience'] !== (string) $n['audience']) {
                throw new \InvalidArgumentException('The audience of this newsletter is "' . $n['audience'] . '", not "' . $a['audience'] . '" – change it with draft_newsletter first and tell the user.');
            }
            try {
                $mailing::send($this->app, (int) $n['id'], isset($a['at']) ? (string) $a['at'] : null, (int) $a['recipients']);
            } catch (\Talea\Core\AudienceChanged $e) {
                throw new \DomainException($e->getMessage() . ' It goes to ' . $e->now . ' now: tell the user and call again with recipients ' . $e->now . '.');
            }
        }

        return $this->newsletter((array) $mailing::byId($db, (int) $n['id']));
    }

    /** pause_newsletter */
    private function toolPauseNewsletter(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        if (!\Talea\Core\Extensions::isEnabled($this->app->settings(), 'newsletter_signup') || !$auth->hasModule('newsletters')) {
            throw new \DomainException('Newsletters need the Newsletter extension and a user with access to the Newsletters section.');
        }
        $mailing = \Talea\Core\Mailing::class;
        $n = $mailing::byId($db, (int) ($a['id'] ?? 0)) ?? throw new \InvalidArgumentException('The newsletter does not exist. Use list_newsletters.');
        if (!\Talea\Core\MailingControl::pause($this->app, (int) $n['id'])) {
            throw new \DomainException('The newsletter is not being sent (it is ' . $n['status'] . '), so there is nothing to pause.');
        }

        return $this->newsletter((array) $mailing::byId($db, (int) $n['id'])) + ['next' => 'Paused. Tell the user what was wrong; only a person resumes or cancels it, in Newsletters in the administration.'];
    }

    /** @return array<string, int> who a newsletter can go to => how many subscribers that is now (the number to tell the user and to send with) */
    private function newsletterAudiences(): array
    {
        $s = $this->app->settings();
        $audiences = [];
        foreach (\Talea\Core\MailingAudience::allowed($s) as $audience) {
            $audiences[$audience] = \Talea\Core\MailingAudience::count($this->app->db(), $s, $audience)['mailable'];
        }

        return $audiences;
    }

    /** delete_newsletter */
    private function toolDeleteNewsletter(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        if (!\Talea\Core\Extensions::isEnabled($this->app->settings(), 'newsletter_signup') || !$auth->hasModule('newsletters')) {
            throw new \DomainException('Newsletters need the Newsletter extension and a user with access to the Newsletters section.');
        }
        $mailing = \Talea\Core\Mailing::class;
        $byId = fn (): array => $mailing::byId($db, (int) ($a['id'] ?? 0)) ?? throw new \InvalidArgumentException('The newsletter does not exist. Use list_newsletters.');

        $n = $byId();
        $mailing::delete($this->app, (int) $n['id']);

        return ['deleted' => (int) $n['id']];
    }
}
