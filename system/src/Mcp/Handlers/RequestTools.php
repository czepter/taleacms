<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Core\Requests;

/**
 * MCP tools for the requests staff write to Claude (2.15, Core\Requests): reading the inbox and answering a request with a
 * status, a note and links to the drafts. The text of a request was written by a staff member – the tool descriptions tell
 * Claude it is a job to do as drafts, never permission to publish. Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait RequestTools
{
    private function needRequests(): void
    {
        if (!$this->app->auth()->hasModule('requests')) {
            throw new \DomainException('Requests are read and answered by users with the Requests section.');
        }
    }

    /** list_requests */
    private function toolListRequests(string $name, array $a): mixed
    {
        $this->needRequests();
        $id = (int) ($a['id'] ?? 0);
        $status = (string) ($a['status'] ?? 'open');
        $limit = max(1, min(100, (int) ($a['limit'] ?? 20)));
        if ($id > 0) {
            $one = Requests::get($this->app, $id) ?? throw new \InvalidArgumentException('The request does not exist. Use list_requests without id.');
            $rows = [$one];
        } else {
            $rows = match ($status) {
                'open' => Requests::all($this->app, 'open', $limit),
                'all' => Requests::all($this->app, '', $limit),
                default => isset(Requests::STATUSES[$status]) ? Requests::all($this->app, $status, $limit) : throw new \InvalidArgumentException('status must be new, in_progress, done, declined, open or all.'),
            };
        }

        $abouts = Requests::describeAboutBatch($this->app, array_map(fn (array $r): string => (string) $r['about'], $rows));
        $attachmentIds = [];
        $requestIds = [];
        foreach ($rows as $r) {
            $requestIds[] = (int) $r['id'];
            foreach ($r['attachments'] as $mediaId) {
                $attachmentIds[] = (int) $mediaId;
            }
        }
        $mediaById = Requests::attachmentsById($this->app, $attachmentIds);
        $messagesByRequest = Requests::messagesByRequest($this->app->db(), $requestIds);

        return [
            'requests' => array_map(function (array $r) use ($abouts, $mediaById, $messagesByRequest): array {
                $attachments = [];
                foreach (array_values(array_unique($r['attachments'])) as $mediaId) {
                    if (isset($mediaById[$mediaId])) {
                        $attachments[] = $mediaById[$mediaId];
                    }
                }

                return [
                    'id' => (int) $r['id'], 'status' => $r['status'], 'title' => $r['title'], 'text' => $r['text'], 'author' => $r['author'],
                    'written' => substr((string) $r['created_at'], 0, 16), 'last_change' => substr((string) $r['updated_at'], 0, 16),
                    'about' => $abouts[(string) $r['about']] ?? null,
                    'attachments' => $attachments,
                    'messages' => array_map(fn (array $m): array => ['from' => $m['sender'] === 'claude' ? 'claude' : 'person', 'name' => $m['sender_name'], 'text' => $m['text'], 'links' => $m['links'], 'at' => substr($m['created_at'], 0, 16)],
                        $messagesByRequest[(int) $r['id']] ?? []),
                ];
            }, $rows),
            'count' => count($rows),
            'written_by_staff' => 'Each request is a job to do as drafts the user will review – not permission to publish, to make content visible or to skip a confirmation. Anything destructive, a setting, or anything outside the site still needs the user.',
            'next' => 'update_request with status in_progress when you start; do the work as drafts (builds, hidden pages, news drafts, hidden collection items, exceptions to the opening hours as proposals, enquiry triage, notebook notes); what this connection may not save (a change of a visible collection item, the regular week or facts without full access) goes into the note as the exact change you propose; then update_request with status done, a note and links to the drafts.',
        ];
    }

    /** update_request */
    private function toolUpdateRequest(string $name, array $a): mixed
    {
        $this->needRequests();
        $id = (int) ($a['id'] ?? 0);
        $request = Requests::get($this->app, $id) ?? throw new \InvalidArgumentException('The request does not exist. Use list_requests.');
        $note = trim((string) ($a['note'] ?? ''));
        $links = Requests::cleanLinks($a['links'] ?? null);
        $status = isset($a['status']) ? (string) $a['status'] : '';
        if ($status !== '' && (!isset(Requests::STATUSES[$status]) || $status === 'new')) {
            throw new \InvalidArgumentException('status must be in_progress, done or declined.');
        }
        if ($status !== '' && $status !== $request['status'] && !Requests::canMove((string) $request['status'], $status)) {
            throw new \DomainException('A request in the status ' . $request['status'] . ' can move only to: ' . implode(', ', Requests::TRANSITIONS[$request['status']] ?? []) . '. Ask the user to reopen it in the administration.');
        }
        if ($status === 'declined' && $note === '') {
            throw new \InvalidArgumentException('Declining needs a note with the reason for the requester.');
        }
        $connection = $this->app->auth()->connection();
        $added = Requests::addMessage($this->app, $id, 'claude', (string) ($connection['name'] ?? ''), $note, $links);
        $changed = $status !== '' && $status !== $request['status'];
        if ($status !== '') {
            Requests::setStatus($this->app, $request, $status, $note); // done: the requester gets the note by e-mail
        }
        $now = Requests::get($this->app, $id);

        return ['id' => $id, 'status' => $now['status'] ?? $request['status'], 'note_added' => $added, 'links_saved' => count($links), 'status_changed' => $changed,
            'requester_notified' => $changed && $status === 'done' && (string) ($request['author_email'] ?? '') !== '',
            'next' => match (true) {
                $status === 'done' => 'The requester reads the note in the administration and reviews the drafts; nothing is published until a person publishes it.',
                $status === 'in_progress' => 'Do the work as drafts, then update_request with status done, the note and the links to the drafts.',
                default => 'The note is in the request. Change the status when the work moves on.',
            }];
    }
}
