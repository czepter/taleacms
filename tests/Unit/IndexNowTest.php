<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\IndexNow;
use Talea\Core\Scheduler;
use Talea\Tests\Support\FakeSettings;

/** Instant indexing (Core\IndexNow, docs/specs/indexnow.md): what a run decides is pure, so it is tested without a database. */
final class IndexNowTest extends TestCase
{
    private const string HOST = 'example.com';
    private const int NOW = 1_800_000_000;

    private function a(string $path): string
    {
        return 'https://example.com/' . $path;
    }

    /** @return array{baseline: bool, send: list<string>, record: array<string, string>, forget: list<string>, moved: list<string>} */
    private function plan(array $listed, array $known, int $now = self::NOW): array
    {
        return IndexNow::plan($listed, $known, self::HOST, $now);
    }

    public function testAnEmptyTableIsTheBaselineAndSendsNothing(): void
    {
        $plan = $this->plan([$this->a('') => '', $this->a('about') => '2026-12-01 10:00:00'], []);
        $this->assertTrue($plan['baseline']);
        $this->assertSame([], $plan['send']);
        $this->assertSame([$this->a('') => '', $this->a('about') => '2026-12-01 10:00:00'], $plan['record'], 'everything listed is recorded as known');
    }

    public function testNewChangedAndGoneAddressesAreSent(): void
    {
        $old = self::NOW - 3600;
        $plan = $this->plan(
            [$this->a('') => '', $this->a('new') => '2026-12-01 10:00:00', $this->a('same') => 'x', $this->a('moved') => '2026-12-02 10:00:00'],
            [$this->a('') => ['', $old], $this->a('same') => ['x', $old], $this->a('moved') => ['2026-12-01 10:00:00', $old], $this->a('gone') => ['', $old]],
        );
        $this->assertFalse($plan['baseline']);
        $this->assertSame([$this->a('new'), $this->a('moved'), $this->a('gone')], $plan['send'], 'new, changed, and gone, in this order; the unchanged address is not sent');
        $this->assertSame([$this->a('new') => '2026-12-01 10:00:00', $this->a('moved') => '2026-12-02 10:00:00'], $plan['record']);
        $this->assertSame([$this->a('gone')], $plan['forget']);
    }

    public function testAnAddressOfAnotherHostIsDroppedAndNeverSent(): void
    {
        $plan = $this->plan([$this->a('') => ''], [$this->a('') => ['', self::NOW - 3600], 'https://old.example.org/about' => ['', self::NOW - 3600]]);
        $this->assertSame([], $plan['send']);
        $this->assertSame(['https://old.example.org/about'], $plan['moved']);
    }

    public function testAfterADomainMoveEverythingIsNewUnderTheNewHost(): void
    {
        $plan = IndexNow::plan([$this->a('') => '', $this->a('about') => ''], ['https://old.example.org/' => ['', 1], 'https://old.example.org/about' => ['', 1]], self::HOST, self::NOW);
        $this->assertSame([$this->a(''), $this->a('about')], $plan['send']);
        $this->assertSame(['https://old.example.org/', 'https://old.example.org/about'], $plan['moved']);
    }

    public function testAnAddressSentLessThanTenMinutesAgoWaitsForTheCooldown(): void
    {
        $recent = self::NOW - IndexNow::COOLDOWN + 1;
        $plan = $this->plan(
            [$this->a('hot') => '2026-12-02', $this->a('cool') => '2026-12-02', $this->a('unsent') => '2026-12-02'],
            [$this->a('hot') => ['2026-12-01', $recent], $this->a('cool') => ['2026-12-01', self::NOW - IndexNow::COOLDOWN], $this->a('unsent') => ['2026-12-01', null], $this->a('went') => ['', $recent], $this->a('went-long-ago') => ['', 1]],
        );
        $this->assertSame([$this->a('cool'), $this->a('unsent'), $this->a('went-long-ago')], $plan['send'], 'a recent report waits, also for a removal; a row never sent has no cooldown');
        $this->assertSame([$this->a('went-long-ago')], $plan['forget']);
    }

