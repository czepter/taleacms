<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Extensions;
use Talea\Core\Reservations;

final class ReservationsTest extends TestCase
{
    private \DateTimeZone $tz;

    protected function setUp(): void
    {
        $this->tz = new \DateTimeZone('Europe/Berlin');
    }

    private function at(string $s): \DateTimeImmutable
    {
        return new \DateTimeImmutable($s, $this->tz);
    }

    private function row(string $start, string $end, int $party, string $status = 'confirmed', ?string $hold = null): array
    {
        return ['starts_at' => $start . ':00', 'ends_at' => $end . ':00', 'party_size' => $party, 'status' => $status, 'hold_until' => $hold];
    }

    private function area(array $over = []): array
    {
        return $over + ['capacity' => 10, 'max_per_slot' => null, 'slot_step_min' => 15, 'duration_min' => 90, 'lead_min' => 60, 'horizon_days' => 60];
    }

    public function testSumOverCapacityDoesNotFit(): void
    {
        $existing = [$this->row('2030-01-10 19:00', '2030-01-10 20:30', 8)];
        $this->assertFalse(Reservations::fits($existing, $this->at('2030-01-10 19:30'), 90, 3, 10, null, $this->at('2030-01-01 10:00')));
        $this->assertTrue(Reservations::fits($existing, $this->at('2030-01-10 19:30'), 90, 2, 10, null, $this->at('2030-01-01 10:00')), 'sum == capacity fits');
    }

    public function testStartAtEndOfPreviousDoesNotOverlap(): void
    {
        $existing = [$this->row('2030-01-10 18:00', '2030-01-10 19:30', 10)];
        $this->assertTrue(Reservations::fits($existing, $this->at('2030-01-10 19:30'), 90, 10, 10, null, $this->at('2030-01-01 10:00')));
        $this->assertFalse(Reservations::fits($existing, $this->at('2030-01-10 19:29'), 90, 1, 10, null, $this->at('2030-01-01 10:00')));
    }

    public function testInnerCheckPointExceedsCapacity(): void
    {
        // new stay 19:00-20:30; 6 seats 19:00-19:30 and 6 seats 19:45-21:00 never overlap each other, but the second starts inside the new stay
        $existing = [$this->row('2030-01-10 18:00', '2030-01-10 19:30', 6), $this->row('2030-01-10 19:45', '2030-01-10 21:00', 6)];
        $now = $this->at('2030-01-01 10:00');
        $this->assertTrue(Reservations::fits($existing, $this->at('2030-01-10 19:00'), 90, 4, 10, null, $now));
        $this->assertFalse(Reservations::fits($existing, $this->at('2030-01-10 19:00'), 90, 5, 10, null, $now));
        // a chain: 5 + 5 at different times, both inside the stay but not together
        $chain = [$this->row('2030-01-10 19:00', '2030-01-10 19:30', 5), $this->row('2030-01-10 19:30', '2030-01-10 20:00', 5)];
        $this->assertTrue(Reservations::fits($chain, $this->at('2030-01-10 19:00'), 90, 5, 10, null, $now));
        $this->assertFalse(Reservations::fits($chain, $this->at('2030-01-10 19:00'), 90, 6, 10, null, $now));
    }

    public function testMaxPerSlot(): void
    {
        $existing = [$this->row('2030-01-10 19:00', '2030-01-10 20:30', 2), $this->row('2030-01-10 19:00', '2030-01-10 20:30', 2)];
        $now = $this->at('2030-01-01 10:00');
        $this->assertFalse(Reservations::fits($existing, $this->at('2030-01-10 19:00'), 90, 1, 20, 2, $now));
        $this->assertTrue(Reservations::fits($existing, $this->at('2030-01-10 19:15'), 90, 1, 20, 2, $now), 'another start');
        $this->assertTrue(Reservations::fits($existing, $this->at('2030-01-10 19:00'), 90, 1, 20, 3, $now));
    }

