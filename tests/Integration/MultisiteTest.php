<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\AllSitesReport;
use Talea\Core\Backup;
use Talea\Core\Db;
use Talea\Core\MediaStaging;
use Talea\Core\AgentJournal;
use Talea\Core\App;
use Talea\Core\Migrator;
use Talea\Core\Request;
use Talea\Core\Sites;
use Talea\Tests\Support\DatabaseTestCase;

/** Multisite phase 0 (docs/specs/multisite.md): a second site in the class's database, migrated, isolated and backed up with the first. */
#[CoversClass(Sites::class)]
#[CoversClass(AllSitesReport::class)]
#[CoversClass(Migrator::class)]
#[CoversClass(Backup::class)]
#[CoversClass(MediaStaging::class)]
final class MultisiteTest extends DatabaseTestCase
{
    private static bool $secondSite = false;

    protected function setUp(): void
    {
        // the second site's tables are DDL, which ends a transaction on MySQL: made once, before the test's transaction starts
        if (!self::$secondSite) {
            try {
                $config = $this->dbConfig();
            } catch (\LogicException) {
                $config = null; // no database: parent::setUp() skips the test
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

    public function testSiteOneIsRegisteredWithTheOwnerPrefix(): void
    {
        $this->assertSame(['tl_', 'tl2_'], Sites::prefixes($this->db()));
        $this->assertSame('main', $this->db()->value('SELECT slug FROM {sites} WHERE site_id = 1'));
        $this->assertSame('paused', $this->db()->value('SELECT status FROM {sites} WHERE prefix = ?', ['tl2_']));
    }

    public function testAFurtherSiteGetsItsOwnSiteTablesButNoOwnerTables(): void
    {
        $site = $this->db()->forSite('tl2_');
        $exists = fn (string $real): bool => (int) $this->db()->value($this->db()->dialect()->tableExistsSql(), [$real]) > 0;

        $this->assertTrue($exists('tl2_pages'));
        $this->assertTrue($exists('tl2_settings'));
        $this->assertTrue($exists('tl2_media_usage'));
        $this->assertFalse($exists('tl2_users'), 'owner tables exist once, under the owner prefix');
        $this->assertFalse($exists('tl2_sites'));
        $this->assertSame([], Migrator::pending($site));
        $this->assertSame([], Migrator::migrate($this->dbConfig()), 'migrating again changes nothing on either site');
    }

    public function testASiteNeverSeesAnotherSitesRows(): void
    {
        $site = $this->db()->forSite('tl2_');
        $site->upsert('settings', ['name' => 'multisite_probe', 'value' => 'second'], ['name']);

        $this->assertSame('second', $site->value('SELECT value FROM {settings} WHERE name = ?', ['multisite_probe']));
        $this->assertNull($this->db()->value('SELECT value FROM {settings} WHERE name = ?', ['multisite_probe']));
        $this->assertSame(
            (int) $this->db()->value('SELECT COUNT(*) FROM {users}'),
            (int) $site->value('SELECT COUNT(*) FROM {users}'),
            'both sites read the same owner table',
        );
    }

    public function testASiteTablesForeignKeyPointsAtTheOwnerTable(): void
    {
        $referenced = match (true) {
            $this->isPostgres() => $this->db()->all("SELECT confrelid::regclass::text AS t FROM pg_constraint WHERE conrelid = 'tl2_news'::regclass AND contype = 'f'"),
            $this->isSqlite() => $this->db()->all("SELECT \"table\" AS t FROM pragma_foreign_key_list('tl2_news')"),
            default => $this->db()->all("SELECT referenced_table_name AS t FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND table_name = 'tl2_news'"),
        };

        $this->assertContains('tl_users', array_map(fn (array $r): string => trim((string) $r['t'], '"'), $referenced));
    }

    public function testAFurtherSitesUniqueKeysKeepTheirMigrationNames(): void
    {
        $this->db()->pdo()->rollBack(); // DDL ends a transaction on MySQL
        $site = $this->db()->forSite('tl2_');
        $this->assertArrayHasKey('uq_pages_language_slug', $site->uniqueKeys('pages'));
        $this->assertArrayNotHasKey('uq_pages_slug', $site->uniqueKeys('pages'), 'the global slug key is gone on every site');
        $this->assertArrayNotHasKey('uq_pages_slug', $this->db()->uniqueKeys('pages'));
    }

    public function testARestoreRefusesTablesOfAnUnregisteredPrefix(): void
    {
        // tl9_ looks like a site of this install, but no site has it: it may belong to another installation in the same database
        $file = 'talea-20261029-000000-multisitetest-foreign.sql';
        @mkdir(Backup::FOLDER, 0775, true);
        file_put_contents(Backup::FOLDER . '/' . $file, "-- Talea test\n-- engine: " . $this->db()->dialect()->name() . "\nDELETE FROM \"tl9_pages\";\n");
        try {
            Backup::restore($this->db(), $file);
            $this->fail('A table of an unregistered prefix must stop the restore.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('foreign table tl9_pages', $e->getMessage());
        } finally {
            @unlink(Backup::FOLDER . '/' . $file);
        }
    }

    public function testAWaitingFileGoesPublicWhenAFurtherSitePublishesIt(): void
    {
        $path = 'media/2026/10/multisite-probe-' . bin2hex(random_bytes(3)) . '.jpg';
        $staged = MediaStaging::root(true) . '/' . $path;
        @mkdir(dirname($staged), 0775, true);
        file_put_contents($staged, 'jpeg');
        $id = $this->db()->insert('media', ['image_path' => $path, 'staged_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')]);
        $this->db()->run('UPDATE {sites} SET ready_at = ? WHERE prefix = ?', [date('Y-m-d H:i:s'), 'tl2_']); // a site that is set up: its content counts
        $this->db()->forSite('tl2_')->insert('site_parts', ['type' => 'footer', 'build' => '{"v":1,"children":[{"type":"image","content":{"src":"' . $path . '"}}]}']);
        try {
            MediaStaging::cleanup($this->db()); // the job runs with site 1 only, but site 2's content counts

            $this->assertNull($this->db()->value('SELECT staged_at FROM {media} WHERE media_id = ?', [$id]));
            $this->assertFileExists(TALEA_ROOT . '/' . $path);
        } finally {
            @unlink($staged);
            @unlink(TALEA_ROOT . '/' . $path);
            // remove the folders the test created, bottom-up; rmdir leaves non-empty ones alone
            $folder = dirname($staged);
            for ($i = 0; $i < 3; $i++, $folder = dirname($folder)) {
                @rmdir($folder);
            }
            @rmdir(MediaStaging::root(true));
            $folder = dirname(TALEA_ROOT . '/' . $path);
            @rmdir($folder);
            @rmdir(dirname($folder));
        }
    }

    public function testOneBackupRestoresEverySite(): void
    {
        $this->db()->pdo()->rollBack(); // a restore runs its own statements (and DDL on MySQL), outside the test's transaction
        $site = $this->db()->forSite('tl2_');
        $this->db()->upsert('settings', ['name' => 'multisite_backup', 'value' => 'one'], ['name']);
        $site->upsert('settings', ['name' => 'multisite_backup', 'value' => 'two'], ['name']);
        $file = Backup::create($this->db(), 'multisitetest');
        try {
            $this->db()->run('DELETE FROM {settings} WHERE name = ?', ['multisite_backup']);
            $site->run('DELETE FROM {settings} WHERE name = ?', ['multisite_backup']);

            Backup::restore($this->db(), $file);

            $this->assertSame('one', $this->db()->value('SELECT value FROM {settings} WHERE name = ?', ['multisite_backup']));
            $this->assertSame('two', $site->value('SELECT value FROM {settings} WHERE name = ?', ['multisite_backup']));
            $this->assertSame(['tl_', 'tl2_'], Sites::prefixes($this->db()));
        } finally {
            set_time_limit(0); // Backup::restore() set a 300 s limit on this process; the worker runs more test classes after this one
            @unlink(Backup::FOLDER . '/' . $file);
        }
    }

    public function testAnOlderBackupDropsTheSitesMadeAfterIt(): void
    {
        $this->db()->pdo()->rollBack(); // DDL and a restore run outside the test's transaction
        $file = Backup::create($this->db(), 'multisitetest');
        preg_match('/^-- prefixes: (\S+)/m', str_ends_with($file, '.gz') ? (string) gzdecode((string) file_get_contents(Backup::FOLDER . '/' . $file)) : (string) file_get_contents(Backup::FOLDER . '/' . $file), $m);
        $this->assertSame('tl_,tl2_', $m[1] ?? '', 'the backup names the prefixes it holds');
        try {
            $prefix = Sites::add($this->db(), 'After the backup', 'after');
            Migrator::migrate($this->dbConfig());
            $this->assertNotSame([], $this->db()->dialect()->dumpTables($this->db()->pdo(), $prefix));

            Backup::restore($this->db(), $file);

            $this->assertSame([], $this->db()->dialect()->dumpTables($this->db()->pdo(), $prefix), 'the tables of the newer site are gone');
            $this->assertSame(['tl_', 'tl2_'], Sites::prefixes($this->db()), 'the registry is the backup\'s');
        } finally {
            set_time_limit(0);
            @unlink(Backup::FOLDER . '/' . $file);
        }
    }

    public function testABackupWithASinceRemovedSiteIsAcceptedAndBringsItBack(): void
    {
        $this->db()->pdo()->rollBack();
        $prefix = Sites::add($this->db(), 'Short-lived', 'short');
        Migrator::migrate($this->dbConfig());
        $file = Backup::create($this->db(), 'multisitetest');
        try {
            Sites::dropTables($this->db(), $prefix);
            $this->db()->delete('sites', ['prefix' => $prefix]);
            Sites::forgetCurrent();
            $this->assertSame(['tl_', 'tl2_'], Sites::prefixes($this->db()));

            Backup::restore($this->db(), $file);

            $this->assertSame(['tl_', 'tl2_', $prefix], Sites::prefixes($this->db()));
            $this->assertNotSame([], $this->db()->dialect()->dumpTables($this->db()->pdo(), $prefix), 'its tables are back');
        } finally {
            set_time_limit(0);
            @unlink(Backup::FOLDER . '/' . $file);
            Sites::dropTables($this->db(), $prefix);
            $this->db()->delete('sites', ['prefix' => $prefix]);
            Sites::forgetCurrent();
        }
    }

    public function testASiteBroughtBackFromAFileHasNoQueueAndNoNewsletterThatCouldStart(): void
    {
        $this->db()->pdo()->rollBack();
        $prefix = Sites::add($this->db(), 'Dropped with a queue', 'queued');
        Migrator::migrate($this->dbConfig());
        $site = $this->db()->forSite($prefix);
        $now = date('Y-m-d H:i:s');
        $site->insert('mail', ['recipient' => 'waiting@example.com', 'subject' => 'Hello', 'body' => '{}', 'created_at' => $now, 'next_attempt_at' => $now]);
        $site->insert('webhook_deliveries', ['event' => 'enquiry', 'url' => 'https://hook.example/a', 'body' => '{}', 'created' => $now, 'next_attempt' => $now]);
        $subscriber = $site->insert('subscribers', ['email' => 'reader@example.com', 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => $now, 'confirmed_at' => $now]);
        foreach (['scheduled', 'sending', 'paused', 'sent'] as $status) {
            $id = $site->insert('newsletters', ['subject' => $status, 'intro' => 'Hello', 'status' => $status, 'scheduled_at' => $status === 'scheduled' ? date('Y-m-d H:i:s', time() + 3600) : null, 'created' => $now]);
            $site->insert('newsletter_queue', ['newsletter_id' => $id, 'subscriber_id' => $subscriber, 'attempts' => 0, 'next_attempt' => $now]);
        }
        $file = Backup::create($this->db(), 'multisitetest');
        try {
            Sites::dropTables($this->db(), $prefix);
            $this->db()->delete('sites', ['prefix' => $prefix]);
            Sites::forgetCurrent();

            Backup::restore($this->db(), $file);

            $this->assertContains($prefix, Sites::prefixes($this->db()), 'the site is back');
            foreach (['mail', 'webhook_deliveries', 'newsletter_queue'] as $queue) {
                $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM {' . $queue . '}'), 'nothing that waited to go out is in ' . $queue);
            }
            $this->assertSame(['draft', 'draft', 'draft', 'sent'], array_column($site->all('SELECT status FROM {newsletters} ORDER BY id'), 'status'), 'no newsletter is left that could start; a sent one stays sent');
        } finally {
            set_time_limit(0);
            @unlink(Backup::FOLDER . '/' . $file);
            Sites::dropTables($this->db(), $prefix);
            $this->db()->delete('sites', ['prefix' => $prefix]);
            Sites::forgetCurrent();
        }
    }

    public function testABackupMadeWithOtherPrefixesIsRefused(): void
    {
        $file = 'talea-20261029-000001-multisitetest-prefixes.sql';
        @mkdir(Backup::FOLDER, 0775, true);
        file_put_contents(Backup::FOLDER . '/' . $file, "-- Talea test\n-- engine: " . $this->db()->dialect()->name() . "\n-- prefixes: xx_,xx2_\nDELETE FROM \"xx_pages\";\n");
        try {
            Backup::restore($this->db(), $file);
            $this->fail('A backup of other prefixes must stop the restore.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('other table prefixes', $e->getMessage());
        } finally {
            @unlink(Backup::FOLDER . '/' . $file);
        }
    }

    public function testResolveFindsTheSiteOfAHost(): void
    {
        $db = $this->db();
        $db->insert('site_domains', ['site_id' => 2, 'host' => 'second.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s')]);
        $db->insert('site_domains', ['site_id' => 2, 'host' => 'www.second.example', 'is_primary' => false, 'redirect_to_primary' => true, 'verified_at' => date('Y-m-d H:i:s')]);

        $primary = Sites::resolve($db, 'second.example');
        $this->assertSame(['tl2_', 2, 'paused', true, false, 'second.example'], [$primary['prefix'], $primary['site_id'], $primary['status'], $primary['is_primary'], $primary['redirect_to_primary'], $primary['primary_host']]);
        $alias = Sites::resolve($db, 'www.second.example');
        $this->assertSame([false, true, 'second.example'], [$alias['is_primary'], $alias['redirect_to_primary'], $alias['primary_host']]);
        $this->assertNull(Sites::resolve($db, 'nobody.example'));
        $this->assertSame('second.example', Sites::primaryHost($db, 2));
        $this->assertNull(Sites::primaryHost($db, 1));
    }

    public function testTheFirstDomainComesFromTheSiteAddress(): void
    {
        $this->assertNull(Sites::addFirstDomain($this->db(), ''));
        $this->assertSame('main.example', Sites::addFirstDomain($this->db(), 'https://Main.Example/'));
        $this->assertSame(1, Sites::resolve($this->db(), 'main.example')['site_id']);
    }

    public function testAnArchiveImportIsRefusedWhileSeveralSitesExist(): void
    {
        $this->assertNull(Sites::importRefusal($this->db()), 'the flag is off');
        putenv('TALEA_MULTISITE=1');
        try {
            $this->assertStringContainsString('Import it as a new site instead', (string) Sites::importRefusal($this->db()));
            $this->db()->update('sites', ['status' => 'trashed'], ['prefix' => 'tl2_']);
            $this->assertNull(Sites::importRefusal($this->db()), 'a trashed site does not count');
        } finally {
            putenv('TALEA_MULTISITE');
        }
    }

    public function testTheJournalOfASiblingCallRecordsItsPrefixAndUndoWritesBackThere(): void
    {
        $this->db()->pdo()->rollBack(); // undo has a transaction of its own
        $site = $this->db()->forSite('tl2_');
        $own = $this->db();
        $site->journal = AgentJournal::start($site, 'probe', 'update_settings');
        $site->upsert('settings', ['name' => 'journal_probe', 'value' => 'second'], ['name']);
        $site->journal = null;
        $own->journal = AgentJournal::start($own, 'probe', 'update_settings');
        $own->upsert('settings', ['name' => 'journal_probe', 'value' => 'first'], ['name']);
        $own->journal = null;

        $this->assertSame(['tl2_', ''], array_column($own->all("SELECT site_prefix FROM {agent_journal} WHERE tbl = 'settings' ORDER BY id"), 'site_prefix'));

        // undone from the first site's connection, the row of the second site goes from the second site's table
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $own);
        $result = AgentJournal::undo($app, (int) $own->value('SELECT MAX(id) FROM {agent_sessions}'));

        $this->assertSame(2, $result['removed'] + $result['restored']);
        $this->assertNull($site->value("SELECT value FROM {settings} WHERE name = 'journal_probe'"));
        $this->assertNull($own->value("SELECT value FROM {settings} WHERE name = 'journal_probe'"));
        $own->delete('agent_sessions', ['connection' => 'probe']);
    }

    public function testEmptyingASiteLeavesTheOthersAndTheMigrationLogAlone(): void
    {
        $site = $this->db()->forSite('tl2_');
        $this->db()->insert('site_parts', ['type' => 'footer', 'build' => '{"v":1,"children":[]}']);
        $site->insert('site_parts', ['type' => 'footer', 'build' => '{"v":1,"children":[]}']);
        $site->run("INSERT INTO {settings} (name, value) VALUES ('empty_probe', 'x')");
        $logged = (int) $site->value('SELECT COUNT(*) FROM {migrations}');

        $this->assertGreaterThan(0, Sites::emptyContent($site, false));

        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM {site_parts}'));
        $this->assertSame('x', $site->value("SELECT value FROM {settings} WHERE name = 'empty_probe'"), 'the settings stay unless asked for');
        $this->assertSame($logged, (int) $site->value('SELECT COUNT(*) FROM {migrations}'));
        $this->assertSame(1, (int) $this->db()->value('SELECT COUNT(*) FROM {site_parts}'), 'site 1 keeps its rows');

        Sites::emptyContent($site, true);
        $this->assertNull($site->value("SELECT value FROM {settings} WHERE name = 'empty_probe'"));
        $this->db()->delete('site_parts', ['type' => 'footer']);
    }

    public function testTheFirstSiteCannotBeEmptied(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Sites::emptyContent($this->db(), true);
    }

    public function testRouteHostReusesDbConnectionWithIdenticalState(): void
    {
        $db = $this->db();
        $db->pdo()->rollBack(); // App::routeHost() opens its own connection and must see the registered domains
        $now = date('Y-m-d H:i:s');
        $savedServer = $_SERVER;
        $savedGet = $_GET;
        $db->update('sites', ['ready_at' => $now, 'status' => 'live'], ['prefix' => 'tl2_']);
        $db->insert('site_domains', ['site_id' => 1, 'host' => 'route-one.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);
        $db->insert('site_domains', ['site_id' => 2, 'host' => 'route-two.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);

        try {
            $routeHost = new \ReflectionMethod(App::class, 'routeHost');
            $baseConfig = $this->dbConfig();
            foreach (['route-one.example' => ['tl_', 'tl_'], 'route-two.example' => ['tl_', 'tl2_']] as $host => [$expectedOwner, $expectedSite]) {
                $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => $host, 'SCRIPT_NAME' => '/index.php'];
                $_GET = [];

                [$site, $routedDb] = $routeHost->invoke(null, ['db' => $baseConfig]);
                $this->assertInstanceOf(Db::class, $routedDb);

                $config = ['db' => $baseConfig];
                if ($site['owner_prefix'] !== ($config['db']['prefix'] ?? 'tl_')) {
                    $config['db']['owner_prefix'] = $site['owner_prefix'];
                }
                if ($site['prefix'] !== ($config['db']['prefix'] ?? 'tl_')) {
                    $config['db']['site_prefix'] = $site['prefix'];
                }

                $siteDb = $routedDb->forOwner($site['owner_prefix'])->forSite($site['prefix']);
                $app = new App($config, Request::fromGlobals(), $site, $siteDb);
                $fresh = Db::fromConfig($config['db']);

                $this->assertSame($routedDb->pdo(), $app->db()->pdo(), 'reuses the routed PDO connection instead of opening a second one');
                $this->assertSame($expectedOwner, $app->db()->ownerPrefix);
                $this->assertSame($expectedSite, $app->db()->prefix);
                $this->assertSame($fresh->ownerPrefix, $app->db()->ownerPrefix);
                $this->assertSame($fresh->prefix, $app->db()->prefix);
                $this->assertSame($fresh->installPrefix, $app->db()->installPrefix);
                $this->assertEquals($fresh->config(), $app->db()->config());
                $this->assertSame(0, $app->db()->queryCount);
            }
        } finally {
            $_SERVER = $savedServer;
            $_GET = $savedGet;
            $db->delete('site_domains', ['host' => 'route-one.example']);
            $db->delete('site_domains', ['host' => 'route-two.example']);
            $db->update('sites', ['ready_at' => null, 'status' => 'paused'], ['prefix' => 'tl2_']);
        }
    }

    public function testAllSitesReportCollectStoresSiteIdForSameNamedSites(): void
    {
        $db = $this->db();
        $db->pdo()->rollBack(); // adding a 3rd site runs DDL
        $prefix = Sites::add($db, 'Second', 'second-duplicate');
        Migrator::migrate($this->dbConfig());
        $site3Id = (int) $db->value('SELECT site_id FROM {sites} WHERE prefix = ?', [$prefix]);
        $now = date('Y-m-d H:i:s');
        putenv('TALEA_MULTISITE=1');
        try {
            $db->update('sites', ['ready_at' => $now, 'status' => 'live', 'created_at' => '2025-01-01 00:00:00'], ['prefix' => 'tl2_']);
            $db->update('sites', ['ready_at' => $now, 'status' => 'live', 'created_at' => '2025-01-01 00:00:00'], ['prefix' => $prefix]);
            $db->upsert('settings', ['name' => 'report_all_sites', 'value' => '1'], ['name']);
            $db->forSite('tl2_')->upsert('stats_days', ['day' => '2025-01-10', 'visits' => 11, 'views' => 22], ['day']);
            $db->forSite($prefix)->upsert('stats_days', ['day' => '2025-01-10', 'visits' => 77, 'views' => 88], ['day']);

            $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
            (new \ReflectionProperty(App::class, 'db'))->setValue($app, $db);

            $collected = AllSitesReport::collect($app, new \DateTimeImmutable('2025-01-01'));
            $this->assertCount(2, $collected);
            $this->assertSame(2, $collected[0]['site_id']);
            $this->assertSame('Second', $collected[0]['name']);
            $this->assertSame(11, $collected[0]['visits']);
            $this->assertSame($site3Id, $collected[1]['site_id']);
            $this->assertSame('Second', $collected[1]['name']);
            $this->assertSame(77, $collected[1]['visits']);
        } finally {
            putenv('TALEA_MULTISITE');
            $db->delete('settings', ['name' => 'report_all_sites']);
            $db->forSite('tl2_')->delete('stats_days', ['day' => '2025-01-10']);
            $db->update('sites', ['ready_at' => null, 'status' => 'paused'], ['prefix' => 'tl2_']);
            Sites::dropTables($db, $prefix);
            $db->delete('sites', ['prefix' => $prefix]);
            Sites::forgetCurrent();
        }
    }
}
