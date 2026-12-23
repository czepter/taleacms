<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use Talea\Tests\Site\ImportersBooking\ReservationFixture;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Table reservations behind Cloudflare (TALEA-103); its fixture cannot share a class with the booking one. */
#[Group('site')]
final class PublicReservationLimitBehindCloudflareTest extends SiteTestCase
{
    use BehindCloudflare;
    use ReservationFixture;

    public function testReservation(): void
    {
        $this->reservationFixture();
        $this->cloudflare();
        $send = fn (string $visitor): Response => $this->site()->client()->post('/_reservation', $this->signed() + ['day' => $this->day(), 'time' => '19:00', 'party_size' => '2',
            'name' => 'Guest One', 'email' => 'guest1@example.cz', 'phone' => '', 'note' => ''], ['Accept: application/json', ...$this->through($visitor)]);

        $this->usedUp('reservation', self::VISITOR_A, 10);
        $this->assertSame(429, $send(self::VISITOR_A)->status, 'A has used up the limit');
        $this->assertSame(201, $send(self::VISITOR_B)->status, 'B reserves');
        $this->assertCountedUnder(self::VISITOR_B, 'reservation', 'B is counted under B');
    }
}
