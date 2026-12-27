<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Front\Company;

/**
 * Opening hours with exceptions (2.10). The week stays in Business details (company_hours, as people write it); the
 * exceptions – holidays, a closed day, shorter hours – are dated rows in tl_hours_exceptions. From both the site knows
 * whether it is open now, the hours of today, shows a notice bar a few days ahead until an exception ends, and adds the
 * exceptions to the structured data (specialOpeningHoursSpecification).
 *
 * Times are in the site's time zone. The pure functions take the week, the exceptions and "now", so they are tested
 * without a database.
 *
 * A Claude connection limited to drafts saves an exception as PROPOSED (3.2, column proposed): exceptions() and find()
 * never return it, so the hours, the notice bar, the structured data, the Google sync, bookings and the door sign ignore
 * it until a person applies it (apply) or discards it (discard); proposed() lists them for the admin and for Claude.
 */
final class Hours
{
    public const array DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /** A range of hours: 9:00-12:00 (also 9-12, 9.00–12.00). */
    private const string RANGE = '/^(\d{1,2})(?:[:.](\d{2}))?\s*[-–—]\s*(\d{1,2})(?:[:.](\d{2}))?$/u';

    /**
     * The regular week from the settings: day => ranges [opens, closes] ("09:00", "17:00").
     *
     * @return array<string, list<array{0: string, 1: string}>>
     */
    public static function week(Settings $s): array
    {
        $week = array_fill_keys(self::DAYS, []);
        foreach (Company::parseOpeningHours($s->get('company_hours'), Language::defaults($s)) ?? [] as $row) {
            foreach ($row['days'] as $day) {
                $week[$day][] = [$row['from'], $row['to']];
            }
        }

        return $week;
    }

    /** Why a save is refused when a date is not a date, or the last day comes before the first one. */
    public const string DATES = 'Enter the dates as YYYY-MM-DD; the last day must not be before the first one.';

    /** Why a save is refused when an exception that is not closed has no hours. */
    public const string HOURS = 'Enter the hours of the exception, e.g. 9:00-12:00 (more ranges with a comma), or mark the days as closed.';

    /** Why a save is refused when the last day of the exception is over (the day is the day of the site's time zone). */
    public const string PAST = 'The last day of the exception has already passed. Enter today or a later date.';

    /** Shown when the stored hours cannot be read: after a change of the site language their day names were written in. */
    public const string NOT_UNDERSTOOD = 'The site does not understand the day names in the opening hours, so it works as if there were none. Write them again in the site language or as Mo, Tu, We, Th, Fr, Sa, Su.';

    /** False when Business details hold opening hours this site cannot read: nothing may be deleted elsewhere because of it. */
    public static function understood(Settings $s): bool
    {
        return Company::parseOpeningHours($s->get('company_hours'), Language::defaults($s)) !== null;
    }

    /**
     * Exceptions that have not ended yet (or all of them), the nearest first. $yesterday also lists the ones that ended yesterday: the
     * night of that day runs into today (a calculation of nights asks for them, a list for people does not).
     *
     * A failed read is an error here, never an empty list: a holiday must not become a normal open day.
     *
     * @return list<array{id: int, from: string, to: string, closed: bool, hours: string, note: string, notice_days: int}>
     */
    public static function exceptions(Db $db, bool $pastToo = false, bool $yesterday = false): array
    {
        $since = $pastToo ? '' : ($yesterday ? ' AND date_to >= ?' : ' AND date_to >= CURRENT_DATE');

        return array_map(self::row(...), $db->all('SELECT * FROM {hours_exceptions} WHERE proposed = FALSE' . $since . ' ORDER BY date_from, id LIMIT 200', $yesterday && !$pastToo ? [date('Y-m-d', strtotime('-1 day'))] : []));
    }

    /**
     * Per-Db memo of exceptionsForPage() (scoped to one Db instance = one request and one site).
     * Only successful reads are stored; failed reads (null) are never cached.
     *
     * @var \WeakMap<Db, array<string, list<array{id: int, from: string, to: string, closed: bool, hours: string, note: string, notice_days: int}>>>|null
     */
    private static ?\WeakMap $pageExceptions = null;

