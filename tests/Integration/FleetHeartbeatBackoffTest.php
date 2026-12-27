<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Request;
use Talea\Core\Scheduler;
use Talea\Core\Settings;
use Talea\Fleet\Http;
use Talea\Fleet\Keys;
use Talea\Fleet\Link;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Fleet heartbeat backoff and permanent 404/410 pause:
 * - 3 consecutive 404/410 responses reach Scheduler::FAILURES_TO_ALERT (recording task.failed) and then pause automatic retries.
 * - While backed off or paused, scheduled ticks return Scheduler::WAITING without running Heartbeat::build() or HTTP requests,
 *   preserving tl_jobs.failures, tl_jobs.last_error, fleet_last_error and the pairing state.
 * - Manual "Send now" (force: true), Link::pair(), Link::unpair() and any successful 200 response reset backoff/pause.
 * - Transient errors (5xx/timeout) back off exponentially after 3 failures without pausing permanently and recover on 200.
 */
#[CoversClass(Link::class)]
#[CoversClass(Scheduler::class)]
final class FleetHeartbeatBackoffTest extends DatabaseTestCase
{
    private App $app;
    private Settings $settings;
    private string $consoleSecret = '';
    private string $consolePublic = '';
    private int $httpCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($this->app, $this->db());
        $this->settings = $this->app->settings();

        $pair = sodium_crypto_sign_keypair();
        $this->consoleSecret = sodium_crypto_sign_secretkey($pair);
        $this->consolePublic = base64_encode(sodium_crypto_sign_publickey($pair));

        $this->settings->set('site_name', 'Backoff Test Site');
        $this->settings->set('site_url', 'https://site.example');
        $this->settings->set('fleet_console_url', 'https://console.example');
        $this->settings->set('fleet_console_key', $this->consolePublic);
        $this->settings->set('fleet_console_name', 'Agency Console');
        $this->settings->set('fleet_site_id', '11111111-1111-4111-8111-111111111111');
        $this->settings->set('fleet_last_error', '');
        $this->settings->set('fleet_backoff', '');
        Keys::publicKey($this->settings);

