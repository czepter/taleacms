<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use ReflectionMethod;
use ReflectionProperty;
use Talea\Admin\Kernel;
use Talea\Admin\Modules\Enquiries;
use Talea\Admin\Modules\Media;
use Talea\Admin\Modules\News;
use Talea\Admin\Modules\Pages;
use Talea\Admin\Modules\Seo;
use Talea\Admin\Modules\Sites as SitesModule;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Connectors;
use Talea\Core\Db;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\MediaUsage;
use Talea\Core\Migrator;
use Talea\Core\Request;
use Talea\Core\Routes;
use Talea\Core\SearchData;
use Talea\Core\Settings;
use Talea\Core\Sites;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies exact count parity and reduced query counts for the consolidated admin list queries:
 * Enquiries (single-site and multisite), News (admin and author scope, filtered vs unfiltered),
 * Pages (list counts + language-independent trash + batched website translations), Seo (counts +
 * batched connector checks), and Media / MediaUsage (dangling deleted attachment IDs and pageTotal).
 */
#[Group('integration')]
#[CoversClass(Enquiries::class)]
#[CoversClass(News::class)]
#[CoversClass(Pages::class)]
#[CoversClass(Seo::class)]
#[CoversClass(Connectors::class)]
#[CoversClass(Media::class)]
#[CoversClass(MediaUsage::class)]
final class AdminListCountsTest extends DatabaseTestCase
{
    private const string CACHE_SITE = 'admin_list_counts_';

    private static bool $secondSite = false;

    /** @var string|false */
    private string|false $prevMultisite = false;

