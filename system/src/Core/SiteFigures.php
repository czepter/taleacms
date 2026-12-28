<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The owner's overview (Sites area → Overview, multisite): the figures of every set-up site next to each other for 7 and 30 days, read
 * from each site's own tables. The numbers are those of the Statistics screen (Core\Report::glance); only the bookings are added.
 */
final class SiteFigures
{
    public const array PERIODS = [7, 30];

    /**
     * @param array<string, mixed>|null $user whoever asks: only the sites they may work on are listed (nobody given = all)
     * @return array{sites: list<array{site_id: int, public_id: string, name: string, status: string, periods: array<int, array<string, int|float|null>>}>, totals: array<int, array<string, int|float|null>>}
     */
    public static function overview(Db $db, ?array $user = null): array
    {
        $sites = [];
        $totals = array_fill_keys(self::PERIODS, ['visits' => 0, 'views' => 0, 'enquiries' => 0, 'bookings' => 0, 'signups' => 0]);
        $allowed = Sites::limitedTo($db, $user); // roles per site (queried once)
        $rows = [];
        foreach (Sites::overview($db, false) as $s) {
            if (!$s['ready'] || $s['status'] === 'trashed' || ($allowed !== null && !in_array((int) $s['site_id'], $allowed, true))) {
                continue;
            }
            $rows[] = $s;
        }
        $effective = Sites::effectiveStatuses($db, $rows);
        foreach ($rows as $s) {
            $siteDb = $db->forSite((string) $s['prefix']);
            $periods = self::periods($siteDb, self::PERIODS);
            foreach (self::PERIODS as $days) {
                foreach ($totals[$days] as $key => $sum) {
                    $totals[$days][$key] = $sum + (int) $periods[$days][$key];
                }
            }
            $sites[] = ['site_id' => (int) $s['site_id'], 'public_id' => (string) $s['public_id'], 'name' => $s['name'] !== '' ? (string) $s['name'] : (string) $s['slug'], 'status' => $effective[(int) $s['site_id']] ?? (string) $s['status'], 'periods' => $periods];
        }
        foreach ($totals as $days => $t) {
            $totals[$days]['conversion'] = self::rate($t['enquiries'] + $t['signups'], $t['visits']);
        }

        return ['sites' => $sites, 'totals' => $totals];
    }

    /** @return array<string, int|float|null> visits, views, enquiries, bookings, signups of the last $days days (today included) of one site and the conversion rate in percent */
    public static function figures(Db $db, int $days): array
    {
        $days = in_array($days, Report::PERIODS, true) ? $days : 30;

        return self::periods($db, [$days])[$days];
    }

    /**
     * Computes figures for all requested periods of one site in 4 conditional-sum queries (one per table).
     *
     * @param non-empty-list<int> $periodDays
     * @return array<int, array<string, int|float|null>>
     */
    private static function periods(Db $db, array $periodDays): array
    {
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $tomorrowTime = $tomorrow . ' 00:00:00';
        $sinceDays = [];
        $sinceTimes = [];
        foreach ($periodDays as $i => $days) {
            $day = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
            $sinceDays[$i] = $day;
            $sinceTimes[$i] = $day . ' 00:00:00';
        }
        $oldestDay = min($sinceDays);
        $oldestTime = $oldestDay . ' 00:00:00';

        $statsSelects = [];
        $statsParams = [];
        $countSelects = [];
        foreach ($sinceDays as $i => $day) {
            $statsSelects[] = "COALESCE(SUM(CASE WHEN day >= ? THEN visits ELSE 0 END), 0) AS visits_{$i}, COALESCE(SUM(CASE WHEN day >= ? THEN views ELSE 0 END), 0) AS views_{$i}";
            $statsParams[] = $day;
            $statsParams[] = $day;
            $countSelects[] = "COALESCE(SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END), 0) AS p_{$i}";
        }
        $countCols = implode(', ', $countSelects);

        $stats = $db->one('SELECT ' . implode(', ', $statsSelects) . ' FROM {stats_days} WHERE day >= ? AND day < ?', [...$statsParams, $oldestDay, $tomorrow]) ?? [];
        $enquiries = $db->one("SELECT {$countCols} FROM {enquiries} WHERE deleted_at IS NULL AND category <> 'spam' AND created_at >= ? AND created_at < ?", [...$sinceTimes, $oldestTime, $tomorrowTime]) ?? [];
        $signups = $db->one("SELECT {$countCols} FROM {subscribers} WHERE status = 1 AND created_at >= ? AND created_at < ?", [...$sinceTimes, $oldestTime, $tomorrowTime]) ?? [];
        $bookings = $db->one("SELECT {$countCols} FROM {bookings} WHERE created_at >= ?", [...$sinceTimes, $oldestTime]) ?? [];

        $out = [];
        foreach ($periodDays as $i => $days) {
            $visits = (int) ($stats['visits_' . $i] ?? 0);
            $views = (int) ($stats['views_' . $i] ?? 0);
            $enq = (int) ($enquiries['p_' . $i] ?? 0);
            $book = (int) ($bookings['p_' . $i] ?? 0);
            $sign = (int) ($signups['p_' . $i] ?? 0);
            $out[$days] = [
                'visits' => $visits,
                'views' => $views,
                'enquiries' => $enq,
                'bookings' => $book,
                'signups' => $sign,
                'conversion' => self::rate($enq + $sign, $visits),
            ];
        }

        return $out;
    }

    private static function rate(int $leads, int $visits): ?float
    {
        return $visits > 0 ? round(100 * $leads / $visits, 1) : null;
    }
}
