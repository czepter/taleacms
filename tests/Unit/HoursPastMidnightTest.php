<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Booking;
use Talea\Core\GoogleBusiness;
use Talea\Core\Hours;
use Talea\Core\ReservationAreas;
use Talea\Core\Reservations;
use Talea\Front\NextSteps;

/** Opening hours past midnight ("Fr 18:00-02:00"): the night belongs to the day it opens, in every calculation that reads hours. */
final class HoursPastMidnightTest extends TestCase
{
    private \DateTimeZone $tz;

    protected function setUp(): void
    {
        $this->tz = new \DateTimeZone('Europe/Prague');
    }

    private function at(string $s): \DateTimeImmutable
    {
        return new \DateTimeImmutable($s, $this->tz);
    }

    /** @return array<string, list<array{0: string, 1: string}>> */
    private function week(array $days): array
    {
        return $days + array_fill_keys(Hours::DAYS, []);
    }

    /** @return array<string, mixed> */
    private function exception(string $from, string $to, bool $closed, string $hours = ''): array
    {
        return ['id' => 1, 'from' => $from, 'to' => $to, 'closed' => $closed, 'hours' => $hours, 'note' => '', 'notice_days' => 0];
    }

    /** 2026-12-25 is a Friday. */
    private function friday(): array
    {
        return $this->week(['Friday' => [['18:00', '02:00']]]);
    }

    public function testNightIsOpenBeforeAndAfterMidnightWithTheRightEnd(): void
    {
        $week = $this->friday();
        $evening = Hours::status($week, [], $this->at('2026-12-25 23:00'));
        $night = Hours::status($week, [], $this->at('2026-12-26 01:00'));
        $this->assertSame([true, '02:00'], [$evening['open'], $evening['until']], 'Friday 23:00');
        $this->assertSame([true, '02:00'], [$night['open'], $night['until']], 'Saturday 01:00 is still the night of Friday');
    }

    public function testClosedFromTheClosingOnWithTheRightNextOpening(): void
    {
        $week = $this->friday();
        foreach (['2026-12-26 02:00', '2026-12-26 09:30', '2026-12-30 12:00'] as $when) {
            $st = Hours::status($week, [], $this->at($when));
            $this->assertFalse($st['open'], $when);
            $this->assertSame('2027-01-01 18:00', $st['next']?->format('Y-m-d H:i'), $when . ': the next opening is the next Friday evening');
        }
        $this->assertSame('2026-12-25 18:00', Hours::status($week, [], $this->at('2026-12-25 12:00'))['next']?->format('Y-m-d H:i'));
    }

    public function testAClosedExceptionOnTheDayItOpenedEndsTheNight(): void
    {
        $closedFriday = [$this->exception('2026-12-25', '2026-12-25', true)];
        $this->assertFalse(Hours::status($this->friday(), $closedFriday, $this->at('2026-12-25 23:00'))['open'], 'Friday is closed');
        $this->assertFalse(Hours::status($this->friday(), $closedFriday, $this->at('2026-12-26 01:00'))['open'], 'so is its night: at 01:00 the previous day counts');
    }

    public function testAClosedExceptionOnlyOnTheNextDayLeavesTheNightRunning(): void
    {
        $closedSaturday = [$this->exception('2026-12-26', '2026-12-26', true)];
        $st = Hours::status($this->friday(), $closedSaturday, $this->at('2026-12-26 01:00'));
        $this->assertSame([true, '02:00'], [$st['open'], $st['until']], 'only today is closed: the night from yesterday runs to its end');
        $this->assertFalse(Hours::status($this->friday(), $closedSaturday, $this->at('2026-12-26 02:00'))['open']);
    }

    public function testAnExceptionWithNightHours(): void
    {
        $special = [$this->exception('2026-12-24', '2026-12-24', false, '20:00-03:00')];
        $week = $this->week(['Thursday' => [['09:00', '17:00']]]);
        $this->assertSame([true, '03:00'], [Hours::status($week, $special, $this->at('2026-12-25 02:00'))['open'], Hours::status($week, $special, $this->at('2026-12-25 02:00'))['until']]);
        $this->assertFalse(Hours::status($week, $special, $this->at('2026-12-25 03:00'))['open']);
    }

