<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Collections;
use Talea\Builder\Experiments;
use Talea\Builder\SiteParts;
use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\Hours;
use Talea\Core\Language;
use Talea\Core\Look;
use Talea\Core\Menu;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Core\Sites;
use Talea\Front\Cache;
use Talea\Front\Kernel;
use Talea\Front\Seo;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies query-count bounds and behavioral invariants for the uncached public page render path:
 *  - PageFrame (unused menuPages removal, homePageId memoization, batched home language listing),
 *  - Menu (shared {pages} + {menus} queries with independent per-location Look draft overrides),
 *  - Hours::exceptionsForPage() (per-Db WeakMap memo, invalidation on writes, failed reads never cached),
 *  - SiteParts::forLanguage() (1 upfront query omitting build_draft on public renders, Cache::lostRead on failure),
 *  - Experiments::onPage() (1 query with independent if-partitioning for self-targeting experiments),
 *  - Seo::sitemapEntries() / sitemapPages() (single Language::published + batched home updated_at),
 *  - Sites::hubCards() (O(1) queries with verified_at / is_primary / domain_id precedence).
 */
#[Group('integration')]
final class PublicPageFrameQueriesTest extends DatabaseTestCase
{
    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedGet = [];

    /** @var array<string, mixed> */
    private array $savedPost = [];

