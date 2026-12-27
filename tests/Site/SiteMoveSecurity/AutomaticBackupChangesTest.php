<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The automatic backup is daily when something changed since the last one, otherwise weekly (Core\Backup::createAutomatic). What
 * visitors send leaves no row in the change log (a booking, a cancellation by the customer, a reservation, a sign-up), so the
 * check also looks at their tables: after an outage at most one day of such data may be missing.
 */
#[Group('site')]
final class AutomaticBackupChangesTest extends SiteTestCase
{
    private function autoBackups(): int
    {
        return count(array_filter(glob($this->site()->path('storage/backups/*')) ?: [], static fn (string $f): bool => str_contains($f, '-auto-')));
    }

    /** A site with a last backup that is two days old and nothing newer than it: the state in which the job has no reason to back up. */
    private function quiet(bool $clear = true): void
    {
        $site = $this->site();
        $site->setting('auto_backups', '1');
        $site->setting('remote_backup', 'off');
        foreach ($clear ? ['tl_bookings', 'tl_reservations', 'tl_subscribers', 'tl_members', 'tl_form_links'] : [] as $table) {
            $site->exec('DELETE FROM ' . $table);
        }
        if (glob($site->path('storage/backups/talea-*')) === []) {
            $this->adminPost('/admin.php?module=settings&action=backup', [], '/admin.php?module=settings&tab=backups');
        }
        foreach (['tl_change_log' => 'created_at', 'tl_enquiries' => 'created_at'] as $table => $column) {
            $site->exec("UPDATE $table SET $column = NOW() - INTERVAL 3 DAY WHERE $column > NOW() - INTERVAL 3 DAY");
        }
        foreach (glob($site->path('storage/backups/talea-*')) ?: [] as $file) {
            touch($file, time() - 2 * 86400);
        }
        $before = $this->autoBackups();
        $site->runTasks();
        $this->assertSame($before, $this->autoBackups(), 'without any change there is no daily backup');
    }

    /** @param callable(): void $change what a visitor did */
    private function assertBackupAfter(string $what, callable $change): void
    {
        $this->quiet();
        $before = $this->autoBackups();
        $change();
        $this->site()->runTasks();
        $this->assertSame($before + 1, $this->autoBackups(), $what . ' makes the next daily backup');
    }

    private function booking(string $created, ?string $cancelled = null): void
    {
        $this->site()->exec("INSERT INTO tl_bookings (service_id, staff_id, starts_at, ends_at, status, token_hash, created_at, cancelled_at, cancelled_by) VALUES (1, 1, NOW() + INTERVAL 2 DAY, NOW() + INTERVAL 2 DAY + INTERVAL 1 HOUR, ?, ?, $created, ?, ?)",
            [$cancelled === null ? 'confirmed' : 'cancelled', hash('sha256', uniqid('b', true)), $cancelled, $cancelled === null ? '' : 'customer']);
    }

    private function area(): int
    {
        $site = $this->site();
        if ((int) $site->value('SELECT COUNT(*) FROM tl_reservation_areas') === 0) {
            $site->exec("INSERT INTO tl_reservation_areas (name) VALUES ('Terrace')");
        }

        return (int) $site->value('SELECT MIN(id) FROM tl_reservation_areas');
    }

    public function testANewEnquiryApplicationOrCourseRegistrationMakesTheNextDailyBackup(): void
    {
        // an application and a course registration are enquiries (source collection:…, seat_state), so one table covers all three
        $this->assertBackupAfter('an enquiry', fn () => $this->site()->exec("INSERT INTO tl_enquiries (created_at, form, email, data, status) VALUES (NOW(), 'Contact', 'a@example.com', '[]', 0)"));
        $this->assertBackupAfter('an application', fn () => $this->site()->exec("INSERT INTO tl_enquiries (created_at, form, source, email, data, status, category) VALUES (NOW(), 'Application', 'collection:1', 'b@example.com', '[]', 0, 'job')"));
        $this->assertBackupAfter('a course registration', fn () => $this->site()->exec("INSERT INTO tl_enquiries (created_at, form, source, email, data, status, seat_state, seats) VALUES (NOW(), 'Course', 'collection:2', 'c@example.com', '[]', 0, 'confirmed', 1)"));
    }

    public function testABookingMakesTheNextDailyBackup(): void
    {
        $this->assertBackupAfter('a new booking', fn () => $this->booking('NOW()'));
    }

    public function testACancelledBookingMakesTheNextDailyBackup(): void
    {
        $this->quiet();
        $this->booking('NOW() - INTERVAL 3 DAY');
        $this->quiet(false); // the booking is old: nothing is due
        $before = $this->autoBackups();
        $this->site()->exec("UPDATE tl_bookings SET status = 'cancelled', cancelled_at = NOW(), cancelled_by = 'customer'");
        $this->site()->runTasks();
        $this->assertSame($before + 1, $this->autoBackups(), 'a cancellation by the customer makes the next daily backup');
    }

    private function reservation(string $created): void
    {
        $this->site()->exec("INSERT INTO tl_reservations (area_id, starts_at, ends_at, party_size, token_hash, created_at) VALUES (?, NOW() + INTERVAL 2 DAY, NOW() + INTERVAL 2 DAY + INTERVAL 90 MINUTE, 2, ?, $created)",
            [$this->area(), hash('sha256', uniqid('r', true))]);
    }

    public function testAReservationMakesTheNextDailyBackup(): void
    {
        $this->assertBackupAfter('a new reservation', fn () => $this->reservation('NOW()'));
    }

    public function testACancelledReservationMakesTheNextDailyBackup(): void
    {
        $this->quiet();
        $this->reservation('NOW() - INTERVAL 3 DAY');
        $this->quiet(false);
        $before = $this->autoBackups();
        $this->site()->exec("UPDATE tl_reservations SET status = 'cancelled', cancelled_at = NOW(), cancelled_by = 'customer'");
        $this->site()->runTasks();
        $this->assertSame($before + 1, $this->autoBackups(), 'a cancellation by the guest makes the next daily backup');
    }

    public function testANewsletterSignUpAndItsConfirmationMakeTheNextDailyBackup(): void
    {
        $this->assertBackupAfter('a sign-up', fn () => $this->site()->exec("INSERT INTO tl_subscribers (email, status, token, created_at) VALUES ('new@example.com', 0, ?, NOW())", [bin2hex(random_bytes(16))]));

        $this->quiet();
        $this->site()->exec("INSERT INTO tl_subscribers (email, status, token, created_at) VALUES ('old@example.com', 0, ?, NOW() - INTERVAL 3 DAY)", [bin2hex(random_bytes(16))]);
        $this->quiet(false);
        $before = $this->autoBackups();
        $this->site()->exec('UPDATE tl_subscribers SET status = 1, confirmed_at = NOW()');
        $this->site()->runTasks();
        $this->assertSame($before + 1, $this->autoBackups(), 'confirming a sign-up makes the next daily backup');
    }
}
