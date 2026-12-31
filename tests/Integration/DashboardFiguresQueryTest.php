<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Admin\Dashboard;
use Talea\Admin\Kernel;
use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\Migrator;
use Talea\Core\Report;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Core\SiteFigures;
use Talea\Core\SiteHealth;
use Talea\Core\Sites;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies exact output and bounded query counts for Report::glance(), Admin\Kernel::desktop()/glance(),
 * SiteFigures::overview()/figures(), and SiteHealth::usageRows()/site().
 */
#[CoversClass(Report::class)]
#[CoversClass(SiteFigures::class)]
#[CoversClass(SiteHealth::class)]
#[CoversClass(Kernel::class)]
final class DashboardFiguresQueryTest extends DatabaseTestCase
{
    private static bool $secondSite = false;

    protected function setUp(): void
    {
        if (!self::$secondSite) {
            try {
                $config = $this->dbConfig();
            } catch (\LogicException) {
                $config = null;
            }
            if ($config !== null) {
                Sites::add($this->db(), 'Second', 'second');
                Migrator::migrate($config);
                self::$secondSite = true;
            }
        }
        parent::setUp();
    }

    public static function tearDownAfterClass(): void
    {
        self::$secondSite = false;
        parent::tearDownAfterClass();
    }

    /** Counts every PDO statement executed across all Db::forSite() instances on the shared PDO (MySQL and SQLite). */
    private function countPdoQueries(callable $fn): array
    {
        if ($this->isPostgres()) {
            return [$fn(), null];
        }
        $pdo = $this->db()->pdo();
        $stmtClass = new class extends PDOStatement {
            public static int $count = 0;

            public function execute(?array $params = null): bool
            {
                self::$count++;

                return parent::execute($params);
            }
        };
        $className = $stmtClass::class;
        $className::$count = 0;
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [$className]);
        try {
            $result = $fn();

            return [$result, $className::$count];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
    }

    public function testReportGlanceReturnsExactFiguresWithBoundedQueries(): void
    {
        $db = $this->db();
        $today = date('Y-m-d');
        $day2 = date('Y-m-d', strtotime('-2 days'));
        $prevDay = date('Y-m-d', strtotime('-8 days'));
        $olderDay = date('Y-m-d', strtotime('-20 days'));

        $db->insert('stats_days', ['day' => $today, 'visits' => 10, 'views' => 25]);
        $db->insert('stats_days', ['day' => $day2, 'visits' => 5, 'views' => 12]);
        $db->insert('stats_days', ['day' => $prevDay, 'visits' => 8, 'views' => 20]);
        $db->insert('stats_days', ['day' => $olderDay, 'visits' => 99, 'views' => 199]);

        $db->insert('enquiries', ['created_at' => $today . ' 10:00:00', 'form' => 'contact', 'data' => '{}', 'status' => 0, 'category' => 'sales']);
        $db->insert('enquiries', ['created_at' => $today . ' 11:00:00', 'form' => 'contact', 'data' => '{}', 'status' => 0, 'category' => 'spam']);
        $db->insert('enquiries', ['created_at' => $today . ' 12:00:00', 'form' => 'contact', 'data' => '{}', 'status' => 0, 'category' => 'sales', 'deleted_at' => $today . ' 12:05:00']);
        $db->insert('enquiries', ['created_at' => $prevDay . ' 10:00:00', 'form' => 'contact', 'data' => '{}', 'status' => 1, 'category' => 'support']);
        $db->insert('enquiries', ['created_at' => $olderDay . ' 10:00:00', 'form' => 'contact', 'data' => '{}', 'status' => 1, 'category' => 'sales']);

        $db->insert('subscribers', ['email' => 'a@example.com', 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => $today . ' 09:00:00', 'confirmed_at' => $today . ' 09:00:00']);
        $db->insert('subscribers', ['email' => 'pending@example.com', 'status' => 0, 'token' => bin2hex(random_bytes(16)), 'created_at' => $today . ' 09:00:00']);
        $db->insert('subscribers', ['email' => 'prev@example.com', 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => $prevDay . ' 09:00:00', 'confirmed_at' => $prevDay . ' 09:00:00']);
        $db->insert('subscribers', ['email' => 'old@example.com', 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => $olderDay . ' 09:00:00', 'confirmed_at' => $olderDay . ' 09:00:00']);

        $db->insert('stats_conversions', ['day' => $today, 'path' => '/contact', 'type' => 'tel', 'count' => 2]);
        $db->insert('stats_conversions', ['day' => $day2, 'path' => '/contact', 'type' => 'mailto', 'count' => 1]);
        $db->insert('stats_conversions', ['day' => $day2, 'path' => '/contact', 'type' => 'other', 'count' => 7]);
        $db->insert('stats_conversions', ['day' => $prevDay, 'path' => '/contact', 'type' => 'whatsapp', 'count' => 4]);
        $db->insert('stats_conversions', ['day' => $olderDay, 'path' => '/contact', 'type' => 'tel', 'count' => 11]);

        $db->insert('stats_pages', ['day' => $today, 'path' => '/services', 'views' => 15]);
        $db->insert('stats_pages', ['day' => $today, 'path' => '/about', 'views' => 4]);
        $db->insert('stats_pages', ['day' => $prevDay, 'path' => '/old-top', 'views' => 500]);

        $settings = new Settings($db);
        $settings->get('site_name'); // preloaded as in Admin\Kernel

        $db->queryCount = 0;
        $withSettings = Report::glance($db, 7, $settings);
        $queriesWithSettings = $db->queryCount;

        $db->queryCount = 0;
        $withoutSettings = Report::glance($db, 7);
        $queriesWithoutSettings = $db->queryCount;

        $this->assertSame($withSettings, $withoutSettings);
        $this->assertSame(7, $withSettings['period_days']);
        $this->assertSame(['visits' => 15, 'views' => 37, 'enquiries' => 1, 'signups' => 1, 'contact_clicks' => 3], $withSettings['totals']);
        $this->assertSame(['visits' => 8, 'views' => 20, 'enquiries' => 1, 'signups' => 1, 'contact_clicks' => 4], $withSettings['previous']);
        $this->assertSame(round(100 * 2 / 15, 1), $withSettings['conversion']);
        $this->assertSame([0, 0, 0, 0, 5, 0, 10], $withSettings['visits_by_day']);
        $this->assertSame('/services', $withSettings['top_page']);
        $this->assertLessThanOrEqual(6, $queriesWithSettings, 'Report::glance() with preloaded Settings uses at most 6 queries');
        $this->assertLessThanOrEqual(7, $queriesWithoutSettings, 'Report::glance() without Settings uses at most 7 queries');
    }

