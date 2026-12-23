<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\App;
use Talea\Core\Booking;
use Talea\Core\Request;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * The buffer of the service of an existing booking is kept free after it, the buffer of the new booking before it: what
 * availability() offers, what book() takes and what confirm() accepts follow the same rule.
 */
final class BookingBufferTest extends DatabaseTestCase
{
    private int $staff = 0;

    private int $long = 0;

    private int $short = 0;

    private string $day = '';

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->db();
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://example.com'], ['name']);
        $this->day = date('Y-m-d', strtotime('+3 days'));
        $this->long = $db->insert('booking_services', ['name' => 'Long buffer', 'duration_min' => 30, 'buffer_min' => 60]);
        $this->short = $db->insert('booking_services', ['name' => 'No buffer', 'duration_min' => 30, 'buffer_min' => 0]);
        $this->staff = $db->insert('booking_staff', ['name' => 'Buffer person']);
        foreach ([$this->long, $this->short] as $service) {
            $db->insert('booking_staff_services', ['staff_id' => $this->staff, 'service_id' => $service]);
        }
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            $db->insert('booking_hours', ['staff_id' => $this->staff, 'weekday' => $weekday, 'time_from' => '09:00', 'time_to' => '17:00']);
        }
        $db->pdo()->commit(); // book() runs its own transaction
    }

    protected function tearDown(): void
    {
        if ($this->staff > 0) {
            $db = $this->db();
            if ($db->pdo()->inTransaction()) {
                $db->pdo()->rollBack();
            }
            $db->run('DELETE FROM {bookings} WHERE staff_id = ?', [$this->staff]);
            $db->run('DELETE FROM {booking_staff} WHERE id = ?', [$this->staff]);
            $db->run('DELETE FROM {booking_services} WHERE id IN (?, ?)', [$this->long, $this->short]);
            $db->run('DELETE FROM {mail}');
            $db->run("DELETE FROM {settings} WHERE name = 'site_url'");
            $this->staff = 0;
        }
        parent::tearDown();
    }

    private function app(): App
    {
        $app = new App($this->dbConfig(), Request::fromGlobals());
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());

        return $app;
    }

    /** @return list<string> */
    private function offered(int $service): array
    {
        $app = $this->app();

        return array_keys(Booking::availability($app, Booking::service($app->db(), $service), $this->staff, $this->day));
    }

    private function book(int $service, string $time): ?string
    {
        return Booking::book($this->app(), ['service_id' => $service, 'staff_id' => $this->staff, 'slot' => $this->day . ' ' . $time, 'name' => 'Guest', 'email' => 'guest@example.com', 'by' => 'admin'])[1];
    }

    private function row(int $service, string $from, string $to, string $status): int
    {
        return $this->db()->insert('bookings', ['service_id' => $service, 'staff_id' => $this->staff, 'starts_at' => $this->day . ' ' . $from . ':00', 'ends_at' => $this->day . ' ' . $to . ':00',
            'name' => 'Guest', 'email' => 'guest@example.com', 'status' => $status, 'token_hash' => hash('sha256', $from . $status), 'hold_until' => $status === 'pending' ? '2020-01-01 00:00:00' : null, 'created_at' => date('Y-m-d H:i:s')]);
    }

    private function confirm(int $id): ?string
    {
        $app = $this->app();

        return Booking::confirm($app, (array) Booking::find($app->db(), $id), 'admin');
    }

    public function testTheBufferOfAnExistingBookingIsKeptAfterIt(): void
    {
        $this->assertNull($this->book($this->long, '10:00'));
        $offered = $this->offered($this->short);
        $this->assertContains('09:30', $offered, 'the new service has no buffer: it may end when the booking starts');
        $this->assertNotContains('10:30', $offered);
        $this->assertNotContains('11:00', $offered);
        $this->assertContains('11:30', $offered);
        $this->assertSame('taken', $this->book($this->short, '11:00'));
        $this->assertNull($this->book($this->short, '11:30'));
    }

    public function testTheBufferOfTheNewBookingMustFitBeforeAnExistingOne(): void
    {
        $this->assertNull($this->book($this->short, '13:00'));
        $offered = $this->offered($this->long);
        $this->assertContains('11:30', $offered);
        $this->assertNotContains('12:00', $offered);
        $this->assertContains('13:30', $offered, 'the booking before has no buffer: the time right after it is free');
        $this->assertNull($this->book($this->long, '13:30'));
    }

    public function testAcceptingFollowsTheRuleOfTheOfferedTimes(): void
    {
        $this->row($this->long, '10:00', '10:30', 'confirmed');
        $close = $this->row($this->short, '10:30', '11:00', 'pending');
        $this->assertNotContains('10:30', $this->offered($this->short));
        $this->assertStringContainsString('taken', (string) $this->confirm($close), 'the buffer of the booking before is kept');
    }

    public function testABookingWhoseServiceIsGoneHasNoBuffer(): void
    {
        $this->row(999999, '13:00', '13:30', 'done');
        $this->assertContains('13:30', $this->offered($this->long));
        $request = $this->row($this->long, '13:30', '14:00', 'pending');
        $this->assertNull($this->confirm($request), 'what is offered can be accepted');
    }
}
