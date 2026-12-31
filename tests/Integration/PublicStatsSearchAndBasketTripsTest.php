<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Collections;
use Talea\Builder\Products;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Core\RedirectRules;
use Talea\Core\Request;
use Talea\Core\Search;
use Talea\Core\Settings;
use Talea\Front\CollectionPages;
use Talea\Front\Kernel;
use Talea\Front\NewsRepository;
use Talea\Front\PageFrame;
use Talea\Front\SiteSearch;
use Talea\Front\Stats;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies Round 2 public hot-path DB trip reductions:
 *  - Stats::view() conditional UPDATE on returning visitors (daily cap and machine boundaries),
 *  - SiteSearch::run() skipping COUNT(*) when below candidate cap while keeping exact totals above it,
 *  - NewsRepository::query() and Collections::items() skipping COUNT(*) on single/final pages while keeping out-of-range counts,
 *  - Products::basketLines() and CollectionPages::compareProducts() batching collection/item lookups in input order,
 *  - RedirectRules::find() resolving non-default language exact/html redirects in one query with strict prefix precedence.
 */
#[Group('integration')]
final class PublicStatsSearchAndBasketTripsTest extends DatabaseTestCase
{
    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedGet = [];

    /** @var array<string, mixed> */
    private array $savedPost = [];

    /** @var array<string, mixed> */
    private array $savedCookie = [];

