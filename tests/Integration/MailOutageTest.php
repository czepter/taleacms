<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Events;
use Talea\Core\Health;
use Talea\Core\Mail;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * A mail server that does not answer keeps a request waiting once, not once per message: what the first attempt could not send waits in
 * the queue, and System status warns as soon as a message has failed twice.
 */
#[CoversClass(Mail::class)]
#[CoversClass(Health::class)]
final class MailOutageTest extends DatabaseTestCase
{
    /** @var resource a server that completes the connection (the kernel does) but never greets – every reply times out */
    private $silent;

    private Settings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::forgetSilence();
        Mail::$connectTimeout = 0.3;
        Mail::$readTimeout = 0.3;
        $this->silent = stream_socket_server('tcp://127.0.0.1:0');
        $this->settings = new Settings($this->db());
        $this->useServer($this->port($this->silent));
        $this->settings->set('mail_from', 'web@example.com');
    }

    protected function tearDown(): void
    {
        Mail::close();
        Mail::forgetSilence();
        Mail::$connectTimeout = 10.0;
        Mail::$readTimeout = 15.0;
        fclose($this->silent);
        parent::tearDown();
    }

    /** @param resource $server */
    private function port($server): int
    {
        $name = (string) stream_socket_get_name($server, false);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function useServer(int $port): void
    {
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $port, 'smtp_encryption' => 'none', 'smtp_user' => ''] as $key => $value) {
            $this->settings->set($key, $value);
        }
    }

    /** How many connections the silent server was asked for since the last call (the kernel queues them without an accept). */
    private function connections(): int
    {
        $count = 0;
        while (($client = @stream_socket_accept($this->silent, 0)) !== false) {
            $count++;
            fclose($client);
        }

        return $count;
    }

    /** @return list<array<string, mixed>> */
    private function queue(): array
    {
        return $this->db()->all('SELECT * FROM {mail} ORDER BY mail_id');
    }

    /** A port nobody listens on: the connection is refused at once. */
    private function closedPort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = $this->port($probe);
        fclose($probe);

        return $port;
    }

    public function testARequestWaitsForADeadServerOnlyOnce(): void
    {
        $started = microtime(true);
        foreach (['one', 'two', 'three'] as $subject) {
            $this->assertFalse(Mail::send($this->settings, 'jana@example.com', $subject, 'text'));
        }

        $this->assertSame(1, $this->connections(), 'the first message waited for the server, the others were only queued');
        $this->assertLessThan(0.8, microtime(true) - $started);
        $rows = $this->queue();
        $this->assertCount(3, $rows, 'no message is lost');
        foreach ($rows as $row) {
            $this->assertNull($row['sent_at']);
            $this->assertNotNull($row['body'], 'every message waits for its retry');
            $this->assertNotNull($row['next_attempt_at']);
        }
        $this->assertSame([1, 0, 0], array_map(static fn (array $r): int => (int) $r['attempts'], $rows), 'only the message that waited used an attempt');
    }

    public function testTheQueueStopsAtTheFirstSilentAttempt(): void
    {
        foreach (['one', 'two', 'three'] as $subject) {
            Mail::later($this->settings, 'jana@example.com', $subject, 'text');
        }

        $this->assertSame(0, Mail::processQueue($this->settings));

        $this->assertSame(1, $this->connections());
        $this->assertSame([1, 0, 0], array_map(static fn (array $r): int => (int) $r['attempts'], $this->queue()), 'the others keep all their attempts');
        $this->assertSame([], $this->db()->all("SELECT * FROM {events} WHERE type = 'mail.failed'"));
    }

    public function testTheNextRunTriesTheRestAgain(): void
    {
        foreach (['one', 'two'] as $subject) {
            Mail::later($this->settings, 'jana@example.com', $subject, 'text');
        }
        Mail::processQueue($this->settings);
        $this->connections();

        Mail::forgetSilence(); // the next request or cron run
        $this->db()->run("UPDATE {mail} SET next_attempt_at = '2000-01-01 00:00:00'");
        Mail::processQueue($this->settings);

        $this->assertSame(1, $this->connections(), 'one wait again, then the run stops');
        $this->assertSame([2, 0], array_map(static fn (array $r): int => (int) $r['attempts'], $this->queue()));
    }

    public function testAMessageWithoutAQueueIsStillTried(): void
    {
        $this->assertFalse(Mail::send($this->settings, 'jana@example.com', 'one', 'text'));
        $this->connections();

        $this->assertFalse(Mail::send($this->settings, 'web@example.com', 'Test', 'text', queueOnFailure: false));
        $this->assertSame(1, $this->connections(), 'a test e-mail is sent now and answered now');
        $this->assertNotSame('', Mail::$error);
        $this->assertCount(2, $this->queue());
        $this->assertNull($this->queue()[1]['body'], 'and not queued');
    }

    public function testAServerThatRefusesAtOnceChangesNothing(): void
    {
        $this->useServer($this->closedPort());
        foreach (['one', 'two', 'three'] as $subject) {
            $this->assertFalse(Mail::send($this->settings, 'jana@example.com', $subject, 'text'));
        }

        $this->assertSame([1, 1, 1], array_map(static fn (array $r): int => (int) $r['attempts'], $this->queue()), 'each message tried for itself');
    }

    public function testSilenceBelongsToTheServerThatWasSilent(): void
    {
        $this->assertFalse(Mail::send($this->settings, 'jana@example.com', 'one', 'text'));
        $this->useServer($this->closedPort()); // another server, e.g. another site's settings in the same process
        $this->assertFalse(Mail::send($this->settings, 'jana@example.com', 'two', 'text'));

        $this->assertSame([1, 1], array_map(static fn (array $r): int => (int) $r['attempts'], $this->queue()), 'the second server was asked');
    }

    public function testSilenceDoesNotOutliveTheRequest(): void
    {
        $this->assertFalse(Mail::send($this->settings, 'jana@example.com', 'one', 'text'));
        Mail::forgetSilence();
        $this->assertFalse(Mail::send($this->settings, 'jana@example.com', 'two', 'text'));

        $this->assertSame(2, $this->connections());
        $this->assertSame([1, 1], array_map(static fn (array $r): int => (int) $r['attempts'], $this->queue()));
    }

    /** @return array{status: string, info: string} */
    private function healthRow(bool $details): array
    {
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return array_values(array_filter(Health::checks($app, $details), static fn (array $c): bool => $c['name'] === 'Mail delivery'))[0];
    }

    public function testSystemStatusWarnsAfterTheSecondFailedAttempt(): void
    {
        $this->assertFalse(Mail::send($this->settings, 'jana@example.com', 'Hello', 'text'));
        $this->assertSame('ok', $this->healthRow(true)['status'], 'one failed attempt can be a hiccup');

        Mail::forgetSilence();
        $this->db()->run("UPDATE {mail} SET next_attempt_at = '2000-01-01 00:00:00'");
        Mail::processQueue($this->settings);

        $row = $this->healthRow(true);
        $this->assertSame('warning', $row['status']);
        $this->assertStringContainsString('1 message(s) failed to send and are still waiting', $row['info']);
        $this->assertStringNotContainsString('jana@example.com', $row['info'], 'no recipient');
        $this->assertStringContainsString('did not respond', $row['info'], 'the last answer');
        $this->assertStringNotContainsString('did not respond', $this->healthRow(false)['info'], 'what leaves the site has the count only');
        $this->assertStringContainsString('1 message(s)', $this->healthRow(false)['info']);
    }

    public function testMessagesThatNeverFailedTwiceDoNotWarn(): void
    {
        foreach ([[0, ''], [1, ''], [1, 'The SMTP server did not respond in time.']] as [$attempts, $error]) {
            $this->db()->insert('mail', ['recipient' => 'jana@example.com', 'subject' => 'Hello', 'created_at' => date('Y-m-d H:i:s'), 'attempts' => $attempts, 'error' => $error,
                'body' => '{}', 'next_attempt_at' => date('Y-m-d H:i:s', time() + 300)]);
        }
        $this->assertStringNotContainsString('still waiting', $this->healthRow(true)['info']);
    }

    public function testTheGivenUpWarningStaysAndWaitingMessagesAreNotCountedTwice(): void
    {
        $id = $this->db()->insert('mail', ['recipient' => 'jana@example.com', 'subject' => 'Hello', 'created_at' => date('Y-m-d H:i:s'), 'attempts' => 5, 'error' => 'gone']);
        Events::record($this->db(), 'mail.failed', 'error', 'E-mail “Hello” could not be sent', ['mail' => $id]);
        $this->db()->insert('mail', ['recipient' => 'jana@example.com', 'subject' => 'Hello', 'created_at' => date('Y-m-d H:i:s'), 'attempts' => 2, 'error' => 'late',
            'body' => '{}', 'next_attempt_at' => date('Y-m-d H:i:s', time() + 300)]);

        $info = $this->healthRow(true)['info'];
        $this->assertStringContainsString('1 message(s) of the last 7 days could not be sent', $info);
        $this->assertStringContainsString('1 message(s) failed to send and are still waiting', $info);
    }
}
