<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Talea\Admin\Modules\Sites as SitesModule;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Migrator;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Core\SiteFigures;
use Talea\Core\Sites;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Integration tests for central effective site status across MySQL, PostgreSQL, and SQLite:
 * Sites::effectiveStatuses(), Sites::switcher() cache invalidation on save, and SiteFigures::overview().
 */
#[CoversClass(Sites::class)]
#[CoversClass(SiteFigures::class)]
#[CoversClass(SitesModule::class)]
final class SiteEffectiveStatusTest extends DatabaseTestCase
{
    private static bool $secondSiteMigrated = false;
    private string|false $prevMultisite = false;

    protected function setUp(): void
    {
        if (!self::$secondSiteMigrated) {
            try {
                $config = $this->dbConfig();
            } catch (\LogicException) {
                $config = null;
            }
            if ($config !== null) {
                Sites::add($this->db(), 'Second', 'second');
                Migrator::migrate($config);
                self::$secondSiteMigrated = true;
            }
        }
        parent::setUp();
        $this->prevMultisite = getenv('TALEA_MULTISITE');
        putenv('TALEA_MULTISITE=1');
        Sites::forgetCurrent();
        (new ReflectionProperty(SitesModule::class, 'switchers'))->setValue(null, []);
    }

    protected function tearDown(): void
    {
        putenv($this->prevMultisite === false ? 'TALEA_MULTISITE' : 'TALEA_MULTISITE=' . $this->prevMultisite);
        Sites::forgetCurrent();
        (new ReflectionProperty(SitesModule::class, 'switchers'))->setValue(null, []);
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$secondSiteMigrated = false;
        parent::tearDownAfterClass();
    }

    public function testAllFourCombinationsMatchAcrossEffectiveStatusesSwitcherAndOverviewAndInvalidateOnSave(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $adminId = $db->insert('users', [
            'username' => 'eff_admin',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'eff_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);
        $adminRow = $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]);

        $site2Row = $db->one("SELECT * FROM {sites} WHERE prefix = 'tl2_'");
        $this->assertNotNull($site2Row);
        $site2Id = (int) $site2Row['site_id'];

        $db->update('sites', ['ready_at' => $now], ['site_id' => $site2Id]);
        $db->insert('site_domains', ['site_id' => 1, 'host' => 'first.example.test', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);
        $db->insert('site_domains', ['site_id' => $site2Id, 'host' => 'second.example.test', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => $now]);

        $site2Db = $db->forSite('tl2_');
        $site2Settings = new Settings($site2Db);

        // Existing/legacy site without an explicit maintenance row in settings defaults to maintenance=0
        $site2Db->delete('settings', ['name' => 'maintenance']);
        $db->update('sites', ['status' => 'live'], ['site_id' => $site2Id]);
        $overviewNoRow = Sites::overview($db, false);
        $this->assertSame('live', Sites::effectiveStatuses($db, $overviewNoRow)[$site2Id], 'missing maintenance row defaults to live when sites.status=live');

        $makeAppOnSite2 = function () use ($db, $site2Id, $site2Row, $adminRow): App {
            $app = new App(
                ['db' => $this->dbConfig() + ['site_prefix' => 'tl2_']],
                new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'second.example.test', 'SCRIPT_NAME' => '/admin.php']),
                ['site_id' => $site2Id, 'public_id' => (string) $site2Row['public_id'], 'prefix' => 'tl2_', 'status' => 'live'],
                $db->forSite('tl2_'),
            );
            (new ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $adminRow);

            return $app;
        };

        $appOn2 = $makeAppOnSite2();

        $cases = [
            ['paused', '0', 'paused'],
            ['paused', '1', 'paused'],
            ['live', '1', 'paused'],
            ['live', '0', 'live'],
            ['live', '1', 'paused'],
            ['paused', '0', 'paused'],
            ['archived', '0', 'archived'],
            ['archived', '1', 'archived'],
        ];

        foreach ($cases as [$siteStatus, $maint, $expected]) {
            // Write through real Core APIs (Sites::save + Settings::set) without manually clearing switcher cache!
            $this->assertNull(Sites::save($db, $site2Id, 'Second', $siteStatus, null));
            $site2Settings->set('maintenance', $maint);

            // 1. Central effectiveStatuses()
            $overview = Sites::overview($db, false);
            $effective = Sites::effectiveStatuses($db, $overview);
            $this->assertSame($expected, $effective[$site2Id], "effectiveStatuses({$siteStatus}, {$maint})");

            // 2. Site switcher (reusing the SAME App instance to prove immediate cache invalidation!)
            $switcher = SitesModule::switcher($appOn2);
            $this->assertNotNull($switcher);
            $this->assertSame($expected, $switcher['current_status'], "switcher current_status({$siteStatus}, {$maint})");

            // 3. SiteFigures::overview() (Overview tab)
            $figures = SiteFigures::overview($db, $adminRow);
            $byId = array_column($figures['sites'], 'status', 'site_id');
            $this->assertSame($expected, $byId[$site2Id] ?? null, "SiteFigures::overview({$siteStatus}, {$maint})");
        }
    }
}
