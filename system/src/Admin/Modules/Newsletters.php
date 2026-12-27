<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Core\AudienceChanged;
use Talea\Core\Language;
use Talea\Core\Mailing;
use Talea\Core\MailingAudience;
use Talea\Core\MailingControl;
use Talea\Core\Response;

/**
 * Newsletters (Newsletter extension): the latest news to confirmed subscribers, in one template styled by the design
 * system (Core\Mailing). Anyone with the module writes drafts and sends tests; sending to subscribers needs the
 * publishing permission, like publishing a page. A newsletter on its way can be paused by anyone with the module; resuming and
 * cancelling it are for people who may send (not for Claude: Mcp has pause_newsletter only).
 */
final class Newsletters extends Module
{
    public const string IDENT = 'newsletters';
    public const string EXTENSION = 'newsletter_signup';
    public const string NAME = 'Newsletters';
    public const string GROUP = 'E-mail';
    public const string ICON = 'mailing';
    public const string TABLE = 'newsletters';

    protected function actionList(): Response
    {
        // the overview of the E-mail section: the list, the kinds of newsletter, the newsletters, how they are sent
        return $this->view('list', 'E-mail', [
            'newsletters' => Mailing::all($this->db), 'confirmed' => Mailing::confirmedCount($this->db), 'problem' => Mailing::problem($this->app),
            'awaiting' => (int) $this->db->value('SELECT COUNT(*) FROM {subscribers} WHERE status = 0'),
            'service' => \Talea\Core\Newsletter::isEnabled($this->app->settings()) ? $this->app->settings()->get('newsletter_service') : '',
            'openModules' => array_keys($this->kernel->modules()),
        ]);
    }

    protected function actionNew(): Response
    {
        $last = $this->db->one('SELECT subject, preheader, intro, news_mode, news_count, button_label, button_url, language FROM {newsletters} ORDER BY id DESC LIMIT 1');

        // a new one starts from the previous one's settings (the intro and button often repeat), with an empty subject
        $n = ['id' => 0, 'public_id' => '', 'subject' => '', 'preheader' => '', 'status' => 'draft', 'news_ids' => '', 'scheduled_at' => null, 'notice' => '', 'skipped_count' => 0]
            + ($last ?? ['intro' => '', 'news_mode' => 'latest', 'news_count' => 3, 'button_label' => '', 'button_url' => '', 'language' => '']);
        // a kind chosen on the overview (latest news, hand-picked news, message only) presets which news go in
        if (in_array($this->request->get('mode'), ['latest', 'chosen', 'none'], true)) {
            $n['news_mode'] = $this->request->get('mode');
        }

        return $this->form($n);
    }

    protected function actionEdit(): Response
    {
        $n = Mailing::byId($this->db, $this->idParam());

        return $n === null ? $this->error('The newsletter does not exist.', 404) : $this->form($n);
    }

    /** Saves the draft; "test" also sends it to the signed-in user's address. */
    protected function actionSave(): Response
    {
        $r = $this->request;
        if (!$r->isPost()) {
            return $this->back();
        }
        $input = [
            'subject' => $r->post('subject'), 'preheader' => $r->post('preheader'), 'intro' => $r->post('intro'), 'news_mode' => $r->post('news_mode'),
            'news_count' => $r->postInt('news_count', 3), 'news_ids' => array_values(array_filter(array_map(fn (string $uuid): int => $this->db->internalId('news', $uuid), $r->postList('news_ids')))),
            'button_label' => $r->post('button_label'), 'button_url' => $r->post('button_url'), 'language' => $r->post('language'),
        ] + ($r->post('audience') !== '' ? ['audience' => $r->post('audience')] : []);
        if (($refusal = $this->refuseUnknownId('id', 'The newsletter does not exist.')) !== null) {
            return $refusal;
        }
        $id = $this->idParam();
        try {
            $id = Mailing::save($this->app, $input, $id);
        } catch (\InvalidArgumentException | \DomainException $e) {
            $this->app->session->flash('error', t($e->getMessage()));

            return $id > 0 ? $this->back('', 'edit', ['id' => $this->publicId($id)]) : $this->back('', 'new');
        }
        if ($r->postBool('test')) {
            return $this->sendTest($id);
        }

        return $this->back('The newsletter was saved.', 'edit', ['id' => $this->publicId($id)]);
    }

