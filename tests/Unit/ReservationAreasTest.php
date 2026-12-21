<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Core\ReservationAreas;

#[CoversClass(ReservationAreas::class)]
final class ReservationAreasTest extends TestCase
{
    public function testANewAreaGetsTheDefaultsOfTheProduct(): void
    {
        $r = ReservationAreas::normalize(['name' => '  Dining room  ']);
        $this->assertSame('Dining room', $r['row']['name']);
        $this->assertNull($r['week']);
        $this->assertSame([20, 30, 90, 1, 12, 7, 60, 60, 1, 0, 1, 1, null, null],
            array_map(fn (string $k): mixed => $r['row'][$k], ['capacity', 'slot_step_min', 'duration_min', 'min_party', 'max_party', 'confirm_from_party', 'lead_min', 'horizon_days', 'cancel_hours', 'phone_required', 'notify', 'active', 'notify_email', 'max_per_slot']));
    }

    public function testTheLargePartyDefaultDoesNotApplyToAnAreaThatTakesFewerOnline(): void
    {
        $this->assertNull(ReservationAreas::normalize(['name' => 'Bar', 'max_party' => 6])['row']['confirm_from_party']);
        $this->assertSame(['result' => 'invalid', 'field' => 'confirm_from_party', 'reason' => 'range'], ReservationAreas::normalize(['name' => 'Bar', 'max_party' => 6, 'confirm_from_party' => 7]));
    }

    public function testAChangeKeepsWhatIsNotGivenAndAnEmptyValueSwitchesALimitOff(): void
    {
        $current = ['name' => 'Terrace', 'capacity' => 40, 'slot_step_min' => 15, 'duration_min' => 120, 'min_party' => 2, 'max_party' => 10, 'confirm_from_party' => null, 'max_per_slot' => 3, 'lead_min' => 30,
            'horizon_days' => 90, 'cancel_hours' => 4, 'phone_required' => true, 'notify' => false, 'notify_email' => 'host@example.test', 'active' => true, 'sort_order' => 3];
        $row = ReservationAreas::normalize(['capacity' => 41], $current)['row'];
        $this->assertSame([41, 15, null, 3, 1, 0, 'host@example.test', 'Terrace'], [$row['capacity'], $row['slot_step_min'], $row['confirm_from_party'], $row['max_per_slot'], $row['phone_required'], $row['notify'], $row['notify_email'], $row['name']]);
        $row = ReservationAreas::normalize(['max_per_slot' => '', 'notify_email' => '', 'confirm_from_party' => '8'], $current)['row'];
        $this->assertSame([null, null, 8], [$row['max_per_slot'], $row['notify_email'], $row['confirm_from_party']]);
    }

    public function testInvalidInputNamesTheFieldAndTheReason(): void
    {
        $cases = [
            [['name' => ''], 'name', 'required'],
            [['name' => 'A', 'slot_step_min' => 20], 'slot_step_min', 'choice'],
            [['name' => 'A', 'capacity' => 0], 'capacity', 'range'],
            [['name' => 'A', 'capacity' => 'many'], 'capacity', 'format'],
            [['name' => 'A', 'duration_min' => 10], 'duration_min', 'range'],
            [['name' => 'A', 'min_party' => 5, 'max_party' => 4], 'min_party', 'above_max_party'],
            [['name' => 'A', 'confirm_from_party' => 13], 'confirm_from_party', 'range'],
            [['name' => 'A', 'notify_email' => 'not-an-address'], 'notify_email', 'format'],
            [['name' => 'A', 'hours' => ['Friday' => '17-16']], 'hours', 'order'],
            [['name' => 'A', 'hours' => ['Friday' => '11-14, 13-22']], 'hours', 'overlap'],
            [['name' => 'A', 'hours' => ['Someday' => '11-14']], 'hours', 'format'],
            [['name' => 'A', 'hours' => ['Friday' => '11-25']], 'hours', 'format'],
        ];
        foreach ($cases as [$input, $field, $reason]) {
            $this->assertSame(['result' => 'invalid', 'field' => $field, 'reason' => $reason], ReservationAreas::normalize($input), json_encode($input));
        }
    }

    public function testHoursAreSortedAndMayEndAtMidnight(): void
    {
        $week = ReservationAreas::normalize(['name' => 'A', 'hours' => [5 => '17:00-24:00, 11:30-14:30', 'Monday' => [['12:00', '15:00']], 3 => '']])['week'];
        $this->assertSame([1 => [['12:00', '15:00']], 5 => [['11:30', '14:30'], ['17:00', '24:00']]], $week);
    }
}
