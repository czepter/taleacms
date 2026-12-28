<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Connectors;
use Talea\Core\Mailing;
use Talea\Core\Notifications;
use Talea\Core\Request;
use Talea\Core\Scheduler;
use Talea\Core\Webhook;
use Talea\Tests\Support\DatabaseTestCase;

#[CoversClass(Scheduler::class)]
#[CoversClass(Notifications::class)]
#[CoversClass(Webhook::class)]
#[CoversClass(Connectors::class)]
#[CoversClass(Antispam::class)]
final class SchedulerGatingAndCleanupTest extends DatabaseTestCase
{
    private function app(): App
    {
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return $app;
    }

    public function testCleanupOnCronRespectsDailyGateAndPrunesWebhooksAndConnectorsOncePerDay(): void
    {
        $app = $this->app();
        $db = $this->db();
        $settings = $app->settings();

        $settings->set('data_cleanup', '0');
        $settings->set('data_cleanup_started', '0');
        $db->run('DELETE FROM {webhook_deliveries}');
        $db->run('DELETE FROM {connector_queue}');
        $db->run('DELETE FROM {subscribers}');

        $oldDate = date('Y-m-d H:i:s', time() - 35 * 86400);
        $recentDate = date('Y-m-d H:i:s', time() - 5 * 86400);

        $db->insert('webhook_deliveries', ['event' => 'enquiry_received', 'url' => 'https://hook.example.test/old', 'body' => null, 'created' => $oldDate, 'next_attempt' => null]);
        $db->insert('webhook_deliveries', ['event' => 'enquiry_received', 'url' => 'https://hook.example.test/new', 'body' => null, 'created' => $recentDate, 'next_attempt' => null]);
        $db->insert('connector_queue', ['action' => 'sheets.append', 'payload' => null, 'created_at' => $oldDate, 'next_attempt' => null]);
        $db->insert('connector_queue', ['action' => 'sheets.append', 'payload' => null, 'created_at' => $recentDate, 'next_attempt' => null]);
        $db->insert('subscribers', ['email' => 'stale@example.test', 'token' => bin2hex(random_bytes(16)), 'status' => 0, 'created_at' => $oldDate]);

        // First cron cleanup run: daily window is due -> purges personal data and prunes 30-day queues.
        $first = Scheduler::jobs()['cleanup'][3]($app, 'cron');
        $this->assertSame('ok', $first);
        $this->assertGreaterThan(time() - 60, $settings->int('data_cleanup'));
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {webhook_deliveries}'), 'old webhook delivery pruned, recent kept');
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {connector_queue}'), 'old connector delivery pruned, recent kept');
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {subscribers}'), 'old unconfirmed subscriber purged');

        // Insert another old row in each table; a subsequent cron cleanup run within 24h must skip the daily deletes completely.
        $db->insert('webhook_deliveries', ['event' => 'enquiry_received', 'url' => 'https://hook.example.test/old2', 'body' => null, 'created' => $oldDate, 'next_attempt' => null]);
        $db->insert('connector_queue', ['action' => 'sheets.append', 'payload' => null, 'created_at' => $oldDate, 'next_attempt' => null]);
        $db->insert('subscribers', ['email' => 'stale2@example.test', 'token' => bin2hex(random_bytes(16)), 'status' => 0, 'created_at' => $oldDate]);

        $queriesBefore = $db->queryCount;
        $second = Scheduler::jobs()['cleanup'][3]($app, 'cron');
        $queriesAfter = $db->queryCount;

        $this->assertSame('ok', $second);
        $this->assertSame(0, $queriesAfter - $queriesBefore, 'subsequent cron cleanup within 24h executes zero DB queries');
        $this->assertSame(2, (int) $db->value('SELECT COUNT(*) FROM {webhook_deliveries}'), 'daily webhook prune did not re-run within 24h');
        $this->assertSame(2, (int) $db->value('SELECT COUNT(*) FROM {connector_queue}'), 'daily connector prune did not re-run within 24h');
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {subscribers}'), 'daily personal-data purge did not re-run within 24h');
    }

