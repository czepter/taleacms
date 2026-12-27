<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\Newsletter;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * An address that one process is transferring to the mailing service is not transferred by a second one, nor queued again by the button; a removal
 * made meanwhile arrives after it. The worker process holds its call open at a fake service.
 */
#[CoversClass(Newsletter::class)]
final class NewsletterQueueClaimTest extends DatabaseTestCase
{
    /** @var list<resource> */
    private array $processes = [];
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->pdo()->commit(); // a second process must see the rows
        $this->dir = sys_get_temp_dir() . '/talea-newsletter-claim-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        // logs the call; the first one that finds `hold` waits until `release` is there
        file_put_contents($this->dir . '/router.php', <<<'PHP'
<?php
file_put_contents(__DIR__ . '/requests.log', file_get_contents('php://input') . "\n", FILE_APPEND);
if (@unlink(__DIR__ . '/hold')) {
    for ($i = 0; $i < 100 && !is_file(__DIR__ . '/release'); $i++) {
        usleep(50_000);
        clearstatcache();
    }
}
if (is_file(__DIR__ . '/fail')) { http_response_code(500); echo 'Down'; return true; }
http_response_code(201); echo '{}'; return true;
PHP);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $this->start([PHP_BINARY, '-S', $name, $this->dir . '/router.php'], ['PHP_CLI_SERVER_WORKERS' => '4']);
        for ($i = 0; $i < 100 && @stream_socket_client('tcp://' . $name) === false; $i++) {
            usleep(50_000);
        }
        $settings = new Settings($this->db());
        foreach (['newsletter_service' => 'webhook', 'newsletter_webhook' => 'https://hook.example.com/list', 'newsletter_test_url' => 'http://' . $name] as $key => $value) {
            $settings->set($key, $value);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->processes) as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        foreach (['subscription_queue', 'subscribers'] as $table) {
            $this->db()->run('DELETE FROM {' . $table . '}');
        }
        $this->db()->run("DELETE FROM {settings} WHERE name IN ('newsletter_service', 'newsletter_webhook', 'newsletter_test_url')");
        parent::tearDown();
    }

    /** @param list<string> $command @param array<string, string> $env @return resource */
    private function start(array $command, array $env = [])
    {
        $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, getenv() + $env);
        $this->assertIsResource($process);
        $this->processes[] = $process;

        return $process;
    }

    private function app(): App
    {
        return new App(['db' => $this->dbConfig()], Request::fromGlobals());
    }

    private function subscriber(string $email): void
    {
        $this->db()->insert('subscribers', ['email' => $email, 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => date('Y-m-d H:i:s')]);
        Newsletter::enqueue($this->app(), $email, 'add');
    }

    /** A worker whose first call is held open. @return resource the worker */
    private function holdingWorker()
    {
        touch($this->dir . '/hold');
        $worker = $this->start([PHP_BINARY, dirname(__DIR__) . '/Support/newsletter-queue-worker.php', json_encode(['db' => $this->dbConfig()], JSON_THROW_ON_ERROR)]);
        for ($i = 0; $i < 200 && is_file($this->dir . '/hold'); $i++) {
            usleep(50_000);
            clearstatcache();
        }
        $this->assertFileDoesNotExist($this->dir . '/hold', 'the worker is calling the service');

        return $worker;
    }

    /** @param resource $worker */
    private function release($worker): void
    {
        touch($this->dir . '/release');
        for ($i = 0; $i < 200 && proc_get_status($worker)['running']; $i++) {
            usleep(50_000);
        }
        $this->assertFalse(proc_get_status($worker)['running']);
    }

    /** @return list<string> "event address" of every call, in order */
    private function calls(): array
    {
        return array_map(function (string $line): string {
            $body = json_decode($line, true);

            return $body['event'] . ' ' . $body['email'];
        }, file($this->dir . '/requests.log', FILE_IGNORE_NEW_LINES) ?: []);
    }

    private function inSeconds(mixed $time): int
    {
        return (int) strtotime((string) $time) - time();
    }

    public function testASecondRunAndTheButtonLeaveATransferInFlightAlone(): void
    {
        $this->subscriber('a@example.com');
        $this->subscriber('b@example.com');
        $worker = $this->holdingWorker();

        $claimed = $this->db()->one("SELECT next_attempt_at, error FROM {subscription_queue} WHERE email = 'a@example.com'");
        $claimedFor = $this->inSeconds($claimed['next_attempt_at'] ?? '');
        $waiting = Newsletter::enqueueAll($this->app());
        Newsletter::processQueue($this->app());
        $this->release($worker);
        Newsletter::processQueue($this->app());

        $calls = $this->calls();
        sort($calls);
        $this->assertSame(['subscribed a@example.com', 'subscribed b@example.com'], $calls, 'each address exactly once');
        $this->assertSame(2, $waiting, 'the one on its way is counted too');
        $this->assertGreaterThan(500, $claimedFor, 'claimed for some minutes while it is sent');
        $this->assertSame('', $claimed['error'] ?? null);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {subscription_queue}'));
        $this->assertSame(2, (int) $this->db()->value("SELECT COUNT(*) FROM {subscribers} WHERE sync = 'ok'"));
    }

    public function testAnAbandonedClaimIsTriedAgainOnlyAfterItsTime(): void
    {
        $this->subscriber('a@example.com');
        $worker = $this->holdingWorker();
        proc_terminate($worker, 9); // the run dies in the middle of the call
        touch($this->dir . '/release');

        Newsletter::processQueue($this->app());
        $this->assertCount(1, $this->calls(), 'still claimed');
        $this->db()->run('UPDATE {subscription_queue} SET next_attempt_at = ?', [date('Y-m-d H:i:s', time() - 60)]); // ten minutes later
        Newsletter::processQueue($this->app());

        $this->assertCount(2, $this->calls());
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {subscription_queue}'));
    }

    public function testFailuresAreRetriedAfterTheSameTimesAsBefore(): void
    {
        $this->subscriber('a@example.com');
        touch($this->dir . '/fail');
        foreach ([1 => 5, 2 => 30, 3 => 120, 4 => 720, 5 => null] as $attempt => $minutes) {
            $this->db()->run('UPDATE {subscription_queue} SET next_attempt_at = ?', [date('Y-m-d H:i:s', time() - 60)]);
            Newsletter::processQueue($this->app());
            $task = $this->db()->one('SELECT attempts, error, next_attempt_at FROM {subscription_queue}');
            $this->assertSame([$attempt, 'HTTP 500: Down'], [(int) $task['attempts'], $task['error']]);
            $minutes === null ? $this->assertNull($task['next_attempt_at']) : $this->assertEqualsWithDelta($minutes * 60, $this->inSeconds($task['next_attempt_at']), 30);
        }
        $this->assertSame('error', $this->db()->value('SELECT sync FROM {subscribers}'));
    }

    public function testARemovalMadeWhileTheAdditionIsOnItsWayArrivesAfterIt(): void
    {
        $this->subscriber('a@example.com');
        $worker = $this->holdingWorker();

        Newsletter::enqueue($this->app(), 'a@example.com', 'remove');
        $task = $this->db()->one('SELECT action, next_attempt_at FROM {subscription_queue}');
        $this->assertSame('remove', $task['action']);
        $this->assertGreaterThan(30, $this->inSeconds($task['next_attempt_at']), 'not before the addition is through');
        Newsletter::enqueue($this->app(), 'a@example.com', 'remove'); // e.g. erased right after unsubscribing: it still waits
        $this->assertGreaterThan(30, $this->inSeconds($this->db()->value('SELECT next_attempt_at FROM {subscription_queue}')));
        $this->release($worker);
        $this->db()->run('UPDATE {subscription_queue} SET next_attempt_at = ?', [date('Y-m-d H:i:s', time() - 1)]);
        Newsletter::processQueue($this->app());

        $this->assertSame(['subscribed a@example.com', 'unsubscribed a@example.com'], $this->calls());
    }

    public function testAChangeOfTheServiceDuringATransferSendsTheAddressToTheNewOneToo(): void
    {
        $this->subscriber('a@example.com');
        $worker = $this->holdingWorker();

        $app = $this->app();
        $before = Newsletter::connection($app->settings());
        $app->settings()->set('newsletter_webhook', 'https://hook.example.com/another');
        Newsletter::connectionChanged($app, $before);
        $this->release($worker);
        $this->assertSame('pending', $this->db()->value('SELECT sync FROM {subscribers}'), 'the run for the old service does not mark it as transferred to the new one');
        Newsletter::processQueue($this->app());

        $this->assertCount(2, $this->calls(), 'once for each service');
        $this->assertSame('ok/0', $this->db()->value('SELECT sync FROM {subscribers}') . '/' . $this->db()->value('SELECT COUNT(*) FROM {subscription_queue}'));
    }

    public function testTheButtonQueuesNothingWhileAnotherRunOfItDoes(): void
    {
        $this->db()->insert('subscribers', ['email' => 'a@example.com', 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => date('Y-m-d H:i:s')]);
        $other = Db::fromConfig($this->dbConfig());
        $this->assertTrue($other->lock('newsletter-queue-' . $other->prefix));
        try {
            $this->assertSame(1, Newsletter::enqueueAll($this->app()), 'how many wait');
            $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {subscription_queue}'));
        } finally {
            $other->unlock('newsletter-queue-' . $other->prefix);
        }
    }
}