    /** Clears the per-Db memo of exceptionsForPage() after writes or in tests. */
    public static function forget(?Db $db = null): void
    {
        if (self::$pageExceptions === null) {
            return;
        }
        if ($db === null) {
            self::$pageExceptions = null;
        } else {
            unset(self::$pageExceptions[$db]);
        }
    }

    /**
     * The same for the pages of the site and the Google sync: null = they cannot be read (logged), so nothing is claimed about the hours,
     * nothing is sent and the page is not cached. $yesterday as in exceptions().
     *
     * @return list<array{id: int, from: string, to: string, closed: bool, hours: string, note: string, notice_days: int}>|null
     */
    public static function exceptionsForPage(Db $db, bool $yesterday = false): ?array
    {
        $key = ($yesterday ? '1:' : '0:') . date('Y-m-d');
        if (self::$pageExceptions !== null && isset(self::$pageExceptions[$db][$key])) {
            return self::$pageExceptions[$db][$key];
        }
        $rows = \Talea\Front\Cache::readable(fn (): array => self::exceptions($db, false, $yesterday));
        if ($rows !== null) {
            self::$pageExceptions ??= new \WeakMap();
            $entries = self::$pageExceptions[$db] ?? [];
            $entries[$key] = $rows;
            self::$pageExceptions[$db] = $entries;
        }

        return $rows;
    }

    /**
     * One exception by its id (past ones too – a sign may be printed after the fact), null when it does not exist.
     * Applied exceptions only, unless $proposed asks for a proposed one (3.2).
     *
     * @return array{id: int, from: string, to: string, closed: bool, hours: string, note: string, notice_days: int}|null
     */
    public static function find(Db $db, int $id, bool $proposed = false): ?array
    {
        $row = $id > 0 ? $db->one('SELECT * FROM {hours_exceptions} WHERE id = ? AND proposed = ' . ($proposed ? 'TRUE' : 'FALSE'), [$id]) : null;

        return $row === null ? null : self::row($row);
    }

    /**
     * Proposed exceptions that have not ended yet (3.2): saved by a drafts-only Claude connection, waiting for a person.
     *
     * @return list<array{id: int, from: string, to: string, closed: bool, hours: string, note: string, notice_days: int}>
     */
    public static function proposed(Db $db): array
    {
        return array_map(self::row(...), $db->all('SELECT * FROM {hours_exceptions} WHERE proposed = TRUE AND date_to >= CURRENT_DATE ORDER BY date_from, id LIMIT 200'));
    }

    /**
     * @param array<string, mixed> $r
     * @return array{id: int, from: string, to: string, closed: bool, hours: string, note: string, notice_days: int}
     */
    private static function row(array $r): array
    {
        return ['id' => (int) $r['id'], 'from' => (string) $r['date_from'], 'to' => (string) $r['date_to'], 'closed' => (int) $r['closed'] === 1,
            'hours' => (string) $r['hours'], 'note' => (string) $r['note'], 'notice_days' => (int) $r['notice_days']];
    }

    /**
     * Ranges of hours given as text ("9:00-12:00, 13-17"); null when one of them is not a range.
     *
     * @return list<array{0: string, 1: string}>|null
     */
    public static function parseRanges(string $text): ?array
    {
        $out = [];
        foreach (preg_split('/\s*[,;]\s*/', trim($text)) ?: [] as $part) {
            if ($part === '') {
                continue;
            }
            if (preg_match(self::RANGE, $part, $m) !== 1 || (int) $m[1] > 24 || (int) $m[3] > 24) {
                return null;
            }
            $out[] = [sprintf('%02d:%s', $m[1], $m[2] !== '' ? $m[2] : '00'), sprintf('%02d:%s', $m[3], ($m[4] ?? '') !== '' ? $m[4] : '00')];
        }

        return $out;
    }

    /** The longest range over midnight, in minutes, that is read as one night ("22:00-06:00" yes, "9-5" – 9 to 17 written another way – no). */
    private const int LONGEST_NIGHT = 18 * 60;

