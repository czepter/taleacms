<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * What a guest may read about the free tables, without personal data: the state of each day and the times of one day (free, full, or inside
 * the lead time). The rule itself is Core\Reservations (slots(), fits()); this class only asks it three times for a day – with the seats of
 * the area, with unlimited seats, and with no lead time – and compares the answers, so "full" and "too soon" are visible and not just missing.
 * The feature flag is not checked here (the routes and the element do).
 */
final class ReservationPublic
{
    /** The days the plain form lists as choices; further days go through the date field. */
    public const int DAY_CHOICES = 14;

    /** More seats than any area has: what "the seats do not matter" asks the rule with. */
    private const int SEATS_UNLIMITED = 1000000;

    /**
     * Picks the named area from an already-loaded active list, else the first one. Null when empty.
     *
     * @param list<array<string, mixed>> $areas
     * @return array<string, mixed>|null
     */
    public static function pickArea(array $areas, string $publicId = ''): ?array
    {
        if ($publicId !== '') {
            foreach ($areas as $a) {
                if ($a['public_id'] === $publicId) {
                    return $a;
                }
            }
        }

        return $areas[0] ?? null;
    }

    /**
     * The area a form shows: the one named (a public id), else the first active one. Null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public static function area(Db $db, string $publicId = ''): ?array
    {
        return self::pickArea(Reservations::areas($db, true), $publicId);
    }

    /**
     * Everything Builder\Elements\Reservation::form() needs from one chip-window calendar load: the resolved day,
     * the states of the DAY_CHOICES chip days, the classified times for the resolved day, and (when that day has no
     * free time) the next open day within the horizon. Additional range loads happen only when all chip days are
     * unavailable or when the guest explicitly chose a day past the chip window.
     *
     * @param array<string, mixed> $area
     * @return array{day: string, days: array<string, string>, times: list<array{time: string, state: string}>, next_day: ?string}
     */
    public static function formState(App $app, array $area, int $party, string $requestedDay = '', ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $tz = $now->getTimezone();
        $horizon = max(0, min(366, (int) $area['horizon_days']));
        $first = $now->format('Y-m-d');
        $last = $now->modify('+' . $horizon . ' days')->format('Y-m-d');
        $chipsEnd = $now->modify('+' . min(self::DAY_CHOICES - 1, $horizon) . ' days')->format('Y-m-d');

        $chipCal = Reservations::calendar($app, $area, $first, $chipsEnd);
        $days = [];
        $classified = [];
        for ($d = new \DateTimeImmutable($first, $tz); $d->format('Y-m-d') <= $chipsEnd; $d = $d->modify('+1 day')) {
            $dayStr = $d->format('Y-m-d');
            $classified[$dayStr] = self::classify($chipCal, $area, $dayStr, $party, $now);
            $days[$dayStr] = self::dayState($classified[$dayStr]);
        }

        $validRequest = preg_match('/^\d{4}-\d{2}-\d{2}$/', $requestedDay) === 1 && $requestedDay >= $first && $requestedDay <= $last;
        if (!$validRequest) {
            $open = array_search('open', $days, true);
            if ($open !== false) {
                return ['day' => $open, 'days' => $days, 'times' => $classified[$open], 'next_day' => null];
            }
            if ($chipsEnd < $last) {
                $afterChips = (new \DateTimeImmutable($chipsEnd, $tz))->modify('+1 day')->format('Y-m-d');
                $restCal = Reservations::calendarRange($app->db(), $chipCal, $area, $afterChips, $last);
                $open = self::findOpenDayIn($restCal, $area, $afterChips, $last, $party, $now);
                if ($open !== null) {
                    return ['day' => $open, 'days' => $days, 'times' => self::classify($restCal, $area, $open, $party, $now), 'next_day' => null];
                }
            }

            return ['day' => $first, 'days' => $days, 'times' => $classified[$first], 'next_day' => null];
        }

        $day = $requestedDay;
        if (isset($classified[$day])) {
            $times = $classified[$day];
            if ($days[$day] === 'open') {
                return ['day' => $day, 'days' => $days, 'times' => $times, 'next_day' => null];
            }
            $next = null;
            foreach ($days as $d => $state) {
                if ($d > $day && $state === 'open') {
                    $next = $d;
                    break;
                }
            }
            if ($next === null && $chipsEnd < $last) {
                $afterChips = (new \DateTimeImmutable($chipsEnd, $tz))->modify('+1 day')->format('Y-m-d');
                $next = self::findOpenDay($app, $area, $afterChips, $last, $party, $now, $chipCal);
            }

            return ['day' => $day, 'days' => $days, 'times' => $times, 'next_day' => $next];
        }

        $dayEnd = min($last, (new \DateTimeImmutable($day, $tz))->modify('+' . (self::DAY_CHOICES - 1) . ' days')->format('Y-m-d'));
        $dayCal = Reservations::calendarRange($app->db(), $chipCal, $area, $day, $dayEnd);
        $times = self::classify($dayCal, $area, $day, $party, $now);
        $next = null;
        if (self::dayState($times) !== 'open' && $day < $last) {
            $afterDay = (new \DateTimeImmutable($day, $tz))->modify('+1 day')->format('Y-m-d');
            $next = self::findOpenDayIn($dayCal, $area, $afterDay, $dayEnd, $party, $now);
            if ($next === null && $dayEnd < $last) {
                $afterWindow = (new \DateTimeImmutable($dayEnd, $tz))->modify('+1 day')->format('Y-m-d');
                $restCal = Reservations::calendarRange($app->db(), $chipCal, $area, $afterWindow, $last);
                $next = self::findOpenDayIn($restCal, $area, $afterWindow, $last, $party, $now);
            }
        }

        return ['day' => $day, 'days' => $days, 'times' => $times, 'next_day' => $next];
    }