    protected function setUp(): void
    {
        // Create the second site's tables once before any test transaction (DDL commits on MySQL)
        if (!self::$secondSite) {
            try {
                $config = $this->dbConfig();
            } catch (\LogicException) {
                $config = null;
            }
            if ($config !== null) {
                Sites::add($this->db(), 'Second Site', 'second-site');
                Migrator::migrate($config);
                self::$secondSite = true;
            }
        }
        parent::setUp();
        $this->prevMultisite = getenv('TALEA_MULTISITE');
        putenv('TALEA_MULTISITE');
        $this->resetMultisiteCaches();
        Cache::useSite(self::CACHE_SITE);
        Cache::clear();
        Language::set('en', 'admin-');
        (new ReflectionProperty(Routes::class, 'news'))->setValue(null, 'news');
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Routes::class, 'news'))->setValue(null, null);
        putenv($this->prevMultisite === false ? 'TALEA_MULTISITE' : 'TALEA_MULTISITE=' . $this->prevMultisite);
        $this->resetMultisiteCaches();
        Cache::clear();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$secondSite = false;
        parent::tearDownAfterClass();
    }

    private function resetMultisiteCaches(): void
    {
        (new ReflectionProperty(SitesModule::class, 'switchers'))->setValue(null, []);
        Sites::forgetCurrent();
    }

    /** @return array<string, mixed> */
    private function createUser(string $username, int $level): array
    {
        $id = $this->db()->insert('users', [
            'username' => $username,
            'name' => ucfirst($username),
            'email' => $username . '@example.test',
            'password' => password_hash('secret123', PASSWORD_DEFAULT),
            'admin' => $level,
        ]);

        return (array) $this->db()->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $userRow
     * @param array<string, mixed>|null $site
     */
    private function adminApp(array $query, array $userRow, ?array $site = null): App
    {
        $app = new App(
            ['db' => $this->dbConfig()],
            new Request($query, [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/admin.php?' . http_build_query($query),
                'HTTP_HOST' => 'example.test',
                'SCRIPT_NAME' => '/admin.php',
            ]),
            $site,
            $this->db(),
        );
        $app->request->setOrigin('https://example.test');
        (new ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        $_SESSION['_csrf'] = 'test-csrf-token';
        (new ReflectionProperty($app->auth(), 'user'))->setValue($app->auth(), $userRow);
        $app->settings()->get('site_name'); // preload settings cache as in a real request

        return $app;
    }

    /**
     * Renders an admin module action while isolating the module's own queries (before Kernel::page()
     * renders the global admin shell) by calling the module and capturing query count around the
     * full handle() call, plus a baseline comparison where applicable.
     *
     * @param class-string<\Talea\Admin\Module> $moduleClass
     * @param array<string, string> $query
     * @param array<string, mixed> $userRow
     * @param array<string, mixed>|null $site
     * @return array{status: int, body: string, queries: int}
     */
    private function runModule(string $moduleClass, string $action, array $query, array $userRow, ?array $site = null): array
    {
        $app = $this->adminApp($query, $userRow, $site);
        $kernel = new Kernel($app);
        // Pre-warm kernel modules list and clear cross-call memos so every call starts from an identical baseline
        $kernel->modules();
        $this->resetMultisiteCaches();
        $db = $this->db();
        (new ReflectionProperty(Db::class, 'publicIds'))->setValue($db, []);
        (new ReflectionProperty(Db::class, 'internalIds'))->setValue($db, []);
        $db->queryCount = 0;
        $response = (new $moduleClass($kernel))->handle($action);

        return ['status' => $response->status, 'body' => $response->body, 'queries' => $db->queryCount];
    }

    /** Extracts `<a ...>Label <span class="list-tab-count"...>N</span></a>` from rendered HTML. */
    private function tabCount(string $html, string $label): ?int
    {
        if (preg_match('~>' . preg_quote($label, '~') . ' <span class="list-tab-count"[^>]*>(\d+)</span></a>~', $html, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    /** Extracts `<span class="page-count">N</span>` from the admin list header. */
    private function headCount(string $html): ?int
    {
        if (preg_match('~<span class="page-count">(\d+)</span>~', $html, $m) === 1) {
            return (int) $m[1];
        }

        return null;
    }

    private function railCount(string $html, string $label): ?int
    {
        if (preg_match('~<span class="label">' . preg_quote($label, '~') . '</span><span class="media-rail-count[^"]*">([^<]+)</span>~', $html, $m) === 1) {
            return (int) preg_replace('/\D+/', '', $m[1]);
        }

        return null;
    }

    public function testEnquiriesSingleSiteCountsAndQueryCount(): void
    {
        $db = $this->db();
        $admin = $this->createUser('enq_admin', Auth::ADMIN);
        $settings = new Settings($db);
        Extensions::save($settings, ['enquiries']);
        $now = date('Y-m-d H:i:s');

        // 1. Empty table: COALESCE(SUM(...), 0) must return 0 for every count
        $empty = $this->runModule(Enquiries::class, 'list', ['module' => 'enquiries'], $admin);
        $this->assertSame(200, $empty['status']);
        $this->assertSame(0, $this->tabCount($empty['body'], 'To do'));
        $this->assertSame(0, $this->tabCount($empty['body'], 'Waiting for the customer'));
        $this->assertSame(0, $this->tabCount($empty['body'], 'Spam'));
        $this->assertSame(0, $this->tabCount($empty['body'], 'Trash'));

        // 2. Populated table covering all statuses, spam, trash, assignment, and search
        $insert = fn (array $extra): int => $db->insert('enquiries', $extra + [
            'created_at' => $now,
            'form' => 'Contact',
            'page' => '/contact',
            'topic' => '',
            'email' => 'visitor@example.test',
            'status' => 0,
            'category' => '',
            'data' => json_encode([['Message', 'Hello world']]),
            'note' => '',
        ]);

        $insert(['email' => 'new-assigned@example.test', 'status' => 0, 'assigned_to' => $admin['user_id']]);
        $insert(['email' => 'read-needle@example.test', 'status' => 1, 'note' => 'special-needle']);
        $insert(['email' => 'waiting1@example.test', 'status' => 3, 'waiting_since' => $now]);
        $insert(['email' => 'waiting2@example.test', 'status' => 3, 'waiting_since' => $now, 'assigned_to' => $admin['user_id']]);
        $insert(['email' => 'resolved@example.test', 'status' => 2]);
        $insert(['email' => 'spam1@example.test', 'status' => 0, 'category' => 'spam']);
        $insert(['email' => 'spam-waiting@example.test', 'status' => 3, 'category' => 'spam']); // spam is excluded from waiting count
        $insert(['email' => 'trashed@example.test', 'status' => 3, 'deleted_at' => $now]);
        $insert(['email' => 'trashed-spam@example.test', 'status' => 0, 'category' => 'spam', 'deleted_at' => $now]);

        // Default To do tab (status IN (0, 1), non-spam, non-trashed) = 2 (new-assigned, read-needle)
        // Waiting (non-spam, non-trashed) = 2; Spam (non-trashed) = 2; Trash (all trashed, including spam) = 2
        $todoRes = $this->runModule(Enquiries::class, 'list', ['module' => 'enquiries'], $admin);
        $this->assertSame(200, $todoRes['status']);
        $this->assertSame(2, $this->tabCount($todoRes['body'], 'To do'));
        $this->assertSame(2, $this->tabCount($todoRes['body'], 'Waiting for the customer'));
        $this->assertSame(2, $this->tabCount($todoRes['body'], 'Spam'));
        $this->assertSame(2, $this->tabCount($todoRes['body'], 'Trash'));
        $this->assertStringContainsString('new-assigned@example.test', $todoRes['body']);
        $this->assertStringContainsString('read-needle@example.test', $todoRes['body']);
        $this->assertStringNotContainsString('waiting1@example.test', $todoRes['body']);
        $this->assertStringNotContainsString('resolved@example.test', $todoRes['body']);
        $this->assertStringNotContainsString('spam1@example.test', $todoRes['body']);
        $this->assertStringNotContainsString('trashed@example.test', $todoRes['body']);

        // Waiting tab (status = 3, non-spam, non-trashed) = 2
        $waitingRes = $this->runModule(Enquiries::class, 'list', ['module' => 'enquiries', 'status' => 'waiting'], $admin);
        $this->assertSame(200, $waitingRes['status']);
        $this->assertSame(2, $this->tabCount($waitingRes['body'], 'Waiting for the customer'));
        $this->assertStringContainsString('waiting1@example.test', $waitingRes['body']);
        $this->assertStringNotContainsString('resolved@example.test', $waitingRes['body']);

        // Mine filter (assigned_to = admin) = 2
        $mineRes = $this->runModule(Enquiries::class, 'list', ['module' => 'enquiries', 'status' => 'mine'], $admin);
        $this->assertSame(200, $mineRes['status']);
        $this->assertStringContainsString('new-assigned@example.test', $mineRes['body']);
        $this->assertStringContainsString('waiting2@example.test', $mineRes['body']);
        $this->assertStringNotContainsString('waiting1@example.test', $mineRes['body']);

        // Search filter narrows rows while preserving global tab counts (todo=2, waiting=2, spam=2, trash=2)
        $searchRes = $this->runModule(Enquiries::class, 'list', ['module' => 'enquiries', 'search' => 'special-needle'], $admin);
        $this->assertSame(200, $searchRes['status']);
        $this->assertStringContainsString('read-needle@example.test', $searchRes['body']);
        $this->assertStringNotContainsString('new-assigned@example.test', $searchRes['body']);
        $this->assertSame(2, $this->tabCount($searchRes['body'], 'To do'));
        $this->assertSame(2, $this->tabCount($searchRes['body'], 'Waiting for the customer'));
        $this->assertSame(2, $this->tabCount($searchRes['body'], 'Spam'));
        $this->assertSame(2, $this->tabCount($searchRes['body'], 'Trash'));

        // Verify query count is identical between empty and populated and stays tightly bounded
        // (1 list query + 1 consolidated count query + 1 users query + layout queries)
        $this->assertSame($empty['queries'], $todoRes['queries']);
        $this->assertLessThanOrEqual(12, $todoRes['queries'], 'Single-site Enquiries list uses 1 consolidated count query');
    }

    public function testEnquiriesMultisiteCountsAndQueryCount(): void
    {
        putenv('TALEA_MULTISITE=1');
        $db = $this->db();
        $site2 = $db->forSite('tl2_');
        $now = date('Y-m-d H:i:s');

        $db->run('UPDATE {sites} SET status = ?, ready_at = ? WHERE prefix = ?', ['live', $now, 'tl2_']);
        $db->insert('site_domains', ['site_id' => 1, 'host' => 'site1.example.test', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);
        $site2Id = (int) $db->value('SELECT site_id FROM {sites} WHERE prefix = ?', ['tl2_']);
        $db->insert('site_domains', ['site_id' => $site2Id, 'host' => 'site2.example.test', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);

        $admin = $this->createUser('ms_admin', Auth::ADMIN);
        $settings = new Settings($db);
        Extensions::save($settings, ['enquiries']);
        $site1 = ['site_id' => 1, 'prefix' => 'tl_', 'status' => 'live'];

        // 1. Empty tables across both sites: UNION ALL with COALESCE returns 0s
        $emptyAll = $this->runModule(Enquiries::class, 'list', ['module' => 'enquiries', 'sites' => 'all'], $admin, $site1);
        $this->assertSame(200, $emptyAll['status']);
        $this->assertSame(0, $this->tabCount($emptyAll['body'], 'To do'));
        $this->assertSame(0, $this->tabCount($emptyAll['body'], 'Waiting for the customer'));
        $this->assertSame(0, $this->tabCount($emptyAll['body'], 'Spam'));
        $this->assertSame(0, $this->tabCount($emptyAll['body'], 'Trash'));

        // 2. Populate enquiries on both site 1 and site 2
        $base = [
            'created_at' => $now, 'form' => 'Contact', 'page' => '/contact', 'topic' => '',
            'data' => json_encode([['Message', 'Hi']]), 'note' => '',
        ];
        $db->insert('enquiries', ['email' => 's1-open@example.test', 'status' => 0, 'category' => ''] + $base);
        $db->insert('enquiries', ['email' => 's1-wait@example.test', 'status' => 3, 'waiting_since' => $now, 'category' => ''] + $base);
        $db->insert('enquiries', ['email' => 's1-spam@example.test', 'status' => 0, 'category' => 'spam'] + $base);
        $db->insert('enquiries', ['email' => 's1-trash@example.test', 'status' => 1, 'category' => '', 'deleted_at' => $now] + $base);

        $site2->insert('enquiries', ['email' => 's2-open@example.test', 'status' => 1, 'category' => '', 'note' => 'multi-needle'] + $base);
        $site2->insert('enquiries', ['email' => 's2-wait1@example.test', 'status' => 3, 'waiting_since' => $now, 'category' => ''] + $base);
        $site2->insert('enquiries', ['email' => 's2-wait2@example.test', 'status' => 3, 'waiting_since' => $now, 'category' => ''] + $base);
        $site2->insert('enquiries', ['email' => 's2-spam@example.test', 'status' => 0, 'category' => 'spam'] + $base);
        $site2->insert('enquiries', ['email' => 's2-trash1@example.test', 'status' => 0, 'category' => '', 'deleted_at' => $now] + $base);
        $site2->insert('enquiries', ['email' => 's2-trash2@example.test', 'status' => 0, 'category' => 'spam', 'deleted_at' => $now] + $base);

        // Combined across sites: todo = 1 + 1 = 2, waiting = 1 + 2 = 3, spam = 1 + 1 = 2, trash = 1 + 2 = 3
        $popAll = $this->runModule(Enquiries::class, 'list', ['module' => 'enquiries', 'sites' => 'all'], $admin, $site1);
        $this->assertSame(200, $popAll['status']);
        $this->assertSame(2, $this->tabCount($popAll['body'], 'To do'));
        $this->assertSame(3, $this->tabCount($popAll['body'], 'Waiting for the customer'));
        $this->assertSame(2, $this->tabCount($popAll['body'], 'Spam'));
        $this->assertSame(3, $this->tabCount($popAll['body'], 'Trash'));
        $this->assertStringContainsString('s1-open@example.test', $popAll['body']);
        $this->assertStringContainsString('s2-open@example.test', $popAll['body']);

        // Search across sites binds parameters cleanly per UNION branch while preserving global tab sums
        $searchAll = $this->runModule(Enquiries::class, 'list', ['module' => 'enquiries', 'sites' => 'all', 'search' => 'multi-needle'], $admin, $site1);
        $this->assertSame(200, $searchAll['status']);
        $this->assertStringContainsString('s2-open@example.test', $searchAll['body']);
        $this->assertStringNotContainsString('s1-open@example.test', $searchAll['body']);
        $this->assertSame(2, $this->tabCount($searchAll['body'], 'To do'));
        $this->assertSame(3, $this->tabCount($searchAll['body'], 'Waiting for the customer'));
        $this->assertSame(2, $this->tabCount($searchAll['body'], 'Spam'));
        $this->assertSame(3, $this->tabCount($searchAll['body'], 'Trash'));

        // Same query count whether empty, populated, or searching
        $this->assertSame($emptyAll['queries'], $popAll['queries']);
        $this->assertSame($popAll['queries'], $searchAll['queries']);
    }

    public function testNewsCountsAuthorScopeAndFilteredVsUnfilteredQueryCount(): void
    {
        $db = $this->db();
        $admin = $this->createUser('news_admin', Auth::ADMIN);
        $author = $this->createUser('news_author', Auth::AUTHOR);
        $db->insert('user_permissions', ['user_id' => $author['user_id'], 'module' => 'news']);

        $settings = new Settings($db);
        Extensions::save($settings, ['news', 'languages']);
        $settings->set('site_language', 'en');
        $settings->set('additional_languages', 'de');

        // Empty table sanity check
        $emptyAdmin = $this->runModule(News::class, 'list', ['module' => 'news'], $admin);
        $this->assertSame(200, $emptyAdmin['status']);
        $this->assertSame(0, $this->tabCount($emptyAdmin['body'], 'All'));
        $this->assertSame(0, $this->tabCount($emptyAdmin['body'], 'Published'));
        $this->assertSame(0, $this->tabCount($emptyAdmin['body'], 'Scheduled'));
        $this->assertSame(0, $this->tabCount($emptyAdmin['body'], 'Drafts'));
        $this->assertSame(0, $this->tabCount($emptyAdmin['body'], 'Trash'));
        $this->assertNull($this->tabCount($emptyAdmin['body'], 'Awaiting publication'));

        $catEn = $db->insert('categories', ['name' => 'General', 'slug' => 'general', 'description' => '', 'language' => '']);
        $catDe = $db->insert('categories', ['name' => 'Allgemein', 'slug' => 'allgemein', 'description' => '', 'language' => 'de']);
        $past = date('Y-m-d H:i:s', time() - 3600);
        $future = date('Y-m-d H:i:s', time() + 86400);
        $now = date('Y-m-d H:i:s');

        $addNews = fn (array $row): int => $db->insert('news', $row + [
            'intro' => '', 'text' => '', 'category_id' => $catEn, 'language' => '',
            'published_at' => $past, 'visible' => 1, 'author_id' => $admin['user_id'],
        ]);

        // Admin items: 2 published (1 EN, 1 DE), 1 scheduled, 1 draft, 1 trashed
        $addNews(['title' => 'Admin Live EN', 'slug' => 'admin-live-en']);
        $addNews(['title' => 'Admin Live DE', 'slug' => 'admin-live-de', 'category_id' => $catDe, 'language' => 'de']);
        $addNews(['title' => 'Admin Scheduled', 'slug' => 'admin-scheduled', 'published_at' => $future]);
        $addNews(['title' => 'Admin Draft', 'slug' => 'admin-draft', 'visible' => 0]);
        $addNews(['title' => 'Admin Trash', 'slug' => 'admin-trash', 'visible' => 0, 'deleted_at' => $now]);

        // Author items: 1 published, 2 drafts (both await publication!), 1 trashed
        $addNews(['title' => 'Author Live', 'slug' => 'author-live', 'author_id' => $author['user_id']]);
        $addNews(['title' => 'Author Draft 1', 'slug' => 'author-draft-1', 'visible' => 0, 'author_id' => $author['user_id']]);
        $addNews(['title' => 'Author Draft 2', 'slug' => 'author-draft-2', 'visible' => 0, 'author_id' => $author['user_id']]);
        $addNews(['title' => 'Author Trash', 'slug' => 'author-trash', 'visible' => 0, 'author_id' => $author['user_id'], 'deleted_at' => $now]);

        // Admin unfiltered: All=7, Published=3, Scheduled=1, Drafts=3, Awaiting=2, Trash=2
        $adminUnfiltered = $this->runModule(News::class, 'list', ['module' => 'news'], $admin);
        $this->assertSame(200, $adminUnfiltered['status']);
        $this->assertSame(7, $this->tabCount($adminUnfiltered['body'], 'All'));
        $this->assertSame(3, $this->tabCount($adminUnfiltered['body'], 'Published'));
        $this->assertSame(1, $this->tabCount($adminUnfiltered['body'], 'Scheduled'));
        $this->assertSame(3, $this->tabCount($adminUnfiltered['body'], 'Drafts'));
        $this->assertSame(2, $this->tabCount($adminUnfiltered['body'], 'Awaiting publication'));
        $this->assertSame(2, $this->tabCount($adminUnfiltered['body'], 'Trash'));

        // Admin on status tab (still unfiltered -> reuses tab count, same query count as default tab!)
        $adminAwaiting = $this->runModule(News::class, 'list', ['module' => 'news', 'status' => 'awaiting_publication'], $admin);
        $this->assertSame(200, $adminAwaiting['status']);
        $this->assertStringContainsString('Author Draft 1', $adminAwaiting['body']);
        $this->assertStringNotContainsString('Admin Draft', $adminAwaiting['body']);
        $this->assertSame($adminUnfiltered['queries'], $adminAwaiting['queries'], 'Status tab without extra filters reuses consolidated tab count');

        // Admin filtered by search -> runs +1 query for narrowed $total while tab counts stay global
        $adminFiltered = $this->runModule(News::class, 'list', ['module' => 'news', 'search' => 'Admin Live DE'], $admin);
        $this->assertSame(200, $adminFiltered['status']);
        $this->assertStringContainsString('Admin Live DE', $adminFiltered['body']);
        $this->assertStringNotContainsString('Admin Live EN', $adminFiltered['body']);
        $this->assertSame(7, $this->tabCount($adminFiltered['body'], 'All'));
        $this->assertSame($adminUnfiltered['queries'] + 1, $adminFiltered['queries'], 'Filtered News list runs exactly 1 additional COUNT(*) query');

        // Non-admin author: sees only own items (All=3, Published=1, Scheduled=0, Drafts=2, Trash=1, no Awaiting tab)
        $authorUnfiltered = $this->runModule(News::class, 'list', ['module' => 'news'], $author);
        $this->assertSame(200, $authorUnfiltered['status']);
        $this->assertSame(3, $this->tabCount($authorUnfiltered['body'], 'All'));
        $this->assertSame(1, $this->tabCount($authorUnfiltered['body'], 'Published'));
        $this->assertSame(0, $this->tabCount($authorUnfiltered['body'], 'Scheduled'));
        $this->assertSame(2, $this->tabCount($authorUnfiltered['body'], 'Drafts'));
        $this->assertSame(1, $this->tabCount($authorUnfiltered['body'], 'Trash'));
        $this->assertNull($this->tabCount($authorUnfiltered['body'], 'Awaiting publication'));
        $this->assertStringContainsString('Author Live', $authorUnfiltered['body']);
        $this->assertStringNotContainsString('Admin Live EN', $authorUnfiltered['body']);

        // Author filtered runs +1 query compared to author unfiltered
        $authorFiltered = $this->runModule(News::class, 'list', ['module' => 'news', 'search' => 'Author Draft 1'], $author);
        $this->assertSame(200, $authorFiltered['status']);
        $this->assertSame($authorUnfiltered['queries'] + 1, $authorFiltered['queries']);
    }

    public function testPagesListCountsIncludeAllLanguagesInTrashAndWebsiteBatchesTranslations(): void
    {
        $db = $this->db();
        $admin = $this->createUser('pages_admin', Auth::ADMIN);
        $settings = new Settings($db);
        $settings->set('site_url', 'https://example.test');
        $settings->set('site_language', 'en');
        $settings->set('additional_languages', 'de,fr,es');
        Extensions::save($settings, ['languages']); // keep page_check off for crisp count testing

        $now = date('Y-m-d H:i:s');
        $draftBuild = (string) json_encode(['v' => 1, 'children' => []]);

        // Default language ('') pages: 2 published (1 with draft, 1 layout_pending), 1 hidden, 2 trashed
        $homeId = $db->insert('pages', ['title' => 'Home EN', 'slug' => 'home', 'language' => '', 'text' => '', 'visible' => 1, 'build_draft' => $draftBuild, 'updated_at' => $now]);
        $settings->set('home_page', (string) $homeId);
        $db->insert('pages', ['title' => 'About EN', 'slug' => 'about', 'language' => '', 'text' => '', 'visible' => 1, 'layout_pending' => true, 'updated_at' => $now]);
        $db->insert('pages', ['title' => 'Hidden EN', 'slug' => 'hidden-en', 'language' => '', 'text' => '', 'visible' => 0, 'updated_at' => $now]);
        $db->insert('pages', ['title' => 'Trash EN 1', 'slug' => 'trash-en-1', 'language' => '', 'text' => '', 'visible' => 0, 'deleted_at' => $now]);
        $db->insert('pages', ['title' => 'Trash EN 2', 'slug' => 'trash-en-2', 'language' => '', 'text' => '', 'visible' => 0, 'deleted_at' => $now]);

        // German ('de') pages: 1 published translation of Home, 1 hidden, 1 trashed
        $db->insert('pages', ['title' => 'Start DE', 'slug' => 'start', 'language' => 'de', 'translation_of' => $homeId, 'text' => '', 'visible' => 1, 'updated_at' => $now]);
        $db->insert('pages', ['title' => 'Hidden DE', 'slug' => 'hidden-de', 'language' => 'de', 'text' => '', 'visible' => 0, 'updated_at' => $now]);
        $db->insert('pages', ['title' => 'Trash DE', 'slug' => 'trash-de', 'language' => 'de', 'text' => '', 'visible' => 0, 'deleted_at' => $now]);

        // French ('fr') pages: 1 hidden translation of Home, 1 trashed
        $db->insert('pages', ['title' => 'Accueil FR', 'slug' => 'accueil', 'language' => 'fr', 'translation_of' => $homeId, 'text' => '', 'visible' => 0, 'updated_at' => $now]);
        $db->insert('pages', ['title' => 'Trash FR', 'slug' => 'trash-fr', 'language' => 'fr', 'text' => '', 'visible' => 0, 'deleted_at' => $now]);

        // Spanish ('es') trashed translation of Home (must NOT show as active translation, MUST count in inTrash!)
        $db->insert('pages', ['title' => 'Inicio ES', 'slug' => 'inicio', 'language' => 'es', 'translation_of' => $homeId, 'text' => '', 'visible' => 0, 'deleted_at' => $now]);

        // 1. All languages: total=6 (3 EN + 2 DE + 1 FR), published=3, hidden=3, changes=1, layout=1, inTrash=5 (2 EN + 1 DE + 1 FR + 1 ES)
        $allLang = $this->runModule(Pages::class, 'list', ['module' => 'pages'], $admin);
        $this->assertSame(200, $allLang['status']);
        $this->assertSame(6, $this->tabCount($allLang['body'], 'All'));
        $this->assertSame(3, $this->tabCount($allLang['body'], 'Published'));
        $this->assertSame(3, $this->tabCount($allLang['body'], 'Hidden'));
        $this->assertSame(1, $this->tabCount($allLang['body'], 'Unpublished changes'));
        $this->assertSame(1, $this->tabCount($allLang['body'], 'Layout not rebuilt'));
        $this->assertSame(5, $this->tabCount($allLang['body'], 'Trash'));

        // 2. Filtered by language=de: active counts are DE-only (total=2, published=1, hidden=1, changes=0),
        //    but Trash MUST still count ALL 5 trashed pages across EN, DE, FR, and ES!
        $deLang = $this->runModule(Pages::class, 'list', ['module' => 'pages', 'language' => 'de'], $admin);
        $this->assertSame(200, $deLang['status']);
        $this->assertSame(2, $this->tabCount($deLang['body'], 'All'));
        $this->assertSame(1, $this->tabCount($deLang['body'], 'Published'));
        $this->assertSame(1, $this->tabCount($deLang['body'], 'Hidden'));
        $this->assertSame(0, $this->tabCount($deLang['body'], 'Unpublished changes'));
        $this->assertSame(5, $this->tabCount($deLang['body'], 'Trash'), 'inTrash must count trashed pages across all languages even when language filter is active');
        $this->assertSame($allLang['queries'], $deLang['queries']);

        // 3. Pages::actionWebsite() with tab=page batches translation lookups across additional languages into 1 query
        $homePublicId = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$homeId]);
        $settings->set('additional_languages', 'de');
        $web1Lang = $this->runModule(Pages::class, 'website', ['module' => 'pages', 'action' => 'website', 'id' => $homePublicId, 'tab' => 'page'], $admin);
        $this->assertSame(200, $web1Lang['status']);

        $settings->set('additional_languages', 'de,fr,es,it,pl');
        $web5Langs = $this->runModule(Pages::class, 'website', ['module' => 'pages', 'action' => 'website', 'id' => $homePublicId, 'tab' => 'page'], $admin);
        $this->assertSame(200, $web5Langs['status']);
        $this->assertSame($web1Lang['queries'], $web5Langs['queries'], 'Website mode translations lookup must stay O(1) queries regardless of additional language count');

        // Verify translation statuses rendered for DE (Published), FR (hidden), ES (Create - its translation is trashed)
        $this->assertMatchesRegularExpression('~<b>DE</b><span>[^<]+</span>\s*<a class="status status-live"[^>]*>Published</a>~', $web5Langs['body']);
        $this->assertMatchesRegularExpression('~<b>FR</b><span>[^<]+</span>\s*<a class="status status-hidden"[^>]*>hidden</a>~', $web5Langs['body']);
        $this->assertMatchesRegularExpression('~<b>ES</b><span>[^<]+</span>\s*<a class="navigation"[^>]*>Create</a>~', $web5Langs['body']);
    }

    public function testSeoOverviewCountsAndBatchedConnectors(): void
    {
        $db = $this->db();
        $admin = $this->createUser('seo_admin', Auth::ADMIN);
        $settings = new Settings($db);
        $settings->set('site_url', 'https://example.test');
        Extensions::save($settings, ['redirects']);
        $now = date('Y-m-d H:i:s');

        // 1. Empty pages table + 2 active redirects + 1 inactive redirect -> pages=0, keywords=0, noDescription=0, redirects=2, connected=0
        $db->insert('redirects', ['from_path' => '/old-1', 'to_path' => '/new-1', 'active' => true, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => '/old-2', 'to_path' => '/new-2', 'active' => true, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => '/old-off', 'to_path' => '/new-off', 'active' => false, 'created_at' => $now]);

        $emptyPages = $this->runModule(Seo::class, 'list', ['module' => 'seo'], $admin);
        $this->assertSame(200, $emptyPages['status']);
        $this->assertStringContainsString('<strong>0 <small>of 0</small></strong><span>Pages with a focus keyword</span>', $emptyPages['body']);
        $this->assertStringContainsString('<strong>2</strong><span>Active redirects</span>', $emptyPages['body']);
        $this->assertStringNotContainsString('pages have no description.', $emptyPages['body']);
        $this->assertStringContainsString('not connected', $emptyPages['body']);

        // 2. Seed pages with mixed visibility, focus_keywords, description, noindex, deleted_at
        // Visible (4 total):
        //   p1: keyword + description (indexable) -> counts in pages, keywords
        //   p2: keyword + empty description (indexable) -> counts in pages, keywords, noDescription
        //   p3: no keyword + whitespace description (indexable) -> counts in pages, noDescription
        //   p4: no keyword + empty description + noindex=1 -> counts in pages only (noindex excluded from noDescription)
        // Excluded:
        //   p5: hidden (visible=0)
        //   p6: trashed (deleted_at set)
        $db->insert('pages', ['title' => 'P1', 'slug' => 'p1', 'text' => '', 'visible' => 1, 'focus_keywords' => 'bakery', 'description' => 'Fresh bread', 'noindex' => 0]);
        $db->insert('pages', ['title' => 'P2', 'slug' => 'p2', 'text' => '', 'visible' => 1, 'focus_keywords' => 'cakes', 'description' => '', 'noindex' => 0]);
        $db->insert('pages', ['title' => 'P3', 'slug' => 'p3', 'text' => '', 'visible' => 1, 'focus_keywords' => '', 'description' => '   ', 'noindex' => 0]);
        $db->insert('pages', ['title' => 'P4', 'slug' => 'p4', 'text' => '', 'visible' => 1, 'focus_keywords' => '', 'description' => '', 'noindex' => 1]);
        $db->insert('pages', ['title' => 'P5', 'slug' => 'p5', 'text' => '', 'visible' => 0, 'focus_keywords' => 'hidden', 'description' => '', 'noindex' => 0]);
        $db->insert('pages', ['title' => 'P6', 'slug' => 'p6', 'text' => '', 'visible' => 1, 'focus_keywords' => 'trashed', 'description' => '', 'noindex' => 0, 'deleted_at' => $now]);

        // 3. Connectors::connected() batches arbitrary engine lists into 1 query and ignores disconnected rows
        $db->insert('connectors', ['service' => 'google', 'connected_at' => $now]);
        $db->insert('connectors', ['service' => 'bing', 'connected_at' => null]);

        $db->queryCount = 0;
        $connected1 = Connectors::connected($db, SearchData::ENGINES);
        $this->assertSame(1, $db->queryCount, 'Connectors::connected() runs exactly 1 query for all search engines');
        $this->assertSame(['google'], $connected1);

        $populated = $this->runModule(Seo::class, 'list', ['module' => 'seo'], $admin);
        $this->assertSame(200, $populated['status']);
        $this->assertStringContainsString('<strong>2 <small>of 4</small></strong><span>Pages with a focus keyword</span>', $populated['body']);
        $this->assertStringContainsString('<strong>2</strong><span>Active redirects</span>', $populated['body']);
        $this->assertStringContainsString('2 pages have no description.', $populated['body']);
        $this->assertStringContainsString('1 connected', $populated['body']);

        // Connect Bing too -> 2 connected, still 1 connector query
        $db->update('connectors', ['connected_at' => $now], ['service' => 'bing']);
        $db->queryCount = 0;
        $connected2 = Connectors::connected($db, SearchData::ENGINES);
        $this->assertSame(1, $db->queryCount);
        sort($connected2);
        $this->assertSame(['bing', 'google'], $connected2);

        $bothConnected = $this->runModule(Seo::class, 'list', ['module' => 'seo'], $admin);
        $this->assertSame(200, $bothConnected['status']);
        $this->assertStringContainsString('2 connected', $bothConnected['body']);
    }

    public function testMediaUsageIgnoresDanglingRequestAttachmentsAndMediaPaginationSkipsCount(): void
    {
        $db = $this->db();
        $admin = $this->createUser('media_admin', Auth::ADMIN);
        $settings = new Settings($db);
        Extensions::save($settings, []);
        $now = date('Y-m-d H:i:s');

        $addMedia = fn (string $name): array => [
            'id' => $db->insert('media', [
                'image_path' => 'media/2026/10/' . $name . '.jpg',
                'thumb_path' => 'media/2026/10/' . $name . '-thumb.jpg',
                'name' => $name,
                'created_at' => $now,
            ]),
            'path' => 'media/2026/10/' . $name . '.jpg',
        ];

        $usedByPage = $addMedia('used-page');
        $usedByRequest = $addMedia('used-req');
        $unused1 = $addMedia('unused-1');
        $unused2 = $addMedia('unused-2');
        $unused3 = $addMedia('unused-3');

        // Use one file in a page build
        $db->insert('pages', [
            'title' => 'Gallery',
            'slug' => 'gallery',
            'text' => '',
            'build' => '{"v":1,"children":[{"type":"image","content":{"src":"' . str_replace('/', '\\/', $usedByPage['path']) . '"}}]}',
            'visible' => 1,
        ]);

        // Seed open requests whose attachments JSON contains BOTH a valid media_id AND dangling deleted media_ids
        $danglingA = 999901;
        $danglingB = 999902;
        $danglingC = 999903;
        $db->insert('requests', [
            'author_id' => $admin['user_id'],
            'title' => 'Mixed attachments',
            'text' => '',
            'status' => 'new',
            'attachments' => json_encode([$usedByRequest['id'], $danglingA]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $db->insert('requests', [
            'author_id' => $admin['user_id'],
            'title' => 'Only dangling attachments',
            'text' => '',
            'status' => 'in_progress',
            'attachments' => json_encode([$danglingB, $danglingC]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // 1. MediaUsage::find() must filter out dangling deleted IDs from requests.attachments
        $used = MediaUsage::find($db);
        $this->assertArrayHasKey($usedByPage['id'], $used);
        $this->assertArrayHasKey($usedByRequest['id'], $used);
        $this->assertArrayNotHasKey($danglingA, $used, 'dangling deleted media_id in requests.attachments must not appear in MediaUsage::find()');
        $this->assertArrayNotHasKey($danglingB, $used);
        $this->assertArrayNotHasKey($danglingC, $used);
        $this->assertArrayNotHasKey($unused1['id'], $used);
        $this->assertArrayNotHasKey($unused2['id'], $used);
        $this->assertArrayNotHasKey($unused3['id'], $used);
        $this->assertCount(2, $used);

        // 2. Media::actionList() derives unused = total - count(usages) = 5 - 2 = 3 (not skewed by dangling IDs)
        //    and skips SELECT COUNT(*) when loaded < $show (5 < 40)
        $shortPage = $this->runModule(Media::class, 'list', ['module' => 'media'], $admin);
        $this->assertSame(200, $shortPage['status']);
        $this->assertSame(5, $this->railCount($shortPage['body'], 'All media'));
        $this->assertSame(3, $this->railCount($shortPage['body'], 'Unused'));
        $this->assertStringContainsString('<h2 id="media-files-title">Not in a folder<span>5</span></h2>', $shortPage['body']);

        // 3. Seed 37 more files (42 total > SHOW_STEP=40):
        //    - show=40 loads a full page (40 === 40) -> MUST run COUNT(*) and report "Showing 40 of 42"
        //    - show=80 loads a shorter page (42 < 80) -> MUST skip COUNT(*) (1 fewer query) and report total=42
        for ($i = 1; $i <= 37; $i++) {
            $addMedia('extra-' . $i);
        }
        $fullPage = $this->runModule(Media::class, 'list', ['module' => 'media', 'show' => '40'], $admin);
        $this->assertSame(200, $fullPage['status']);
        $this->assertSame(42, $this->railCount($fullPage['body'], 'All media'));
        $this->assertSame(40, $this->railCount($fullPage['body'], 'Unused'));
        $this->assertStringContainsString('Showing 40 of 42', $fullPage['body']);

        $longerPage = $this->runModule(Media::class, 'list', ['module' => 'media', 'show' => '80'], $admin);
        $this->assertSame(200, $longerPage['status']);
        $this->assertStringContainsString('<h2 id="media-files-title">Not in a folder<span>42</span></h2>', $longerPage['body']);
        $this->assertSame($fullPage['queries'] - 1, $longerPage['queries'], 'Shorter media page must skip SELECT COUNT(*) compared to a full page');

        // 4. Verify Media::pageTotal() skip and out-of-range empty page fallback directly
        $mediaModule = new Media(new Kernel($this->adminApp(['module' => 'media'], $admin)));
        $pageTotal = new ReflectionMethod(Media::class, 'pageTotal');

        // Offset 0, 0 loaded (< 40) -> 0 queries, total 0
        $db->queryCount = 0;
        $this->assertSame(0, $pageTotal->invoke($mediaModule, 'o.folder_id IS NULL', [], 0, 40, 0));
        $this->assertSame(0, $db->queryCount);

        // Offset 0, 15 loaded (< 40) -> 0 queries, total 15
        $db->queryCount = 0;
        $this->assertSame(15, $pageTotal->invoke($mediaModule, 'o.folder_id IS NULL', [], 0, 40, 15));
        $this->assertSame(0, $db->queryCount);

        // Offset 40, 2 loaded (< 40 and non-empty) -> 0 queries, total 42
        $db->queryCount = 0;
        $this->assertSame(42, $pageTotal->invoke($mediaModule, 'o.folder_id IS NULL', [], 40, 40, 2));
        $this->assertSame(0, $db->queryCount);

        // Full page (offset 0, 40 loaded === 40) -> 1 COUNT(*) query, returns real total 42
        $db->queryCount = 0;
        $this->assertSame(42, $pageTotal->invoke($mediaModule, 'o.folder_id IS NULL', [], 0, 40, 40));
        $this->assertSame(1, $db->queryCount);

        // Out-of-range empty page (offset 80 > 0, 0 loaded) -> 1 COUNT(*) query, returns real total 42
        $db->queryCount = 0;
        $this->assertSame(42, $pageTotal->invoke($mediaModule, 'o.folder_id IS NULL', [], 80, 40, 0));
        $this->assertSame(1, $db->queryCount);
    }
}
