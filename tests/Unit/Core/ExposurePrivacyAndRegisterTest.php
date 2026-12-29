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

    public function testExposureRunUsesTranslatedError(): void
    {
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');

        $db = new \Talea\Core\Db('sqlite::memory:', '', '', 'tl_');
        $db->run('CREATE TABLE tl_settings (name TEXT PRIMARY KEY, value TEXT)');
        $db->insert('settings', ['name' => 'site_url', 'value' => 'https://example.test']);
        $app = new App(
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

        $result = Exposure::run($app, static fn (string $url): ?array => null);
        $this->assertSame('unreachable', $result['state']);
        $this->assertStringContainsString('die Website hat unter', $result['error']);
        $this->assertStringNotContainsString('the site did not answer at', $result['error']);
    }

    public function testLoggedOutAdminRegisterFollowsSiteRegister(): void
    {
        $formal = FakeSettings::site(['site_language' => 'de', 'german_register' => 'formal']);
        $informal = FakeSettings::site(['site_language' => 'de', 'german_register' => 'informal']);

        $this->assertSame('formal', Language::adminRegister(null, $formal), 'logged-out admin follows site formal register');
        $this->assertSame('informal', Language::adminRegister(null, $informal), 'logged-out admin follows site informal register');
        $this->assertSame('informal', Language::adminRegister(['register' => 'informal'], $formal), 'signed-in user choice overrides site register');
        $this->assertSame('formal', Language::adminRegister(['register' => 'formal'], $informal), 'signed-in user choice overrides site register');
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
