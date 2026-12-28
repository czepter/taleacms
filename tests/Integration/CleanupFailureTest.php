<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Booking;
use Talea\Core\Notifications;
use Talea\Core\Request;
use Talea\Core\Reservations;
use Talea\Core\Scheduler;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * The personal data clean-up and the reminders: a database error is a failure that stays reported until the work succeeds, every step
 * runs when one before it fails, and a run that was cut off is not started again by the next visit.
 */
#[CoversClass(Notifications::class)]
#[CoversClass(Scheduler::class)]
#[CoversClass(Booking::class)]
#[CoversClass(Reservations::class)]
final class CleanupFailureTest extends DatabaseTestCase
{
    private App $app;

    private Settings $settings;

    /** @var list<string> columns of the bookings dropped by a test */
    private array $droppedColumns = [];

    /** @var list<string> tables renamed away by broken() */
    private array $broken = [];

    protected function setUp(): void
    {
        parent::setUp();
        // a failed statement poisons the transaction a test runs in on PostgreSQL, and the clean-up must go on after one: these tests commit what they
        // set up (the database is the class's own) and put everything back by hand
        $this->db()->pdo()->commit();
        $this->app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($this->app, $this->db());
        $this->settings = $this->app->settings();
        $this->settings->set('enquiries_months', '6');
        $this->settings->set('extensions', 'bookings');
        $this->settings->set('data_cleanup', '0');
        $this->settings->set('data_cleanup_started', '0');
        $this->settings->set('tasks_last_run', '0');
        $this->db()->run('DELETE FROM {subscribers}');
        $this->db()->run('DELETE FROM {bookings}');
        $this->db()->run("DELETE FROM {events} WHERE type IN ('task.failed', 'task.recovered')");
        $this->db()->run("DELETE FROM {jobs} WHERE name = 'cleanup'");
    }

    protected function tearDown(): void
    {
        foreach ($this->broken as $table) {
            $this->db()->run('ALTER TABLE {' . $table . '_gone} RENAME TO {' . $table . '}');
        }
        $this->broken = [];
        $this->db()->run('DELETE FROM {subscribers}');
        $this->db()->run('DELETE FROM {bookings}');
        foreach ($this->droppedColumns as $column) {
            $this->db()->run('ALTER TABLE {bookings} ADD COLUMN ' . $column . ' TIMESTAMP NULL');
        }
        $this->droppedColumns = [];
        parent::tearDown();
    }

    /** The table is gone for the code under test, as after a failing disk or a half-done update (a rename is the same in MySQL, PostgreSQL and SQLite). */
    private function broken(string $table): void
    {
        $this->db()->run('ALTER TABLE {' . $table . '} RENAME TO {' . $table . '_gone}');
        $this->broken[] = $table;
    }

    private function repaired(string $table): void
    {
        $this->db()->run('ALTER TABLE {' . $table . '_gone} RENAME TO {' . $table . '}');
        $this->broken = array_values(array_diff($this->broken, [$table]));
    }

    private function oldSubscriber(): void
    {
        $this->db()->insert('subscribers', ['email' => 'old@example.com', 'token' => bin2hex(random_bytes(16)), 'status' => 0, 'created_at' => date('Y-m-d H:i:s', time() - 40 * 86400)]);
    }

    private function oldBooking(): void
    {
        $this->db()->insert('bookings', ['service_id' => 1, 'staff_id' => 1, 'starts_at' => '2020-01-01 10:00:00', 'ends_at' => '2020-01-01 11:00:00', 'name' => 'Jana Novak', 'email' => 'jana@example.com',
            'status' => 'done', 'token_hash' => hash('sha256', random_bytes(8)), 'created_at' => '2019-12-01 10:00:00']);
    }

    private function cleanup(string $source = 'cron'): string
    {
        return Scheduler::jobs()['cleanup'][3]($this->app, $source);
    }

    /** @return array<string, mixed> */
    private function job(): array
    {
        return $this->db()->one("SELECT * FROM {jobs} WHERE name = 'cleanup'") ?? [];
    }

    /** One pass of the background jobs on a visit or cron – only the clean-up row is looked at. */
    private function pass(string $source = 'visit'): void
    {
        Scheduler::run($this->app, $source, 30.0);
    }

    /** Pretends the last pass of the clean-up job was this long ago. */
    private function age(int $seconds): void
    {
        $this->db()->run("UPDATE {jobs} SET last_run = ? WHERE name = 'cleanup'", [date('Y-m-d H:i:s', time() - $seconds)]);
        $this->settings->set('data_cleanup_started', (string) (time() - $seconds));
    }

    public function testAFailedStepDoesNotKeepTheOthersFromRunning(): void
    {
        $this->oldSubscriber();
        $this->oldBooking();
        $this->broken('enquiries');

        try {
            $this->cleanup();
            $this->fail('the job reports the failed step');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('enquiries', $e->getMessage(), 'names the step');
            $this->assertStringNotContainsString('example.com', $e->getMessage(), 'no personal data');
        }

        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {bookings}'), 'the bookings after the failed step were still cleaned up');
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {subscribers}'), 'so were the unconfirmed sign-ups');
    }

    public function testAFailedRunIsNotDoneForADay(): void
    {
        $this->broken('enquiries');
        try {
            $this->cleanup();
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, $this->settings->int('data_cleanup'), 'no completed run is recorded');
    }

