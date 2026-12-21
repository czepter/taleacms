<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\App;
use Talea\Core\PersonalData;
use Talea\Core\Request;
use Talea\Core\Reservations;
use Talea\Tests\Support\DatabaseTestCase;

final class ReservationsTest extends DatabaseTestCase
{
    private \DateTimeImmutable $now;

    protected function tearDown(): void
    {
        Reservations::$probe = null;
        parent::tearDown();
    }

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

    /** An area open 17:00-23:00 every day, capacity 10, 60-minute stays on a 30-minute grid. */
    private function area(array $over = []): int
    {
        $id = $this->db()->insert('reservation_areas', $over + ['name' => 'Dining room', 'capacity' => 10, 'duration_min' => 60, 'slot_step_min' => 30, 'min_party' => 2, 'max_party' => 8,
            'lead_min' => 60, 'horizon_days' => 365, 'confirm_from_party' => 7]);
        for ($d = 1; $d <= 7; $d++) {
            $this->db()->insert('reservation_hours', ['area_id' => $id, 'weekday' => $d, 'time_from' => '17:00', 'time_to' => '23:00']);
        }

        return $id;
    }

    private function book(int $area, string $slot, int|string $party, array $over = []): array
    {
        return Reservations::create($this->app(), $over + ['area_id' => $area, 'slot' => $slot, 'party_size' => $party, 'name' => 'Eva', 'email' => 'eva@example.com'], $this->now);
    }

    public function testCreateConfirmedAndPending(): void
    {
        $area = $this->area();
        $r = $this->book($area, '2030-01-10 19:00', 4);
        $this->assertSame('ok', $r['result']);
        $this->assertSame('confirmed', $r['reservation']['status']);
        $this->assertSame('2030-01-10 20:00:00', $r['reservation']['ends_at']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $r['reservation']['token']);
        $this->assertSame($r['reservation']['id'], Reservations::byToken($this->db(), $r['reservation']['token'])['id']);
        $this->assertNotSame('', (string) $r['reservation']['public_id']);

        $p = $this->book($area, '2030-01-10 21:00', 7);
        $this->assertSame('pending', $p['reservation']['status']);
        $this->assertSame('2030-01-03 10:00:00', $p['reservation']['hold_until'], 'now + 48 h');
        $near = $this->book($area, '2030-01-01 12:30', 7, ['name' => 'Near']);
        $this->assertSame(['result' => 'invalid', 'field' => 'slot', 'reason' => 'closed'], $near);
        $a2 = $this->area(['name' => 'Bar']);
        $this->db()->run('UPDATE {reservation_hours} SET time_from = ?, time_to = ? WHERE area_id = ?', ['00:00', '24:00', $a2]);
        $this->assertSame(['result' => 'invalid', 'field' => 'slot', 'reason' => 'too_soon_for_request'], $this->book($a2, '2030-01-01 12:00', 7));
        $this->assertSame('pending', $this->book($a2, '2030-01-01 13:00', 7)['reservation']['status'], 'exactly one hour to answer');
        $this->assertSame('2030-01-01 11:00:00', $this->db()->value("SELECT hold_until FROM {reservations} WHERE area_id = ?", [$a2]));
        $this->assertSame('confirmed', $this->book($a2, '2030-01-01 12:00', 6)['reservation']['status'], 'a small party is no request');
    }

