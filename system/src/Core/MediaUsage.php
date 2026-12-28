<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Where a file of Media is used. Media has no trash, so the clean-up and every delete ask here: a place that is not read
 * means a lost file. Every text column of the schema is a source, a source of the older versions, or named with a reason
 * in tests/Integration/MediaUsageSchemaTest.php. Computed when asked, so nothing has to track the saves.
 *
 * A source is [kind shown to people, table (alias t), key column to read in steps of ('' = all at once), SQL of the
 * place's name, columns that can name a file, condition, SQL of what counts as one place (default: the key, without a key
 * the name)]. A file is named by its path, or by the public id of its folder (a gallery shows the photos of a folder and
 * stores no path); media_id and attachments hold media numbers.
 */
final class MediaUsage
{
    private const int STEP = 200;
    private const string NEWS_TITLE = '(SELECT n.title FROM {news} n WHERE n.news_id = t.news_id)';

    /** @return list<array{0: string, 1: string, 2: string, 3: string, 4: list<string>, 5?: string, 6?: string}> */
    public static function sources(): array
    {
        return [
            [t('news item'), 'news', 'news_id', 't.title', ['image', 'intro', 'text', 'faq', 'canonical_url']],
            [t('news item'), 'media_usage', '', self::NEWS_TITLE, ['media_id'], '1 = 1', 't.news_id'], // knows the images a text names by data-id only
            [t('news item'), 'news_drafts', '', self::NEWS_TITLE, ['data'], '1 = 1', 't.news_id'],
            [t('social post'), 'social_drafts', 'id', self::NEWS_TITLE, ['image', 'text', 'link']],
            [t('page'), 'pages', 'page_id', 't.title', ['text', 'build', 'build_draft', 'image', 'head_code', 'canonical_url']],
            [t('page template'), 'page_templates', 'page_template_id', 't.name', ['build']],
            [t('tag'), 'tags', 'tag_id', 't.name', ['description', 'image']],
            [t('category'), 'categories', 'category_id', 't.name', ['description']],
            [t('my section'), 'sections', 'section_id', 't.name', ['element']],
            [t('username'), 'users', 'user_id', 't.username', ['photo', 'bio', 'url']],
            [t('site part'), 'site_parts', '', "CONCAT(t.type, CASE WHEN t.name = '' THEN '' ELSE CONCAT(' – ', t.name) END)", ['build', 'build_draft'], '1 = 1', "CONCAT(t.type, '|', t.language, '|', t.variant)"],
            [t('collection'), 'collections', 'collection_id', 't.name', ['build', 'build_draft', 'fields', 'hidden_redirect']],
            [t('collection'), 'collection_templates', '', '(SELECT c.name FROM {collections} c WHERE c.collection_id = t.collection_id)', ['build', 'build_draft'], '1 = 1', 't.collection_id'],
            [t('collection item'), 'collection_items', 'item_id', 't.name', ['data', 'image', 'description', 'canonical_url']],
            [t('earlier document version'), 'document_versions', 'id', '(SELECT i.name FROM {collection_items} i WHERE i.item_id = t.item_id)', ['file'], '1 = 1', 't.item_id'],
            [t('component'), 'components', 'component_id', 't.name', ['build', 'build_draft', 'properties']],
            [t('class'), 'classes', '', 't.name', ['style', 'css']],
            [t('settings'), 'settings', '', 't.name', ['value']],
            [t('pop-up'), 'popups', 'popup_id', 't.name', ['build', 'build_draft']],
            [t('form'), 'forms', 'form_id', 't.name', ['build', 'build_draft']],
            [t('personal form link'), 'form_links', 'id', 't.label', ['label', 'drafts', 'fixed'], "t.used_at IS NULL AND t.state <> 'revoked'"],
            [t('newsletter'), 'newsletters', 'id', 't.subject', ['intro', 'button_url', 'html', 'text', 'preheader']],
            [t('menu'), 'menus', '', 't.location', ['items'], '1 = 1', "CONCAT(t.location, '|', t.language)"],
            // a printed QR code or an old address can lead to a file
            [t('short link'), 'short_links', 'short_link_id', 't.path', ['target_url']],
            [t('redirect'), 'redirects', 'redirect_id', 't.from_path', ['to_path']],
            [t('booking service'), 'booking_services', 'id', 't.name', ['description']],
            [t('saved reply'), 'saved_replies', 'reply_id', 't.name', ['body']],
            [t('fact'), 'facts', 'id', "CASE WHEN t.label = '' THEN t.fact_key ELSE t.label END", ['value', 'source']],
            [t('hub card'), 'sites', 'site_id', 't.name', ['card_image']],
            [t('design kit'), 'fleet_kits', '', 't.version', ['manifest'], 't.version = (SELECT MAX(k.version) FROM {fleet_kits} k)'], // only the newest is handed out
            [t('request'), 'requests', 'id', 't.title', ['attachments'], "t.status IN ('new', 'in_progress')"],
        ];
    }

