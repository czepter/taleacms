<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\App;
use Talea\Core\ReservationAreas;
use Talea\Core\ReservationDay;
use Talea\Core\Request;
use Talea\Core\Reservations;
use Talea\Tests\Support\DatabaseTestCase;

final class ReservationAreasTest extends DatabaseTestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new \DateTimeImmutable('2030-01-01 10:00:00');
    }

    private function app(): App
    {
        $app = new App($this->dbConfig(), Request::fromGlobals());
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());

        return $app;
    }

    /** @return array<string, mixed> */
    private function area(array $input = []): array
    {
        $r = ReservationAreas::saveArea($this->app(), $input + ['name' => 'Dining room', 'hours' => [1 => '17:00-23:00', 2 => '17:00-23:00', 3 => '17:00-23:00', 4 => '17:00-23:00', 5 => '17:00-23:00', 6 => '17:00-23:00', 7 => '17:00-23:00']]);
        $this->assertSame('ok', $r['result'], json_encode($r));

        return $r['area'];
    }

    private function book(array $area, string $slot, int $party, array $over = []): array
    {
        return Reservations::create($this->app(), $over + ['area_id' => $area['id'], 'slot' => $slot, 'party_size' => $party, 'name' => 'Eva', 'email' => 'eva@example.com'], $this->now);
    }

    public function testCreateWithDefaultsThenChangeKeepsWhatIsNotGiven(): void
    {
        $area = $this->area();
        $this->assertSame([20, 30, 90, 12, 7, 60, 60, 1, false, true, true, null], [$area['capacity'], $area['slot_step_min'], $area['duration_min'], $area['max_party'], $area['confirm_from_party'], $area['lead_min'],
            $area['horizon_days'], $area['cancel_hours'], $area['phone_required'], $area['notify'], $area['active'], $area['notify_email']]);
        $this->assertSame(['result' => 'ok', 'weekdays' => 7], ['result' => 'ok', 'weekdays' => count(Reservations::hours($this->db(), (int) $area['id']))]);

        $r = ReservationAreas::saveArea($this->app(), ['capacity' => 33, 'notify_email' => 'host@example.test', 'confirm_from_party' => ''], $area['public_id']);
        $this->assertSame('ok', $r['result']);
        $this->assertSame([33, 'host@example.test', null, 'Dining room', 90], [$r['area']['capacity'], $r['area']['notify_email'], $r['area']['confirm_from_party'], $r['area']['name'], $r['area']['duration_min']]);
        $this->assertSame(7, count(Reservations::hours($this->db(), (int) $area['id'])), 'hours not given stay');
        $this->assertSame(['result' => 'invalid', 'field' => 'area', 'reason' => 'unknown'], ReservationAreas::saveArea($this->app(), ['name' => 'X'], '00000000-0000-4000-8000-000000000000'));
        $this->assertSame(2, (int) $this->db()->value("SELECT COUNT(*) FROM {change_log} WHERE module = 'reservations'"));
    }

    public function testHoursAreReplacedAsASet(): void
    {
        $area = $this->area();
        $r = ReservationAreas::saveHours($this->app(), $area['public_id'], ['Friday' => '11:30-14:30, 17:00-22:00', 6 => [['12:00', '23:00']]]);
        $this->assertSame('ok', $r['result']);
        $this->assertSame([5 => [['11:30', '14:30'], ['17:00', '22:00']], 6 => [['12:00', '23:00']]], $r['hours']);
        $this->assertSame(['result' => 'invalid', 'field' => 'hours', 'reason' => 'overlap'], ReservationAreas::saveHours($this->app(), $area['public_id'], [5 => '11-15, 14-20']));
        $this->assertSame([5, 6], array_keys(Reservations::hours($this->db(), (int) $area['id'])), 'a refused set changes nothing');
        $this->assertSame('ok', ReservationAreas::saveHours($this->app(), $area['public_id'], [])['result']);
        $this->assertSame([], Reservations::hours($this->db(), (int) $area['id']), 'no hours = the hours of the site apply');
    }

    public function testDaysOffForOneAreaOrAllWarnWhenReservationsAreAffected(): void
    {
        $a = $this->area();
        $b = $this->area(['name' => 'Terrace']);
        $this->assertSame('ok', $this->book($a, '2030-01-10 19:00', 4)['result']);

        $conflict = ReservationAreas::addOff($this->app(), $a['public_id'], '2030-01-10', '', 'Private party');
        $this->assertSame(['result' => 'conflict', 'count' => 1], $conflict);
        $this->assertSame([], ReservationAreas::offs($this->db(), null, true), 'nothing written without force');
        $this->assertSame('ok', ReservationAreas::addOff($this->app(), $b['public_id'], '2030-01-10', '')['result'], 'the other area has no reservation that day');
        $forced = ReservationAreas::addOff($this->app(), $a['public_id'], '2030-01-10', '2030-01-10', 'Private party', true);
        $this->assertSame(['ok', 1], [$forced['result'], $forced['reservations']]);
        $all = ReservationAreas::addOff($this->app(), null, '2030-01-12 12:00', '2030-01-12 15:00', 'Staff meeting');
        $this->assertSame('ok', $all['result']);
        $this->assertSame(['result' => 'invalid', 'field' => 'range', 'reason' => 'format'], ReservationAreas::addOff($this->app(), null, 'tomorrow', ''));
        $this->assertSame(['result' => 'invalid', 'field' => 'area', 'reason' => 'unknown'], ReservationAreas::addOff($this->app(), '00000000-0000-4000-8000-000000000000', '2030-01-10', ''));

        $offs = ReservationAreas::offs($this->db(), null, true);
        $this->assertSame([['2030-01-10 00:00:00', $b['public_id']], ['2030-01-10 00:00:00', $a['public_id']], ['2030-01-12 12:00:00', null]],
            array_map(fn (array $o): array => [$o['from'], $o['area']], $offs), 'listed by time, area = its public id or null');

        // the days off close the times: the area with the day off has no free time on the 10th, the other has; the 12th afternoon is closed for both
        $this->assertSame(['result' => 'invalid', 'field' => 'slot', 'reason' => 'closed'], $this->book($a, '2030-01-10 19:00', 2));
        $this->assertSame('ok', $this->book($b, '2030-01-11 19:00', 2)['result']);
        $this->assertSame('ok', $this->book($b, '2030-01-12 19:00', 2)['result'], 'the staff meeting ends at 15:00: 19:00 is open');
        $this->assertSame(['result' => 'invalid', 'field' => 'slot', 'reason' => 'closed'], $this->book($b, '2030-01-12 14:30', 2), 'a stay that reaches into the day off is closed');

        $this->assertTrue(ReservationAreas::removeOff($this->app(), $all['off']['public_id']));
        $this->assertFalse(ReservationAreas::removeOff($this->app(), $all['off']['public_id']));
        $this->assertCount(1, ReservationAreas::offs($this->db(), $a['public_id'], true));
    }

    public function testAnAreaWithReservationsIsDeactivatedOtherwiseDeleted(): void
    {
        $used = $this->area();
        $free = $this->area(['name' => 'Terrace']);
        ReservationAreas::addOff($this->app(), $free['public_id'], '2030-02-01', '');
        $this->assertSame('ok', $this->book($used, '2030-01-10 19:00', 2)['result']);

        $this->assertSame(['result' => 'ok', 'action' => 'deactivated'], ReservationAreas::deleteArea($this->app(), $used['public_id']));
        $this->assertFalse(ReservationAreas::find($this->db(), $used['public_id'])['active']);
        $this->assertSame(['result' => 'invalid', 'field' => 'area', 'reason' => 'unknown'], $this->book(['id' => $used['id']], '2030-01-11 19:00', 2), 'a switched-off area takes no reservation');

        $this->assertSame(['result' => 'ok', 'action' => 'deleted'], ReservationAreas::deleteArea($this->app(), $free['public_id']));
        $this->assertNull(ReservationAreas::find($this->db(), $free['public_id']));
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {reservation_hours} WHERE area_id = ?', [$free['id']]));
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {reservation_off} WHERE area_id = ?', [$free['id']]));
        $this->assertSame(['result' => 'invalid', 'field' => 'area', 'reason' => 'unknown'], ReservationAreas::deleteArea($this->app(), $free['public_id']));
    }

    public function testLoweringTheCapacityWarnsAboutDaysThatHoldMore(): void
    {
        $area = $this->area(['capacity' => 20, 'duration_min' => 60]);
        $this->book($area, '2030-01-10 19:00', 6);
        $this->book($area, '2030-01-10 19:30', 6);
        $this->book($area, '2030-01-11 19:00', 3);
        $r = ReservationAreas::saveArea($this->app(), ['capacity' => 10], $area['public_id']);
        $this->assertSame([['type' => 'capacity_below_existing', 'date' => '2030-01-10', 'taken' => 12, 'capacity' => 10]], $r['warnings']);
        $this->assertSame(10, $r['area']['capacity'], 'saved anyway: existing reservations stay');
        $this->assertSame([], ReservationAreas::saveArea($this->app(), ['capacity' => 15], $area['public_id'])['warnings'], 'raising warns of nothing');
    }

    public function testOccupancyAndTheDaySummary(): void
    {
        $area = $this->area(['capacity' => 60, 'duration_min' => 60, 'confirm_from_party' => 7]);
        $this->book($area, '2030-01-10 19:00', 4);
        $this->book($area, '2030-01-10 19:30', 4);
        $this->book($area, '2030-01-10 21:00', 2);
        $this->book($area, '2030-01-10 21:30', 8); // an open request holds seats too
        $gone = (int) $this->book($area, '2030-01-10 19:00', 5)['reservation']['id'];
        Reservations::cancel($this->app(), $gone, 'admin');

        $this->assertSame(['capacity' => 60, 'taken' => 8, 'free' => 52], ReservationDay::occupancy($this->db(), $area, '2030-01-10', '19:30', $this->now));
        $this->assertSame(['capacity' => 60, 'taken' => 8, 'free' => 52], ReservationDay::occupancy($this->db(), $area, '2030-01-10', '19:00', $this->now), 'the stay reaches 19:30');
        $this->assertSame(['capacity' => 60, 'taken' => 0, 'free' => 60], ReservationDay::occupancy($this->db(), $area, '2030-01-10', '18:00', $this->now));
        $this->assertSame(['capacity' => 60, 'taken' => 10, 'free' => 50], ReservationDay::occupancy($this->db(), $area, '2030-01-10', '21:00', $this->now));
        $this->assertSame(['capacity' => 60, 'taken' => 0, 'free' => 60], ReservationDay::occupancy($this->db(), $area, '2030-01-11', '19:00', $this->now));

        $s = ReservationDay::summary($this->db(), '2030-01-10', null, $this->now);
        $this->assertSame([['area' => $area['public_id'], 'name' => 'Dining room', 'capacity' => 60, 'reservations' => 4, 'guests' => 18, 'taken' => 10]], $s);
        $this->assertSame([], ReservationDay::summary($this->db(), '2030-01-10', '00000000-0000-4000-8000-000000000000', $this->now));
        $this->assertSame([['area' => $area['public_id'], 'name' => 'Dining room', 'capacity' => 60, 'reservations' => 0, 'guests' => 0, 'taken' => 0]], ReservationDay::summary($this->db(), '2030-01-11', null, $this->now));
    }

    public function testTheDayListFiltersAndTheOpenRequests(): void
    {
        $area = $this->area(['capacity' => 60, 'confirm_from_party' => 7]);
        $this->book($area, '2030-01-10 20:00', 2, ['name' => 'Zoe']);
        $this->book($area, '2030-01-10 18:00', 3, ['name' => 'Müller']);
        $request = $this->book($area, '2030-01-10 19:00', 8, ['name' => 'Big Group']);
        $gone = (int) $this->book($area, '2030-01-10 21:00', 2, ['name' => 'Cancelled Carl'])['reservation']['id'];
        Reservations::cancel($this->app(), $gone, 'admin');
        $this->book($area, '2030-01-11 19:00', 8, ['name' => 'Next Day Group']);

        $day = ReservationDay::forDay($this->db(), '2030-01-10', null, true, '', $this->now);
        $this->assertSame(['Müller', 'Big Group', 'Zoe'], array_column($day, 'name'), 'by time, cancelled hidden');
        $this->assertSame([$area['public_id'], 'Dining room', false], [$day[0]['area'], $day[0]['area_name'], $day[0]['expired']]);
        $this->assertSame(4, count(ReservationDay::forDay($this->db(), '2030-01-10', $area['public_id'], false, '', $this->now)));
        $this->assertSame(['Müller'], array_column(ReservationDay::forDay($this->db(), '2030-01-10', null, true, 'muller', $this->now), 'name'), 'search ignores case and accents');
        $this->assertSame([], ReservationDay::forDay($this->db(), 'nonsense', null, true, '', $this->now));
        $this->assertTrue(ReservationDay::forDay($this->db(), '2030-01-10', null, true, 'Big', new \DateTimeImmutable('2030-01-04 10:00'))[0]['expired'], 'a request whose hold ran out reads as expired before the sweep');

        $this->assertSame(2, ReservationDay::openRequests($this->db(), $this->now), 'over ALL days');
        $this->assertSame(['Big Group', 'Next Day Group'], array_column(ReservationDay::requests($this->db(), $this->now), 'name'));
        $this->assertSame(0, ReservationDay::openRequests($this->db(), new \DateTimeImmutable('2030-01-04 10:00')), 'the holds ran out');
        Reservations::confirm($this->app(), (int) $request['reservation']['id'], false, 'admin', $this->now);
        $this->assertSame(1, ReservationDay::openRequests($this->db(), $this->now));
    }
}
