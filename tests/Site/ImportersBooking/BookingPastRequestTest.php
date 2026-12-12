<?php

declare(strict_types=1);

namespace Talea\Tests\Site\ImportersBooking;

use Talea\Tests\Site\Support\FormNames;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/**
 * A booking request whose time has passed cannot be accepted and leaves the menu badge; one nobody answered is closed a day
 * after its time and every proposed one, without an e-mail to the customer; a booking can be started from an enquiry.
 */
#[Group('site')]
final class BookingPastRequestTest extends SiteTestCase
{
    use BookingFixture;

    private function bookingId(string $email): int
    {
        return (int) $this->q("SELECT id FROM tl_bookings WHERE email = '$email'");
    }

    private function publicBooking(string $email): string
    {
        return $this->site()->publicId('bookings', $this->bookingId($email));
    }

    /** Moves a request into the past (hours ago); the DB clock and the site's zone differ by less than the distances used here. */
    private function age(string $email, int $hours): void
    {
        $this->site()->exec("UPDATE tl_bookings SET starts_at = NOW() - INTERVAL $hours HOUR, ends_at = NOW() - INTERVAL $hours HOUR + INTERVAL 30 MINUTE, hold_until = NOW() - INTERVAL $hours HOUR WHERE email = '$email'");
    }

    private function runHourlyJob(): void
    {
        $this->site()->exec("UPDATE tl_jobs SET last_run = NOW() - INTERVAL 2 HOUR WHERE name = 'booking_reminders'");
        $this->site()->runTasks();
    }

    public function testAPassedRequestCannotBeAcceptedAndLeavesTheBadge(): void
    {
        $this->bookingFixture();
        $site = $this->site();
        $site->mcp('save_booking_service', ['id' => $site->publicId('booking_services', self::$service), 'requires_confirmation' => true]);
        $day = self::$day;
        foreach (['10:00' => 'late', '11:00' => 'old', '12:00' => 'proposed', '13:00' => 'future'] as $time => $who) {
            $this->assertStringContainsString('result=pending', $this->book(['slot' => "$day $time", 'name' => ucfirst($who), 'email' => "$who@example.cz", 'consent' => '1']));
        }
        $this->age('late@example.cz', 6);
        $this->age('old@example.cz', 72);
        $this->age('proposed@example.cz', 72);

        // the badge and Home count only what can still be accepted: the one future request
        $home = $this->assertPage('/admin.php', 200, 'Booking requests waiting for your answer');
        $this->assertStringContainsString('<span class="menu-count" aria-hidden="true">1</span>', $home->body, 'the menu badge counts the future request only');
        $this->assertMatchesRegularExpression('#<li data-kind="booking_requests">\s*<a [^>]+><strong>1</strong>#', $home->body);
        $this->assertStringContainsString('booking_requests', $this->bookingText('list_pending_review', []), 'Claude sees the same list');
        $this->assertStringNotContainsString('Future', $this->bookingText('list_pending_review', []), 'without the customer');
        $this->assertPage('/admin.php?module=bookings', 200, '1 waiting');

        $late = $this->publicBooking('late@example.cz');
        $detail = '/admin.php?module=bookings&action=detail&id=' . $late;
        $page = $this->assertPage($detail, 200, 'can no longer be accepted');
        $this->assertStringNotContainsString('action=confirm', str_replace('admin/bookings/confirm', 'action=confirm', $page->body), 'no accept form for a passed time');
        $this->adminPost('/admin.php?module=bookings&action=confirm', ['id' => $late], $detail);
        $this->assertSame('pending', $this->q("SELECT status FROM tl_bookings WHERE email = 'late@example.cz'"), 'the administration refuses to accept it');
        $this->assertStringContainsString('has passed', $this->bookingRaw('confirm_booking', ['id' => $late, 'confirm' => true]), 'and so does Claude');
        $this->assertSame('0', $this->q("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'late@example.cz' AND body LIKE '%_booking%cancel%'"), 'no confirmation went out');

        // other times can still be proposed, and the customer picks one
        $site->mcpConfirmed('propose_booking_times', ['id' => $late, 'times' => ["$day 15:00"], 'confirm' => true]);
        $this->assertSame('1', $this->q('SELECT COUNT(*) FROM tl_booking_proposals WHERE booking_id = ' . $this->bookingId('late@example.cz')));
    }

