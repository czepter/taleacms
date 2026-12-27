<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * What is working (2.3): traffic, campaigns and devices from the own statistics, and the leads – enquiries, newsletter
 * sign-ups and pop-up conversions – with the pages, first pages of visits, campaigns and sites they came from.
 * Real-user speed (2.8, Core\WebVitals), contact clicks – calls, e-mails, WhatsApp (2.12, Core\Conversions) – and what the
 * search engines show the site for (2.13, Core\SearchData) join them.
 * One report for the Statistics screen and for Claude (MCP get_stats).
 * Counts only: no personal data leaves here.
 */
final class Report
{
    public const array PERIODS = [7, 30, 90, 365];

    /**
     * The few figures Home shows "at a glance": the totals of the period next to those of the period before it, visits per
     * day for the line, and the most viewed page. Cheaper than build(): no tables by page, campaign or device.
     *
     * @return array{period_days: int, totals: array<string, int>, previous: array<string, int>, conversion: ?float, visits_by_day: list<int>, counting_since: ?string, top_page: ?string}
     */
    public static function glance(Db $db, int $days, ?Settings $settings = null): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : 30;
        $since = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $before = date('Y-m-d', strtotime('-' . (2 * $days - 1) . ' days'));
        $sinceTime = $since . ' 00:00:00';
        $tomorrowTime = $tomorrow . ' 00:00:00';
        $beforeTime = $before . ' 00:00:00';

        $visits = $views = $prevVisits = $prevViews = 0;
        $traffic = [];
        foreach ($db->all('SELECT day, visits, views FROM {stats_days} WHERE day >= ? AND day < ? ORDER BY day', [$before, $tomorrow]) as $row) {
            $day = (string) $row['day'];
            $dayVisits = (int) $row['visits'];
            $dayViews = (int) $row['views'];
            if ($day >= $since) {
                $visits += $dayVisits;
                $views += $dayViews;
                $traffic[$day] = ($traffic[$day] ?? 0) + $dayVisits;
            } else {
                $prevVisits += $dayVisits;
                $prevViews += $dayViews;
            }
        }
        $enquiries = $db->one(
            "SELECT COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS current_n, COALESCE(SUM(CASE WHEN created_at < ? THEN 1 ELSE 0 END), 0) AS prev_n FROM {enquiries} WHERE deleted_at IS NULL AND category <> 'spam' AND created_at >= ? AND created_at < ?",
            [$sinceTime, $sinceTime, $beforeTime, $tomorrowTime],
        ) ?? [];
        $signups = $db->one(
            'SELECT COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS current_n, COALESCE(SUM(CASE WHEN created_at < ? THEN 1 ELSE 0 END), 0) AS prev_n FROM {subscribers} WHERE status = 1 AND created_at >= ? AND created_at < ?',
            [$sinceTime, $sinceTime, $beforeTime, $tomorrowTime],
        ) ?? [];
        $clickTypes = implode(', ', array_fill(0, count(Conversions::TYPES), '?'));
        $clicks = $db->one(
            "SELECT COALESCE(SUM(CASE WHEN day >= ? THEN count ELSE 0 END), 0) AS current_n, COALESCE(SUM(CASE WHEN day < ? THEN count ELSE 0 END), 0) AS prev_n FROM {stats_conversions} WHERE type IN ({$clickTypes}) AND day >= ? AND day < ?",
            [$since, $since, ...Conversions::TYPES, $before, $tomorrow],
        ) ?? [];

