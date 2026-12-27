<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Core\Db;
use Talea\Core\Members;
use Talea\Core\Search;
use Talea\Core\SearchSnippet;

/**
 * The site search: one ranked list of pages, collection items and news for a query, the same for the visitor's /search and for Claude
 * (MCP search_site). Only what a visitor may find: published, not hidden from search engines (noindex), not password protected, not in the
 * trash, not gated to a member group, in the language version asked for. The words are looked for in the stored search text (Core\Search);
 * a kind brings its best CANDIDATES (a title match first), the candidates of all kinds are ranked together, and the total says how many
 * rows matched in all.
 */
final class SiteSearch
{
    /** The most rows of one kind that are ranked; the list never has more than three times this. */
    public const int CANDIDATES = 100;

    /** Rows a search fills into the index before it looks (the background job fills the rest), and the lock that lets one search do it at a time. */
    public const int FILL = 10;
    public const string FILL_LOCK = 'search-fill-';

    /** Characters of an indexed text that the ranking reads. */
    private const int READ = 20000;

    /** News is searched only while the news feature is on. */
    public function __construct(private readonly Db $db, private readonly bool $news = true)
    {
    }

    /**
     * @param string $language the language column of the version searched ('' = the default language)
     * @param int $homePageId the page that is the home page of this version (its path is empty)
     * @return array{results: list<array{kind: string, title: string, path: string, plain: string, snippet: string, date: ?string}>, total: int, shown: int}
     *         results ranked best first, without snippets (snippets()); total = every row that matched, shown = the rows ranked
     */
    public function run(string $q, string $language, int $homePageId = 0): array
    {
        $tokens = Search::tokens($q);
        if (!Search::isQuery($q) || $tokens === []) {
            return ['results' => [], 'total' => 0, 'shown' => 0];
        }
        // what was saved a moment ago and by a path that does not index: a small slice, by one search at a time (parallel searches would index the same rows); the job does the rest
        if ($this->db->lock($lock = self::FILL_LOCK . $this->db->prefix, 0)) {
            try {
                Search::complete($this->db, self::FILL);
            } finally {
                $this->db->unlock($lock);
            }
        }
        $dialect = $this->db->dialect();
        [$match, $matchParams] = Search::condition($dialect, $q);
        $first = '%' . addcslashes($tokens[0], '%_\\') . '%';
        $candidates = [];
        $total = 0;
        $kinds = [
            ['page', 'FROM {pages} WHERE visible = TRUE AND noindex = FALSE AND password_hash IS NULL AND deleted_at IS NULL AND ' . Members::notGated('page', 'page_id') . ' AND language = ?',
                [$language], 'page_id AS id, title, slug AS path, NULL AS published, SUBSTRING(search_text, 1, ' . self::READ . ') AS indexed', 'title', 'sort_order, page_id', $match, $matchParams],
            ['item', 'FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE k.detail = TRUE AND p.visible = TRUE AND p.noindex = FALSE AND p.deleted_at IS NULL AND ' . Members::notGated('item', 'p.item_id') . ' AND p.language = ?',
                [$language], 'p.item_id AS id, p.name AS title, ' . "CONCAT(k.slug, '/', p.slug)" . ' AS path, NULL AS published, SUBSTRING(p.search_text, 1, ' . self::READ . ') AS indexed', 'p.name', 'p.sort_order, p.item_id', $match, $matchParams],
        ];
        if ($this->news) {
            $kinds[] = ['news', 'FROM {news} c WHERE c.noindex = FALSE AND ' . NewsRepository::publishedIn($language), [], 'c.news_id AS id, c.title, ' . "CONCAT('news/', c.slug)" . ' AS path, c.published_at AS published, SUBSTRING(c.search_text, 1, ' . self::READ . ') AS indexed',
                'c.title', 'c.published_at DESC, c.news_id DESC', '(' . $match . ' OR ' . $dialect->likeInsensitive('c.title') . ')', [...$matchParams, '%' . addcslashes($q, '%_\\') . '%']];
        }
        foreach ($kinds as [$kind, $from, $fromParams, $select, $title, $order, $where, $whereParams]) {
            $params = [...$fromParams, ...$whereParams];
            $rows = $this->db->all(
                "SELECT {$select} {$from} AND {$where} ORDER BY CASE WHEN " . $dialect->likeInsensitive($title) . " THEN 0 ELSE 1 END, {$order} " . $dialect->limit(self::CANDIDATES + 1),
                [...$params, $first],
            );
            if (count($rows) > self::CANDIDATES) {
                $total += (int) $this->db->value("SELECT COUNT(*) {$from} AND {$where}", $params);
                $rows = array_slice($rows, 0, self::CANDIDATES);
            } else {
                $total += count($rows);
            }
            foreach ($rows as $row) {
                $candidates[] = ['kind' => $kind, 'id' => (int) $row['id'], 'title' => (string) $row['title'], 'path' => (string) $row['path'], 'date' => $row['published'] === null ? null : (string) $row['published'], 'indexed' => (string) $row['indexed']];
            }
        }

        return ['results' => $this->rank($candidates, $tokens, $homePageId), 'total' => $total, 'shown' => count($candidates)];
    }

