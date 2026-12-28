<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Talea\Admin\Kernel;
use Talea\Admin\Modules\Settings as SettingsModule;
use Talea\Admin\Modules\Sites as SitesModule;
use Talea\Builder\Collections;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\ClaudeConnection;
use Talea\Core\Extensions;
use Talea\Core\Messages;
use Talea\Core\Migrator;
use Talea\Core\Request;
use Talea\Core\Session;
use Talea\Core\Settings;
use Talea\Core\Sites;
use Talea\Mcp\Tools;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies correctness and bounded DB query / payload counts for the admin hot-path optimisations:
 * Messages::hasAny()/groups(), Sites::switcher(), Admin\Kernel migration caching,
 * ClaudeConnection::facts(), and Collections::meta() + MCP list_collections.
 */
#[CoversClass(Messages::class)]
#[CoversClass(SitesModule::class)]
#[CoversClass(Kernel::class)]
#[CoversClass(ClaudeConnection::class)]
#[CoversClass(Collections::class)]
final class AdminHotPathQueriesTest extends DatabaseTestCase
{
    /** @var string|false */
    private string|false $prevMultisite = false;
    private static bool $switcherTablesCreated = false;

    protected function setUp(): void
    {
        if (!self::$switcherTablesCreated) {
            try {
                $db = $this->db();
            } catch (\LogicException) {
                $db = null;
            }
            if ($db !== null) {
                for ($i = 2; $i <= 10; $i++) {
                    $table = $db->dialect()->quote("tl{$i}_settings");
                    $db->run("CREATE TABLE IF NOT EXISTS {$table} (name VARCHAR(100) PRIMARY KEY, value TEXT NOT NULL)");
                }
                self::$switcherTablesCreated = true;
            }
        }
        parent::setUp();
        $this->prevMultisite = getenv('TALEA_MULTISITE');
        $this->resetStaticCaches();
    }

    public static function tearDownAfterClass(): void
    {
        self::$switcherTablesCreated = false;
        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        putenv($this->prevMultisite === false ? 'TALEA_MULTISITE' : 'TALEA_MULTISITE=' . $this->prevMultisite);
        $this->resetStaticCaches();
        parent::tearDown();
    }

    private function resetStaticCaches(): void
    {
        (new ReflectionProperty(SitesModule::class, 'switchers'))->setValue(null, []);
        (new ReflectionProperty(ClaudeConnection::class, 'cache'))->setValue(null, []);
        Sites::forgetCurrent();
    }