    public function testExtent(): void
    {
        $this->assertSame([[1080, 1560], [1080, 1440], [1080, 1440], [540, 1020], null, null, null, [0, 120], null], [
            Hours::extent('18:00', '02:00'), Hours::extent('18:00', '00:00'), Hours::extent('18:00', '24:00'), Hours::extent('09:00', '17:00'),
            Hours::extent('09:00', '05:00'), // 9-5 is a typo for 9-17, not a night of 20 hours
            Hours::extent('00:00', '00:00'), Hours::extent('09:00', '09:00'), Hours::extent('00:00', '02:00'), Hours::extent('24:00', '02:00'),
        ]);
        $this->assertSame([[1080, 1920], [480, 1560], null], [Hours::extent('18:00', '08:00'), Hours::extent('08:00', '02:00'), Hours::extent('08:00', '02:01')], 'a night may last 18 hours, not a minute more');
    }

    public function testTyposAreNotNightOpening(): void
    {
        foreach ([[['09:00', '05:00']], [['00:00', '00:00']], [['12:00', '12:00']]] as $ranges) {
            $week = $this->week(['Friday' => $ranges]);
            $this->assertFalse(Hours::status($week, [], $this->at('2026-12-25 12:00'))['open']);
            $this->assertFalse(Hours::status($week, [], $this->at('2026-12-26 01:00'))['open'], 'nothing spills into Saturday');
            $this->assertNull(Hours::status($week, [], $this->at('2026-12-25 12:00'))['next'], 'and nothing opens later');
            $this->assertSame([], Booking::dayRanges([], $week, [], $this->at('2026-12-25')));
            $this->assertSame([], Booking::dayRanges([], $week, [], $this->at('2026-12-26')));
        }
    }

    public function testMidnightAsEnd(): void
    {
        foreach (['00:00', '24:00'] as $end) {
            $week = $this->week(['Friday' => [['18:00', $end]]]);
            $evening = Hours::status($week, [], $this->at('2026-12-25 23:30'));
            $this->assertSame([true, '24:00'], [$evening['open'], $evening['until']], $end);
            $this->assertFalse(Hours::status($week, [], $this->at('2026-12-26 00:00'))['open'], $end . ': closed from midnight on');
            $this->assertSame([['18:00', '24:00']], Hours::normalised($week['Friday']));
            $this->assertSame([], Booking::dayRanges([], $week, [], $this->at('2026-12-26')), $end . ': no night on Saturday');
        }
    }

    public function testOpeningAtMidnightRunsPastItToo(): void
    {
        $week = $this->week(['Friday' => [['00:00', '02:00'], ['18:00', '02:00']]]);
        $this->assertSame([['00:00', '02:00'], ['18:00', '26:00']], Hours::normalised($week['Friday']));
        $this->assertSame([['00:00', '02:00']], Booking::dayRanges([], $this->week(['Friday' => [['18:00', '02:00']]]), [], $this->at('2026-12-26')));
    }

    public function testDaylightSavingDays(): void
    {
        // 2027-03-28: 02:00 jumps to 03:00 (the night of Saturday has 7 real hours); 2026-10-25: 03:00 goes back to 02:00 (9 real hours)
        $weekSpring = $this->week(['Saturday' => [['22:00', '06:00']]]);
        $this->assertSame([true, '06:00'], [Hours::status($weekSpring, [], $this->at('2027-03-28 03:30'))['open'], Hours::status($weekSpring, [], $this->at('2027-03-28 03:30'))['until']]);
        $this->assertFalse(Hours::status($weekSpring, [], $this->at('2027-03-28 06:00'))['open']);
        $weekAutumn = $this->week(['Saturday' => [['22:00', '06:00']]]);
        $this->assertTrue(Hours::status($weekAutumn, [], $this->at('2026-10-25 02:30'))['open']);
        $this->assertTrue(Hours::status($weekAutumn, [], new \DateTimeImmutable('2026-10-25 02:30 +01:00'))['open'], 'the second 02:30');
        $this->assertFalse(Hours::status($weekAutumn, [], $this->at('2026-10-25 06:00'))['open']);

        $this->assertSame('2027-03-28 06:00', NextSteps::deadline($weekSpring, [], $this->at('2027-03-27 22:00'), 7)->format('Y-m-d H:i'), 'seven real hours on the short night');
        $this->assertSame('2026-10-25 06:00', NextSteps::deadline($weekAutumn, [], $this->at('2026-10-24 22:00'), 9)->format('Y-m-d H:i'), 'nine real hours on the long night');
    }