    #[Depends('testAPassedRequestCannotBeAcceptedAndLeavesTheBadge')]
    public function testUnansweredRequestsCloseSilentlyADayLater(): void
    {
        $this->bookingFixture();
        $site = $this->site();
        $day = self::$day;
        // a proposed time still ahead keeps a request open although its own time is long gone
        $site->mcpConfirmed('propose_booking_times', ['id' => $this->publicBooking('proposed@example.cz'), 'times' => ["$day 16:00"], 'confirm' => true]);
        $mails = (int) $this->q("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'old@example.cz'");
        $site->setting('booking_reminder_hours', '0'); // closing does not depend on the reminders

        $this->runHourlyJob();
        $this->assertSame('expired|1', $this->q("SELECT CONCAT(status, '|', cancelled_at IS NOT NULL) FROM tl_bookings WHERE email = 'old@example.cz'"), 'a day after its time it closes as expired');
        $this->assertSame((string) $mails, $this->q("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'old@example.cz'"), 'the customer gets no e-mail');
        $this->assertSame('pending', $this->q("SELECT status FROM tl_bookings WHERE email = 'proposed@example.cz'"), 'a proposed time still ahead keeps the request open');
        $this->assertSame('pending', $this->q("SELECT status FROM tl_bookings WHERE email = 'late@example.cz'"), 'also the one with a proposal');
        $this->assertSame('pending', $this->q("SELECT status FROM tl_bookings WHERE email = 'future@example.cz'"));
        $this->assertSame('1', $this->q("SELECT COUNT(*) FROM tl_events WHERE type = 'booking.expired'"));

        $site->exec('UPDATE tl_booking_proposals SET starts_at = NOW() - INTERVAL 72 HOUR, ends_at = NOW() - INTERVAL 71 HOUR WHERE booking_id = ' . $this->bookingId('proposed@example.cz'));
        $this->runHourlyJob();
        $this->assertSame('expired|0', $this->q("SELECT CONCAT(status, '|', (SELECT COUNT(*) FROM tl_booking_proposals WHERE booking_id = b.id)) FROM tl_bookings b WHERE email = 'proposed@example.cz'"), 'once every proposed time ended, too');

        $old = $this->publicBooking('old@example.cz');
        $this->assertPage('/admin.php?module=bookings&action=detail&id=' . $old, 200, 'expired without an answer');
        $this->assertStringContainsString('old@example.cz', $this->bookingText('list_bookings', ['from' => date('Y-m-d', strtotime('-10 days')), 'status' => 'expired']));
        $this->assertStringContainsString('only a pending one', $this->bookingRaw('confirm_booking', ['id' => $old, 'confirm' => true]));
    }

    public function testAnAppointmentStartsFromAnEnquiry(): void
    {
        $this->bookingFixture();
        $site = $this->site();
        $site->setting('extensions', self::$extensionsBefore . ',bookings,enquiries');
        $site->clearPageCache();
        $visitor = $site->client();
        $page = $visitor->get('/contact');
        $names = FormNames::of($page->body);
        sleep(1);
        $sent = $visitor->post('/form', ['source' => $page->field('source'), 'element' => $page->field('element'), 'back' => '/contact', 'as_time' => $page->field('as_time'), 'as_signature' => $page->field('as_signature')]
            + FormNames::map(['p0' => 'Ada Lovelace', 'p1' => 'ada@example.org', 'p2' => '+420 777 123 456', 'p3' => 'I would like to come next week.', 'p4' => '1'], $names));
        $this->assertStringContainsString('result=ok', $sent->redirect);
        $id = $site->publicId('enquiries', (int) $site->value("SELECT enquiry_id FROM tl_enquiries WHERE email = 'ada@example.org'"));

        $this->assertPage('/admin.php?module=enquiries&action=detail&id=' . $id, 200, 'Book an appointment');
        $form = $this->assertPage('/admin.php?module=bookings&action=new&enquiry=' . $id, 200, 'value="ada@example.org"');
        $this->assertStringContainsString('value="Ada Lovelace"', $form->body);
        $this->assertStringContainsString('value="+420 777 123 456"', $form->body);
        $this->assertPageLacks('/admin.php?module=bookings&action=new', 'ada@example.org', message: 'a new booking without an enquiry is empty');
    }
}