    /** What restoring an older version or undoing a Claude session brings back: a file only these name may be deleted, but the person is told. */
    public static function olderSources(): array
    {
        return [
            ['', 'build_revisions', 'revision_id', "''", ['build']],
            ['', 'page_revisions', 'revision_id', "''", ['text']],
            ['', 'news_revisions', 'revision_id', "''", ['intro', 'text']],
            ['', 'look_versions', 'id', "''", ['data']],
            ['', 'experiments', 'experiment_id', "''", ['previous_build']],
            // an undo writes the earlier row back; the rows of the library itself name only themselves
            // (a scalar subquery, not EXISTS: MySQL would start from the sessions and sort the whole journal again at every step);
            // of an undone session only the rows the undo left (they have a snapshot, the last entries of the session) can still be written back
            ['', 'agent_journal', 'id', "''", ['before_row'], "t.tbl NOT IN ('media', 'media_folders') AND ((SELECT s.undone_at FROM {agent_sessions} s WHERE s.id = t.session_id) IS NULL"
                . " OR ((SELECT l.tool FROM {agent_journal} l WHERE l.session_id = t.session_id ORDER BY l.id DESC LIMIT 1) = '" . AgentJournal::SNAPSHOT_TOOL . "'"
                . " AND (SELECT COUNT(*) FROM {agent_journal} k WHERE k.session_id = t.session_id AND k.tool = '" . AgentJournal::SNAPSHOT_TOOL . "' AND k.tbl = t.tbl AND k.row_key = t.row_key AND k.site_prefix = t.site_prefix) > 0))"],
        ];
    }

    /**
     * Every used file of Media. The files are shared by every site of the owner, so a place on any of them counts.
     * When $visibleSites is non-null (a site-restricted MCP connection or site-limited user), every site is still scanned
     * to prevent deleting a file in use, but usages on sites outside $visibleSites are redacted to "another site".
     *
     * @param list<int>|null $visibleSites
     * @return array<int, list<string>> media_id => the names of the places, one per place; a file that is not a key is used nowhere
     */
    public static function find(Db $db, ?array $visibleSites = null): array
    {
        $used = [];
        foreach (self::scan($db, self::sources(), visibleSites: $visibleSites) as [$id, $place, $label]) {
            $used[$id][$place] = $label;
        }

        return array_map(array_values(...), $used);
    }

