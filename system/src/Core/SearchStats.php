<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Front\Stats;

/**
 * What visitors search for on the site, counted like the other statistics, without cookies and without anything about the visitor: per
 * day and term (as the search index folds it) the number of searches and of those that found nothing – the terms the site has no answer for.
 * Not counted: signed-in people, crawlers and checks, requests the browser makes in advance (Front\Stats::isAdvance), a query that looks like an
 * address (an e-mail address, a web address) or a number a person might not want kept (seven or more digits), and a search while the
 * Statistics feature is off. Kept 400 days; the daily job "cleanup" deletes the older rows.
 */
final class SearchStats
{
    public const int KEPT_DAYS = 400;

    /** Rows shown per list in Statistics and get_stats. */
    public const int LIMIT = 20;

    /** Counts one search (its first page) of $found rows. */
    public static function record(App $app, string $q, int $found): void
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (!Stats::isOn($app) || $ua === '' || Stats::isBot($ua) || Stats::isAdvance($_SERVER) || $app->auth()->user() !== null) {
            return;
        }
        $term = self::term($q);
        if ($term === null) {
            return;
        }
        $app->db()->upsert('stats_searches', ['day' => date('Y-m-d'), 'term' => $term, 'searches' => 1, 'empty_searches' => $found === 0 ? 1 : 0], ['day', 'term'],
            ['searches' => '{old.searches} + 1', 'empty_searches' => '{old.empty_searches} + ' . ($found === 0 ? 1 : 0)]);
    }

    /** The term that is stored for a query: folded, at most 100 characters; null for what is not kept (an address, a long number, nothing). */
    public static function term(string $q): ?string
    {
        if (preg_match('/@|:\/\/|\bwww\./i', $q) === 1 || preg_match('/(\d[\s.\/-]?){7,}/', $q) === 1) {
            return null;
        }
        $term = mb_substr(Search::normalize($q), 0, 100);

        return $term === '' ? null : $term;
    }

    /**
     * The most searched terms and the most searched terms that found nothing since a day.
     *
     * @return array{terms: list<array{term: string, searches: int}>, empty: list<array{term: string, searches: int}>}
     */
    public static function top(Db $db, string $since): array
    {
        $rows = fn (string $sum, string $having): array => array_map(fn (array $r): array => ['term' => (string) $r['term'], 'searches' => (int) $r['n']],
            $db->all("SELECT term, SUM({$sum}) AS n FROM {stats_searches} WHERE day >= ? GROUP BY term HAVING SUM({$sum}) > {$having} ORDER BY n DESC, term LIMIT " . self::LIMIT, [$since]));

        return ['terms' => $rows('searches', '0'), 'empty' => $rows('empty_searches', '0')];
    }

    /** Deletes what is older than the days kept; the number of rows removed. */
    public static function prune(Db $db): int
    {
        return $db->run('DELETE FROM {stats_searches} WHERE day < CURRENT_DATE - INTERVAL ' . self::KEPT_DAYS . ' DAY')->rowCount();
    }
}
