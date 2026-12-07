<?php

declare(strict_types=1);

namespace Talea\Mcp\Handlers;

use Talea\Core\Extensions;
use Talea\Core\Search;
use Talea\Front\SiteSearch;

/**
 * MCP tool search_site: the ranked list the site's own search gives a visitor (Front\SiteSearch), so Claude finds what is on the site
 * by the words a visitor would use. It answers only with what a visitor may find – published, not hidden from search engines, not password
 * protected, not gated – and never with drafts; to look through drafts and hidden pages use list_pages with `search`. Part of Mcp\Tools.
 *
 * @phpstan-ignore trait.unused
 */
trait SearchTools
{
    /** search_site */
    private function toolSearchSite(string $name, array $a): mixed
    {
        $q = trim(mb_substr((string) ($a['query'] ?? ''), 0, 100));
        if (!Search::isQuery($q)) {
            throw new \InvalidArgumentException('Give "query": at least 3 characters (one is enough in Chinese, Japanese and Korean).');
        }
        $language = strtolower(trim((string) ($a['language'] ?? '')));
        if ($language !== '' && preg_match('/^' . \Talea\Core\Language::TAG . '$/', $language) !== 1) {
            throw new \InvalidArgumentException('"language" is a language code such as de or pt-br; empty = the default language.');
        }
        $limit = max(1, min(20, (int) ($a['limit'] ?? 10)));
        $db = $this->app->db();
        $home = $this->app->settings()->int('home_page');
        if ($language !== '') {
            $home = (int) $db->value('SELECT page_id FROM {pages} WHERE translation_of = ? AND language = ? AND deleted_at IS NULL', [$home, $language]);
        }
        $search = new SiteSearch($db, Extensions::isEnabled($this->app->settings(), 'news'));
        $found = $search->run($q, $language, $home);
        $results = [];
        foreach ($search->snippets(array_slice($found['results'], 0, $limit), $q) as $r) {
            $results[] = ['kind' => $r['kind'], 'title' => $r['title'],
                'url' => $this->app->request->origin() . $this->app->url(($language !== '' ? $language . '/' : '') . $r['path']),
                'excerpt' => \Talea\Core\SearchSnippet::excerpt((string) $r['plain'], Search::tokens($q)),
                'date' => $r['date'] === null ? null : substr($r['date'], 0, 10)];
        }

        return ['query' => $q, 'language' => $language, 'total' => $found['total'], 'results' => $results] + \Talea\Mcp\Untrusted::mark(['results']);
    }
}