    public function testWhatBlocks(): void
    {
        $now = $this->at('2030-01-05 12:00');
        $block = fn (string $status, ?string $hold): bool => !Reservations::fits([$this->row('2030-01-10 19:00', '2030-01-10 20:30', 10, $status, $hold)], $this->at('2030-01-10 19:00'), 90, 1, 10, null, $now);
        $this->assertTrue($block('confirmed', null));
        $this->assertTrue($block('done', null));
        $this->assertTrue($block('pending', '2030-01-05 12:00:01'), 'hold still running');
        $this->assertFalse($block('pending', '2030-01-05 12:00:00'), 'hold ended');
        $this->assertFalse($block('pending', '2030-01-04 12:00:00'));
        $this->assertFalse($block('pending', null));
        foreach (['declined', 'expired', 'cancelled', 'no_show'] as $status) {
            $this->assertFalse($block($status, '2030-02-01 00:00:00'), $status);
        }
    }

    public function testFreeSeats(): void
    {
        $existing = [$this->row('2030-01-10 19:00', '2030-01-10 20:30', 4), $this->row('2030-01-10 20:00', '2030-01-10 21:30', 3)];
        $this->assertSame(3, Reservations::freeSeats($existing, $this->at('2030-01-10 19:00'), 90, 10, $this->at('2030-01-01 10:00')));
        $this->assertSame(10, Reservations::freeSeats($existing, $this->at('2030-01-10 12:00'), 90, 10, $this->at('2030-01-01 10:00')));
    }

    public function testSlotsSpringForward(): void
    {
        // 2027-03-28: 02:00 jumps to 03:00 – 23 real hours
        $slots = Reservations::slots([['00:00', '24:00']], [], [], $this->area(['duration_min' => 60, 'slot_step_min' => 60]), '2027-03-28', 1, $this->at('2027-03-01 10:00'));
        $this->assertCount(23, $slots);
        $this->assertNotContains('02:00', $slots);
        $this->assertContains('01:00', $slots);
        $this->assertContains('03:00', $slots);
    }

    public function testSlotsFallBack(): void
    {
        // 2026-10-25: 03:00 goes back to 02:00 – 25 real hours, 24 distinct wall-clock labels
        $slots = Reservations::slots([['00:00', '24:00']], [], [], $this->area(['duration_min' => 60, 'slot_step_min' => 60]), '2026-10-25', 1, $this->at('2026-10-01 10:00'));
        $this->assertCount(24, $slots);
        $this->assertContains('02:00', $slots);
    }

    public function testStaySpanningTheClockChangeUsesRealDuration(): void
    {
        // a stay 01:00-05:00 wall clock is 3 real hours on 2027-03-28 (02:00 does not exist)
        $existing = [$this->row('2027-03-28 01:00', '2027-03-28 05:00', 10)];
        $now = $this->at('2027-03-01 10:00');
        $this->assertTrue(Reservations::fits($existing, $this->at('2027-03-28 05:00'), 60, 10, 10, null, $now), 'it ends at 05:00');
        $this->assertFalse(Reservations::fits($existing, $this->at('2027-03-28 04:30'), 60, 1, 10, null, $now));
        $this->assertTrue(Reservations::fits($existing, $this->at('2027-03-28 00:00'), 60, 10, 10, null, $now), 'one real hour before it starts');
        $this->assertFalse(Reservations::fits($existing, $this->at('2027-03-28 00:30'), 60, 1, 10, null, $now));
    }

