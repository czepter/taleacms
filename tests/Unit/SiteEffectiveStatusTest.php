<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Sites;
use Talea\Tests\Support\FakeSettings;

#[CoversClass(Sites::class)]
final class SiteEffectiveStatusTest extends TestCase
{
    protected function tearDown(): void
    {
        Language::set('en');
        Language::setAdminRegister('');
    }

    /** @return iterable<string, array{0: string, 1: bool, 2: string}> */
    public static function statusCombinations(): iterable
    {
        yield 'live + maintenance off => live' => ['live', false, 'live'];
        yield 'live + maintenance on => paused' => ['live', true, 'paused'];
        yield 'paused + maintenance off => paused' => ['paused', false, 'paused'];
        yield 'paused + maintenance on => paused' => ['paused', true, 'paused'];
        yield 'archived + maintenance off => archived' => ['archived', false, 'archived'];
        yield 'archived + maintenance on => archived' => ['archived', true, 'archived'];
        yield 'trashed + maintenance off => trashed' => ['trashed', false, 'trashed'];
        yield 'trashed + maintenance on => trashed' => ['trashed', true, 'trashed'];
    }

    #[DataProvider('statusCombinations')]
    public function testEffectiveStatusRule(string $siteStatus, bool $maintenance, string $expected): void
    {
        $this->assertSame($expected, Sites::effectiveStatus($siteStatus, $maintenance));
    }

    public function testAddressViewWhenPausedShowsNoLiveAndGatesSwitchLinkByExistingPermission(): void
    {
        $sitePid = '22222222-2222-4222-8222-222222222222';
        $render = static function (string $siteStatus, string $maintenance, bool $canManageSites) use ($sitePid): string {
            $app = new App(
                ['db' => ['driver' => 'sqlite', 'name' => ':memory:', 'prefix' => 'tl_']],
                new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/settings?tab=address', 'HTTP_HOST' => 'second.test', 'SCRIPT_NAME' => '/admin.php']),
            );
            (new \ReflectionProperty($app, 'settings'))->setValue($app, FakeSettings::site(['extensions' => '']));

            $values = ['maintenance' => $maintenance, 'maintenance_text' => 'Back soon', 'indexing' => '1', 'redirect_to_site_url' => '0', 'short_link_domain' => ''];
            $address = ['site' => ['site_id' => 2, 'public_id' => $sitePid, 'status' => $siteStatus, 'domains' => []], 'host' => 'second.test', 'dnsOnly' => false];
            $field = static function (string $key, string $labelText) use ($values): void {
                echo '<input name="' . e($key) . '" value="' . e($values[$key] ?? '') . '">';
            };

            ob_start();
            require TALEA_SYSTEM . '/views/admin/settings/address.php';

            return (string) ob_get_clean();
        };

        // 1. Paused via sites.status + maintenance=0 + user WITH sites permission: no Live radio, clear paused notice + link to Sites edit, hidden maintenance=0
        $withRight = $render('paused', '0', true);
        $this->assertStringNotContainsString('Visitors see the site.', $withRight);
        $this->assertStringNotContainsString('type="radio" name="maintenance"', $withRight);
        $this->assertStringContainsString('<span class="badge badge-draft">Paused</span>', $withRight);
        $this->assertStringContainsString('This site is paused in Sites. Visitors see a notice instead of the site until you set it live there.', $withRight);
        $this->assertStringContainsString('admin/sites/edit/' . $sitePid, $withRight);
        $this->assertStringContainsString('Change site status', $withRight);
        $this->assertStringContainsString('<input type="hidden" name="maintenance" value="0">', $withRight);
        $this->assertStringNotContainsString('Maintenance mode is also switched on.', $withRight);

        // 2. Paused via sites.status + maintenance=0 + user WITHOUT sites permission: notice ONLY, NO link to Sites edit
        $withoutRight = $render('paused', '0', false);
        $this->assertStringNotContainsString('Visitors see the site.', $withoutRight);
        $this->assertStringNotContainsString('type="radio" name="maintenance"', $withoutRight);
        $this->assertStringContainsString('<span class="badge badge-draft">Paused</span>', $withoutRight);
        $this->assertStringContainsString('This site is paused in Sites. Visitors see a notice instead of the site until an administrator sets it live there.', $withoutRight);
        $this->assertStringNotContainsString('admin/sites/edit', $withoutRight);
        $this->assertStringNotContainsString('Change site status', $withoutRight);
        $this->assertStringContainsString('<input type="hidden" name="maintenance" value="0">', $withoutRight);

        // 3. Paused via sites.status + maintenance=1: also notes maintenance mode and preserves maintenance=1 in hidden input
        $bothPaused = $render('paused', '1', true);
        $this->assertStringNotContainsString('Visitors see the site.', $bothPaused);
        $this->assertStringContainsString('Maintenance mode is also switched on.', $bothPaused);
        $this->assertStringContainsString('<input type="hidden" name="maintenance" value="1">', $bothPaused);

        // 4. Live via sites.status + maintenance=1: radio buttons shown with Paused checked
        $liveMaintOn = $render('live', '1', true);
        $this->assertStringContainsString('type="radio" name="maintenance" value="1" checked', $liveMaintOn);
        $this->assertStringNotContainsString('type="radio" name="maintenance" value="0" checked', $liveMaintOn);

        // 5. Live via sites.status + maintenance=0: radio buttons shown with Live checked
        $liveMaintOff = $render('live', '0', true);
        $this->assertStringContainsString('type="radio" name="maintenance" value="0" checked', $liveMaintOff);
        $this->assertStringNotContainsString('type="radio" name="maintenance" value="1" checked', $liveMaintOff);

        // 6. Archived via sites.status: no Live radio, clear archived notice, link only with right
        $archivedWithRight = $render('archived', '0', true);
        $this->assertStringNotContainsString('Visitors see the site.', $archivedWithRight);
        $this->assertStringContainsString('<span class="badge">Archived</span>', $archivedWithRight);
        $this->assertStringContainsString('admin/sites/edit/' . $sitePid, $archivedWithRight);

        $archivedWithoutRight = $render('archived', '0', false);
        $this->assertStringNotContainsString('admin/sites/edit', $archivedWithoutRight);
    }

