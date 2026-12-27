<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\Hours;
use Talea\Tests\Support\DatabaseTestCase;

/** The exceptions a calculation of nights asks for: the one that ended yesterday still decides a night that opened then. */
final class HoursPastMidnightTest extends DatabaseTestCase
{
    private function add(string $from, string $to, bool $closed, string $hours = '', bool $proposed = false): void
    {
        $this->db()->insert('hours_exceptions', ['date_from' => $from, 'date_to' => $to, 'closed' => $closed, 'hours' => $hours, 'note' => '', 'notice_days' => 0, 'proposed' => $proposed, 'created_at' => date('Y-m-d H:i:s')]);
    }

    public function testExceptionsOfYesterdayAreLoadedOnlyForNights(): void
    {
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $today = date('Y-m-d');
        $this->add($yesterday, $yesterday, true);
        $this->add($yesterday, $today, false, '20:00-03:00', true); // a proposal is never read
        $this->add(date('Y-m-d', strtotime('-2 days')), date('Y-m-d', strtotime('-2 days')), true);
        $this->assertSame([], Hours::exceptions($this->db()), 'a list for people: nothing that has ended');
        $this->assertSame([$yesterday], array_column(Hours::exceptions($this->db(), false, true), 'to'), 'for the nights: yesterday, not the day before');
        $this->assertSame(2, count(Hours::exceptions($this->db(), true)), 'past ones too, without the proposal');
        $this->assertCount(1, Hours::exceptionsForPage($this->db(), true) ?? []);
        $this->assertSame([], Hours::exceptionsForPage($this->db()) ?? ['unreadable']);
    }

    public function testTheNightOfAClosedYesterdayEnds(): void
    {
        $zone = new \DateTimeZone(date_default_timezone_get());
        $now = new \DateTimeImmutable('today 01:00', $zone);
        $yesterday = $now->modify('-1 day');
        $this->add($yesterday->format('Y-m-d'), $yesterday->format('Y-m-d'), true);
        $week = array_fill_keys(Hours::DAYS, []);
        $week[$yesterday->format('l')] = [['18:00', '02:00']];
        $this->assertFalse(Hours::status($week, Hours::exceptions($this->db(), false, true), $now)['open'], 'yesterday was closed, so was its night');
        $this->assertTrue(Hours::status($week, [], $now)['open'], 'without the exception the night runs');
        $this->assertTrue(Hours::status($week, Hours::exceptions($this->db()), $now)['open'], 'an exception that is not loaded cannot close it: the calculation must ask for it');
    }
}
