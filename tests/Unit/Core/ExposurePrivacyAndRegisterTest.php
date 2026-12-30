<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Talea\Core\App;
use Talea\Core\Exposure;
use Talea\Core\Language;
use Talea\Core\MonthlyReport;
use Talea\Core\Privacy;
use Talea\Core\Request;
use Talea\Tests\Support\FakeSettings;

final class ExposurePrivacyAndRegisterTest extends TestCase
{
    protected function tearDown(): void
    {
        Language::set('en');
        Language::setSiteRegister('');
        Language::setAdminRegister('');
    }

    public function testExposureAndPrivacyErrorsTranslateIntoGerman(): void
    {
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');

        $this->assertStringNotContainsString(
            'the site did not answer at',
            Exposure::errorText('the site did not answer at https://example.test/config.php'),
            'Stored English exposure error must translate in German'
        );
        $this->assertStringContainsString(
            'https://example.test/config.php',
            Exposure::errorText('the site did not answer at https://example.test/config.php')
        );

        $this->assertStringNotContainsString(
            'the site did not answer at',
            Privacy::scanErrorText('the site did not answer at https://example.test/'),
            'Stored English cookie scan error must translate in German'
        );
        $this->assertStringNotContainsString(
            'curl is not available',
            Privacy::scanErrorText('curl is not available'),
            'Stored curl error must translate in German'
        );
    }

    public function testExposureRunStoresNeutralAndTranslatesOnDisplayInBothDirections(): void
    {
        $makeApp = static function (): App {
            $db = new \Talea\Core\Db('sqlite::memory:', '', '', 'tl_');
            $db->run('CREATE TABLE tl_settings (name TEXT PRIMARY KEY, value TEXT)');
            $db->insert('settings', ['name' => 'site_url', 'value' => 'https://example.test']);

            return new App(
                ['db' => ['driver' => 'sqlite', 'name' => ':memory:', 'prefix' => 'tl_']],
                new Request([], [], [
                    'REQUEST_METHOD' => 'GET',
                    'REQUEST_URI' => '/',
                    'HTTP_HOST' => 'example.test',
                    'SCRIPT_NAME' => '/index.php',
                ]),
                null,
                $db,
            );
        };

        // Run under German -> stored value stays English/neutral -> displays in English and German
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');
        $deRun = Exposure::run($makeApp(), static fn (string $url): ?array => null);
        $this->assertSame('unreachable', $deRun['state']);
        $this->assertStringStartsWith('the site did not answer at https://example.test/', $deRun['error'], 'Exposure::run must store language-neutral English error');

        Language::set('en', 'admin-');
        $this->assertStringStartsWith('the site did not answer at https://example.test/', Exposure::errorText($deRun['error']));
        Language::set('de', 'admin-');
        $this->assertStringStartsWith('die Website hat unter https://example.test/', Exposure::errorText($deRun['error']));

        // Run under English -> displays in German and English
        Language::set('en', 'admin-');
        $enRun = Exposure::run($makeApp(), static fn (string $url): ?array => null);
        $this->assertStringStartsWith('the site did not answer at https://example.test/', $enRun['error']);
        Language::set('de', 'admin-');
        $this->assertStringStartsWith('die Website hat unter https://example.test/', Exposure::errorText($enRun['error']));
        Language::set('en', 'admin-');
        $this->assertStringStartsWith('the site did not answer at https://example.test/', Exposure::errorText($enRun['error']));
    }