    /**
     * Which of these files an older version of a page, build, news item, look or experiment, or the undo of a Claude
     * session, still names.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    public static function inOlderVersions(Db $db, array $ids): array
    {
        $wanted = array_fill_keys($ids, true);
        $found = [];
        foreach ($wanted === [] ? [] : self::scan($db, self::olderSources(), 50) as [$id]) {
            if (isset($wanted[$id])) {
                $found[$id] = true;
            }
        }

        return $found;
    }

    /**
     * The news usage of every news item at once: a site import brings the news before the files they show. By the paths, which
     * the import has already renamed; only an image whose src names no Media path is found by its data-id.
     *
     * @param \Closure(string): int $mediaId the media number a public id of the archive became, 0 = none (also for a bare number)
     */
    public static function recordNews(Db $db, \Closure $mediaId): void
    {
        [$files] = self::files($db);
        $known = array_flip(array_map(intval(...), array_column($db->all('SELECT media_id FROM {media}'), 'media_id')));
        $after = 0;
        do {
            $news = $db->all('SELECT news_id, image, intro, text FROM {news} WHERE news_id > ? ORDER BY news_id LIMIT ' . self::STEP, [$after]);
            $pairs = [];
            foreach ($news as $n) {
                $after = (int) $n['news_id'];
                $used = [];
                foreach (MediaHygiene::paths($n['image'] . ' ' . $n['intro'] . ' ' . $n['text']) as $path) {
                    $used += array_fill_keys($files[$path] ?? [], true);
                }
                preg_match_all('/<img\b[^>]*>/i', $n['intro'] . ' ' . $n['text'], $images);
                foreach ($images[0] as $image) {
                    foreach (MediaHygiene::paths($image) === [] ? self::dataIds($image) : [] as $id) {
                        $used[$mediaId($id)] = true;
                    }
                }
                foreach (array_keys(array_intersect_key($used, $known)) as $id) {
                    $pairs[] = [(int) $id, $after];
                }
            }
            if ($pairs !== []) {
                $db->insertIgnoreBatch('media_usage', ['media_id', 'news_id'], $pairs);
            }
        } while (count($news) === self::STEP);
    }

    /** @return list<string> the data-id of the images the editor put into a text: the public id, or the number older texts carry */
    public static function dataIds(string $html): array
    {
        preg_match_all('/data-id="(\d+|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})"/', $html, $m);

        return $m[1];
    }

    /**
     * @param list<int>|null $visibleSites
     * @return \Generator<array{int, string, string}> a media number, the place that names it and its name, over every site
     */
    private static function scan(Db $db, array $sources, int $step = self::STEP, ?array $visibleSites = null): \Generator
    {
        $files = self::files($db);
        $tablesByPrefix = [];
        $exists = static function (Db $site, string $table) use (&$tablesByPrefix): bool {
            $prefix = $site->tablePrefix($table);
            $tablesByPrefix[$prefix] ??= self::existingTables($site, $prefix);

            return isset($tablesByPrefix[$prefix][$site->table($table)]);
        };
        $visible = $visibleSites === null ? null : array_flip($visibleSites);
        foreach (self::sites($db, $exists) as $turn => [$suffix, $site, $siteId]) {
            $siteHidden = $visible !== null && $turn > 0 && !isset($visible[$siteId]);
            foreach ($sources as $source) {
                [$kind, $table, $key, $name, $columns] = $source;
                $where = $source[5] ?? '1 = 1';
                $shared = in_array($table, Db::OWNER_TABLES, true);
                // the owner's shared tables: their rows are read once, and each site's own components and facts on its turn
                if ($table === 'components' || $table === 'facts') {
                    $where = $turn === 0 ? Sites::visible($site, 't') : 't.site_id = ' . $siteId;
                } elseif ($shared && ($turn > 0 || !$exists($site, $table))) {
                    continue;
                }
                if (!$shared && $turn > 0 && !$exists($site, $table)) {
                    continue; // a site without its tables yet
                }
                $select = 'SELECT ' . ($key === '' ? '' : 't.' . $key . ' AS row_key, ') . ($source[6] ?? ($key === '' ? $name : 't.' . $key)) . ' AS place, '
                    . $name . ' AS used_in, t.' . implode(', t.', $columns) . ' FROM {' . $table . '} t WHERE (' . $where . ')';
                $after = 0;
                do {
                    $rows = $key === '' ? $site->all($select) : $site->all($select . ' AND t.' . $key . ' > ? ORDER BY t.' . $key . ' LIMIT ' . $step, [$after]);
                    foreach ($rows as $row) {
                        $after = (int) ($row['row_key'] ?? 0);
                        $rowHidden = $siteHidden || ($visible !== null && $table === 'sites' && !isset($visible[(int) ($row['row_key'] ?? 0)]));
                        foreach (self::named($row, $columns, $files) as $id) {
                            yield $rowHidden
                                ? [$id, 'other_site', t('another site')]
                                : [$id, $turn . '|' . $kind . '|' . $row['place'], trim($kind . ' ' . $row['used_in']) . $suffix];
                        }
                    }
                } while ($key !== '' && count($rows) === $step);
            }
        }
    }