    public function testAtMostABatchGoesInOneRequest(): void
    {
        $listed = [];
        for ($i = 0; $i < IndexNow::BATCH + 5; $i++) {
            $listed[$this->a('p' . $i)] = '';
        }
        $plan = $this->plan($listed, [$this->a('other') => ['', 1]]);
        $this->assertCount(IndexNow::BATCH, $plan['send']);
        $this->assertCount(IndexNow::BATCH, $plan['record'], 'only what was sent is recorded; the rest goes with the next run');
        $this->assertSame([], $plan['forget'], 'the removal comes after the new addresses and is cut off: it stays in the table for the next run');
    }

    public function testTheHostIsReadAsItIsSent(): void
    {
        $this->assertSame('xn--mnchen-3ya.example', IndexNow::hostOf('https://münchen.example/x'), 'an internationalized name in punycode');
        $this->assertSame('example.com', IndexNow::hostOf('https://Example.COM:8443/a'));
        $this->assertSame('', IndexNow::hostOf('not an address'));
    }

    public function testRetryAfterIsSecondsOrADateWithinTenMinutesAndADay(): void
    {
        $now = self::NOW;
        $this->assertSame(1800, IndexNow::retryAfter('1800', $now));
        $this->assertSame(600, IndexNow::retryAfter('5', $now), 'at least ten minutes');
        $this->assertSame(86400, IndexNow::retryAfter('999999', $now), 'at most a day');
        $this->assertSame(7200, IndexNow::retryAfter(gmdate('D, d M Y H:i:s \G\M\T', $now + 7200), $now), 'an HTTP date');
        $this->assertSame(600, IndexNow::retryAfter('', $now));
        $this->assertSame(600, IndexNow::retryAfter('soon', $now));
        $this->assertSame(600, IndexNow::retryAfter(gmdate('D, d M Y H:i:s \G\M\T', $now - 100), $now), 'a date in the past');
    }

    public function testTheWaitsGrowAndEndAtADay(): void
    {
        $this->assertSame([900, 3600, 21600, 86400], IndexNow::WAITS);
        $this->assertSame(3, IndexNow::FAILURES_TO_ALERT);
    }

    public function testLocalHostsAreNeverReported(): void
    {
        foreach (['', 'localhost', '127.0.0.1', '192.168.1.5', '::1', 'intranet', 'shop.test', 'nas.local', 'site.localhost'] as $host) {
            $this->assertTrue(IndexNow::localHost($host), $host . ' is not reachable from outside');
        }
        foreach (['example.com', 'www.example.co.uk', 'xn--mnchen-3ya.example'] as $host) {
            $this->assertFalse(IndexNow::localHost($host), $host);
        }
    }

    public function testTheStateIsReadWithDefaults(): void
    {
        $this->assertSame(['at' => 0, 'count' => 0, 'status' => 0, 'error' => '', 'failures' => 0, 'wait' => 0], IndexNow::state(FakeSettings::site(['indexnow_state' => ''])));
        $this->assertSame(['at' => 5, 'count' => 2, 'status' => 202, 'error' => '', 'failures' => 0, 'wait' => 0], IndexNow::state(FakeSettings::site(['indexnow_state' => '{"at":5,"count":2,"status":202}'])));
        $this->assertSame(0, IndexNow::state(FakeSettings::site(['indexnow_state' => 'broken']))['at']);
    }

    public function testTheJobIsScheduledAfterTheNotifications(): void
    {
        $jobs = array_keys(Scheduler::JOBS);
        $this->assertSame([300, 'any'], array_slice(Scheduler::JOBS['indexnow'], 0, 2));
        $this->assertSame($jobs[array_search('notifications', $jobs, true) + 1], 'indexnow', 'scheduled content is live before the job looks');
    }
}