    /** @var list<string> */
    private array $tallyKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedPost = $_POST;
        $this->savedCookie = $_COOKIE;
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];

        $settings = new Settings($this->db());
        $settings->set('site_url', 'http://localhost');
        $settings->set('page_cache', '0');
        $settings->set('languages', 'de');
        $settings->set('news_per_page', '10');
        $settings->set('secret_key', bin2hex(random_bytes(32)));
        Language::setSite($settings, Language::defaults($settings));
    }

    protected function tearDown(): void
    {
        $folder = Antispam::limitsFolder();
        foreach ($this->tallyKeys as $key) {
            foreach (glob($folder . '/view-*-' . substr(hash('sha256', $key), 0, 24)) ?: [] as $file) {
                @unlink($file);
            }
        }
        $this->tallyKeys = [];
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        $_COOKIE = $this->savedCookie;
        parent::tearDown();
    }

    /**
     * @param array<string, string> $get
     * @param array<string, string> $post
     * @param array<string, string> $serverExtra
     */
    private function makeApp(string $method, string $uri, array $get = [], array $post = [], array $serverExtra = []): App
    {
        $_GET = $get;
        $_POST = $post;
        $_COOKIE = [];
        $_SERVER = $serverExtra + [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'localhost',
            'SCRIPT_NAME' => '/index.php',
            'REMOTE_ADDR' => '198.51.100.42',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36',
        ];
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());
        $app->settings()->get('site_url');

        return $app;
    }

    public function testStatsViewReturningVisitorCapAndMachineBoundary(): void
    {
        $db = $this->db();
        $today = date('Y-m-d');
        $ip = '203.0.113.91';
        $ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36';

        $sigApp = $this->makeApp('GET', '/cap-test', [], [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
        $sig = Stats::viewSignature($sigApp, '/cap-test', '');
        $salt = (new Antispam($db, $sigApp->settings()))->key() . $today;
        $hash = substr(hash('sha256', $salt . '|' . $ip . '|' . $ua), 0, 32);
        $this->tallyKeys[] = $hash;

        // Returning visitor at 299 views: 300th view passes views < DAILY_CAP in 4 queries (or 7 with 1/200 cleanup)
        $db->insert('stats_visitors', ['day' => $today, 'visitor_hash' => $hash, 'views' => Stats::DAILY_CAP - 1, 'machine' => false]);
        $app300 = $this->makeApp('POST', '/_view', [], ['path' => '/cap-test', 'news' => '', 'sig' => $sig, 'ref' => '', 'query' => ''], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
        $before = $db->queryCount;
        $res300 = Stats::view($app300);
        $queries300 = $db->queryCount - $before;

        $this->assertSame(204, $res300->status);
        $this->assertContains($queries300, [4, 7], 'returning visitor skips SELECT on stats_visitors (1 fewer query)');
        $this->assertSame(Stats::DAILY_CAP, (int) $db->value('SELECT views FROM {stats_visitors} WHERE day = ? AND visitor_hash = ?', [$today, $hash]));
        $this->assertSame(1, (int) $db->value('SELECT views FROM {stats_days} WHERE day = ?', [$today]));

        // 301st view: conditional UPDATE affects 0 rows -> dropped in 2 queries before tally/upserts
        $app301 = $this->makeApp('POST', '/_view', [], ['path' => '/cap-test', 'news' => '', 'sig' => $sig, 'ref' => '', 'query' => ''], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
        $before = $db->queryCount;
        $res301 = Stats::view($app301);
        $queries301 = $db->queryCount - $before;

        $this->assertSame(204, $res301->status);
        $this->assertSame(2, $queries301, 'capped visitor exits right after insertIgnore + 0-row conditional UPDATE');
        $this->assertSame(Stats::DAILY_CAP, (int) $db->value('SELECT views FROM {stats_visitors} WHERE day = ? AND visitor_hash = ?', [$today, $hash]));
        $this->assertSame(1, (int) $db->value('SELECT views FROM {stats_days} WHERE day = ?', [$today]), '301st view is not counted');

        // Visitor already flagged as machine: conditional UPDATE affects 0 rows -> dropped in 2 queries
        $botIp = '203.0.113.92';
        $botHash = substr(hash('sha256', $salt . '|' . $botIp . '|' . $ua), 0, 32);
        $this->tallyKeys[] = $botHash;
        $db->insert('stats_visitors', ['day' => $today, 'visitor_hash' => $botHash, 'views' => 5, 'machine' => true]);

        $appBot = $this->makeApp('POST', '/_view', [], ['path' => '/cap-test', 'news' => '', 'sig' => $sig, 'ref' => '', 'query' => ''], ['REMOTE_ADDR' => $botIp, 'HTTP_USER_AGENT' => $ua]);
        $before = $db->queryCount;
        $resBot = Stats::view($appBot);
        $queriesBot = $db->queryCount - $before;

        $this->assertSame(204, $resBot->status);
        $this->assertSame(2, $queriesBot);
        $this->assertSame(5, (int) $db->value('SELECT views FROM {stats_visitors} WHERE day = ? AND visitor_hash = ?', [$today, $botHash]));
        $this->assertSame(1, (int) $db->value('SELECT views FROM {stats_days} WHERE day = ?', [$today]), 'machine visitor is not counted');
    }

    public function testSiteSearchSkipsCountUnderCapAndPreservesExactTotalAboveCap(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $marks = [
            'collection_items' => ['item_id', (int) $db->value('SELECT COALESCE(MAX(item_id), 0) FROM {collection_items}')],
            'collections' => ['collection_id', (int) $db->value('SELECT COALESCE(MAX(collection_id), 0) FROM {collections}')],
            'news' => ['news_id', (int) $db->value('SELECT COALESCE(MAX(news_id), 0) FROM {news}')],
            'categories' => ['category_id', (int) $db->value('SELECT COALESCE(MAX(category_id), 0) FROM {categories}')],
            'pages' => ['page_id', (int) $db->value('SELECT COALESCE(MAX(page_id), 0) FROM {pages}')],
        ];
        try {
            $catId = $db->insert('categories', ['name' => 'General', 'slug' => 'general', 'description' => '', 'language' => '']);
            $colId = $db->insert('collections', [
                'name' => 'Items',
                'slug' => 'items',
                'fields' => json_encode([['key' => 'summary', 'label' => 'Summary', 'type' => 'text']]),
                'detail' => 1,
                'updated_at' => $now,
            ]);

            for ($i = 1; $i <= 3; $i++) {
                $db->insert('pages', ['slug' => 'q-page-' . $i, 'title' => 'Quantum Page ' . $i, 'text' => '<p>quantum</p>', 'visible' => true, 'language' => '', 'updated_at' => $now]);
            }
            for ($i = 1; $i <= 2; $i++) {
                $db->insert('collection_items', [
                    'collection_id' => $colId, 'name' => 'Quantum Item ' . $i, 'slug' => 'q-item-' . $i,
                    'data' => json_encode(['summary' => 'quantum item']), 'visible' => true, 'language' => '', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $db->insert('news', [
                    'slug' => 'q-news-' . $i, 'title' => 'Quantum News ' . $i, 'intro' => '<p>quantum</p>', 'text' => '',
                    'category_id' => $catId, 'published_at' => '2026-01-01 10:00:00', 'visible' => true, 'language' => '',
                ]);
            }
            // Exactly CANDIDATES (100) matching pages for one term, and CANDIDATES + 5 (105) for another term
            for ($i = 1; $i <= SiteSearch::CANDIDATES + 5; $i++) {
                $extra = $i <= SiteSearch::CANDIDATES ? ' exacthundred' : '';
                $db->insert('pages', [
                    'slug' => 'bulk-page-' . $i, 'title' => 'Bulk Page ' . $i,
                    'text' => '<p>overflowterm' . $extra . '</p>', 'visible' => true, 'language' => '', 'updated_at' => $now,
                ]);
            }
            Search::complete($db, 500);
            // InnoDB FULLTEXT indexes only see committed rows on MySQL 8.4; commit before searching and clean up in finally
            if ($db->pdo()->inTransaction()) {
                $db->pdo()->commit();
            }

            $search = new SiteSearch($db, true);
            $db->lockName('warm'); // populate Db::$lockScope once before counting SiteSearch queries

            // Under cap across all 3 kinds: 3 Search::complete probes + 3 candidate SELECTs = 6 queries (0 COUNT(*) queries)
            $before = $db->queryCount;
            $small = $search->run('quantum', '');
            $this->assertSame(6, $db->queryCount - $before, 'search under candidate cap skips all three COUNT(*) queries');
            $this->assertSame(7, $small['total']);
            $this->assertSame(7, $small['shown']);

            // Exactly at cap (100 rows): LIMIT CANDIDATES+1 returns 100 rows -> still skips COUNT(*)
            $before = $db->queryCount;
            $exact = $search->run('exacthundred', '');
            $this->assertSame(6, $db->queryCount - $before, 'exactly CANDIDATES hits still skips COUNT(*) thanks to +1 fetch');
            $this->assertSame(SiteSearch::CANDIDATES, $exact['total']);
            $this->assertSame(SiteSearch::CANDIDATES, $exact['shown']);

            // Above cap (105 pages): runs COUNT(*) only for pages (+1 query => 7) and slices shown to CANDIDATES (100)
            $before = $db->queryCount;
            $overflow = $search->run('overflowterm', '');
            $this->assertSame(7, $db->queryCount - $before, 'overflowing kind runs COUNT(*) while other kinds skip it');
            $this->assertSame(SiteSearch::CANDIDATES + 5, $overflow['total']);
            $this->assertSame(SiteSearch::CANDIDATES, $overflow['shown']);
        } finally {
            if (!$db->pdo()->inTransaction()) {
                foreach ($marks as $table => [$column, $after]) {
                    $db->run("DELETE FROM {{$table}} WHERE {$column} > ?", [$after]);
                }
                $db->pdo()->beginTransaction();
            }
        }
    }

    public function testNewsRepositoryAndCollectionsItemsSkipCountOnSingleAndFinalPages(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $now = date('Y-m-d H:i:s');

        $catMain = $db->insert('categories', ['name' => 'Main', 'slug' => 'main', 'description' => '', 'language' => '']);
        $catSmall = $db->insert('categories', ['name' => 'Small', 'slug' => 'small', 'description' => '', 'language' => '']);
        $catEmpty = $db->insert('categories', ['name' => 'Empty', 'slug' => 'empty', 'description' => '', 'language' => '']);

        for ($i = 1; $i <= 15; $i++) {
            $db->insert('news', [
                'slug' => 'main-' . $i, 'title' => 'Main ' . $i, 'intro' => '', 'text' => '',
                'category_id' => $catMain, 'published_at' => date('Y-m-d H:i:s', strtotime('-' . $i . ' hours')), 'visible' => true, 'language' => '',
            ]);
        }
        for ($i = 1; $i <= 4; $i++) {
            $db->insert('news', [
                'slug' => 'small-' . $i, 'title' => 'Small ' . $i, 'intro' => '', 'text' => '',
                'category_id' => $catSmall, 'published_at' => date('Y-m-d H:i:s', strtotime('-' . $i . ' hours')), 'visible' => true, 'language' => '',
            ]);
        }

        $repo = new NewsRepository($db, $settings);
        $settings->int('news_per_page'); // warm settings cache before counting repository queries

        // Fixed $limit !== null fast path: 1 query, total stays 0
        $before = $db->queryCount;
        [$fixedItems, $fixedTotal] = $repo->inCategory($catMain, 1, 5);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertCount(5, $fixedItems);
        $this->assertSame(0, $fixedTotal);

        // Single page (4 < 10): skips COUNT(*)
        $before = $db->queryCount;
        [$singleItems, $singleTotal] = $repo->inCategory($catSmall, 1);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertCount(4, $singleItems);
        $this->assertSame(4, $singleTotal);

        // Empty page 1: skips COUNT(*)
        $before = $db->queryCount;
        [$emptyItems, $emptyTotal] = $repo->inCategory($catEmpty, 1);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertCount(0, $emptyItems);
        $this->assertSame(0, $emptyTotal);

        // Full page 1 (10 === 10): still runs COUNT(*) -> exact total 15
        $before = $db->queryCount;
        [$fullItems, $fullTotal] = $repo->inCategory($catMain, 1);
        $this->assertSame(2, $db->queryCount - $before);
        $this->assertCount(10, $fullItems);
        $this->assertSame(15, $fullTotal);

        // Final page > 1 (page 2, 5 < 10): skips COUNT(*) and computes offset + count = 10 + 5 = 15
        $before = $db->queryCount;
        [$finalItems, $finalTotal] = $repo->inCategory($catMain, 2);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertCount(5, $finalItems);
        $this->assertSame(15, $finalTotal);

        // Out-of-range page > 1 (page 3, 0 rows): still runs COUNT(*) -> exact total 15
        $before = $db->queryCount;
        [$pastItems, $pastTotal] = $repo->inCategory($catMain, 3);
        $this->assertSame(2, $db->queryCount - $before);
        $this->assertCount(0, $pastItems);
        $this->assertSame(15, $pastTotal);

        // Collections::items() mirrors the exact same pagination count behavior
        $colId = $db->insert('collections', [
            'name' => 'Catalogue', 'slug' => 'catalogue', 'fields' => json_encode([]), 'detail' => 1, 'updated_at' => $now,
        ]);
        $emptyColId = $db->insert('collections', [
            'name' => 'Blank', 'slug' => 'blank', 'fields' => json_encode([]), 'detail' => 1, 'updated_at' => $now,
        ]);
        for ($i = 1; $i <= 15; $i++) {
            $db->insert('collection_items', [
                'collection_id' => $colId, 'name' => 'Entry ' . $i, 'slug' => 'entry-' . $i,
                'data' => '{}', 'visible' => true, 'sort_order' => $i, 'language' => '', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Single page (15 < 20): 1 query
        $before = $db->queryCount;
        [$cSingle, $cSingleTotal] = Collections::items($db, $colId, '', 20, pageNumber: 1, countTotal: true);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertCount(15, $cSingle);
        $this->assertSame(15, $cSingleTotal);

        // Empty page 1: 1 query
        $before = $db->queryCount;
        [$cEmpty, $cEmptyTotal] = Collections::items($db, $emptyColId, '', 10, pageNumber: 1, countTotal: true);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertCount(0, $cEmpty);
        $this->assertSame(0, $cEmptyTotal);

        // Full page 1 (10 === 10): 2 queries
        $before = $db->queryCount;
        [$cFull, $cFullTotal] = Collections::items($db, $colId, '', 10, pageNumber: 1, countTotal: true);
        $this->assertSame(2, $db->queryCount - $before);
        $this->assertCount(10, $cFull);
        $this->assertSame(15, $cFullTotal);

        // Final page > 1 (page 2, 5 < 10): 1 query, total = 10 + 5 = 15
        $before = $db->queryCount;
        [$cFinal, $cFinalTotal] = Collections::items($db, $colId, '', 10, pageNumber: 2, countTotal: true);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertCount(5, $cFinal);
        $this->assertSame(15, $cFinalTotal);

        // Out-of-range page > 1 (page 3, 0 rows): 2 queries, total = 15
        $before = $db->queryCount;
        [$cPast, $cPastTotal] = Collections::items($db, $colId, '', 10, pageNumber: 3, countTotal: true);
        $this->assertSame(2, $db->queryCount - $before);
        $this->assertCount(0, $cPast);
        $this->assertSame(15, $cPastTotal);

        // Clamped pageNumber < 1 behaves as page 1
        $before = $db->queryCount;
        [$cClamp, $cClampTotal] = Collections::items($db, $colId, '', 20, pageNumber: 0, countTotal: true);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertCount(15, $cClamp);
        $this->assertSame(15, $cClampTotal);
    }

    public function testProductsBasketLinesBatchesLookupsAndHandlesDuplicateProductsWithVariants(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $fields = json_encode([
            ['key' => 'code', 'label' => 'Code', 'type' => 'text'],
            ['key' => 'variants', 'label' => 'Variants', 'type' => 'variants'],
        ]);
        $colId = $db->insert('collections', [
            'name' => 'Catalog', 'slug' => 'catalog', 'preset' => 'products', 'fields' => $fields, 'detail' => 1, 'updated_at' => $now,
        ]);
        $nonProdId = $db->insert('collections', [
            'name' => 'Team', 'slug' => 'team', 'preset' => '', 'fields' => json_encode([]), 'detail' => 1, 'updated_at' => $now,
        ]);

        $db->insert('collection_items', [
            'collection_id' => $colId, 'name' => 'Alpha', 'slug' => 'alpha',
            'data' => json_encode(['code' => 'A-0', 'variants' => "Red | A-R | 10 EUR\nBlue | A-B | 12 EUR"]),
            'visible' => true, 'language' => '', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->insert('collection_items', [
            'collection_id' => $colId, 'name' => 'Beta', 'slug' => 'beta',
            'data' => json_encode(['code' => 'B-1', 'variants' => '']),
            'visible' => true, 'language' => '', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->insert('collection_items', [
            'collection_id' => $colId, 'name' => 'Gamma', 'slug' => 'gamma',
            'data' => json_encode(['code' => '', 'variants' => '']),
            'visible' => true, 'language' => '', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->insert('collection_items', [
            'collection_id' => $colId, 'name' => 'Hidden', 'slug' => 'hidden-item',
            'data' => json_encode(['code' => 'H-1']),
            'visible' => false, 'language' => '', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $db->insert('collection_items', [
            'collection_id' => $nonProdId, 'name' => 'Alice', 'slug' => 'alice',
            'data' => '{}', 'visible' => true, 'language' => '', 'created_at' => $now, 'updated_at' => $now,
        ]);

        // 4 lines including duplicate product "alpha" with two variants: exactly 2 DB queries, exact line order preserved
        $json = json_encode([
            ['c' => 'catalog', 'i' => 'beta', 'v' => '', 'q' => 3],
            ['c' => 'catalog', 'i' => 'alpha', 'v' => 'Blue', 'q' => 1],
            ['c' => 'catalog', 'i' => 'gamma', 'v' => '', 'q' => 2],
            ['c' => 'catalog', 'i' => 'alpha', 'v' => 'Red', 'q' => 4],
        ], JSON_THROW_ON_ERROR);

        $before = $db->queryCount;
        $lines = Products::basketLines($db, $json);
        $this->assertSame(2, $db->queryCount - $before, 'single-collection basket runs 1 collections query + 1 collection_items query');
        $this->assertSame([
            '3 × Beta (B-1)',
            '1 × Alpha – Blue (A-B)',
            '2 × Gamma',
            '4 × Alpha – Red (A-R)',
        ], $lines);

        // Invalid quantity / slug fails before any DB query
        $before = $db->queryCount;
        $this->assertNull(Products::basketLines($db, json_encode([
            ['c' => 'catalog', 'i' => 'beta', 'v' => '', 'q' => 1],
            ['c' => 'catalog', 'i' => 'alpha', 'v' => '', 'q' => 0],
        ], JSON_THROW_ON_ERROR)));
        $this->assertSame(0, $db->queryCount - $before, 'structural/quantity validation rejects before hitting DB');

        // Non-product collection, hidden item, and unknown variant all return null
        $this->assertNull(Products::basketLines($db, json_encode([['c' => 'team', 'i' => 'alice', 'v' => '', 'q' => 1]], JSON_THROW_ON_ERROR)));
        $this->assertNull(Products::basketLines($db, json_encode([['c' => 'catalog', 'i' => 'hidden-item', 'v' => '', 'q' => 1]], JSON_THROW_ON_ERROR)));
        $this->assertNull(Products::basketLines($db, json_encode([['c' => 'catalog', 'i' => 'alpha', 'v' => 'Green', 'q' => 1]], JSON_THROW_ON_ERROR)));
    }

    public function testCompareProductsBatchesItemsAndPreservesQueryOrder(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $colId = $db->insert('collections', [
            'name' => 'Products',
            'slug' => 'products',
            'preset' => 'products',
            'fields' => json_encode([
                ['key' => 'price', 'label' => 'Price', 'type' => 'number'],
                ['key' => 'price_note', 'label' => 'Price note', 'type' => 'text'],
                ['key' => 'image', 'label' => 'Image', 'type' => 'image'],
                ['key' => 'parameters', 'label' => 'Parameters', 'type' => 'parameters'],
            ]),
            'detail' => 1,
            'updated_at' => $now,
        ]);
        foreach (['a' => 'Item Alpha', 'b' => 'Item Beta', 'c' => 'Item Gamma'] as $slug => $name) {
            $db->insert('collection_items', [
                'collection_id' => $colId, 'name' => $name, 'slug' => $slug,
                'data' => json_encode(['price' => '100', 'price_note' => 'EUR', 'parameters' => "Size: {$slug}"]),
                'visible' => true, 'language' => '', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // Measure 1-item compare vs 3-item compare (?i=c,a,b): identical query count proves batched item fetch
        $runCompare = function (string $query) use ($db): array {
            $app = $this->makeApp('GET', '/products/_compare?i=' . $query, ['i' => $query]);
            $kernel = new Kernel($app);
            $pages = new CollectionPages($app, new PageFrame($app, $kernel, false), $kernel);
            $before = $db->queryCount;
            $res = $pages->compareProducts('products');

            return [$res, $db->queryCount - $before];
        };

        // Warm up static caches (e.g. Hours) before measuring 1-item vs 3-item compare query counts
        $runCompare('a');
        [$res1, $q1] = $runCompare('a');
        [$res3, $q3] = $runCompare('c,missing,a,b');

        $this->assertSame(200, $res1->status);
        $this->assertSame(200, $res3->status);
        $this->assertSame($q1, $q3, 'comparing 3 items runs the exact same query count as 1 item');

        $posC = strpos($res3->body, 'Item Gamma');
        $posA = strpos($res3->body, 'Item Alpha');
        $posB = strpos($res3->body, 'Item Beta');
        $this->assertNotFalse($posC);
        $this->assertNotFalse($posA);
        $this->assertNotFalse($posB);
        $this->assertLessThan($posA, $posC, 'preserves URL query order: c before a');
        $this->assertLessThan($posB, $posA, 'preserves URL query order: a before b');
    }

    public function testRedirectRulesFirstResolvesLanguagePrefixedAndHtmlPrecedenceInOneQuery(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $now = date('Y-m-d H:i:s');

        // Language-prefixed .html rule + exact unprefixed rule: prefixed .html MUST win
        $db->insert('redirects', ['from_path' => 'de/legacy.html', 'to_path' => 'https://example.com/de-html', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => 'legacy', 'to_path' => 'https://example.com/unprefixed-exact', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);

        // Language-prefixed exact + language-prefixed .html + unprefixed
        $db->insert('redirects', ['from_path' => 'de/both', 'to_path' => 'https://example.com/de-exact', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => 'de/both.html', 'to_path' => 'https://example.com/de-both-html', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => 'both', 'to_path' => 'https://example.com/unprefixed-both', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);

        // Language-prefixed plain + unprefixed .html: prefixed plain MUST win even for request "plain.html"
        $db->insert('redirects', ['from_path' => 'de/plain', 'to_path' => 'https://example.com/de-plain', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => 'plain.html', 'to_path' => 'https://example.com/unprefixed-plain-html', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);

        // Unprefixed fallback: exact beats .html
        $db->insert('redirects', ['from_path' => 'fallback', 'to_path' => 'https://example.com/fallback-exact', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => 'fallback.html', 'to_path' => 'https://example.com/fallback-html', 'type' => 301, 'match_type' => 'exact', 'active' => true, 'created_at' => $now]);

        $cases = [
            ['de', 'legacy', 'https://example.com/de-html', 'prefixed .html outranks exact unprefixed'],
            ['de', 'both', 'https://example.com/de-exact', 'prefixed exact outranks prefixed .html'],
            ['de', 'both.html', 'https://example.com/de-both-html', 'prefixed exact .html outranks prefixed plain'],
            ['de', 'plain.html', 'https://example.com/de-plain', 'prefixed plain outranks unprefixed .html exact'],
            ['de', 'fallback', 'https://example.com/fallback-exact', 'unprefixed exact fallback beats unprefixed .html'],
            ['de', 'fallback.html', 'https://example.com/fallback-html', 'unprefixed .html fallback beats unprefixed plain'],
            ['', 'fallback', 'https://example.com/fallback-exact', 'default language exact beats .html'],
            ['', 'fallback.html', 'https://example.com/fallback-html', 'default language .html beats plain'],
        ];

        foreach ($cases as [$lang, $path, $expected, $message]) {
            $before = $db->queryCount;
            $rule = RedirectRules::find($db, $settings, $lang, $path, true);
            $this->assertSame(1, $db->queryCount - $before, 'single query for ' . $lang . '/' . $path);
            $this->assertNotNull($rule, $message);
            $this->assertSame($expected, $rule['target'], $message);
        }

        // Non-default language miss (exactOnly): 1 query instead of 2
        $before = $db->queryCount;
        $this->assertNull(RedirectRules::find($db, $settings, 'de', 'does-not-exist', true));
        $this->assertSame(1, $db->queryCount - $before, 'non-default language exact miss runs 1 query');
    }
}
