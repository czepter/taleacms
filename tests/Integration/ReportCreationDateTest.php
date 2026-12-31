<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\Modules\Settings as SettingsModule;
use Talea\Core\AllSitesReport;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Language;
use Talea\Core\Migrator;
use Talea\Core\MonthlyReport;
use Talea\Core\ReportArchive;
use Talea\Core\Request;
use Talea\Core\Session;
use Talea\Core\Sites;
use Talea\Mcp\Tools;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * TALEA-212: Monthly reports must only be archived, sent and displayed for months in which the website existed
 * (creation month counts); empty state announces when the first report appears; already-stored reports from before
 * creation are hidden without deleting them; copied sites never show the template site's reports; existing
 * installations without a reliable creation date keep their real reports.
 */
#[CoversClass(ReportArchive::class)]
#[CoversClass(MonthlyReport::class)]
#[CoversClass(AllSitesReport::class)]
final class ReportCreationDateTest extends DatabaseTestCase
{
    private static bool $sites = false;

    protected function setUp(): void
    {
        if (!self::$sites) {
            try {
                $config = $this->dbConfig();
            } catch (\LogicException) {
                $config = null;
            }
            if ($config !== null) {
                Sites::add($this->db(), 'New Site', 'new-site');              // tl2_
                Sites::add($this->db(), 'Copied Site', 'copied-site', 1, true); // tl3_
                Migrator::migrate($config);
                self::$sites = true;
            }
        }
        parent::setUp();
    }

    public static function tearDownAfterClass(): void
    {
        self::$sites = false;
        parent::tearDownAfterClass();
    }

    private function siteApp(string $prefix): App
    {
        $siteDb = $this->db()->forSite($prefix);

        return new App(['db' => $this->dbConfig() + ['site_prefix' => $prefix]], Request::fromGlobals(), null, $siteDb);
    }

    public function testNewSiteDoesNotArchiveSendOrDisplayReportForMonthBeforeCreation(): void
    {
        $db = $this->db();
        Sites::provision($db, (array) $db->one("SELECT * FROM {sites} WHERE prefix = 'tl2_'"));
        $db->update('sites', ['created_at' => '2026-12-28 14:30:00'], ['prefix' => 'tl2_']);

        $siteDb = $db->forSite('tl2_');
        $siteDb->run('DELETE FROM {monthly_reports}');
        $siteDb->upsert('settings', ['name' => 'report_monthly', 'value' => '1'], ['name']);
        $siteDb->upsert('settings', ['name' => 'site_email', 'value' => 'owner@newsite.example'], ['name']);
        $siteDb->upsert('settings', ['name' => 'site_url', 'value' => 'https://newsite.example'], ['name']);
        $app = $this->siteApp('tl2_');

        // On 2026-12-29, previous month is 2026-11 (before creation on 2026-12-28) -> must NOT archive or send
        $dec29 = new DateTimeImmutable('2026-12-29 12:00:00');
        $this->assertSame('too new', ReportArchive::runIfDue($app, $dec29));
        $this->assertSame(0, (int) $siteDb->value("SELECT COUNT(*) FROM {monthly_reports} WHERE month = '2026-11'"), 'must not archive November 2026 for a site created on 2026-12-28');

        $mailResult = MonthlyReport::runIfDue($app, $dec29);
        $this->assertSame('too new', $mailResult, 'must not send November 2026 report for a site created on 2026-12-28');
        $this->assertSame(0, (int) $siteDb->value('SELECT COUNT(*) FROM {mail}'));
        $this->assertSame('2027-01', ReportArchive::firstAvailableMonth($siteDb, $dec29));

        // An already-stored pre-creation report (e.g. created before 4.5.3) is hidden, NOT deleted
        $siteDb->insert('monthly_reports', [
            'month' => '2026-11',
            'created_at' => '2026-12-28 15:00:00',
            'data' => '{"month":"2026-11"}',
        ]);
        $this->assertSame([], ReportArchive::months($siteDb), 'pre-creation report must not be listed');
        $this->assertNull(ReportArchive::get($siteDb, '2026-11'), 'pre-creation report must not be retrievable');
        $this->assertSame('', ReportArchive::firstMonth($siteDb));
        $this->assertSame(1, (int) $siteDb->value("SELECT COUNT(*) FROM {monthly_reports} WHERE month = '2026-11'"), 'pre-creation report row must not be deleted');

        // On 2027-01-01, previous month is 2026-12 (creation month counts!) -> MUST archive and become eligible
        $jan1 = new DateTimeImmutable('2027-01-01 08:00:00');
        $this->assertNull(ReportArchive::firstAvailableMonth($siteDb, $jan1));
        $janResult = ReportArchive::runIfDue($app, $jan1);
        $this->assertStringStartsWith('stored 2026-12', $janResult);
        $this->assertSame(['2026-12'], array_column(ReportArchive::months($siteDb), 'month'));
        $this->assertNotNull(ReportArchive::get($siteDb, '2026-12'));
        $this->assertSame('2026-12', ReportArchive::firstMonth($siteDb));
    }