    public function testInvalidReasons(): void
    {
        $area = $this->area(['phone_required' => 1]);
        $off = $this->db()->insert('reservation_off', ['area_id' => $area, 'off_from' => '2030-01-12 00:00:00', 'off_to' => '2030-01-13 00:00:00']);
        $this->assertGreaterThan(0, $off);
        $this->db()->insert('reservation_off', ['area_id' => null, 'off_from' => '2030-01-14 00:00:00', 'off_to' => '2030-01-15 00:00:00']);
        $ok = ['phone' => '+49 30 123456'];
        $check = fn (array $over, string $field, string $reason) => $this->assertSame(['result' => 'invalid', 'field' => $field, 'reason' => $reason], $this->book($area, $over['slot'] ?? '2030-01-10 19:00', $over['party'] ?? 4, $over + $ok));
        $check(['slot' => '2030-01-12 19:00'], 'slot', 'closed');
        $check(['slot' => '2030-01-14 19:00'], 'slot', 'closed');
        $check(['slot' => '2030-01-10 16:00'], 'slot', 'closed');
        $check(['slot' => '2030-01-10 22:30'], 'slot', 'closed');
        $check(['slot' => '2030-01-10 19:10'], 'slot', 'off_grid');
        $check(['slot' => '2030-01-01 10:30'], 'slot', 'closed');
        $check(['slot' => '2031-06-10 19:00'], 'slot', 'too_far');
        $check(['party' => 9], 'party_size', 'too_large');
        $check(['party' => 1], 'party_size', 'too_small');
        $check(['party' => 'x'], 'party_size', 'format');
        $check(['name' => '  '], 'name', 'required');
        $check(['email' => ''], 'email', 'required');
        $check(['email' => 'nope'], 'email', 'format');
        $check(['phone' => ''], 'phone', 'required');
        $check(['phone' => 'abc'], 'phone', 'format');
        $check(['slot' => 'tomorrow'], 'slot', 'format');
        $this->assertSame(['result' => 'invalid', 'field' => 'area', 'reason' => 'unknown'], Reservations::create($this->app(), ['area_id' => 999, 'slot' => '2030-01-10 19:00', 'party_size' => 2, 'name' => 'x', 'email' => 'x@example.com'], $this->now));
        $this->db()->insert('reservation_off', ['area_id' => $area, 'off_from' => '2030-01-01 00:00:00', 'off_to' => '2030-01-01 23:59:59']);
        $this->assertSame('too_soon', $this->book($this->area(['name' => 'B', 'lead_min' => 600]), '2030-01-01 19:00', 2)['reason']);
    }

    public function testOperatorMayLeaveEmailAndSkipGridAndLead(): void
    {
        $area = $this->area(['lead_min' => 600]);
        $r = Reservations::create($this->app(), ['area_id' => $area, 'slot' => '2030-01-01 19:10', 'party_size' => 1, 'name' => 'Walk-in', 'by' => 'admin'], $this->now);
        $this->assertSame('ok', $r['result']);
        $this->assertSame('', $r['reservation']['email']);
        $closed = Reservations::create($this->app(), ['area_id' => $area, 'slot' => '2030-01-01 12:00', 'party_size' => 1, 'name' => 'Walk-in', 'by' => 'admin'], $this->now);
        $this->assertSame('closed', $closed['reason'], 'opening hours apply to the team too');
    }

    public function testFullOffersTimesThenNextDay(): void
    {
        $area = $this->area(['capacity' => 4, 'min_party' => 1]);
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:00', 4)['result']);
        $full = $this->book($area, '2030-01-10 19:00', 2);
        $this->assertSame('full', $full['result']);
        $this->assertSame(['2030-01-10 18:00', '2030-01-10 20:00'], $full['times'], 'the nearest free ones, sorted');
        $this->assertNull($full['next_day']);
        // fill the whole day
        for ($h = 17; $h <= 22; $h++) {
            foreach (['00', '30'] as $m) {
                $this->db()->insert('reservations', ['area_id' => $area, 'starts_at' => "2030-01-10 $h:$m:00", 'ends_at' => date('Y-m-d H:i:s', strtotime("2030-01-10 $h:$m:00 +60 minutes")), 'party_size' => 4,
                    'status' => 'confirmed', 'token_hash' => hash('sha256', "$h$m"), 'created_at' => '2030-01-01 10:00:00']);
            }
        }
        $day = $this->book($area, '2030-01-10 19:00', 2);
        $this->assertSame('full', $day['result']);
        $this->assertSame([], $day['times']);
        $this->assertSame('2030-01-11', $day['next_day']);
        $this->assertSame('full', $this->book($area, '2030-01-10 19:00', 5, ['min_party' => 1])['result'] ?? 'x');
    }