    /**
     * Best first: a word in the title weighs most, then how often the words occur in the text; on a tie the pages come first, then items, then news,
     * each in the order its query gave (sort order, newest first).
     *
     * @param list<array<string, mixed>> $candidates
     * @param list<string> $tokens
     * @return list<array{kind: string, title: string, path: string, plain: string, snippet: string, date: ?string}>
     */
    private function rank(array $candidates, array $tokens, int $homePageId): array
    {
        $score = [];
        $order = [];
        foreach ($candidates as $i => $c) {
            $title = Search::normalize($c['title']);
            $score[] = array_sum(array_map(fn (string $t): int => (str_contains($title, $t) ? 100 : 0) + min(20, substr_count((string) $c['indexed'], $t)), $tokens));
            $order[] = $i;
        }
        array_multisort($score, SORT_DESC, $order, SORT_ASC, $candidates);

        return array_map(fn (array $c): array => ['kind' => $c['kind'], 'id' => $c['id'], 'title' => $c['title'], 'path' => $c['kind'] === 'page' && $c['id'] === $homePageId ? '' : $c['path'], 'plain' => '', 'snippet' => '', 'date' => $c['date']], $candidates);
    }

    /**
     * Adds the snippets (safe HTML with the matched words in <mark>) and the plain text of a slice of the ranked list: the text comes
     * from the row itself, not from the index, so the snippet shows the original letters.
     *
     * @param list<array<string, mixed>> $slice
     * @return list<array<string, mixed>>
     */
    public function snippets(array $slice, string $q): array
    {
        $tokens = Search::tokens($q);
        foreach (['page' => ['pages', 'page_id'], 'news' => ['news', 'news_id']] as $kind => [$table, $key]) {
            $ids = array_column(array_filter($slice, fn (array $r): bool => $r['kind'] === $kind), 'id');
            if ($ids === []) {
                continue;
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $columns = $kind === 'page' ? 'page_id AS id, text AS body' : 'news_id AS id, intro, text';
            $rows = array_column($this->db->all("SELECT {$columns} FROM {{$table}} WHERE {$key} IN ({$in})", $ids), null, 'id');
            foreach ($slice as &$r) {
                if ($r['kind'] === $kind && isset($rows[$r['id']])) {
                    $r['plain'] = SearchSnippet::plain($kind === 'page' ? (string) $rows[$r['id']]['body'] : $rows[$r['id']]['intro'] . ' ' . $rows[$r['id']]['text']);
                }
            }
            unset($r);
        }
        $items = array_column(array_filter($slice, fn (array $r): bool => $r['kind'] === 'item'), 'id');
        if ($items !== []) {
            $in = implode(',', array_fill(0, count($items), '?'));
            $rows = array_column($this->db->all("SELECT p.item_id AS id, p.data, k.fields FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE p.item_id IN ({$in})", $items), null, 'id');
            foreach ($slice as &$r) {
                if ($r['kind'] === 'item' && isset($rows[$r['id']])) {
                    $r['plain'] = SearchSnippet::plain(Search::itemText((string) $rows[$r['id']]['data'], (string) $rows[$r['id']]['fields']));
                }
            }
            unset($r);
        }
        foreach ($slice as &$r) {
            $r['snippet'] = SearchSnippet::html((string) $r['plain'], $tokens);
        }
        unset($r);

        return $slice;
    }
}
