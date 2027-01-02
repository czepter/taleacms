<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Admin\Modules\Media;
use Talea\Admin\Modules\Categories;
use Talea\Admin\Modules\Collections as CollectionsModule;
use Talea\Admin\Modules\Pages;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Core\Whitespace;
use Talea\Core\Notices;
use Talea\Front\SiteIdentity;
use Talea\Builder\SiteParts;
use Talea\Builder\DesignSystem;
use Talea\Builder\Library;
use Talea\Builder\Collections;
use Talea\Builder\Publisher;
use Talea\Builder\Build;
use Talea\Builder\HtmlConverter;

/**
 * MCP tools: collections (one method per tool, see Mcp\Catalog). Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait CollectionTools
{
    /**
     * Collection field types as the tools name them (choice) and as the collections store them (radio).
     *
     * @param array<int, mixed> $fields
     * @return array<int, mixed>
     */
    private static function fieldTypes(array $fields, bool $forStorage): array
    {
        [$from, $to] = $forStorage ? ['choice', 'radio'] : ['radio', 'choice'];

        return array_map(fn (mixed $f): mixed => is_array($f) && ($f['type'] ?? null) === $from ? array_replace($f, ['type' => $to]) : $f, $fields);
    }

    /** list_collections */
    private function toolListCollections(string $name, array $a): mixed
    {
        $db = $this->app->db();
        $collections = Collections::meta($db);
        $counts = $collections === [] ? [] : array_map('intval', $db->pairs('SELECT collection_id, COUNT(*) AS n FROM {collection_items} WHERE deleted_at IS NULL GROUP BY collection_id'));

        return array_map(fn (array $k): array => ['collection' => $k['slug'], 'id' => (string) ($k['public_id'] ?? ''), 'name' => $k['name'], 'item_pages' => (bool) $k['detail'], 'admin_menu' => (bool) $k['admin_menu'], 'redirect_hidden_to' => (string) ($k['hidden_redirect'] ?? ''), 'fields' => self::fieldTypes($k['fields'], false),
            'preset' => (string) ($k['preset'] ?? ''),
            'items' => $counts[(int) $k['collection_id']] ?? 0]
            + (($sd = \Talea\Builder\CollectionSchema::of($k)) !== null ? ['structured_data' => ['type' => $sd['type'], 'fields' => $sd['fields'], 'currency' => $sd['currency']]] : []), $collections);
    }

    /** list_collection_presets (2.11) */
    private function toolListCollectionPresets(string $name, array $a): mixed
    {
        $existing = $this->app->db()->pairs("SELECT preset, slug FROM {collections} WHERE preset <> '' ORDER BY collection_id DESC");

        return ['presets' => array_map(fn (array $p): array => $p + ['existing_collection' => $existing[$p['preset']] ?? ''], \Talea\Builder\Presets::describe($this->app->settings())),
            'next' => 'create_collection {"preset":"<key>","name":"…"} creates one; then add items with save_collection_item and put a Collection list on a page.'];
    }

    /** create_collection */
    private function toolCreateCollection(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $adminOnly = function () use ($auth): void {
            if (!$auth->isAdmin()) {
                throw new \DomainException('Only the site administrator can use this tool.');
            }
        };

        $adminOnly();
        if (($a['preset'] ?? '') !== '') {
            // a ready-made collection (2.10 people, 2.11 Builder\Presets)
            [$id, $pageId, $extraPages] = \Talea\Builder\Presets::createWithPage($this->app, (string) $a['preset'], (string) ($a['name'] ?? '')) ?? [null, null, []];
            if ($id === null) {
                throw new \InvalidArgumentException('Unknown preset – use one of: ' . implode(', ', array_keys(\Talea\Builder\Presets::available($this->app->settings()))) . ' (list_collection_presets).');
            }
            if (array_key_exists('admin_menu', $a)) {
                $db->update('collections', ['admin_menu' => empty($a['admin_menu']) ? 0 : 1], ['collection_id' => $id]);
            }
            $created = (array) Collections::byId($db, $id);
            $preset = (array) \Talea\Builder\Presets::get((string) $a['preset']);

            return ['collection' => $created['slug'], 'name' => $created['name'], 'admin_menu' => (bool) $created['admin_menu'], 'fields' => self::fieldTypes($created['fields'], false), 'redirect_hidden_to' => $created['hidden_redirect'], 'preset' => (string) $a['preset'],
                'list_page' => $pageId !== null ? ['id' => $pageId, 'path' => '/' . $created['slug'], 'visible' => false, 'note' => 'A hidden page listing the items; add an intro, then publish it with update_page visible=true when the user wants.'] : null]
                // say why there is no list page - the address is already a page
                + ($pageId === null ? ['list_page_note' => 'No list page was added: /' . $created['slug'] . ' is already taken. Add a Collection list element (type collection) to that page, or create a page at another address.'] : [])
                // further hidden list pages of the preset (2.11): a notice board's archive
                + ($extraPages !== [] ? ['more_pages' => array_map(fn (array $p): array => $p + ['visible' => false], $extraPages)] : [])
                + ['how_to_use' => (string) ($preset['claude'] ?? '')];
        }
        $collectionName = mb_substr(Whitespace::trim((string) ($a['name'] ?? '')), 0, 100);
        if ($collectionName === '') {
            throw new \InvalidArgumentException('The collection name is missing.');
        }
        $seo = $this->availableCollectionSlug((string) ($a['slug'] ?? '') !== '' ? (string) $a['slug'] : $collectionName, 0);
        $field = Collections::sanitizeFields(self::fieldTypes(is_array($a['fields'] ?? null) ? $a['fields'] : [], true));
        $redirect = Collections::cleanRedirect((string) ($a['redirect_hidden_to'] ?? ''));
        if ($redirect === null) {
            throw new \InvalidArgumentException('redirect_hidden_to must be an address on the site (/team) or https://…');
        }
        $db->insert('collections', ['name' => $collectionName, 'slug' => $seo, 'detail' => empty($a['item_pages']) ? 0 : 1, 'admin_menu' => ($a['admin_menu'] ?? true) ? 1 : 0, 'hidden_redirect' => $redirect, 'fields' => (string) json_encode($field, JSON_UNESCAPED_UNICODE), 'updated_at' => date('Y-m-d H:i:s'),
            'schema_org' => self::collectionSchema($a['structured_data'] ?? null, $field)]);

        return ['collection' => $seo, 'admin_menu' => (bool) ($a['admin_menu'] ?? true), 'fields' => self::fieldTypes($field, false)] + ($redirect !== '' ? ['redirect_hidden_to' => $redirect] : []);
    }

    /** update_collection */
    private function toolUpdateCollection(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $adminOnly = function () use ($auth): void {
            if (!$auth->isAdmin()) {
                throw new \DomainException('Only the site administrator can use this tool.');
            }
        };

        $adminOnly();
        $collection = $this->collection((string) ($a['collection'] ?? ''));
        $changes = ['updated_at' => date('Y-m-d H:i:s')];
        if (isset($a['name']) && Whitespace::trim((string) $a['name']) !== '') {
            $changes['name'] = mb_substr(Whitespace::trim((string) $a['name']), 0, 100);
        }
        if (isset($a['slug']) && trim((string) $a['slug']) !== '') {
            $changes['slug'] = $this->availableCollectionSlug((string) $a['slug'], (int) $collection['collection_id']);
        }
        if (array_key_exists('item_pages', $a)) {
            $changes['detail'] = empty($a['item_pages']) ? 0 : 1;
        }
        if (array_key_exists('admin_menu', $a)) {
            $changes['admin_menu'] = empty($a['admin_menu']) ? 0 : 1;
        }
        if (array_key_exists('redirect_hidden_to', $a)) {
            $changes['hidden_redirect'] = Collections::cleanRedirect((string) $a['redirect_hidden_to'])
                ?? throw new \InvalidArgumentException('redirect_hidden_to must be an address on the site (/team) or https://…');
        }
        if (is_array($a['fields'] ?? null)) {
            $fields = Collections::sanitizeFields(self::fieldTypes($a['fields'], true));
            if (($refused = \Talea\Core\Calendar::refuseProtected($collection, $fields)) !== null) {
                throw new \DomainException($refused);
            }
            $changes['fields'] = (string) json_encode($fields, JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('structured_data', $a)) {
            $changes['schema_org'] = self::collectionSchema($a['structured_data'], json_decode($changes['fields'] ?? '', true) ?: $collection['fields']);
        }
        \Talea\Builder\CollectionAddresses::saveCollection($this->app, $collection, $changes);
        \Talea\Front\Cache::clear();
        $newVersion = (array) $db->one('SELECT * FROM {collections} WHERE collection_id = ?', [$collection['collection_id']]);

        return ['collection' => $newVersion['slug'], 'name' => $newVersion['name'], 'item_pages' => (bool) $newVersion['detail'], 'admin_menu' => (bool) $newVersion['admin_menu'], 'redirect_hidden_to' => (string) $newVersion['hidden_redirect'], 'fields' => self::fieldTypes(json_decode((string) $newVersion['fields'], true) ?: [], false)];
    }

    /** delete_collection */
    private function toolDeleteCollection(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $need = function (bool $allowed, string $message): void {
            if (!$allowed) {
                throw new \DomainException($message);
            }
        };
        $collection = function () use ($a, $db): array {
            return \Talea\Builder\Collections::bySlug($db, (string) ($a['collection'] ?? '')) ?? throw new \InvalidArgumentException('The collection does not exist. Use list_collections.');
        };

        $need($auth->isAdmin(), 'Collections can be deleted only by an administrator.');
        $k = $collection();
        $notices = Notices::count($db, $k); // an official notice board keeps its notices for good (2.11)
        $need($notices === 0, sprintf(Notices::REFUSAL_COLLECTION, $notices));
        $items = (int) $db->value('SELECT COUNT(*) FROM {collection_items} WHERE collection_id = ?', [$k['collection_id']]);
        $templates = (int) $db->value('SELECT COUNT(*) FROM {collection_templates} WHERE collection_id = ?', [$k['collection_id']]);
        if ($items + $templates > 0) {
            $db->journal?->untracked('collections', $items . ' items and ' . $templates . ' templates were deleted for good with the collection');
        }
        $db->delete('collections', ['collection_id' => $k['collection_id']]); // items and templates go with it (foreign keys)
        \Talea\Front\Cache::clear();

        return ['deleted' => $k['slug'], 'items_deleted' => $items,
            'note' => 'The items and templates cannot be brought back, also not by undo_agent_session, which restores only the collection itself.'];
    }

    /** list_collection_items */
    private function toolListCollectionItems(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();

        $collection = $this->collection((string) ($a['collection'] ?? ''));

        // the trash is in list_trash; without the Collections section only published items (Auth::collectionItemListScope)
        $whereParts = ['collection_id = ?', 'deleted_at IS NULL' . $auth->collectionItemListScope()];
        $args = [$collection['collection_id']];
        if (isset($a['language']) && is_string($a['language'])) {
            $whereParts[] = 'language = ?';
            $args[] = $a['language'];
        }
        if (!empty($a['visible_only'])) {
            $whereParts[] = 'visible = TRUE';
        }
        if (is_string($a['search'] ?? null) && trim($a['search']) !== '') {
            $whereParts[] = '(' . $db->dialect()->likeInsensitive('name') . ' OR ' . $db->dialect()->likeInsensitive('data') . ')';
            $pattern = '%' . addcslashes(mb_substr(trim($a['search']), 0, 100), '%_\\') . '%';
            array_push($args, $pattern, $pattern);
        }
        $where = implode(' AND ', $whereParts);
        $columns = 'item_id, name, slug, data, seo_title, description, image, noindex, sort_order, visible, publish_at, valid_until, review_by, language, submitted_via, '
            . implode(', ', \Talea\Core\SeoFields::COLUMNS);
        $field = is_string($a['field'] ?? null) ? $a['field'] : '';
        $pageNumber = max(1, (int) ($a['page'] ?? 1));
        if ($field === '') {
            $total = (int) $db->value('SELECT COUNT(*) FROM {collection_items} WHERE ' . $where, $args);
            $pageRows = $db->all('SELECT ' . $columns . ' FROM {collection_items} WHERE ' . $where . ' ORDER BY sort_order, name, item_id LIMIT 50 OFFSET ?', [...$args, ($pageNumber - 1) * 50]);
        } else {
            // exact match of a field value (JSON in the database – filtered in PHP to preserve exact string semantics across engines)
            $rows = $db->all('SELECT ' . $columns . ' FROM {collection_items} WHERE ' . $where . ' ORDER BY sort_order, name, item_id LIMIT 5000', $args);
            $value = (string) ($a['value'] ?? '');
            $rows = array_values(array_filter($rows, fn (array $r): bool => (string) ((json_decode((string) $r['data'], true) ?: [])[$field] ?? '') === $value));
            $total = count($rows);
            $pageRows = array_slice($rows, ($pageNumber - 1) * 50, 50);
        }

        // an events calendar (2.11): how many registered for the next occurrence and whether registration is open – counts only
        $calendarFields = $auth->hasModule('enquiries') ? \Talea\Core\Calendar::fields($collection) : null;
        $decodedData = [];
        $courses = [];
        $courseSlugs = [];
        foreach ($pageRows as $i => $r) {
            $decodedData[$i] = json_decode((string) $r['data'], true) ?: [];
            if ($calendarFields !== null) {
                $r['data'] = $decodedData[$i];
                if (($course = \Talea\Core\Registrations::course($collection, $r)) !== null) {
                    $courses[$i] = $course;
                    if (($r['slug'] ?? '') !== '') {
                        $courseSlugs[] = (string) $r['slug'];
                    }
                }
            }
        }
        $courseCounts = $courseSlugs !== [] ? \Talea\Core\Registrations::countsMany($db, (int) $collection['collection_id'], $courseSlugs) : [];
        $now = date('Y-m-d H:i');
        $registration = function (int $i, array $r) use ($calendarFields, $collection, $db, $decodedData, $courses, $courseCounts, $now): array {
            if ($calendarFields === null) {
                return [];
            }
            $r['data'] = $decodedData[$i];
            $course = $courses[$i] ?? null;
            $counts = $course !== null ? ($courseCounts[(string) $r['slug']] ?? null) : null;
            $v = \Talea\Core\Calendar::values($db, $collection, $r, fn (string $p): string => $p, $now, $counts);
            $registered = $counts !== null
                ? $counts['taken']
                : \Talea\Core\Calendar::registered($db, $collection, $r, $calendarFields);

            return ['registration' => ['state' => $v['_registration'][0], 'registered' => $registered,
                'places_left' => $v['places_left'][0] !== '' ? (int) $v['places_left'][0] : null]
                + ($course !== null ? ['mode' => $course['mode'], 'waiting_list' => $course['waiting_list'], 'max_seats' => $course['max_seats'],
                    'taken' => $counts['taken'] ?? 0, 'waiting' => $counts['requested'] ?? 0, 'waitlisted' => $counts['waitlisted_seats'] ?? 0] : [])];
        };

        // a document library (2.11): how often each document was downloaded, and the stable address of its file
        $downloads = \Talea\Core\Documents::fileField($collection) !== null ? \Talea\Core\Documents::counts($db, (int) $collection['collection_id']) : null;
        $documentOutput = fn (array $r): array => $downloads === null ? [] : ['downloads' => ['last_30_days' => $downloads[(int) $r['item_id']][0] ?? 0, 'total' => $downloads[(int) $r['item_id']][1] ?? 0]]
            + ($collection['detail'] ? ['latest_url' => $this->app->request->origin() . $this->app->url(($r['language'] !== '' ? $r['language'] . '/' : '') . $collection['slug'] . '/' . $r['slug'] . '/latest')] : []);

        $items = [];
        foreach ($pageRows as $i => $r) {
            $items[] = ['id' => (int) $r['item_id'], 'name' => $r['name'], 'slug' => $r['slug'], 'order' => (int) $r['sort_order'], 'visible' => (bool) $r['visible'],
                'language' => $r['language'], 'values' => $decodedData[$i] !== [] ? $decodedData[$i] : new \stdClass()]
                + array_filter(['seo_title' => $r['seo_title'], 'description' => $r['description'], 'image' => $r['image'], 'noindex' => (bool) $r['noindex'], 'publish_at' => $r['publish_at']]) + \Talea\Core\SeoFields::output($r) + self::validityOutput($r) + $registration($i, $r) + $documentOutput($r)
                + ($r['submitted_via'] !== null ? \Talea\Mcp\Untrusted::mark(['name', 'values']) : []);
        }

        return ['total' => $total, 'page' => $pageNumber, 'pages' => max(1, (int) ceil($total / 50)), 'items' => $items];
    }

    /** save_collection_item */
    private function toolSaveCollectionItem(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $siteSettings = $this->app->settings();

        if (!$auth->hasModule('collections')) {
            throw new \DomainException('Only editors and administrators can change collections.');
        }
        $collection = $this->collection((string) ($a['collection'] ?? ''));
        $previous = isset($a['id']) ? $db->one('SELECT * FROM {collection_items} WHERE item_id = ? AND collection_id = ?', [(int) $a['id'], $collection['collection_id']]) : null;
        if (isset($a['id']) && $previous === null) {
            throw new \InvalidArgumentException('The item is not in the collection. Use list_collection_items.');
        }
        if ($previous !== null && $previous['deleted_at'] !== null) {
            // saving would put it back on the site while it still waits in the trash to be deleted
            throw new \InvalidArgumentException('The item is in the trash. Bring it back with restore_from_trash first.');
        }
        // a drafts-only connection (3.2) and an account whose role does not publish (an author) create hidden items and change hidden ones –
        // what visitors see stays a person's call
        $hiddenOnly = !$auth->canPublish();
        if ($hiddenOnly) {
            $who = $auth->draftsOnly() ? 'This connection' : 'This account (its role does not publish)';
            $proposeInstead = $auth->draftsOnly()
                ? ' Write the change you propose (the item and its values) into the note of the request or the summary of the run for a person to apply – or the user connects an AI tool with full access.'
                : ' Write the change you propose (the item and its values) into the note of the request for an editor or an administrator to apply.';
            if (($refusal = CollectionsModule::publishedRefusal($auth, $previous)) !== null) {
                throw new \DomainException($who . ' can only save drafts, and this item is on the site (or scheduled to be published), so it cannot be changed here.' . ($auth->draftsOnly() ? '' : ' ' . $refusal) . $proposeInstead);
            }
            if ($previous !== null && !empty($a['visible'])) {
                throw new \DomainException($who . ' can only save drafts: it cannot make an item visible.' . $proposeInstead);
            }
            if (is_string($a['publish_at'] ?? null) && trim($a['publish_at']) !== '') {
                throw new \DomainException($who . ' can only save drafts: it cannot schedule an item to be published.' . $proposeInstead);
            }
            unset($a['visible'], $a['publish_at']); // a new item stays hidden whatever visible says; a blank date means none
        }
        // on update the name is optional – the current one stays
        $itemName = mb_substr(Whitespace::trim((string) ($a['name'] ?? $previous['name'] ?? '')), 0, 200);
        if ($itemName === '') {
            throw new \InvalidArgumentException('The item needs a name.');
        }
        if (isset($a['values']) && !is_array($a['values'])) {
            throw new \InvalidArgumentException('The data parameter must be an object {"key":"value"} with the collection fields.');
        }
        $errors = [];
        $data = Collections::sanitizeData($collection['fields'], (is_array($a['values'] ?? null) ? $a['values'] : []) + (json_decode((string) ($previous['data'] ?? '{}'), true) ?: []), $errors, $collection);
        if (($missing = Collections::missingRequired($collection['fields'], $data)) !== []) {
            throw new \InvalidArgumentException('These required fields are empty: ' . implode(', ', $missing) . ' – send them in "values".');
        }
        $url = trim((string) ($a['slug'] ?? ''));
        $seo = $url !== '' ? slugify($url, 150) : ($previous['slug'] ?? slugify($itemName, 150));
        if ($seo === '' || $seo === '_sample') {
            throw new \InvalidArgumentException('The item address is not valid.');
        }
        // the slug is unique within a language: an item's translation should have the same one (the language
        // switcher and hreflang find it by the slug)
        $itemLanguage = array_key_exists('language', $a) ? Language::columnForSave($siteSettings, (string) $a['language'], (string) ($previous['language'] ?? '')) : (string) ($previous['language'] ?? '');
        $seo = \Talea\Core\Slug::makeUnique($seo, fn (string $a): bool => $db->value('SELECT item_id FROM {collection_items} WHERE collection_id = ? AND language = ? AND slug = ? AND item_id <> ?', [$collection['collection_id'], $itemLanguage, $a, (int) ($previous['item_id'] ?? 0)]) !== null);
        $row = ['name' => $itemName, 'slug' => $seo, 'data' => (string) json_encode($data, JSON_UNESCAPED_UNICODE), 'updated_at' => date('Y-m-d H:i:s')]
            + (array_key_exists('language', $a) ? ['language' => $itemLanguage] : [])
            + (array_key_exists('order', $a) ? ['sort_order' => max(-9999, min(9999, (int) $a['order']))] : [])
            + (array_key_exists('visible', $a) ? ['visible' => (int) (bool) $a['visible']] : []);
        // SEO and scheduled publishing (1.9): only what was sent changes, the rest stays
        $pageKeys = ['seo_title' => 'seo_title', 'description' => 'description', 'share_image' => 'image', 'noindex' => 'noindex', 'publish_at' => 'publish_at'];
        if (array_intersect(array_keys($pageKeys), array_keys($a)) !== []) {
            $input = [];
            foreach ($pageKeys as $field => $column) {
                if (array_key_exists($field, $a)) {
                    $input[$column] = $a[$field];
                }
            }
            $fields = Collections::pageFields($input + ($previous ?? []), (bool) ($row['visible'] ?? $previous['visible'] ?? 0));
            $row = array_intersect_key($fields, $input) + $row;
            if (array_key_exists('publish_at', $a)) {
                $row['publish_at'] = $fields['publish_at'];
                $row['visible'] = $fields['visible'];
            }
        }
        if ($hiddenOnly) {
            $row['visible'] = 0; // defence in depth: no field combination makes an item public from this scope
            $row['publish_at'] = null;
        }
        $row += self::validityDates($a); // true until and review by (2.10)
        $row += \Talea\Core\SeoFields::fromInput($a);
        // a notice that is (or was) on the board cannot be hidden (2.11, Core\Notices)
        if (Notices::refusesHiding($collection, $data, (bool) ($row['visible'] ?? $previous['visible'] ?? 0))) {
            throw new \DomainException(Notices::REFUSAL_HIDE . ($hiddenOnly ? ' This connection can only save hidden drafts: give a posting date in the future, or propose the notice in the note for a person.' : ' Pass visible true, or a posting date in the future.'));
        }
        if ($previous !== null) {
            Collections::saveVersion($this->app, $previous, $row);
            \Talea\Builder\CollectionAddresses::saveItem($this->app, $collection, $previous, $row);
            $itemId = (int) $previous['item_id'];
        } else {
            $row += ['collection_id' => $collection['collection_id'], 'created_at' => date('Y-m-d H:i:s'), 'visible' => 0];
            $itemId = $db->insert('collection_items', $row);
            \Talea\Core\Slug::fromId($db, 'collection_items', $itemId); // a name with nothing to transliterate: item-<id>
        }
        \Talea\Core\SeoScore::refresh($this->app, 'item', $itemId);
        \Talea\Core\Search::indexItem($db, $itemId);
        Notices::recordSave($this->app, $collection, $previous, $row, $itemId); // the audit trail of a notice board (2.11)
        if (!$hiddenOnly && \Talea\Core\Calendar::fields($collection) !== null) {
            // a raised capacity frees seats for the waiting list (mails people); a drafts-only connection leaves that to the person who saves or publishes
            \Talea\Core\Registrations::refill($this->app, [$itemId]);
        }
        \Talea\Front\Cache::clear(); // item pages, lists, the sitemap and llms.txt show the change at once (as after a save in the admin)

        // a key the collection does not have (a typo, "name" in values instead of the parameter) would otherwise be silently dropped
        $unknownKeys = array_values(array_diff(array_keys(is_array($a['values'] ?? null) ? $a['values'] : []), array_column($collection['fields'], 'key')));

        return ['id' => $itemId, 'collection' => $collection['slug'], 'invalid_fields' => array_keys($errors)] + ($unknownKeys !== [] ? ['unknown_keys' => $unknownKeys] : []) + self::validityOutput($row)
            + ($hiddenOnly ? ['visible' => (bool) $row['visible'], 'next' => 'Saved hidden: a person reviews the item and makes it visible (Collections, or Waiting for you on the dashboard).'] : []) + [
            'url' => $collection['detail'] ? $this->app->request->origin() . $this->app->url(($itemLanguage !== '' ? $itemLanguage . '/' : '') . $collection['slug'] . '/' . $seo) : null]
            // a document (2.11): the stable address of its current file, for links and buttons
            + ($collection['detail'] && \Talea\Core\Documents::fileField($collection) !== null ? ['latest_url' => $this->app->request->origin() . $this->app->url(($itemLanguage !== '' ? $itemLanguage . '/' : '') . $collection['slug'] . '/' . $seo . '/latest')] : []);
    }

    /**
     * save_collection_items: several items of one collection, each saved by save_collection_item (the same checks, versions, cache and
     * permissions); an item that is refused does not stop the others.
     */
    private function toolSaveCollectionItems(string $name, array $a): mixed
    {
        $items = is_array($a['items'] ?? null) && array_is_list($a['items']) ? $a['items'] : throw new \InvalidArgumentException('items must be a list of items, each as save_collection_item takes it.');
        if ($items === [] || count($items) > self::COLLECTION_BATCH) {
            throw new \InvalidArgumentException('Send 1 to ' . self::COLLECTION_BATCH . ' items per call.');
        }
        $results = [];
        $saved = 0;
        foreach ($items as $n => $item) {
            if (!is_array($item)) {
                $results[] = ['index' => $n, 'error' => 'An item must be an object.'];
                continue;
            }
            try {
                $one = $this->toolSaveCollectionItem('save_collection_item', ['collection' => $a['collection'] ?? ''] + $item);
                $results[] = ['index' => $n] + (array) $one;
                $saved++;
            } catch (\InvalidArgumentException|\DomainException $e) {
                $results[] = ['index' => $n, 'error' => $e->getMessage()];
            }
        }

        return ['collection' => (string) ($a['collection'] ?? ''), 'saved' => $saved, 'failed' => count($results) - $saved, 'results' => $results];
    }

    /** delete_collection_item */
    private function toolDeleteCollectionItem(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $id = (int) ($a['id'] ?? 0);
        $need = function (bool $allowed, string $message): void {
            if (!$allowed) {
                throw new \DomainException($message);
            }
        };
        $collection = function () use ($a, $db): array {
            return \Talea\Builder\Collections::bySlug($db, (string) ($a['collection'] ?? '')) ?? throw new \InvalidArgumentException('The collection does not exist. Use list_collections.');
        };

        $need($auth->hasModule('collections'), 'Collection items can be deleted only by users with the Collections section.');
        $k = $collection();
        // the permanent archive of an official notice board (2.11, Core\Notices)
        $need(!Notices::isNotices($k), Notices::REFUSAL_DELETE . ' (save_collection_item with values {"taken_down": "YYYY-MM-DD"}; the notice then moves to the archive.)');
        $need(CollectionsModule::publishedRefusal($auth, $db->one('SELECT visible, publish_at FROM {collection_items} WHERE item_id = ? AND collection_id = ? AND deleted_at IS NULL', [$id, $k['collection_id']])) === null,
            CollectionsModule::PUBLISH_REFUSAL . ' Write the change into the note of the request for a person.');
        if (!\Talea\Admin\Modules\Collections::trashItem($db, $id, (int) $k['collection_id'])) {
            throw new \InvalidArgumentException('The item is not in this collection (or it is already in the trash). Use list_collection_items.');
        }

        return ['trashed' => $id, 'restore' => 'restore_from_trash with type collection_item within 30 days'];
    }

    /** list_item_versions and restore_item_version */
    private function toolListItemVersions(string $name, array $a): mixed
    {
        $auth = $this->app->auth();
        $db = $this->app->db();
        $id = (int) ($a['id'] ?? 0);
        $need = function (bool $allowed, string $message): void {
            if (!$allowed) {
                throw new \DomainException($message);
            }
        };
        $collection = function () use ($a, $db): array {
            return \Talea\Builder\Collections::bySlug($db, (string) ($a['collection'] ?? '')) ?? throw new \InvalidArgumentException('The collection does not exist. Use list_collections.');
        };

        $need($auth->hasModule('collections'), 'Collection items can be changed only by an editor or an administrator.');
        $k = $collection();
        $item = $db->one('SELECT * FROM {collection_items} WHERE item_id = ? AND collection_id = ? AND deleted_at IS NULL', [$id, $k['collection_id']]) ?? throw new \InvalidArgumentException('The item is not in the collection. Use list_collection_items.');
        if ($name === 'list_item_versions') {
            return ['versions' => array_map(fn (array $v): array => ['id' => (int) $v['revision_id'], 'saved' => substr((string) $v['created_at'], 0, 16), 'by' => (string) ($v['user_name'] ?? '')],
                \Talea\Builder\Publisher::listAll($db, ['part' => 'item:' . $id]))];
        }
        $need(CollectionsModule::publishedRefusal($auth, $item) === null, CollectionsModule::PUBLISH_REFUSAL . ' Write the change into the note of the request for a person.');
        $version = \Talea\Builder\Collections::loadVersion($db, $id, (int) ($a['version'] ?? 0)) ?? throw new \InvalidArgumentException('The version does not exist. Use list_item_versions.');
        if ($db->value('SELECT 1 FROM {collection_items} WHERE collection_id = ? AND language = ? AND slug = ? AND item_id <> ?', [$k['collection_id'], $item['language'], $version['slug'] ?? '', $id]) !== null) {
            unset($version['slug']); // the address is taken by another item meanwhile
        }
        \Talea\Builder\Collections::saveVersion($this->app, $item, $version);
        \Talea\Builder\CollectionAddresses::saveItem($this->app, $k, $item, $version + ['updated_at' => date('Y-m-d H:i:s')]);
        \Talea\Core\SeoScore::refresh($this->app, 'item', $id);
        Notices::recordSave($this->app, $k, $item, $version, $id);
        \Talea\Front\Cache::clear();

        return ['restored' => $id, 'name' => $version['name'] ?? $item['name']];
    }

    /** list_notice_log (2.11, Core\Notices): the append-only audit trail of an official notice board – administrators */
    private function toolListNoticeLog(string $name, array $a): mixed
    {
        if (!$this->app->auth()->isAdmin()) {
            throw new \DomainException('The notice log is read by administrators.');
        }
        $db = $this->app->db();
        $k = Collections::bySlug($db, (string) ($a['collection'] ?? '')) ?? throw new \InvalidArgumentException('The collection does not exist. Use list_collections.');
        if (!Notices::isNotices($k)) {
            throw new \InvalidArgumentException('The collection is not an official notice board (preset notices). Use list_collections.');
        }
        $entries = Notices::entries($db, (int) $k['collection_id'], isset($a['id']) ? (int) $a['id'] : null);

        return ['collection' => $k['slug'], 'count' => count($entries),
            'entries' => array_map(fn (array $r): array => ['id' => (int) $r['id'], 'item' => (int) $r['item_id'], 'name' => (string) ($r['name'] ?? ''), 'action' => (string) $r['action'],
                'at' => (string) $r['at'], 'by' => (string) $r['by'], 'fields' => $r['fields'] !== [] ? $r['fields'] : new \stdClass()], array_slice($entries, -500)),
            'note' => 'Oldest first (the last 500). fields: key => [old, new] for created and changed; {posted: date} and {taken_down: date} are written by the hourly job once each. Nothing in the log can be edited or deleted.'];
    }

    /** get_email_signature (2.10, Builder\EmailSignature): the signature of one person by the item id or slug */
    private function toolGetEmailSignature(string $name, array $a): mixed
    {
        $db = $this->app->db();
        $k = Collections::bySlug($db, (string) ($a['collection'] ?? '')) ?? throw new \InvalidArgumentException('The collection does not exist. Use list_collections.');
        $id = (int) ($a['id'] ?? 0);
        $slug = trim((string) ($a['slug'] ?? ''));
        $visible = $this->app->auth()->hasModule('collections') ? '' : ' AND visible = TRUE'; // without the Collections section only people on the site
        $item = match (true) {
            $id > 0 => $db->one('SELECT * FROM {collection_items} WHERE item_id = ? AND collection_id = ? AND deleted_at IS NULL' . $visible, [$id, $k['collection_id']]),
            $slug !== '' => $db->one('SELECT * FROM {collection_items} WHERE slug = ? AND collection_id = ? AND deleted_at IS NULL' . $visible . ' ORDER BY language LIMIT 1', [$slug, $k['collection_id']]),
            default => null,
        };
        if ($item === null) {
            throw new \InvalidArgumentException('The item is not in the collection. Give its id or slug from list_collection_items.');
        }
        $item['data'] = json_decode((string) $item['data'], true) ?: [];

        return ['name' => $item['name'], 'people_collection' => \Talea\Builder\EmailSignature::isPeople($k), 'fields' => array_filter(\Talea\Builder\EmailSignature::fields($k))]
            + \Talea\Builder\EmailSignature::forItem($this->app, $k, $item);
    }

    /** restore_item_version: the same as list_item_versions */
    private function toolRestoreItemVersion(string $name, array $a): mixed
    {
        return $this->toolListItemVersions($name, $a);
    }
}
