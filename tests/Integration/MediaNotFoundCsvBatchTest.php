<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\Modules\Enquiries;
use Talea\Admin\Modules\Media;
use Talea\Admin\Modules\Subscribers;
use Talea\Core\AgentJournal;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Db;
use Talea\Core\LayoutQueue;
use Talea\Core\MediaUsage;
use Talea\Core\Migrator;
use Talea\Core\NotFound;
use Talea\Core\PgStatement;
use Talea\Core\Request;
use Talea\Core\Sites;
use Talea\Front\Forms;
use Talea\Front\Subscription;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies batched NotFound::ignore(), batched LayoutQueue::done(), single-query table listing in MediaUsage::scan(),
 * conditional correlated subquery in Media::load(), and keyset-chunked CSV exports in Enquiries & Subscribers.
 */
#[CoversClass(NotFound::class)]
#[CoversClass(LayoutQueue::class)]
#[CoversClass(MediaUsage::class)]
#[CoversClass(Media::class)]
#[CoversClass(Enquiries::class)]
#[CoversClass(Subscribers::class)]
final class MediaNotFoundCsvBatchTest extends DatabaseTestCase
{
    private static bool $extraSites = false;

    /** @var array<string, mixed>|null */
    private ?array $adminRow = null;

    protected function setUp(): void
    {
        if (!self::$extraSites) {
            try {
                $config = $this->dbConfig();
            } catch (\LogicException) {
                $config = null;
            }
            if ($config !== null) {
                Sites::add($this->db(), 'Second Site', 'second-site');
                Sites::add($this->db(), 'Third Site', 'third-site');
                Migrator::migrate($config);
                self::$extraSites = true;
            }
        }
        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('TALEA_MULTISITE=');
        Sites::forgetCurrent();
        $this->adminRow = null;
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$extraSites = false;
        parent::tearDownAfterClass();
    }

    /** @return array<string, mixed> */
    private function adminRow(): array
    {
        if ($this->adminRow !== null) {
            return $this->adminRow;
        }
        $db = $this->db();
        $id = $db->insert('users', [
            'username' => 'perf_batch_admin',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'name' => 'Perf Batch Admin',
            'admin' => 2,
        ]);

        return $this->adminRow = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    /** @param array<string, string> $get */
    private function app(array $get = []): App
    {
        $_SESSION = ['_csrf' => 'test-csrf-token'];
        $req = new Request($get, [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'SCRIPT_NAME' => '/admin.php', 'HTTP_HOST' => 'localhost']);
        $app = new App(['db' => $this->dbConfig()], $req);
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());
        (new \ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $this->adminRow());

        return $app;
    }