    public function testAFailureStaysReportedUntilTheWorkSucceeds(): void
    {
        $this->broken('enquiries');
        $this->pass();
        $this->assertSame(1, (int) $this->job()['failures']);

        $this->pass(); // the next visit, a minute later: nothing is due, the failure must not be written over
        $this->assertSame(1, (int) $this->job()['failures'], 'a visit in between does not report the clean-up as working');
        $this->assertNotSame('', $this->job()['last_error']);

        $this->age(3600); // about an hour later
        $this->pass();
        $this->assertSame(2, (int) $this->job()['failures'], 'it is tried again after an hour, not after a day');

        $this->repaired('enquiries');
        $this->age(3600);
        $this->pass();
        $this->assertSame(0, (int) $this->job()['failures']);
        $this->assertSame('', $this->job()['last_error']);
        $this->assertGreaterThan(time() - 60, $this->settings->int('data_cleanup'));
    }

    public function testAFailingRetentionPruneIsNotMaskedAtFifteenMinutesAndAlertsAfterThreeFailures(): void
    {
        $this->oldSubscriber();
        $this->broken('stats_searches');

        // Failure 1: search statistics prune fails, personal-data steps still run, data_cleanup stays unstamped.
        $this->pass('cron');
        $this->assertSame(1, (int) $this->job()['failures']);
        $this->assertStringContainsString('search statistics', (string) $this->job()['last_error']);
        $this->assertSame(0, $this->settings->int('data_cleanup'), 'data_cleanup is not stamped when a retention prune fails');
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {subscribers}'), 'personal-data steps still run after an earlier prune fails');

        // 15 minutes later (900s cleanup interval elapsed, but still inside CLEANUP_RETRY_AFTER): must stay WAITING, not mask failure as ok.
        $this->age(900);
        $this->pass('cron');
        $this->assertSame(1, (int) $this->job()['failures'], 'a 15-minute cleanup tick during retry backoff must not clear failures');
        $this->assertStringContainsString('search statistics', (string) $this->job()['last_error']);

        // Failure 2 after retry backoff.
        $this->age(3600);
        $this->pass('cron');
        $this->assertSame(2, (int) $this->job()['failures']);
        $this->assertSame(0, (int) $this->db()->value("SELECT COUNT(*) FROM {events} WHERE type = 'task.failed'"));

        // Failure 3 reaches FAILURES_TO_ALERT and records task.failed for cleanup.
        $this->age(3600);
        $this->pass('cron');
        $this->assertSame(Scheduler::FAILURES_TO_ALERT, (int) $this->job()['failures']);
        $failedEvents = $this->db()->all("SELECT data FROM {events} WHERE type = 'task.failed'");
        $this->assertCount(1, $failedEvents, 'third consecutive retention prune failure records task.failed');
        $this->assertSame(['job' => 'cleanup'], json_decode((string) $failedEvents[0]['data'], true));

        // Once repaired, the next retry clears failures, stamps data_cleanup, and records task.recovered.
        $this->repaired('stats_searches');
        $this->age(3600);
        $this->pass('cron');
        $this->assertSame(0, (int) $this->job()['failures']);
        $this->assertSame('', $this->job()['last_error']);
        $this->assertGreaterThan(time() - 60, $this->settings->int('data_cleanup'));
        $recoveredEvents = $this->db()->all("SELECT data FROM {events} WHERE type = 'task.recovered'");
        $this->assertCount(1, $recoveredEvents);
        $this->assertSame(['job' => 'cleanup'], json_decode((string) $recoveredEvents[0]['data'], true));
    }

    public function testARunTheServerCutOffIsNotStartedByEveryVisit(): void
    {
        $this->settings->set('data_cleanup', (string) (time() - 3 * 86400));
        $this->settings->set('data_cleanup_started', (string) (time() - 120)); // started two minutes ago, never reported back
        $this->oldBooking();

        $this->assertSame(Scheduler::WAITING, $this->cleanup('visit'));
        $this->assertSame(Scheduler::WAITING, $this->cleanup('cron'));

        $this->assertSame(1, (int) $this->db()->value('SELECT COUNT(*) FROM {bookings}'), 'neither a visit nor cron started the work again');
        $this->assertSame((string) (time() - 120), $this->settings->get('data_cleanup_started'), 'the marker of the run stays');

        $this->age(3600); // the hour is over
        $this->assertSame('ok', $this->cleanup('visit'));
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {bookings}'), 'then it runs again');
    }

    public function testADatabaseErrorInTheBookingsCleanUpIsNotZero(): void
    {
        $this->broken('bookings');
        $this->expectException(\PDOException::class);
        Booking::purge($this->app);
    }

    public function testADatabaseErrorInTheReservationsCleanUpIsNotZero(): void
    {
        $this->broken('reservations');
        $this->expectException(\PDOException::class);
        Reservations::purge($this->app);
    }

    public function testADatabaseErrorWhileClosingReservationRequestsIsNotZero(): void
    {
        $this->broken('reservations');
        $this->expectException(\PDOException::class);
        Reservations::closeExpired($this->db());
    }

    /** @return iterable<string, array{string}> */
    public static function reminderColumns(): iterable
    {
        yield 'the holds that ran out' => ['hold_reminded_at'];
        yield 'the reminders before the appointment' => ['reminded_at'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reminderColumns')]
    public function testADatabaseErrorInTheBookingRemindersIsAFailure(string $column): void
    {
        $this->db()->run('ALTER TABLE {bookings} DROP COLUMN ' . $column);
        $this->droppedColumns[] = $column;
        $this->expectException(\PDOException::class);
        Booking::remind($this->app);
    }
}