    public function testFreshSingleSiteHidesPreCreationFakeReportWithoutDeletingIt(): void
    {
        $db = $this->db();
        $db->update('sites', ['created_at' => '2026-12-28 10:00:00'], ['site_id' => 1]);
        $db->run('UPDATE {migrations} SET start_time = ?', ['2026-12-28 10:00:00']);
        $db->run('DELETE FROM {monthly_reports}');
        $db->run('DELETE FROM {stats_days}');
        $db->run('DELETE FROM {change_log}');
        $db->run('DELETE FROM {events}');
        // Fake report written on the day of installation (after sites.created_at)
        $db->insert('monthly_reports', [
            'month' => '2026-11',
            'created_at' => '2026-12-28 11:00:00',
            'data' => '{"month":"2026-11"}',
        ]);

        $this->assertSame('2026-12', ReportArchive::createdMonth($db));
        $this->assertSame([], ReportArchive::months($db));
        $this->assertNull(ReportArchive::get($db, '2026-11'));
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {monthly_reports} WHERE month = '2026-11'"), 'row is kept, not deleted');
    }

    public function testCopiedSiteShowsNoReportsFromTemplateSite(): void
    {
        $db = $this->db();
        $db->update('sites', ['created_at' => '2026-01-10 09:00:00'], ['site_id' => 1]);
        foreach (['2026-09', '2026-10', '2026-11'] as $m) {
            $db->insertIgnore('monthly_reports', [
                'month' => $m,
                'created_at' => $m . '-28 00:00:00',
                'data' => '{"month":"' . $m . '"}',
            ]);
        }

        Sites::provision($db, (array) $db->one("SELECT * FROM {sites} WHERE prefix = 'tl3_'"));
        $db->update('sites', ['created_at' => '2026-12-28 14:30:00'], ['prefix' => 'tl3_']);
        $copyDb = $db->forSite('tl3_');

        $this->assertSame([], ReportArchive::months($copyDb));
        $this->assertSame(0, (int) $copyDb->value('SELECT COUNT(*) FROM {monthly_reports}'));

        ReportArchive::runIfDue($this->siteApp('tl3_'), new DateTimeImmutable('2026-12-29 12:00:00'));
        $this->assertSame([], ReportArchive::months($copyDb));
    }