    /** "08:30" → 510; the hours may pass 24 ("26:00", see normalised()). */
    public static function minutes(string $hhmm): int
    {
        return (int) substr($hhmm, 0, 2) * 60 + (int) substr($hhmm, 3, 2);
    }

    /** 510 → "08:30"; 1560 → "26:00" (2:00 the next day). */
    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * A range of hours as minutes from the midnight of the day it opens: [opens, closes], the closing past 1440 when it runs over
     * midnight ("18:00-02:00" is [1080, 1560]). "18:00-00:00" and "18:00-24:00" close at midnight. null = no hours: "0:00-0:00" and
     * "9-9", a range over midnight of more than 18 hours ("9-5" is a typo for 9–17, not a night), an opening at 24:00 or later.
     * Takes the ranges as written and as normalised() gives them.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function extent(string $opens, string $closes): ?array
    {
        $from = self::minutes($opens);
        $to = self::minutes($closes);
        if ($from >= 1440) {
            return null;
        }
        if ($to === 0 && $from > 0) {
            $to = 1440;
        }
        if ($to > $from) {
            return $to <= 1440 || $to - $from <= self::LONGEST_NIGHT ? [$from, $to] : null;
        }

        return $to < $from && 1440 - $from + $to <= self::LONGEST_NIGHT ? [$from, 1440 + $to] : null;
    }