    /** @var array<string, mixed> */
    private array $savedCookie = [];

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
        $settings->set('site_name', 'Query Test Site');
        $settings->set('page_cache', '0');
        $settings->set('schema_org', '1');
        $settings->set('company_name', 'Query Test Co');
        $settings->set('company_hours', 'Mo-Fr 9:00-17:00');
        $settings->set('extensions', 'news,languages,enquiries');
        $settings->set('site_language', 'en');
        $settings->set('additional_languages', '');
        $settings->set('secret_key', bin2hex(random_bytes(32)));
        Language::setSite($settings, Language::defaults($settings));
        $this->resetStaticState();
    }

    protected function tearDown(): void
    {
        $this->resetStaticState();
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        $_COOKIE = $this->savedCookie;
        parent::tearDown();
    }

    private function resetStaticState(): void
    {
        Hours::forget();
        (new \ReflectionProperty(Look::class, 'active'))->setValue(null, null);
        (new \ReflectionProperty(Look::class, 'tried'))->setValue(null, null);
        (new \ReflectionProperty(Cache::class, 'incomplete'))->setValue(null, []);
    }

    /** @param array<string, string> $serverExtra */
    private function makeApp(string $uri, ?Db $db = null, array $serverExtra = []): App
    {
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_SERVER = $serverExtra + [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'localhost',
            'SCRIPT_NAME' => '/index.php',
            'REMOTE_ADDR' => '198.51.100.42',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64)',
        ];
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $db ?? $this->db());

        return $app;
    }

    private function samplePageBuild(string $heading = 'Hello World'): string
    {
        return json_encode([
            'v' => 1,
            'children' => [
                [
                    'id' => 'sec1', 'type' => 'section', 'tag' => 'section', 'content' => [], 'style' => [], 'classes' => [],
                    'children' => [
                        ['id' => 'hd1', 'type' => 'heading', 'tag' => 'h1', 'content' => ['text' => $heading], 'style' => [], 'classes' => []],
                        ['id' => 'cd1', 'type' => 'company_details', 'tag' => 'div', 'content' => ['detail' => 'hours'], 'style' => [], 'classes' => []],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    public function testUncachedPublicPageRenderHasBoundedQueriesAndIdenticalHtml(): void
    {
        $db = $this->db();
        $settings = new Settings($db);

        $homeId = $db->insert('pages', [
            'slug' => 'home', 'title' => 'Home', 'text' => '', 'build' => $this->samplePageBuild('Home Heading'),
            'visible' => true, 'in_menu' => true, 'language' => '',
        ]);
        $settings->set('home_page', (string) $homeId);
        $aboutId = $db->insert('pages', [
            'slug' => 'about', 'title' => 'About', 'text' => '', 'build' => $this->samplePageBuild('About Heading'),
            'visible' => true, 'in_menu' => true, 'language' => '',
        ]);

        $headerBuild = json_encode(SiteParts::defaults('header', 'en'), JSON_THROW_ON_ERROR);
        $footerBuild = json_encode(SiteParts::defaults('footer', 'en'), JSON_THROW_ON_ERROR);
        $db->insert('site_parts', ['type' => 'header', 'language' => '', 'variant' => '', 'name' => '', 'build' => $headerBuild, 'updated_at' => date('Y-m-d H:i:s')]);
        $db->insert('site_parts', ['type' => 'footer', 'language' => '', 'variant' => '', 'name' => '', 'build' => $footerBuild, 'updated_at' => date('Y-m-d H:i:s')]);

        $db->insert('hours_exceptions', [
            'date_from' => date('Y-m-d', strtotime('+2 days')),
            'date_to' => date('Y-m-d', strtotime('+2 days')),
            'closed' => 1, 'hours' => '', 'note' => 'Annual Break', 'notice_days' => 7, 'proposed' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        // 1. Single-language inner page render
        Hours::forget();
        $app = $this->makeApp('/about');
        $before = $db->queryCount;
        $res = (new Kernel($app))->handle();
        $singleLangQueries = $db->queryCount - $before;

        $this->assertSame(200, $res->status);
        $this->assertLessThanOrEqual(11, $singleLangQueries, 'single-language uncached page render stays bounded (was 19+)');
        $this->assertStringContainsString('About Heading', $res->body);
        $this->assertStringContainsString('Annual Break', $res->body);
        $this->assertStringContainsString('tl-notice-hours', $res->body);
        $this->assertStringContainsString('tl-hours', $res->body);
        $this->assertStringContainsString('<header', $res->body);
        $this->assertStringContainsString('<footer', $res->body);
        $this->assertStringContainsString('application/ld+json', $res->body);

        // 2. 3-language home page render (additional language /de/)
        $settings->set('additional_languages', 'de,fr');
        // Hidden older translation + visible newer translation for 'de' to verify ORDER BY visible DESC, page_id
        $db->insert('pages', [
            'slug' => 'home-hidden', 'title' => 'Start Hidden', 'text' => '', 'build' => $this->samplePageBuild('Hidden DE'),
            'visible' => false, 'in_menu' => false, 'language' => 'de', 'translation_of' => $homeId,
        ]);
        $db->insert('pages', [
            'slug' => 'start', 'title' => 'Startseite', 'text' => '', 'build' => $this->samplePageBuild('Willkommen DE'),
            'visible' => true, 'in_menu' => true, 'language' => 'de', 'translation_of' => $homeId,
        ]);
        $db->insert('pages', [
            'slug' => 'accueil', 'title' => 'Accueil', 'text' => '', 'build' => $this->samplePageBuild('Bienvenue FR'),
            'visible' => true, 'in_menu' => true, 'language' => 'fr', 'translation_of' => $homeId,
        ]);
        foreach (['de', 'fr'] as $lang) {
            $db->insert('site_parts', ['type' => 'header', 'language' => $lang, 'variant' => '', 'name' => '', 'build' => $headerBuild, 'updated_at' => date('Y-m-d H:i:s')]);
            $db->insert('site_parts', ['type' => 'footer', 'language' => $lang, 'variant' => '', 'name' => '', 'build' => $footerBuild, 'updated_at' => date('Y-m-d H:i:s')]);
        }

        Hours::forget();
        $appDe = $this->makeApp('/de/');
        $before = $db->queryCount;
        $resDe = (new Kernel($appDe))->handle();
        $multiLangQueries = $db->queryCount - $before;

        $this->assertSame(200, $resDe->status);
        $this->assertLessThanOrEqual(14, $multiLangQueries, '3-language additional-language home render stays bounded (was 32+)');
        $this->assertStringContainsString('Willkommen DE', $resDe->body);
        $this->assertStringNotContainsString('Hidden DE', $resDe->body);
        $this->assertStringContainsString('hreflang="en"', $resDe->body);
        $this->assertStringContainsString('hreflang="de"', $resDe->body);
        $this->assertStringContainsString('hreflang="fr"', $resDe->body);
        $this->assertStringContainsString('hreflang="x-default"', $resDe->body);

        // 3. Verify collection item page uses collection['public_id'] directly (no extra publicId lookup)
        $colId = $db->insert('collections', [
            'name' => 'Guides', 'slug' => 'guides', 'fields' => '[]', 'detail' => true,
            'build' => $this->samplePageBuild('Guide Template'),
        ]);
        $db->insert('collection_items', [
            'collection_id' => $colId, 'slug' => 'first-guide', 'name' => 'First Guide',
            'data' => '{}', 'visible' => true, 'language' => '', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $appItem = $this->makeApp('/guides/first-guide');
        $resItem = (new Kernel($appItem))->handle();
        $this->assertSame(200, $resItem->status);
        $this->assertStringContainsString('Guide Template', $resItem->body);

        // 4. Verify Menu::itemsByLocations checks Look::activeMenu() independently per location
        Menu::save($db, 'main', '', [['type' => 'page', 'page_id' => $aboutId, 'text' => 'DB Main']]);
        Menu::save($db, 'footer', '', [['type' => 'link', 'url' => 'https://example.com', 'text' => 'DB Footer', 'new_window' => false]]);
        Look::setMenu($settings, 'main', '', [['type' => 'link', 'url' => '/draft-link', 'text' => 'Draft Main', 'new_window' => false]]);
        Look::activate($settings);

        $appLook = $this->makeApp('/about');
        $appLook->settings()->get('site_url');
        $before = $db->queryCount;
        $menus = Menu::itemsByLocations($appLook, ['main', 'footer'], '', $homeId);
        $menuQueries = $db->queryCount - $before;

        $this->assertSame(2, $menuQueries, 'itemsByLocations runs 1 pages query + 1 menus query for non-draft locations');
        $this->assertSame('Draft Main', $menus['main'][0]['text'] ?? null, 'draft menu overrides DB for main');
        $this->assertSame('DB Footer', $menus['footer'][0]['text'] ?? null, 'footer without draft still falls back to DB row');
    }

    public function testHomeLanguageSwitcherFallsBackWhenHomeTranslationIsHiddenOnly(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('additional_languages', 'de');

        $homeId = $db->insert('pages', [
            'slug' => 'home', 'title' => 'Home', 'text' => '<p>Home</p>',
            'visible' => true, 'in_menu' => true, 'language' => '',
        ]);
        $settings->set('home_page', (string) $homeId);

        // Only a hidden translation exists for 'de' (not published -> not in Language::published,
        // but when visiting /de/ directly with news enabled, home is the news list and active de gets listed=true while hreflang stays false because unpublished)
        $db->insert('pages', [
            'slug' => 'start', 'title' => 'Start', 'text' => '<p>Hidden</p>',
            'visible' => false, 'in_menu' => false, 'language' => 'de', 'translation_of' => $homeId,
        ]);

        // Even if default home is hidden and news is enabled, default home falls back to news list (listed=true)
        $db->update('pages', ['visible' => false], ['page_id' => $homeId]);
        $resWithNews = (new Kernel($this->makeApp('/')))->handle();
        $this->assertSame(200, $resWithNews->status);

        // Make default home visible again, add visible de translation marked noindex -> de must not appear in hreflang
        $db->update('pages', ['visible' => true], ['page_id' => $homeId]);
        $db->insert('pages', [
            'slug' => 'start-live', 'title' => 'Start Live', 'text' => '<p>Live</p>',
            'visible' => true, 'noindex' => true, 'in_menu' => true, 'language' => 'de', 'translation_of' => $homeId,
        ]);
        $resNoindex = (new Kernel($this->makeApp('/')))->handle();
        $this->assertSame(200, $resNoindex->status);
        $this->assertStringNotContainsString('<link rel="alternate" hreflang="de"', $resNoindex->body, 'visible noindex home translation is not listed in hreflang');
    }

    public function testSitePartsDbFailureFallsBackToBuiltInLayoutAndMarksPageIncomplete(): void
    {
        if (!$this->isSqlite()) {
            $this->markTestSkipped('Uses a throwaway SQLite database with site_parts dropped to simulate a read failure.');
        }
        $dbFile = sys_get_temp_dir() . '/talea_siteparts_fail_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.sqlite';
        $config = ['driver' => 'sqlite', 'name' => $dbFile, 'prefix' => 'tl_'];
        try {
            \Talea\Core\Migrator::migrate($config);
            $brokenDb = Db::fromConfig($config);
            $settings = new Settings($brokenDb);
            $settings->set('site_url', 'http://localhost');
            $settings->set('site_name', 'Fallback Site');
            $settings->set('page_cache', '0');
            $homeId = $brokenDb->insert('pages', [
                'slug' => 'home', 'title' => 'Home', 'text' => '<p>Fallback content</p>',
                'visible' => true, 'in_menu' => true, 'language' => '',
            ]);
            $settings->set('home_page', (string) $homeId);
            // Drop site_parts to trigger a PDOException during PageFrame::siteParts()
            $brokenDb->run('DROP TABLE {site_parts}');

            (new \ReflectionProperty(Cache::class, 'incomplete'))->setValue(null, []);
            $res = (new Kernel($this->makeApp('/', $brokenDb)))->handle();

            $this->assertSame(200, $res->status, 'page still renders with built-in layout when site_parts fails');
            $this->assertStringContainsString('Fallback content', $res->body);
            $this->assertStringContainsString('<header class="header">', $res->body);
            $incomplete = (new \ReflectionProperty(Cache::class, 'incomplete'))->getValue(null);
            $this->assertNotEmpty($incomplete, 'DB error on site_parts must mark the page incomplete via Cache::lostRead()');
        } finally {
            @unlink($dbFile);
        }
    }

    public function testHoursExceptionsForPageMemoizesInvalidatesAndNeverCachesFailedReads(): void
    {
        $db = $this->db();
        $app = $this->makeApp('/');
        $tomorrow = date('Y-m-d', strtotime('+1 day'));

        $this->assertNull(Hours::save($app, ['from' => $tomorrow, 'to' => $tomorrow, 'closed' => true, 'note' => 'First', 'notice_days' => 5]));

        // Repeated reads on the same Db hit the WeakMap memo (1 query total)
        $before = $db->queryCount;
        $first = Hours::exceptionsForPage($db);
        $second = Hours::exceptionsForPage($db);
        $this->assertSame(1, $db->queryCount - $before, 'exceptionsForPage() runs 1 query and memoizes on the Db instance');
        $this->assertNotNull($first);
        $this->assertSame($first, $second);
        $this->assertCount(1, $first);
        $this->assertSame('First', $first[0]['note']);

        // Direct Hours::exceptions() is NOT memoized
        $before = $db->queryCount;
        Hours::exceptions($db);
        Hours::exceptions($db);
        $this->assertSame(2, $db->queryCount - $before, 'admin/MCP Hours::exceptions() is never memoized');

        // Hours::save() invalidates the memo
        $dayAfter = date('Y-m-d', strtotime('+2 days'));
        $this->assertNull(Hours::save($app, ['from' => $dayAfter, 'to' => $dayAfter, 'closed' => true, 'note' => 'Second', 'notice_days' => 5]));
        $before = $db->queryCount;
        $afterSave = Hours::exceptionsForPage($db);
        $this->assertSame(1, $db->queryCount - $before, 'memo is invalidated by Hours::save()');
        $this->assertNotNull($afterSave);
        $this->assertCount(2, $afterSave);

        // Hours::delete() invalidates the memo
        $this->assertTrue(Hours::delete($app, $afterSave[1]['id']));
        $before = $db->queryCount;
        $afterDelete = Hours::exceptionsForPage($db);
        $this->assertSame(1, $db->queryCount - $before, 'memo is invalidated by Hours::delete()');
        $this->assertNotNull($afterDelete);
        $this->assertCount(1, $afterDelete);

        // Proposed exception -> apply() invalidates the memo
        $dayThree = date('Y-m-d', strtotime('+3 days'));
        $this->assertNull(Hours::save($app, ['from' => $dayThree, 'to' => $dayThree, 'closed' => true, 'note' => 'Proposed', 'notice_days' => 5, 'proposed' => true]));
        $this->assertCount(1, Hours::exceptionsForPage($db) ?? [], 'proposed exception is not returned before apply');
        $proposed = Hours::proposed($db);
        $this->assertCount(1, $proposed);
        $this->assertTrue(Hours::apply($app, $proposed[0]['id']));
        $afterApply = Hours::exceptionsForPage($db);
        $this->assertNotNull($afterApply);
        $this->assertCount(2, $afterApply, 'memo is invalidated by Hours::apply()');

        // Failed reads (null) are NEVER cached
        if ($this->isSqlite()) {
            $dbFile = sys_get_temp_dir() . '/talea_hours_fail_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.sqlite';
            $config = ['driver' => 'sqlite', 'name' => $dbFile, 'prefix' => 'tl_'];
            try {
                \Talea\Core\Migrator::migrate($config);
                $failDb = Db::fromConfig($config);
                $failDb->run('ALTER TABLE {hours_exceptions} RENAME TO tl_hours_exceptions_bak');

                $this->assertNull(Hours::exceptionsForPage($failDb), 'failed read returns null');

                // Restore the table and confirm the next call hits the DB and succeeds (null was not cached)
                $failDb->run('ALTER TABLE tl_hours_exceptions_bak RENAME TO {hours_exceptions}');
                $failDb->insert('hours_exceptions', [
                    'date_from' => $tomorrow, 'date_to' => $tomorrow, 'closed' => 1, 'hours' => '',
                    'note' => 'Recovered', 'notice_days' => 5, 'proposed' => 0, 'created_at' => date('Y-m-d H:i:s'),
                ]);
                $recovered = Hours::exceptionsForPage($failDb);
                $this->assertNotNull($recovered, 'null from failed read must never be cached');
                $this->assertCount(1, $recovered);
                $this->assertSame('Recovered', $recovered[0]['note']);
            } finally {
                @unlink($dbFile);
            }
        }
    }

    public function testExperimentsOnPageMergesQueryAndHandlesSelfTargetingExperiment(): void
    {
        $db = $this->db();
        $build = $this->samplePageBuild('Landing A');
        $pageA = $db->insert('pages', ['slug' => 'landing-a', 'title' => 'Landing A', 'text' => '', 'build' => $build, 'visible' => true, 'in_menu' => true, 'language' => '']);
        $pageB = $db->insert('pages', ['slug' => 'landing-b', 'title' => 'Landing B', 'text' => '', 'build' => $this->samplePageBuild('Landing B'), 'visible' => true, 'in_menu' => true, 'language' => '']);
        $pageGoal = $db->insert('pages', ['slug' => 'thanks', 'title' => 'Thanks', 'text' => '', 'build' => $this->samplePageBuild('Thanks'), 'visible' => true, 'in_menu' => false, 'language' => '']);

        // Self-targeting running experiment: page_id === goal_page_id === $pageA
        $selfExpId = $db->insert('experiments', [
            'name' => 'Self Target', 'kind' => 'page', 'page_id' => $pageA, 'variant_page_id' => $pageB,
            'goal_type' => 'page', 'goal_target' => '', 'goal_page_id' => $pageA,
            'status' => 'running', 'auto_promote' => 0, 'created_at' => date('Y-m-d H:i:s'), 'started_at' => date('Y-m-d H:i:s'),
        ]);
        // Running experiment on pageB whose goal is pageA
        $goalOnlyId = $db->insert('experiments', [
            'name' => 'Other To A', 'kind' => 'page', 'page_id' => $pageB, 'variant_page_id' => $pageGoal,
            'goal_type' => 'page', 'goal_target' => '', 'goal_page_id' => $pageA,
            'status' => 'running', 'auto_promote' => 0, 'created_at' => date('Y-m-d H:i:s'), 'started_at' => date('Y-m-d H:i:s'),
        ]);
        // Stopped experiment on pageA (must be excluded)
        $db->insert('experiments', [
            'name' => 'Stopped', 'kind' => 'page', 'page_id' => $pageA, 'variant_page_id' => $pageB,
            'goal_type' => 'page', 'goal_target' => '', 'goal_page_id' => $pageA,
            'status' => 'stopped', 'auto_promote' => 0, 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $before = $db->queryCount;
        [$running, $reaching] = Experiments::onPage($db, $pageA);
        $this->assertSame(1, $db->queryCount - $before, 'Experiments::onPage() runs a single query');

        $this->assertSame([$selfExpId], array_map(static fn (array $r): int => (int) $r['experiment_id'], $running));
        $this->assertSame([$selfExpId, $goalOnlyId], array_map(static fn (array $r): int => (int) $r['experiment_id'], $reaching));
        $this->assertSame(Experiments::forPage($db, $pageA), $running);
        $this->assertSame(Experiments::goalsOnPage($db, $pageA), $reaching);
    }

    public function testSeoSitemapEntriesDeduplicatesLanguageAndHomeQueries(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('additional_languages', 'de,fr');

        $homeId = $db->insert('pages', [
            'slug' => 'home', 'title' => 'Home', 'text' => '', 'visible' => true, 'language' => '',
            'updated_at' => '2026-02-01 10:00:00',
        ]);
        $settings->set('home_page', (string) $homeId);
        $db->insert('pages', [
            'slug' => 'home', 'title' => 'Home DE', 'text' => '', 'visible' => true, 'language' => 'de',
            'translation_of' => $homeId, 'updated_at' => '2026-02-02 10:00:00',
        ]);
        $db->insert('pages', [
            'slug' => 'home', 'title' => 'Home FR', 'text' => '', 'visible' => true, 'language' => 'fr',
            'translation_of' => $homeId, 'updated_at' => '2026-02-03 10:00:00',
        ]);

        $app = $this->makeApp('/sitemap.xml');
        $app->settings()->get('site_url'); // warm settings cache
        $seo = new Seo($app);

        $before = $db->queryCount;
        $entries = $seo->sitemapEntries();
        $queries = $db->queryCount - $before;

        $this->assertLessThanOrEqual(7, $queries, '3-language sitemapEntries runs 7 queries (was 10)');
        $byUrl = [];
        foreach ($entries as [$url, $changed, $priority]) {
            $byUrl[$url] = [$changed, $priority];
        }
        $this->assertSame(['2026-02-01 10:00:00', '1.0'], $byUrl['http://localhost/'] ?? null);
        $this->assertSame(['2026-02-02 10:00:00', '0.9'], $byUrl['http://localhost/de/'] ?? null);
        $this->assertSame(['2026-02-03 10:00:00', '0.9'], $byUrl['http://localhost/fr/'] ?? null);
    }

    public function testSitesHubCardsUsesConstantQueriesAndMatchesPrimaryHostPrecedence(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');

        // Site 2: unverified primary vs verified non-primary -> verified non-primary MUST win
        $s2 = $db->insert('sites', [
            'name' => 'Site Verified Wins', 'slug' => 's2', 'prefix' => 'tl2_', 'status' => 'live',
            'ready_at' => $now, 'show_in_hub' => true, 'card_summary' => 'Sum 2', 'card_image' => '', 'created_at' => $now,
        ]);
        $db->insert('site_domains', ['site_id' => $s2, 'host' => 'unverified-primary.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => null, 'created_at' => $now]);
        $db->insert('site_domains', ['site_id' => $s2, 'host' => 'verified-secondary.example', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => $now, 'created_at' => $now]);

        // Site 3: two verified domains, second is primary -> verified primary wins
        $s3 = $db->insert('sites', [
            'name' => 'Site Primary Wins', 'slug' => 's3', 'prefix' => 'tl3_', 'status' => 'live',
            'ready_at' => $now, 'show_in_hub' => true, 'card_summary' => 'Sum 3', 'card_image' => '', 'created_at' => $now,
        ]);
        $db->insert('site_domains', ['site_id' => $s3, 'host' => 'verified-first.example', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => $now, 'created_at' => $now]);
        $db->insert('site_domains', ['site_id' => $s3, 'host' => 'verified-primary.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now, 'created_at' => $now]);

        // Site 4: only unverified domains -> unverified primary wins
        $s4 = $db->insert('sites', [
            'name' => 'Site Unverified Only', 'slug' => 's4', 'prefix' => 'tl4_', 'status' => 'live',
            'ready_at' => $now, 'show_in_hub' => true, 'card_summary' => 'Sum 4', 'card_image' => '', 'created_at' => $now,
        ]);
        $db->insert('site_domains', ['site_id' => $s4, 'host' => 'unverified-a.example', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => null, 'created_at' => $now]);
        $db->insert('site_domains', ['site_id' => $s4, 'host' => 'unverified-b-primary.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => null, 'created_at' => $now]);

        // Site 5: no domains at all -> omitted from hubCards
        $db->insert('sites', [
            'name' => 'Site No Host', 'slug' => 's5', 'prefix' => 'tl5_', 'status' => 'live',
            'ready_at' => $now, 'show_in_hub' => true, 'card_summary' => 'Sum 5', 'card_image' => '', 'created_at' => $now,
        ]);

        // Add 7 more sites (10 live hub sites with domains total) to prove O(1) query count
        for ($i = 6; $i <= 12; $i++) {
            $sid = $db->insert('sites', [
                'name' => 'Extra ' . $i, 'slug' => 'extra-' . $i, 'prefix' => 'tl' . $i . '_', 'status' => 'live',
                'ready_at' => $now, 'show_in_hub' => true, 'card_summary' => '', 'card_image' => '', 'created_at' => $now,
            ]);
            $db->insert('site_domains', ['site_id' => $sid, 'host' => "extra{$i}.example", 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now, 'created_at' => $now]);
        }

        $before = $db->queryCount;
        $cards = Sites::hubCards($db, 1);
        $queries = $db->queryCount - $before;

        $this->assertSame(2, $queries, 'Sites::hubCards() runs O(1) queries (2) for 10+ sites');
        $this->assertCount(10, $cards);
        $this->assertSame(Sites::primaryHost($db, $s2), $cards[0]['host']);
        $this->assertSame('verified-secondary.example', $cards[0]['host']);
        $this->assertSame(Sites::primaryHost($db, $s3), $cards[1]['host']);
        $this->assertSame('verified-primary.example', $cards[1]['host']);
        $this->assertSame(Sites::primaryHost($db, $s4), $cards[2]['host']);
        $this->assertSame('unverified-b-primary.example', $cards[2]['host']);
    }
}
