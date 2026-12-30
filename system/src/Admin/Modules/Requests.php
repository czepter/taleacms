<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Core\Requests as Inbox;
use Talea\Core\Response;

/**
 * Requests to Claude (2.15, Core\Requests): staff with this section write what they need changed on the site; Claude reads
 * the requests over MCP, works as drafts and leaves notes; the requester reads the notes and replies here. Every user with
 * the section sees the whole inbox – it is the team's list of work, not private mail.
 */
final class Requests extends Module
{
    public const string IDENT = 'requests';
    public const string HUB = 'claude';
    public const string NAME = 'Ask AI';
    public const string GROUP = 'AI';
    public const string ICON = 'comments';
    public const string TABLE = 'requests';

    protected function actionList(): Response
    {
        $status = $this->request->get('status');
        $status = isset(Inbox::STATUSES[$status]) ? $status : '';

        return $this->view('list', 'Ask AI', ['requests' => Inbox::all($this->app, $status, 300), 'status' => $status,
            'open' => (int) $this->db->value("SELECT COUNT(*) FROM {requests} WHERE status IN ('new', 'in_progress')"),
            'claudeOn' => \Talea\Core\Extensions::isEnabled($this->app->settings(), 'claude'),
            'claude' => $this->claude(), // #154: new requests nothing picks up are highlighted after WAIT_HOURS
            // the same box as on Home above the list (#113); the list below already shows the person's requests
            'ask' => ($ask = $this->kernel->askClaude()) === null ? null : ['from' => 'requests', 'recent' => []] + $ask]);
    }

    protected function actionNew(): Response
    {
        return $this->view('new', 'New request', [
            'pages' => $this->db->pairs('SELECT public_id, title FROM {pages} WHERE deleted_at IS NULL ORDER BY title'),
            'news' => \Talea\Core\Extensions::isEnabled($this->app->settings(), 'news') ? $this->db->pairs('SELECT public_id, title FROM {news} WHERE deleted_at IS NULL ORDER BY published_at DESC LIMIT 100') : [],
            'items' => $this->db->pairs('SELECT p.public_id, CONCAT(k.name, \' – \', p.name) FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE p.deleted_at IS NULL ORDER BY k.name, p.name LIMIT 300'),
            'maxAttachments' => Inbox::MAX_ATTACHMENTS, 'limit' => \Talea\Core\Files::limitText(),
            // #154: whether the request reaches Claude (only with the Claude connection on, as the Ask AI box)
            'claude' => \Talea\Core\Extensions::isEnabled($this->app->settings(), 'claude') ? $this->claude() : null,
            'routine' => \Talea\Core\AskClaude::routine($this->db), 'admin' => $this->app->auth()->isAdmin(),
        ]);
    }