    public function testNightsOfAnyDayHaveNoDuplicateSlots(): void
    {
        $site = $this->friday();
        $friday = Booking::dayRanges([], $site, [], $this->at('2026-12-25'));
        $saturday = Booking::dayRanges([], $site, [], $this->at('2026-12-26'));
        $this->assertSame([['18:00', '26:00']], $friday);
        $this->assertSame([['00:00', '02:00']], $saturday, 'what is left of Friday\'s night');
        $now = $this->at('2026-12-01 10:00');
        $slots = fn (array $ranges, string $day, array $busy = [], int $buffer = 0, int $lead = 0): array => Booking::free($ranges, $busy, [], 60, $buffer, 60, $day, $now, $lead, 60);
        $this->assertSame(['18:00', '19:00', '20:00', '21:00', '22:00', '23:00'], $slots($friday, '2026-12-25'), 'the evening is offered on Friday');
        $this->assertSame(['00:00', '01:00'], $slots($saturday, '2026-12-26'), 'the rest of the night on Saturday: under the right calendar day, each time once');
    }

    public function testBufferCapacityAndLeadTimeAcrossMidnight(): void
    {
        $site = $this->friday();
        $saturday = Booking::dayRanges([], $site, [], $this->at('2026-12-26'));
        $now = $this->at('2026-12-25 22:00');
        // a booking that ends at 00:30 with a 30-minute buffer keeps the first hours of Saturday away
        $busy = [['2026-12-25 23:30:00', '2026-12-26 00:30:00', 30]];
        $this->assertSame(['01:00', '01:30'], Booking::free([['00:00', '02:00']], $busy, [], 30, 0, 30, '2026-12-26', $now, 0, 60), 'buffer after a booking of the evening');
        $this->assertSame(['00:00', '01:00'], Booking::free($saturday, [], [], 60, 0, 60, '2026-12-26', $now, 2, 60), 'lead time of 2 hours from 22:00 leaves 00:00');
        $this->assertSame(['01:00'], Booking::free($saturday, [], [], 60, 0, 60, '2026-12-26', $now, 3, 60), 'lead time of 3 hours leaves 01:00');
        $this->assertSame([], Booking::free($saturday, [], [['2026-12-26 00:00:00', '2026-12-26 02:00:00']], 60, 0, 60, '2026-12-26', $now, 0, 60), 'a day off blocks the night');
    }

    public function testHoursWithoutANightGiveTheSlotsOfBefore(): void
    {
        $week = $this->week(['Monday' => [['09:00', '12:00'], ['13:00', '17:00']], 'Tuesday' => [['08:00', '24:00']]]);
        $this->assertSame([['09:00', '12:00'], ['13:00', '17:00']], Booking::dayRanges([], $week, [], $this->at('2026-12-28')));
        $this->assertSame([['08:00', '24:00']], Booking::dayRanges([], $week, [], $this->at('2026-12-29')));
        $this->assertSame([], Booking::dayRanges([], $week, [], $this->at('2026-12-30')), 'a closing at 24:00 leaves nothing for Wednesday');
        $now = $this->at('2026-12-01 10:00');
        $this->assertSame(['08:00', '09:00', '10:00', '11:00', '13:00', '14:00', '15:00', '16:00'], Booking::free([['08:00', '12:00'], ['13:00', '17:00']], [], [], 60, 0, 60, '2026-12-28', $now, 0, 60));
        $this->assertSame(['23:00'], Booking::free([['23:00', '24:00']], [], [], 60, 0, 60, '2026-12-28', $now, 0, 60));
    }

