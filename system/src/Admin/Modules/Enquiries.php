<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Core\Response;

/**
 * Enquiries and messages from the site's forms (the Form element in the builder, Front\Forms). Status: 0 new, 1 read, 2 handled, 3 waiting for the customer (Core\EnquiryStatus).
 * They contain personal data – they delete themselves after the set number of months and can be exported to CSV.
 * Deleting moves an enquiry to the trash (deleted_at): it is left out of every list, count and report and is removed with its
 * attachments after 30 days (emptyTrash) unless someone restores it.
 */
final class Enquiries extends Module
{
    public const string IDENT = 'enquiries';
    public const string EXTENSION = 'enquiries';
    public const string NAME = 'Enquiries';
    public const string MENU_NAME = 'Inbox';
    public const string GROUP = 'Enquiries';
    public const string ICON = 'enquiries';
    public const string TABLE = 'enquiries';

    public const array STATUSES = [0 => 'new', 1 => 'read', 2 => 'resolved', 3 => 'waiting for the customer'];
    private const int PER_PAGE = 50;

    /** How many enquiries the inbox column beside an open enquiry lists. */
    private const int INBOX = 30;

    protected function actionList(): Response
    {
        $filter = $this->request->get('status');
        $trash = $filter === 'trash';
        $conditions = match ($filter) {
            'open' => ['status <> 2'], // waiting for the customer is still open work
            'waiting' => ['status = 3'],
            'resolved' => ['status = 2'],
            'mine' => ['assigned_to = ' . (int) $this->app->auth()->id()],
            'spam' => ["category = 'spam'"],
            default => [],
        };
        $conditions[] = $trash ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL';
        $params = [];
        // the kind from triage (2.12): spam stays out of the list unless asked for (the Spam tab); '-' = not sorted yet
        $kind = $filter === 'spam' ? '' : $this->request->get('category');
        if ($kind === '-') {
            $conditions[] = "category = ''";
        } elseif (isset(\Talea\Core\Triage::kinds($this->app->settings())[$kind])) {
            $conditions[] = 'category = ?';
            $params[] = $kind;
        } else {
            $kind = '';
            if (!$trash && $filter !== 'spam') { // the trash shows spam too
                $conditions[] = "category <> 'spam'";
            }
        }
        $search = mb_substr(trim($this->request->get('search')), 0, 100);
        if ($search !== '') {
            $conditions[] = '(' . implode(' OR ', array_map(fn (string $c): string => $this->db->dialect()->likeInsensitive($c), ['email', 'form', 'data', 'note'])) . ')';
            // the data is JSON with \uXXXX instead of diacritics – the search also looks in that form
            $pattern = '%' . addcslashes($search, '%_\\') . '%';
            $jsonPattern = '%' . addcslashes(substr((string) json_encode($search), 1, -1), '%_\\') . '%';
            array_push($params, $pattern, $pattern, $jsonPattern, $pattern);
        }
        $whereCond = implode(' AND ', $conditions); // never empty: the trash condition is always there
        $whereParts = 'WHERE ' . $whereCond;
        $pageNumber = max(1, $this->request->getInt('page', 1));
        $columns = 'enquiry_id, public_id, created_at, form, page, topic, email, status, waiting_since, category, priority, data, assigned_to, deleted_at, seat_state';
        $order = ($trash ? 'deleted_at DESC, ' : '') . 'created_at DESC, enquiry_id DESC';
        $paging = ' LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($pageNumber - 1) * self::PER_PAGE);
        $countSelect = 'SELECT COALESCE(SUM(CASE WHEN ' . $whereCond . ' THEN 1 ELSE 0 END), 0) AS total,'
            . " COALESCE(SUM(CASE WHEN category = 'spam' AND deleted_at IS NULL THEN 1 ELSE 0 END), 0) AS spam,"
            . " COALESCE(SUM(CASE WHEN status = 3 AND category <> 'spam' AND deleted_at IS NULL THEN 1 ELSE 0 END), 0) AS waiting,"
            . ' COALESCE(SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS in_trash';
        // multisite: "all sites" is the enquiries of every set-up site, one list (UNION ALL), each row with its site; the other numbers are sums
        $sites = $this->request->get('sites') === 'all' ? Sites::inboxSites($this->app) : [];
        $all = $sites !== [];
        if ($all) {
            $tables = array_map(fn (array $s): string => $this->db->dialect()->quote($this->db->forSite($s['prefix'])->table('enquiries')), $sites);
            $siteParams = array_merge(...array_fill(0, count($sites), $params));
            $union = implode(' UNION ALL ', array_map(fn (array $s, string $table): string => 'SELECT ' . (int) $s['site_id'] . ' AS site_id, ' . $columns . ' FROM ' . $table . ' ' . $whereParts, $sites, $tables));
            $rows = $this->db->all('SELECT * FROM (' . $union . ') u ORDER BY ' . $order . $paging, $siteParams);
            $countUnion = implode(' UNION ALL ', array_map(fn (string $table): string => $countSelect . ' FROM ' . $table, $tables));
            $counts = $this->db->one(
                'SELECT COALESCE(SUM(total), 0) AS total, COALESCE(SUM(spam), 0) AS spam, COALESCE(SUM(waiting), 0) AS waiting, COALESCE(SUM(in_trash), 0) AS in_trash FROM (' . $countUnion . ') c',
                $siteParams,
            ) ?? [];
        } else {
            $rows = $this->db->all('SELECT ' . $columns . ' FROM {enquiries} ' . $whereParts . ' ORDER BY ' . ($trash ? 'deleted_at DESC, ' : '') . 'enquiry_id DESC' . $paging, $params);
            $counts = $this->db->one($countSelect . ' FROM {enquiries}', $params) ?? [];
        }

        return $this->view('list', 'Enquiries', [
            'enquiries' => $rows, 'total' => (int) ($counts['total'] ?? 0),
            'filter' => $filter, 'kind' => $kind, 'spam' => (int) ($counts['spam'] ?? 0),
            'waiting' => (int) ($counts['waiting'] ?? 0),
            'inTrash' => (int) ($counts['in_trash'] ?? 0), 'search' => $search, 'pageNumber' => $pageNumber, 'perPage' => self::PER_PAGE,
            'users' => $this->db->pairs("SELECT user_id, CASE WHEN name = '' THEN username ELSE name END FROM {users} WHERE blocked = FALSE ORDER BY 2"),
            'sites' => $all ? array_column($sites, null, 'site_id') : [], 'sitesFilter' => Sites::inboxFilter($this->app, $all),
        ]);
    }

