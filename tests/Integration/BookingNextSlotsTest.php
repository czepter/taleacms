<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Builder\Context;
use Talea\Builder\Elements\Booking as BookingElement;
use Talea\Core\App;
use Talea\Core\Booking;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies that Booking::nextSlots() and the public Booking element match day-by-day Booking::availability()
 * (service-specific vs general vs site hours, staff-off days, bookings, chunk and horizon boundaries) with bounded queries.
 */
final class BookingNextSlotsTest extends DatabaseTestCase
{
    private \DateTimeImmutable $now;

    /** @var list<array<string, mixed>> */
    private array $services = [];

    /** @var array{alice: array<string, mixed>, bob: array<string, mixed>, carol: array<string, mixed>, inactive: array<string, mixed>} */
    private array $staff = [];

    protected function setUp(): void
    {
        parent::setUp();
        date_default_timezone_set('Europe/Prague');
        $this->now = new \DateTimeImmutable('2030-05-06 08:00:00', new \DateTimeZone('Europe/Prague')); // Monday
        $s = new Settings($this->db());
        foreach ([
            'site_name' => 'Studio Test',
            'site_url' => 'https://studio.test',
            'site_language' => 'en',
            'time_zone' => 'Europe/Prague',
            'secret_key' => str_repeat('s', 64),
            'extensions' => 'bookings',
            'booking_lead_hours' => '2',
            'booking_horizon_days' => '35',
            'hours_monday' => '',
            'hours_tuesday' => '',
            'hours_wednesday' => '',
            'hours_thursday' => '',
            'hours_friday' => '09:00-11:00',
            'hours_saturday' => '',
            'hours_sunday' => '',
        ] as $k => $v) {
            $s->set($k, $v);
        }

        $app = $this->app();
        for ($i = 1; $i <= 5; $i++) {
            $service = Booking::saveService($app, [
                'name' => "Service $i",
                'duration_min' => 60,
                'buffer_min' => 15,
                'price_text' => '$' . (30 + $i * 10),
                'description' => "Description $i",
                'active' => true,
            ]);
            $this->assertIsArray($service);
            $this->services[] = $service;
        }
        $inactiveService = Booking::saveService($app, ['name' => 'Retired', 'duration_min' => 30, 'active' => false]);
        $this->assertIsArray($inactiveService);

        $activeIds = array_column($this->services, 'id');
        $allServiceIds = [...$activeIds, (int) $inactiveService['id']];

        // Alice: general hours Mon-Fri 09:00-12:00, PLUS service-specific hours for Service 1 (Tue & Thu, split ranges)
        $alice = Booking::saveStaff($app, [
            'name' => 'Alice',
            'email' => 'alice@studio.test',
            'services' => $allServiceIds,
            'hours' => [1 => '09:00-12:00', 2 => '09:00-12:00', 3 => '09:00-12:00', 4 => '09:00-12:00', 5 => '09:00-12:00'],
            'service_hours' => [$activeIds[0] => [2 => '10:00-12:00, 14:00-16:00', 4 => '13:00-15:00']],
        ]);
        // Bob: general hours only (Wed 09:00-11:00), no service-specific hours
        $bob = Booking::saveStaff($app, [
            'name' => 'Bob',
            'email' => 'bob@studio.test',
            'services' => $activeIds,
            'hours' => [3 => '09:00-11:00'],
        ]);
        // Carol: no own hours -> falls back to site opening hours (Fri 09:00-11:00)
        $carol = Booking::saveStaff($app, [
            'name' => 'Carol',
            'email' => 'carol@studio.test',
            'services' => $activeIds,
        ]);
        // Inactive staff member with daily hours: must never contribute slots
        $inactive = Booking::saveStaff($app, [
            'name' => 'Inactive',
            'email' => 'inactive@studio.test',
            'active' => false,
            'services' => $activeIds,
            'hours' => [1 => '08:00-18:00', 2 => '08:00-18:00', 3 => '08:00-18:00', 4 => '08:00-18:00', 5 => '08:00-18:00'],
        ]);
        $this->assertIsArray($alice);
        $this->assertIsArray($bob);
        $this->assertIsArray($carol);
        $this->assertIsArray($inactive);
        $this->staff = ['alice' => $alice, 'bob' => $bob, 'carol' => $carol, 'inactive' => $inactive];

        $db = $this->db();
        // Site closed exception on Friday 2030-05-10 (blocks Carol's site hours and Alice's general hours)
        $db->insert('hours_exceptions', ['date_from' => '2030-05-10', 'date_to' => '2030-05-10', 'closed' => 1, 'hours' => '', 'note' => 'Holiday', 'notice_days' => 0, 'created_at' => '2030-05-01 10:00:00']);

        // Alice off across the first 14-day chunk boundary (2030-05-19 .. 2030-05-22 covers Tue 2030-05-21)
        $db->insert('booking_off', ['staff_id' => $alice['id'], 'off_from' => '2030-05-19 00:00:00', 'off_to' => '2030-05-22 00:00:00', 'note' => 'Trip']);
        // Site-wide day off on Wed 2030-05-15 (blocks Bob)
        $db->insert('booking_off', ['staff_id' => null, 'off_from' => '2030-05-15 00:00:00', 'off_to' => '2030-05-16 00:00:00', 'note' => 'Maintenance']);

        // Confirmed booking on Tue 2030-05-07 10:00-11:00 for Alice (with 15m buffer -> blocks 11:00 as well)
        $this->insertBooking((int) $activeIds[0], (int) $alice['id'], '2030-05-07 10:00:00', '2030-05-07 11:00:00', 'confirmed', null);
        // Active pending hold on Thu 2030-05-09 13:00-14:00 for Alice -> blocks
        $this->insertBooking((int) $activeIds[0], (int) $alice['id'], '2030-05-09 13:00:00', '2030-05-09 14:00:00', 'pending', '2099-01-01 00:00:00');
        // Expired pending hold on Wed 2030-05-08 09:00-10:00 for Bob -> does NOT block
        $this->insertBooking((int) $activeIds[0], (int) $bob['id'], '2030-05-08 09:00:00', '2030-05-08 10:00:00', 'pending', '2020-01-01 00:00:00');
        // Cancelled booking on Wed 2030-05-08 10:00-11:00 for Bob -> does NOT block
        $this->insertBooking((int) $activeIds[0], (int) $bob['id'], '2030-05-08 10:00:00', '2030-05-08 11:00:00', 'cancelled', null);
        // Confirmed booking near the horizon boundary (Mon 2030-06-10 is day +35; 11:00-12:00 blocks 10:00 & 11:00 via buffer, leaving 09:00 free)
        $this->insertBooking((int) $activeIds[1], (int) $alice['id'], '2030-06-10 11:00:00', '2030-06-10 12:00:00', 'confirmed', null);
    }