    public function testReportGlanceHandlesEmptyTables(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->get('site_name');

        $db->queryCount = 0;
        $glance = Report::glance($db, 30, $settings);

        $this->assertSame(['visits' => 0, 'views' => 0, 'enquiries' => 0, 'signups' => 0, 'contact_clicks' => 0], $glance['totals']);
        $this->assertSame(['visits' => 0, 'views' => 0, 'enquiries' => 0, 'signups' => 0, 'contact_clicks' => 0], $glance['previous']);
        $this->assertNull($glance['conversion']);
        $this->assertNull($glance['top_page']);
        $this->assertCount(30, $glance['visits_by_day']);
        $this->assertLessThanOrEqual(6, $db->queryCount);
    }

    public function testSiteFiguresOverviewMatchesSinglePeriodAndBoundsQueries(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $db->update('sites', ['ready_at' => $now, 'status' => 'live'], ['prefix' => 'tl2_']);
        $site2 = $db->forSite('tl2_');

        $day2 = date('Y-m-d', strtotime('-2 days'));
        $day15 = date('Y-m-d', strtotime('-15 days'));
        $day40 = date('Y-m-d', strtotime('-40 days'));

        // Site 1 data
        $db->insert('stats_days', ['day' => $day2, 'visits' => 20, 'views' => 50]);
        $db->insert('stats_days', ['day' => $day15, 'visits' => 30, 'views' => 70]);
        $db->insert('stats_days', ['day' => $day40, 'visits' => 100, 'views' => 200]);
        $db->insert('enquiries', ['created_at' => $day2 . ' 10:00:00', 'form' => 'contact', 'data' => '{}', 'status' => 0, 'category' => 'sales']);
        $db->insert('enquiries', ['created_at' => $day2 . ' 10:30:00', 'form' => 'contact', 'data' => '{}', 'status' => 0, 'category' => 'spam']);
        $db->insert('enquiries', ['created_at' => $day15 . ' 10:00:00', 'form' => 'contact', 'data' => '{}', 'status' => 1, 'category' => 'sales']);
        $db->insert('subscribers', ['email' => 's1@example.com', 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => $day2 . ' 08:00:00', 'confirmed_at' => $day2 . ' 08:00:00']);
        $svc1 = $db->insert('booking_services', ['name' => 'Consult', 'duration_min' => 30]);
        $stf1 = $db->insert('booking_staff', ['name' => 'Alice']);
        $db->insert('bookings', ['service_id' => $svc1, 'staff_id' => $stf1, 'starts_at' => $now, 'ends_at' => $now, 'name' => 'A', 'status' => 'confirmed', 'token_hash' => hash('sha256', 'b1'), 'created_at' => $day2 . ' 08:00:00']);
        $db->insert('bookings', ['service_id' => $svc1, 'staff_id' => $stf1, 'starts_at' => $now, 'ends_at' => $now, 'name' => 'B', 'status' => 'confirmed', 'token_hash' => hash('sha256', 'b2'), 'created_at' => $day15 . ' 08:00:00']);
        $db->insert('bookings', ['service_id' => $svc1, 'staff_id' => $stf1, 'starts_at' => $now, 'ends_at' => $now, 'name' => 'Old', 'status' => 'confirmed', 'token_hash' => hash('sha256', 'b3'), 'created_at' => $day40 . ' 08:00:00']);

        // Site 2 data
        $site2->insert('stats_days', ['day' => $day2, 'visits' => 10, 'views' => 15]);
        $site2->insert('enquiries', ['created_at' => $day15 . ' 12:00:00', 'form' => 'contact', 'data' => '{}', 'status' => 0, 'category' => 'support']);
        $site2->insert('subscribers', ['email' => 's2@example.com', 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => $day15 . ' 12:00:00', 'confirmed_at' => $day15 . ' 12:00:00']);

        [$overview, $totalQueries] = $this->countPdoQueries(fn (): array => SiteFigures::overview($db));

        $this->assertCount(2, $overview['sites']);
        $this->assertSame(['visits' => 20, 'views' => 50, 'enquiries' => 1, 'bookings' => 1, 'signups' => 1, 'conversion' => 10.0], $overview['sites'][0]['periods'][7]);
        $this->assertSame(['visits' => 50, 'views' => 120, 'enquiries' => 2, 'bookings' => 2, 'signups' => 1, 'conversion' => 6.0], $overview['sites'][0]['periods'][30]);
        $this->assertSame(['visits' => 10, 'views' => 15, 'enquiries' => 0, 'bookings' => 0, 'signups' => 0, 'conversion' => 0.0], $overview['sites'][1]['periods'][7]);
        $this->assertSame(['visits' => 10, 'views' => 15, 'enquiries' => 1, 'bookings' => 0, 'signups' => 1, 'conversion' => 20.0], $overview['sites'][1]['periods'][30]);
        $this->assertSame(['visits' => 30, 'views' => 65, 'enquiries' => 1, 'bookings' => 1, 'signups' => 1, 'conversion' => round(100 * 2 / 30, 1)], $overview['totals'][7]);
        $this->assertSame(['visits' => 60, 'views' => 135, 'enquiries' => 3, 'bookings' => 2, 'signups' => 2, 'conversion' => round(100 * 5 / 60, 1)], $overview['totals'][30]);

        // Verify single-site figures() matches overview() and runs exactly 4 queries
        $site2->queryCount = 0;
        $this->assertSame($overview['sites'][1]['periods'][30], SiteFigures::figures($site2, 30));
        $this->assertSame(4, $site2->queryCount, 'SiteFigures::figures() uses 4 queries per site');
        if ($totalQueries !== null) {
            $this->assertLessThanOrEqual(12, $totalQueries, 'SiteFigures::overview() uses 4 queries per site plus site listing');
        }
    }

