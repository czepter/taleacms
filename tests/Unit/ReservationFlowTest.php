<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Core\ReservationFlow;

#[CoversClass(ReservationFlow::class)]
final class ReservationFlowTest extends TestCase
{
    public function testTheCancelDeadlineIsCancelHoursBeforeTheStart(): void
    {
        $start = new \DateTimeImmutable('2030-01-10 19:00:00');
        $this->assertSame('2030-01-10 16:00:00', ReservationFlow::cancelDeadline($start, 3)->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-10 18:00:00', ReservationFlow::cancelDeadline($start, 1)->format('Y-m-d H:i:s'), 'the default of one hour');
        $this->assertSame('2030-01-10 19:00:00', ReservationFlow::cancelDeadline($start, 0)->format('Y-m-d H:i:s'));
        $this->assertSame('2030-01-10 19:00:00', ReservationFlow::cancelDeadline($start, -2)->format('Y-m-d H:i:s'), 'never after the start');
    }

    public function testTheMomentOfTheDeadlineItselfStillCounts(): void
    {
        $deadline = ReservationFlow::cancelDeadline(new \DateTimeImmutable('2030-01-10 19:00:00'), 1);
        $this->assertTrue(new \DateTimeImmutable('2030-01-10 18:00:00') <= $deadline);
        $this->assertFalse(new \DateTimeImmutable('2030-01-10 18:00:01') <= $deadline);
    }

    public function testOperatorSourcesAreTheThreeWaysATableIsEnteredByHand(): void
    {
        $this->assertSame(['manual', 'phone', 'walk_in'], ReservationFlow::OPERATOR_SOURCES);
    }
}
