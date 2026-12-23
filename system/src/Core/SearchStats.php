<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Front\Stats;

/**
 * What visitors search for on the site, counted like the other statistics, without cookies and without anything about the visitor: per
 * day and term (as the search index folds it) the number of searches and of those that found nothing – the terms the site has no answer for.
 * Not counted: signed-in people, crawlers and checks, requests the browser makes in advance (Front\Stats::isPrefetch), a query that looks like an
 * address (an e-mail address, a web address) or a phone or other long number a person might not want kept, a visitor's searches over DAILY_CAP
 * a day, and a search while the Statistics feature is off. Kept 400 days; the daily job "cleanup" deletes the older rows.
 */
final class SearchStats
{
    public const int KEPT_DAYS = 400;

    /** Rows shown per list in Statistics and get_stats. */
    public const int LIMIT = 20;

    /** The searches one visitor (an address, not kept) stores in a day: the rest is searched but not counted, so nobody can fill the table with junk terms. */
    public const int DAILY_CAP = 100;

    /** Counts one search (its first page) of $found rows. */
    public static function record(App $app, string $q, int $found): void
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        // not Stats::isAdvance(): that one is written for the script's beacon and refuses everything but an empty Sec-Fetch-Dest, while a browser
        // submitting the search form is a navigation (document, same-origin; a bookmark is none, a link cross-site)
        if (!Stats::isOn($app) || $ua === '' || Stats::isBot($ua) || Stats::isPrefetch($_SERVER) || $app->auth()->user() !== null) {
            return;
        }
        $term = self::term($q);
        if ($term === null || Antispam::tally('search|' . $app->db()->prefix . '|' . Antispam::limitKey($app->request, $app->settings()), 'search-term', 86400) > self::DAILY_CAP) {
            return;
        }
        $app->db()->upsert('stats_searches', ['day' => date('Y-m-d'), 'term' => $term, 'searches' => 1, 'empty_searches' => $found === 0 ? 1 : 0], ['day', 'term'],
            ['searches' => '{old.searches} + 1', 'empty_searches' => '{old.empty_searches} + ' . ($found === 0 ? 1 : 0)]);
    }

    /** The term that is stored for a query: folded, at most 100 characters; null for what is not kept (an address, a long number, nothing). */
    public static function term(string $q): ?string
    {
        if (preg_match('/@|:\/\/|\bwww\./i', $q) === 1 || self::phoneLike($q)) {
            return null;
        }
        $term = mb_substr(Search::normalize($q), 0, 100);

        return $term === '' ? null : $term;
    }

    /**
     * Whether a query holds a number that looks like a phone number or another long number a person might not want kept: ten or more digits, seven
     * in a row, seven or more after a leading +, nine or more after a leading 0 (a trunk prefix; 09.00-18.00 is an opening time). A year range
     * (2024-2025), a time (9.00-18.00) or 12.345.67 is an ordinary search.
     */
    private static function phoneLike(string $q): bool
    {
        preg_match_all('/\+?[\d(][\d\s().\/-]*/', $q, $found);
        foreach ($found[0] as $sequence) {
            $digits = (string) preg_replace('/\D/', '', $sequence);
            if (strlen($digits) >= 10 || preg_match('/\d{7}/', $sequence) === 1
                || (str_starts_with($sequence, '+') && strlen($digits) >= 7) || (str_starts_with($digits, '0') && strlen($digits) >= 9)) {
                return true;
            }
        }

        return false;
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
