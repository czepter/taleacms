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
 * MCP tools: enquiries and pop-ups (one method per tool, see Mcp\Catalog). Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait EnquiryAndPopupTools
{
    /** list_enquiries */
    private function toolListEnquiries(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $siteSettings = $this->app->settings();

        if (!\Talea\Core\Extensions::isEnabled($siteSettings, 'enquiries') || !$auth->hasModule('enquiries')) {
            throw new \DomainException('Only users with access to Enquiries can read them (the Forms and enquiries extension must be on).');
        }
        $whereParts = ['deleted_at IS NULL']; // the trash is in list_trash
        $params = [];
        $statuses = \Talea\Core\EnquiryStatus::NAMES;
        if (($a['status'] ?? '') === 'open') {
            $whereParts[] = 'status <> 2'; // new, read and waiting for the customer
        } elseif (isset($statuses[$a['status'] ?? ''])) {
            $whereParts[] = 'status = ?';
            $params[] = $statuses[$a['status']];
        }
        if (($a['search'] ?? '') !== '') {
            $whereParts[] = '(' . $db->dialect()->likeInsensitive('email') . ' OR ' . $db->dialect()->likeInsensitive('data') . ')';
            $search = '%' . addcslashes((string) $a['search'], '%_\\') . '%';
            array_push($params, $search, $search);
        }
        // the kind from triage (2.12): unsorted = not sorted yet; without a kind spam is left out
        $kind = (string) ($a['category'] ?? '');
        if ($kind === 'unsorted') {
            $whereParts[] = "category = ''";
        } elseif (isset(\Talea\Core\Triage::kinds($this->app->settings())[$kind])) {
            $whereParts[] = 'category = ?';
            $params[] = $kind;
        } else {
            $whereParts[] = "category <> 'spam'";
        }
        $limit = max(1, min(50, (int) ($a['limit'] ?? 20)));
        $statusNames = array_flip($statuses);

        // about (2.12): what the form was about – the collection item, page or pop-up it was on (Front\EnquiryTopic)
        return array_map(fn (array $p): array => ['id' => (int) $p['enquiry_id'], 'date' => substr((string) $p['created_at'], 0, 16), 'form' => $p['form'], 'page' => $p['page'], 'about' => $p['topic'] !== '' ? $p['topic'] : null,
            'campaign' => \Talea\Front\Forms::campaignText((string) $p['campaign']), 'first_page' => $p['landing_page'] !== '' ? $p['landing_page'] : null, 'came_from' => $p['referrer'] !== '' ? $p['referrer'] : null, 'email' => $p['email'], 'status' => $statusNames[(int) $p['status']] ?? '',
            'fields' => array_map(fn (array $d): array => ['label' => $d[0], 'value' => $d[1], 'name' => (string) ($d['name'] ?? '')], json_decode((string) $p['data'], true) ?: [])]
            + ((int) $p['status'] === \Talea\Core\EnquiryStatus::WAITING ? ['waiting_days' => \Talea\Core\EnquiryStatus::days($p['waiting_since'])] : [])
            + ($p['category'] !== '' ? ['category' => $p['category'], 'priority' => \Talea\Core\Triage::PRIORITIES[(int) $p['priority']] ?? null,
                'draft_reply' => $p['suggested_reply'] ?: null, 'triaged_by' => in_array($p['triaged_by'], ['claude', 'assistant', 'rule'], true) ? $p['triaged_by'] : 'person'] : [])
            + \Talea\Mcp\Untrusted::mark([...['page', 'campaign', 'first_page', 'came_from', 'email', 'fields'], ...($p['category'] !== '' && $p['suggested_reply'] ? ['draft_reply'] : [])]), // a draft reply was written from the visitor's text
            $db->all('SELECT enquiry_id, created_at, form, page, topic, landing_page, referrer, campaign, email, status, waiting_since, category, priority, suggested_reply, triaged_by, data FROM {enquiries} WHERE ' . implode(' AND ', $whereParts) . ' ORDER BY enquiry_id DESC LIMIT ' . $limit, $params));
    }

    /** update_enquiry and delete_enquiry */
    private function toolUpdateEnquiry(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $id = (int) ($a['id'] ?? 0);
        $need = function (bool $allowed, string $message): void {
            if (!$allowed) {
                throw new \DomainException($message);
            }
        };

        $need($auth->hasModule('enquiries'), 'Enquiries can be changed only by users with the Enquiries section.');
        $enquiry = $db->one('SELECT enquiry_id, data FROM {enquiries} WHERE enquiry_id = ? AND deleted_at IS NULL', [$id]) ?? throw new \InvalidArgumentException('The enquiry does not exist or is in the trash. Use list_enquiries (list_trash and restore_from_trash for the trash).');
        if ($name === 'delete_enquiry') {
            \Talea\Admin\Modules\Enquiries::trashAndSync($this->app, [$id]);

            return ['trashed' => $id, 'restore' => 'restore_from_trash with type enquiry within 30 days'];
        }
        // a drafts-only connection (3.2) only suggests the triage – the status and the internal note are a person's
        if ($auth->draftsOnly() && (isset($a['status']) || isset($a['note']))) {
            throw new \DomainException('This connection can only save drafts: for an enquiry that is its triage – category, priority and draft_reply – as a suggestion a person checks. '
                . 'The status and the internal note are set by a person (or a connection with full access); put what you would change into the note of the request or the summary of the run.');
        }
        $changes = [];
        if (isset($a['status'])) {
            $status = \Talea\Core\EnquiryStatus::NAMES[(string) $a['status']] ?? throw new \InvalidArgumentException('status must be new, read, waiting or resolved.');
            \Talea\Core\EnquiryStatus::set($db, [$id], $status); // waiting remembers the day; any other state ends it
            $changes['status'] = $status;
        }
        if (isset($a['note'])) {
            $db->update('enquiries', ['note' => mb_substr(trim((string) $a['note']), 0, 5000)], ['enquiry_id' => $id]);
            $changes['note'] = true;
        }
        if (isset($a['category']) || isset($a['priority']) || isset($a['draft_reply'])) {
            $kinds = array_keys(\Talea\Core\Triage::kinds($this->app->settings()));
            $triage = \Talea\Core\Triage::clean($a['category'] ?? null, isset($a['priority']) ? ['high' => 3, 'normal' => 2, 'low' => 1][(string) $a['priority']] ?? 0 : null, $a['draft_reply'] ?? null, $kinds);
            if (isset($a['category']) && $triage['category'] === null) {
                throw new \InvalidArgumentException('category must be one of: ' . implode(', ', $kinds) . '.');
            }
            if ($triage['category'] === 'spam' && $this->app->auth()->draftsOnly()
                && in_array((string) $db->value('SELECT seat_state FROM {enquiries} WHERE enquiry_id = ?', [$id]), ['confirmed', 'waiting', 'waitlisted'], true)) {
                throw new \DomainException('A person decides on a course registration.');
            }
            $before = \Talea\Core\Triage::categories($db, [$id]);
            if (\Talea\Core\Triage::save($db, $id, $triage, 'claude')) {
                $changes['triage'] = true;
                \Talea\Core\Triage::afterCategories($this->app, $before);
            } else {
                return ['id' => $id, 'changed' => array_keys($changes), 'note' => 'A person sorted this enquiry already – their triage stays.'];
            }
        }

        return ['id' => $id, 'changed' => array_keys($changes)];
    }

    /** list_saved_replies (#364): read-only, Claude never writes them */
    private function toolListSavedReplies(string $name, array $a): mixed
    {
        $s = $this->app->settings();
        if (!\Talea\Core\Extensions::isEnabled($s, 'enquiries') || !$this->app->auth()->hasModule('enquiries')) {
            throw new \DomainException('Saved replies can be read only by users with access to Enquiries (the Forms and enquiries extension must be on).');
        }
        $default = Language::defaults($s);
        $wanted = (string) ($a['language'] ?? '');
        $out = [];
        foreach (\Talea\Core\SavedReplies::languages($s) as $column) {
            $code = $column === '' ? $default : $column;
            if ($wanted !== '' && $wanted !== $code) {
                continue;
            }
            foreach (\Talea\Core\SavedReplies::all($this->app->db(), $column) as $reply) {
                $out[] = ['id' => (string) $reply['public_id'], 'language' => $code, 'name' => (string) $reply['name'], 'text' => (string) $reply['body']];
            }
        }

        return ['replies' => $out, 'placeholders' => array_map(static fn (string $key): string => '{' . $key . '}', array_keys(\Talea\Core\SavedReplies::PLACEHOLDERS)),
            'note' => 'Read-only. Use a reply as the base of draft_reply in update_enquiry: replace {name} with the customer\'s name, {topic} with what the form was about and {company} with the company name. Only a person changes the saved replies (Enquiries → Saved replies).'];
    }

    /** create_form_link (2.12) */
    private function toolCreateFormLink(string $name, array $a): mixed
    {
        if (!$this->app->auth()->hasModule('enquiries')) {
            throw new \DomainException('Enquiries can be changed only by users with the Enquiries section.');
        }
        $db = $this->app->db();
        $form = (int) ($a['form'] ?? 0) > 0 ? \Talea\Builder\FormRecords::byId($db, (int) $a['form']) : \Talea\Core\Testimonials::form($this->app);
        if ($form === null) {
            throw new \InvalidArgumentException('form: no such form. list_forms in Enquiries → Forms shows them; without it the testimonial form is used.');
        }
        $content = \Talea\Core\FormLinks::content($form);
        if (($content['access'] ?? 'open') !== 'link') {
            throw new \DomainException('This form is open to everyone. Set its access to “personal links” first, or place it on a page.');
        }
        foreach (['prefill', 'fixed'] as $key) {
            if (isset($a[$key]) && !is_array($a[$key])) {
                throw new \InvalidArgumentException($key . ' must be an object {"<field>": "value"}.');
            }
        }
        $result = \Talea\Core\FormLinks::create($this->app, $form, (int) ($a['id'] ?? 0), !empty($a['send']), (string) ($a['label'] ?? ''), (string) ($a['email'] ?? ''),
            (array) ($a['prefill'] ?? []), (array) ($a['fixed'] ?? []), (int) ($a['item'] ?? 0));
        $result['prefill'] = $this->formLinkPrefill($content, $result['prefill']);

        return $result + ['next' => ($result['sent'] ? 'The person got the link by e-mail.' : 'Pass the link on (it works once).')
            . ((int) ($a['item'] ?? 0) > 0 ? ' Their answer waits as a hidden draft next to the item: review_form_answer compares it and applies it when the user approves.' : ' What the person sends waits as a hidden draft (or an enquiry, as the form says).')];
    }

    /** list_form_links */
    private function toolListFormLinks(string $name, array $a): mixed
    {
        if (!$this->app->auth()->hasModule('enquiries')) {
            throw new \DomainException('Personal links can be read only by users with the Enquiries section.');
        }
        $db = $this->app->db();
        $rows = match (true) {
            (int) ($a['item'] ?? 0) > 0 => \Talea\Core\FormLinks::ofItem($db, (int) $a['item']),
            (int) ($a['form'] ?? 0) > 0 => \Talea\Core\FormLinks::ofForm($db, (int) $a['form']),
            default => $db->all('SELECT * FROM {form_links} ORDER BY id DESC LIMIT 100'),
        };
        if ($rows === []) {
            return ['links' => []];
        }
        $forms = [];
        $formContents = [];
        $formIds = array_values(array_unique(array_filter(array_map(static fn (array $l): int => (int) $l['form_id'], $rows), static fn (int $id): bool => $id > 0)));
        foreach (array_chunk($formIds, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            foreach ($db->all('SELECT form_id, public_id, name, build FROM {forms} WHERE form_id IN (' . $placeholders . ')', $chunk) as $formRow) {
                $fid = (int) $formRow['form_id'];
                $forms[$fid] = $formRow;
                $formContents[$fid] = \Talea\Core\FormLinks::content($formRow);
            }
        }
        $itemIds = [];
        foreach ($rows as $l) {
            if (!empty($l['item_id'])) {
                $itemIds[] = (int) $l['item_id'];
            }
            if (!empty($l['target_item_id'])) {
                $itemIds[] = (int) $l['target_item_id'];
            }
        }
        $db->preloadPublicIds('collection_items', $itemIds);

        return ['links' => array_map(function (array $l) use ($db, $forms, $formContents): array {
            $fid = (int) $l['form_id'];
            $form = $forms[$fid] ?? null;
            $drafts = \Talea\Core\FormLinks::drafts($l);
            $latestDraft = $drafts === [] ? [] : (array) $drafts[count($drafts) - 1]['values'];

            return ['id' => (string) $l['public_id'], 'form' => $form !== null ? (string) $form['public_id'] : '', 'form_name' => $form !== null ? (string) $form['name'] : '',
                'label' => (string) $l['label'], 'status' => \Talea\Core\FormLinks::status($l), 'created' => substr((string) $l['created_at'], 0, 16), 'expires' => substr((string) $l['expires_at'], 0, 16),
                'answered' => $l['used_at'] !== null ? substr((string) $l['used_at'], 0, 16) : null,
                'prefill' => $form !== null ? $this->formLinkPrefill($formContents[$fid], $latestDraft) : [],
                'drafts' => array_map(static fn (array $d): array => ['at' => substr((string) $d['at'], 0, 16), 'by' => (string) ($d['by'] ?? 'site')], $drafts),
                'fixed' => \Talea\Core\FormLinks::fixed($l),
                'answer_item' => !empty($l['item_id']) ? $db->publicId('collection_items', (int) $l['item_id']) : null,
                'reviews' => !empty($l['target_item_id']) ? $db->publicId('collection_items', (int) $l['target_item_id']) : null,
                'answer_state' => in_array((string) $l['state'], ['waiting', 'applied', 'discarded'], true) ? (string) $l['state'] : null]
                // a draft a visitor saved on the link holds what they typed
                + (in_array('person', array_column($drafts, 'by'), true) ? \Talea\Mcp\Untrusted::mark(['prefill']) : []);
        }, $rows)];
    }

    /** update_form_link */
    private function toolUpdateFormLink(string $name, array $a): mixed
    {
        if (!$this->app->auth()->hasModule('enquiries')) {
            throw new \DomainException('Personal links can be changed only by users with the Enquiries section.');
        }
        $db = $this->app->db();
        $link = $db->one('SELECT * FROM {form_links} WHERE id = ?', [(int) ($a['id'] ?? 0)]) ?? throw new \InvalidArgumentException('The link does not exist. Use list_form_links.');
        if (!empty($a['revoke'])) {
            if (!\Talea\Core\FormLinks::revoke($this->app, $link)) {
                throw new \DomainException('The link was used or revoked already.');
            }

            return ['id' => $db->publicId('form_links', (int) $link['id']), 'status' => 'revoked'];
        }
        foreach (['prefill', 'fixed'] as $key) {
            if (isset($a[$key]) && !is_array($a[$key])) {
                throw new \InvalidArgumentException($key . ' must be an object {"<field>": "value"}.');
            }
        }
        \Talea\Core\FormLinks::update($this->app, $link, isset($a['prefill']) ? (array) $a['prefill'] : null, max(0, (int) ($a['extend_days'] ?? 0)),
            isset($a['label']) ? (string) $a['label'] : null, isset($a['fixed']) ? (array) $a['fixed'] : null);
        $link = (array) $db->one('SELECT * FROM {form_links} WHERE id = ?', [(int) $link['id']]);
        $form = \Talea\Builder\FormRecords::byId($db, (int) $link['form_id']);

        return ['id' => $db->publicId('form_links', (int) $link['id']), 'status' => \Talea\Core\FormLinks::status($link), 'expires' => substr((string) $link['expires_at'], 0, 16), 'label' => (string) $link['label'],
            'prefill' => $form !== null ? $this->formLinkPrefill(\Talea\Core\FormLinks::content($form), \Talea\Core\FormLinks::draft($link)) : [], 'fixed' => \Talea\Core\FormLinks::fixed($link)];
    }

    /** review_form_answer */
    private function toolReviewFormAnswer(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        if (!$auth->hasModule('enquiries') || !$auth->hasModule('collections')) {
            throw new \DomainException('Answers to a reviewed item are handled by users with the Enquiries and Collections sections.');
        }
        $db = $this->app->db();
        $link = $db->one('SELECT * FROM {form_links} WHERE id = ?', [(int) ($a['id'] ?? 0)]) ?? throw new \InvalidArgumentException('The link does not exist. Use list_form_links.');
        $decision = (string) ($a['decision'] ?? '');
        if ($decision === '') {
            $compare = \Talea\Core\FormLinks::comparison($db, $link);

            return ['item' => (string) $compare['original']['public_id'], 'answer_item' => (string) $compare['draft']['public_id'], 'fields' => $compare['rows'],
                'next' => 'Show the user what changed. review_form_answer with decision apply (when they approve) or discard.'] + \Talea\Mcp\Untrusted::mark(['fields']);
        }
        if ($auth->draftsOnly()) {
            throw new \DomainException('A connection limited to drafts cannot change a published item. The user applies the answer in Collections.');
        }
        match ($decision) {
            'apply' => \Talea\Core\FormLinks::apply($this->app, $link),
            'discard' => \Talea\Core\FormLinks::discard($this->app, $link),
            default => throw new \InvalidArgumentException('decision must be apply or discard.'),
        };

        return ['id' => $db->publicId('form_links', (int) $link['id']), 'answer_state' => $decision === 'apply' ? 'applied' : 'discarded', 'item' => $db->publicId('collection_items', (int) $link['target_item_id'])];
    }

    /** A link's suggested answers named by field label (as the person sees them). @param array<string, mixed> $content @param array<string, mixed> $prefill @return array<string, mixed> */
    private function formLinkPrefill(array $content, array $prefill): array
    {
        $out = [];
        foreach ((array) ($content['fields'] ?? []) as $f) {
            if (isset($prefill[(string) ($f['key'] ?? '')])) {
                $out[(string) $f['label']] = $prefill[(string) $f['key']];
            }
        }

        return $out;
    }

    /** find_personal_data (2.14): counts and enquiry IDs for one address, never the content */
    private function toolFindPersonalData(string $name, array $a): mixed
    {
        $email = $this->personalDataEmail($a);
        $found = \Talea\Core\PersonalData::find($this->app->db(), $email);

        return ['email' => $email, 'found' => \Talea\Core\PersonalData::counts($found), 'enquiry_ids' => array_map('intval', array_column($found['enquiries'], 'enquiry_id')),
            'next' => 'Tell the user what was found. The file for the person: Enquiries → Personal data request in the administration. Erase only when the user asks: erase_personal_data.'];
    }

    /** erase_personal_data (2.14) */
    private function toolErasePersonalData(string $name, array $a): mixed
    {
        $email = $this->personalDataEmail($a);
        if (($a['confirm'] ?? false) !== true) {
            throw new \InvalidArgumentException('Erasing needs confirm=true – only when the user asked for it.');
        }
        $result = \Talea\Core\PersonalData::erase($this->app, $email);

        $note = $result['kept_testimonials'] !== [] ? 'Published testimonials of the person stay (collection items ' . implode(', ', $result['kept_testimonials']) . ') – ask the user whether to remove them too. ' : '';

        $kept = $result['backups_kept_days'] === 0 ? 'indefinitely (the copies kept off site are never deleted: backups_kept_days is 0)' : 'for up to ' . $result['backups_kept_days'] . ' days';

        return $result + ['note' => $note . 'Backups made before may still hold the data ' . $kept . '; a restore of such a backup erases the person again.'];
    }

    private function personalDataEmail(array $a): string
    {
        if (!$this->app->auth()->isAdmin()) {
            throw new \DomainException('Personal data requests are handled only by administrators.');
        }
        $email = \Talea\Core\PersonalData::normalise(is_string($a['email'] ?? null) ? $a['email'] : '');
        if ($email === null) {
            throw new \InvalidArgumentException('email must be a valid e-mail address.');
        }

        return $email;
    }

    /** triage_enquiries (2.12): the unsorted enquiries as text to sort */
    private function toolTriageEnquiries(string $name, array $a): mixed
    {
        if (!\Talea\Core\Extensions::isEnabled($this->app->settings(), 'enquiries') || !$this->app->auth()->hasModule('enquiries')) {
            throw new \DomainException('Enquiries can be read only by users with the Enquiries section.');
        }
        $limit = max(1, min(20, (int) ($a['limit'] ?? 10)));
        $rows = $this->app->db()->all("SELECT * FROM {enquiries} WHERE category = '' AND deleted_at IS NULL ORDER BY enquiry_id DESC LIMIT " . $limit);

        return ['enquiries' => array_map(fn (array $p): array => ['id' => (int) $p['enquiry_id'], 'date' => substr((string) $p['created_at'], 0, 16), 'text' => \Talea\Core\Triage::text($p)] + \Talea\Mcp\Untrusted::mark(['text']), $rows),
            // the site's kinds (Settings → Enquiries): the key to save and how to recognise each
            'categories' => array_map(fn (string $key, string $what): array => ['key' => $key, 'means' => $what], array_keys($descriptions = \Talea\Core\Triage::descriptions($this->app->settings())), $descriptions),
            'priorities' => ['high', 'normal', 'low'],
            'next' => $rows === [] ? 'Every enquiry is sorted.' : 'For each: update_enquiry {id, category, priority, draft_reply}. Spam gets no reply. Never promise prices, dates or facts the site does not state; the user checks and sends every reply.'];
    }

    /** delete_enquiry: the same as update_enquiry */
    private function toolDeleteEnquiry(string $name, array $a): mixed
    {
        return $this->toolUpdateEnquiry($name, $a);
    }

    /** list_popups */
    private function toolListPopups(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $adminOnly = function () use ($auth): void {
            if (!$auth->isAdmin()) {
                throw new \DomainException('Only the site administrator can use this tool.');
            }
        };

        $adminOnly();

        return array_map($this->popup(...), \Talea\Builder\Popups::all($db));
    }

    /** save_popup */
    private function toolSavePopup(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $adminOnly = function () use ($auth): void {
            if (!$auth->isAdmin()) {
                throw new \DomainException('Only the site administrator can use this tool.');
            }
        };

        $adminOnly();

        return $this->popup($this->savePopup($a), true);
    }

    /** delete_popup */
    private function toolDeletePopup(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $id = (int) ($a['id'] ?? 0);
        $need = function (bool $allowed, string $message): void {
            if (!$allowed) {
                throw new \DomainException($message);
            }
        };

        $need($auth->isAdmin(), 'Pop-ups can be deleted only by an administrator.');
        $need($db->delete('popups', ['popup_id' => $id]) > 0, 'The pop-up does not exist. Use list_popups.');
        \Talea\Front\Cache::clear();

        return ['deleted' => $id];
    }
}