    public function testPersonalHoursNightAndTheSiteExceptions(): void
    {
        $own = [5 => [['20:00', '02:00']]];
        $site = $this->week(['Friday' => [['09:00', '17:00']]]);
        $this->assertSame([['20:00', '26:00']], Booking::dayRanges($own, $site, [], $this->at('2026-12-25')));
        $this->assertSame([['00:00', '02:00']], Booking::dayRanges($own, $site, [], $this->at('2026-12-26')));
        $closedFriday = [$this->exception('2026-12-25', '2026-12-25', true)];
        $this->assertSame([], Booking::dayRanges($own, $site, $closedFriday, $this->at('2026-12-26')), 'the site is closed on the day the night opens: no night');
        $closedSaturday = [$this->exception('2026-12-26', '2026-12-26', true)];
        $this->assertSame([['00:00', '02:00']], Booking::dayRanges($own, $site, $closedSaturday, $this->at('2026-12-26')), 'only Saturday closed: the night from Friday runs to its end');
    }

    public function testTablesAcrossMidnight(): void
    {
        $area = ['capacity' => 10, 'max_per_slot' => null, 'slot_step_min' => 30, 'duration_min' => 90, 'lead_min' => 0, 'horizon_days' => 60];
        $now = $this->at('2026-12-01 10:00');
        $evening = Reservations::slots([['18:00', '26:00']], [], [], $area, '2026-12-25', 1, $now);
        $this->assertSame('18:00', $evening[0]);
        $this->assertSame('23:30', end($evening), 'a time starts on its own calendar day');
        $night = Reservations::slots([['00:00', '02:00']], [], [], $area, '2026-12-26', 1, $now);
        $this->assertSame(['00:00', '00:30'], $night, 'the stay must end by the closing');
        $this->assertSame([], array_values(array_intersect($evening, $night)));
        $existing = [['starts_at' => '2026-12-25 23:00:00', 'ends_at' => '2026-12-26 00:30:00', 'party_size' => 10, 'status' => 'confirmed', 'hold_until' => null]];
        $this->assertSame(['00:30'], Reservations::slots([['00:00', '02:00']], [], $existing, $area, '2026-12-26', 1, $now), 'capacity is shared across midnight');
    }

    public function testTablesCalendarFollowsTheDayTheNightOpened(): void
    {
        $cal = ['week' => [], 'site' => $this->friday(), 'exceptions' => [$this->exception('2026-12-26', '2026-12-26', true)], 'off' => [], 'existing' => []];
        $this->assertSame([['00:00', '02:00']], Reservations::rangesOf($cal, $this->at('2026-12-26')));
        $cal['exceptions'] = [$this->exception('2026-12-25', '2026-12-25', true)];
        $this->assertSame([], Reservations::rangesOf($cal, $this->at('2026-12-26')), 'Friday closed: its night too');
        $this->assertSame([], Reservations::rangesOf($cal, $this->at('2026-12-25')));
    }

    public function testTableAreaAndBookingHoursAcceptNightsAndRefuseTypos(): void
    {
        $parse = fn (array $day): mixed => (new \ReflectionMethod(ReservationAreas::class, 'parseWeek'))->invoke(null, ['friday' => $day]);
        $this->assertSame([5 => [['18:00', '02:00']]], $parse([['18:00', '02:00']]));
        $this->assertSame([5 => [['18:00', '24:00']]], $parse([['18:00', '00:00']]), 'a closing at midnight is stored as 24:00');
        $this->assertSame('order', $parse([['09:00', '05:00']]));
        $this->assertSame('order', $parse([['00:00', '00:00']]));
        $this->assertSame([1 => [['20:00', '24:00']], 5 => [['18:00', '02:00']]], Booking::parseHours(['friday' => '18-2', 1 => '20:00-00:00']));
        $this->assertNull(Booking::parseHours([1 => '9-5']));
        $this->assertNull(Booking::parseHours([1 => '0:00-0:00']));
    }