    protected function actionDetail(): Response
    {
        $p = $this->db->one('SELECT * FROM {enquiries} WHERE enquiry_id = ? AND deleted_at IS NULL', [$this->idParam()]);
        if ($p === null) {
            return $this->error('The enquiry does not exist.', 404);
        }
        if ((int) $p['status'] === 0) {
            $this->db->update('enquiries', ['status' => 1], ['enquiry_id' => $p['enquiry_id']]);
            $p['status'] = 1;
        }

        return $this->view('detail', t('Enquiry') . ' – ' . ($p['email'] !== '' ? $p['email'] : format_date($p['created_at'], true)), ['p' => $p, 'data' => json_decode((string) $p['data'], true) ?: [],
            // "Book an appointment" starts a booking with the sender (Modules\Bookings::actionNew), for whoever may open Bookings
            'bookUrl' => isset($this->kernel->modules()[Bookings::IDENT]) && ($p['anonymised_at'] ?? null) === null && $p['category'] !== 'spam'
                ? $this->app->url('admin.php?module=bookings&action=new&enquiry=' . $p['public_id']) : null,
            'testimonials' => \Talea\Core\FormLinks::ofEnquiry($this->db, (int) $p['enquiry_id']),
            'users' => $this->listAssignees((int) $p['assigned_to']), 'assignedPublicId' => $this->publicId((int) $p['assigned_to'], 'users'),
            // the inbox beside the open enquiry: the latest ones that are not spam (the full list with filters is the list screen)
            'inbox' => $this->db->all("SELECT public_id, created_at, form, email, status, category, data FROM {enquiries} WHERE category <> 'spam' AND deleted_at IS NULL ORDER BY enquiry_id DESC LIMIT " . self::INBOX),
            'kinds' => \Talea\Core\Triage::names($this->app->settings()),
            'savedReplies' => \Talea\Core\SavedReplies::all($this->db, \Talea\Core\SavedReplies::languageOf($this->app->settings(), (string) $p['page'], $this->request->basePath()))]);
    }

