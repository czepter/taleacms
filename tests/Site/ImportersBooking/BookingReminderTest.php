<?php

declare(strict_types=1);

namespace Talea\Tests\Site\ImportersBooking;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A request confirmed (or a proposed time picked) inside the reminder window gets the confirmation and no reminder, and the
 * site does not claim that one was sent. One confirmed earlier still gets its reminder.
 */
#[Group('site')]
final class BookingReminderTest extends SiteTestCase
{
    use BookingFixture;

    private const string NOT_NEEDED = 'not needed – the appointment was confirmed shortly before it';

    private static int $consultation = 0;

    /** A pending request made 10 days ago, on the fixture's day (3 days from now). Returns its row id. */
    private function request(string $time, string $email): int
    {
        $this->bookingFixture();
        $site = $this->site();
        if (self::$consultation === 0) {
            $site->mcp('save_booking_service', ['name' => 'Consultation test', 'duration_min' => 30, 'requires_confirmation' => true, 'staff' => [$site->publicId('booking_staff', self::$staff)]]);
            self::$consultation = (int) $this->q("SELECT id FROM tl_booking_services WHERE name = 'Consultation test'");
        }
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'booking'");
        $answer = $site->client('visitor')->post('/_booking', ['source' => self::$source, 'element' => 'bk1', 'back' => '/booking-test', 'as_time' => self::$formTime, 'as_signature' => self::$signature,
            'service' => $site->publicId('booking_services', self::$consultation), 'staff' => '0', 'slot' => self::$day . ' ' . $time, 'name' => 'Rhea Reminder', 'email' => $email, 'consent' => '1'])->redirect;
        $this->assertStringContainsString('result=pending', $answer);
        $site->exec("UPDATE tl_bookings SET created_at = NOW() - INTERVAL 10 DAY WHERE email = '$email'");

        return (int) $this->q("SELECT id FROM tl_bookings WHERE email = '$email'");
    }

    private function runReminders(): void
    {
        $this->site()->exec("DELETE FROM tl_jobs WHERE name = 'booking_reminders'");
        $this->site()->runTasks();
    }

    private function reminders(string $email): string
    {
        return $this->q("SELECT COUNT(*) FROM tl_mail WHERE recipient = '$email' AND subject LIKE 'Reminder%'");
    }

    private function assertReminded(bool $reminded, int $id, string $email): void
    {
        $site = $this->site();
        $day = substr($this->q("SELECT starts_at FROM tl_bookings WHERE id = $id"), 0, 10);
        $list = $this->bookingText('list_bookings', ['from' => $day, 'to' => $day, 'status' => 'all']);
        $row = array_values(array_filter(json_decode($list, true)['bookings'] ?? [], fn (array $b): bool => $b['email'] === $email))[0] ?? null;
        $this->assertNotNull($row, $list);
        $this->assertSame($reminded, $row['reminded'], 'list_bookings');
        $page = $site->admin()->get('/admin.php?module=bookings&action=detail&id=' . $site->publicId('bookings', $id))->body;
        if ($reminded) {
            $this->assertStringNotContainsString(self::NOT_NEEDED, $page);
            $this->assertStringContainsString('<dd>sent ', $page);
        } else {
            $this->assertStringContainsString(self::NOT_NEEDED, $page);
            $this->assertStringNotContainsString('<dd>sent ', $page);
        }
    }

    public function testConfirmedInsideTheWindowGetsNoReminder(): void
    {
        $id = $this->request('10:00', 'inside-bk@example.cz');
        $this->site()->setting('booking_reminder_hours', '100');
        $this->bookingRaw('confirm_booking', ['id' => $this->site()->publicId('bookings', $id), 'confirm' => true]);
        $this->assertSame('confirmed', $this->q("SELECT status FROM tl_bookings WHERE id = $id"));
        $this->runReminders();
        $this->assertSame('0', $this->reminders('inside-bk@example.cz'), 'the confirmation just arrived: no reminder');
        $this->assertReminded(false, $id, 'inside-bk@example.cz');
    }

    public function testAProposedTimePickedInsideTheWindowGetsNoReminder(): void
    {
        $id = $this->request('11:00', 'picked-bk@example.cz');
        $site = $this->site();
        $site->setting('booking_reminder_hours', '100');
        $site->mcpConfirmed('propose_booking_times', ['id' => $site->publicId('bookings', $id), 'times' => [self::$day . ' 13:00'], 'confirm' => true]);
        $body = (string) json_decode((string) $site->value("SELECT body FROM tl_mail WHERE recipient = 'picked-bk@example.cz' ORDER BY mail_id DESC LIMIT 1"), true)['text'];
        $this->assertSame(1, preg_match('#_booking/choose/([a-f0-9]{32})#', $body, $m));
        $site->client('visitor')->post("/_booking/choose/$m[1]", ['proposal' => $this->q("SELECT id FROM tl_booking_proposals WHERE booking_id = $id")]);
        $this->assertSame('confirmed', $this->q("SELECT status FROM tl_bookings WHERE id = $id"));
        $this->runReminders();
        $this->assertSame('0', $this->reminders('picked-bk@example.cz'), 'the confirmation just arrived: no reminder');
        $this->assertReminded(false, $id, 'picked-bk@example.cz');
    }

    public function testConfirmedBeforeTheWindowGetsOneReminder(): void
    {
        $id = $this->request('15:00', 'early-bk@example.cz');
        $site = $this->site();
        $site->setting('booking_reminder_hours', '24');
        $this->bookingRaw('confirm_booking', ['id' => $site->publicId('bookings', $id), 'confirm' => true]);
        $this->runReminders();
        $this->assertSame('0', $this->reminders('early-bk@example.cz'), 'not yet');
        // time passes: the appointment comes into the window
        $site->exec("UPDATE tl_bookings SET starts_at = NOW() + INTERVAL 12 HOUR, ends_at = NOW() + INTERVAL 13 HOUR WHERE id = $id");
        $this->runReminders();
        $this->runReminders();
        $this->assertSame('1', $this->reminders('early-bk@example.cz'), 'exactly one reminder');
        $this->assertReminded(true, $id, 'early-bk@example.cz');
    }
}
