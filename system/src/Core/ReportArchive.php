<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The archive of the monthly reports (#161, table tl_monthly_reports): once a month has turned, the background job report_archive
 * builds the previous month (MonthlyReport::build) and keeps it – whether or not the report goes out by e-mail – because what
 * the report is built from is kept 30 to 180 days only (the undo journal a month, the change log and the events half a year).
 * A month is stored once and never rebuilt; KEEP_MONTHS are kept, older rows are deleted. Nothing exists for the months before
 * the archive did.
 *
 * The JSON is what Settings → Reports prints (Core\ReportPage), what the e-mail of that month is written from and what Claude
 * reads with get_monthly_report. Counts, titles and page paths only, never personal data (MonthlyReport::scrub).
 */
final class ReportArchive
{
    /** How many months are kept: two years of reports. */
    public const int KEEP_MONTHS = 24;

    /** A month as the archive, the admin address and MCP name it. */
    public const string MONTH_PATTERN = '/^\d{4}-(0[1-9]|1[0-2])$/';

    /**
     * The earliest month ('YYYY-MM') this site reliably existed in, or null when no reliable creation date is known.
     *
     * Further sites (site_id > 1) always get their real creation timestamp from Sites::add() (preserved across transfers).
     * For site 1, {sites}.created_at may have been backfilled by the CreateSites migration on an older installation, so
     * it is only treated as reliable when no earlier migrations, statistics, logs or reports predate it. Existing
     * installations without a reliable creation date return null so no real reports are hidden.
     */
    public static function createdMonth(Db $db): ?string
    {
        if (!$db->tableExists('sites')) {
            return null;
        }
        $siteId = Sites::currentId($db);
        $raw = $db->value('SELECT created_at FROM {sites} WHERE site_id = ?', [$siteId]);
        if (!is_string($raw) || preg_match('/^(\d{4}-(0[1-9]|1[0-2]))-\d{2}/', trim($raw), $m) !== 1 || (int) substr($m[1], 0, 4) < 2000) {
            return null;
        }
        $createdMonth = $m[1];
        $createdAt = trim($raw);
        if ($siteId === 1) {
            if ($db->tableExists('migrations')) {
                $minMigration = $db->value('SELECT MIN(start_time) FROM {migrations} WHERE start_time IS NOT NULL');
                if (is_string($minMigration) && preg_match('/^\d{4}-(0[1-9]|1[0-2])/', trim($minMigration), $mm) === 1 && $mm[0] < $createdMonth) {
                    return null;
                }
            }
            if ($db->tableExists('stats_days')) {
                $minDay = $db->value('SELECT MIN(day) FROM {stats_days}');
                if (is_string($minDay) && preg_match('/^\d{4}-(0[1-9]|1[0-2])/', trim($minDay), $md) === 1 && $md[0] < $createdMonth) {
                    return null;
                }
            }
            if ($db->tableExists('monthly_reports') && $db->value('SELECT 1 FROM {monthly_reports} WHERE month < ? AND created_at < ? LIMIT 1', [$createdMonth, $createdAt]) !== null) {
                return null;
            }
            foreach (['change_log', 'events'] as $table) {
                if ($db->tableExists($table)) {
                    $minAt = $db->value('SELECT MIN(created_at) FROM {' . $table . '}');
                    if (is_string($minAt) && preg_match('/^\d{4}-(0[1-9]|1[0-2])/', trim($minAt), $ma) === 1 && $ma[0] < $createdMonth) {
                        return null;
                    }
                }
            }
        }

        return $createdMonth;
    }

    /** Whether the site existed in the given 'YYYY-MM' month (creation month counts; unknown creation date allows any valid month). */
    public static function existedInMonth(Db $db, string $month): bool
    {
        if (preg_match(self::MONTH_PATTERN, $month) !== 1) {
            return false;
        }
        $created = self::createdMonth($db);

        return $created === null || $month >= $created;
    }

    /**
     * When the first report will appear ('YYYY-MM', e.g. '2027-01' for a site created in '2026-12') while the previous
     * month still predates the site's creation; null once at least one completed month exists (or creation date is unknown).
     */
    public static function firstAvailableMonth(Db $db, ?\DateTimeImmutable $now = null): ?string
    {
        $created = self::createdMonth($db);
        if ($created === null) {
            return null;
        }
        $previous = MonthlyReport::previousMonth($now ?? new \DateTimeImmutable())->format('Y-m');
        if ($previous >= $created) {
            return null;
        }

        return (new \DateTimeImmutable($created . '-01'))->modify('first day of next month')->format('Y-m');
    }

    /**
     * Every stored month in which the site existed, the newest first. Pre-creation rows are hidden without deleting them.
     *
     * @return list<array{id: string, month: string, created_at: string}>
     */
    public static function months(Db $db): array
    {
        $created = self::createdMonth($db);
        $rows = $created === null
            ? $db->all('SELECT public_id, month, created_at FROM {monthly_reports} ORDER BY month DESC')
            : $db->all('SELECT public_id, month, created_at FROM {monthly_reports} WHERE month >= ? ORDER BY month DESC', [$created]);

        return array_map(static fn (array $r): array => ['id' => (string) $r['public_id'], 'month' => (string) $r['month'], 'created_at' => (string) $r['created_at']], $rows);
    }

    /**
     * One stored month with its data, null when it is not stored (or the month is not YYYY-MM, or predates the site's creation).
     *
     * @return array{id: string, month: string, created_at: string, data: array<string, mixed>}|null
     */
    public static function get(Db $db, string $month): ?array
    {
        if (!self::existedInMonth($db, $month)) {
            return null;
        }
        $row = $db->one('SELECT public_id, month, created_at, data FROM {monthly_reports} WHERE month = ?', [$month]);
        if ($row === null) {
            return null;
        }
        $data = json_decode((string) $row['data'], true);

        return ['id' => (string) $row['public_id'], 'month' => (string) $row['month'], 'created_at' => (string) $row['created_at'], 'data' => is_array($data) ? $data : ['month' => $month]];
    }

    /** The oldest visible stored month ('' = none yet) – the admin says honestly from when reports exist. */
    public static function firstMonth(Db $db): string
    {
        $created = self::createdMonth($db);
        $sql = $created === null ? 'SELECT MIN(month) FROM {monthly_reports}' : 'SELECT MIN(month) FROM {monthly_reports} WHERE month >= ?';

        return (string) ($db->value($sql, $created === null ? [] : [$created]) ?? '');
    }

    /** Builds a month and stores it unless it is stored already (two runs at once: the unique month keeps the first). Returns whether a row was added. */
    public static function store(App $app, \DateTimeImmutable $monthStart): bool
    {
        // collected in the site's default language, like the e-mail – the texts of System status are stored as they read
        $s = $app->settings();
        $data = Language::runWith(Language::defaults($s), fn (): array => MonthlyReport::build($app, $monthStart), 'admin-', Language::normalizeRegister($s->get('german_register')));

        return $app->db()->insertIgnore('monthly_reports', ['public_id' => Uuid::v4(), 'month' => $monthStart->format('Y-m'), 'created_at' => date('Y-m-d H:i:s'),
            'data' => (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }

    /** The oldest month still kept at the given moment: the KEEP_MONTHS months before the current one. */
    public static function oldestKept(\DateTimeImmutable $now): string
    {
        return $now->modify('first day of this month')->modify('-' . self::KEEP_MONTHS . ' months')->format('Y-m');
    }

    /** Deletes the months older than KEEP_MONTHS before the given moment. Returns how many went. */
    public static function prune(Db $db, \DateTimeImmutable $now): int
    {
        return $db->run('DELETE FROM {monthly_reports} WHERE month < ?', [self::oldestKept($now)])->rowCount();
    }

    /** One run of the job (Core\Scheduler, hourly, also on visits): stores the previous month once (if the site existed then) and keeps KEEP_MONTHS. */
    public static function runIfDue(App $app, ?\DateTimeImmutable $now = null): string
    {
        $db = $app->db();
        $now ??= new \DateTimeImmutable();
        $month = MonthlyReport::previousMonth($now);
        $key = $month->format('Y-m');
        if ($db->value('SELECT 1 FROM {monthly_reports} WHERE month = ? LIMIT 1', [$key]) !== null) {
            return 'stored already';
        }
        if (!self::existedInMonth($db, $key)) {
            return 'too new';
        }
        $stored = self::store($app, $month);
        $pruned = $stored ? self::prune($db, $now) : 0;

        return ($stored ? 'stored ' . $key : 'stored already') . ($pruned > 0 ? ', removed ' . $pruned : '');
    }
}