    private function app(): App
    {
        $app = new App($this->dbConfig(), Request::fromGlobals());
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());

        return $app;
    }

    private function insertBooking(int $serviceId, int $staffId, string $start, string $end, string $status, ?string $holdUntil): void
    {
        $this->db()->insert('bookings', [
            'service_id' => $serviceId,
            'staff_id' => $staffId,
            'starts_at' => $start,
            'ends_at' => $end,
            'name' => 'Guest',
            'email' => 'guest@studio.test',
            'status' => $status,
            'token_hash' => hash('sha256', $serviceId . '|' . $staffId . '|' . $start . '|' . $status),
            'hold_until' => $holdUntil,
            'created_at' => '2030-05-01 10:00:00',
        ]);
    }

    /** Reference day-by-day loop matching the previous Booking element behaviour. @return list<string> */
    private function dayByDaySlots(App $app, array $service, int $staffId, int $limit): array
    {
        $out = [];
        $horizon = $app->settings()->int('booking_horizon_days');
        for ($i = 0; $i <= $horizon && count($out) < $limit; $i++) {
            $day = $this->now->modify('+' . $i . ' days')->format('Y-m-d');
            foreach (array_keys(Booking::availability($app, $service, $staffId, $day, $this->now)) as $time) {
                $out[] = $day . ' ' . $time;
                if (count($out) >= $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    public function testNextSlotsMatchesDayByDayAvailabilityAndBoundsQueries(): void
    {
        $app = $this->app();
        $app->settings()->get('site_name'); // prime settings cache
        $service1 = $this->services[0];
        $service2 = $this->services[1];
        $activeStaff = Booking::staff($this->db());

        // 1. Service 1, anyone (Alice uses service-specific hours, Bob uses general hours, Carol uses site hours)
        $expectedAll = $this->dayByDaySlots($app, $service1, 0, 40);
        $this->assertNotEmpty($expectedAll);
        // Verify Alice's service-specific hours replaced (not merged with) her general Monday 09:00 hours
        $this->assertNotContains('2030-05-06 10:00', $expectedAll, 'Alice has service-specific hours on Tue/Thu only for Service 1');
        // Verify Alice's confirmed booking at 10:00 with 15m buffer blocked 10:00 and 11:00, leaving 14:00 & 15:00
        $this->assertNotContains('2030-05-07 10:00', $expectedAll);
        $this->assertNotContains('2030-05-07 11:00', $expectedAll);
        $this->assertContains('2030-05-07 14:00', $expectedAll);
        // Verify site closed exception on Fri 2030-05-10 blocked Carol
        $this->assertNotContains('2030-05-10 09:00', $expectedAll);
        // Verify site-wide off day on Wed 2030-05-15 blocked Bob
        $this->assertNotContains('2030-05-15 09:00', $expectedAll);
        // Verify Alice's off range across the 14-day chunk boundary blocked Tue 2030-05-21
        $this->assertNotContains('2030-05-21 10:00', $expectedAll);

        $before = $this->db()->queryCount;
        $actualAll = Booking::nextSlots($app, $service1, 0, 40, $this->now, $activeStaff);
        $queriesAll = $this->db()->queryCount - $before;
        $this->assertSame($expectedAll, $actualAll);
        // 35-day horizon = 3 chunks max -> 2 base queries + 3 * 2 span queries = 8 queries max
        $this->assertLessThanOrEqual(8, $queriesAll, 'nextSlots() with preloaded staff runs at most 2 + 2*chunks queries');
        $this->assertSame($expectedAll, Booking::nextSlots($app, $service1, 0, 40, $this->now), 'same result without preloaded staff');

        // 2. Per-staff parity: Alice (service-specific), Bob (general), Carol (site fallback), inactive (empty)
        foreach ([$this->staff['alice']['id'], $this->staff['bob']['id'], $this->staff['carol']['id'], $this->staff['inactive']['id']] as $sid) {
            $expected = $this->dayByDaySlots($app, $service1, (int) $sid, 40);
            $this->assertSame($expected, Booking::nextSlots($app, $service1, (int) $sid, 40, $this->now, $activeStaff), "parity for staff $sid on service 1");
        }

        // 3. Service 2 for Alice: falls back to Alice's general hours (Mon-Fri 09:00-12:00), checks exact day +35 horizon boundary
        $expectedS2 = $this->dayByDaySlots($app, $service2, (int) $this->staff['alice']['id'], 80);
        $this->assertContains('2030-06-10 09:00', $expectedS2, 'day +35 (horizon boundary) is included');
        $this->assertNotContains('2030-06-10 11:00', $expectedS2, 'confirmed booking on day +35 is excluded');
        $this->assertNotContains('2030-06-11 09:00', $expectedS2, 'day +36 (past horizon) is excluded');
        $this->assertSame($expectedS2, Booking::nextSlots($app, $service2, (int) $this->staff['alice']['id'], 80, $this->now, $activeStaff));

        // 4. Limit stopping inside first 14-day chunk runs only 1 span (4 queries total)
        $beforeShort = $this->db()->queryCount;
        $short = Booking::nextSlots($app, $service1, 0, 5, $this->now, $activeStaff);
        $queriesShort = $this->db()->queryCount - $beforeShort;
        $this->assertSame(array_slice($expectedAll, 0, 5), $short);
        $this->assertSame(4, $queriesShort, 'single 14-day chunk uses 4 queries (weekHours, exceptions, booked, booking_off)');
        $this->assertSame([], Booking::nextSlots($app, $service1, 0, 0, $this->now, $activeStaff));

        // 5. Full 60-day sparse horizon stays bounded (<= 12 queries, down from 680+)
        $app->settings()->set('booking_horizon_days', '60');
        $app->settings()->get('booking_horizon_days');
        $beforeSparse = $this->db()->queryCount;
        $sparse = Booking::nextSlots($app, $service1, (int) $this->staff['bob']['id'], 40, $this->now, $activeStaff);
        $queriesSparse = $this->db()->queryCount - $beforeSparse;
        $this->assertSame($this->dayByDaySlots($app, $service1, (int) $this->staff['bob']['id'], 40), $sparse);
        $this->assertLessThanOrEqual(12, $queriesSparse, '60-day sparse scan uses at most 12 queries (2 base + 5 chunks * 2)');

        // 6. Booking::days() benefits from batched booking_hours in calendar()
        $beforeDays = $this->db()->queryCount;
        $days = Booking::days($app, $service1, 0, '2030-05', $this->now);
        $queriesDays = $this->db()->queryCount - $beforeDays;
        $this->assertNotEmpty($days);
        $this->assertLessThanOrEqual(6, $queriesDays, 'Booking::days() loads all staff hours in one query');
    }

    public function testBookingElementRenderAvoidsNPlusOneQueries(): void
    {
        $app = $this->app();
        $app->settings()->get('site_name');
        $baseContent = [
            'service' => 0,
            'single_service' => '',
            'staff_member' => 0,
            'button_text' => 'Book the appointment',
            'thank_you' => 'Thanks',
            'thank_you_page' => '',
            'consent' => 'I agree.',
        ];

        // Multi-service picker (5 services, 3 staff, plus 1 inactive service linked to Alice)
        $beforePicker = $this->db()->queryCount;
        $pickerHtml = BookingElement::render(['id' => 'bk1', 'type' => 'booking', 'content' => $baseContent], '', '', new Context($app, false, 'page:1'));
        $pickerQueries = $this->db()->queryCount - $beforePicker;
        $this->assertStringContainsString($this->services[0]['public_id'], $pickerHtml);
        $this->assertStringContainsString($this->staff['alice']['public_id'], $pickerHtml);
        $this->assertStringNotContainsString($this->staff['inactive']['public_id'], $pickerHtml);
        // 2 (services) + 2 (staff) + at most 1 (publicId fallback for the inactive service linked to Alice)
        $this->assertLessThanOrEqual(5, $pickerQueries, 'multi-service picker avoids staffFor() and per-item publicId() N+1 queries');

        // Fixed service + fixed staff: renders slots using batched nextSlots()
        $fixedContent = ['service' => $this->services[1]['id'], 'staff_member' => $this->staff['alice']['id']] + $baseContent;
        $beforeFixed = $this->db()->queryCount;
        $fixedHtml = BookingElement::render(['id' => 'bk2', 'type' => 'booking', 'content' => $fixedContent], '', '', new Context($app, false, 'page:1'));
        $fixedQueries = $this->db()->queryCount - $beforeFixed;
        $this->assertStringContainsString('value="' . $this->services[1]['public_id'] . '"', $fixedHtml);
        $this->assertStringContainsString('value="' . $this->staff['alice']['public_id'] . '"', $fixedHtml);
        $this->assertLessThanOrEqual(12, $fixedQueries, 'fixed-service booking form uses bounded queries');

        // fixed() with preloaded arrays matches fixed() without them (including inactive IDs)
        $services = Booking::services($this->db());
        $staff = Booking::staff($this->db());
        $this->assertSame(
            BookingElement::fixed($this->db(), $fixedContent),
            BookingElement::fixed($this->db(), $fixedContent, $services, $staff),
        );
        $inactiveContent = ['service' => 999999, 'staff_member' => $this->staff['inactive']['id']] + $baseContent;
        $this->assertSame(
            BookingElement::fixed($this->db(), $inactiveContent),
            BookingElement::fixed($this->db(), $inactiveContent, $services, $staff),
        );
    }
}