    public function testNightsOfTheWeekAreOneSpecificationOfTheDayTheyOpen(): void
    {
        $spec = Hours::specification('Fr 18:00-02:00');
        $this->assertCount(1, $spec);
        $this->assertSame(['18:00', '02:00'], [$spec[0]['opens'], $spec[0]['closes']]);
        $this->assertSame([], Hours::specification('Mo 9-5'), 'a typo says nothing');
        $this->assertSame([], Hours::specification('Tu 0:00-0:00'));
        $this->assertSame([], Hours::schema([$this->exception('2026-12-24', '2026-12-24', false, '9-5')]));
        $this->assertCount(1, Hours::schema([$this->exception('2026-12-24', '2026-12-24', false, '20:00-03:00')]));
    }

    public function testGoogleGetsTheClosingOnTheNextDay(): void
    {
        $periods = GoogleBusiness::regularHours($this->week(['Friday' => [['18:00', '02:00']], 'Sunday' => [['20:00', '03:00']], 'Monday' => [['09:00', '17:00']]]))['periods'];
        $this->assertSame([
            ['openDay' => 'MONDAY', 'openTime' => ['hours' => 9, 'minutes' => 0], 'closeDay' => 'MONDAY', 'closeTime' => ['hours' => 17, 'minutes' => 0]],
            ['openDay' => 'FRIDAY', 'openTime' => ['hours' => 18, 'minutes' => 0], 'closeDay' => 'SATURDAY', 'closeTime' => ['hours' => 2, 'minutes' => 0]],
            ['openDay' => 'SUNDAY', 'openTime' => ['hours' => 20, 'minutes' => 0], 'closeDay' => 'MONDAY', 'closeTime' => ['hours' => 3, 'minutes' => 0]],
        ], $periods, 'the closing of Sunday night is on Monday');
        $midnight = GoogleBusiness::regularHours($this->week(['Friday' => [['18:00', '00:00']]]))['periods'];
        $this->assertSame([['openDay' => 'FRIDAY', 'openTime' => ['hours' => 18, 'minutes' => 0], 'closeDay' => 'FRIDAY', 'closeTime' => ['hours' => 24, 'minutes' => 0]]], $midnight);
        $this->assertSame([], GoogleBusiness::regularHours($this->week(['Friday' => [['09:00', '05:00']]]))['periods'], 'a typo is no hours');
    }

    public function testGoogleSpecialHoursOfANight(): void
    {
        $today = $this->at('2026-12-20');
        $special = GoogleBusiness::specialHours([$this->exception('2026-12-31', '2026-12-31', false, '20:00-03:00')], $today)['specialHourPeriods'];
        $this->assertSame([[
            'startDate' => ['year' => 2026, 'month' => 12, 'day' => 31], 'openTime' => ['hours' => 20, 'minutes' => 0],
            'endDate' => ['year' => 2027, 'month' => 1, 'day' => 1], 'closeTime' => ['hours' => 3, 'minutes' => 0],
        ]], $special, 'the end date is the next day');
        $this->assertSame([], GoogleBusiness::specialHours([$this->exception('2026-12-31', '2026-12-31', false, '9-5')], $today)['specialHourPeriods']);
        $day = GoogleBusiness::specialHours([$this->exception('2026-12-31', '2026-12-31', false, '09:00-17:00')], $today)['specialHourPeriods'];
        $this->assertSame($day[0]['startDate'], $day[0]['endDate'], 'a day stays a day');
    }

    public function testRepliesPromisedInWorkingHoursCountTheNight(): void
    {
        $week = $this->week(['Friday' => [['18:00', '02:00']]]);
        $this->assertSame('2026-12-26 01:00', NextSteps::deadline($week, [], $this->at('2026-12-25 23:00'), 2)->format('Y-m-d H:i'), 'two working hours from 23:00');
        $this->assertSame('2027-01-01 19:00', NextSteps::deadline($week, [], $this->at('2026-12-26 02:00'), 1)->format('Y-m-d H:i'), 'after the closing the next Friday counts');
        $closedFriday = [$this->exception('2026-12-25', '2026-12-25', true)];
        $this->assertSame('2027-01-01 19:00', NextSteps::deadline($week, $closedFriday, $this->at('2026-12-25 23:00'), 1)->format('Y-m-d H:i'), 'a closed Friday takes its night away');
    }
}