    /**
     * Ranges as the calculations of times use them: the ones that are hours only, the nearest opening first, a night closing past
     * 24:00 ("18:00-02:00" → "18:00"–"26:00"), midnight as "24:00".
     *
     * @param list<array{0: string, 1: string}> $ranges
     * @return list<array{0: string, 1: string}>
     */
    public static function normalised(array $ranges): array
    {
        $out = [];
        foreach ($ranges as [$opens, $closes]) {
            if (($extent = self::extent($opens, $closes)) !== null) {
                $out[] = [self::clock($extent[0]), self::clock($extent[1])];
            }
        }
        usort($out, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        return $out;
    }

    /**
     * The moment of a time of a day, in the clock of its zone: past 24:00 it is the next day ("26:00" is 2:00 there). Clock changes
     * in between are the clock's: a time that does not exist moves on, one that exists twice is the first.
     */
    public static function moment(\DateTimeImmutable $date, int $minutes): \DateTimeImmutable
    {
        $midnight = $date->setTime(0, 0);

        return $minutes >= 1440 ? $midnight->modify('+1 day')->setTime(intdiv($minutes - 1440, 60), ($minutes - 1440) % 60) : $midnight->setTime(intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * The hours that open on one day, normalised (nights close past 24:00), with the exception that decides them. A night belongs
     * to the day it opens on: a closed exception on that day ends it, however the next day is.
     *
     * @param array<string, list<array{0: string, 1: string}>> $week
     * @param list<array<string, mixed>> $exceptions
     * @return array{ranges: list<array{0: string, 1: string}>, exception: ?array<string, mixed>}
     */
    public static function open(array $week, array $exceptions, \DateTimeImmutable $date): array
    {
        $day = self::day($week, $exceptions, $date);

        return ['ranges' => self::normalised($day['ranges']), 'exception' => $day['exception']];
    }

    /**
     * The hours of a calendar day for the calculations of times: what opened on it (it may run past midnight) and the rest of
     * yesterday's night, "00:00" to its closing. A time is offered on the day it starts, so none is offered twice.
     *
     * @param list<array{0: string, 1: string}> $yesterday normalised
     * @param list<array{0: string, 1: string}> $today normalised
     * @return list<array{0: string, 1: string}>
     */
    public static function withNight(array $yesterday, array $today): array
    {
        $night = [];
        foreach ($yesterday as [, $closes]) {
            if ($closes > '24:00') {
                $night[] = ['00:00', self::clock(self::minutes($closes) - 1440)];
            }
        }

        return $night === [] ? $today : [...$night, ...$today];
    }

    /**
     * The hours of one day: the exception that covers it, or the regular week.
     *
     * @param array<string, list<array{0: string, 1: string}>> $week
     * @param list<array<string, mixed>> $exceptions
     * @return array{ranges: list<array{0: string, 1: string}>, exception: ?array<string, mixed>}
     */
    public static function day(array $week, array $exceptions, \DateTimeImmutable $date): array
    {
        $ymd = $date->format('Y-m-d');
        foreach ($exceptions as $e) {
            if ($ymd >= $e['from'] && $ymd <= $e['to']) {
                return ['ranges' => $e['closed'] ? [] : (self::parseRanges((string) $e['hours']) ?? []), 'exception' => $e];
            }
        }

        return ['ranges' => $week[$date->format('l')] ?? [], 'exception' => null];
    }

    /**
     * Open now? Until when, or when it opens next (within two weeks). After midnight the night of yesterday counts: its day decides
     * (yesterday's exception that closed it ends it), today's exception does not.
     *
     * @param array<string, list<array{0: string, 1: string}>> $week
     * @param list<array<string, mixed>> $exceptions
     * @return array{open: bool, until: ?string, next: ?\DateTimeImmutable, exception: ?array<string, mixed>}
     */
    public static function status(array $week, array $exceptions, \DateTimeImmutable $now): array
    {
        foreach ([$now->modify('-1 day'), $now] as $date) {
            $day = self::open($week, $exceptions, $date);
            foreach ($day['ranges'] as [$opens, $closes]) {
                if (self::moment($date, self::minutes($opens)) <= $now && $now < self::moment($date, self::minutes($closes))) {
                    return ['open' => true, 'until' => $closes > '24:00' ? self::clock(self::minutes($closes) - 1440) : $closes, 'next' => null, 'exception' => $day['exception']];
                }
            }
        }
        $exception = self::day($week, $exceptions, $now)['exception'];
        for ($i = 0; $i <= 14; $i++) {
            $date = $now->setTime(0, 0)->modify('+' . $i . ' days');
            foreach (self::open($week, $exceptions, $date)['ranges'] as [$opens]) {
                $at = self::moment($date, self::minutes($opens));
                if ($at > $now) {
                    return ['open' => false, 'until' => null, 'next' => $at, 'exception' => $exception];
                }
            }
        }

        return ['open' => false, 'until' => null, 'next' => null, 'exception' => $exception];
    }

    /** "Open now, until 17:00" / "Closed now, opens tomorrow at 8:00" in the site language ('' without opening hours or with unreadable exceptions). */
    public static function statusText(App $app, ?\DateTimeImmutable $now = null): string
    {
        $week = self::week($app->settings());
        $exceptions = self::exceptionsForPage($app->db(), true);
        if ($exceptions === null || (array_merge(...array_values($week)) === [] && $exceptions === [])) {
            return '';
        }
        $now ??= new \DateTimeImmutable();
        $st = self::status($week, $exceptions, $now);
        $note = $st['exception'] !== null && $st['exception']['note'] !== '' ? ' (' . $st['exception']['note'] . ')' : '';
        if ($st['open']) {
            return t('Open now, until %s', self::time((string) $st['until'])) . $note;
        }
        if ($st['next'] === null) {
            return t('Closed now') . $note;
        }
        $days = (int) $now->setTime(0, 0)->diff($st['next']->setTime(0, 0))->days;
        $at = self::time($st['next']->format('H:i'));

        return match (true) {
            $days === 0 => t('Closed now, opens today at %s', $at),
            $days === 1 => t('Closed now, opens tomorrow at %s', $at),
            default => t('Closed now, opens on %s at %s', format_date($st['next']), $at),
        } . $note;
    }

    /** The hours of today as text: "8:00–12:00, 13:00–17:00", or "closed" ('' with unreadable exceptions). */
    public static function todayText(App $app, ?\DateTimeImmutable $now = null): string
    {
        $exceptions = self::exceptionsForPage($app->db());
        if ($exceptions === null) {
            return '';
        }
        $day = self::day(self::week($app->settings()), $exceptions, $now ?? new \DateTimeImmutable());

        return $day['ranges'] === [] ? t('closed') : self::rangesText($day['ranges']);
    }

    /**
     * Ranges of hours for people: "8:00–12:00, 13:00–17:00" (a text with ranges is parsed first; an invalid one gives '').
     *
     * @param list<array{0: string, 1: string}>|string $ranges
     */
    public static function rangesText(array|string $ranges): string
    {
        $ranges = is_string($ranges) ? (self::parseRanges($ranges) ?? []) : $ranges;

        return implode(', ', array_map(fn (array $r): string => self::time($r[0]) . '–' . self::time($r[1]), $ranges));
    }

    /** One exception for people: "24. 12. – 26. 12.: closed (Christmas)". */
    public static function describe(array $e): string
    {
        $dates = $e['from'] === $e['to'] ? format_date($e['from']) : format_date($e['from']) . ' – ' . format_date($e['to']);
        $what = $e['closed'] ? t('closed') : self::rangesText((string) $e['hours']);

        return $dates . ': ' . $what . ($e['note'] !== '' ? ' (' . $e['note'] . ')' : '');
    }

    /**
     * The exceptions the notice bar shows today: from notice_days before the start until the end.
     *
     * @param list<array<string, mixed>> $exceptions
     * @return list<array<string, mixed>>
     */
    public static function noticed(array $exceptions, \DateTimeImmutable $now): array
    {
        $today = $now->format('Y-m-d');

        return array_values(array_filter($exceptions, fn (array $e): bool => $e['notice_days'] > 0 && $today <= $e['to']
            && $today >= (new \DateTimeImmutable($e['from']))->modify('-' . $e['notice_days'] . ' days')->format('Y-m-d')));
    }

    /** The notice bar for the top of the site ('' when nothing is coming). */
    public static function noticeBar(App $app): string
    {
        $noticed = self::noticed(self::exceptionsForPage($app->db()) ?? [], new \DateTimeImmutable());
        if ($noticed === []) {
            return '';
        }

        return '<div class="tl-notice-hours" role="note"><p>' . implode('<br>', array_map(fn (array $e): string => e(t('Opening hours') . ' ' . self::describe($e)), $noticed)) . '</p></div>';
    }

    /**
     * Opening hours written as text – one rule per line, as in Business details ("Mo-Fr 9-17") – for schema.org:
     * OpeningHoursSpecification rows with the days, opens and closes. [] when the text is empty or a line does not parse
     * (Company::parseOpeningHours): rather no hours than wrong ones. Shared by the company and a branch (2.11).
     *
     * @param string $language the language the text is written in
     * @return list<array<string, mixed>>
     */
    public static function specification(string $text, string $language = ''): array
    {
        // a night is one specification of the day it opens ("Sa 18:00-02:00"); what is no hours ("Mo 9-5", "Tu 0:00-0:00") says nothing
        return array_map(fn (array $h): array => ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => $h['days'], 'opens' => $h['from'], 'closes' => $h['to']],
            array_values(array_filter(Company::parseOpeningHours($text, $language) ?? [], fn (array $h): bool => self::extent($h['from'], $h['to']) !== null)));
    }

    /**
     * Exceptions for schema.org (OpeningHoursSpecification with validFrom/validThrough; closed = 00:00–00:00).
     *
     * @param list<array<string, mixed>> $exceptions
     * @return list<array<string, mixed>>
     */
    public static function schema(array $exceptions): array
    {
        $out = [];
        foreach ($exceptions as $e) {
            foreach ($e['closed'] ? [['00:00', '00:00']] : array_filter(self::parseRanges((string) $e['hours']) ?? [], fn (array $r): bool => self::extent($r[0], $r[1]) !== null) as [$opens, $closes]) {
                $out[] = ['@type' => 'OpeningHoursSpecification', 'opens' => $opens, 'closes' => $closes, 'validFrom' => $e['from'], 'validThrough' => $e['to']];
            }
        }

        return $out;
    }

    /**
     * Saves an exception; returns null, or the error (the same for the admin and for MCP). Days that are over are refused: the last
     * day decides, in the time zone of the site. proposed (3.2) saves it as a proposal the site ignores until a person
     * applies it; saving an existing proposal without it applies it.
     *
     * @param array{from?: string, to?: string, closed?: bool, hours?: string, note?: string, notice_days?: int, proposed?: bool} $data
     */
    public static function save(App $app, array $data, int $id = 0): ?string
    {
        $from = (string) ($data['from'] ?? '');
        $to = (string) (($data['to'] ?? '') !== '' ? $data['to'] : $from);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || strtotime($from) === false || strtotime($to) === false || $to < $from) {
            return self::DATES;
        }
        // the zone of the site is the PHP zone (App::applyTimezone); a period that runs now and ends today or later stays allowed
        if ($to < date('Y-m-d')) {
            return self::PAST;
        }
        $closed = (bool) ($data['closed'] ?? true);
        $hours = trim((string) ($data['hours'] ?? ''));
        if (!$closed && (self::parseRanges($hours) ?? []) === []) {
            return self::HOURS;
        }
        $row = ['date_from' => $from, 'date_to' => $to, 'closed' => $closed ? 1 : 0, 'hours' => $closed ? '' : mb_substr($hours, 0, 100),
            'note' => mb_substr(trim(strip_tags((string) ($data['note'] ?? ''))), 0, 150), 'notice_days' => max(0, min(60, (int) ($data['notice_days'] ?? 7))),
            'proposed' => !empty($data['proposed']) ? 1 : 0];
        $db = $app->db();
        if ($id > 0) {
            $db->update('hours_exceptions', $row, ['id' => $id]);
        } else {
            $db->insert('hours_exceptions', $row + ['created_at' => date('Y-m-d H:i:s')]);
        }
        self::forget();
        \Talea\Admin\ChangeLog::write($app, 'settings', $row['proposed'] === 1 ? 'hours_exception_proposed' : 'hours_exception', $from . '–' . $to);
        if ($row['proposed'] === 0) {
            \Talea\Front\Cache::clear();
            GoogleBusiness::hoursChanged($app); // the Business Profile gets the exception (2.13)
        }

        return null;
    }

    /** Applies a proposed exception (3.2): from now on the site uses it like any other. False when there is no such proposal. */
    public static function apply(App $app, int $id): bool
    {
        $proposal = self::find($app->db(), $id, true);
        if ($proposal === null || $app->db()->update('hours_exceptions', ['proposed' => 0], ['id' => $id, 'proposed' => 1]) === 0) {
            return false;
        }
        self::forget();
        \Talea\Admin\ChangeLog::write($app, 'settings', 'hours_exception_applied', $proposal['from'] . '–' . $proposal['to']);
        \Talea\Front\Cache::clear();
        GoogleBusiness::hoursChanged($app);

        return true;
    }

    /** Discards a proposed exception (3.2) – the site never used it. False when there is no such proposal. */
    public static function discard(App $app, int $id): bool
    {
        $discarded = $app->db()->delete('hours_exceptions', ['id' => $id, 'proposed' => 1]) > 0;
        if ($discarded) {
            self::forget();
            \Talea\Admin\ChangeLog::write($app, 'settings', 'hours_exception_discarded', '#' . $id);
        }

        return $discarded;
    }

    public static function delete(App $app, int $id): bool
    {
        $deleted = $app->db()->delete('hours_exceptions', ['id' => $id]) > 0;
        if ($deleted) {
            self::forget();
            \Talea\Admin\ChangeLog::write($app, 'settings', 'hours_exception_delete', '#' . $id);
            \Talea\Front\Cache::clear();
            GoogleBusiness::hoursChanged($app);
        }

        return $deleted;
    }

    /** 08:00 → 8:00 */
    private static function time(string $hhmm): string
    {
        return ltrim(substr($hhmm, 0, 2), '0') === '' ? '0' . substr($hhmm, 2) : ltrim(substr($hhmm, 0, 2), '0') . substr($hhmm, 2);
    }
}