    /**
     * Records every SQL statement executed through the shared PDO during $fn.
     *
     * @template T
     * @param callable(): T $fn
     * @return array{0: T, 1: list<string>}
     */
    private function recordQueries(callable $fn): array
    {
        $pdo = $this->db()->pdo();
        $previous = $this->isPostgres() ? [PgStatement::class] : [PDOStatement::class];
        QuerySpyStatement::$queries = [];
        QuerySpyStatement::$normalizeBools = $this->isPostgres();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [QuerySpyStatement::class]);
        try {
            $result = $fn();

            return [$result, QuerySpyStatement::$queries];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previous);
        }
    }

    public function testNotFoundIgnoreBatchesAndChunksAtFiveHundred(): void
    {
        $db = $this->db();
        $app = $this->app();
        $now = date('Y-m-d H:i:s');

        // 500 unique paths (plus duplicates and leading/trailing slashes) must execute in 1 UPDATE query
        $fiveHundred = [];
        for ($i = 1; $i <= 500; $i++) {
            $path = 'old-a/item-' . $i;
            $db->insert('not_found', ['path' => $path, 'count' => 4, 'first_seen_at' => $now, 'last_seen_at' => $now, 'referrer' => '']);
            $fiveHundred[] = '/' . $path . '/';
        }
        $fiveHundred[] = 'old-a/item-1';
        $fiveHundred[] = '/old-a/item-500/';

        $before = $db->queryCount;
        $ignored = NotFound::ignore($app, $fiveHundred);
        $this->assertSame(500, $ignored);
        $this->assertSame(1, $db->queryCount - $before, '500 deduplicated paths run in 1 UPDATE');

        // >500 unique paths (620) must chunk into 2 UPDATE queries (500 + 120) and stay under SQLite's bind limit
        $more = [];
        for ($i = 1; $i <= 620; $i++) {
            $path = 'old-b/item-' . $i;
            $db->insert('not_found', ['path' => $path, 'count' => 4, 'first_seen_at' => $now, 'last_seen_at' => $now, 'referrer' => '']);
            $more[] = $path;
        }
        $more[] = 'old-a/item-1'; // already ignored, must not be double-counted
        $more[] = '/old-b/item-10/'; // duplicate

        $before = $db->queryCount;
        $ignoredMore = NotFound::ignore($app, $more);
        $this->assertSame(620, $ignoredMore);
        $this->assertSame(2, $db->queryCount - $before, '621 unique paths chunk into 2 UPDATE queries');
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {not_found} WHERE ignored_at IS NULL'));

        // Empty list runs 0 queries
        $before = $db->queryCount;
        $this->assertSame(0, NotFound::ignore($app, []));
        $this->assertSame(0, $db->queryCount - $before);
    }

    public function testLayoutQueueDoneBatchesInOneQueryAndChunksPastFiveHundred(): void
    {
        $db = $this->db();
        $ids = [];
        for ($i = 1; $i <= 50; $i++) {
            $ids[] = $db->insert('pages', [
                'title' => 'Queued ' . $i,
                'slug' => 'queued-' . $i,
                'description' => '',
                'text' => '',
                'layout_pending' => true,
                'import_source' => 'https://old.example/q-' . $i,
            ]);
        }
        $alreadyDone = $db->insert('pages', [
            'title' => 'Already Done',
            'slug' => 'already-done',
            'description' => '',
            'text' => '',
            'layout_pending' => false,
        ]);

        // Duplicate IDs + non-pending ID still update all 50 pending pages in 1 query
        $before = $db->queryCount;
        $ticked = LayoutQueue::done($db, [...$ids, $ids[0], $alreadyDone]);
        $this->assertSame(50, $ticked);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertSame(0, LayoutQueue::count($db));

        // >500 IDs (520) chunk cleanly into 2 UPDATE queries
        $manyIds = [];
        for ($i = 1; $i <= 520; $i++) {
            $manyIds[] = $i <= 10
                ? $db->insert('pages', [
                    'title' => 'Batch ' . $i,
                    'slug' => 'batch-' . $i,
                    'description' => '',
                    'text' => '',
                    'layout_pending' => true,
                ])
                : 900000 + $i;
        }
        $before = $db->queryCount;
        $this->assertSame(10, LayoutQueue::done($db, $manyIds));
        $this->assertSame(2, $db->queryCount - $before);

        // AgentJournal tracks batched LayoutQueue::done() rows
        $journalPage = $db->insert('pages', [
            'title' => 'Journaled',
            'slug' => 'journaled-layout',
            'description' => '',
            'text' => '',
            'layout_pending' => true,
        ]);
        $db->journal = AgentJournal::start($db, 'Claude', 'layout_queue', true);
        try {
            $this->assertSame(1, LayoutQueue::done($db, [$journalPage]));
        } finally {
            $db->journal = null;
        }
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {agent_journal} WHERE tbl = 'pages' AND tool = 'layout_queue'"));
    }

    public function testMediaUsageFindListsTablesOncePerSiteAndReturnsCompleteUsageMap(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $site2 = $db->forSite('tl2_');
        $site3 = $db->forSite('tl3_');
        $site2Id = (int) $db->value('SELECT site_id FROM {sites} WHERE prefix = ?', ['tl2_']);

        $f1 = $db->insert('media', ['image_path' => 'media/2026/10/ms-one.jpg', 'created_at' => $now]);
        $f2 = $db->insert('media', ['image_path' => 'media/2026/10/ms-two.jpg', 'created_at' => $now]);
        $f3 = $db->insert('media', ['image_path' => 'media/2026/10/ms-three.jpg', 'created_at' => $now]);
        $fComp = $db->insert('media', ['image_path' => 'media/2026/10/ms-comp2.jpg', 'created_at' => $now]);
        $unused = $db->insert('media', ['image_path' => 'media/2026/10/ms-unused.jpg', 'created_at' => $now]);

        $db->insert('pages', ['title' => 'Home One', 'slug' => 'ms-home-1', 'description' => '', 'text' => '<img src="/media/2026/10/ms-one.jpg">']);
        $site2->insert('pages', ['title' => 'Home Two', 'slug' => 'ms-home-2', 'description' => '', 'text' => '<img src="/media/2026/10/ms-two.jpg">']);
        $site3->insert('pages', ['title' => 'Home Three', 'slug' => 'ms-home-3', 'description' => '', 'text' => '<img src="/media/2026/10/ms-three.jpg">']);
        $db->insert('components', ['name' => 'Site Two Card', 'site_id' => $site2Id, 'properties' => (string) json_encode([['key' => 'img', 'default' => 'media/2026/10/ms-comp2.jpg']]), 'updated_at' => $now]);

        // Add an unprovisioned 4th site (no tl4_* tables yet): must be skipped without error using 1 catalogue query
        Sites::add($db, 'Unprovisioned', 'unprovisioned');

        putenv('TALEA_MULTISITE=1');
        [$used, $queries] = $this->recordQueries(fn (): array => MediaUsage::find($db));

        $this->assertSame(['page Home One'], $used[$f1] ?? []);
        $this->assertSame(['page Home Two (Second Site)'], $used[$f2] ?? []);
        $this->assertSame(['page Home Three (Third Site)'], $used[$f3] ?? []);
        $this->assertSame(['component Site Two Card (Second Site)'], $used[$fComp] ?? []);
        $this->assertArrayNotHasKey($unused, $used);

        $catalogueQueries = array_values(array_filter(
            $queries,
            static fn (string $sql): bool => stripos($sql, 'sqlite_master') !== false || stripos($sql, 'information_schema.tables') !== false,
        ));
        // 4 prefixes (tl_, tl2_, tl3_, tl4_) -> strictly 1 table-listing query per site prefix
        $this->assertCount(4, $catalogueQueries, 'Expected 1 table-listing query per site prefix, got: ' . implode(' | ', $catalogueQueries));
    }

    public function testMediaLoadSkipsCorrelatedSubqueryExceptForUnusedSort(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $catId = $db->insert('categories', ['name' => 'News', 'slug' => 'media-load-news', 'description' => '']);
        $news1 = $db->insert('news', ['title' => 'Story 1', 'slug' => 'story-1', 'intro' => '', 'text' => '', 'category_id' => $catId, 'published_at' => $now]);
        $news2 = $db->insert('news', ['title' => 'Story 2', 'slug' => 'story-2', 'intro' => '', 'text' => '', 'category_id' => $catId, 'published_at' => $now]);

        $mUnused = $db->insert('media', ['image_path' => 'media/2026/10/load-unused.jpg', 'name' => 'Alpha', 'created_at' => $now]);
        $mUsed = $db->insert('media', ['image_path' => 'media/2026/10/load-used.jpg', 'name' => 'Beta', 'created_at' => $now]);
        $db->insert('media_usage', ['media_id' => $mUsed, 'news_id' => $news1]);
        $db->insert('media_usage', ['media_id' => $mUsed, 'news_id' => $news2]);

        $loadMethod = new \ReflectionMethod(Media::class, 'load');
        $usagesProp = new \ReflectionProperty(Media::class, 'usages');

        // Default sort ('newest'): must NOT run the media_usage correlated subquery, yet still populates used_in & used_at
        $newestApp = $this->app(['module' => 'media', 'sort' => 'newest']);
        $newestMod = new Media(new AdminKernel($newestApp));
        $usagesProp->setValue($newestMod, [$mUsed => ['news item Story 1', 'news item Story 2']]);
        [$newestRows, $newestQueries] = $this->recordQueries(fn (): array => $loadMethod->invoke($newestMod, '1 = 1', [], 0, 40));

        $this->assertCount(1, $newestQueries);
        $this->assertStringNotContainsString('media_usage', $newestQueries[0]);
        $this->assertSame([$mUsed, $mUnused], array_map(intval(...), array_column($newestRows, 'media_id')));
        $this->assertSame(2, $newestRows[0]['used_at']);
        $this->assertSame(0, $newestRows[1]['used_at']);

        // 'unused' sort: must include the subquery and order least-used first
        $unusedApp = $this->app(['module' => 'media', 'sort' => 'unused']);
        $unusedMod = new Media(new AdminKernel($unusedApp));
        $usagesProp->setValue($unusedMod, [$mUsed => ['news item Story 1', 'news item Story 2']]);
        [$unusedRows, $unusedQueries] = $this->recordQueries(fn (): array => $loadMethod->invoke($unusedMod, '1 = 1', [], 0, 40));

        $this->assertCount(1, $unusedQueries);
        $this->assertStringContainsString('media_usage', $unusedQueries[0]);
        $this->assertSame([$mUnused, $mUsed], array_map(intval(...), array_column($unusedRows, 'media_id')));
        $this->assertSame(0, $unusedRows[0]['used_at']);
        $this->assertSame(2, $unusedRows[1]['used_at']);
    }

    public function testEnquiriesCsvKeysetChunkingMatchesFullExportByteForByte(): void
    {
        $db = $this->db();
        $now = '2026-10-15 12:00:00';
        $expectedF = fopen('php://temp', 'w+');
        fwrite($expectedF, "\xEF\xBB\xBF");
        fputcsv($expectedF, [t('Number'), t('Date'), t('Form'), t('Status'), t('Email'), t('Page'), t('Campaign'), t('Content'), t('Answers by technical name')], ';', '"', '');

        // Seed 550 active enquiries (>500 chunk boundary) plus 3 trashed enquiries
        for ($i = 1; $i <= 553; $i++) {
            $trashed = $i === 10 || $i === 500 || $i === 553;
            $answers = $i === 1
                ? [['Formula', '=SUM(A1:A2)', 'name' => 'calc'], ['Note', 'Line 1']]
                : [['Name', 'Person ' . $i, 'name' => 'full_name']];
            $campaign = $i % 5 === 0 ? 'utm_source=web&utm_campaign=fall' : '';
            $status = $i % 4;
            $id = $db->insert('enquiries', [
                'created_at' => $now,
                'form' => $i === 2 ? '+Contact' : 'Contact',
                'page' => '/contact',
                'topic' => 'Ignored topic',
                'landing_page' => 'https://example.test/landing',
                'referrer' => 'https://ref.example/',
                'campaign' => $campaign,
                'email' => "person{$i}@example.test",
                'data' => (string) json_encode($answers),
                'status' => $status,
                'note' => str_repeat('Internal staff note. ', 20),
                'suggested_reply' => str_repeat('Suggested reply draft. ', 40),
                'deleted_at' => $trashed ? $now : null,
            ]);
            if (!$trashed) {
                $content = implode("\n", array_map(static fn (array $d): string => $d[0] . ': ' . $d[1], $answers));
                $byName = [];
                foreach ($answers as $d) {
                    if ((string) ($d['name'] ?? '') !== '') {
                        $byName[(string) $d['name']] = (string) $d[1];
                    }
                }
                $row = array_map(
                    static fn (string $v): string => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v,
                    [
                        (string) $id, $now, $i === 2 ? '+Contact' : 'Contact', t(Enquiries::STATUSES[$status] ?? ''),
                        "person{$i}@example.test", '/contact', Forms::campaignText($campaign), $content,
                        $byName === [] ? '' : (string) json_encode($byName, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ],
                );
                fputcsv($expectedF, $row, ';', '"', '');
            }
        }
        rewind($expectedF);
        $expectedCsv = (string) stream_get_contents($expectedF);
        fclose($expectedF);

        $app = $this->app(['module' => 'enquiries', 'action' => 'csv']);
        $module = new Enquiries(new AdminKernel($app));
        $csvMethod = new \ReflectionMethod(Enquiries::class, 'actionCsv');
        [$response, $queries] = $this->recordQueries(fn () => $csvMethod->invoke($module));

        $this->assertSame($expectedCsv, $response->body, 'chunked Enquiries CSV must match byte-for-byte');
        $selects = array_values(array_filter($queries, static fn (string $sql): bool => stripos($sql, 'FROM') !== false && stripos($sql, 'enquiries') !== false));
        $this->assertCount(2, $selects, '550 rows must be fetched in 2 keyset chunks of 500');
        $this->assertStringNotContainsString('SELECT *', $selects[0]);
        $this->assertStringNotContainsString('suggested_reply', $selects[0]);
        $this->assertStringNotContainsString('note', $selects[0]);
    }

    public function testSubscribersCsvKeysetChunkingMatchesFullExportByteForByte(): void
    {
        $db = $this->db();
        $app = $this->app(['module' => 'subscribers', 'action' => 'csv']);
        $now = '2026-10-15 12:00:00';
        $expectedF = fopen('php://temp', 'w+');
        fwrite($expectedF, "\xEF\xBB\xBF");
        fputcsv($expectedF, [t('Email'), t('Subscribed'), t('Confirmed'), t('Unsubscribe link'), t('Consent: wording'), t('Consent: page'), t('Consent: form')], ';', '"', '');

        // Seed 550 confirmed subscribers (>500 chunk boundary) plus 5 unconfirmed
        for ($i = 1; $i <= 555; $i++) {
            $confirmed = $i <= 550;
            $token = substr(hash('sha256', 'sub-csv-' . $i), 0, 32);
            $email = $i === 1 ? '=sub1@example.test' : "sub{$i}@example.test";
            $db->insert('subscribers', [
                'email' => $email,
                'status' => $confirmed ? 1 : 0,
                'token' => $token,
                'source' => 'https://example.test/signup',
                'campaign' => 'utm_source=news',
                'landing_page' => 'https://example.test/welcome',
                'created_at' => $now,
                'confirmed_at' => $confirmed ? $now : null,
                'sync' => 'ok',
                'sync_error' => '',
                'language' => '',
                'consent_text' => 'Yes, send news.',
                'consent_page' => '/news',
                'consent_form' => 'Footer',
            ]);
            if ($confirmed) {
                $row = array_map(
                    static fn (string $v): string => preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v,
                    [$email, $now, $now, Subscription::unsubscribeLink($app, $token, ''), 'Yes, send news.', '/news', 'Footer'],
                );
                fputcsv($expectedF, $row, ';', '"', '');
            }
        }
        rewind($expectedF);
        $expectedCsv = (string) stream_get_contents($expectedF);
        fclose($expectedF);

        $module = new Subscribers(new AdminKernel($app));
        $csvMethod = new \ReflectionMethod(Subscribers::class, 'actionCsv');
        [$response, $queries] = $this->recordQueries(fn () => $csvMethod->invoke($module));

        $this->assertSame($expectedCsv, $response->body, 'chunked Subscribers CSV must match byte-for-byte');
        $selects = array_values(array_filter($queries, static fn (string $sql): bool => stripos($sql, 'FROM') !== false && stripos($sql, 'subscribers') !== false));
        $this->assertCount(2, $selects, '550 rows must be fetched in 2 keyset chunks of 500');
        $this->assertStringNotContainsString('SELECT *', $selects[0]);
        $this->assertStringNotContainsString('landing_page', $selects[0]);
    }
}

/** @internal PDOStatement recorder for query assertions in MediaNotFoundCsvBatchTest. */
final class QuerySpyStatement extends PDOStatement
{
    /** @var list<string> */
    public static array $queries = [];

    public static bool $normalizeBools = false;

    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        self::$queries[] = $this->queryString;

        return parent::execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);

        return $row === false || !self::$normalizeBools ? $row : self::ints($row);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);

        return self::$normalizeBools ? array_map(self::ints(...), $rows) : $rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if (!self::$normalizeBools) {
            return parent::fetchColumn($column);
        }
        $row = parent::fetch(PDO::FETCH_NUM);

        return $row === false ? false : self::ints($row[$column] ?? null);
    }

    private static function ints(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return is_array($value) ? array_map(self::ints(...), $value) : $value;
    }
}
