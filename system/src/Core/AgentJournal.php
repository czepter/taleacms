<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Undo a whole Claude session (2.17). While a Claude connection runs a tool that changes the site, Core\Db hands every
 * write on a content table to this journal: the row before and after, by its primary key. The changes of one connection
 * that follow each other within SESSION_GAP minutes form a session; the administrator (or Claude, on the user's request)
 * can take a whole session back in one step.
 *
 *  - Undo restores, in reverse order, every row the session touched to its state before the session: rows it created are
 *    deleted, rows it changed or deleted are written back by their primary key (an update or an insert – never an upsert, which
 *    on MySQL also hits a row with the same unique address, never REPLACE, which would cascade-delete children).
 *  - A write the database refuses (the address is used by another row by now, the parent is gone) leaves that row, also when
 *    forced, and the rest is undone; refused rows are tried again as long as others still move (a chain of addresses). Collections
 *    or their items that swapped addresses go back together, as what names them goes back too (SWAPPABLE).
 *  - A row someone changed after the session (a person in the admin, another session) is a conflict: it is left alone and
 *    reported, unless the undo is forced.
 *  - A row the session created that other content depends on now (DEPENDENTS) stays, also when forced.
 *  - Over MCP a longer consent record period (cookies_log_months) is never shortened, also with force: that row stays.
 *  - The rows an undo leaves are remembered as snapshot entries (tool SNAPSHOT_TOOL: the row as it is then). While there are
 *    any, the session can be undone again for those rows only; a row changed since its snapshot is closed for good.
 *  - A write the journal cannot follow (a raw INSERT … SELECT, a statement without a WHERE it can repeat) is recorded as
 *    untracked and named in the result – undo never pretends to be complete when it is not.
 *  - Only content tables are journaled (TABLES); logs, statistics, queues and security tables are not part of a session.
 *    Files uploaded to Media stay on disk; their Media rows go.
 *
 * The journal is kept JOURNAL_DAYS days.
 */
final class AgentJournal
{
    public const int SESSION_GAP = 30;

    public const int JOURNAL_DAYS = 30;

    /**
     * Content tables a Claude session may change and undo may restore. Not the personal data of visitors (3.3.2): enquiries,
     * testimonial requests, bookings, subscribers and mail are never copied into the journal, so an erasure on request
     * (Core\PersonalData) cannot be undone and the person's data does not wait here for JOURNAL_DAYS.
     */
    public const array TABLES = ['settings', 'categories', 'news', 'news_revisions', 'news_drafts', 'news_tags', 'tags', 'media', 'media_folders',
        'media_usage', 'pages', 'page_revisions', 'site_parts', 'build_revisions', 'classes', 'redirects', 'collections', 'collection_items', 'collection_templates',
        'document_versions', 'menus', 'sections', 'popups', 'components', 'newsletters', 'look_versions', 'facts', 'fact_history', 'hours_exceptions', 'blueprints',
        'page_templates', 'social_drafts', 'notebook', 'requests', 'request_messages', 'draft_comments', 'short_links'];

    /** The tool of a snapshot entry: a row an undo left, after_row = as it was then. No tool call is journaled under this name. */
    public const string SNAPSHOT_TOOL = 'undo_agent_session';

    /** Why undo left a row as it is (the reason of a conflict). */
    public const string CHANGED = 'changed after the session';

    public const string IN_USE = 'other content depends on it';

    public const string CHANGED_SINCE_UNDO = 'changed after the previous undo';

    public const string ADDRESS_TAKEN = 'its address or name is used by another row';

    public const string REFUSED = 'the database refused it, for example because what it belonged to no longer exists';

    public const string CONSENT_PERIOD = 'a shorter cookies_log_months deletes consent records, so an administrator undoes it in the administration';

    /**
     * Content that hangs on a row: parent table => [child table, column]. A created row with such a child is not deleted (the
     * database would delete the child along, or orphan it). A row's own history, index and figures are not listed
     * (revisions, drafts, fact_history, document_versions and downloads, media_usage, the news_tags of a news item, stats_*):
     * they belong to the row itself.
     */
    private const array DEPENDENTS = [
        'collections' => [['collection_items', 'collection_id'], ['collection_templates', 'collection_id']],
        'categories' => [['news', 'category_id']],
        'tags' => [['news_tags', 'tag_id']],
        'pages' => [['pages', 'parent_id'], ['experiments', 'page_id']],
        'news' => [['social_drafts', 'news_id']],
        'media_folders' => [['media_folders', 'parent_id'], ['media', 'folder_id']],
        'requests' => [['request_messages', 'request_id']],
    ];

    /** Tables whose swapped addresses are put back together => the columns that make an address unique. */
    private const array SWAPPABLE = ['collections' => ['slug'], 'collection_items' => ['collection_id', 'language', 'slug']];

    /** Columns filled later by background work (the search index job): no later change of a row. */
    private const array DERIVED = ['search_text'];

    /** Counters that move on their own (a visitor follows a short link): undo neither counts them as a change nor takes them back. */
    private const array VOLATILE = ['short_links' => ['hits', 'last_hit_at']];

    /** Tables with visitors' personal data: never journaled; rows an older release journaled are redacted by forget(). */
    public const array PERSONAL_TABLES = ['enquiries', 'form_links', 'bookings', 'reservations', 'subscribers', 'mail', 'subscription_queue', 'newsletter_queue'];

    /** Settings keys that are the site's own bookkeeping (timestamps of background work, versions) – never undone. */
    private const string BOOKKEEPING = '/^(notification_check)$|_(check|time|checked|seen|ts|at)$/';

    private bool $busy = false;

    private function __construct(private readonly Db $db, public readonly int $session, private readonly string $tool, private readonly int $call)
    {
    }

    /**
     * Starts journaling one tool call of a connection: finds the connection's open session (a change within SESSION_GAP
     * minutes) or opens a new one (always a new one with $fresh). Returns null when the tables are not there yet (before the migration).
     * A session belongs to a person ($userId): two colleagues whose connections carry the same name have sessions of their own, so
     * neither can undo the other's work with one click. Sessions from before this was recorded have no person.
     */
    public static function start(Db $db, string $connection, string $tool, bool $fresh = false, ?int $userId = null): ?self
    {
        try {
            $now = date('Y-m-d H:i:s');
            // $fresh: one request of the in-admin assistant is one session, so that its undo takes back just that request
            $session = $fresh ? null : $db->one('SELECT id FROM {agent_sessions} WHERE connection = ? AND ' . ($userId === null ? 'user_id IS NULL' : 'user_id = ?') . ' AND undone_at IS NULL AND last_at > ? ORDER BY id DESC LIMIT 1',
                array_merge([$connection], $userId === null ? [] : [$userId], [date('Y-m-d H:i:s', time() - self::SESSION_GAP * 60)]));
            $id = $session !== null ? (int) $session['id'] : $db->insert('agent_sessions', ['connection' => mb_substr($connection, 0, 100), 'user_id' => $userId, 'started_at' => $now, 'last_at' => $now, 'calls' => 0]);
            $db->run('UPDATE {agent_sessions} SET last_at = ?, calls = calls + 1 WHERE id = ?', [$now, $id]);
            $call = (int) $db->value('SELECT calls FROM {agent_sessions} WHERE id = ?', [$id]);
        } catch (\PDOException $e) {
            if (!Db::isMissing($e)) {
                throw $e;
            }

            return null; // before the 2.17 migration
        }

        return new self($db, $id, mb_substr($tool, 0, 60), $call);
    }

    /** The prefix an entry carries: the tables of the site the call works on; '' for the owner's own site. */
    private function sitePrefix(): string
    {
        return $this->db->prefix === $this->db->ownerPrefix ? '' : $this->db->prefix;
    }

    public static function journaled(string $table): bool
    {
        return in_array($table, self::TABLES, true);
    }

    /* ---------- called by Core\Db around its writes ---------- */

    /** The rows a write with this condition will touch, before it. @param array<string, mixed> $where @return list<array<string, mixed>> */
    public function rowsWhere(string $table, string $whereSql, array $params): array
    {
        return $this->quietly(fn (): array => $this->db->all('SELECT * FROM {' . $table . '} WHERE ' . $whereSql, $params));
    }

    /**
     * Records the change of rows: $before are the rows before the write (empty for an insert), $after is looked up by their
     * keys now (or by $insertedKey for an insert).
     *
     * @param list<array<string, mixed>> $before
     * @param array<string, mixed>|null $insertedKey
     */
    public function record(string $table, array $before, ?array $insertedKey = null): void
    {
        $this->quietly(function () use ($table, $before, $insertedKey): void {
            $keyColumns = $this->db->primaryKey($table);
            if ($keyColumns === []) {
                $this->untracked($table, 'a table without a primary key');

                return;
            }
            $targets = $insertedKey !== null ? [[$insertedKey, null]] : array_map(fn (array $row): array => [array_intersect_key($row, array_flip($keyColumns)), $row], $before);
            foreach ($targets as [$key, $old]) {
                if (count($key) !== count($keyColumns)) {
                    $this->untracked($table, 'a row without its full key');

                    continue;
                }
                if ($table === 'settings' && preg_match(self::BOOKKEEPING, (string) ($key['name'] ?? '')) === 1) {
                    continue;
                }
                $new = $this->db->one('SELECT * FROM {' . $table . '} WHERE ' . self::condition($this->db, array_keys($key)), array_values($key));
                if ($old === $new) {
                    continue; // nothing changed (an update to the same values)
                }
                $this->db->insert('agent_journal', ['session_id' => $this->session, 'call_no' => $this->call, 'tool' => $this->tool, 'tbl' => $table,
                    'site_prefix' => $this->sitePrefix(), 'row_key' => (string) json_encode($key, JSON_UNESCAPED_UNICODE), 'before_row' => $old === null ? null : (string) json_encode($old, JSON_UNESCAPED_UNICODE),
                    'after_row' => $new === null ? null : (string) json_encode($new, JSON_UNESCAPED_UNICODE), 'created_at' => date('Y-m-d H:i:s')]);
            }
        });
    }

    /**
     * A row inserted by Core\Db::insert(): its key is the auto-increment id, or the key columns from the inserted data.
     *
     * @param array<string, mixed> $data
     */
    public function inserted(string $table, array $data, int $id): void
    {
        $keyColumns = $this->quietly(fn (): array => $this->db->primaryKey($table));
        $key = count($keyColumns) === 1 && $id > 0 ? [$keyColumns[0] => $id] : array_intersect_key($data, array_flip($keyColumns));
        $this->record($table, [], $key);
    }

    /** A write the journal cannot follow – named in the session and in the undo result. */
    public function untracked(string $table, string $why): void
    {
        $this->quietly(fn (): int => $this->db->insert('agent_journal', ['session_id' => $this->session, 'call_no' => $this->call, 'tool' => $this->tool, 'tbl' => $table,
            'site_prefix' => $this->sitePrefix(), 'row_key' => '', 'before_row' => null, 'after_row' => null, 'untracked' => mb_substr($why, 0, 120), 'created_at' => date('Y-m-d H:i:s')]));
    }

    /**
     * A raw statement given to Core\Db::run(): UPDATE/DELETE with a WHERE is repeated as a SELECT to find its rows; an
     * INSERT … ON DUPLICATE KEY UPDATE (or an INSERT that ignores a duplicate) with the full primary or unique key in its columns is followed by that key. Returns
     * a closure to call after the statement ran, or null when there is nothing to journal.
     *
     * @param array<int|string, scalar|null> $params
     */
    public function aroundRaw(string $sql, array $params): ?\Closure
    {
        if ($this->busy || preg_match('/^\s*(UPDATE|DELETE\s+FROM|INSERT(?:\s+IGNORE)?\s+INTO|REPLACE\s+INTO)\s+\{([a-z0-9_]+)\}/i', $sql, $m) !== 1 || !self::journaled($m[2])) {
            return null;
        }
        $table = $m[2];
        $verb = strtoupper(substr(ltrim($m[1]), 0, 6));
        if (($verb === 'UPDATE' || $verb === 'DELETE') && array_is_list($params) && preg_match('/\sWHERE\s(.+)$/is', $sql, $w) === 1 && stripos($w[1], 'SELECT') === false) {
            $whereSql = (string) preg_replace('/\s+(ORDER\s+BY|LIMIT)\s.*$/is', '', $w[1]);
            $count = substr_count($whereSql, '?');
            $before = $this->rowsWhere($table, $whereSql, $count > 0 ? array_slice($params, -$count) : []);

            return fn () => $this->record($table, $before);
        }
        if ($verb === 'INSERT' && array_is_list($params) && preg_match('/^\s*INSERT(\s+IGNORE)?\s+INTO\s+\{[a-z0-9_]+\}\s*\(([^)]+)\)\s*VALUES\s*\([^)]*\)\s*(?:AS\s+new_row\s+)?(ON\s+(?:DUPLICATE|CONFLICT))?/is', $sql, $i) === 1
            && ($i[1] !== '' || isset($i[3]))) {
            $columns = array_map(fn (string $c): string => trim($c, " `\"\t\n"), explode(',', $i[2]));
            if (count($columns) === count($params)) {
                $values = array_combine($columns, $params);
                foreach ($this->quietly(fn (): array => array_values($this->db->uniqueKeys($table))) as $key) {
                    if (array_diff($key, $columns) === []) {
                        $where = array_intersect_key($values, array_flip($key));
                        $before = $this->rowsWhere($table, self::condition($this->db, array_keys($where)), array_values($where));
                        $primary = $this->db->primaryKey($table);

                        return fn () => $before !== [] ? $this->record($table, $before) : $this->record($table, [], array_intersect_key(
                            (array) $this->quietly(fn (): ?array => $this->db->one('SELECT * FROM {' . $table . '} WHERE ' . self::condition($this->db, array_keys($where)), array_values($where))),
                            array_flip($primary)));
                    }
                }
            }
        }

        return fn () => $this->untracked($table, strtolower($verb) . ' that cannot be followed row by row');
    }

    /* ---------- sessions and undo ---------- */

    /**
     * @param list<string>|null $allowedPrefixes null = all sites; otherwise only sessions whose journal entries all belong to these site_prefix values
     * @return list<array<string, mixed>> the newest sessions with their counts
     */
    public static function sessions(Db $db, int $limit = 50, ?array $allowedPrefixes = null): array
    {
        if ($allowedPrefixes === []) {
            return [];
        }
        $where = '';
        $params = [];
        if ($allowedPrefixes !== null) {
            $marks = implode(', ', array_fill(0, count($allowedPrefixes), '?'));
            $where = ' WHERE NOT EXISTS (SELECT 1 FROM {agent_journal} jx WHERE jx.session_id = s.id AND jx.site_prefix NOT IN (' . $marks . '))';
            $params = $allowedPrefixes;
        }
        $entry = '{agent_journal} j WHERE j.session_id = s.id AND j.tool <> \'' . self::SNAPSHOT_TOOL . '\'';

        return $db->all('SELECT s.*, (SELECT CASE WHEN u.name = \'\' THEN u.username ELSE u.name END FROM {users} u WHERE u.user_id = s.user_id) AS person, (SELECT COUNT(*) FROM ' . $entry . ' AND j.untracked IS NULL) AS rows_changed,
            (SELECT COUNT(*) FROM ' . $entry . ' AND j.untracked IS NOT NULL) AS rows_untracked,
            (SELECT COUNT(*) FROM {agent_journal} j WHERE j.session_id = s.id AND j.tool = \'' . self::SNAPSHOT_TOOL . '\' AND j.untracked IS NULL) AS rows_left,
            (SELECT ' . $db->dialect()->groupConcat('j.tool', ', ', 'j.tool', true) . ' FROM ' . $entry . ') AS tools
            FROM {agent_sessions} s' . $where . ' ORDER BY s.id DESC LIMIT ' . max(1, min(200, $limit)), $params);
    }

    /**
     * Takes a session back. Returns what happened: rows restored, rows of the session deleted, conflicts left alone (with
     * table, key and reason) and writes it could not follow. An undone session with rows left can be undone again: only those.
     * $keepConsentPeriod (MCP): a shorter cookies_log_months is not put back.
     * $allowedPrefixes (MCP multisite): when non-null, a session touching any prefix outside this list is refused as unknown.
     *
     * @param list<string>|null $allowedPrefixes
     * @return array{restored: int, removed: int, conflicts: list<array{table: string, key: array<string, mixed>|string, reason: string}>, untracked: list<string>, undone: bool}
     */
    public static function undo(App $app, int $sessionId, bool $force = false, bool $keepConsentPeriod = false, ?array $allowedPrefixes = null): array
    {
        $db = $app->db();
        $session = $db->one('SELECT * FROM {agent_sessions} WHERE id = ?', [$sessionId]) ?? throw new \InvalidArgumentException('The session does not exist.');
        $again = $session['undone_at'] !== null;
        $entries = [];
        $snapshots = [];
        foreach ($db->all('SELECT * FROM {agent_journal} WHERE session_id = ? ORDER BY id', [$sessionId]) as $e) {
            if ($allowedPrefixes !== null && !in_array((string) $e['site_prefix'], $allowedPrefixes, true)) {
                throw new \InvalidArgumentException('The session does not exist.');
            }
            if ($e['tool'] !== self::SNAPSHOT_TOOL) {
                $entries[] = $e;
            } elseif ($e['untracked'] === null) { // not one redacted by forget()
                $snapshots[self::rowId($e)] = $e['after_row'];
            }
        }
        if ($again && $snapshots === []) {
            throw new \DomainException('This session was already undone.');
        }
        $untracked = $again ? [] : array_values(array_unique(array_map(fn (array $e): string => $e['tbl'] . ': ' . $e['untracked'] . ' (' . $e['tool'] . ')',
            array_filter($entries, fn (array $e): bool => $e['untracked'] !== null))));
        // per row: the state before the session (the first entry) and after it (the last one), in the order they were first touched
        $rows = [];
        foreach ($entries as $e) {
            $id = self::rowId($e);
            if ($e['untracked'] !== null || ($again && !array_key_exists($id, $snapshots))) {
                continue;
            }
            $rows[$id] ??= ['prefix' => (string) $e['site_prefix'], 'table' => $e['tbl'], 'row_key' => (string) $e['row_key'], 'key' => (array) json_decode((string) $e['row_key'], true), 'before' => $e['before_row']];
            $rows[$id]['after'] = $e['after_row'];
            if ($again) {
                $rows[$id]['snapshot'] = $snapshots[$id];
            }
        }
        $result = ['restored' => 0, 'removed' => 0, 'conflicts' => [], 'untracked' => $untracked, 'undone' => false];
        // restoring the settings row can change the instructions for Claude: that change is recorded like any other (#149)
        $instructions = fn (): string => ClaudeInstructions::combine((string) ($db->value("SELECT value FROM {settings} WHERE name = 'claude_instructions'") ?? ''), Blueprint::claudeTexts($db));
        $instructionsBefore = $instructions();
        $db->transaction(function (Db $host) use ($rows, $sessionId, $force, $keepConsentPeriod, &$result): void {
            // a row is written back on the site it was changed on (same connection)
            $site = fn (array $row): Db => $host->forSite($row['prefix'] === '' ? $host->ownerPrefix : $row['prefix']);
            // newest first; a row in use or refused waits while others still move (its child or its old address may still be there)
            $waiting = array_reverse($rows, true);
            $left = [];
            do {
                $tried = count($waiting);
                foreach ($waiting as $id => $row) {
                    $left[$id] = self::putBack($site($row), $row, $force, $keepConsentPeriod, $result);
                    if (!in_array($left[$id], [self::IN_USE, self::ADDRESS_TAKEN, self::REFUSED], true)) {
                        unset($waiting[$id]);
                    }
                }
            } while ($waiting !== [] && count($waiting) < $tried);
            self::putBackSwaps($site, $rows, $left, $result);
            $left = array_filter($left);
            $host->delete('agent_journal', ['session_id' => $sessionId, 'tool' => self::SNAPSHOT_TOOL]);
            foreach (array_reverse($rows, true) as $id => $row) {
                if (!isset($left[$id])) {
                    continue;
                }
                $current = self::current($site($row), $row);
                $result['conflicts'][] = self::conflict($row, $current, $left[$id]);
                if ($left[$id] !== self::CHANGED_SINCE_UNDO) {
                    $host->insert('agent_journal', ['session_id' => $sessionId, 'call_no' => 0, 'tool' => self::SNAPSHOT_TOOL, 'tbl' => $row['table'],
                        'site_prefix' => $row['prefix'], 'row_key' => $row['row_key'], 'before_row' => null,
                        'after_row' => $current === null ? null : (string) json_encode($current, JSON_UNESCAPED_UNICODE), 'created_at' => date('Y-m-d H:i:s')]);
                }
            }
        });
        $user = $app->auth()->user();
        $db->update('agent_sessions', ['undone_at' => date('Y-m-d H:i:s'), 'undone_by' => mb_substr((string) ($user['name'] ?? '') ?: (string) ($user['username'] ?? ''), 0, 100)], ['id' => $sessionId]);
        $result['undone'] = true;
        $host = $db->prefix === $db->ownerPrefix ? '' : $db->prefix;
        array_diff(array_column($rows, 'prefix'), [$host]) === [] ? \Talea\Front\Cache::clear() : \Talea\Front\Cache::clearAll(); // rows of another site: its pages go too
        ClaudeInstructions::changed($app, $instructionsBefore, $instructions());
        \Talea\Admin\ChangeLog::write($app, 'changelog', 'undo_session', '#' . $sessionId . ' ' . $session['connection'] . ': ' . $result['restored'] . '/' . $result['removed'] . '/' . count($result['conflicts']));
        Events::record($db, 'claude.session_undone', 'info', t('A Claude session was undone: %d rows restored, %d removed, %d left as they are.', $result['restored'], $result['removed'], count($result['conflicts'])),
            ['session' => $sessionId, 'restored' => $result['restored'], 'removed' => $result['removed'], 'conflicts' => count($result['conflicts'])]);

        return $result;
    }

    /**
     * Takes one row back to its state before the session, or says why it stays (the reason constants).
     *
     * @param array<string, mixed> $row of undo()
     * @param array<string, mixed> $result the counters of undo()
     */
    private static function putBack(Db $db, array $row, bool $force, bool $keepConsentPeriod, array &$result): ?string
    {
        $current = self::current($db, $row);
        if (array_key_exists('snapshot', $row) && !self::unchanged($row['table'], $current, $row['snapshot'])) {
            return self::CHANGED_SINCE_UNDO;
        }
        if (!$force && !self::unchanged($row['table'], $current, $row['after'])) {
            return self::CHANGED;
        }
        if ($keepConsentPeriod && self::shortensConsentPeriod($row, $current)) {
            return self::CONSENT_PERIOD;
        }
        if ($row['before'] === null) {
            if ($current !== null) {
                if (self::inUse($db, $row)) {
                    return self::IN_USE;
                }
                try {
                    $db->savepoint(fn (): int => $db->delete($row['table'], $row['key']));
                } catch (\PDOException $e) {
                    return Db::isRefusedRow($e) ? self::IN_USE : throw $e;
                }
                $result['removed']++;
            }

            return null;
        }
        $before = array_intersect_key($current ?? [], array_flip(self::VOLATILE[$row['table']] ?? [])) + (array) json_decode((string) $row['before'], true);
        // by the primary key only: another row may use the same address or name now, and that one is not ours to write
        $values = array_diff_key($before, $row['key']);
        try {
            $db->savepoint(function () use ($db, $row, $current, $before, $values): void {
                if ($current === null) {
                    $db->insert($row['table'], $before);
                } elseif ($values !== []) {
                    $db->update($row['table'], $values, $row['key']);
                }
            });
        } catch (\PDOException $e) {
            if (!Db::isRefusedRow($e)) {
                throw $e;
            }

            return Db::isDuplicate($e) ? self::ADDRESS_TAKEN : self::REFUSED;
        }
        $result['restored']++;

        return null;
    }

    /**
     * Rows that could not go back because they hold each other's address: each is parked on a temporary one, then all get
     * their earlier values. All or none; refused, they stay and are reported.
     *
     * @param \Closure(array<string, mixed>): Db $site
     * @param array<string, array<string, mixed>> $rows of undo()
     * @param array<string, ?string> $left why a row stays
     * @param array<string, mixed> $result the counters of undo()
     */
    private static function putBackSwaps(\Closure $site, array $rows, array &$left, array &$result): void
    {
        $groups = [];
        foreach ($rows as $id => $row) {
            if (($left[$id] ?? null) === self::ADDRESS_TAKEN && isset(self::SWAPPABLE[$row['table']]) && $row['before'] !== null
                && ($current = self::current($site($row), $row)) !== null) {
                $address = fn (array $r): string => mb_strtolower(implode('|', array_map(fn (string $c): string => (string) $r[$c], self::SWAPPABLE[$row['table']])));
                $before = (array) json_decode((string) $row['before'], true);
                $groups[$row['prefix'] . '|' . $row['table']][$id] = ['row' => $row, 'holds' => $address($current), 'wants' => $address($before), 'values' => array_diff_key($before, $row['key'])];
            }
        }
        foreach ($groups as $group) {
            // only addresses held within the group: a row whose earlier address something else uses now drops out
            do {
                $count = count($group);
                $group = array_filter($group, fn (array $g): bool => in_array($g['wants'], array_column($group, 'holds'), true));
            } while (count($group) < $count);
            if ($group === []) {
                continue;
            }
            $db = $site(reset($group)['row']);
            try {
                $db->savepoint(function () use ($db, $group): void {
                    foreach ($group as $g) {
                        $db->update($g['row']['table'], ['slug' => 'undo-' . bin2hex(random_bytes(8))], $g['row']['key']);
                    }
                    foreach ($group as $g) {
                        $db->update($g['row']['table'], $g['values'], $g['row']['key']);
                    }
                });
            } catch (\PDOException $e) {
                if (!Db::isRefusedRow($e)) {
                    throw $e;
                }

                continue;
            }
            foreach (array_keys($group) as $id) {
                $left[$id] = null;
                $result['restored']++;
            }
        }
    }

    /** @param array<string, mixed> $row @return array<string, mixed>|null the row as it is now */
    private static function current(Db $db, array $row): ?array
    {
        return $db->one('SELECT * FROM {' . $row['table'] . '} WHERE ' . self::condition($db, array_keys($row['key'])), array_values($row['key']));
    }

    /** @param array<string, mixed>|null $current whether the row is still as journaled in $json (null = not there) */
    private static function unchanged(string $table, ?array $current, ?string $json): bool
    {
        $ignore = array_flip([...self::DERIVED, ...self::VOLATILE[$table] ?? []]);
        $strip = fn (?array $r): ?array => $r === null ? null : array_diff_key($r, $ignore);

        return self::same($strip($current), $strip($json === null ? null : (array) json_decode($json, true)));
    }

    /** @param array<string, mixed> $row whether content depends on the row (DEPENDENTS), trashed content included */
    private static function inUse(Db $db, array $row): bool
    {
        foreach (self::DEPENDENTS[$row['table']] ?? [] as [$table, $column]) {
            if ($db->value('SELECT 1 FROM {' . $table . '} WHERE ' . $column . ' = ? LIMIT 1', [$row['key'][Db::PRIMARY_KEYS[$row['table']]]]) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $current whether putting the row back deletes consent records sooner (a missing row = the default)
     */
    private static function shortensConsentPeriod(array $row, ?array $current): bool
    {
        if ($row['table'] !== 'settings' || ($row['key']['name'] ?? '') !== 'cookies_log_months') {
            return false;
        }
        $months = fn (?array $r): int => (int) ($r['value'] ?? Settings::DEFAULTS['cookies_log_months']);

        return Privacy::shortensConsentPeriod($months($current), $months($row['before'] === null ? null : (array) json_decode((string) $row['before'], true)));
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $current
     * @return array{table: string, key: array<string, mixed>|string, reason: string}
     */
    private static function conflict(array $row, ?array $current, string $reason): array
    {
        $pk = Db::PRIMARY_KEYS[$row['table']] ?? null;
        $key = $row['key'];
        if ($pk !== null && count($key) === 1 && isset($key[$pk])) { // a row of a public-id table is named by its public id, never by the integer key
            $known = $current ?? (array) json_decode((string) ($row['before'] ?? $row['after']), true);
            $key = (string) ($known['public_id'] ?? '');
        }

        return ['table' => $row['table'], 'key' => $key, 'reason' => $reason];
    }

    /** @param array<string, mixed> $entry one row of one site, as the journal names it */
    private static function rowId(array $entry): string
    {
        return $entry['site_prefix'] . '|' . $entry['tbl'] . '|' . $entry['row_key'];
    }

    /**
     * Forgets an e-mail address in the journal (3.3.2, Core\PersonalData::erase): every entry of a personal-data table that
     * names it loses its rows and becomes an untracked write, so the session still says something was there but undo
     * cannot write it back and nobody can read it from the journal. Returns how many entries were redacted.
     */
    public static function forget(Db $db, string $email): int
    {
        $like = '%' . addcslashes(mb_strtolower($email), '%_\\') . '%';
        try {
            return $db->run("UPDATE {agent_journal} SET row_key = '', before_row = NULL, after_row = NULL, untracked = 'personal data erased on request' WHERE tbl IN ("
                . implode(',', array_fill(0, count(self::PERSONAL_TABLES), '?')) . ') AND (LOWER(before_row) LIKE ? OR LOWER(after_row) LIKE ?)', [...self::PERSONAL_TABLES, $like, $like])->rowCount();
        } catch (\PDOException $e) {
            if (!Db::isMissing($e)) {
                throw $e;
            }

            return 0; // before the 2.17 migration
        }
    }

    /** Deletes journal entries and sessions older than JOURNAL_DAYS (a daily job). */
    public static function purge(Db $db): string
    {
        $before = date('Y-m-d H:i:s', time() - self::JOURNAL_DAYS * 86400);
        $n = $db->run('DELETE FROM {agent_sessions} WHERE last_at < ?', [$before])->rowCount();

        return 'sessions removed ' . $n;
    }

    /** Two rows equal by value (the database gives strings; a JSON round trip may give numbers). */
    public static function same(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        $norm = fn (array $r): array => array_map(fn (mixed $v): ?string => $v === null ? null : (string) $v, $r);

        return $norm($a) == $norm($b);
    }

    /** @param list<string> $columns */
    private static function condition(Db $db, array $columns): string
    {
        return implode(' AND ', array_map(fn (string $c): string => $db->dialect()->quote($c) . ' = ?', $columns));
    }

    /** Runs the journal's own queries without journaling them. */
    private function quietly(callable $fn): mixed
    {
        $journal = $this->db->journal;
        $this->db->journal = null;
        $this->busy = true;
        try {
            return $fn();
        } finally {
            $this->busy = false;
            $this->db->journal = $journal;
        }
    }
}