    public function testAllSitesReportSkipsSitesThatDidNotExistInThatMonth(): void
    {
        $db = $this->db();
        Sites::provision($db, (array) $db->one("SELECT * FROM {sites} WHERE prefix = 'tl2_'"));
        $db->update('sites', ['created_at' => '2026-01-01 00:00:00'], ['site_id' => 1]);
        $db->update('sites', ['created_at' => '2026-12-28 14:30:00'], ['prefix' => 'tl2_']);
        $db->upsert('settings', ['name' => 'report_all_sites', 'value' => '1'], ['name']);

        $prev = getenv('TALEA_MULTISITE');
        putenv('TALEA_MULTISITE=1');
        try {
            $nov = AllSitesReport::collect($this->siteApp('tl_'), new DateTimeImmutable('2026-11-01'));
            $this->assertSame([], $nov, 'site created in Dec 2026 is not in the Nov 2026 combined report');

            $dec = AllSitesReport::collect($this->siteApp('tl_'), new DateTimeImmutable('2026-12-01'));
            $this->assertCount(1, $dec, 'site created in Dec 2026 IS in the Dec 2026 combined report');
        } finally {
            putenv($prev === false ? 'TALEA_MULTISITE' : 'TALEA_MULTISITE=' . $prev);
        }
    }

    public function testExistingInstallationWithoutReliableCreationDateKeepsRealReports(): void
    {
        $db = $this->db();
        // Case A: Real report stored BEFORE CreateSites migration ran on 2026-11-15
        $db->update('sites', ['created_at' => '2026-11-15 10:00:00'], ['site_id' => 1]);
        $db->run('DELETE FROM {monthly_reports}');
        $db->insert('monthly_reports', [
            'month' => '2026-10',
            'created_at' => '2026-11-01 00:05:00',
            'data' => '{"month":"2026-10"}',
        ]);
        $this->assertNull(ReportArchive::createdMonth($db));
        $this->assertSame(['2026-10'], array_column(ReportArchive::months($db), 'month'));
        $this->assertNotNull(ReportArchive::get($db, '2026-10'));

        // Case B: Earlier migration start_time predates sites.created_at (upgraded existing install)
        $db->run('DELETE FROM {monthly_reports}');
        $db->insert('monthly_reports', [
            'month' => '2026-10',
            'created_at' => '2026-11-16 00:05:00',
            'data' => '{"month":"2026-10"}',
        ]);
        $firstVersion = $db->value('SELECT MIN(version) FROM {migrations}');
        $db->update('migrations', ['start_time' => '2026-04-01 09:00:00'], ['version' => $firstVersion]);
        $this->assertNull(ReportArchive::createdMonth($db));
        $this->assertSame(['2026-10'], array_column(ReportArchive::months($db), 'month'));
    }