    public function testSiteHealthUsageRowsReturnsExact12MonthCountsWithBoundedQueries(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $db->update('sites', ['ready_at' => $now, 'status' => 'live'], ['prefix' => 'tl2_']);
        $site2 = $db->forSite('tl2_');

        $months = SiteHealth::months(12);
        $m0 = $months[0] . ' 10:00:00';
        $m5 = $months[5] . ' 10:00:00';
        $m11 = $months[11] . ' 10:00:00';
        $tooOld = date('Y-m-01 10:00:00', (int) strtotime($months[11] . ' -1 month'));

        $svc1 = $db->insert('booking_services', ['name' => 'Consult', 'duration_min' => 30]);
        $stf1 = $db->insert('booking_staff', ['name' => 'Alice']);

        // Site 1: mail (including unsent and too-old), bookings, enquiries (including spam and too-old)
        $db->insert('mail', ['recipient' => 'a@example.com', 'subject' => 'M0', 'created_at' => $m0, 'sent_at' => $m0]);
        $db->insert('mail', ['recipient' => 'b@example.com', 'subject' => 'Unsent', 'created_at' => $m0, 'sent_at' => null]);
        $db->insert('mail', ['recipient' => 'c@example.com', 'subject' => 'M5', 'created_at' => $m5, 'sent_at' => $m5]);
        $db->insert('mail', ['recipient' => 'd@example.com', 'subject' => 'Old', 'created_at' => $tooOld, 'sent_at' => $tooOld]);
        $db->insert('bookings', ['service_id' => $svc1, 'staff_id' => $stf1, 'starts_at' => $m0, 'ends_at' => $m0, 'name' => 'B0', 'status' => 'confirmed', 'token_hash' => hash('sha256', 'u0'), 'created_at' => $m0]);
        $db->insert('bookings', ['service_id' => $svc1, 'staff_id' => $stf1, 'starts_at' => $m11, 'ends_at' => $m11, 'name' => 'B11', 'status' => 'done', 'token_hash' => hash('sha256', 'u11'), 'created_at' => $m11]);
        $db->insert('bookings', ['service_id' => $svc1, 'staff_id' => $stf1, 'starts_at' => $tooOld, 'ends_at' => $tooOld, 'name' => 'BOld', 'status' => 'done', 'token_hash' => hash('sha256', 'uold'), 'created_at' => $tooOld]);
        $db->insert('enquiries', ['created_at' => $m0, 'form' => 'f', 'data' => '{}', 'status' => 0, 'category' => 'sales']);
        $db->insert('enquiries', ['created_at' => $m0, 'form' => 'f', 'data' => '{}', 'status' => 0, 'category' => 'spam']);
        $db->insert('enquiries', ['created_at' => $m5, 'form' => 'f', 'data' => '{}', 'status' => 2, 'category' => 'support']);
        $db->insert('enquiries', ['created_at' => $tooOld, 'form' => 'f', 'data' => '{}', 'status' => 0, 'category' => 'sales']);

        // Site 2: one enquiry in month 0
        $site2->insert('enquiries', ['created_at' => $m0, 'form' => 'f', 'data' => '{}', 'status' => 0, 'category' => 'sales']);

        [$rows, $totalQueries] = $this->countPdoQueries(fn (): array => SiteHealth::usageRows($db, 'Acme', 12));

        $this->assertCount(24, $rows);
        // Site 1: month 0, month 5, month 11
        $this->assertSame(['Acme', substr($months[0], 0, 7), 1, 1, 1], [$rows[0][0], $rows[0][2], $rows[0][4], $rows[0][5], $rows[0][6]]);
        $this->assertIsInt($rows[0][3]);
        $this->assertSame('', $rows[1][3], 'storage is only placed on the current month row');
        $this->assertSame([substr($months[5], 0, 7), 1, 0, 1], [$rows[5][2], $rows[5][4], $rows[5][5], $rows[5][6]]);
        $this->assertSame([substr($months[11], 0, 7), 0, 1, 0], [$rows[11][2], $rows[11][4], $rows[11][5], $rows[11][6]]);
        // Site 2: month 0
        $this->assertSame(['Acme', 'Second', substr($months[0], 0, 7), 0, 0, 1], [$rows[12][0], $rows[12][1], $rows[12][2], $rows[12][4], $rows[12][5], $rows[12][6]]);
        if ($totalQueries !== null) {
            $this->assertLessThanOrEqual(10, $totalQueries, 'usageRows() runs 1 site list query + 4 queries per site regardless of month count');
        }
    }

