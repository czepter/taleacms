<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Health;
use Talea\Core\Mail;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** One refused address of several does not keep the message from the others; a temporary refusal retries the whole list. */
#[CoversClass(Mail::class)]
final class MailPartialRefusalTest extends DatabaseTestCase
{
    private const string REFUSED = 'odmitnout@example.com'; // check-english: allow

    private string $dir;

    /** @var resource */
    private $server;

    private Settings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/talea-mail-' . bin2hex(random_bytes(4));
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($probe, false), strrpos((string) stream_socket_get_name($probe, false), ':') + 1);
        fclose($probe);
        $this->server = proc_open([PHP_BINARY, TALEA_ROOT . '/tools/fake-smtp.php', (string) $port, $this->dir], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 100 && !($probe = @fsockopen('127.0.0.1', $port, $e, $m, 0.2)); $i++) {
            usleep(50_000);
        }
        if (is_resource($probe)) {
            fclose($probe);
        }
        $this->settings = new Settings($this->db());
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $port, 'smtp_encryption' => 'none', 'smtp_user' => '', 'mail_from' => 'web@example.com'] as $key => $value) {
            $this->settings->set($key, $value);
        }
    }

    protected function tearDown(): void
    {
        Mail::close();
        if (isset($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            array_map('unlink', glob($this->dir . '/*') ?: []);
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    /** @return list<string> the envelope recipients of every message the server accepted */
    private function delivered(): array
    {
        return array_map(static fn (string $file): string => trim(substr((string) strtok((string) file_get_contents($file), "\r\n"), strlen('X-Rcpt-To: '))), glob($this->dir . '/*.eml') ?: []);
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        return $this->db()->all('SELECT * FROM {mail} ORDER BY mail_id DESC LIMIT 1')[0];
    }

    /** @return list<array<string, mixed>> */
    private function events(string $type): array
    {
        return $this->db()->all('SELECT * FROM {events} WHERE type = ?', [$type]);
    }

    private function retry(): int
    {
        Mail::close();
        touch($this->dir . '/accept-temporary');
        $this->db()->run("UPDATE {mail} SET next_attempt_at = '2000-01-01 00:00:00' WHERE sent_at IS NULL AND body IS NOT NULL");

        return Mail::processQueue($this->settings);
    }

    private function assertPartlyDelivered(string $envelope): void
    {
        $this->assertSame([$envelope], $this->delivered(), 'the others get exactly one message');
        $row = $this->row();
        $this->assertNotNull($row['sent_at']);
        $this->assertNull($row['body']);
        $this->assertNull($row['next_attempt_at']);
        $this->assertStringStartsWith(self::REFUSED . ' – ', $row['error']);
        $this->assertStringContainsString('550 5.1.1', $row['error']);
        $events = $this->events('mail.recipient_refused');
        $this->assertCount(1, $events);
        $this->assertSame('warning', $events[0]['severity']);
        $this->assertStringContainsString('Enquiry', $events[0]['message']);
        $this->assertStringNotContainsString('@', $events[0]['message'] . $events[0]['data'], 'events carry no address');
        $this->assertStringNotContainsString('550', $events[0]['message'], 'nor the reply of the server, which often quotes it');
        $this->assertSame(['mail' => (int) $row['mail_id']], json_decode((string) $events[0]['data'], true));
        $this->assertSame([], $this->events('mail.failed'));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function positions(): iterable
    {
        yield 'first' => [self::REFUSED . ', a@example.com, b@example.com', []];
        yield 'middle' => ['a@example.com, ' . self::REFUSED . ', b@example.com', []];
        yield 'hidden copy' => ['a@example.com, b@example.com', ['Bcc' => self::REFUSED]];
    }

    /** @param array<string, string> $headers */
    #[\PHPUnit\Framework\Attributes\DataProvider('positions')]
    public function testOneRefusedAddressDoesNotStopTheOthers(string $to, array $headers): void
    {
        $this->assertTrue(Mail::send($this->settings, $to, 'Enquiry', 'text', '', $headers), Mail::$error);
        $this->assertFalse(Mail::$refused);
        $this->assertFalse(Mail::$bounced);
        $this->assertPartlyDelivered('a@example.com, b@example.com');
        $this->assertSame(0, $this->retry(), 'never sent again');

        $this->assertTrue(Mail::send($this->settings, 'a@example.com', 'Next', 'text'), Mail::$error);
        $this->assertSame('', $this->row()['error'], 'nothing left over from the delivery before');
    }

    /** @return iterable<string, array{string}> */
    public static function temporary(): iterable
    {
        yield 'alone' => ['a@example.com, temporary@example.com, b@example.com'];
        yield 'after a permanent refusal' => ['a@example.com, ' . self::REFUSED . ', temporary@example.com'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('temporary')]
    public function testATemporaryRefusalRetriesTheWholeList(string $to): void
    {
        $this->assertFalse(Mail::send($this->settings, $to, 'Enquiry', 'text'));
        $this->assertFalse(Mail::$refused);
        $this->assertFalse(Mail::$bounced);
        $this->assertSame([], $this->delivered(), 'nobody got anything');
        $row = $this->row();
        $this->assertNull($row['sent_at']);
        $this->assertNotNull($row['next_attempt_at']);
        $this->assertSame($to, json_decode((string) $row['body'], true)['to']);

        $this->assertSame(1, $this->retry(), Mail::$error);
        $this->assertSame([str_contains($to, self::REFUSED) ? 'a@example.com, temporary@example.com' : $to], $this->delivered());
    }

    public function testEveryAddressRefusedIsFinal(): void
    {
        $this->assertFalse(Mail::send($this->settings, self::REFUSED . ', two.' . self::REFUSED, 'Enquiry', 'text'));
        $this->assertTrue(Mail::$refused);
        $this->assertNull($this->row()['body']);
        $this->assertNull($this->row()['next_attempt_at']);
        $this->assertCount(1, $this->events('mail.failed'));
        $this->assertSame([], $this->events('mail.recipient_refused'));
        $this->assertSame([], $this->delivered());

        $this->assertFalse(Mail::deliverNow($this->settings, self::REFUSED, 'Newsletter', 'text', ''));
        $this->assertTrue(Mail::$refused);
        $this->assertTrue(Mail::$bounced, 'a single unknown mailbox is a hard bounce');
    }

    public function testATemporaryAnswerToTheMessageAfterARefusedAddressIsRetried(): void
    {
        $to = 'a@example.com, ' . self::REFUSED;
        $this->assertFalse(Mail::send($this->settings, $to, 'Enquiry', 'DEFER-THIS-MESSAGE'));
        $this->assertFalse(Mail::$refused);
        $this->assertFalse(Mail::$bounced);
        $this->assertSame($to, json_decode((string) $this->row()['body'], true)['to']);
        $this->assertSame([], $this->events('mail.failed'));
        $this->assertSame([], $this->events('mail.recipient_refused'));

        $this->assertSame(1, $this->retry(), Mail::$error);
        $this->assertPartlyDelivered('a@example.com');
    }

    public function testARefusedMessageAfterARefusedAddressStaysFinal(): void
    {
        $this->assertFalse(Mail::send($this->settings, self::REFUSED . ', a@example.com', 'Enquiry', 'REFUSE-THIS-MESSAGE'));
        $this->assertTrue(Mail::$refused);
        $this->assertFalse(Mail::$bounced);
        $this->assertNull($this->row()['body']);
        $this->assertCount(1, $this->events('mail.failed'));
        $this->assertSame([], $this->events('mail.recipient_refused'));
    }

    public function testTheTestEmailRecordsNoEvent(): void
    {
        $this->assertTrue(Mail::send($this->settings, 'a@example.com, ' . self::REFUSED, 'Test', 'text', queueOnFailure: false), Mail::$error);
        $this->assertStringStartsWith(self::REFUSED, $this->row()['error']);
        $this->assertSame([], $this->events('mail.recipient_refused'));
    }

    /** @return iterable<string, array{bool}> */
    public static function queued(): iterable
    {
        yield 'after a failed send' => [false];
        yield 'queued by later()' => [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('queued')]
    public function testAListLongerThanTheLogColumnIsRetriedInFull(bool $later): void
    {
        $list = implode(', ', array_map(static fn (int $i): string => "recipient-number-{$i}@example.com", range(1, 9)));
        $this->assertGreaterThan(190, strlen($list));
        if ($later) {
            Mail::later($this->settings, $list, 'Enquiry', 'text');
        } else {
            $this->assertFalse(Mail::send($this->settings, $list, 'Enquiry', 'DEFER-THIS-MESSAGE'));
        }
        $this->assertSame(1, $this->retry(), Mail::$error);
        $this->assertSame([$list], $this->delivered());
    }

    public function testSystemStatusWarns(): void
    {
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());
        $row = static fn (): array => array_values(array_filter(Health::checks($app, true), static fn (array $c): bool => $c['name'] === 'Mail delivery'))[0];
        $this->assertSame('ok', $row()['status']);

        Mail::send($this->settings, 'a@example.com, ' . self::REFUSED, 'Enquiry', 'text');
        $this->assertSame('warning', $row()['status']);
        $this->assertStringContainsString('1 message(s) of the last 7 days did not reach every recipient', $row()['info']);
        $this->assertStringNotContainsString(self::REFUSED, $row()['info']);

        Mail::send($this->settings, self::REFUSED, 'Enquiry', 'text');
        $this->assertStringContainsString('1 message(s) of the last 7 days could not be sent', $row()['info']);
        $this->assertStringContainsString('1 message(s) of the last 7 days did not reach every recipient', $row()['info']);
    }
}