    public function testReportsTabEmptyStateAndActionsAndMcpForBrandNewSite(): void
    {
        $db = $this->db();
        Sites::provision($db, (array) $db->one("SELECT * FROM {sites} WHERE prefix = 'tl2_'"));
        $now = new DateTimeImmutable();
        $created = $now->format('Y-m-d H:i:s');
        $expectedFirst = $now->modify('first day of next month')->format('Y-m');
        $expectedEn = MonthlyReport::MONTHS[(int) substr($expectedFirst, 5, 2)] . ' ' . substr($expectedFirst, 0, 4);
        $db->update('sites', ['created_at' => $created], ['prefix' => 'tl2_']);

        $site2Row = (array) $db->one("SELECT * FROM {sites} WHERE prefix = 'tl2_'");
        $site2Db = $db->forSite('tl2_');
        $prevMonth = MonthlyReport::previousMonth($now)->format('Y-m');
        $site2Db->insert('monthly_reports', ['month' => $prevMonth, 'created_at' => $created, 'data' => '{"month":"' . $prevMonth . '"}']);

        $adminId = $db->insert('users', [
            'username' => 'report_admin',
            'password' => password_hash('ValidPass123!', PASSWORD_BCRYPT),
            'email' => 'report_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);
        $adminRow = $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]);
        $site2Meta = ['site_id' => (int) $site2Row['site_id'], 'public_id' => (string) $site2Row['public_id'], 'prefix' => 'tl2_', 'owner_prefix' => 'tl_', 'status' => 'live', 'ready' => true, 'host' => 'new.example'];

        $prevMulti = getenv('TALEA_MULTISITE');
        putenv('TALEA_MULTISITE=1');
        $oldSession = $_SESSION ?? null;
        try {
            $makeApp = function (string $method, array $get = [], array $post = []) use ($site2Db, $site2Meta, $adminId, $adminRow): App {
                $_SESSION = ['user_id' => $adminId, 'csrf' => 'tok'];
                $app = new App(
                    ['db' => $this->dbConfig() + ['site_prefix' => 'tl2_']],
                    new Request($get, $post, ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'new.example', 'SCRIPT_NAME' => '/admin.php']),
                    $site2Meta,
                    $site2Db,
                );
                (new ReflectionProperty(Session::class, 'started'))->setValue($app->session, true);
                (new ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $adminRow);

                return $app;
            };

            // English empty state announces when the first report will appear and hides pre-creation report
            $enResp = (new SettingsModule(new AdminKernel($makeApp('GET', ['module' => 'settings', 'tab' => 'reports']))))->handle('list');
            $this->assertStringContainsString('The first report will appear in early ' . $expectedEn . '.', $enResp->body);
            $this->assertStringNotContainsString('Preview last month', $enResp->body);

            // German (formal and informal) empty state
            $deText = Language::runWith('de', static fn (): string => t('The first report will appear in early %s.', \Talea\Core\ReportPage::monthName('2027-01')), 'admin-');
            $this->assertSame('Der erste Bericht erscheint Anfang Januar 2027.', $deText);

            // Direct view/download/preview/send of pre-creation month are refused
            $viewResp = (new SettingsModule(new AdminKernel($makeApp('GET', ['module' => 'settings', 'action' => 'report_view', 'month' => $prevMonth]))))->handle('report_view');
            $this->assertSame(404, $viewResp->status);

            $previewResp = (new SettingsModule(new AdminKernel($makeApp('GET', ['module' => 'settings', 'action' => 'report_preview']))))->handle('report_preview');
            $this->assertSame(302, $previewResp->status);

            // MCP list_monthly_reports returns empty and announces first available month
            $mcpResult = (new Tools($makeApp('POST')))->call('list_monthly_reports', []);
            $this->assertSame([], $mcpResult['reports']);
            $this->assertStringContainsString('early ' . $expectedEn, (string) $mcpResult['next']);
        } finally {
            putenv($prevMulti === false ? 'TALEA_MULTISITE' : 'TALEA_MULTISITE=' . $prevMulti);
            if ($oldSession === null) {
                unset($_SESSION);
            } else {
                $_SESSION = $oldSession;
            }
        }
    }

    /** TALEA-226c: monthly report debug notice uses Sie (formal) when german_register is formal. */
    public function testMonthlyReportUsesFormalRegisterForDebugNoticeInSieMode(): void
    {
        $db = $this->db();
        $db->run('DELETE FROM {monthly_reports}');
        $db->upsert('settings', ['name' => 'site_language', 'value' => 'de'], ['name']);
        $db->upsert('settings', ['name' => 'german_register', 'value' => 'formal'], ['name']);
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://example.test'], ['name']);

        Language::setAdminRegister('informal');
        try {
            $app = new App(
                ['debug' => true, 'db' => $this->dbConfig()],
                new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test', 'SCRIPT_NAME' => '/index.php']),
                null,
                $db,
            );
            $mail = MonthlyReport::compose($app, new DateTimeImmutable('2026-11-01'));
            $this->assertStringContainsString('schalten Sie ihn', $mail['html'], 'Monthly report debug notice must use formal Sie');
            $this->assertStringNotContainsString('schalte ihn', $mail['html'], 'Monthly report debug notice must not use informal du in Sie mode');
        } finally {
            Language::set('en');
            Language::setAdminRegister('');
            Language::setSiteRegister('');
        }
    }
}
