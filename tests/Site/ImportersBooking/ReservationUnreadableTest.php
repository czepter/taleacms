<?php

declare(strict_types=1);

namespace Talea\Tests\Site\ImportersBooking;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/** Table reservations while a table cannot be read: no free time, nothing reserved, no form kept in the page cache. */
#[Group('site')]
final class ReservationUnreadableTest extends SiteTestCase
{
    use ReservationFixture;

    public function testUnreadableExceptionsOfferAndReserveNothing(): void
    {
        $this->reservationFixture();
        $site = $this->site();
        $times = '/_reservation/times?area=' . self::$areaId . '&party=2&day=' . $this->day();
        $signed = $this->signed();
        $site->exec('ALTER TABLE tl_hours_exceptions RENAME COLUMN proposed TO proposed_x');
        try {
            $answer = $site->client()->get($times);
            $this->assertSame(503, $answer->status);
            $this->assertSame(['error' => 'unavailable'], $answer->json());
            $answer = $site->client('visitor')->post('/_reservation', $signed + ['day' => $this->day(), 'time' => '19:00', 'party_size' => '2', 'name' => 'Guest One', 'email' => 'guest1@example.cz', 'phone' => '', 'note' => ''], ['Accept: application/json']);
            $this->assertGreaterThanOrEqual(500, $answer->status);
            $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_reservations'), 'nothing is reserved');
            $page = $site->client()->get('/reserve');
            $this->assertSame(200, $page->status);
            $this->assertStringNotContainsString('name="party_size"', $page->body, 'no reservation form');
        } finally {
            $site->exec('ALTER TABLE tl_hours_exceptions RENAME COLUMN proposed_x TO proposed');
        }
        $this->assertSame(200, $site->client()->get($times)->status);
    }
}