    /**
     * The state of every day from $from to $to (inclusive, 'Y-m-d'): open (a time is free for the party), full (times exist but none has seats),
     * soon (only times inside the lead time are left) or closed (no time on the grid: closed, a day off, past the horizon).
     *
     * @param array<string, mixed> $area
     * @return array<string, string> day => state
     */
    public static function days(App $app, array $area, string $from, string $to, int $party, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $cal = Reservations::calendar($app, $area, $from, $to);
        $out = [];
        for ($d = new \DateTimeImmutable($from, $now->getTimezone()); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $out[$day] = self::dayState(self::classify($cal, $area, $day, $party, $now));
        }

        return $out;
    }

    /**
     * The times of one day on the grid of the area: ['time' => 'HH:MM', 'state' => free | full | soon]. A time inside the lead time is 'soon',
     * one without seats for the party is 'full'; closed days and days past the horizon have none.
     *
     * @param array<string, mixed> $area
     * @return list<array{time: string, state: string}>
     */
    public static function times(App $app, array $area, string $day, int $party, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();

        return self::classify(Reservations::calendar($app, $area, $day, $day), $area, $day, $party, $now);
    }

    /** The first day after $day (within the horizon) that has a free time for the party, or null. @param array<string, mixed> $area */
    public static function nextOpenDay(App $app, array $area, string $day, int $party, ?\DateTimeImmutable $now = null): ?string
    {
        $now ??= new \DateTimeImmutable();
        $from = (new \DateTimeImmutable($day, $now->getTimezone()))->modify('+1 day')->format('Y-m-d');
        $to = $now->modify('+' . max(0, min(366, (int) $area['horizon_days'])) . ' days')->format('Y-m-d');

        return self::findOpenDay($app, $area, $from, $to, $party, $now);
    }

    /** The day a form starts on: today when it still has a free time, else the next open one (null when nothing is free within the horizon). @param array<string, mixed> $area */
    public static function firstOpenDay(App $app, array $area, int $party, ?\DateTimeImmutable $now = null): ?string
    {
        $now ??= new \DateTimeImmutable();
        $to = $now->modify('+' . max(0, min(366, (int) $area['horizon_days'])) . ' days')->format('Y-m-d');

        return self::findOpenDay($app, $area, $now->format('Y-m-d'), $to, $party, $now);
    }