    /** "Duplicate as a new draft" of any newsletter, also a sent one (Mailing::duplicate); opens the copy. */
    protected function actionDuplicate(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        try {
            $copy = Mailing::duplicate($this->app, $this->idParam());
        } catch (\InvalidArgumentException $e) {
            return $this->back(t($e->getMessage()), '', [], 'error');
        }
        if ($copy['notes'] !== []) {
            $this->app->session->flash('info', implode(' ', array_map(fn (string $note): string => t($note), $copy['notes'])));
        }

        return $this->back('This is the copy, a new draft. Check who it goes to before you send it.', 'edit', ['id' => $this->publicId($copy['id'])]);
    }

    /** The e-mail as subscribers get it, for the preview frame; links open in a new window. */
    protected function actionPreview(): Response
    {
        $n = Mailing::byId($this->db, $this->idParam());
        if ($n === null) {
            return $this->error('The newsletter does not exist.', 404);
        }
        $html = $n['html'] ?? Mailing::render($this->app, $n)[0];
        $html = str_replace(['<head>', Mailing::UNSUBSCRIBE], ['<head><base target="_blank">', e(Mailing::absolute($this->app, 'subscribe'))], (string) $html);

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src * data:; frame-ancestors 'self'; base-uri 'self' https: http:"]);
    }

    protected function actionTest(): Response
    {
        return $this->request->isPost() ? $this->sendTest($this->idParam()) : $this->back();
    }

    /** Send now or at a time – only with the publishing permission. */
    protected function actionSend(): Response
    {
        $r = $this->request;
        $id = $this->idParam();
        if (!$r->isPost() || !$this->app->auth()->canPublish()) {
            return $this->back('Sending to subscribers needs the publishing permission.', 'edit', ['id' => $this->publicId($id)], 'error');
        }
        try {
            // the number the person saw on the button is the number it goes to: when it changed, nothing is sent and the person confirms again
            Mailing::send($this->app, $id, $r->post('when') === 'later' ? $r->post('at') : null, $r->post('recipients') !== '' ? $r->postInt('recipients') : null);
        } catch (AudienceChanged $e) {
            return $this->back(t('The number of subscribers changed from %d to %d – nothing was sent. Check the new number and confirm again.', $e->confirmed, $e->now), 'edit', ['id' => $this->publicId($id)], 'error');
        } catch (\InvalidArgumentException | \DomainException $e) {
            return $this->back(t($e->getMessage()), 'edit', ['id' => $this->publicId($id)], 'error');
        }
        $n = (array) Mailing::byId($this->db, $id);

        return $this->back($n['status'] === 'scheduled'
            ? t('The newsletter is scheduled for %s.', format_date((string) $n['scheduled_at'], true))
            : t('Sending has started: %d subscribers. The e-mails go out in batches each time cron runs.', (int) $n['recipients']), 'edit', ['id' => $this->publicId($id)]);
    }

    protected function actionUnschedule(): Response
    {
        $id = $this->idParam();
        if (!$this->request->isPost() || !$this->app->auth()->canPublish()) {
            return $this->back('Sending to subscribers needs the publishing permission.', 'edit', ['id' => $this->publicId($id)], 'error');
        }
        if (Mailing::unschedule($this->app, $id)) {
            return $this->back('Scheduling was cancelled – the newsletter is a draft again.', 'edit', ['id' => $this->publicId($id)]);
        }
        // read after the failed update: cron may have started it a moment ago
        return $this->back((Mailing::byId($this->db, $id)['status'] ?? '') === 'sending'
            ? 'It is already being sent, so the schedule can no longer be cancelled. Pause it to stop it for now, or cancel it for good.'
            : 'The newsletter is not in a state where this can be done.', 'edit', ['id' => $this->publicId($id)], 'error');
    }

    /** Stops a newsletter on its way until a person resumes it. */
    protected function actionPause(): Response
    {
        $id = $this->idParam();
        if ($this->request->isPost()) {
            $this->flashChange(MailingControl::pause($this->app, $id), 'The newsletter is paused – nothing goes out until you resume it.');
        }

        return $this->back('', 'edit', ['id' => $this->publicId($id)]);
    }

    /** A paused newsletter goes on – with the permission to send. */
    protected function actionResume(): Response
    {
        $id = $this->idParam();
        if ($this->request->isPost() && $this->app->auth()->canPublish()) {
            try {
                $this->flashChange(MailingControl::resume($this->app, $id), 'The newsletter goes on: the e-mails go out in batches each time cron runs.');
            } catch (\DomainException $e) {
                $this->app->session->flash('error', t($e->getMessage()));
            }
        }

        return $this->back('', 'edit', ['id' => $this->publicId($id)]);
    }