    public function testWebhookAndConnectorProcessQueueRunNoRetentionDeletes(): void
    {
        $app = $this->app();
        $db = $this->db();
        $db->run('DELETE FROM {webhook_deliveries}');
        $db->run('DELETE FROM {connector_queue}');

        $oldDate = date('Y-m-d H:i:s', time() - 40 * 86400);
        $db->insert('webhook_deliveries', ['event' => 'enquiry_received', 'url' => 'https://hook.example.test/old', 'body' => null, 'created' => $oldDate, 'next_attempt' => null]);
        $db->insert('connector_queue', ['action' => 'sheets.append', 'payload' => null, 'created_at' => $oldDate, 'next_attempt' => null]);

        // Run 40 iterations of each poller: neither executes probabilistic DELETEs anymore.
        $qBefore = $db->queryCount;
        for ($i = 0; $i < 40; $i++) {
            $this->assertSame(0, Webhook::processQueue($app->settings()));
            $this->assertSame('delivered 0', Connectors::processQueue($app));
        }
        $this->assertSame(80, $db->queryCount - $qBefore, 'each empty poller executes exactly one SELECT and zero DELETEs');
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {webhook_deliveries}'));
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {connector_queue}'));

        // Explicit prune() methods delete the >30d rows.
        $this->assertSame(1, Webhook::prune($db));
        $this->assertSame(1, Connectors::prune($db));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {webhook_deliveries}'));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {connector_queue}'));
    }

    public function testAntispamPruneDeletesRowsOlderThanOneDayAndRunsInDailyCleanup(): void
    {
        $app = $this->app();
        $db = $this->db();
        $settings = $app->settings();

        $db->run('DELETE FROM {ip_checks}');
        $twoDaysAgo = date('Y-m-d H:i:s', time() - 2 * 86400);
        $oneHourAgo = date('Y-m-d H:i:s', time() - 3600);

        $db->insert('ip_checks', ['ip' => Antispam::hash('198.51.100.1'), 'type' => 'login', 'target' => 0, 'checked_at' => $twoDaysAgo]);
        $db->insert('ip_checks', ['ip' => Antispam::hash('198.51.100.2'), 'type' => 'login', 'target' => 0, 'checked_at' => $oneHourAgo]);

        $this->assertSame(1, Antispam::prune($db), 'Antispam::prune() removes only rows older than 1 day');
        $this->assertSame(
            [Antispam::hash('198.51.100.2')],
            array_column($db->all('SELECT ip FROM {ip_checks}'), 'ip'),
            '2-day-old ip_checks row is deleted while 1-hour-old row survives',
        );

        // Verify daily cleanup invokes Antispam::prune() deterministically without any Antispam::write() calls.
        $settings->set('data_cleanup', '0');
        $settings->set('data_cleanup_started', '0');
        $db->insert('ip_checks', ['ip' => Antispam::hash('198.51.100.3'), 'type' => 'mcp', 'target' => 0, 'checked_at' => $twoDaysAgo]);

        $this->assertSame('ok', Scheduler::jobs()['cleanup'][3]($app, 'cron'));
        $this->assertSame(
            [Antispam::hash('198.51.100.2')],
            array_column($db->all('SELECT ip FROM {ip_checks}'), 'ip'),
            'daily cleanup prunes >1-day ip_checks rows and keeps 1-hour-old rows',
        );
    }

    public function testVisitorCleanupDefersDailyDeletesWhenCronIsActiveAndRunsThemWhenCronIsInactive(): void
    {
        $app = $this->app();
        $db = $this->db();
        $settings = $app->settings();

        $oldDate = date('Y-m-d H:i:s', time() - 40 * 86400);
        $db->run('DELETE FROM {subscribers}');
        $db->run('DELETE FROM {webhook_deliveries}');
        $db->run("DELETE FROM {jobs} WHERE name = 'cleanup'");
        $db->insert('subscribers', ['email' => 'defer@example.test', 'token' => bin2hex(random_bytes(16)), 'status' => 0, 'created_at' => $oldDate]);
        $db->insert('webhook_deliveries', ['event' => 'enquiry_received', 'url' => 'https://hook.example.test/defer', 'body' => null, 'created' => $oldDate, 'next_attempt' => null]);

        $settings->set('data_cleanup', '0');
        $settings->set('data_cleanup_started', '0');
        $settings->set('tasks_last_run', (string) (time() - 300)); // cron ran 5 minutes ago

        $limitsDir = TALEA_ROOT . '/storage/cache/limits';
        @mkdir($limitsDir, 0775, true);
        $counterFile = $limitsDir . '/view-defer-' . bin2hex(random_bytes(6));
        file_put_contents($counterFile, '.');
        touch($counterFile, time() - 180);

        try {
            // Visitor request while cron is active: cleans up counters, defers heavy daily DB deletes to cron, returns WAITING.
            $visitResult = Scheduler::jobs()['cleanup'][3]($app, 'visit');
            $this->assertSame(Scheduler::WAITING, $visitResult);
            $this->assertFileDoesNotExist($counterFile, 'visitor cleanup still removes expired counter files while deferring DB deletes');
            $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {subscribers}'), 'daily personal-data purge deferred when cron is active');
            $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {webhook_deliveries}'), 'daily retention prunes deferred when cron is active');
            $this->assertSame(0, $settings->int('data_cleanup'));
            $this->assertSame(0, $settings->int('data_cleanup_started'));

            // Cron request runs the deferred daily purge and prunes.
            $cronResult = Scheduler::jobs()['cleanup'][3]($app, 'cron');
            $this->assertSame('ok', $cronResult);
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {subscribers}'));
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {webhook_deliveries}'));
            $this->assertGreaterThan(time() - 60, $settings->int('data_cleanup'));

            // Once daily cleanup is fresh, a visitor request runs counters and returns ok (stamping last_run).
            $this->assertSame('ok', Scheduler::jobs()['cleanup'][3]($app, 'visit'));

            // When cron is stale (> Mailing::CRON_MINUTES), a visitor request runs daily cleanup itself.
            $settings->set('data_cleanup', '0');
            $settings->set('data_cleanup_started', '0');
            $settings->set('tasks_last_run', (string) (time() - (Mailing::CRON_MINUTES + 5) * 60));
            $db->insert('subscribers', ['email' => 'stale-cron@example.test', 'token' => bin2hex(random_bytes(16)), 'status' => 0, 'created_at' => $oldDate]);

            $this->assertSame('ok', Scheduler::jobs()['cleanup'][3]($app, 'visit'));
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {subscribers}'), 'visitor runs daily cleanup when cron is stale');
            $this->assertGreaterThan(time() - 60, $settings->int('data_cleanup'));

            // When cron has never been set up (tasks_last_run = 0), a visitor request also runs daily cleanup.
            $settings->set('data_cleanup', '0');
            $settings->set('data_cleanup_started', '0');
            $settings->set('tasks_last_run', '0');
            $db->insert('subscribers', ['email' => 'no-cron@example.test', 'token' => bin2hex(random_bytes(16)), 'status' => 0, 'created_at' => $oldDate]);

            $this->assertSame('ok', Scheduler::jobs()['cleanup'][3]($app, 'visit'));
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {subscribers}'), 'visitor runs daily cleanup when cron is unset');
        } finally {
            @unlink($counterFile);
        }
    }
}