    public function testSiteHealthSiteReturnsCountsInOneQuery(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $db->insert('enquiries', ['created_at' => $now, 'form' => 'f', 'data' => '{}', 'status' => 0, 'category' => 'sales']);
        $db->insert('enquiries', ['created_at' => $now, 'form' => 'f', 'data' => '{}', 'status' => 1, 'category' => 'support']);
        $db->insert('enquiries', ['created_at' => $now, 'form' => 'f', 'data' => '{}', 'status' => 2, 'category' => 'sales']);
        $db->insert('enquiries', ['created_at' => $now, 'form' => 'f', 'data' => '{}', 'status' => 0, 'category' => 'spam']);
        $db->insert('enquiries', ['created_at' => $now, 'form' => 'f', 'data' => '{}', 'status' => 0, 'category' => 'sales', 'deleted_at' => $now]);
        $db->insert('broken_links', ['kind' => 'page', 'target_id' => 1, 'url' => '/gone-1', 'status' => 404, 'checked_at' => $now]);
        $db->insert('broken_links', ['kind' => 'page', 'target_id' => 2, 'url' => '/gone-2', 'status' => 404, 'checked_at' => $now]);

        $db->queryCount = 0;
        $health = SiteHealth::site($db);

        $this->assertSame(['enquiries' => 2, 'broken_links' => 2], $health);
        $this->assertSame(1, $db->queryCount);
    }