        $current = [
            'visits' => $visits,
            'views' => $views,
            'enquiries' => (int) ($enquiries['current_n'] ?? 0),
            'signups' => (int) ($signups['current_n'] ?? 0),
            'contact_clicks' => (int) ($clicks['current_n'] ?? 0),
        ];
        $previous = [
            'visits' => $prevVisits,
            'views' => $prevViews,
            'enquiries' => (int) ($enquiries['prev_n'] ?? 0),
            'signups' => (int) ($signups['prev_n'] ?? 0),
            'contact_clicks' => (int) ($clicks['prev_n'] ?? 0),
        ];
        $byDay = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $byDay[] = (int) ($traffic[date('Y-m-d', strtotime("-{$i} days"))] ?? 0);
        }
        $top = $db->value('SELECT path FROM {stats_pages} WHERE day >= ? GROUP BY path ORDER BY SUM(views) DESC LIMIT 1', [$since]);

        return [
            'period_days' => $days,
            'totals' => $current,
            'previous' => $previous,
            'conversion' => $current['visits'] > 0 ? round(100 * ($current['enquiries'] + $current['signups']) / $current['visits'], 1) : null,
            'visits_by_day' => $byDay,
            'counting_since' => \Talea\Front\Stats::countingChange($db, $settings ?? new Settings($db)),
            'top_page' => $top === null || $top === false ? null : (string) $top,
        ];
    }

    /** @return array<string, mixed> */
    public static function build(Db $db, int $days): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : 30;
        $since = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $sinceTime = $since . ' 00:00:00';
        $sum = fn (string $sql, array $params = []): int => (int) $db->value($sql, $params);

        $traffic = $db->pairs('SELECT day, CONCAT(visits, \':\', views) FROM {stats_days} WHERE day >= ?', [$since]);
        $enquiriesByDay = $db->pairs('SELECT DATE(created_at), COUNT(*) FROM {enquiries} WHERE deleted_at IS NULL AND category <> \'spam\' AND created_at >= ? GROUP BY DATE(created_at)', [$sinceTime]);
        $signupsByDay = $db->pairs('SELECT DATE(created_at), COUNT(*) FROM {subscribers} WHERE created_at >= ? AND status = 1 GROUP BY DATE(created_at)', [$sinceTime]);
        $daysOut = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-{$i} days"));
            [$visits, $views] = array_map(intval(...), explode(':', $traffic[$day] ?? '0:0'));
            $daysOut[] = ['day' => $day, 'visits' => $visits, 'views' => $views, 'enquiries' => (int) ($enquiriesByDay[$day] ?? 0), 'signups' => (int) ($signupsByDay[$day] ?? 0)];
        }
        $visits = array_sum(array_column($daysOut, 'visits'));
        $enquiries = array_sum(array_column($daysOut, 'enquiries'));
        $signups = array_sum(array_column($daysOut, 'signups'));

        // leads by where they came from; the page of the form counts both enquiries and sign-ups
        $leadsBy = function (string $enquiryColumn, ?string $signupColumn) use ($db, $sinceTime): array {
            $rows = [];
            foreach ($db->all("SELECT {$enquiryColumn} AS k, COUNT(*) AS n FROM {enquiries} WHERE deleted_at IS NULL AND category <> 'spam' AND created_at >= ? AND {$enquiryColumn} <> '' GROUP BY {$enquiryColumn}", [$sinceTime]) as $r) {
                $rows[$r['k']]['enquiries'] = (int) $r['n'];
            }
            if ($signupColumn !== null) {
                foreach ($db->all("SELECT {$signupColumn} AS k, COUNT(*) AS n FROM {subscribers} WHERE created_at >= ? AND status = 1 AND {$signupColumn} <> '' GROUP BY {$signupColumn}", [$sinceTime]) as $r) {
                    $rows[$r['k']]['signups'] = (int) $r['n'];
                }
            }

            return $rows;
        };
        $views = $db->pairs('SELECT path, SUM(views) FROM {stats_pages} WHERE day >= ? GROUP BY path', [$since]);
        $pages = [];
        foreach ($leadsBy('page', 'source') as $path => $n) {
            $path = (string) parse_url((string) $path, PHP_URL_PATH);
            $pages[$path] = ['enquiries' => ($pages[$path]['enquiries'] ?? 0) + ($n['enquiries'] ?? 0), 'signups' => ($pages[$path]['signups'] ?? 0) + ($n['signups'] ?? 0)];
        }
        // contact clicks (2.12, Core\Conversions): calls, e-mails and WhatsApp next to the form leads of every page – a page with
        // nothing but a phone number brings leads the forms never see
        $clicks = Conversions::summary($db, $since);
        $noClicks = ['calls' => 0, 'emails' => 0, 'whatsapp' => 0];
        $clicksByPage = array_map(fn (array $p): array => array_intersect_key($p, $noClicks), array_column($clicks['by_page'], null, 'path'));
        $topPages = [];
        foreach ($views as $path => $n) {
            $topPages[$path] = ['path' => $path, 'views' => (int) $n] + ($pages[$path] ?? ['enquiries' => 0, 'signups' => 0]) + ($clicksByPage[$path] ?? $noClicks);
        }
        foreach ($pages as $path => $n) {
            $topPages[$path] ??= ['path' => $path, 'views' => 0] + $n + ($clicksByPage[$path] ?? $noClicks);
        }
        foreach ($clicksByPage as $path => $n) {
            $topPages[$path] ??= ['path' => $path, 'views' => 0, 'enquiries' => 0, 'signups' => 0] + $n;
        }
        usort($topPages, fn (array $a, array $b): int => [$b['enquiries'] + $b['signups'] + Conversions::total($b), $b['views']] <=> [$a['enquiries'] + $a['signups'] + Conversions::total($a), $a['views']]);
        $topPages = array_map(fn (array $p): array => $p + ['conversion' => $p['views'] > 0 ? round(100 * ($p['enquiries'] + $p['signups']) / $p['views'], 1) : null], array_slice($topPages, 0, 20));

        $campaignVisits = $db->pairs('SELECT campaign, SUM(visits) FROM {stats_campaigns} WHERE day >= ? GROUP BY campaign', [$since]);
        $campaigns = [];
        foreach ($leadsBy('campaign', 'campaign') as $utm => $n) {
            $name = \Talea\Front\Forms::campaignText((string) $utm);
            $campaigns[$name] = ['enquiries' => ($campaigns[$name]['enquiries'] ?? 0) + ($n['enquiries'] ?? 0), 'signups' => ($campaigns[$name]['signups'] ?? 0) + ($n['signups'] ?? 0)];
        }
        $campaignRows = [];
        foreach (array_unique([...array_keys($campaignVisits), ...array_keys($campaigns)]) as $name) {
            $campaignRows[] = ['campaign' => (string) $name, 'visits' => (int) ($campaignVisits[$name] ?? 0)] + ($campaigns[$name] ?? ['enquiries' => 0, 'signups' => 0]);
        }
        usort($campaignRows, fn (array $a, array $b): int => [$b['enquiries'] + $b['signups'], $b['visits']] <=> [$a['enquiries'] + $a['signups'], $a['visits']]);

        $list = fn (array $rows, string $key): array => array_map(fn (string $k, array $n): array => [$key => $k] + $n + ['enquiries' => 0, 'signups' => 0], array_keys($rows), $rows);

        return [
            'period_days' => $days,
            'totals' => ['visits' => $visits, 'views' => array_sum(array_column($daysOut, 'views')), 'enquiries' => $enquiries, 'signups' => $signups,
                'conversion' => $visits > 0 ? round(100 * ($enquiries + $signups) / $visits, 2) : null],
            'days' => $daysOut,
            // the day visits began to be counted by the browser's beacon (Front\Stats), when older figures exist: the break in the chart
            'counting_since' => \Talea\Front\Stats::countingChange($db, new Settings($db)),
            'pages' => $topPages,
            'landing_pages' => $list($leadsBy('landing_page', 'landing_page'), 'path'),
            'campaigns' => array_slice($campaignRows, 0, 20),
            'referrers' => array_map(fn (array $r): array => ['site' => $r['source'], 'visits' => (int) $r['n']],
                $db->all('SELECT source, SUM(count) AS n FROM {stats_sources} WHERE day >= ? GROUP BY source ORDER BY n DESC LIMIT 15', [$since])),
            'referrers_of_enquiries' => $list($leadsBy('referrer', null), 'site'),
            'devices' => array_map(fn (array $r): array => ['device' => $r['device'], 'visits' => (int) $r['n']],
                $db->all('SELECT device, SUM(visits) AS n FROM {stats_devices} WHERE day >= ? GROUP BY device ORDER BY n DESC', [$since])),
            'forms' => array_map(fn (array $r): array => ['form' => $r['form'], 'enquiries' => (int) $r['n']],
                $db->all('SELECT form, COUNT(*) AS n FROM {enquiries} WHERE deleted_at IS NULL AND category <> \'spam\' AND created_at >= ? GROUP BY form ORDER BY n DESC LIMIT 20', [$sinceTime])),
            // pop-up counters are kept since the pop-up was made (or reset), not per day
            'popups' => array_map(fn (array $r): array => ['popup' => $r['name'], 'active' => (bool) $r['active'], 'views' => (int) $r['impressions'], 'closes' => (int) $r['closes'],
                'conversions' => (int) $r['conversions'], 'conversion' => (int) $r['impressions'] > 0 ? round(100 * (int) $r['conversions'] / (int) $r['impressions'], 1) : null],
                $db->all('SELECT name, active, impressions, closes, conversions FROM {popups} ORDER BY conversions DESC, impressions DESC LIMIT 20')),
            'news' => array_map(fn (array $r): array => ['id' => $r['public_id'], 'title' => $r['title'], 'views' => (int) $r['n']],
                $db->all('SELECT c.public_id, c.title, SUM(s.views) AS n FROM {stats_news} s JOIN {news} c ON c.news_id = s.news_id WHERE s.day >= ? GROUP BY c.news_id, c.public_id, c.title ORDER BY n DESC LIMIT 10', [$since])),
            // real-user speed (2.8): p75 of LCP (ms), CLS and INP (ms) per page with Google's rating – good | needs_improvement | poor
            'web_vitals' => WebVitals::pages($db, $since),
            // contact clicks (2.12): calls, e-mails and WhatsApp in total and by page, each counted once per visitor, page and day
            'contact_clicks' => array_intersect_key($clicks, $noClicks) + ['by_page' => array_slice($clicks['by_page'], 0, 20)],
            // what visitors search for on the site (Core\SearchStats): the terms, and the terms that found nothing
            'site_searches' => SearchStats::top($db, $since),
            // search engines (2.13, Core\SearchData): the latest snapshot of the period per engine – queries, pages, Google's sitemaps
            'search' => SearchData::report($db, $since),
        ];
    }
}