    public function testForceByOperatorOnly(): void
    {
        $area = $this->area(['capacity' => 4, 'min_party' => 1]);
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:00', 4)['result']);
        $this->assertSame('full', $this->book($area, '2030-01-10 19:00', 1, ['force' => true])['result'], 'a guest cannot force');
        $r = $this->book($area, '2030-01-10 19:00', 3, ['by' => 'admin', 'force' => true]);
        $this->assertSame('ok', $r['result']);
        $this->assertSame('full', $this->book($area, '2030-01-10 19:00', 3, ['by' => 'admin'])['result'], 'without force the team is bound too');
    }

    public function testConfirmRechecksAndForce(): void
    {
        $area = $this->area(['capacity' => 8, 'min_party' => 1, 'confirm_from_party' => 6]);
        $p = $this->book($area, '2030-01-10 19:00', 6);
        $this->assertSame('pending', $p['reservation']['status']);
        $id = (int) $p['reservation']['id'];
        // the hold still blocks 6 of 8 seats; a pending one is released by expiry: expire it, let somebody else take the seats
        $this->db()->run("UPDATE {reservations} SET hold_until = '2020-01-01 00:00:00' WHERE id = ?", [$id]);
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:00', 5)['result'], 'seats of an expired hold are free');
        $this->db()->run("UPDATE {reservations} SET hold_until = '2030-01-03 10:00:00' WHERE id = ?", [$id]);
        $full = Reservations::confirm($this->app(), $id, false, 'admin', $this->now);
        $this->assertSame('full', $full['result']);
        $this->assertSame('pending', Reservations::find($this->db(), $id)['status']);
        $ok = Reservations::confirm($this->app(), $id, true, 'admin', $this->now);
        $this->assertSame('ok', $ok['result']);
        $this->assertSame('confirmed', $ok['reservation']['status']);
        $this->assertNull($ok['reservation']['hold_until']);
        $this->assertSame(['result' => 'invalid', 'field' => 'status', 'reason' => 'state'], Reservations::confirm($this->app(), $id, false, 'admin', $this->now));
    }

    public function testConfirmOfAnExpiredRequestIsRefused(): void
    {
        $area = $this->area(['confirm_from_party' => 6]);
        $id = (int) $this->book($area, '2030-01-10 19:00', 6)['reservation']['id'];
        $later = new \DateTimeImmutable('2030-01-03 10:00:00');
        $this->assertSame(['result' => 'invalid', 'field' => 'status', 'reason' => 'expired'], Reservations::confirm($this->app(), $id, false, 'admin', $later), 'not swept yet');
        $this->assertSame(1, Reservations::closeExpired($this->db(), $later));
        $this->assertSame('expired', Reservations::find($this->db(), $id)['status']);
        $this->assertSame('expired', Reservations::confirm($this->app(), $id, true, 'admin', $later)['reason']);
    }

    public function testCloseExpiredMarksOnlyRunOutHolds(): void
    {
        $area = $this->area(['confirm_from_party' => 6]);
        $a = (int) $this->book($area, '2030-01-10 19:00', 6)['reservation']['id'];
        $b = (int) $this->book($area, '2030-01-10 21:00', 6)['reservation']['id'];
        $this->db()->run("UPDATE {reservations} SET hold_until = '2020-01-01 00:00:00' WHERE id = ?", [$a]);
        $this->assertSame(1, Reservations::closeExpired($this->db()));
        $this->assertSame(['expired', 'pending'], [Reservations::find($this->db(), $a)['status'], Reservations::find($this->db(), $b)['status']]);
    }