    /**
     * Counts fetched payload bytes on MySQL and SQLite (null on PostgreSQL where PgStatement is used).
     *
     * @template T
     * @param callable(): T $fn
     * @return array{0: T, 1: ?int}
     */
    private function measureBytes(callable $fn): array
    {
        if ($this->isPostgres()) {
            return [$fn(), null];
        }
        $pdo = $this->db()->pdo();
        $stmtClass = new class extends PDOStatement {
            public static int $bytes = 0;

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
                if (is_array($row)) {
                    foreach ($row as $v) {
                        if (is_scalar($v)) {
                            self::$bytes += strlen((string) $v);
                        }
                    }
                }

                return $row;
            }

            public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
            {
                $rows = parent::fetchAll($mode, ...$args);
                foreach ($rows as $row) {
                    if (is_array($row)) {
                        foreach ($row as $v) {
                            if (is_scalar($v)) {
                                self::$bytes += strlen((string) $v);
                            }
                        }
                    } elseif (is_scalar($row)) {
                        self::$bytes += strlen((string) $row);
                    }
                }

                return $rows;
            }

            public function fetchColumn(int $column = 0): mixed
            {
                $val = parent::fetchColumn($column);
                if (is_scalar($val)) {
                    self::$bytes += strlen((string) $val);
                }

                return $val;
            }
        };
        $className = $stmtClass::class;
        $className::$bytes = 0;
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [$className]);
        try {
            return [$fn(), $className::$bytes];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
    }

    public function testSitesSwitcherPicksVerifiedHostOverUnverifiedPrimaryWithBoundedQueries(): void
    {
        putenv('TALEA_MULTISITE=1');
        $db = $this->db();
        $now = date('Y-m-d H:i:s');

        $adminId = $db->insert('users', [
            'username' => 'sw_admin',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'sw_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);
        $limitedId = $db->insert('users', [
            'username' => 'sw_editor',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'sw_editor@example.test',
            'admin' => Auth::EDITOR,
            'sites_limited' => true,
        ]);

        // Site 1 domain
        $db->insert('site_domains', ['site_id' => 1, 'host' => 'main.example.test', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);

        // Site 2: unverified primary domain (higher priority in overview()'s is_primary DESC order) + verified preview domain
        $site2Id = $db->insert('sites', ['name' => 'Alpha', 'slug' => 'alpha', 'prefix' => 'tl2_', 'status' => 'live', 'ready_at' => $now, 'created_at' => $now]);
        $db->insert('site_domains', ['site_id' => $site2Id, 'host' => 'alpha.preview.test', 'kind' => 'preview', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => $now]);
        $db->insert('site_domains', ['site_id' => $site2Id, 'host' => 'unverified-primary.test', 'kind' => 'domain', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => null]);

        // Site 3: both preview and primary are verified -> verified primary must win over earlier preview row
        $site3Id = $db->insert('sites', ['name' => 'Beta', 'slug' => 'beta', 'prefix' => 'tl3_', 'status' => 'live', 'ready_at' => $now, 'created_at' => $now]);
        $db->insert('site_domains', ['site_id' => $site3Id, 'host' => 'beta.preview.test', 'kind' => 'preview', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => $now]);
        $db->insert('site_domains', ['site_id' => $site3Id, 'host' => 'beta.example.test', 'kind' => 'domain', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);

        // Sites 4..10 to verify O(1) query count independent of site count
        $extraIds = [];
        for ($i = 4; $i <= 10; $i++) {
            $sid = $db->insert('sites', ['name' => "Site $i", 'slug' => "site-$i", 'prefix' => "tl{$i}_", 'status' => 'live', 'ready_at' => $now, 'created_at' => $now]);
            $db->insert('site_domains', ['site_id' => $sid, 'host' => "site{$i}.example.test", 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);
            $extraIds[] = $sid;
        }

        // Limited user may access site 1, site 2, site 3, and site 4 only
        foreach ([1, $site2Id, $site3Id, $extraIds[0]] as $allowedId) {
            $db->insert('user_sites', ['user_id' => $limitedId, 'site_id' => $allowedId]);
        }

        $site1 = ['site_id' => 1, 'prefix' => 'tl_', 'status' => 'live'];
        $authProp = new ReflectionProperty(Auth::class, 'user');

        // Admin switcher: 3 queries total (sites + site_domains + UNION ALL maintenance), no per-site queries
        $adminApp = new App(['db' => $this->dbConfig()], new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'main.example.test', 'SCRIPT_NAME' => '/admin.php']), $site1, $db);
        $authProp->setValue($adminApp->auth(), $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]));

        $db->queryCount = 0;
        $adminSwitcher = SitesModule::switcher($adminApp);
        $adminQueries = $db->queryCount;

        $this->assertNotNull($adminSwitcher);
        $this->assertCount(9, $adminSwitcher['others']);
        $byName = array_column($adminSwitcher['others'], 'host', 'name');
        $this->assertSame('alpha.preview.test', $byName['Alpha'], 'verified preview host must beat unverified primary host');
        $this->assertSame(Sites::primaryHost($db, $site2Id), $byName['Alpha']);
        $this->assertSame('beta.example.test', $byName['Beta'], 'verified primary host must beat verified preview host');
        $this->assertSame(Sites::primaryHost($db, $site3Id), $byName['Beta']);
        $this->assertSame(3, $adminQueries, 'Sites::switcher() for admin must run exactly 3 queries regardless of site count');

        // Limited user switcher: 4 queries total (user_sites + sites + site_domains + UNION ALL maintenance), no per-site queries
        $limitedApp = new App(['db' => $this->dbConfig()], new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'main.example.test', 'SCRIPT_NAME' => '/admin.php']), $site1, $db);
        $authProp->setValue($limitedApp->auth(), $db->one('SELECT * FROM {users} WHERE user_id = ?', [$limitedId]));

        $db->queryCount = 0;
        $limitedSwitcher = SitesModule::switcher($limitedApp);
        $limitedQueries = $db->queryCount;

        $this->assertNotNull($limitedSwitcher);
        $this->assertCount(3, $limitedSwitcher['others'], 'limited user sees only their 3 other allowed sites');
        $this->assertSame(['Alpha', 'Beta', 'Site 4'], array_column($limitedSwitcher['others'], 'name'));
        $this->assertSame(4, $limitedQueries, 'Sites::switcher() for limited user must run exactly 4 queries regardless of site count');
    }

    public function testMessagesHasAnyShortCircuitsAndNeverReadsBuildBlobs(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->get('site_name'); // preload settings as in a real request
        $largeBlob = str_repeat('X', 80000);

        // Insert a regular collection with large build and build_draft blobs
        $db->insert('collections', [
            'name' => 'Heavy',
            'slug' => 'heavy',
            'fields' => json_encode([['key' => 'title', 'label' => 'Title', 'type' => 'text']]),
            'detail' => true,
            'admin_menu' => true,
            'hidden_redirect' => '',
            'preset' => '',
            'build' => $largeBlob,
            'build_draft' => $largeBlob,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // 1. Bookings enabled -> 0 DB queries
        Extensions::save($settings, ['bookings']);
        $db->queryCount = 0;
        $this->assertTrue(Messages::hasAny($db, $settings));
        $this->assertTrue(SettingsModule::tabAvailable('messages', $settings, $db));
        $this->assertSame(0, $db->queryCount, 'Messages::hasAny() must short-circuit with 0 queries when bookings is enabled');

        // 2. Reservations enabled -> 0 DB queries
        Extensions::save($settings, ['reservations']);
        $db->queryCount = 0;
        $this->assertTrue(Messages::hasAny($db, $settings));
        $this->assertTrue(SettingsModule::tabAvailable('messages', $settings, $db));
        $this->assertSame(0, $db->queryCount, 'Messages::hasAny() must short-circuit with 0 queries when reservations is enabled');

        // 3. Neither enabled and no calendar collection -> 1 lightweight query, never reading build/build_draft
        Extensions::save($settings, []);
        $db->queryCount = 0;
        [$hasAny, $bytes] = $this->measureBytes(fn (): bool => Messages::hasAny($db, $settings));
        $this->assertFalse($hasAny);
        $this->assertSame(1, $db->queryCount);
        if ($bytes !== null) {
            $this->assertLessThan(2000, $bytes, 'Messages::hasAny() must never fetch build/build_draft blobs');
        }

        // 4. Add an events preset calendar collection with large build blobs -> detects courses without reading blobs
        $db->insert('collections', [
            'name' => 'Workshops',
            'slug' => 'workshops',
            'fields' => json_encode([['key' => 'start', 'label' => 'Start', 'type' => 'datetime']]),
            'detail' => true,
            'admin_menu' => true,
            'hidden_redirect' => '',
            'preset' => 'events',
            'build' => $largeBlob,
            'build_draft' => $largeBlob,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $db->queryCount = 0;
        [$hasAnyCourse, $courseBytes] = $this->measureBytes(fn (): bool => Messages::hasAny($db, $settings));
        $this->assertTrue($hasAnyCourse);
        $this->assertSame(1, $db->queryCount);
        if ($courseBytes !== null) {
            $this->assertLessThan(2000, $courseBytes, 'Messages::hasAny() must not fetch build blobs from calendar collections');
        }

        $db->queryCount = 0;
        [$groups, $groupBytes] = $this->measureBytes(fn (): array => Messages::groups($db, $settings));
        $this->assertSame(['courses'], $groups);
        $this->assertSame(1, $db->queryCount);
        if ($groupBytes !== null) {
            $this->assertLessThan(2000, $groupBytes, 'Messages::groups() must not fetch build blobs');
        }
    }

    public function testClaudeConnectionFactsSkipsScheduleQueryWhenNoLiveConnection(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $settings->get('site_name'); // preload settings as in a real request
        Extensions::save($settings, ['claude']);
        $now = date('Y-m-d H:i:s');

        $userId = $db->insert('users', [
            'username' => 'cc_admin',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'cc_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);

        // Seed active requests schedule + finished run
        $scheduleId = $db->insert('agent_schedules', [
            'name' => 'Daily requests',
            'task' => 'requests',
            'text' => '',
            'cadence' => 'daily',
            'active' => true,
            'next_due' => date('Y-m-d H:i:s', time() + 3600),
            'created_at' => $now,
        ]);
        $db->insert('agent_runs', [
            'schedule_id' => $scheduleId,
            'status' => 'ok',
            'due_at' => date('Y-m-d H:i:s', time() - 3600),
            'started_at' => date('Y-m-d H:i:s', time() - 3500),
            'finished_at' => date('Y-m-d H:i:s', time() - 3400),
        ]);

        // No live tokens: must skip schedule/run query (2 queries: api_tokens + requests)
        $db->queryCount = 0;
        $idleFacts = ClaudeConnection::facts($db, $settings);
        $idleQueries = $db->queryCount;

        $this->assertSame(0, $idleFacts['connections']);
        $this->assertSame([], $idleFacts['schedules']);
        $this->assertSame(2, $idleQueries, 'ClaudeConnection::facts() must skip agent_schedules query when no live connection exists');
        $evalIdle = ClaudeConnection::evaluate($idleFacts, time());
        $this->assertSame('none', $evalIdle['state']);
        $this->assertNull($evalIdle['pickup']);

        // Add a live personal token: must query agent_schedules (3 queries) and report automatic pickup
        $db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => 'Claude',
            'token_hash' => hash('sha256', 'live-token'),
            'kind' => 'token',
            'created_at' => $now,
            'used_at' => $now,
        ]);

        $db->queryCount = 0;
        $liveFacts = ClaudeConnection::facts($db, $settings);
        $liveQueries = $db->queryCount;

        $this->assertSame(1, $liveFacts['connections']);
        $this->assertCount(1, $liveFacts['schedules']);
        $this->assertSame(3, $liveQueries, 'ClaudeConnection::facts() must run schedule query when a live connection exists');
        $evalLive = ClaudeConnection::evaluate($liveFacts, time());
        $this->assertSame('active', $evalLive['state']);
        $this->assertSame('automatic', $evalLive['pickup']);
    }

    public function testCollectionsMetaAndMcpListCollectionsUseConstantQueriesWithoutBlobs(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $largeBlob = json_encode(['v' => 1, 'children' => [['id' => 'x1', 'type' => 'text', 'content' => ['html' => '<p>' . str_repeat('A', 60000) . '</p>']]]]);
        $fieldsJson = json_encode([['key' => 'role', 'label' => 'Role', 'type' => 'text']]);

        $adminId = $db->insert('users', [
            'username' => 'mcp_admin',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'mcp_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);

        // Insert 6 collections with heavy build + build_draft blobs and varying item counts (including 0 and trashed items)
        for ($i = 1; $i <= 6; $i++) {
            $cid = $db->insert('collections', [
                'name' => "Collection $i",
                'slug' => "col-$i",
                'fields' => $fieldsJson,
                'detail' => true,
                'admin_menu' => $i <= 3,
                'hidden_redirect' => '',
                'preset' => '',
                'schema_org' => $i === 1 ? json_encode(['type' => 'Person', 'fields' => ['jobTitle' => 'role'], 'currency' => '']) : null,
                'build' => $largeBlob,
                'build_draft' => $largeBlob,
                'updated_at' => $now,
            ]);
            // Collection 1 has 0 items; collection $i ($i >= 2) has ($i - 1) active items + 1 trashed item
            for ($j = 1; $j < $i; $j++) {
                $db->insert('collection_items', [
                    'collection_id' => $cid,
                    'name' => "Item $i-$j",
                    'slug' => "item-$i-$j",
                    'data' => '{}',
                    'language' => '',
                    'created_at' => $now,
                ]);
            }
            $db->insert('collection_items', [
                'collection_id' => $cid,
                'name' => "Trashed $i",
                'slug' => "trashed-$i",
                'data' => '{}',
                'language' => '',
                'created_at' => $now,
                'deleted_at' => $now,
            ]);
        }

        // Collections::meta() returns metadata without build/build_draft
        $db->queryCount = 0;
        [$meta, $metaBytes] = $this->measureBytes(fn (): array => Collections::meta($db));
        $this->assertCount(6, $meta);
        $this->assertSame(1, $db->queryCount);
        foreach ($meta as $row) {
            $this->assertArrayNotHasKey('build', $row);
            $this->assertArrayNotHasKey('build_draft', $row);
            $this->assertIsArray($row['fields']);
        }
        if ($metaBytes !== null) {
            $this->assertLessThan(10000, $metaBytes, 'Collections::meta() must not fetch build/build_draft blobs');
        }

        // MCP list_collections runs exactly 2 queries (meta + grouped counts) without reading blobs
        $app = new App(['db' => $this->dbConfig()], new Request([], [], ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'HTTP_HOST' => 'localhost', 'SCRIPT_NAME' => '/index.php']), null, $db);
        (new ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]));
        $tools = new Tools($app);

        $db->queryCount = 0;
        [$listed, $mcpBytes] = $this->measureBytes(fn (): mixed => $tools->call('list_collections', []));
        $mcpQueries = $db->queryCount;

        $this->assertIsArray($listed);
        $this->assertCount(6, $listed);
        $itemsBySlug = array_column($listed, 'items', 'collection');
        $this->assertSame(['col-1' => 0, 'col-2' => 1, 'col-3' => 2, 'col-4' => 3, 'col-5' => 4, 'col-6' => 5], $itemsBySlug);
        $col1 = array_values(array_filter($listed, fn (array $c): bool => $c['collection'] === 'col-1'))[0];
        $this->assertSame('Person', $col1['structured_data']['type'] ?? null);
        $this->assertSame(2, $mcpQueries, 'MCP list_collections must run O(1) queries (2 queries) regardless of collection count');
        if ($mcpBytes !== null) {
            $this->assertLessThan(10000, $mcpBytes, 'MCP list_collections must not fetch build/build_draft blobs');
        }
    }

    public function testAdminKernelCachesEmptyMigrationCheckInSessionAndSkipsNonHtmlActions(): void
    {
        $db = $this->db();
        $adminId = $db->insert('users', [
            'username' => 'kern_admin',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'kern_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);
        $adminRow = $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]);

        $settings = new Settings($db);
        $settings->set('site_url', 'http://localhost');
        Extensions::save($settings, ['pages', 'bookings']);

        $_SESSION = ['user_id' => $adminId];
        $makeApp = function (string $method, array $get = [], array $post = []) use ($db, $adminRow): App {
            $app = new App(['db' => $this->dbConfig()], new Request($get, $post, ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'localhost', 'SCRIPT_NAME' => '/admin.php']), null, $db);
            (new ReflectionProperty(Session::class, 'started'))->setValue($app->session, true);
            (new ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $adminRow);
            $app->settings()->get('site_name');

            return $app;
        };

        // 1. Non-HTML GET action=token on a cold session skips Migrator::pending() (0 queries)
        $tokenApp = $makeApp('GET', ['action' => 'token']);
        $db->queryCount = 0;
        $tokenResp = (new Kernel($tokenApp))->handle();
        $this->assertSame(200, $tokenResp->status);
        $this->assertSame(0, $db->queryCount, 'action=token must skip Migrator::pending()');
        $this->assertArrayNotHasKey(Kernel::MIGRATIONS_CLEAN_SESSION_KEY, $_SESSION);

        // 2. First HTML GET checks Migrator::pending() and caches clean stamp in session
        $firstApp = $makeApp('GET', ['module' => 'pages']);
        $db->queryCount = 0;
        $firstResp = (new Kernel($firstApp))->handle();
        $firstQueries = $db->queryCount;
        $this->assertSame(200, $firstResp->status);
        $this->assertSame([$db->prefix, TALEA_VERSION, (int) @filemtime(Migrator::FOLDER)], $_SESSION[Kernel::MIGRATIONS_CLEAN_SESSION_KEY] ?? null);

        // 3. Second HTML GET hits session cache and saves the Migrator::pending() query
        $secondApp = $makeApp('GET', ['module' => 'pages']);
        $db->queryCount = 0;
        $secondResp = (new Kernel($secondApp))->handle();
        $secondQueries = $db->queryCount;
        $this->assertSame(200, $secondResp->status);
        $this->assertSame($firstQueries - 1, $secondQueries, 'Second HTML GET must skip Migrator::pending() via session cache');

        // 4. Clearing the session cache (as after Backup::restore) causes the next GET to re-check
        $appForClear = $makeApp('GET', ['module' => 'pages']);
        Kernel::forgetMigrationsCheck($appForClear->session);
        $this->assertArrayNotHasKey(Kernel::MIGRATIONS_CLEAN_SESSION_KEY, $_SESSION);

        // 5. Simulate a pending migration: Migrator::pending() is live, session key is NOT cached, flash warning appears,
        //    and restoring the migration row clears the warning on the very next GET.
        $last = $db->one('SELECT version, migration_name, start_time, end_time, breakpoint FROM {migrations} ORDER BY version DESC LIMIT 1');
        $this->assertNotNull($last);
        $db->run('DELETE FROM {migrations} WHERE version = ?', [$last['version']]);

        $this->assertNotSame([], Migrator::pending($db), 'Migrator::pending() itself must always return live results');
        $pendingResp = (new Kernel($makeApp('GET', ['module' => 'pages'])))->handle();
        $this->assertSame(200, $pendingResp->status);
        $this->assertArrayNotHasKey(Kernel::MIGRATIONS_CLEAN_SESSION_KEY, $_SESSION, 'Pending migrations must never be cached in session');
        $this->assertStringContainsString('bin/migrate', $pendingResp->body);

        // Re-apply the removed migration row (as bin/migrate would) -> very next GET sees clean state immediately
        $db->insert('migrations', [
            'version' => $last['version'],
            'migration_name' => $last['migration_name'],
            'start_time' => $last['start_time'],
            'end_time' => $last['end_time'],
            'breakpoint' => $last['breakpoint'],
        ]);
        $recoveredResp = (new Kernel($makeApp('GET', ['module' => 'pages'])))->handle();
        $this->assertSame(200, $recoveredResp->status);
        $this->assertStringNotContainsString('bin/migrate', $recoveredResp->body);
        $this->assertSame([$db->prefix, TALEA_VERSION, (int) @filemtime(Migrator::FOLDER)], $_SESSION[Kernel::MIGRATIONS_CLEAN_SESSION_KEY] ?? null);
    }
}