    public function testSlotsRespectLeadHorizonAndOff(): void
    {
        $now = $this->at('2030-01-10 17:00');
        $area = $this->area(['lead_min' => 60, 'horizon_days' => 3, 'duration_min' => 60, 'slot_step_min' => 30]);
        $ranges = [['17:00', '20:00']];
        $this->assertSame(['18:00', '18:30', '19:00'], Reservations::slots($ranges, [], [], $area, '2030-01-10', 1, $now));
        $this->assertSame(['17:00', '17:30', '18:00', '18:30', '19:00'], Reservations::slots($ranges, [], [], $area, '2030-01-10', 1, $now, true), 'the team has no lead time');
        $this->assertSame([], Reservations::slots($ranges, [], [], $area, '2030-01-14', 1, $now), 'beyond the horizon');
        $this->assertNotSame([], Reservations::slots($ranges, [], [], $area, '2030-01-14', 1, $now, true), 'the team has no horizon');
        $this->assertSame(['17:00', '19:00'], Reservations::slots($ranges, [['2030-01-11 18:00:00', '2030-01-11 19:00:00']], [], $area, '2030-01-11', 1, $now), 'an off interval blocks overlapping stays');
    }

    public function testSlotsRangeEndingAtMidnightAndShifts(): void
    {
        $now = $this->at('2030-01-01 10:00');
        $area = $this->area(['duration_min' => 90, 'slot_step_min' => 30]);
        $this->assertSame(['22:00', '22:30'], Reservations::slots([['22:00', '24:00']], [], [], $area, '2030-01-10', 1, $now));
        $this->assertSame(['12:00', '17:00'], Reservations::slots([['12:00', '13:30'], ['17:00', '18:30']], [], [], $area, '2030-01-10', 1, $now));
    }

    public function testSlotsSkipFullTimes(): void
    {
        $now = $this->at('2030-01-01 10:00');
        $area = $this->area(['capacity' => 4, 'duration_min' => 60, 'slot_step_min' => 60]);
        $existing = [$this->row('2030-01-10 18:00', '2030-01-10 19:00', 4)];
        $this->assertSame(['17:00', '19:00'], Reservations::slots([['17:00', '20:00']], [], $existing, $area, '2030-01-10', 1, $now));
    }

    public function testHoldUntilBoundaries(): void
    {
        $now = $this->at('2030-01-10 12:00');
        $this->assertSame('2030-01-12 12:00', Reservations::holdUntil($now, $this->at('2030-02-01 19:00'))?->format('Y-m-d H:i'), 'far away: now + 48 h');
        $this->assertSame('2030-01-11 17:00', Reservations::holdUntil($now, $this->at('2030-01-11 19:00'))?->format('Y-m-d H:i'), 'close: start - 2 h');
        $this->assertSame('2030-01-12 12:00', Reservations::holdUntil($now, $this->at('2030-01-12 14:00'))?->format('Y-m-d H:i'), 'both equal');
        $this->assertSame('2030-01-10 13:00', Reservations::holdUntil($now, $this->at('2030-01-10 15:00'))?->format('Y-m-d H:i'), 'exactly one hour to answer is allowed');
        $this->assertNull(Reservations::holdUntil($now, $this->at('2030-01-10 14:59')), '59 minutes');
        $this->assertNull(Reservations::holdUntil($now, $this->at('2030-01-10 12:30')));
    }

    public function testIsExpired(): void
    {
        $now = $this->at('2030-01-10 12:00');
        $this->assertTrue(Reservations::isExpired(['status' => 'pending', 'hold_until' => '2030-01-10 12:00:00'], $now));
        $this->assertFalse(Reservations::isExpired(['status' => 'pending', 'hold_until' => '2030-01-10 12:00:01'], $now));
        $this->assertTrue(Reservations::isExpired(['status' => 'expired', 'hold_until' => null], $now));
        $this->assertFalse(Reservations::isExpired(['status' => 'confirmed', 'hold_until' => '2020-01-01 00:00:00'], $now));
    }

    public function testFeatureIsOffByDefaultAndIndependentOfBookings(): void
    {
        $this->assertNotContains('reservations', Extensions::fromValue(''));
        $this->assertSame(['reservations'], Extensions::fromValue('reservations'));
        $this->assertSame(['bookings'], Extensions::fromValue('bookings'));
    }
}