        $this->db()->run("DELETE FROM {jobs} WHERE name = 'heartbeat'");
        $this->db()->run("DELETE FROM {events} WHERE type IN ('task.failed', 'task.recovered')");
        $this->httpCalls = 0;
    }

    protected function tearDown(): void
    {
        Http::$transport = null;
        parent::tearDown();
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function signedAnswer(array $data): array
    {
        $body = (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [200, $body, base64_encode(sodium_crypto_sign_detached($body, $this->consoleSecret))];
    }

    /** Runs the registered heartbeat job through Scheduler::runOne() exactly as cron does. */
    private function runHeartbeat(?int &$queries = null): string
    {
        $failures = (int) ($this->job()['failures'] ?? 0);
        $runOne = new \ReflectionMethod(Scheduler::class, 'runOne');
        $before = $this->db()->queryCount;
        $result = (string) $runOne->invoke(null, $this->app, 'heartbeat', Scheduler::jobs()['heartbeat'][3], 'cron', $failures);
        $queries = $this->db()->queryCount - $before;

        return $result;
    }

    /** Shifts stored timestamps backward by $seconds to simulate elapsed time. */
    private function advanceTime(int $seconds): void
    {
        if ($this->job() !== []) {
            $this->db()->run("UPDATE {jobs} SET last_run = ? WHERE name = 'heartbeat'", [date('Y-m-d H:i:s', time() - $seconds)]);
        }
        $state = Link::backoff($this->settings);
        if ($state['wait'] > 0) {
            $state['wait'] = max(0, $state['wait'] - $seconds);
            $this->settings->set('fleet_backoff', (string) json_encode($state));
        }
    }

    /** @return array<string, mixed> */
    private function job(): array
    {
        return $this->db()->one("SELECT * FROM {jobs} WHERE name = 'heartbeat'") ?? [];
    }

    public function testThreeConsecutive404sTriggerAlertAndPauseWhilePreservingFailureState(): void
    {
        Http::$transport = function (): array {
            $this->httpCalls++;

            return [404, '{"error":"unknown site"}', ''];
        };

        // Attempt 1 (first 404): normal failure, next try on normal 1h schedule
        $r1 = $this->runHeartbeat();
        $this->assertStringStartsWith('error: The console does not know this site any more', $r1);
        $this->assertSame(1, $this->httpCalls);
        $this->assertSame(1, (int) $this->job()['failures']);
        $b1 = Link::backoff($this->settings);
        $this->assertSame([1, 1, 0, false], [$b1['failures'], $b1['unknown'], $b1['wait'], $b1['paused']]);

        // Attempt 2 (1h later, 2nd consecutive 404): backs off 6h
        $this->advanceTime(3600);
        $r2 = $this->runHeartbeat();
        $this->assertStringStartsWith('error:', $r2);
        $this->assertSame(2, $this->httpCalls);
        $this->assertSame(2, (int) $this->job()['failures']);
        $b2 = Link::backoff($this->settings);
        $this->assertSame([2, 2, false], [$b2['failures'], $b2['unknown'], $b2['paused']]);
        $this->assertGreaterThan(time() + 21000, $b2['wait']);

        // During the 6h cooldown: scheduled ticks return WAITING, do zero HTTP/Audit work, preserve failures & last_error
        $lastError2 = (string) $this->job()['last_error'];
        for ($h = 1; $h <= 5; $h++) {
            $this->advanceTime(3600);
            $this->assertSame(Scheduler::WAITING, $this->runHeartbeat($queries));
            $this->assertSame(2, $this->httpCalls, 'no outbound HTTP call during 6h backoff');
            $this->assertSame(0, $queries, 'zero DB queries (no Audit::run / Health::checks) while waiting');
            $this->assertSame(2, (int) $this->job()['failures'], 'tl_jobs.failures is preserved while waiting');
            $this->assertSame($lastError2, (string) $this->job()['last_error'], 'tl_jobs.last_error is preserved while waiting');
        }
        $this->assertSame(0, (int) $this->db()->value("SELECT COUNT(*) FROM {events} WHERE type = 'task.failed'"));

        // Attempt 3 (at +6h, 3rd consecutive 404): records task.failed alert and pauses
        $this->advanceTime(3600);
        $r3 = $this->runHeartbeat();
        $this->assertStringStartsWith('error:', $r3);
        $this->assertSame(3, $this->httpCalls);
        $this->assertSame(3, (int) $this->job()['failures']);
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {events} WHERE type = 'task.failed'"), '3rd failure fires task.failed alert');
        $this->assertTrue(Link::backoff($this->settings)['paused']);
        $this->assertTrue(Link::isPaired($this->settings), 'site is never unpaired automatically on 404');
        $this->assertSame('The console does not know this site any more – pair it again.', $this->settings->get('fleet_last_error'));

        // Subsequent ticks (even days later): WAITING, 0 HTTP calls, 0 DB queries, state preserved
        $lastError3 = (string) $this->job()['last_error'];
        for ($tick = 0; $tick < 5; $tick++) {
            $this->advanceTime(86400);
            $this->assertSame(Scheduler::WAITING, $this->runHeartbeat($queries));
            $this->assertSame(3, $this->httpCalls, 'no outbound HTTP call once paused');
            $this->assertSame(0, $queries, 'zero DB queries once paused');
            $this->assertSame(3, (int) $this->job()['failures']);
            $this->assertSame($lastError3, (string) $this->job()['last_error']);
            $this->assertTrue(Link::isPaired($this->settings));
        }
    }

    public function testThreeConsecutive410sTriggerAlertAndPause(): void
    {
        Http::$transport = function (): array {
            $this->httpCalls++;

            return [410, '{"error":"gone"}', ''];
        };

        $this->runHeartbeat(); // 1st 410
        $this->advanceTime(3600);
        $this->runHeartbeat(); // 2nd 410 -> 6h cooldown
        $this->advanceTime(21600);
        $this->runHeartbeat(); // 3rd 410 -> alert + pause

        $this->assertSame(3, $this->httpCalls);
        $this->assertSame(3, (int) $this->job()['failures']);
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {events} WHERE type = 'task.failed'"));
        $this->assertTrue(Link::backoff($this->settings)['paused']);
        $this->assertSame(Scheduler::WAITING, $this->runHeartbeat());
        $this->assertSame(3, $this->httpCalls);
    }

    public function testForceSendPairAndUnpairResetBackoffAndPause(): void
    {
        // Put the site into paused state
        $this->settings->set('fleet_backoff', (string) json_encode(['failures' => 3, 'unknown' => 3, 'wait' => 0, 'paused' => true]));
        $this->settings->set('fleet_last_error', 'The console does not know this site any more – pair it again.');

        // 1. Force send while paused, still getting 404: bypasses pause and re-evaluates fresh (attempt 1, unpaused)
        Http::$transport = function (): array {
            $this->httpCalls++;

            return [404, '{"error":"still unknown"}', ''];
        };
        try {
            Link::send($this->app, force: true);
            $this->fail('force send with 404 still throws');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('HTTP 404', $e->getMessage());
        }
        $this->assertSame(1, $this->httpCalls, 'force: true bypassed pause');
        $afterFailedForce = Link::backoff($this->settings);
        $this->assertSame([1, 1, 0, false], [$afterFailedForce['failures'], $afterFailedForce['unknown'], $afterFailedForce['wait'], $afterFailedForce['paused']]);

        // 2. Put back in paused state; force send succeeds -> clears backoff and error
        $this->settings->set('fleet_backoff', (string) json_encode(['failures' => 3, 'unknown' => 3, 'wait' => 0, 'paused' => true]));
        Http::$transport = function (): array {
            $this->httpCalls++;

            return $this->signedAnswer(['ok' => true]);
        };
        $this->assertSame('sent', Link::send($this->app, force: true));
        $this->assertSame(2, $this->httpCalls);
        $this->assertSame('', $this->settings->get('fleet_backoff'));
        $this->assertSame('', $this->settings->get('fleet_last_error'));

        // 3. Put back in paused state; Link::pair() clears backoff immediately and sends initial heartbeat
        $this->settings->set('fleet_backoff', (string) json_encode(['failures' => 3, 'unknown' => 3, 'wait' => 0, 'paused' => true]));
        $this->settings->set('fleet_last_error', 'The console does not know this site any more – pair it again.');
        $pairKey = Link::makeKey('https://console.example', str_repeat('ab', 16), $this->consolePublic, 'Console');
        Http::$transport = function (string $url): array {
            $this->httpCalls++;
            if (str_ends_with($url, '/fleet/pair')) {
                return $this->signedAnswer(['site_id' => '22222222-2222-4222-8222-222222222222', 'console_name' => 'Console']);
            }

            return $this->signedAnswer(['ok' => true]);
        };
        Link::pair($this->app, $pairKey);
        $this->assertSame(4, $this->httpCalls, 'pair() posted /fleet/pair and sent initial heartbeat');
        $this->assertSame('', $this->settings->get('fleet_backoff'));
        $this->assertSame('', $this->settings->get('fleet_last_error'));

        // 4. Put back in paused state; Link::unpair() clears backoff along with pairing
        $this->settings->set('fleet_backoff', (string) json_encode(['failures' => 3, 'unknown' => 3, 'wait' => 0, 'paused' => true]));
        Http::$transport = fn (): array => [200, '{"ok":true}', ''];
        Link::unpair($this->app);
        $this->assertFalse(Link::isPaired($this->settings));
        $this->assertSame('', $this->settings->get('fleet_backoff'));
        $this->assertSame('', $this->settings->get('fleet_last_error'));
    }

    public function testSingleTransient404FollowedBy200ClearsBackoffAndStaysPaired(): void
    {
        $responses = [
            [404, '{"error":"temporary miss"}', ''],
            $this->signedAnswer(['ok' => true]),
        ];
        Http::$transport = function () use (&$responses): array {
            $this->httpCalls++;

            return array_shift($responses);
        };

        $this->assertStringStartsWith('error:', $this->runHeartbeat());
        $this->assertSame(1, (int) $this->job()['failures']);
        $this->assertSame(1, Link::backoff($this->settings)['unknown']);
        $this->assertTrue(Link::isPaired($this->settings));

        $this->advanceTime(3600);
        $this->assertSame('sent', $this->runHeartbeat());
        $this->assertSame(2, $this->httpCalls);
        $this->assertSame(0, (int) $this->job()['failures']);
        $this->assertSame('', (string) $this->job()['last_error']);
        $this->assertSame('', $this->settings->get('fleet_backoff'));
        $this->assertSame('', $this->settings->get('fleet_last_error'));
        $this->assertTrue(Link::isPaired($this->settings));
    }

    public function testTransient5xxBacksOffWithoutPausingAndRecovers(): void
    {
        $status = 503;
        Http::$transport = function () use (&$status): array {
            $this->httpCalls++;

            return $status === 200 ? $this->signedAnswer(['ok' => true]) : [$status, 'Service Unavailable', ''];
        };

        // First 3 failures run on normal 1h schedule, firing task.failed on the 3rd and setting a 2h cooldown
        $this->runHeartbeat();
        $this->advanceTime(3600);
        $this->runHeartbeat();
        $this->advanceTime(3600);
        $this->runHeartbeat();

        $this->assertSame(3, $this->httpCalls);
        $this->assertSame(3, (int) $this->job()['failures']);
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {events} WHERE type = 'task.failed'"));
        $b3 = Link::backoff($this->settings);
        $this->assertFalse($b3['paused']);
        $this->assertSame(0, $b3['unknown']);
        $this->assertGreaterThan(time() + 7000, $b3['wait']);

        // 1 hour later: still inside 2h cooldown -> WAITING, 0 HTTP calls, failures preserved
        $this->advanceTime(3600);
        $this->assertSame(Scheduler::WAITING, $this->runHeartbeat());
        $this->assertSame(3, $this->httpCalls);
        $this->assertSame(3, (int) $this->job()['failures']);

        // Another hour later (2h total): console is back with 200 -> recovers cleanly
        $status = 200;
        $this->advanceTime(3600);
        $this->assertSame('sent', $this->runHeartbeat());
        $this->assertSame(4, $this->httpCalls);
        $this->assertSame(0, (int) $this->job()['failures']);
        $this->assertSame('', $this->settings->get('fleet_backoff'));
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {events} WHERE type = 'task.recovered'"));
    }
}