    public function testPrivacyScanStoresNeutralAndTranslatesOnDisplayAndSettingsFlash(): void
    {
        $makeApp = static function (): App {
            $db = new \Talea\Core\Db('sqlite::memory:', '', '', 'tl_');
            $db->run('CREATE TABLE tl_settings (name TEXT PRIMARY KEY, value TEXT)');
            $db->run('CREATE TABLE tl_pages (page_id INTEGER PRIMARY KEY, slug TEXT, visible INTEGER, deleted_at TEXT, language TEXT, parent_id INTEGER, sort_order INTEGER)');
            $db->insert('settings', ['name' => 'site_url', 'value' => 'https://example.test']);

            return new App(
                ['db' => ['driver' => 'sqlite', 'name' => ':memory:', 'prefix' => 'tl_']],
                new Request([], [], [
                    'REQUEST_METHOD' => 'GET',
                    'REQUEST_URI' => '/',
                    'HTTP_HOST' => 'example.test',
                    'SCRIPT_NAME' => '/index.php',
                ]),
                null,
                $db,
            );
        };

        // Run under German -> stored value stays English/neutral -> displays in English and German
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');
        $deScan = Privacy::scan($makeApp(), static fn (string $url): ?array => null);
        $this->assertSame('the site did not answer at http://example.test/', $deScan['error'], 'Privacy::scan must store language-neutral English error');

        Language::set('en', 'admin-');
        $this->assertSame('the site did not answer at http://example.test/', Privacy::scanErrorText($deScan['error']));
        $this->assertSame('curl is not available', Privacy::scanErrorText('curl is not available'));

        Language::set('de', 'admin-');
        $this->assertSame('die Website hat unter http://example.test/ nicht geantwortet', Privacy::scanErrorText($deScan['error']));
        $this->assertSame('curl ist nicht verfügbar', Privacy::scanErrorText('curl is not available'));

        // Run under English -> displays in German and English
        Language::set('en', 'admin-');
        $enScan = Privacy::scan($makeApp(), static fn (string $url): ?array => null);
        $this->assertSame('the site did not answer at http://example.test/', $enScan['error']);
        Language::set('de', 'admin-');
        $this->assertSame('die Website hat unter http://example.test/ nicht geantwortet', Privacy::scanErrorText($enScan['error']));
        Language::set('en', 'admin-');
        $this->assertSame('the site did not answer at http://example.test/', Privacy::scanErrorText($enScan['error']));

        // Settings::actionCookieScan() translates $scan['error'] via Privacy::scanErrorText() before flashing
        $settingsSrc = (string) file_get_contents(TALEA_SYSTEM . '/src/Admin/Modules/Settings.php');
        $this->assertStringContainsString('Privacy::scanErrorText($scan[\'error\'])', $settingsSrc);
    }

    public function testLoggedOutAdminRegisterFollowsSiteRegister(): void
    {
        $formal = FakeSettings::site(['site_language' => 'de', 'german_register' => 'formal']);
        $informal = FakeSettings::site(['site_language' => 'de', 'german_register' => 'informal']);

        $this->assertSame('formal', Language::adminRegister(null, $formal), 'logged-out admin follows site formal register');
        $this->assertSame('informal', Language::adminRegister(null, $informal), 'logged-out admin follows site informal register');
        $this->assertSame('informal', Language::adminRegister(['register' => ''], $formal), 'signed-in user with empty register (du) stays informal on a formal site');
        $this->assertSame('informal', Language::adminRegister(['register' => 'informal'], $formal), 'signed-in user choice overrides site register');
        $this->assertSame('formal', Language::adminRegister(['register' => 'formal'], $informal), 'signed-in user choice overrides site register');

        // Account save writes explicit 'informal' instead of empty string for du
        $accountSrc = (string) file_get_contents(TALEA_SYSTEM . '/src/Admin/Account.php');
        $this->assertStringContainsString("'register' => \$r->post('register') === 'formal' ? 'formal' : 'informal'", $accountSrc);
    }

    public function testMonthlyReportRenderRespectsFormalRegisterEvenWhenAdminRegisterIsInformal(): void
    {
        Language::setAdminRegister('informal');
        $settings = FakeSettings::site([
            'site_language' => 'de',
            'german_register' => 'formal',
            'site_name' => 'Atelier Nord',
        ]);

        // Also test MonthlyReport::render() itself translates strings with formal register when adminRegister is informal
        $data = [
            'month' => '2026-11',
            'traffic' => null,
            'searches' => null,
            'enquiries' => null,
            'bookings' => null,
            'newsletters' => null,
            'changes' => ['people' => 0, 'claude' => 0],
            'problems' => [],
            'errors' => 0,
            'waiting' => [['label' => 'Pages', 'count' => 1]],
        ];

        $rendered = MonthlyReport::render($data, $settings, 'https://example.test');
        $this->assertStringContainsString('finden Sie unter Einstellungen', $rendered['html'], 'MonthlyReport::render uses formal Sie');
        $this->assertStringNotContainsString('findest du', $rendered['html'], 'MonthlyReport::render does not fall back to informal du');
    }
}
