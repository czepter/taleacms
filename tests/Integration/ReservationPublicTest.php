<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Builder\Context;
use Talea\Builder\Elements\Reservation;
use Talea\Core\App;
use Talea\Core\Request;
use Talea\Core\ReservationAreas;
use Talea\Core\ReservationPublic;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** Public reservation availability and form rendering: output parity across edge cases and bounded query counts. */
final class ReservationPublicTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $s = new Settings($this->db());
        foreach ([
            'site_name' => 'Trattoria',
            'site_language' => 'en',
            'site_email' => 'owner@example.test',
            'site_url' => 'https://trattoria.test',
            'company_phone' => '+49 30 1234567',
            'extensions' => 'reservations',
            'secret_key' => str_repeat('a', 64),
        ] as $k => $v) {
            $s->set($k, $v);
        }
    }

    private function app(): App
    {
        $app = new App($this->dbConfig(), Request::fromGlobals());
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());
        $app->settings()->get('site_name'); // warm settings cache as a real page request does

        return $app;
    }

    /** @return array<string, mixed> */
    private function createArea(App $app, array $over = []): array
    {
        $hours = array_fill(1, 7, '12:00-14:00, 18:00-22:00');
        $r = ReservationAreas::saveArea($app, $over + [
            'name' => 'Dining room',
            'capacity' => 10,
            'slot_step_min' => 30,
            'duration_min' => 90,
            'min_party' => 1,
            'max_party' => 12,
            'confirm_from_party' => 6,
            'lead_min' => 0,
            'horizon_days' => 180,
            'cancel_hours' => 1,
            'notify' => true,
            'notify_email' => 'host@example.test',
            'hours' => $hours,
        ]);
        $this->assertSame('ok', $r['result'], (string) json_encode($r));

        return $r['area'];
    }

    private function fillDay(int $areaId, string $day, int $party = 10): void
    {
        foreach (['12:00', '18:00', '19:30', '21:00'] as $t) {
            $start = new \DateTimeImmutable($day . ' ' . $t);
            $this->db()->insert('reservations', [
                'area_id' => $areaId,
                'starts_at' => $start->format('Y-m-d H:i:s'),
                'ends_at' => $start->modify('+90 minutes')->format('Y-m-d H:i:s'),
                'party_size' => $party,
                'name' => 'Full Table',
                'email' => 'full@example.test',
                'phone' => '',
                'note' => '',
                'status' => 'confirmed',
                'token_hash' => hash('sha256', $areaId . '-' . $day . '-' . $t),
                'hold_until' => null,
                'cancelled_by' => '',
                'source' => 'web',
                'page_path' => '/reserve',
                'language' => '',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function node(string $areaPublicId, bool $chooseArea = false): array
    {
        return [
            'id' => 'rs1',
            'type' => 'reservation',
            'content' => [
                'area' => $areaPublicId,
                'choose_area' => $chooseArea,
                'button_text' => 'Reserve a table',
                'request_button_text' => 'Request a table',
            ],
        ];
    }

    private function context(App $app): Context
    {
        $ctx = new Context($app);
        $ctx->source = 'page:1';

        return $ctx;
    }

    public function testRenderNormalOpenDayUsesSingleAreasAndCalendarLoad(): void
    {
        $app = $this->app();
        $area = $this->createArea($app, ['name' => 'Room A', 'horizon_days' => 180]);
        $this->createArea($app, ['name' => 'Room B', 'horizon_days' => 365]);
        $ctx = $this->context($app);

        $this->db()->queryCount = 0;
        $html = Reservation::render($this->node((string) $area['public_id'], false), '', '', $ctx);
        $this->assertSame(5, $this->db()->queryCount, '1 areas query + 4 calendar queries for the chip window');

        $this->assertStringContainsString('class="tl-reservation"', $html);
        $this->assertStringContainsString('data-area="' . $area['public_id'] . '"', $html);
        // 20:30 is the last bookable slot of the day: always free on today until closing, and on tomorrow once today has no slots left
        $this->assertStringContainsString('name="time" value="20:30"', $html);
        $today = new \DateTimeImmutable('today');
        $this->assertSame(1, preg_match('/name="day" value="(\d{4}-\d{2}-\d{2})" checked/', $html, $dayMatch));
        $this->assertContains($dayMatch[1], [$today->format('Y-m-d'), $today->modify('+1 day')->format('Y-m-d')]);

        // choose_area=true reuses the same areas list without querying reservation_areas twice
        $this->db()->queryCount = 0;
        $chooseHtml = Reservation::render($this->node((string) $area['public_id'], true), '', '', $ctx);
        $this->assertSame(5, $this->db()->queryCount, 'choose_area=true must not query reservation_areas a second time');
        $this->assertStringContainsString('Room A', $chooseHtml);
        $this->assertStringContainsString('Room B', $chooseHtml);
    }

    public function testFullDayShowsNextOpenDayNoteAndReusesChipWindow(): void
    {
        $app = $this->app();
        $area = $this->createArea($app, ['horizon_days' => 90]);
        $ctx = $this->context($app);
        $today = new \DateTimeImmutable('today');
        $fullDay = $today->modify('+2 days')->format('Y-m-d');
        $expectedNext = $today->modify('+3 days')->format('Y-m-d');
        $this->fillDay((int) $area['id'], $fullDay);

        $this->db()->queryCount = 0;
        $html = Reservation::form($ctx, $this->node((string) $area['public_id']), '', $area, ['day' => $fullDay, 'party' => 2]);
        $this->assertLessThanOrEqual(4, $this->db()->queryCount, 'full day inside chips finds nextOpenDay from the same chip calendar');

        $expectedMsg = Reservation::dayFullMessage($fullDay, $expectedNext);
        $this->assertStringContainsString($expectedMsg, $html);
        $this->assertStringContainsString('name="next_day" value="' . $expectedNext . '"', $html);
        $this->assertSame($expectedNext, ReservationPublic::nextOpenDay($app, $area, $fullDay, 2));

        // Full day on the last chip day (+13) expands past the chip window to find +14
        $lastChip = $today->modify('+' . (ReservationPublic::DAY_CHOICES - 1) . ' days')->format('Y-m-d');
        $dayAfterChips = $today->modify('+' . ReservationPublic::DAY_CHOICES . ' days')->format('Y-m-d');
        $this->fillDay((int) $area['id'], $lastChip);

        $this->db()->queryCount = 0;
        $edgeHtml = Reservation::form($ctx, $this->node((string) $area['public_id']), '', $area, ['day' => $lastChip, 'party' => 2]);
        $this->assertLessThanOrEqual(6, $this->db()->queryCount, '4 chip queries + 2 range queries to locate next open day after chips');
        $this->assertStringContainsString('name="next_day" value="' . $dayAfterChips . '"', $edgeHtml);
    }

    public function testAllChipDaysClosedExpandsToFullHorizon(): void
    {
        $app = $this->app();
        $area = $this->createArea($app, ['horizon_days' => 90]);
        $ctx = $this->context($app);
        $today = new \DateTimeImmutable('today');
        $day14 = $today->modify('+' . ReservationPublic::DAY_CHOICES . ' days')->format('Y-m-d');

        $this->db()->insert('reservation_off', [
            'area_id' => (int) $area['id'],
            'off_from' => $today->format('Y-m-d 00:00:00'),
            'off_to' => $day14 . ' 00:00:00',
            'note' => 'Holiday',
        ]);

        $this->db()->queryCount = 0;
        $html = Reservation::render($this->node((string) $area['public_id']), '', '', $ctx);
        $this->assertLessThanOrEqual(7, $this->db()->queryCount, '1 areas + 4 chip calendar + 2 horizon range queries');

        $this->assertSame($day14, ReservationPublic::firstOpenDay($app, $area, 2));
        $this->assertStringContainsString('value="other" checked', $html);
        $this->assertStringContainsString('name="day_other" min="' . $today->format('Y-m-d') . '" max="' . $today->modify('+90 days')->format('Y-m-d') . '" value="' . $day14 . '"', $html);
        $this->assertStringContainsString('name="time" value="12:00"', $html);
        $this->assertSame(ReservationPublic::DAY_CHOICES, substr_count($html, '<small>closed</small>'));

        // Closing the entire horizon falls back to today with no next_day button and no extra nextOpenDay scan
        $this->db()->insert('reservation_off', [
            'area_id' => (int) $area['id'],
            'off_from' => $day14 . ' 00:00:00',
            'off_to' => $today->modify('+95 days')->format('Y-m-d 00:00:00'),
            'note' => 'Long closure',
        ]);

        $this->db()->queryCount = 0;
        $closedHtml = Reservation::render($this->node((string) $area['public_id']), '', '', $ctx);
        $this->assertLessThanOrEqual(7, $this->db()->queryCount, 'no extra nextOpenDay scan when the whole horizon is closed');
        $this->assertNull(ReservationPublic::firstOpenDay($app, $area, 2));
        $this->assertStringContainsString('We are closed on this day.', $closedHtml);
        $this->assertStringNotContainsString('name="next_day"', $closedHtml);
    }

    public function testGuestSelectedDayBeyondChipWindow(): void
    {
        $app = $this->app();
        $area = $this->createArea($app, ['horizon_days' => 90]);
        $ctx = $this->context($app);
        $today = new \DateTimeImmutable('today');

        // Open day beyond 14-day chip window
        $beyondOpen = $today->modify('+30 days')->format('Y-m-d');
        $this->db()->queryCount = 0;
        $openHtml = Reservation::form($ctx, $this->node((string) $area['public_id']), '', $area, ['day' => $beyondOpen, 'party' => 2]);
        $this->assertLessThanOrEqual(6, $this->db()->queryCount, '4 chip queries + 2 targeted range queries');
        $this->assertStringContainsString('value="other" checked', $openHtml);
        $this->assertStringContainsString('value="' . $beyondOpen . '"', $openHtml);
        $this->assertStringContainsString('name="time" value="12:00"', $openHtml);
        $this->assertStringNotContainsString('name="next_day"', $openHtml);

        // Full day beyond 14-day chip window with next day open (found in the same targeted window)
        $beyondFull = $today->modify('+35 days')->format('Y-m-d');
        $beyondNext = $today->modify('+36 days')->format('Y-m-d');
        $this->fillDay((int) $area['id'], $beyondFull);

        $this->db()->queryCount = 0;
        $fullHtml = Reservation::form($ctx, $this->node((string) $area['public_id']), '', $area, ['day' => $beyondFull, 'party' => 2]);
        $this->assertLessThanOrEqual(6, $this->db()->queryCount, 'nextOpenDay reuses the targeted window around the chosen day');
        $this->assertStringContainsString(Reservation::dayFullMessage($beyondFull, $beyondNext), $fullHtml);
        $this->assertStringContainsString('name="next_day" value="' . $beyondNext . '"', $fullHtml);

        // Full day beyond chips followed by a 15-day closure expands to the rest of the horizon
        $resumeDay = $today->modify('+51 days')->format('Y-m-d');
        $this->db()->insert('reservation_off', [
            'area_id' => (int) $area['id'],
            'off_from' => $beyondNext . ' 00:00:00',
            'off_to' => $resumeDay . ' 00:00:00',
            'note' => 'Break',
        ]);

        $this->db()->queryCount = 0;
        $expandedHtml = Reservation::form($ctx, $this->node((string) $area['public_id']), '', $area, ['day' => $beyondFull, 'party' => 2]);
        $this->assertLessThanOrEqual(8, $this->db()->queryCount, '4 chip + 2 targeted + 2 remainder horizon queries');
        $this->assertStringContainsString(Reservation::dayFullMessage($beyondFull, $resumeDay), $expandedHtml);
        $this->assertStringContainsString('name="next_day" value="' . $resumeDay . '"', $expandedHtml);
    }

    public function testFormStateMatchesPublicApiWithLeadTimeAndPartialFullSlots(): void
    {
        $app = $this->app();
        $area = $this->createArea($app, ['lead_min' => 120, 'horizon_days' => 30]);
        $now = new \DateTimeImmutable('2030-05-10 11:00:00');
        $day = '2030-05-10';
        // Fill 18:00-19:30 so 18:00 and 18:30 are full while 12:00/12:30 are inside the 2h lead time ('soon') and 19:30+ are free
        $this->db()->insert('reservations', [
            'area_id' => (int) $area['id'],
            'starts_at' => '2030-05-10 18:00:00',
            'ends_at' => '2030-05-10 19:30:00',
            'party_size' => 10,
            'name' => 'Group',
            'email' => 'group@example.test',
            'phone' => '',
            'note' => '',
            'status' => 'confirmed',
            'token_hash' => hash('sha256', 'lead-test'),
            'hold_until' => null,
            'cancelled_by' => '',
            'source' => 'web',
            'page_path' => '/reserve',
            'language' => '',
            'created_at' => '2030-05-01 10:00:00',
        ]);

        $state = ReservationPublic::formState($app, $area, 2, $day, $now);
        $chipsEnd = $now->modify('+' . (ReservationPublic::DAY_CHOICES - 1) . ' days')->format('Y-m-d');

        $this->assertSame($day, $state['day']);
        $this->assertSame(ReservationPublic::days($app, $area, $day, $chipsEnd, 2, $now), $state['days']);
        $this->assertSame(ReservationPublic::times($app, $area, $day, 2, $now), $state['times']);
        $this->assertNull($state['next_day']);

        $byTime = array_column($state['times'], 'state', 'time');
        $this->assertSame('soon', $byTime['12:00']);
        $this->assertSame('soon', $byTime['12:30']);
        $this->assertSame('full', $byTime['18:00']);
        $this->assertSame('full', $byTime['18:30']);
        $this->assertSame('free', $byTime['19:30']);
        $this->assertSame('free', $byTime['20:30']);
    }
}
