<?php

declare(strict_types=1);

namespace Talea\Tests\Site\ImportersBooking;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/** Table reservations switched off again: the element and the new-reservation addresses are gone, the data stays, a guest's link keeps working. */
#[Group('site')]
final class ReservationSwitchOffTest extends SiteTestCase
{
    use ReservationFixture;

    public function testSwitchedOffAgain(): void
    {
        $this->reservationFixture();
        $site = $this->site();
        $this->assertStringContainsString('class="tl-reservation"', $site->client()->get('/reserve')->body, 'the element is on the page while the feature is on');
        $signed = $this->signed();
        $site->exec("UPDATE tl_settings SET value = ? WHERE name = 'extensions'", [self::$extensionsBefore]);
        $site->clearPageCache();
        $body = $site->client()->get('/reserve')->body;
        $this->assertStringNotContainsString('class="tl-reservation"', $body, 'off: the element is not on the page');
        $this->assertStringNotContainsString('image/reservation.js', $body);

        $token = 'cafe0000cafe0000cafe0000cafe0005';
        $site->exec("INSERT INTO tl_reservations (public_id, area_id, starts_at, ends_at, party_size, name, email, status, token_hash, created_at) VALUES (?, (SELECT id FROM tl_reservation_areas LIMIT 1), NOW() + INTERVAL 10 DAY, NOW() + INTERVAL 10 DAY + INTERVAL 90 MINUTE, 2, 'Off Guest', 'off-rs@example.cz', 'confirmed', ?, NOW())",
            ['00000000-0000-4000-8000-0000000000bb', hash('sha256', $token)]);
        $this->assertPage("/_reservation/ics/$token", 200, 'BEGIN:VEVENT', $site->client(), 'off: the guest\'s calendar link still works');
        $this->assertPage("/_reservation/cancel/$token", 200, 'Cancel reservation', $site->client(), 'off: the guest\'s cancel page still works');
        $this->assertPage('/_reservation/days?area=' . self::$areaId . '&party=2', 404, as: $site->client(), message: 'off: no availability');
        $this->assertPage('/_reservation/times?area=' . self::$areaId . '&party=2&day=' . $this->day(), 404, as: $site->client(), message: 'off: no availability');
        $answer = $site->client('visitor')->post('/_reservation', $signed + ['day' => $this->day(), 'time' => '19:00', 'party_size' => '2', 'name' => 'Late', 'email' => 'late-off@example.cz'], ['Accept: application/json']);
        $this->assertSame(404, $answer->status, 'off: new reservations are not taken');
        $this->assertSame('0', $this->q("SELECT COUNT(*) FROM tl_reservations WHERE email = 'late-off@example.cz'"));
        $this->assertSame('1', $this->q("SELECT COUNT(*) FROM tl_reservation_areas WHERE name = 'Dining room'"), 'the data stays');
    }
}