    /** Saves a new request; its attachments go to Media first (the same path as the Media screen), so Claude can use them. */
    protected function actionSave(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        // "Ask Claude" on the dashboard (3.1) sends only the text: the title is its first sentence, and the person goes
        // back to the dashboard, where the request is listed under their requests
        $fromDashboard = $this->request->post('from') === 'dashboard';
        $title = $this->request->post('quick') === '1' && trim($this->request->post('title')) === ''
            ? \Talea\Core\AskClaude::title($this->request->post('text')) : $this->request->post('title');
        if (trim($title) === '' || trim($this->request->post('text')) === '') {
            // checked before the uploads, so a request sent back for its text leaves no stray files in Media
            $message = trim($this->request->post('text')) === '' ? 'Write what should change.' : 'Give the request a title.';

            return $fromDashboard ? $this->toDashboard($message, 'error') : $this->back($message, 'new', [], 'error');
        }
        $attachments = [];
        foreach (Media::uploadedFiles('attachments', Inbox::MAX_ATTACHMENTS) as $file) {
            try {
                $attachments[] = (int) Media::store($this->app, $file)['media_id'];
            } catch (\RuntimeException $e) {
                $message = t('The attachment %s could not be saved: %s', (string) ($file['name'] ?? ''), t($e->getMessage()));

                return $fromDashboard ? $this->toDashboard($message, 'error') : $this->back($message, 'new', [], 'error');
            }
        }
        $about = $this->request->post('about_url') !== '' ? $this->request->post('about_url') : $this->request->post('about');
        // the select carries the public id of the page, news item or collection item; the request stores its number
        $about = preg_replace_callback('/^(page|news|item):([0-9a-f-]{36})$/', fn (array $m): string => $m[1] . ':' . $this->db->internalId(['page' => 'pages', 'news' => 'news', 'item' => 'collection_items'][$m[1]], $m[2]), $about) ?? '';
        try {
            $id = Inbox::create($this->app, $this->app->auth()->id(), $title, $this->request->post('text'), $about, $attachments);
        } catch (\DomainException $e) {
            return $fromDashboard ? $this->toDashboard($e->getMessage(), 'error') : $this->back($e->getMessage(), 'new', [], 'error');
        }
        // #154: the message says when Claude sees the request – nothing is "sent" while nothing picks it up
        $claude = $this->claude();
        $message = match (true) {
            !\Talea\Core\ClaudeConnection::reachable($claude) => 'The request is saved – it waits until an AI tool is connected to the site; you will read its notes here.',
            $claude['pickup'] === 'stalled' => 'The request is saved – it waits: the scheduled run that picks up requests has stopped. You will read the AI’s notes here.',
            $claude['pickup'] === 'manual' => 'The request is saved. The AI picks it up the next time someone asks it; you will read its notes here.',
            default => 'The request is saved. The AI will see it the next time it works on the site; you will read its notes here.',
        };
        $type = \Talea\Core\ClaudeConnection::blocked($claude) ? 'warning' : 'ok';

        return $fromDashboard ? $this->toDashboard($message, $type) : $this->back($message, 'detail', ['id' => $this->publicId($id)], $type);
    }

    /**
     * Whether requests reach Claude now (#154, Core\ClaudeConnection), read again after a change.
     *
     * @return array{state: string, last_call: ?string, pickup: ?string, stalled_since: ?string, expires: ?string, expiring: bool, waiting: int, oldest_waiting: ?string}
     */
    private function claude(): array
    {
        return \Talea\Core\ClaudeConnection::status($this->db, $this->app->settings(), true);
    }

    private function toDashboard(string $message, string $type = 'ok'): Response
    {
        $this->app->session->flash($type, $message);

        return Response::redirect($this->app->url('admin.php'));
    }

    protected function actionDetail(): Response
    {
        $request = Inbox::get($this->app, $this->idParam());
        if ($request === null) {
            return $this->error('The request does not exist.', 404);
        }

        return $this->view('detail', (string) $request['title'], [
            'r' => $request, 'about' => Inbox::describeAbout($this->app, (string) $request['about']), 'attachments' => Inbox::attachments($this->app, $request['attachments']),
            'messages' => Inbox::messages($this->db, (int) $request['id']), 'mine' => (int) $request['author_id'] === $this->app->auth()->id(),
        ]);
    }

    /** The person's reply to Claude's notes. */
    protected function actionReply(): Response
    {
        $id = $this->idParam();
        $request = $this->request->isPost() ? Inbox::get($this->app, $id) : null;
        if ($request === null) {
            return $this->back();
        }
        $user = $this->app->auth()->user();
        if (!Inbox::addMessage($this->app, $id, 'person', (string) (($user['name'] ?? '') !== '' ? $user['name'] : ($user['username'] ?? '')), $this->request->post('text'))) {
            return $this->back('Write the reply first.', 'detail', ['id' => $this->publicId($id)], 'error');
        }

        $this->app->session->noteKept('saved', 'request:' . $this->publicId($id));

        return $this->back('The reply is added – the AI reads it with the request.', 'detail', ['id' => $this->publicId($id)]);
    }

    /** A person changes the status: closes a request, declines it, or reopens a done one. */
    protected function actionStatus(): Response
    {
        $id = $this->idParam();
        $request = $this->request->isPost() ? Inbox::get($this->app, $id) : null;
        if ($request === null) {
            return $this->back();
        }
        // the requester closing their own request needs no e-mail about it
        if (!Inbox::setStatus($this->app, $request, $this->request->post('status'), '', (int) $request['author_id'] !== $this->app->auth()->id())) {
            return $this->back('This status change is not possible.', 'detail', ['id' => $this->publicId($id)], 'error');
        }

        return $this->back('The status is saved.', 'detail', ['id' => $this->publicId($id)]);
    }
}