    /** @return array<string, true> real table names matching $prefix in one catalogue query */
    private static function existingTables(Db $db, string $prefix): array
    {
        return array_fill_keys(
            array_map('strval', array_column($db->all($db->dialect()->listTablesSql(), [addcslashes($prefix, '_%\\') . '%']), 'name')),
            true,
        );
    }

    /**
     * This site and every other site of the owner, also one still being imported (or whose import failed), paused, archived or
     * in the trash: it can come back, and its files must still be there.
     *
     * @param \Closure(Db, string): bool $exists
     * @return list<array{string, Db, int}> what follows the name of a place, the site, and its site_id (0 on turn 0)
     */
    private static function sites(Db $db, \Closure $exists): array
    {
        $sites = [['', $db, 0]];
        if (Sites::enabled() && $exists($db, 'sites')) {
            foreach ($db->all('SELECT site_id, name, prefix FROM {sites} WHERE prefix <> ? ORDER BY site_id', [$db->prefix]) as $r) {
                $sites[] = [' (' . $r['name'] . ')', $db->forSite((string) $r['prefix']), (int) $r['site_id']];
            }
        }

        return $sites;
    }

    /** @return array{array<string, list<int>>, array<string, list<int>>, array<int, true>} media numbers by file path, images by the public id of their folder, and existing media ids */
    private static function files(Db $db): array
    {
        $paths = $folders = $known = [];
        foreach ($db->all('SELECT m.media_id, m.image_path, m.thumb_path, f.public_id AS folder FROM {media} m LEFT JOIN {media_folders} f ON f.folder_id = m.folder_id') as $m) {
            $id = (int) $m['media_id'];
            $known[$id] = true;
            // the thumbnail of x.gif is x-nahled.png, which a text's paths() reads as x.png
            foreach (array_filter([(string) $m['image_path'], (string) $m['thumb_path'], ...MediaHygiene::paths((string) $m['thumb_path'])]) as $path) {
                $paths[$path][] = $id;
            }
            if ($m['folder'] !== null && preg_match('#\.(jpe?g|png|webp|gif)$#i', (string) $m['image_path'])) { // as Gallery shows a folder
                $folders[(string) $m['folder']][] = $id;
            }
        }

        return [$paths, $folders, $known];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $columns
     * @param array{array<string, list<int>>, array<string, list<int>>, array<int, true>} $files
     * @return array<int, int> the media numbers the row names
     */
    private static function named(array $row, array $columns, array $files): array
    {
        [$paths, $folders, $known] = $files;
        $found = [];
        foreach ($columns as $column) {
            $value = (string) $row[$column];
            if ($column === 'media_id' || $column === 'attachments') {
                $ids = [];
                foreach ((array) json_decode($value) as $raw) {
                    if (is_scalar($raw) && isset($known[(int) $raw])) {
                        $ids[] = (int) $raw;
                    }
                }
                $found[] = $ids;
                continue;
            }
            foreach (MediaHygiene::paths($value) as $path) {
                $found[] = $paths[$path] ?? [];
            }
            // any mention of the folder counts: a gallery's own setting, a component property or a collection item that fills it
            if ($folders !== [] && preg_match_all('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', $value, $m)) {
                foreach (array_unique($m[0]) as $folder) {
                    $found[] = $folders[$folder] ?? [];
                }
            }
        }

        return array_unique(array_merge(...$found));
    }
}