    public function testCancelFreesSeatsAndStatusRules(): void
    {
        $area = $this->area(['capacity' => 4, 'min_party' => 1]);
        $id = (int) $this->book($area, '2030-01-10 19:00', 4)['reservation']['id'];
        $this->assertSame('full', $this->book($area, '2030-01-10 19:00', 1)['result']);
        $this->assertTrue(Reservations::cancel($this->app(), $id, 'customer'));
        $this->assertFalse(Reservations::cancel($this->app(), $id, 'customer'), 'only once');
        $row = Reservations::find($this->db(), $id);
        $this->assertSame(['cancelled', 'customer'], [$row['status'], $row['cancelled_by']]);
        $this->assertNotNull($row['cancelled_at']);
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:00', 4)['result']);
        $c = (int) $this->book($area, '2030-01-10 21:30', 1)['reservation']['id'];
        $this->assertTrue(Reservations::setStatus($this->app(), $c, 'no_show'));
        $this->assertFalse(Reservations::setStatus($this->app(), $c, 'done'), 'only a confirmed one');
        $this->assertFalse(Reservations::setStatus($this->app(), $c, 'cancelled'));
    }

    public function testDecline(): void
    {
        $area = $this->area(['confirm_from_party' => 6]);
        $id = (int) $this->book($area, '2030-01-10 19:00', 6)['reservation']['id'];
        $this->assertTrue(Reservations::decline($this->app(), $id, 'admin'));
        $this->assertFalse(Reservations::decline($this->app(), $id, 'admin'));
        $this->assertSame('declined', Reservations::find($this->db(), $id)['status']);
    }

    public function testChangeFollowsTheRule(): void
    {
        $area = $this->area(['capacity' => 6, 'min_party' => 1]);
        $a = (int) $this->book($area, '2030-01-10 19:00', 4)['reservation']['id'];
        $this->book($area, '2030-01-10 21:00', 5);
        $moved = Reservations::change($this->app(), $a, '2030-01-10 19:30', 6, false, $this->now);
        $this->assertSame('ok', $moved['result'], 'its own seats are not counted twice');
        $this->assertSame(['2030-01-10 19:30:00', '2030-01-10 20:30:00', 6], [$moved['reservation']['starts_at'], $moved['reservation']['ends_at'], (int) $moved['reservation']['party_size']]);
        $this->assertSame('full', Reservations::change($this->app(), $a, '2030-01-10 21:00', 2, false, $this->now)['result']);
        $this->assertSame('ok', Reservations::change($this->app(), $a, '2030-01-10 21:00', 2, true, $this->now)['result']);
        $this->assertSame('closed', Reservations::change($this->app(), $a, '2030-01-10 12:00', 2, false, $this->now)['reason']);
        $this->assertSame('too_large', Reservations::change($this->app(), $a, '2030-01-10 19:00', 501, false, $this->now)['reason']);
        Reservations::cancel($this->app(), $a, 'admin');
        $this->assertSame('state', Reservations::change($this->app(), $a, '2030-01-10 19:00', 2, false, $this->now)['reason']);
    }

    public function testChangeOfAnExpiredRequestIsRefused(): void
    {
        $area = $this->area(['confirm_from_party' => 6]);
        $id = (int) $this->book($area, '2030-01-10 19:00', 6)['reservation']['id'];
        $later = new \DateTimeImmutable('2030-01-03 10:00:00');
        $this->assertSame(['result' => 'invalid', 'field' => 'status', 'reason' => 'expired'], Reservations::change($this->app(), $id, '2030-01-11 19:00', 6, false, $later), 'not swept yet');
        $row = Reservations::find($this->db(), $id);
        $this->assertSame('2030-01-10 19:00:00', $row['starts_at'], 'nothing was moved');
    }

    public function testChangeOfAPendingRequestKeepsTheHoldBeforeTheNewStart(): void
    {
        $area = $this->area(['confirm_from_party' => 6]);
        $id = (int) $this->book($area, '2030-01-10 19:00', 6)['reservation']['id']; // held until 2030-01-03 10:00
        $moved = Reservations::change($this->app(), $id, '2030-01-02 17:30', 6, false, $this->now);
        $this->assertSame('ok', $moved['result']);
        $this->assertSame('2030-01-02 15:30:00', $moved['reservation']['hold_until'], 'two hours before the new start, not at the start');
        $this->assertSame('pending', $moved['reservation']['status']);
    }

