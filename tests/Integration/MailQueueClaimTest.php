<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Mail;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** A message one process is delivering is never taken by a second one – also not in its last attempt, which has no next one to wait for. */
#[CoversClass(Mail::class)]
final class MailQueueClaimTest extends DatabaseTestCase
{
    /** @var resource|null */
    private $worker = null;

    protected function tearDown(): void
    {
        if (is_resource($this->worker)) {
            proc_terminate($this->worker);
            proc_close($this->worker);
        }
        Mail::close();
        Mail::forgetSilence();
        Mail::$readTimeout = 15.0;
        // committed, so a rollback does not remove it
        if ($this->db()->pdo()->inTransaction()) {
            $this->db()->pdo()->rollBack();
        }
        $this->db()->run('DELETE FROM {mail}');
        $this->db()->run("DELETE FROM {settings} WHERE name IN ('mail_mode', 'smtp_host', 'smtp_port', 'smtp_encryption', 'mail_from')");
        parent::tearDown();
    }

    public function testTheLastAttemptIsNotStartedTwice(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0'); // takes the connection and never says a word: the delivery takes as long as the limit
        $name = (string) stream_socket_get_name($server, false);
        $settings = new Settings($this->db());
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => substr($name, strrpos($name, ':') + 1), 'smtp_encryption' => 'none', 'mail_from' => 'web@example.com'] as $key => $value) {
            $settings->set($key, $value);
        }
        $id = $this->db()->insert('mail', ['recipient' => 'guest@example.com', 'subject' => 'Last attempt', 'created_at' => date('Y-m-d H:i:s', time() - 60_000), 'attempts' => 4, 'error' => 'outage',
            'next_attempt_at' => date('Y-m-d H:i:s', time() - 60), 'body' => json_encode(['to' => 'guest@example.com', 'text' => 'text', 'html' => '', 'headers' => []])]);
        $this->db()->pdo()->commit();
        $this->worker = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/mail-queue-worker.php', json_encode(['db' => $this->dbConfig()], JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes) ?: null;
        $this->assertNotNull($this->worker);
        $this->assertSame("ready\n", fgets($pipes[1]));
        $connection = stream_socket_accept($server, 10);
        $this->assertNotFalse($connection, 'the worker is delivering the message');
        $this->assertSame(5, (int) $this->db()->value('SELECT attempts FROM {mail} WHERE mail_id = ?', [$id]));

        Mail::$readTimeout = 0.2;
        Mail::processQueue($settings);

        $this->assertSame(5, (int) $this->db()->value('SELECT attempts FROM {mail} WHERE mail_id = ?', [$id]), 'the second process leaves it alone');
    }
}
