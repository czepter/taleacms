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
     * The area a form shows: the one named (a public id), else the first active one. Null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public static function area(Db $db, string $publicId = ''): ?array
    {
        $areas = Reservations::areas($db, true);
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
        if ($from > $to) {
            return null;
        }
        foreach (self::days($app, $area, $from, $to, $party, $now) as $d => $state) {
            if ($state === 'open') {
                return $d;
            }
        }

        return null;
    }

    /** The day a form starts on: today when it still has a free time, else the next open one (null when nothing is free within the horizon). @param array<string, mixed> $area */
    public static function firstOpenDay(App $app, array $area, int $party, ?\DateTimeImmutable $now = null): ?string
    {
        $now ??= new \DateTimeImmutable();
        $to = $now->modify('+' . max(0, min(366, (int) $area['horizon_days'])) . ' days')->format('Y-m-d');
        foreach (self::days($app, $area, $now->format('Y-m-d'), $to, $party, $now) as $d => $state) {
            if ($state === 'open') {
                return $d;
            }
        }

        return null;
    }

    /** Which part of the day a time belongs to: morning (before 11:00), lunch (before 16:00) or evening. */
    public static function group(string $time): string
    {
        return $time < '11:00' ? 'morning' : ($time < '16:00' ? 'lunch' : 'evening');
    }

    /**
     * @param array<string, mixed> $area
     * @return list<array{time: string, state: string}>
     */
    private static function classify(array $cal, array $area, string $day, int $party, \DateTimeImmutable $now): array
    {
        $free = Reservations::slotsFor($cal, $area, $day, $party, $now, false);
        $withinLead = Reservations::slotsFor($cal, ['capacity' => self::SEATS_UNLIMITED, 'max_per_slot' => null] + $area, $day, $party, $now, false);
        $all = Reservations::slotsFor($cal, ['capacity' => self::SEATS_UNLIMITED, 'max_per_slot' => null, 'lead_min' => 0] + $area, $day, $party, $now, false);
        $out = [];
        foreach ($all as $time) {
            $out[] = ['time' => $time, 'state' => in_array($time, $free, true) ? 'free' : (in_array($time, $withinLead, true) ? 'full' : 'soon')];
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