    public function testTranslationsExistForEnglishAndGermanFormalAndInformal(): void
    {
        $adminDe = require TALEA_SYSTEM . '/languages/admin-de.php';
        $adminDeDu = require TALEA_SYSTEM . '/languages/admin-de-du.php';

        $keys = [
            'Change site status',
            'Maintenance mode is also switched on.',
            'This site is archived in Sites. Only an administrator can change its status there.',
            'This site is archived in Sites. You can change its status there.',
            'This site is paused in Sites. Visitors see a notice instead of the site until an administrator sets it live there.',
            'This site is paused in Sites. Visitors see a notice instead of the site until you set it live there.',
        ];
        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $adminDe, 'Missing German formal translation for: ' . $key);
            $this->assertNotSame('', $adminDe[$key]);
        }

        // Formal (Sie) vs informal (du) runtime resolution
        $pausedMsg = 'This site is paused in Sites. Visitors see a notice instead of the site until you set it live there.';
        $this->assertSame($pausedMsg, Language::runWith('en', fn (): string => t($pausedMsg), 'admin-'));
        $this->assertStringContainsString('bis Sie sie dort live schalten.', Language::runWith('de', fn (): string => t($pausedMsg), 'admin-', 'formal'));
        $this->assertStringContainsString('bis du sie dort live schaltest.', Language::runWith('de', fn (): string => t($pausedMsg), 'admin-', 'informal'));
        $this->assertArrayHasKey($pausedMsg, $adminDeDu);

        $archivedMsg = 'This site is archived in Sites. You can change its status there.';
        $this->assertStringContainsString('Sie können', Language::runWith('de', fn (): string => t($archivedMsg), 'admin-', 'formal'));
        $this->assertStringContainsString('Du kannst', Language::runWith('de', fn (): string => t($archivedMsg), 'admin-', 'informal'));
        $this->assertArrayHasKey($archivedMsg, $adminDeDu);
    }
}
