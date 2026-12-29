<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Connectors\Google;
use Talea\Core\App;
use Talea\Core\Backup;
use Talea\Core\Connectors;
use Talea\Core\Extensions;
use Talea\Core\GoogleBusiness;
use Talea\Core\Links;
use Talea\Core\MonthlyReport;
use Talea\Core\Newsletter;
use Talea\Core\ReportArchive;
use Talea\Core\Request;
use Talea\Core\Scheduler;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies the no-op fast paths of the background jobs while preserving retention, failure recovery,
 * and cache invalidation semantics across Newsletter, ReportArchive, GoogleBusiness, Backup, and Links.
 */
#[CoversClass(Newsletter::class)]
#[CoversClass(ReportArchive::class)]
#[CoversClass(GoogleBusiness::class)]
#[CoversClass(Backup::class)]
#[CoversClass(Links::class)]
#[CoversClass(Scheduler::class)]
final class CronNoopJobsTest extends DatabaseTestCase
{
    /** @var list<resource> */
    private array $processes = [];

    /** @var list<string> */
    private array $tempDirs = [];

    private ?string $cachePrefix = null;

    protected function tearDown(): void
    {
        foreach (array_reverse($this->processes) as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        $this->processes = [];
        putenv('TALEA_CONNECTORS_FAKE');
        if ($this->cachePrefix !== null) {
            Cache::useSite($this->cachePrefix);
            $folder = Cache::folder();
            Cache::useSite(null);
            foreach (glob($folder . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($folder);
            $this->cachePrefix = null;
        }
        foreach ($this->tempDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        $this->tempDirs = [];
        parent::tearDown();
    }

    private function app(): App
    {
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return $app;
    }

    public function testNewsletterProcessQueueSkipsSettingsReloadWhenEmpty(): void
    {
        $app = $this->app();
        $app->settings()->set('newsletter_previous', '');
        $app->settings()->get('site_name'); // already loaded for this request
        $this->db()->run('DELETE FROM {subscription_queue}');

        $before = $this->db()->queryCount;
        $processed = Newsletter::processQueue($app);
        $queries = $this->db()->queryCount - $before;

        $this->assertSame(0, $processed);
        $this->assertSame(1, $queries, 'only the queue lookup runs; no {settings} reload on an empty queue');
    }

    public function testNewsletterProcessQueueStillForgetsAbandonedPreviousConnectionWhenQueueHasNoDueTasks(): void
    {
        $app = $this->app();
        $this->db()->run('DELETE FROM {subscription_queue}');
        $this->db()->run("DELETE FROM {events} WHERE type = 'newsletter.removals_dropped'");

        $old = [
            1 => [
                'service' => 'webhook',
                'key' => '',
                'list' => '',
                'webhook' => 'https://old.example.test/hook',
                'given_up_at' => date('Y-m-d H:i:s', time() - 31 * 86400),
            ],
        ];
        $app->settings()->set('newsletter_previous', (string) json_encode($old, JSON_FORCE_OBJECT));
        // A given-up removal has next_attempt_at = NULL, so processQueue() sees $tasks === [].
        $this->db()->insert('subscription_queue', [
            'email' => 'abandoned@example.test',
            'action' => 'remove:1',
            'attempts' => 5,
            'error' => 'HTTP 500',
            'next_attempt_at' => null,
            'created_at' => date('Y-m-d H:i:s', time() - 35 * 86400),
        ]);

        $processed = Newsletter::processQueue($app);

        $this->assertSame(0, $processed);
        $this->assertSame(0, (int) $this->db()->value("SELECT COUNT(*) FROM {subscription_queue} WHERE action = 'remove:1'"), 'given-up removals older than 30 days are still pruned');
        $this->assertSame('', $app->settings()->get('newsletter_previous'), 'the old connection is forgotten once its given-up removals are pruned');
        $this->assertSame(1, (int) $this->db()->value("SELECT COUNT(*) FROM {events} WHERE type = 'newsletter.removals_dropped'"));
    }

    public function testReportArchiveSkipsBlobDecodeAndPruneWhenPreviousMonthAlreadyStored(): void
    {
        $app = $this->app();
        $db = $this->db();
        $db->run('DELETE FROM {monthly_reports}');
        $db->update('sites', ['created_at' => '2020-01-01 00:00:00'], ['site_id' => 1]);

        $now = new \DateTimeImmutable();
        $prev = MonthlyReport::previousMonth($now)->format('Y-m');
        $expired = ReportArchive::oldestKept($now->modify('-2 months'));

        // Seed an expired report so we can observe when prune() actually runs.
        $db->insert('monthly_reports', [
            'month' => $expired,
            'created_at' => date('Y-m-d H:i:s'),
            'data' => '{"month":"' . $expired . '"}',
        ]);

        // First run: previous month is missing -> stores it and prunes the expired row.
        $first = ReportArchive::runIfDue($app);
        $this->assertSame('stored ' . $prev . ', removed 1', $first);
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {monthly_reports} WHERE month = ?', [$prev]));
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {monthly_reports} WHERE month = ?', [$expired]));

        // Insert another expired row manually; the subsequent hourly no-op run must not execute DELETE.
        $db->insert('monthly_reports', [
            'month' => $expired,
            'created_at' => date('Y-m-d H:i:s'),
            'data' => '{"month":"' . $expired . '"}',
        ]);

        $before = $db->queryCount;
        $second = ReportArchive::runIfDue($app);
        $queries = $db->queryCount - $before;

        $this->assertSame('stored already', $second);
        $this->assertSame(1, $queries, 'only SELECT 1 FROM {monthly_reports} WHERE month = ? LIMIT 1 runs');
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {monthly_reports} WHERE month = ?', [$expired]), 'prune() only runs when a new month is stored');
    }

    public function testGoogleBusinessSkipsUnchangedHoursAndCacheClearAndRetriesFailedHoursDelivery(): void
    {
        $dir = sys_get_temp_dir() . '/talea-gbp-noop-' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        $this->tempDirs[] = $dir;

        file_put_contents($dir . '/state.json', (string) json_encode([
            'fail_patch' => true,
            'rating' => 4.8,
            'total' => 1,
            'reviews' => [[
                'reviewId' => 'rev-1',
                'starRating' => 'FIVE',
                'comment' => 'Great work',
                'createTime' => '2026-06-01T10:00:00Z',
                'reviewer' => ['displayName' => 'Alice'],
            ]],
        ]));
        file_put_contents($dir . '/router.php', <<<'PHP'
<?php
$state = json_decode((string) file_get_contents(__DIR__ . '/state.json'), true);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
file_put_contents(__DIR__ . '/calls.log', $method . ' ' . $uri . "\n", FILE_APPEND);
header('Content-Type: application/json');
if (str_contains($uri, '/reviews')) {
    echo json_encode([
        'reviews' => $state['reviews'],
        'averageRating' => $state['rating'],
        'totalReviewCount' => $state['total'],
    ]);
    return true;
}
if ($method === 'PATCH' && !empty($state['fail_patch'])) {
    http_response_code(503);
    echo json_encode(['error' => ['message' => 'Temporarily unavailable']]);
    return true;
}
echo json_encode(['name' => 'locations/loc-1']);
return true;
PHP);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $addr = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $process = proc_open([PHP_BINARY, '-S', $addr, $dir . '/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->processes[] = $process;
        for ($i = 0; $i < 100 && @stream_socket_client('tcp://' . $addr) === false; $i++) {
            usleep(30_000);
        }
        putenv('TALEA_CONNECTORS_FAKE=http://' . $addr);

        $this->cachePrefix = 'gbp_noop_' . bin2hex(random_bytes(4)) . '_';
        Cache::useSite($this->cachePrefix);
        Cache::clear();

        $app = $this->app();
        $db = $this->db();
        $app->settings()->set('company_hours', 'Mon-Fri 09:00-17:00');
        $app->settings()->set('google_hours_hash', '');
        $db->run('DELETE FROM {google_reviews}');
        $db->run('DELETE FROM {connector_queue}');
        $db->run("DELETE FROM {connectors} WHERE service = 'google'");
        $db->insert('connectors', [
            'service' => Google::KEY,
            'client_id' => 'client-id',
            'secret' => Connectors::encrypt($app->settings(), 'client-secret'),
            'access_token' => Connectors::encrypt($app->settings(), 'access-token'),
            'refresh_token' => Connectors::encrypt($app->settings(), 'refresh-token'),
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'connected_at' => date('Y-m-d H:i:s'),
            'config' => (string) json_encode(['location' => 'accounts/acc-1/locations/loc-1']),
        ]);

        // 1. First run queues hours and pulls reviews (clearing page cache).
        $gen0 = (string) @file_get_contents(Cache::folder() . '/generation');
        $run1 = GoogleBusiness::run($app);
        $this->assertSame('hours queued, reviews 1', $run1);
        $gen1 = (string) @file_get_contents(Cache::folder() . '/generation');
        $this->assertNotSame($gen0, $gen1, 'initial review pull clears the page cache');

        // 2. Delivery fails (503): google_hours_hash must NOT be stored so a later run re-queues hours.
        Connectors::processQueue($app);
        $this->assertSame('', $app->settings()->get('google_hours_hash'), 'failed delivery does not record hours hash');

        // Simulate the failed queue item giving up (next_attempt = NULL), then run() again: must re-queue!
        $db->run("UPDATE {connector_queue} SET next_attempt = NULL WHERE action = 'gbp.hours'");
        $state = json_decode((string) file_get_contents($dir . '/state.json'), true);
        $state['fail_patch'] = false;
        file_put_contents($dir . '/state.json', (string) json_encode($state));

        $app->settings()->set('google_reviews_synced', '2020-01-01 00:00:00');
        $run2 = GoogleBusiness::run($app);
        $this->assertSame('hours queued, reviews 1', $run2, 're-queues hours after prior delivery failed');
        $this->assertNotSame('2020-01-01 00:00:00', $app->settings()->get('google_reviews_synced'), 'google_reviews_synced is still updated');
        $gen2 = (string) @file_get_contents(Cache::folder() . '/generation');
        $this->assertSame($gen1, $gen2, 'unchanged reviews and rating do not clear the page cache');

        // 3. Now delivery succeeds -> google_hours_hash is stored.
        Connectors::processQueue($app);
        $storedHash = $app->settings()->get('google_hours_hash');
        $this->assertNotSame('', $storedHash, 'successful delivery records the hours hash');

        // 4. Steady-state daily run: hours unchanged, reviews unchanged -> 0 queued hours, 0 PATCH calls, 0 cache clears.
        @unlink($dir . '/calls.log');
        $queueBefore = (int) $db->value("SELECT COUNT(*) FROM {connector_queue} WHERE action = 'gbp.hours'");
        $app->settings()->set('google_reviews_synced', '2020-01-02 00:00:00');
        $run3 = GoogleBusiness::run($app);
        $this->assertSame('hours unchanged, reviews 1', $run3);
        $this->assertSame($queueBefore, (int) $db->value("SELECT COUNT(*) FROM {connector_queue} WHERE action = 'gbp.hours'"));
        $this->assertNotSame('2020-01-02 00:00:00', $app->settings()->get('google_reviews_synced'));
        $this->assertSame($gen2, (string) @file_get_contents(Cache::folder() . '/generation'), 'steady-state pull does not clear the page cache');
        $calls = (string) @file_get_contents($dir . '/calls.log');
        $this->assertStringNotContainsString('PATCH ', $calls);

        // 5. Changing hours invalidates hash and re-queues gbp.hours; changing a review clears cache.
        $app->settings()->set('company_hours', 'Mon-Fri 08:00-18:00');
        $state['reviews'][0]['reviewReply'] = ['comment' => 'Thank you!', 'updateTime' => '2026-06-02T12:00:00Z'];
        file_put_contents($dir . '/state.json', (string) json_encode($state));

        $run4 = GoogleBusiness::run($app);
        $this->assertSame('hours queued, reviews 1', $run4);
        $this->assertSame($queueBefore + 1, (int) $db->value("SELECT COUNT(*) FROM {connector_queue} WHERE action = 'gbp.hours'"));
        $gen4 = (string) @file_get_contents(Cache::folder() . '/generation');
        $this->assertNotSame($gen2, $gen4, 'adding a reply clears the page cache');

        // 6. Changing rating alone also clears cache.
        $state['rating'] = 4.9;
        file_put_contents($dir . '/state.json', (string) json_encode($state));
        $this->assertNull(GoogleBusiness::pullReviews($app));
        $gen5 = (string) @file_get_contents(Cache::folder() . '/generation');
        $this->assertNotSame($gen4, $gen5, 'changed rating clears the page cache');

        // 7. Disconnect clears google_hours_hash too.
        GoogleBusiness::forget($app);
        $this->assertSame('', $app->settings()->get('google_hours_hash'));
    }

    public function testBackupJobIsHourlyUngatedAndNonDetachedVisitLeavesItDueForCron(): void
    {
        $app = $this->app();
        $this->assertSame(3600, Scheduler::JOBS['backup'][0], 'backup job runs hourly, not every minute');
        $app->settings()->set('auto_backups', '0');
        $this->assertTrue(Scheduler::applies('backup', $app->settings()), 'backup job stays ungated so pruning still runs when auto_backups is off');

        $this->assertFalse(Scheduler::backupMayRun('visit'), 'CLI/non-detached visit must not run a backup');
        $this->assertSame(Scheduler::WAITING, Scheduler::jobs()['backup'][3]($app, 'visit'), 'non-detached visit returns WAITING so tl_jobs.last_run is not stamped');

        // Backup::prune() accepts a pre-listed array so createAutomatic() globs storage/backups/ only once.
        $folder = sys_get_temp_dir() . '/talea-backup-prune-' . bin2hex(random_bytes(4));
        mkdir($folder, 0775, true);
        $this->tempDirs[] = $folder;
        $fresh = 'talea-20261220-000000-auto-aaaaaaaa.sql.gz';
        $stale = 'talea-20260101-000000-auto-bbbbbbbb.sql.gz';
        file_put_contents($folder . '/' . $fresh, 'new');
        file_put_contents($folder . '/' . $stale, 'old');
        $now = time();
        touch($folder . '/' . $fresh, $now - 3600);
        touch($folder . '/' . $stale, $now - 45 * 86400);
        $listed = [
            ['file' => $fresh, 'size' => 3, 'time' => $now - 3600],
            ['file' => $stale, 'size' => 3, 'time' => $now - 45 * 86400],
        ];
        Backup::prune($folder, null, $listed);
        $this->assertFileExists($folder . '/' . $fresh);
        $this->assertFileDoesNotExist($folder . '/' . $stale);
    }

    public function testLinksJobRunsEveryFiveMinutesAndSkipsNewsWhenExtensionIsDisabled(): void
    {
        $this->assertSame(300, Scheduler::JOBS['links'][0], 'links job interval matches its 300s throttle');

        $app = $this->app();
        $db = $this->db();
        $app->settings()->set('link_check', '1');
        $app->settings()->set('link_check_time', '0');

        // Seed a never-checked visible news item, mark pages and collection items as already checked.
        $db->run('UPDATE {pages} SET links_checked = NOW()');
        $db->run('UPDATE {collection_items} SET links_checked = NOW()');
        $db->run('DELETE FROM {news}');
        $categoryId = (int) ($db->value('SELECT category_id FROM {categories} LIMIT 1') ?? 0);
        if ($categoryId === 0) {
            $categoryId = $db->insert('categories', ['name' => 'General', 'slug' => 'general-link-check', 'description' => '']);
        }
        $newsId = $db->insert('news', [
            'title' => 'Link check test news',
            'slug' => 'link-check-test-news',
            'intro' => '<p>Intro</p>',
            'text' => '<p>Body</p>',
            'category_id' => $categoryId,
            'published_at' => date('Y-m-d H:i:s', time() - 3600),
            'visible' => 1,
            'links_checked_at' => null,
        ]);

        // Disable the news extension: Links::runInBackground() must not query {news}, must leave the news row untouched,
        // and must not write link_check_time when nothing is due.
        Extensions::save($app->settings(), array_values(array_diff(Extensions::enabled($app->settings()), ['news'])));

        $before = $db->queryCount;
        Links::runInBackground($app);
        $queries = $db->queryCount - $before;

        $this->assertSame(2, $queries, 'only {pages} and {collection_items} are queried when news is disabled and nothing is due');
        $this->assertNull($db->value('SELECT links_checked_at FROM {news} WHERE news_id = ?', [$newsId]), 'news row was not checked while news extension is off');
        $this->assertSame('0', $app->settings()->get('link_check_time'), 'link_check_time is not written when no record was due');

        // Re-enable the news extension: the never-checked news row is now picked and stamped.
        Extensions::save($app->settings(), array_values(array_unique([...Extensions::enabled($app->settings()), 'news'])));
        Links::runInBackground($app);

        $this->assertNotNull($db->value('SELECT links_checked_at FROM {news} WHERE news_id = ?', [$newsId]), 'news row is checked once news extension is enabled');
        $this->assertNotSame('0', $app->settings()->get('link_check_time'));
    }
}
