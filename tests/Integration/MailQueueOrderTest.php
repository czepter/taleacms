<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Mail;
use Talea\Core\Notifications;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** What a request queued (a sign-in link, a password reset) goes out right after its answer, however many older messages wait; those stay with the background jobs. */
#[CoversClass(Mail::class)]
final class MailQueueOrderTest extends DatabaseTestCase
{
    private const int BACKLOG = 12;

    private string $dir;

    /** @var resource */
    private $server;

    private App $app;

    private Settings $settings;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::forgetSilence();
        (new \ReflectionProperty(Mail::class, 'pending'))->setValue(null, []); // another test of this process may have queued without a response; its numbers would match rows here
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
        $this->app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($this->app, $this->db());
        $this->settings = $this->app->settings();
        $this->useServer($port);
        $this->settings->set('mail_from', 'web@example.com');
        for ($i = 1; $i <= self::BACKLOG; $i++) {
            $this->db()->insert('mail', ['recipient' => "old{$i}@example.com", 'subject' => 'Old', 'created_at' => date('Y-m-d H:i:s', time() - 3600), 'attempts' => 1, 'error' => 'outage',
                'next_attempt_at' => date('Y-m-d H:i:s', time() - 60), 'body' => json_encode(['to' => "old{$i}@example.com", 'text' => 'old', 'html' => '', 'headers' => []])]);
        }
    }

    protected function tearDown(): void
    {
        Mail::close();
        Mail::forgetSilence();
        Mail::$readTimeout = 15.0;
        if (isset($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            array_map('unlink', glob($this->dir . '/*') ?: []);
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function useServer(int $port): void
    {
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $port, 'smtp_encryption' => 'none', 'smtp_user' => ''] as $key => $value) {
            $this->settings->set($key, $value);
        }
    }

    /** @return list<string> the recipients the server got a message for, in the order of arrival */
    private function delivered(): array
    {
        return array_map(static fn (string $file): string => trim(substr((string) strtok((string) file_get_contents($file), "\r\n"), strlen('X-Rcpt-To: '))), glob($this->dir . '/*.eml') ?: []);
    }

    private function waiting(): int
    {
        return (int) $this->db()->value("SELECT COUNT(*) FROM {mail} WHERE sent_at IS NULL AND body IS NOT NULL AND recipient LIKE 'old%'");
    }

    public function testANewMessageDoesNotWaitBehindTheOlderOnes(): void
    {
        Mail::later($this->settings, 'link@example.com', 'Your sign-in link', 'text');
        Mail::later($this->settings, 'second@example.com', 'Your sign-in link', 'text');
        Mail::afterResponse($this->app);

        $this->assertSame(['link@example.com', 'second@example.com'], $this->delivered(), 'the request sends its own messages and only those');
        $this->assertSame(self::BACKLOG, $this->waiting(), 'the older ones stay with the background jobs');
        $this->assertSame(self::BACKLOG, (int) $this->db()->value("SELECT COUNT(*) FROM {mail} WHERE recipient LIKE 'old%' AND attempts = 1"), 'and keep their attempts');

        Mail::afterResponse($this->app);
        $this->assertCount(2, $this->delivered(), 'nothing left to send, nothing sent twice');
    }

    public function testVisitsSendTheOlderOnesWithoutCron(): void
    {
        $this->settings->set('notification_check', '0');
        Notifications::runInBackground($this->app);
        $this->assertSame(self::BACKLOG - 10, $this->waiting(), 'a visit sends ten');
        $this->settings->set('notification_check', '0'); // a minute later
        Notifications::runInBackground($this->app);

        $this->assertSame(0, $this->waiting());
        $this->assertSame(array_map(static fn (int $i): string => "old{$i}@example.com", range(1, self::BACKLOG)), $this->delivered(), 'each once, the oldest first');
    }

    public function testAMessageAnotherProcessClaimedMeanwhileIsNotSentTwice(): void
    {
        Mail::later($this->settings, 'link@example.com', 'Your sign-in link', 'text');
        $this->db()->run("UPDATE {mail} SET attempts = 1, next_attempt_at = ? WHERE recipient = 'link@example.com'", [date('Y-m-d H:i:s', time() + 300)]); // the background job is sending it
        Mail::afterResponse($this->app);

        $this->assertNotContains('link@example.com', $this->delivered());
    }

    public function testASilentServerIsAskedOnceAndTheOwnMessagesStayQueued(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($silent, false);
        $this->useServer((int) substr($name, strrpos($name, ':') + 1));
        Mail::$readTimeout = 0.3;
        Mail::later($this->settings, 'link@example.com', 'Your sign-in link', 'text');
        Mail::later($this->settings, 'second@example.com', 'Your sign-in link', 'text');
        Mail::afterResponse($this->app);
        fclose($silent);

        $rows = $this->db()->all("SELECT attempts, body, sent_at FROM {mail} WHERE recipient NOT LIKE 'old%' ORDER BY mail_id");
        $this->assertSame([1, 0], array_map(static fn (array $r): int => (int) $r['attempts'], $rows));
        foreach ($rows as $row) {
            $this->assertNull($row['sent_at']);
            $this->assertNotNull($row['body'], 'the background jobs try it again');
        }
    }
}