    public function testChangeOfAPendingRequestWithTooLittleTimeToAnswer(): void
    {
        $area = $this->area(['confirm_from_party' => 6]);
        $id = (int) $this->book($area, '2030-01-10 19:00', 6)['reservation']['id'];
        $soon = new \DateTimeImmutable('2030-01-02 15:00:00'); // the hold would end at 15:30
        $this->assertSame(['result' => 'invalid', 'field' => 'slot', 'reason' => 'too_soon_for_request'], Reservations::change($this->app(), $id, '2030-01-02 17:30', 6, false, $soon));
        $this->assertSame('2030-01-10 19:00:00', Reservations::find($this->db(), $id)['starts_at']);
        $this->assertSame('ok', Reservations::change($this->app(), $id, '2030-01-02 19:30', 6, false, $soon)['result'], 'with an hour and a half left it works');
    }

    public function testMaxPerSlot(): void
    {
        $area = $this->area(['max_per_slot' => 1, 'min_party' => 1]);
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:00', 1)['result']);
        $this->assertSame('full', $this->book($area, '2030-01-10 19:00', 1)['result']);
        $this->assertSame('ok', $this->book($area, '2030-01-10 19:30', 1)['result']);
    }

    public function testLockTimeoutIsNotFull(): void
    {
        $area = $this->area();
        $other = \Talea\Core\Db::fromConfig($this->dbConfig());
        $name = 'reservation-area-' . $this->db()->prefix . $area;
        if ($this->isSqlite()) {
            $this->markTestSkipped('The SQLite lock is per connection of one process; the race test covers waiting for it.');
        }
        $this->assertTrue($other->lock($name, 0));
        try {
            $r = $this->book($area, '2030-01-10 19:00', 2);
        } finally {
            $other->unlock($name);
        }
        $this->assertSame(['result' => 'error', 'reason' => 'lock'], $r);
    }

    public function testPurgeAndAnonymise(): void
    {
        $area = $this->area();
        $old = (int) $this->book($area, '2030-01-10 19:00', 2)['reservation']['id'];
        $this->db()->run("UPDATE {reservations} SET starts_at = '2020-01-10 19:00:00', ends_at = '2020-01-10 20:00:00' WHERE id = ?", [$old]);
        $keep = (int) $this->book($area, '2030-01-11 19:00', 2)['reservation']['id'];
        $app = $this->app();
        $app->settings()->set('enquiries_months', '6');
        $app->settings()->set('enquiries_expiry', 'anonymise');
        $this->assertSame(1, Reservations::purge($app));
        $row = Reservations::find($this->db(), $old);
        $this->assertSame(['', ''], [$row['name'], $row['email']]);
        $this->assertNotNull($row['anonymised_at']);
        $this->assertSame('Eva', Reservations::find($this->db(), $keep)['name']);
        $this->assertTrue(Reservations::anonymise($app, $keep));
        $this->assertFalse(Reservations::anonymise($app, $keep));
        $app->settings()->set('enquiries_expiry', 'delete');
        $this->assertSame(1, Reservations::purge($app));
        $this->assertNull(Reservations::find($this->db(), $old));
    }

    public function testPersonalDataFindsAndErases(): void
    {
        $area = $this->area();
        $id = (int) $this->book($area, '2030-01-10 19:00', 2, ['email' => 'Guest@Example.com'])['reservation']['id'];
        $found = PersonalData::find($this->db(), 'guest@example.com');
        $this->assertCount(1, $found['reservations']);
        $this->assertSame('Dining room', $found['reservations'][0]['area']);
        $this->assertSame(1, PersonalData::counts($found)['reservations']);
        $result = PersonalData::erase($this->app(), 'guest@example.com');
        $this->assertSame(1, $result['erased']['reservations']);
        $this->assertNull(Reservations::find($this->db(), $id));
    }

    public function testFeatureFlag(): void
    {
        $s = $this->app()->settings();
        $this->assertFalse(Reservations::isOn($s));
        $s->set('extensions', 'bookings');
        $this->assertFalse(Reservations::isOn($s));
        $s->set('extensions', 'reservations');
        $this->assertTrue(Reservations::isOn($s));
        $this->assertFalse(\Talea\Core\Booking::isOn($s));
    }
}