    /**
     * Who can handle an enquiry: active administrators and users with the permission for Enquiries (not e.g. a news author,
     * who does not see them). An already assigned user stays in the list even if they lost the permission in the meantime –
     * saving the note does not silently remove them.
     *
     * @return array<string, string> public id => name
     */
    private function listAssignees(int $assignee = 0): array
    {
        return $this->db->pairs(
            "SELECT public_id, CASE WHEN name = '' THEN username ELSE name END FROM {users} u WHERE (blocked = FALSE AND (admin = ? OR EXISTS (SELECT 1 FROM {user_permissions} p WHERE p.user_id = u.user_id AND p.module = ?))) OR user_id = ? ORDER BY 2",
            [\Talea\Core\Auth::ADMIN, self::IDENT, $assignee],
        );
    }

    /** Asks the customer of an enquiry for a testimonial (2.12, Core\Testimonials): the link by e-mail, or only to copy. */
    protected function actionTestimonial(): Response
    {
        $id = $this->idParam();
        if (!$this->request->isPost()) {
            return $this->back();
        }
        try {
            $result = \Talea\Core\FormLinks::create($this->app, \Talea\Core\Testimonials::form($this->app), $id, $this->request->postBool('send'));
        } catch (\DomainException $e) {
            return $this->back($e->getMessage(), 'detail', ['id' => $this->publicId($id)], 'error');
        }

        return $this->back(t($result['sent'] ? 'The request was sent. The link: %s' : 'The link to send yourself: %s', $result['link']), 'detail', ['id' => $this->publicId($id)]);
    }

    /**
     * A person's handling of an enquiry: the triage (2.12: the kind, the priority and the drafted reply – Claude and the
     * assistant never overwrite it), who handles it and the internal note. The detail saves it by itself a moment after a
     * change (data-autosave in admin.js); a field that is not sent stays as it is (the Spam button sends only the kind).
     */
    protected function actionTriage(): Response
    {
        $id = $this->idParam();
        if ($this->request->isPost() && $this->db->value('SELECT 1 FROM {enquiries} WHERE enquiry_id = ?', [$id]) !== null) {
            $by = $this->person();
            $before = \Talea\Core\Triage::categories($this->db, [$id]);
            \Talea\Core\Triage::save($this->db, $id, \Talea\Core\Triage::clean($this->request->post('category'), $this->request->postInt('priority'),
                $this->request->hasPost('suggested_reply') ? $this->request->post('suggested_reply') : null, array_keys(\Talea\Core\Triage::kinds($this->app->settings()))), $by);
            if ($this->request->hasPost('category') && $this->request->post('category') === '' && (string) $this->db->value('SELECT category FROM {enquiries} WHERE enquiry_id = ?', [$id]) !== '') {
                // "Not sorted yet" chosen for a sorted enquiry, or "Not spam" on one a machine sorted as spam: a person's decision, kept like a kind
                $this->db->update('enquiries', ['category' => '', 'triaged_by' => mb_substr($by, 0, 40), 'triaged_at' => date('Y-m-d H:i:s')], ['enquiry_id' => $id]);
            }
            \Talea\Core\Triage::afterCategories($this->app, $before);
            if ($this->request->hasPost('note')) {
                $who = $this->idParam('assigned_to', 'users');
                $this->db->update('enquiries', ['note' => mb_substr(trim($this->request->post('note')), 0, 5000),
                    'assigned_to' => $who > 0 && isset($this->listAssignees((int) $this->db->value('SELECT assigned_to FROM {enquiries} WHERE enquiry_id = ?', [$id]))[$this->publicId($who, 'users')]) ? $who : null], ['enquiry_id' => $id]);
                if (!$this->request->postBool('autosave')) {
                    $this->app->session->noteKept('saved', 'enquiry:' . $this->publicId($id));
                }
            }
        }

        return $this->back('Saved.', 'detail', ['id' => $this->publicId($id)]);
    }