    public function testDashboardLoadComputesRealStateWithBoundedQueries(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $twoDaysAgo = date('Y-m-d H:i:s', strtotime('-2 days'));
        $today = date('Y-m-d');

        $db->insert('enquiries', ['created_at' => $twoDaysAgo, 'form' => 'contact', 'data' => '{}', 'status' => 0, 'category' => 'sales']);
        $db->insert('enquiries', ['created_at' => $now, 'form' => 'contact', 'data' => '{}', 'status' => 0, 'category' => 'sales']);
        $db->insert('enquiries', ['created_at' => $now, 'form' => 'contact', 'data' => '{}', 'status' => 1, 'category' => 'sales']);
        $db->insert('pages', ['title' => 'Home', 'slug' => 'home-dash', 'text' => 'Hello', 'visible' => true, 'description' => '']);
        $db->insert('pages', ['title' => 'Privacy policy', 'slug' => 'privacy-policy', 'text' => 'Policy for [COMPANY]', 'visible' => false]);
        $db->insert('stats_days', ['day' => $today, 'visits' => 42, 'views' => 90]);

        $app = new App(['db' => $this->dbConfig()], new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'localhost', 'SCRIPT_NAME' => '/admin.php']), null, $db);
        $app->settings()->get('site_name'); // preload settings as respond() does

        $modules = [
            'stats' => \Talea\Admin\Modules\Stats::class,
            'enquiries' => \Talea\Admin\Modules\Enquiries::class,
            'pages' => \Talea\Admin\Modules\Pages::class,
            'appearance' => \Talea\Admin\Modules\Appearance::class,
        ];

        $db->queryCount = 0;
        $view = Dashboard::load($app, $modules);

        $this->assertSame('privacy_policy', $view['up_next']['key']);
        $this->assertSame(['site_appearance', 'seo_descriptions'], array_column($view['open_items'], 'key'));
        $this->assertSame(3, $view['open_count']);
        $this->assertSame(42, $view['site']['visits_30d']);
        $this->assertSame('enquiries', $view['activity'][0]['key']);
        $this->assertSame('2 new enquiries', $view['activity'][0]['title']);
        $this->assertLessThanOrEqual(13, $db->queryCount, 'Dashboard::load() runs a bounded number of queries');
    }

    /** TALEA-217: an author's unpublished draft appears once (news_awaiting), not twice via PendingReview news_drafts. */
    public function testAuthorNewsDraftAppearsOnlyOnceInActivity(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $adminId = $db->insert('users', ['username' => 'admin_217', 'name' => 'Admin', 'email' => 'admin217@example.test', 'password' => 'x', 'admin' => 2]);
        $authorId = $db->insert('users', ['username' => 'author_217', 'name' => 'Author', 'email' => 'author217@example.test', 'password' => 'x', 'admin' => 0]);
        $catId = $db->insert('categories', ['name' => 'News', 'slug' => 'news-217', 'description' => '']);
        $db->insert('news', [
            'slug' => 'author-draft-217',
            'title' => 'Author draft',
            'intro' => '<p>Intro</p>',
            'text' => '<p>Body</p>',
            'category_id' => $catId,
            'author_id' => $authorId,
            'published_at' => $now,
            'edited_at' => $now,
            'visible' => false,
        ]);

        $app = new App(['db' => $this->dbConfig()], new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'localhost', 'SCRIPT_NAME' => '/admin.php']), null, $db);
        // Simulate signed-in admin via reflection on Auth::$user
        $auth = $app->auth();
        $authRef = new \ReflectionProperty($auth, 'user');
        $authRef->setValue($auth, ['user_id' => $adminId, 'username' => 'admin_217', 'admin' => 2, 'public_id' => 'adm-217']);

        $modules = ['news' => \Talea\Admin\Modules\News::class];
        $view = Dashboard::load($app, $modules);
        $kinds = array_column($view['activity'], 'kind');

        $this->assertContains('news_awaiting', $kinds, 'author draft is shown as news_awaiting');
        $this->assertNotContains('news_drafts', $kinds, 'author draft must not be duplicated as news_drafts');

        // A draft with author_id NULL (e.g. from site transfer or import) must remain visible in news_drafts
        $db->insert('news', [
            'slug' => 'imported-draft-217',
            'title' => 'Imported draft',
            'intro' => '<p>Intro</p>',
            'text' => '<p>Body</p>',
            'category_id' => $catId,
            'author_id' => null,
            'published_at' => $now,
            'edited_at' => $now,
            'visible' => false,
        ]);
        $viewWithNullAuthor = Dashboard::load($app, $modules);
        $byKindNull = array_column($viewWithNullAuthor['activity'], null, 'kind');
        $this->assertArrayHasKey('news_awaiting', $byKindNull);
        $this->assertArrayHasKey('news_drafts', $byKindNull, 'draft with NULL author_id must not be dropped when an author draft is awaiting publication');
        $this->assertStringContainsString('1', $byKindNull['news_drafts']['short_meta'], 'NULL-author draft is counted');
        $this->assertSame('Imported draft', $byKindNull['news_drafts']['description']);

        // Adding an admin's own draft counts both non-author drafts (NULL-author + admin) without counting the author's draft
        $db->insert('news', [
            'slug' => 'admin-draft-217',
            'title' => 'Admin draft',
            'intro' => '<p>Intro</p>',
            'text' => '<p>Body</p>',
            'category_id' => $catId,
            'author_id' => $adminId,
            'published_at' => $now,
            'edited_at' => $now,
            'visible' => false,
        ]);
        $viewBoth = Dashboard::load($app, $modules);
        $byKind = array_column($viewBoth['activity'], null, 'kind');
        $this->assertArrayHasKey('news_awaiting', $byKind);
        $this->assertArrayHasKey('news_drafts', $byKind);
        $this->assertStringContainsString('2', $byKind['news_drafts']['short_meta'], 'both NULL-author and admin drafts are counted');
        $this->assertStringContainsString('Admin draft', $byKind['news_drafts']['description']);
        $this->assertStringContainsString('Imported draft', $byKind['news_drafts']['description']);
        $this->assertStringNotContainsString('Author draft', $byKind['news_drafts']['description']);
    }

    public function testDashboardLoadLogsSectionFailureToErrorLog(): void
    {
        $db = $this->db();
        $inTx = $db->pdo()->inTransaction();
        if ($inTx) {
            $db->pdo()->rollBack();
        }
        $direct = \Talea\Core\Db::fromConfig($this->dbConfig());
        $logFile = \Talea\Core\ErrorReport::LOG;
        $beforeSize = is_file($logFile) ? (int) filesize($logFile) : 0;

        $table = $direct->dialect()->quote($direct->table('not_found'));
        $backup = $direct->dialect()->quote($direct->table('not_found_missing_test'));
        $backupBare = $direct->dialect()->quote('tl_not_found_missing_test');
        $renameSql = $this->isPostgres() || $this->isSqlite()
            ? ["ALTER TABLE {$table} RENAME TO {$backupBare}", "ALTER TABLE {$backup} RENAME TO " . $direct->dialect()->quote($direct->table('not_found'))]
            : ["ALTER TABLE {$table} RENAME TO {$backup}", "ALTER TABLE {$backup} RENAME TO {$table}"];

        $direct->run($renameSql[0]);
        try {
            $app = new App(['db' => $this->dbConfig()], new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'localhost', 'SCRIPT_NAME' => '/admin.php']), null, $direct);
            $app->settings()->get('site_name');

            $view = Dashboard::load($app, [
                'pages' => \Talea\Admin\Modules\Pages::class,
                'missing_pages' => \Talea\Admin\Modules\MissingPages::class,
                'stats' => \Talea\Admin\Modules\Stats::class,
            ]);

            $this->assertTrue($view['errors']['tasks']);
            $this->assertFalse($view['errors']['activity']);
            $this->assertFalse($view['errors']['site']);
            $this->assertFileExists($logFile);
            $added = (string) file_get_contents($logFile, false, null, $beforeSize);
            $this->assertStringContainsString('PDOException', $added, 'caught section failure is written to the error log');
        } finally {
            $direct->run($renameSql[1]);
            if (is_file($logFile) && $beforeSize === 0) {
                @unlink($logFile);
            } elseif (is_file($logFile)) {
                @file_put_contents($logFile, (string) file_get_contents($logFile, false, null, 0, $beforeSize));
            }
            if ($inTx) {
                $db->pdo()->beginTransaction();
            }
        }
    }
}