    /** Which part of the day a time belongs to: morning (before 11:00), lunch (before 16:00) or evening. */
    public static function group(string $time): string
    {
        return $time < '11:00' ? 'morning' : ($time < '16:00' ? 'lunch' : 'evening');
    }

    /**
     * Finds the first day in [$from, $to] with at least one free slot, loading an initial DAY_CHOICES window first
     * and expanding to the remainder of the horizon only if no open day is found in that window.
     *
     * @param array<string, mixed> $area
     * @param array<string, mixed>|null $baseCal
     */
    private static function findOpenDay(App $app, array $area, string $from, string $to, int $party, \DateTimeImmutable $now, ?array $baseCal = null): ?string
    {
        if ($from > $to) {
            return null;
        }
        $tz = $now->getTimezone();
        $firstEnd = min($to, (new \DateTimeImmutable($from, $tz))->modify('+' . (self::DAY_CHOICES - 1) . ' days')->format('Y-m-d'));
        $cal = $baseCal === null
            ? Reservations::calendar($app, $area, $from, $firstEnd)
            : Reservations::calendarRange($app->db(), $baseCal, $area, $from, $firstEnd);
        $found = self::findOpenDayIn($cal, $area, $from, $firstEnd, $party, $now);
        if ($found !== null || $firstEnd >= $to) {
            return $found;
        }
        $nextFrom = (new \DateTimeImmutable($firstEnd, $tz))->modify('+1 day')->format('Y-m-d');
        $restCal = Reservations::calendarRange($app->db(), $cal, $area, $nextFrom, $to);

        return self::findOpenDayIn($restCal, $area, $nextFrom, $to, $party, $now);
    }

    /**
     * @param array<string, mixed> $cal
     * @param array<string, mixed> $area
     */
    private static function findOpenDayIn(array $cal, array $area, string $from, string $to, int $party, \DateTimeImmutable $now): ?string
    {
        $tz = $now->getTimezone();
        for ($d = new \DateTimeImmutable($from, $tz); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            if (Reservations::slotsFor($cal, $area, $day, $party, $now, false) !== []) {
                return $day;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $cal
     * @param array<string, mixed> $area
     * @return list<array{time: string, state: string}>
     */
    private static function classify(array $cal, array $area, string $day, int $party, \DateTimeImmutable $now): array
    {
        $noSeats = ['existing' => []] + $cal;
        $unlimited = ['capacity' => self::SEATS_UNLIMITED, 'max_per_slot' => null] + $area;
        $all = Reservations::slotsFor($noSeats, ['lead_min' => 0] + $unlimited, $day, $party, $now, false);
        if ($all === []) {
            return [];
        }
        $free = Reservations::slotsFor($cal, $area, $day, $party, $now, false);
        if ($free === $all) {
            return array_map(static fn (string $time): array => ['time' => $time, 'state' => 'free'], $all);
        }
        $leadMin = max(0, (int) $area['lead_min']);
        $withinLead = $leadMin === 0 || $day > $now->modify('+' . $leadMin . ' minutes')->format('Y-m-d')
            ? $all
            : Reservations::slotsFor($noSeats, $unlimited, $day, $party, $now, false);
        $freeSet = array_flip($free);
        $leadSet = array_flip($withinLead);
        $out = [];
        foreach ($all as $time) {
            $out[] = ['time' => $time, 'state' => isset($freeSet[$time]) ? 'free' : (isset($leadSet[$time]) ? 'full' : 'soon')];
        }

        return $out;
    }

    /** @param list<array{time: string, state: string}> $times */
    private static function dayState(array $times): string
    {
        $states = array_column($times, 'state');

        return match (true) {
            in_array('free', $states, true) => 'open',
            in_array('full', $states, true) => 'full',
            $states !== [] => 'soon',
            default => 'closed',
        };
    }
}