    /** Form attachment for download (only for a signed-in user with access to enquiries). */
    protected function actionAttachment(): Response
    {
        $id = $this->idParam();
        $p = $this->db->one('SELECT data FROM {enquiries} WHERE enquiry_id = ?', [$id]);
        $item = ($p !== null ? (json_decode((string) $p['data'], true) ?: []) : [])[$this->request->getInt('field')] ?? null;
        $path = is_array($item) && preg_match('#^\d{4}/\d{2}/[a-f0-9]{24}\.[a-z0-9]{2,5}$#', (string) ($item[2] ?? '')) ? TALEA_ROOT . '/storage/attachments/' . $item[2] : null;
        if ($path === null || !is_file($path)) {
            return $this->error('The attachment no longer exists.', 404);
        }
        $displayName = preg_replace('/ \([^)]*\)$/', '', (string) $item[1]) ?: basename($path);
        // who downloaded which file from which record (the field's label and the enquiry, never the visitor's file name)
        \Talea\Admin\ChangeLog::write($this->app, 'enquiries', 'downloaded form file', mb_substr((string) $item[0], 0, 120) . ' · ' . $this->publicId($id));

        return new Response((string) file_get_contents($path), 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => "attachment; filename*=UTF-8''" . rawurlencode($displayName)]);
    }

    /**
     * Saved replies (#364, Core\SavedReplies): one list per language version. Everyone with Enquiries sees and uses them;
     * administrators and editors write them.
     */
    protected function actionReplies(): Response
    {
        $s = $this->app->settings();
        $languages = \Talea\Core\SavedReplies::languages($s);
        $language = in_array($this->request->get('language'), $languages, true) ? $this->request->get('language') : '';

        return $this->view('replies', t('Saved replies'), ['language' => $language, 'languages' => $languages, 'replies' => \Talea\Core\SavedReplies::all($this->db, $language),
            'canWrite' => $this->canWriteReplies(), 'max' => \Talea\Core\SavedReplies::MAX]);
    }

    private function canWriteReplies(): bool
    {
        return $this->app->auth()->isAdmin() || $this->app->auth()->isEditor();
    }

    protected function actionReplySave(): Response
    {
        $language = $this->request->post('language');
        if (!$this->request->isPost() || !$this->canWriteReplies()) {
            return $this->back('Only administrators and editors can change the saved replies.', 'replies', [], 'error');
        }
        $error = \Talea\Core\SavedReplies::save($this->db, $this->app->settings(), $language, $this->request->post('reply'), $this->request->post('name'), $this->request->post('body'));

        return $error === null ? $this->back('Saved.', 'replies', array_filter(['language' => $language])) : $this->back($error, 'replies', array_filter(['language' => $language]), 'error');
    }

    protected function actionReplyDelete(): Response
    {
        $params = array_filter(['language' => $this->request->post('language')]);
        if (!$this->request->isPost() || !$this->canWriteReplies()) {
            return $this->back('Only administrators and editors can change the saved replies.', 'replies', $params, 'error');
        }
        if (!\Talea\Core\SavedReplies::delete($this->db, $this->request->post('reply'))) {
            return $this->back('The saved reply does not exist.', 'replies', $params, 'error');
        }

        return $this->back('The saved reply was deleted.', 'replies', $params);
    }

    /** Puts a saved reply, with the customer's name, the topic and the company filled in, into the enquiry's drafted reply. */
    protected function actionReplyUse(): Response
    {
        $id = $this->idParam();
        $enquiry = $this->db->one('SELECT * FROM {enquiries} WHERE enquiry_id = ? AND deleted_at IS NULL', [$id]);
        $reply = $this->db->byPublicId('saved_replies', $this->request->post('reply'));
        if ($this->request->isPost() && $enquiry !== null && $reply !== null) {
            $this->db->update('enquiries', ['suggested_reply' => mb_substr(\Talea\Core\SavedReplies::fill((string) $reply['body'], \Talea\Core\SavedReplies::valuesFor($this->app->settings(), $enquiry)), 0, 5000)], ['enquiry_id' => $id]);
        }

        if ($reply !== null) {
            $this->app->session->noteKept('replaced', 'enquiry:' . $this->publicId($id) . ':suggested_reply');
        }

        return $this->back($reply !== null ? 'The saved reply is in the drafted reply. Read it, then reply by e-mail.' : 'The saved reply does not exist.', 'detail', ['id' => $this->publicId($id)], $reply !== null ? 'ok' : 'error');
    }

    /** Who sorts an enquiry by hand, as triaged_by records it. */
    private function person(): string
    {
        $user = $this->app->auth()->user();

        return (string) ($user['name'] ?? '') !== '' ? (string) $user['name'] : (string) ($user['username'] ?? 'admin');
    }

    /** In bulk: mark as handled, as spam or as not spam, or move to the trash. */
    protected function actionBulk(): Response
    {
        $ids = $this->selected();
        if (!$this->request->isPost() || $ids === []) {
            return $this->back();
        }
        $v = implode(',', $ids);
        $bulk = $this->request->post('bulk');
        if ($bulk === 'spam' || $bulk === 'not_spam') {
            // a person's decision, kept like a kind: Claude and the assistant never sort these again
            $before = \Talea\Core\Triage::categories($this->db, $ids);
            $this->db->run('UPDATE {enquiries} SET category = ?, triaged_by = ?, triaged_at = ? WHERE enquiry_id IN (' . $v . ')',
                [$bulk === 'spam' ? 'spam' : '', mb_substr($this->person(), 0, 40), date('Y-m-d H:i:s')]);
            $bulk === 'spam' && \Talea\Core\EnquiryStatus::endWaiting($this->db, $ids);
            \Talea\Core\Triage::afterCategories($this->app, $before);

            return $bulk === 'spam' ? $this->back(t('Enquiries marked as spam: %d.', count($ids))) : $this->back(t('Enquiries marked as not spam: %d.', count($ids)), '', ['status' => 'spam']);
        }
        if ($bulk === 'delete') {
            $moved = self::trashAndSync($this->app, $ids);
            \Talea\Admin\ChangeLog::write($this->app, 'enquiries', 'moved to trash', (string) $moved);

            return $this->back(t('Enquiries moved to the trash: %d. They can be restored for 30 days (Enquiries → Trash).', $moved));
        }
        \Talea\Core\EnquiryStatus::set($this->db, $ids, \Talea\Core\EnquiryStatus::RESOLVED);

        return $this->back(t('Enquiries resolved: %d.', count($ids)));
    }

    /** @param list<array{data: string}> $rows */
    public static function deleteAttachments(array $rows): void
    {
        foreach ($rows as $r) {
            foreach (json_decode((string) $r['data'], true) ?: [] as $item) {
                if (is_array($item) && preg_match('#^\d{4}/\d{2}/[a-f0-9]{24}\.[a-z0-9]{2,5}$#', (string) ($item[2] ?? ''))) {
                    @unlink(TALEA_ROOT . '/storage/attachments/' . $item[2]);
                }
            }
        }
    }

    protected function actionStatus(): Response
    {
        if ($this->request->isPost()) {
            $state = $this->request->postInt('status');
            \Talea\Core\EnquiryStatus::set($this->db, [$this->idParam('enquiry_id')], isset(self::STATUSES[$state]) ? $state : 1);
        }

        // "After replying" under the drafted reply: resolved, waiting for the customer, or still open
        return $this->back(match ($this->request->postInt('status')) {
            2 => 'The enquiry is resolved.',
            3 => 'The enquiry waits for the customer. It comes back when you mark that the customer answered, or when a new enquiry from the same address arrives.',
            default => 'The enquiry is open again.',
        });
    }

    protected function actionDelete(): Response
    {
        if ($this->request->isPost() && self::trashAndSync($this->app, [$this->idParam('enquiry_id')]) > 0) {
            \Talea\Admin\ChangeLog::write($this->app, 'enquiries', 'moved to trash', '1');
        }

        return $this->back('The enquiry was moved to the trash. You can restore it for 30 days.');
    }

    /** Back from the trash, as it was. */
    protected function actionRestore(): Response
    {
        $ids = $this->selected();
        $restored = $ids === [] || !$this->request->isPost() ? 0 : self::restoreAndSync($this->app, $ids);
        if ($restored > 0) {
            \Talea\Admin\ChangeLog::write($this->app, 'enquiries', 'restored from trash', (string) $restored);
        }

        return $this->back(t('Enquiries restored: %d.', $restored), '', ['status' => 'trash'], $restored > 0 ? 'ok' : 'error');
    }

    /** Permanent deletion from the trash, with the attachments. */
    protected function actionDeletePermanently(): Response
    {
        $ids = $this->selected();
        $deleted = 0;
        if ($ids !== [] && $this->request->isPost()) {
            $in = ' WHERE deleted_at IS NOT NULL AND enquiry_id IN (' . implode(',', $ids) . ')';
            self::deleteAttachments($this->db->all('SELECT data FROM {enquiries}' . $in));
            $deleted = $this->db->run('DELETE FROM {enquiries}' . $in)->rowCount();
            \Talea\Admin\ChangeLog::write($this->app, 'enquiries', 'deleted permanently', (string) $deleted);
        }

        return $this->back(t('Enquiries permanently deleted: %d.', $deleted), '', ['status' => 'trash'], $deleted > 0 ? 'ok' : 'error');
    }

    /** @return list<int> the internal ids of the ticked enquiries */
    private function selected(): array
    {
        return array_values(array_filter(array_map(fn (string $uuid): int => $this->db->internalId('enquiries', $uuid), $this->request->postList('selected'))));
    }

    /**
     * Moves enquiries to the trash (admin and MCP); returns how many were moved.
     *
     * @param list<int> $ids
     */
    public static function trash(\Talea\Core\Db $db, array $ids): int
    {
        return $ids === [] ? 0 : $db->run('UPDATE {enquiries} SET deleted_at = NOW() WHERE deleted_at IS NULL AND enquiry_id IN (' . implode(',', array_map('intval', $ids)) . ')')->rowCount();
    }

    /** trash(), then the seats of course registrations that left are freed (Core\Registrations::sync). @param list<int> $ids */
    public static function trashAndSync(\Talea\Core\App $app, array $ids): int
    {
        $live = self::flagged($app->db(), $ids, 'IS NULL');
        $moved = self::trash($app->db(), $ids);
        \Talea\Core\Registrations::sync($app, $live);

        return $moved;
    }

    /** restore(), then course registrations that came back take their seat or wait for one. @param list<int> $ids */
    public static function restoreAndSync(\Talea\Core\App $app, array $ids): int
    {
        $trashed = self::flagged($app->db(), $ids, 'IS NOT NULL');
        $restored = self::restore($app->db(), $ids);
        \Talea\Core\Registrations::sync($app, $trashed);

        return $restored;
    }

    /** @param list<int> $ids @return list<int> those whose deleted_at is NULL / NOT NULL ($test) */
    private static function flagged(\Talea\Core\Db $db, array $ids, string $test): array
    {
        $ids = array_map('intval', $ids);

        return $ids === [] ? [] : array_map('intval', array_column($db->all("SELECT enquiry_id FROM {enquiries} WHERE deleted_at $test AND enquiry_id IN (" . implode(',', $ids) . ')'), 'enquiry_id'));
    }

    /** @param list<int> $ids */
    public static function restore(\Talea\Core\Db $db, array $ids): int
    {
        return $ids === [] ? 0 : $db->run('UPDATE {enquiries} SET deleted_at = NULL WHERE deleted_at IS NOT NULL AND enquiry_id IN (' . implode(',', array_map('intval', $ids)) . ')')->rowCount();
    }

    /** Enquiries longer than 30 days in the trash are deleted with their attachments (job trash, with pages, news and collection items). */
    public static function emptyTrash(\Talea\Core\Db $db): int
    {
        self::deleteAttachments($db->all('SELECT data FROM {enquiries} WHERE deleted_at < NOW() - INTERVAL 30 DAY'));

        return $db->run('DELETE FROM {enquiries} WHERE deleted_at < NOW() - INTERVAL 30 DAY')->rowCount();
    }

    /**
     * A personal data request (2.14, Core\PersonalData): everything the site keeps about one e-mail address, as a file for
     * the person or erased. Administrators only – it reaches subscribers and queues beyond the enquiries.
     */
    protected function actionPersonal(): Response
    {
        if (!$this->app->auth()->isAdmin()) {
            return $this->error('Only an administrator can handle personal data requests.', 403);
        }
        $email = \Talea\Core\PersonalData::normalise($this->request->isPost() ? $this->request->post('email') : '');
        $do = $this->request->isPost() ? $this->request->post('bulk') : '';
        if ($email !== null && $do === 'export') {
            return new Response(\Talea\Core\PersonalData::export($this->app, $email), 200, ['Content-Type' => 'application/json; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="personal-data-' . date('Y-m-d') . '.json"']);
        }
        if ($email !== null && $do === 'erase') {
            if (!$this->request->postBool('confirmed_at')) {
                return $this->back('Tick that you want to erase the data.', 'personal', [], 'error');
            }
            $result = \Talea\Core\PersonalData::erase($this->app, $email);
            $message = t('Erased: %d enquiries, %d subscriptions, %d e-mails in the queue, %d testimonial requests.', $result['erased']['enquiries'], $result['erased']['subscriber'], $result['erased']['mail'], $result['erased']['testimonials']);
            if ($result['kept_testimonials'] !== []) {
                $message .= ' ' . t('A testimonial the person sent stays in References – remove it there if they ask.');
            }
            $message .= ' ' . \Talea\Core\PersonalData::keptText($result['backups_kept_days']);

            return $this->back($message, 'personal');
        }
        if ($this->request->isPost() && $email === null) {
            return $this->back('Enter a valid e-mail address.', 'personal', [], 'error');
        }

        return $this->view('personal', t('Personal data request'), ['email' => $email ?? '', 'found' => $email !== null ? \Talea\Core\PersonalData::find($this->db, $email) : null]);
    }

    /** Rows per keyset-paginated batch when streaming CSV exports. */
    private const int CSV_CHUNK = 500;

    /** All enquiries (not those in the trash) to CSV (UTF-8 with BOM, semicolon – opens directly in Excel). */
    protected function actionCsv(): Response
    {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, [t('Number'), t('Date'), t('Form'), t('Status'), t('Email'), t('Page'), t('Campaign'), t('Content'), t('Answers by technical name')], ';', '"', '');
        $after = 0;
        do {
            $rows = $this->db->all(
                'SELECT enquiry_id, created_at, form, status, email, page, campaign, data FROM {enquiries} WHERE deleted_at IS NULL AND enquiry_id > ? ORDER BY enquiry_id LIMIT ' . self::CSV_CHUNK,
                [$after],
            );
            foreach ($rows as $p) {
                $after = (int) $p['enquiry_id'];
                $answers = json_decode((string) $p['data'], true) ?: [];
                $content = implode("\n", array_map(fn (array $d): string => $d[0] . ': ' . $d[1], $answers));
                $byName = []; // the technical name of a field and its answer, for a machine reading the file
                foreach ($answers as $d) {
                    if ((string) ($d['name'] ?? '') !== '') {
                        $byName[(string) $d['name']] = (string) $d[1];
                    }
                }
                // a cell starting with = + - @ would run as a formula in a spreadsheet
                $row = array_map(fn (string $v): string => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v,
                    [(string) $p['enquiry_id'], (string) $p['created_at'], (string) $p['form'], t(self::STATUSES[(int) $p['status']] ?? ''), (string) $p['email'], (string) $p['page'], \Talea\Front\Forms::campaignText((string) ($p['campaign'] ?? '')), $content,
                        $byName === [] ? '' : (string) json_encode($byName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
                fputcsv($f, $row, ';', '"', '');
            }
        } while (count($rows) === self::CSV_CHUNK);
        rewind($f);
        $csv = (string) stream_get_contents($f);
        fclose($f);
        \Talea\Admin\ChangeLog::write($this->app, 'enquiries', 'export CSV', '');

        return new Response($csv, 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="enquiries-' . date('Y-m-d') . '.csv"']);
    }

    /**
     * Enquiries older than the set number of months: deleted including attachments, or – with enquiries_expiry = anonymise
     * (2.14) – kept as rows without the person for statistics (Core\Privacy). Also called by the background cleanup (Core\Notifications).
     */
    public static function deleteExpired(\Talea\Core\App $app): void
    {
        $db = $app->db();
        $siteSettings = $app->settings();
        $months = $siteSettings->int('enquiries_months');
        if ($months <= 0) {
            return;
        }
        // personal links: an unused one is gone with its expiry; a used one keeps the consent it recorded, without the address
        $db->run('DELETE FROM {form_links} WHERE used_at IS NULL AND expires_at < NOW() - INTERVAL ? MONTH', [$months]);
        $db->run("UPDATE {form_links} SET email = '' WHERE used_at IS NOT NULL AND email <> '' AND used_at < NOW() - INTERVAL ? MONTH", [$months]);
        if ($siteSettings->get('enquiries_expiry') === 'anonymise') {
            \Talea\Core\Privacy::anonymise($db, array_map('intval', array_column($db->all('SELECT enquiry_id FROM {enquiries} WHERE anonymised_at IS NULL AND created_at < NOW() - INTERVAL ? MONTH', [$months]), 'enquiry_id')));

            return;
        }
        $seats = \Talea\Core\Registrations::heldItems($db, array_column($db->all('SELECT enquiry_id FROM {enquiries} WHERE created_at < NOW() - INTERVAL ? MONTH', [$months]), 'enquiry_id'));
        self::deleteAttachments($db->all('SELECT data FROM {enquiries} WHERE created_at < NOW() - INTERVAL ? MONTH', [$months]));
        $db->run('DELETE FROM {enquiries} WHERE created_at < NOW() - INTERVAL ? MONTH', [$months]);
        \Talea\Core\Registrations::refill($app, $seats);
    }

    /** Blanks everything about the person in one enquiry and keeps the row (2.14, Core\Privacy). */
    protected function actionAnonymise(): Response
    {
        $idp = $this->idParam('enquiry_id');
        if ($this->request->isPost() && \Talea\Core\Privacy::anonymise($this->db, [$idp]) > 0) {
            \Talea\Admin\ChangeLog::write($this->app, 'enquiries', 'anonymise', '');
        }

        return $this->back('The enquiry was anonymised – the row stays for statistics without the person.', 'detail', ['id' => $this->publicId($idp)]);
    }
}