    /** What was not sent is dropped for good – with the permission to send. */
    protected function actionCancel(): Response
    {
        $id = $this->idParam();
        if ($this->request->isPost() && $this->app->auth()->canPublish()) {
            $this->flashChange(MailingControl::cancel($this->app, $id), 'The newsletter was cancelled – what was not sent yet will not be.');
        }

        return $this->back('', 'edit', ['id' => $this->publicId($id)]);
    }

    private function flashChange(bool $changed, string $message): void
    {
        $this->app->session->flash($changed ? 'ok' : 'error', t($changed ? $message : 'The newsletter is not in a state where this can be done.'));
    }

    protected function actionDelete(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        try {
            Mailing::delete($this->app, $this->idParam());
        } catch (\InvalidArgumentException | \DomainException $e) {
            return $this->back(t($e->getMessage()), '', [], 'error');
        }

        return $this->back('The newsletter was deleted.');
    }

    private function sendTest(int $id): Response
    {
        $n = Mailing::byId($this->db, $id);
        $email = (string) ($this->app->auth()->user()['email'] ?? '');
        if ($n === null) {
            return $this->back();
        }
        if ($email === '') {
            return $this->back('Your account has no e-mail address – add one under My account.', 'edit', ['id' => $this->publicId($id)], 'error');
        }
        $ok = Mailing::sendTest($this->app, $n, $email);

        return $this->back($ok ? t('The test e-mail went to %s.', $email) : t('The test e-mail could not be sent: %s', \Talea\Core\Mail::$error), 'edit', ['id' => $this->publicId($id)], $ok ? 'ok' : 'error');
    }

    /** @param array<string, mixed> $n */
    private function form(array $n): Response
    {
        $s = $this->app->settings();
        $languages = Language::additional($s) === [] ? [] : [Language::defaults($s), ...Language::additional($s)];
        $newsEnabled = \Talea\Core\Extensions::isEnabled($s, 'news');
        $news = $newsEnabled
            ? $this->db->all('SELECT news_id, public_id, title, published_at, language FROM {news} WHERE visible = TRUE AND published_at <= NOW() AND deleted_at IS NULL ORDER BY published_at DESC, news_id DESC LIMIT 40') : [];
        // the chosen items come first, in their order, however old or not yet published: the browser sends the ticked boxes in the
        // order of the list, so saving keeps them and their order, and adds newly ticked ones after them
        $chosen = [];
        $chosenIds = $newsEnabled ? array_values(array_filter(array_map('intval', explode(',', (string) $n['news_ids'])), static fn (int $id): bool => $id > 0)) : [];
        if ($chosenIds !== []) {
            $uniqueIds = array_values(array_unique($chosenIds));
            $placeholders = implode(', ', array_fill(0, count($uniqueIds), '?'));
            $byId = array_column(
                $this->db->all('SELECT news_id, public_id, title, published_at, language, CASE WHEN visible = TRUE AND published_at <= NOW() THEN 0 ELSE 1 END AS unpublished FROM {news} WHERE news_id IN (' . $placeholders . ') AND deleted_at IS NULL', $uniqueIds),
                null,
                'news_id',
            );
            foreach ($chosenIds as $newsId) {
                if (isset($byId[$newsId])) {
                    $chosen[$newsId] = $byId[$newsId];
                }
            }
        }
        $news = array_values($chosen + array_column($news, null, 'news_id'));

        // who it can go to and how many each audience is now (the person confirms the number of the saved audience)
        $audiences = MailingAudience::countsByAudience($this->db, $s);
        $audience = (string) ($n['audience'] ?? MailingAudience::fallback($s, (string) ($n['language'] ?? '')));

        return $this->view('form', (int) $n['id'] > 0 ? (string) $n['subject'] : 'New newsletter', [
            'n' => $n + ['audience' => $audience], 'news' => $news, 'languages' => $languages, 'newsEnabled' => $newsEnabled,
            'audiences' => $audiences, 'confirmed' => $audiences[$audience] ?? 0, 'problem' => Mailing::problem($this->app), 'canPublish' => $this->app->auth()->canPublish(),
            'email' => (string) ($this->app->auth()->user()['email'] ?? ''),
        ]);
    }
}
