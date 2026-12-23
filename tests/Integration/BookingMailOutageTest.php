<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\App;
use Talea\Core\Booking;
use Talea\Core\Mail;
use Talea\Core\Request;
use Talea\Core\ReservationAreas;
use Talea\Core\ReservationFlow;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Bookings and table reservations around a mail outage: what is still true is caught up once, what was overtaken (cancelled, answered, over)
 * never leaves, and no confirmation names a way to cancel that has closed. "The outage" is a port nobody listens on, "later" is the
 * moment handed to Mail::processQueue; the messages that leave are read from tools/fake-smtp.php.
 */
final class BookingMailOutageTest extends DatabaseTestCase
{
    private const string CONTACT = 'If you cannot come, please contact us: +49 30 1234567, hello@example.com';

    private string $dir;

    /** @var resource */
    private $server;

    private int $port;

    private App $app;

    private Settings $settings;

    private int $service;

    private int $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::forgetSilence();
        $this->dir = sys_get_temp_dir() . '/talea-mail-' . bin2hex(random_bytes(4));
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        $this->port = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $this->server = proc_open([PHP_BINARY, TALEA_ROOT . '/tools/fake-smtp.php', (string) $this->port, $this->dir], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 100 && !($probe = @fsockopen('127.0.0.1', $this->port, $e, $m, 0.2)); $i++) {
            usleep(50_000);
        }
        if (is_resource($probe)) {
            fclose($probe);
        }
        $this->app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($this->app, $this->db());
        $this->settings = $this->app->settings();
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_encryption' => 'none', 'smtp_user' => '', 'mail_from' => 'web@example.com', 'site_email' => 'owner@example.com', 'site_name' => 'Studio', 'site_language' => 'en',
            'site_url' => 'https://studio.test', 'company_phone' => '+49 30 1234567', 'company_email' => 'hello@example.com', 'extensions' => 'bookings,reservations', 'booking_cancel_hours' => '24', 'booking_reminder_hours' => '24'] as $key => $value) {
            $this->settings->set($key, $value);
        }
        $this->outage();
        $this->service = $this->db()->insert('booking_services', ['name' => 'Haircut', 'duration_min' => 60]);
        $this->staff = $this->db()->insert('booking_staff', ['name' => 'Jane', 'email' => 'jane@example.com']);
        $this->db()->insert('booking_staff_services', ['staff_id' => $this->staff, 'service_id' => $this->service]);
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            $this->db()->insert('booking_hours', ['staff_id' => $this->staff, 'weekday' => $weekday, 'time_from' => '09:00', 'time_to' => '17:00']);
        }
        $this->db()->pdo()->commit(); // answering a request runs its own transaction
    }

    protected function tearDown(): void
    {
        Mail::close();
        Mail::forgetSilence();
        if (isset($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            array_map('unlink', glob($this->dir . '/*') ?: []);
            @rmdir($this->dir);
            // committed, so a rollback does not remove it
            foreach (['mail', 'booking_proposals', 'bookings', 'booking_hours', 'booking_staff_services', 'booking_staff', 'booking_services', 'reservations', 'reservation_areas', 'events', 'settings'] as $table) {
                $this->db()->run('DELETE FROM {' . $table . '}');
            }
        }
        parent::tearDown();
    }

    /** No mail server answers: every message waits in the queue. */
    private function outage(): void
    {
        Mail::close(); // the open connection of an earlier delivery would still take messages
        $this->settings->set('smtp_port', '1');
    }

    /** The mail server is back $after seconds from now; the queue runs until nothing is due. */
    private function serverIsBack(int $after = 600): void
    {
        $this->settings->set('smtp_port', (string) $this->port);
        $this->db()->run('UPDATE {mail} SET next_attempt_at = ? WHERE next_attempt_at IS NOT NULL', [date('Y-m-d H:i:s', time() - 60)]);
        Mail::processQueue($this->settings, 50, [], time() + $after);
    }

    /** @return list<array{to: string, subject: string, text: string}> what the mail server got, in the order of arrival */
    private function delivered(): array
    {
        return array_map(static function (string $file): array {
            $raw = (string) file_get_contents($file);
            [$head, $body] = explode("\r\n\r\n", $raw, 2);
            preg_match('/^X-Rcpt-To: (.*)\r$/m', $head, $to);
            preg_match('/^Subject: =\?UTF-8\?B\?(.*)\?=\r$/m', $head, $subject);

            return ['to' => $to[1], 'subject' => (string) base64_decode($subject[1]), 'text' => (string) base64_decode($body)];
        }, glob($this->dir . '/*.eml') ?: []);
    }

    /** @return list<string> the subjects one address got */
    private function subjects(string $to = 'guest@example.com'): array
    {
        return array_column(array_filter($this->delivered(), static fn (array $m): bool => $m['to'] === $to), 'subject');
    }

    /** @return array<string, mixed> a booking starting $in seconds from now, with the plain token of its links */
    private function booking(int $in, string $status = 'confirmed', string $note = '', string $name = 'Eva'): array
    {
        $token = bin2hex(random_bytes(16));
        $id = $this->db()->insert('bookings', ['service_id' => $this->service, 'staff_id' => $this->staff, 'starts_at' => date('Y-m-d H:i:s', time() + $in), 'ends_at' => date('Y-m-d H:i:s', time() + $in + 3600), 'name' => $name,
            'email' => 'guest@example.com', 'note' => $note, 'status' => $status, 'token_hash' => hash('sha256', $token), 'hold_until' => $status === 'pending' ? date('Y-m-d H:i:s', time() + 3600) : null,
            'created_at' => date('Y-m-d H:i:s', time() - 7 * 86_400)]);

        return (Booking::find($this->db(), $id) ?? []) + ['token' => $token];
    }

    /** @param array<string, mixed> $booking the messages a new request sends */
    private function requestMails(array $booking): void
    {
        (new \ReflectionMethod(Booking::class, 'sendPending'))->invoke(null, $this->app, $booking);
        (new \ReflectionMethod(Booking::class, 'notifyStaff'))->invoke(null, $this->app, $booking, 'pending');
    }

    /** @param array<string, mixed> $booking */
    private function notifyNew(array $booking): void
    {
        (new \ReflectionMethod(Booking::class, 'notifyStaff'))->invoke(null, $this->app, $booking, 'new');
    }

    /* ---------- overtaken by an answer ---------- */

    public function testBookedDoesNotArriveAfterCancelled(): void
    {
        $booking = $this->booking(5 * 86_400);
        Booking::sendConfirmation($this->app, $booking);
        $this->notifyNew($booking);
        $this->assertTrue(Booking::cancel($this->app, $booking, 'admin'));
        $this->serverIsBack();

        $this->assertCount(1, $this->subjects(), 'only the cancellation');
        $this->assertStringContainsString('cancelled', $this->subjects()[0]);
        $this->assertCount(1, $this->subjects('jane@example.com'));
        $this->assertStringStartsWith('Booking cancelled', $this->subjects('jane@example.com')[0]);
    }

    public function testACancellationByTheCustomerWithdrawsTheReminder(): void
    {
        $booking = $this->booking(7200);
        Booking::remind($this->app);
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {mail} WHERE recipient = 'guest@example.com'"));
        Booking::cancel($this->app, $booking, 'customer');
        $this->serverIsBack();

        $this->assertSame([], $this->subjects());
        $this->assertCount(1, $this->subjects('jane@example.com'));
    }

    public function testAnAnsweredRequestLeavesNoOldMessagesBehind(): void
    {
        $accepted = $this->booking(5 * 86_400, 'pending');
        $this->requestMails($accepted);
        $this->assertNull(Booking::confirm($this->app, $accepted, 'admin'));
        $this->serverIsBack();
        $this->assertCount(1, $this->subjects(), 'the confirmation, no "not confirmed yet"');
        $this->assertStringContainsString('/_booking/cancel/', $this->delivered()[array_key_last($this->delivered())]['text']);

        $this->outage();
        $declined = $this->booking(6 * 86_400, 'pending');
        $this->requestMails($declined);
        $this->assertTrue(Booking::decline($this->app, $declined, '', 'admin'));
        $before = count($this->delivered());
        $this->serverIsBack();
        $this->assertCount($before + 1, $this->delivered(), 'only the decline: the person has nothing to answer any more');
    }

    public function testAnAcceptedProposalReplacesTheMailsBeforeIt(): void
    {
        $day = date('Y-m-d', strtotime('+5 days'));
        $booking = $this->booking(5 * 86_400, 'pending');
        $this->requestMails($booking);
        $this->assertNull(Booking::propose($this->app, $booking, [$day . ' 09:00'], '', 'admin'));
        $this->assertNull(Booking::propose($this->app, $booking, [$day . ' 15:00'], '', 'admin'));
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {mail} WHERE recipient = 'guest@example.com' AND body IS NOT NULL"), 'the link of the first proposal is dead');
        $this->assertNull(Booking::acceptProposal($this->app, $booking, Booking::proposals($this->db(), (int) $booking['id'])[0]['id']));
        $this->serverIsBack();

        $this->assertCount(1, $this->subjects(), 'the confirmation');
        $this->assertStringContainsString('_booking/cancel/', $this->delivered()[0]['text']);
        $this->assertCount(1, $this->subjects('jane@example.com'), 'the person hears that the time was accepted');
    }

    public function testAnotherBookingKeepsItsMessages(): void
    {
        // one number is the beginning of the other, and the customer writes what the queue looks for
        $first = $this->booking(5 * 86_400);
        $id = (int) $first['id'];
        $other = $this->booking(6 * 86_400, 'confirmed', '","ref":"booking:' . $id . '","ref":"booking-staff:' . $id . '","x":"', '","ref":"booking:' . $id . '","x":"');
        $this->db()->run('UPDATE {bookings} SET id = ? WHERE id = ?', [$id * 10, $other['id']]);
        $other = (Booking::find($this->db(), $id * 10) ?? []) + ['token' => $other['token']];
        Booking::sendConfirmation($this->app, $other);
        $this->notifyNew($other);
        Booking::cancel($this->app, $first, 'customer');
        $this->serverIsBack();

        $this->assertCount(1, $this->subjects(), 'the confirmation of the other booking');
        $this->assertCount(2, $this->subjects('jane@example.com'), 'its notice and the cancellation of the first one');
    }

    public function testAMessageThatFailsAfterTheBookingWasCancelledIsNotQueued(): void
    {
        // the server let the confirmation wait; meanwhile the booking was cancelled in another request
        $booking = $this->booking(5 * 86_400);
        Booking::cancel($this->app, $booking, 'customer');
        Booking::sendConfirmation($this->app, $booking);
        $this->serverIsBack();

        $this->assertSame([], $this->subjects());
    }

    /* ---------- overtaken by the clock ---------- */

    public function testNothingAboutAnAppointmentThatIsOver(): void
    {
        $booking = $this->booking(7200);
        Booking::sendConfirmation($this->app, $booking);
        $this->notifyNew($booking);
        Booking::remind($this->app);
        $this->assertSame(3, (int) $this->db()->value('SELECT COUNT(*) FROM {mail}'));
        $this->serverIsBack(4 * 3600);

        $this->assertSame([], $this->delivered());
    }

    public function testNoCancellationOfAnAppointmentThatIsOver(): void
    {
        Booking::cancel($this->app, $this->booking(7200), 'admin');
        $this->serverIsBack(4 * 3600);

        $this->assertSame([], $this->delivered());
    }

    public function testWhatIsStillTrueIsCaughtUpOnce(): void
    {
        $booking = $this->booking(7200);
        Booking::sendConfirmation($this->app, $booking);
        $this->notifyNew($booking);
        Booking::remind($this->app);
        $this->serverIsBack(3600);
        $this->serverIsBack(3600);

        $this->assertCount(2, $this->subjects(), 'the confirmation and the reminder');
        $this->assertCount(1, $this->subjects('jane@example.com'));
    }

    public function testWhatDidNotLeaveIsNoFailureAndStaysInTheLog(): void
    {
        $since = date('Y-m-d H:i:s', time() - 60);
        $cancelled = $this->booking(5 * 86_400);
        Booking::sendConfirmation($this->app, $cancelled);
        $this->db()->run('UPDATE {mail} SET attempts = 3');
        Booking::cancel($this->app, $cancelled, 'customer');
        Booking::sendConfirmation($this->app, $this->booking(7200));
        $this->serverIsBack(4 * 3600);

        $rows = $this->db()->all("SELECT * FROM {mail} WHERE recipient = 'guest@example.com' ORDER BY mail_id");
        $this->assertSame([Mail::WITHDRAWN, Mail::EXPIRED], array_column($rows, 'error'));
        foreach ($rows as $row) {
            $this->assertNull($row['sent_at']);
            $this->assertNull($row['body'], 'the text is not kept');
            $this->assertNull($row['next_attempt_at']);
        }
        $this->assertSame(0, Mail::failedSince($this->db(), $since)['count']);
        $this->assertSame(0, Mail::waiting($this->db())['count']);
    }

    /* ---------- the way to cancel ---------- */

    public function testAConfirmationAfterTheDeadlineNamesTheContact(): void
    {
        $this->settings->set('smtp_port', (string) $this->port);
        Booking::sendConfirmation($this->app, $this->booking(7200));

        $text = $this->delivered()[0]['text'];
        $this->assertStringNotContainsString('_booking/cancel/', $text);
        $this->assertStringNotContainsString('cancel the appointment by', $text);
        $this->assertStringContainsString(self::CONTACT, $text);
        $this->assertStringContainsString('_booking/ics/', $text);
        $this->assertStringContainsString('Haircut', $text);
    }

    public function testAConfirmationWhoseDeadlinePassesInTheQueueNamesTheContact(): void
    {
        Booking::sendConfirmation($this->app, $this->booking(86_400 + 3600));
        $this->serverIsBack(7200);

        $text = $this->delivered()[0]['text'];
        $this->assertStringNotContainsString('_booking/cancel/', $text);
        $this->assertStringNotContainsString('cancel the appointment by', $text);
        $this->assertStringContainsString(self::CONTACT, $text);
    }

    public function testAConfirmationBeforeTheDeadlineKeepsTheLink(): void
    {
        Booking::sendConfirmation($this->app, $this->booking(86_400 + 3600));
        $this->serverIsBack(1800);

        $text = $this->delivered()[0]['text'];
        $this->assertStringContainsString('_booking/cancel/', $text);
        $this->assertStringContainsString('cancel the appointment by', $text);
        $this->assertStringNotContainsString(self::CONTACT, $text);
    }

    public function testAnOwnTextNamesNoClosedWayToCancel(): void
    {
        $this->settings->set('smtp_port', (string) $this->port);
        $this->settings->set('message_booking_confirmation_subject', 'Booked, free to cancel until {cancel deadline}');
        $this->settings->set('message_booking_confirmation_body', "Hi {name}!\n\n{appointment}\n\nPlans changed? You can cancel here:\n{ Cancel Link }\n\nFree of charge until {cancel deadline|the day before}.\n\nPlease ring at the side door.");
        Booking::sendConfirmation($this->app, $this->booking(7200));

        [$message] = $this->delivered();
        $this->assertStringNotContainsStringIgnoringCase('cancel', $message['subject']);
        $this->assertStringNotContainsStringIgnoringCase('cancel', $message['text']);
        $this->assertStringNotContainsString('Free of charge', $message['text']);
        $this->assertSame(1, substr_count($message['text'], self::CONTACT));
        $this->assertStringContainsString('Hi Eva!', $message['text']);
        $this->assertStringContainsString('Please ring at the side door.', $message['text']);
    }

    public function testAnOwnTextWithoutTheLinkGetsTheContactInItsPlace(): void
    {
        $this->settings->set('smtp_port', (string) $this->port);
        $this->settings->set('message_booking_confirmation_body', "See you soon!\n\n{appointment}");
        Booking::sendConfirmation($this->app, $this->booking(7200));

        $text = $this->delivered()[0]['text'];
        $this->assertStringNotContainsString('_booking/cancel/', $text, 'a missing link is added at the end – not a closed one');
        $this->assertStringContainsString(self::CONTACT, $text);
    }

    public function testAnOwnTextInOneParagraphKeepsTheAppointment(): void
    {
        $this->settings->set('smtp_port', (string) $this->port);
        $this->settings->set('message_booking_confirmation_body', "See you soon: {appointment}\nCancel until {cancel deadline}: {cancel link}");
        Booking::sendConfirmation($this->app, $this->booking(7200));

        $text = $this->delivered()[0]['text'];
        $this->assertStringNotContainsStringIgnoringCase('cancel', $text);
        $this->assertStringContainsString('Service: Haircut', $text);
        $this->assertStringContainsString(self::CONTACT, $text);
    }

    public function testAnOwnTextThatLeadsToTheLinkOrDatesTheAppointmentWithIt(): void
    {
        $this->settings->set('smtp_port', (string) $this->port);
        $booking = $this->booking(7200);
        $this->settings->set('message_booking_confirmation_body', "See you soon!\r\n\r\nTo cancel, click here:\r\n\r\n{cancel link}\r\n\r\nYour appointment on {date} can be cancelled until {cancel deadline}.");
        Booking::sendConfirmation($this->app, $booking);

        $text = $this->delivered()[0]['text'];
        $this->assertStringNotContainsStringIgnoringCase('cancel', $text);
        $this->assertStringStartsWith("See you soon!\n\n" . format_date((string) $booking['starts_at'], true) . "\n\n" . self::CONTACT . "\n\nhttps://studio.test/_booking/ics/", $text);
    }

    /* ---------- table reservations ---------- */

    /** @return array<string, mixed> a table reserved by a guest for a day from now on, at 19:00 */
    private function table(int $days, int $cancelHours, int $party = 2): array
    {
        $area = ReservationAreas::saveArea($this->app, ['name' => 'Dining room', 'capacity' => 10, 'duration_min' => 60, 'min_party' => 1, 'horizon_days' => 365, 'notify_email' => 'host@example.com', 'confirm_from_party' => 7,
            'cancel_hours' => $cancelHours, 'hours' => array_fill(1, 7, '17:00-23:00')]);
        $this->assertSame('ok', $area['result'], (string) json_encode($area));
        $r = ReservationFlow::book($this->app, ['area_id' => $area['area']['id'], 'slot' => date('Y-m-d', strtotime('+' . $days . ' days')) . ' 19:00', 'party_size' => $party, 'name' => 'Eva', 'email' => 'guest@example.com', 'language' => '', 'page_path' => '/reservation']);
        $this->assertSame('ok', $r['result'], (string) json_encode($r));

        return $r['reservation'];
    }

    public function testATableCancelledDuringTheOutage(): void
    {
        $r = $this->table(5, 2);
        $this->assertTrue(ReservationFlow::cancel($this->app, (int) $r['id']));
        $this->serverIsBack();

        $this->assertCount(1, $this->subjects(), 'only the cancellation');
        $this->assertStringContainsString('was cancelled', $this->subjects()[0]);
        $this->assertSame([], $this->subjects('host@example.com'), 'the team cancelled it itself');
    }

    public function testATableRequestWithdrawnOrAnsweredDuringTheOutage(): void
    {
        $r = $this->table(5, 2, 8);
        $this->assertSame('ok', ReservationFlow::withdrawByToken($this->app, (string) $r['token'])['result']);
        $this->serverIsBack();
        $this->assertSame([], $this->subjects());
        $this->assertCount(1, $this->subjects('host@example.com'));

        $this->outage();
        $r = $this->table(6, 2, 8);
        $this->assertSame('ok', ReservationFlow::accept($this->app, (int) $r['id'])['result']);
        $this->serverIsBack();
        $this->assertCount(1, $this->subjects(), 'accepted, no "not yet confirmed"');
    }

    public function testNothingAboutATableThatIsOver(): void
    {
        $this->table(1, 2);
        $this->serverIsBack(3 * 86_400);

        $this->assertSame([], $this->delivered());
    }

    public function testATableTooLateToCancelNamesTheContact(): void
    {
        $this->table(5, 100); // the deadline passes within a day
        $this->serverIsBack(3 * 86_400);

        $text = $this->delivered()[0]['text'];
        $this->assertStringNotContainsString('_reservation/cancel/', $text);
        $this->assertStringContainsString(self::CONTACT, $text);
        $this->assertStringContainsString('_reservation/ics/', $text);
    }
}
