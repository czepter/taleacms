<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Talea\Admin\Kernel;
use Talea\Admin\Modules\Pages;
use Talea\Core\App;
use Talea\Core\ContentCheck;
use Talea\Core\InternalLinks;
use Talea\Core\Language;
use Talea\Core\Look;
use Talea\Core\Menu;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies the batched main-menu lookup, cached InternalLinks::pageCounts(), and bounded
 * blob-free queries of Admin Pages list and Website mode.
 */
#[Group('integration')]
#[CoversClass(Pages::class)]
#[CoversClass(Menu::class)]
#[CoversClass(InternalLinks::class)]
final class AdminPagesListQueriesTest extends DatabaseTestCase
{
    private const string SITE = 'pages_list_perf_';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite(self::SITE);
        $this->emptyCache();
        Cache::clear();
        Language::set('en', 'admin-');
    }

    protected function tearDown(): void
    {
        $this->resetLook();
        $this->emptyCache();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        parent::tearDown();
    }

    private function emptyCache(): void
    {
        foreach (glob(Cache::folder() . '/*') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function resetLook(): void
    {
        $ref = new \ReflectionProperty(Look::class, 'active');
        $ref->setValue(null, null);
    }

    /** @param array<string, string> $query */
    private function adminApp(array $query, array $adminRow): App
    {
        $app = new App(
            ['db' => $this->dbConfig()],
            new Request($query, [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php?' . http_build_query($query), 'HTTP_HOST' => 'example.test', 'SCRIPT_NAME' => '/admin.php']),
        );
        $app->request->setOrigin('https://example.test');
        // Share the transactional DatabaseTestCase connection so uncommitted rows are visible on SQLite too
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        $_SESSION['_csrf'] = 'test-csrf-token';
        (new \ReflectionProperty($app->auth(), 'user'))->setValue($app->auth(), $adminRow);

        return $app;
    }

    /** @return array<string, mixed> */
    private function createAdmin(): array
    {
        $id = $this->db()->insert('users', [
            'username' => 'perf_admin',
            'name' => 'Perf Admin',
            'email' => 'perf-admin@example.test',
            'password' => password_hash('secret123', PASSWORD_DEFAULT),
            'admin' => 2,
        ]);

        return (array) $this->db()->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    public function testMainMenuLookupMatchesHasPageAcrossLanguagesAndDraftLook(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('additional_languages', 'de,fr');

        $pages = [
            ['id' => $db->insert('pages', ['title' => 'Direct EN', 'slug' => 'direct-en', 'language' => '', 'text' => '', 'visible' => 1, 'in_menu' => 0]), 'lang' => '', 'slug' => 'direct-en'],
            ['id' => $db->insert('pages', ['title' => 'Sub EN', 'slug' => 'sub-en', 'language' => '', 'text' => '', 'visible' => 1, 'in_menu' => 0]), 'lang' => '', 'slug' => 'sub-en'],
            ['id' => $db->insert('pages', ['title' => 'Link EN', 'slug' => 'link-en', 'language' => '', 'text' => '', 'visible' => 1, 'in_menu' => 0]), 'lang' => '', 'slug' => 'link-en'],
            ['id' => $db->insert('pages', ['title' => 'Other EN', 'slug' => 'other-en', 'language' => '', 'text' => '', 'visible' => 1, 'in_menu' => 1]), 'lang' => '', 'slug' => 'other-en'],
            ['id' => $db->insert('pages', ['title' => 'Direct DE', 'slug' => 'direct-de', 'language' => 'de', 'text' => '', 'visible' => 1, 'in_menu' => 0]), 'lang' => 'de', 'slug' => 'direct-de'],
            ['id' => $db->insert('pages', ['title' => 'Link DE', 'slug' => 'link-de', 'language' => 'de', 'text' => '', 'visible' => 1, 'in_menu' => 0]), 'lang' => 'de', 'slug' => 'link-de'],
            ['id' => $db->insert('pages', ['title' => 'Other DE', 'slug' => 'other-de', 'language' => 'de', 'text' => '', 'visible' => 1, 'in_menu' => 1]), 'lang' => 'de', 'slug' => 'other-de'],
            ['id' => $db->insert('pages', ['title' => 'Auto FR', 'slug' => 'auto-fr', 'language' => 'fr', 'text' => '', 'visible' => 1, 'in_menu' => 1]), 'lang' => 'fr', 'slug' => 'auto-fr'],
        ];

        Menu::save($db, 'main', '', [
            ['type' => 'page', 'page_id' => $pages[0]['id'], 'text' => ''],
            ['type' => 'group', 'text' => 'More', 'children' => [
                ['type' => 'page', 'page_id' => $pages[1]['id'], 'text' => ''],
                ['type' => 'link', 'text' => 'Linked', 'url' => '/link-en/', 'new_window' => false],
            ]],
        ]);
        Menu::save($db, 'main', 'de', [
            ['type' => 'page', 'page_id' => $pages[4]['id'], 'text' => ''],
            ['type' => 'link', 'text' => 'Link DE', 'url' => '/de/link-de', 'new_window' => false],
        ]);

        // 1. Saved menus without draft look: 1 query total, identical results to Menu::hasPage()
        $db->queryCount = 0;
        $lookup = Menu::mainMenuLookup($db);
        $this->assertSame(1, $db->queryCount, 'mainMenuLookup loads all main menus in a single query');

        $batched = [];
        foreach ($pages as $p) {
            $batched[] = $lookup($p['id'], $p['lang'], $p['slug']);
        }
        $this->assertSame(1, $db->queryCount, 'lookups across all pages and languages execute zero extra queries');

        $expected = [true, true, true, false, true, true, false, null];
        $this->assertSame($expected, $batched);
        foreach ($pages as $i => $p) {
            $this->assertSame(
                Menu::hasPage($db, $p['id'], $p['lang'], $p['slug']),
                $batched[$i],
                'mainMenuLookup matches Menu::hasPage() for ' . $p['slug'],
            );
        }

        // 2. Active draft look: replaces '', resets 'de' to automatic (null), sets custom 'fr'
        Look::setMenu($settings, 'main', '', [
            ['type' => 'page', 'page_id' => $pages[3]['id'], 'text' => ''],
        ]);
        Look::setMenu($settings, 'main', 'de', null);
        Look::setMenu($settings, 'main', 'fr', [
            ['type' => 'link', 'text' => 'FR', 'url' => '/fr/auto-fr', 'new_window' => false],
        ]);
        Look::activate($settings);

        $db->queryCount = 0;
        $draftLookup = Menu::mainMenuLookup($db);
        $this->assertSame(1, $db->queryCount, 'mainMenuLookup with active draft look still executes one query');

        $draftBatched = [];
        foreach ($pages as $p) {
            $draftBatched[] = $draftLookup($p['id'], $p['lang'], $p['slug']);
        }
        $this->assertSame(1, $db->queryCount, 'draft lookups execute zero extra queries');

        $expectedDraft = [false, false, false, true, null, null, null, true];
        $this->assertSame($expectedDraft, $draftBatched);
        foreach ($pages as $i => $p) {
            $this->assertSame(
                Menu::hasPage($db, $p['id'], $p['lang'], $p['slug']),
                $draftBatched[$i],
                'draft mainMenuLookup matches Menu::hasPage() for ' . $p['slug'],
            );
        }
    }

    public function testInternalLinksPageCountsCachesAndInvalidates(): void
    {
        $db = $this->db();
        $admin = $this->createAdmin();
        $app = $this->adminApp(['module' => 'pages'], $admin);
        $app->settings()->set('site_url', 'https://example.test');

        $buildA = (string) json_encode([
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'children' => [['id' => 'b1', 'type' => 'button', 'content' => ['text' => 'Go B', 'link' => '/page-b']]],
            ]],
        ]);
        $a = $db->insert('pages', ['title' => 'Page A', 'slug' => 'page-a', 'language' => '', 'text' => '', 'build' => $buildA, 'visible' => 1]);
        $b = $db->insert('pages', ['title' => 'Page B', 'slug' => 'page-b', 'language' => '', 'text' => '<p><a href="/page-c">Go C</a></p>', 'visible' => 1]);
        $c = $db->insert('pages', ['title' => 'Page C', 'slug' => 'page-c', 'language' => '', 'text' => '<p>Leaf</p>', 'visible' => 1]);
        $app->settings()->set('home_page', (string) $a);

        $cacheFile = Cache::folder() . '/page-link-counts.html';
        $this->assertFileDoesNotExist($cacheFile);

        // Cold call computes and writes cache file
        $cold = InternalLinks::pageCounts($app);
        $this->assertSame(['in' => 0, 'out' => 1], $cold[$a]);
        $this->assertSame(['in' => 1, 'out' => 1], $cold[$b]);
        $this->assertSame(['in' => 1, 'out' => 0], $cold[$c]);
        $this->assertFileExists($cacheFile);

        // Second call hits cache with zero DB queries
        $db->queryCount = 0;
        $warm = InternalLinks::pageCounts($app);
        $this->assertSame(0, $db->queryCount, 'second pageCounts() call hits the file cache without querying the database');
        $this->assertSame($cold, $warm);

        // Mutate page C to link home ('/') and invalidate via InternalLinks::forget()
        $db->update('pages', ['text' => '<p><a href="/">Home</a></p>'], ['page_id' => $c]);
        InternalLinks::forget();
        $this->assertFileDoesNotExist($cacheFile);

        $afterForget = InternalLinks::pageCounts($app);
        $this->assertSame(['in' => 1, 'out' => 1], $afterForget[$a]);
        $this->assertSame(['in' => 1, 'out' => 1], $afterForget[$c]);
        $this->assertFileExists($cacheFile);

        // Mutate page B to drop link to C and invalidate via Front\Cache::clear()
        $db->update('pages', ['text' => '<p>No links</p>'], ['page_id' => $b]);
        Cache::clear();
        $this->assertFileDoesNotExist($cacheFile, 'Front\\Cache::clear() removes page-link-counts.html');

        $afterClear = InternalLinks::pageCounts($app);
        $this->assertSame(['in' => 1, 'out' => 0], $afterClear[$b]);
        $this->assertSame(['in' => 0, 'out' => 1], $afterClear[$c]);
    }

    public function testPagesListAndWebsiteModeHaveBoundedQueriesAndDoNotFetchBlobs(): void
    {
        $db = $this->db();
        $admin = $this->createAdmin();
        $settings = new Settings($db);
        $settings->set('site_url', 'https://example.test');
        $settings->set('additional_languages', 'de');
        if (!ContentCheck::enabled($settings)) {
            $ext = json_decode($settings->get('extensions'), true);
            $ext = is_array($ext) ? $ext : [];
            $ext['page_check'] = true;
            $settings->set('extensions', (string) json_encode($ext));
        }

        $blobBuildSentinel = 'BUILD_BLOB_SENTINEL_' . str_repeat('B', 4096);
        $blobDraftSentinel = 'DRAFT_BLOB_SENTINEL_' . str_repeat('D', 4096);
        $blobTextSentinel = 'TEXT_BLOB_SENTINEL_' . str_repeat('T', 4096);
        $blobSearchSentinel = 'SEARCH_BLOB_SENTINEL_' . str_repeat('S', 4096);
        $blobHeadSentinel = 'HEAD_BLOB_SENTINEL_' . str_repeat('H', 1024);

        $insertPages = function (int $from, int $to) use ($db, $blobBuildSentinel, $blobDraftSentinel, $blobTextSentinel, $blobSearchSentinel, $blobHeadSentinel): array {
            $ids = [];
            for ($i = $from; $i <= $to; $i++) {
                $lang = $i % 5 === 0 ? 'de' : '';
                $build = $i % 4 === 0 ? null : json_encode(['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'children' => [['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p>' . $blobBuildSentinel . ' <a href="/p-1">Home</a></p>']]]]]]);
                $draft = $i % 2 === 0 ? json_encode(['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'children' => [['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p>' . $blobDraftSentinel . '</p>']]]]]]) : null;
                $ids[] = $db->insert('pages', [
                    'title' => 'Bench Page ' . $i,
                    'slug' => 'p-' . $i,
                    'language' => $lang,
                    'visible' => $i % 6 === 0 ? 0 : 1,
                    'in_menu' => $i <= 5 ? 1 : 0,
                    'sort_order' => $i * 10,
                    'seo_score' => 75,
                    'focus_keywords' => 'topic ' . $i,
                    'seo_title' => 'SEO ' . $i,
                    'description' => 'Desc ' . $i,
                    'text' => '<p>' . $blobTextSentinel . '</p>',
                    'search_text' => $blobSearchSentinel,
                    'head_code' => '<!-- ' . $blobHeadSentinel . ' -->',
                    'build' => $build,
                    'build_draft' => $draft,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            }

            return $ids;
        };

        $firstBatch = $insertPages(1, 10);
        $settings->set('home_page', (string) $firstBatch[0]);
        Menu::save($db, 'main', '', [
            ['type' => 'page', 'page_id' => $firstBatch[0], 'text' => ''],
            ['type' => 'link', 'text' => 'P2', 'url' => '/p-2', 'new_window' => false],
        ]);
        Menu::save($db, 'main', 'de', [
            ['type' => 'page', 'page_id' => $firstBatch[4], 'text' => ''],
        ]);

        $measureList = function (array $query = ['module' => 'pages']) use ($admin, $db): array {
            $app = $this->adminApp($query, $admin);
            $kernel = new Kernel($app);
            // Warm InternalLinks caches first
            (new Pages($kernel))->handle('list');

            $app2 = $this->adminApp($query, $admin);
            $kernel2 = new Kernel($app2);
            $db->queryCount = 0;
            $response = (new Pages($kernel2))->handle('list');

            return [$db->queryCount, $response];
        };

        $measureWebsite = function () use ($admin, $db): array {
            $app = $this->adminApp(['module' => 'pages', 'action' => 'website'], $admin);
            $kernel = new Kernel($app);
            $db->queryCount = 0;
            $response = (new Pages($kernel))->handle('website');

            return [$db->queryCount, $response];
        };

        [$listQueries10, $resp10] = $measureList();
        $this->assertSame(200, $resp10->status);
        [$websiteQueries10, $webResp10] = $measureWebsite();
        $this->assertSame(200, $webResp10->status);

        // Add 20 more pages (30 total) and verify query counts stay constant (O(1), no N+1)
        $insertPages(11, 30);
        Cache::clear();

        [$listQueries30, $resp30] = $measureList();
        $this->assertSame(200, $resp30->status);
        $this->assertSame($listQueries10, $listQueries30, 'Pages::actionList() query count does not grow with the number of pages');
        $this->assertLessThanOrEqual(20, $listQueries30);

        // Verify list output renders builder/text badges, draft notes, in-navigation tags, and link counts
        $this->assertStringContainsString('Bench Page 30', $resp30->body);
        $this->assertStringContainsString('Changes not published', $resp30->body);
        $this->assertStringContainsString('In navigation', $resp30->body);

        // Verify seo_edit mode and trash view also render cleanly with the explicit column list
        $seoResp = (new Pages(new Kernel($this->adminApp(['module' => 'pages', 'seo_edit' => '1'], $admin))))->handle('list');
        $this->assertSame(200, $seoResp->status);
        $this->assertStringContainsString('SEO 30', $seoResp->body);
        $this->assertStringContainsString('Desc 30', $seoResp->body);

        $trashResp = (new Pages(new Kernel($this->adminApp(['module' => 'pages', 'status' => 'trash'], $admin))))->handle('list');
        $this->assertSame(200, $trashResp->status);

        [$websiteQueries30, $webResp30] = $measureWebsite();
        $this->assertSame(200, $webResp30->status);
        $this->assertSame($websiteQueries10, $websiteQueries30, 'Pages::actionWebsite() query count does not grow with the number of pages');

        // Verify warm actionList() never fetches large blob columns from the database
        if (!$this->isPostgres()) {
            $pdo = $db->pdo();
            InspectingStatement::$fetched = [];
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [InspectingStatement::class]);
            try {
                $app = $this->adminApp(['module' => 'pages'], $admin);
                (new Pages(new Kernel($app)))->handle('list');
            } finally {
                $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            }
            $joined = implode("\n", InspectingStatement::$fetched);
            $this->assertStringNotContainsString($blobBuildSentinel, $joined, 'actionList() must not fetch build content');
            $this->assertStringNotContainsString($blobDraftSentinel, $joined, 'actionList() must not fetch build_draft content');
            $this->assertStringNotContainsString($blobTextSentinel, $joined, 'actionList() must not fetch text content');
            $this->assertStringNotContainsString($blobSearchSentinel, $joined, 'actionList() must not fetch search_text content');
            $this->assertStringNotContainsString($blobHeadSentinel, $joined, 'actionList() must not fetch head_code content');
        }
    }
}

/** @internal Captures fetched column values for blob over-fetch assertions in AdminPagesListQueriesTest. */
final class InspectingStatement extends PDOStatement
{
    /** @var list<string> */
    public static array $fetched = [];

    private static function record(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $v) {
                self::record($v);
            }
        } elseif (is_string($value) && strlen($value) > 64) {
            self::$fetched[] = $value;
        }
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        if ($row !== false) {
            self::record($row);
        }

        return $row;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        self::record($rows);

        return $rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        $val = parent::fetchColumn($column);
        if ($val !== false) {
            self::record($val);
        }

        return $val;
    }
}
