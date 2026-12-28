<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * TALEA-191: end-to-end multisite verification that all four admin displays (switcher, All sites, Overview,
 * Settings -> Address and visibility) agree with each other and with what anonymous visitors see across all
 * four combinations of sites.status and maintenance, immediately after saving (including with warm page cache).
 */
#[Group('site')]
final class EffectiveSiteStatusTest extends SiteTestCase
{
    private static ?Http $adminOnSecond = null;
    private static string $secondPublicId = '';

    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0']];
    }

    /** @return list<string> */
    private function onSecond(): array
    {
        return ['Host: second.test:' . $this->site()->port];
    }

    private function secondAdmin(): Http
    {
        return self::$adminOnSecond ?? throw new \LogicException('Second site admin not signed in yet.');
    }

    private function extractSwitcherCurrentBadge(string $html): string
    {
        $this->assertMatchesRegularExpression(
            '/<li class="sites-current"[^>]*>.*?<span class="badge[^"]*">([^<]+)<\/span>/s',
            $html,
            'site switcher current badge missing',
        );
        preg_match('/<li class="sites-current"[^>]*>.*?<span class="badge[^"]*">([^<]+)<\/span>/s', $html, $m);

        return $m[1];
    }

    private function extractSwitcherOtherBadge(string $html, string $publicId): string
    {
        $pattern = '/<li[^>]*>(?:(?!<\/li>).)*?id="switch-' . preg_quote($publicId, '/') . '"(?:(?!<\/li>).)*?<span class="badge[^"]*">([^<]+)<\/span>(?:(?!<\/li>).)*?<\/li>/s';
        $this->assertMatchesRegularExpression($pattern, $html, 'site switcher other badge missing for ' . $publicId);
        preg_match($pattern, $html, $m);

        return $m[1];
    }

    private function extractTableRowBadge(string $html, string $publicId): string
    {
        $idPat = preg_quote($publicId, '/');
        $pattern = '/<tr>(?:(?!<\/tr>).)*?(?:id=' . $idPat . '|\/edit\/' . $idPat . ')(?:(?!<\/tr>).)*?<\/tr>/s';
        $this->assertMatchesRegularExpression($pattern, $html, 'table row missing for ' . $publicId);
        preg_match($pattern, $html, $row);
        $this->assertMatchesRegularExpression('/<td><span class="badge[^"]*">([^<]+)<\/span><\/td>/', $row[0], 'status badge cell missing in row for ' . $publicId);
        preg_match('/<td><span class="badge[^"]*">([^<]+)<\/span><\/td>/', $row[0], $m);

        return $m[1];
    }

    private function saveSiteStatus(string $status): void
    {
        $admin = $this->site()->admin();
        $csrf = $admin->get('/admin.php?module=sites&action=edit&id=' . self::$secondPublicId)->csrf();
        $resp = $admin->post('/admin.php?module=sites&action=save', [
            '_csrf' => $csrf,
            'id' => self::$secondPublicId,
            'name' => 'Second Site',
            'status' => $status,
            'redirect_to' => '',
        ]);
        $this->assertSame(302, $resp->status);
    }

    private function saveAddressSettings(array $fields): Response
    {
        $admin2 = $this->secondAdmin();
        $csrf = $admin2->get('/admin.php?module=settings&tab=address', $this->onSecond())->csrf();

        return $admin2->post('/admin.php?module=settings&action=save', [
            '_csrf' => $csrf,
            'tab' => 'address',
        ] + $fields, $this->onSecond());
    }

    public function testSetupSecondSiteStartsPausedWithNoMaintenanceRow(): void
    {
        $site = $this->site();
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin());

        $csrf = $site->admin()->get('/admin.php?module=sites&action=new')->csrf();
        $site->admin()->post('/admin.php?module=sites&action=create', ['_csrf' => $csrf, 'name' => 'Second Site', 'from' => '']);
        $this->assertStringContainsString('site tl2_: ready', $site->cli(['system/docker.php', 'cron'], ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0']));

        self::$secondPublicId = $site->publicId('sites', 2);
        $editCsrf = $site->admin()->get('/admin.php?module=sites&action=edit&id=' . self::$secondPublicId)->csrf();
        $site->admin()->post('/admin.php?module=sites&action=domain_add', ['_csrf' => $editCsrf, 'id' => self::$secondPublicId, 'host' => 'second.test']);

        $site->exec("DELETE FROM tl2_settings WHERE name IN ('site_name', 'home_page', 'maintenance')");
        $site->exec("INSERT INTO tl2_settings (name, value) VALUES ('site_name', 'Second Site')");
        $site->exec("INSERT INTO tl2_pages (public_id, title, slug, text, visible, sort_order) VALUES ('33333333-3333-4333-8333-333333333333', 'Welcome Second', 'welcome', '<p>Public content of Second Site</p>', TRUE, 1)");
        $homeId = (int) $site->value("SELECT page_id FROM tl2_pages WHERE slug = 'welcome'");
        $site->exec("INSERT INTO tl2_settings (name, value) VALUES ('home_page', ?)", [(string) $homeId]);

        // Sign in directly on second.test via /admin/local
        self::$adminOnSecond = $site->client('admin2');
        $loginPage = self::$adminOnSecond->get('/admin/local', $this->onSecond());
        self::$adminOnSecond->post('/admin/local', ['_csrf' => $loginPage->csrf(), 'username' => 'admin', 'password' => $site->password, 'local_login' => '1'], $this->onSecond());
        $this->assertSame(200, self::$adminOnSecond->get('/admin.php', $this->onSecond())->status);

        // New site starts with sites.status = 'paused' and no maintenance row
        $this->assertSame('paused', (string) $site->value('SELECT status FROM tl_sites WHERE site_id = 2'));
        $this->assertNull($site->value("SELECT value FROM tl2_settings WHERE name = 'maintenance'"));
    }

    public function testAllFourCombinationsAgreeAcrossAllFourDisplaysAndVisitorExperience(): void
    {
        $site = $this->site();
        $admin1 = $site->admin();
        $admin2 = $this->secondAdmin();

        // 1. Combo (sites.status='paused', maintenance='0' / missing): default state of a new site!
        $visitor1 = $site->client('v1')->get('/', $this->onSecond());
        $this->assertSame(503, $visitor1->status);
        $this->assertStringContainsString('This site is not public yet', $visitor1->body);
        $signedIn1 = $admin2->get('/', $this->onSecond());
        $this->assertSame(200, $signedIn1->status);
        $this->assertStringContainsString('Public content of Second Site', $signedIn1->body);

        $addr1 = $admin2->get('/admin.php?module=settings&tab=address', $this->onSecond());
        $this->assertSame(200, $addr1->status);
        $this->assertStringNotContainsString('Visitors see the site.', $addr1->body, 'Settings must not show Live when sites.status=paused');
        $this->assertStringContainsString('This site is paused in Sites.', $addr1->body);
        $this->assertStringContainsString('admin/sites/edit/' . self::$secondPublicId, $addr1->body, 'Admin sees link to switch site status');
        $this->assertSame('Paused', $this->extractSwitcherCurrentBadge($addr1->body));
        $this->assertSame('Paused', $this->extractSwitcherOtherBadge($admin1->get('/admin.php')->body, self::$secondPublicId));
        $this->assertSame('Paused', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites')->body, self::$secondPublicId));
        $this->assertSame('Paused', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites&action=overview')->body, self::$secondPublicId));

        // Saving other fields on Settings -> Address while sites.status='paused' must preserve maintenance='0'
        $saveOther = $this->saveAddressSettings(['maintenance' => '0', 'maintenance_text' => 'Custom notice text', 'indexing' => '1']);
        $this->assertSame(302, $saveOther->status);
        $this->assertSame('0', (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'maintenance'"));
        $this->assertSame('Custom notice text', (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'maintenance_text'"));

        // 2. Combo (sites.status='live', maintenance='0'): set live via Sites -> Edit (immediately visible!)
        $this->saveSiteStatus('live');
        $visitor2 = $site->client('v2')->get('/', $this->onSecond());
        $this->assertSame(200, $visitor2->status);
        $this->assertStringContainsString('Public content of Second Site', $visitor2->body);
        $signedIn2 = $admin2->get('/', $this->onSecond());
        $this->assertSame(200, $signedIn2->status);

        $addr2 = $admin2->get('/admin.php?module=settings&tab=address', $this->onSecond());
        $this->assertStringContainsString('type="radio" name="maintenance" value="0" checked', $addr2->body);
        $this->assertSame('Live', $this->extractSwitcherCurrentBadge($addr2->body));
        $this->assertSame('Live', $this->extractSwitcherOtherBadge($admin1->get('/admin.php')->body, self::$secondPublicId));
        $this->assertSame('Live', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites')->body, self::$secondPublicId));
        $this->assertSame('Live', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites&action=overview')->body, self::$secondPublicId));

        // 3. Combo (sites.status='live', maintenance='1'): enable maintenance via Settings -> Address (warm page cache must clear immediately!)
        $saveMaintOn = $this->saveAddressSettings(['maintenance' => '1', 'maintenance_text' => 'Custom notice text', 'indexing' => '1']);
        $this->assertSame(302, $saveMaintOn->status);

        $visitor3 = $site->client('v3')->get('/', $this->onSecond());
        $this->assertSame(503, $visitor3->status);
        $this->assertStringContainsString('Custom notice text', $visitor3->body);
        $signedIn3 = $admin2->get('/', $this->onSecond());
        $this->assertSame(200, $signedIn3->status);
        $this->assertStringContainsString('Public content of Second Site', $signedIn3->body);

        $addr3 = $admin2->get('/admin.php?module=settings&tab=address', $this->onSecond());
        $this->assertStringContainsString('type="radio" name="maintenance" value="1" checked', $addr3->body);
        $this->assertSame('Paused', $this->extractSwitcherCurrentBadge($addr3->body));
        $this->assertSame('Paused', $this->extractSwitcherOtherBadge($admin1->get('/admin.php')->body, self::$secondPublicId));
        $this->assertSame('Paused', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites')->body, self::$secondPublicId));
        $this->assertSame('Paused', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites&action=overview')->body, self::$secondPublicId));

        // 4. Combo (sites.status='paused', maintenance='1'): pause via Sites -> Edit while maintenance='1' stays on
        $this->saveSiteStatus('paused');
        $visitor4 = $site->client('v4')->get('/', $this->onSecond());
        $this->assertSame(503, $visitor4->status);
        $this->assertStringContainsString('This site is not public yet', $visitor4->body);
        $signedIn4 = $admin2->get('/', $this->onSecond());
        $this->assertSame(200, $signedIn4->status);
        $this->assertStringContainsString('Public content of Second Site', $signedIn4->body);

        $addr4 = $admin2->get('/admin.php?module=settings&tab=address', $this->onSecond());
        $this->assertStringNotContainsString('Visitors see the site.', $addr4->body);
        $this->assertStringContainsString('This site is paused in Sites.', $addr4->body);
        $this->assertStringContainsString('Maintenance mode is also switched on.', $addr4->body);
        $this->assertStringContainsString('<input type="hidden" name="maintenance" value="1">', $addr4->body);
        $this->assertSame('Paused', $this->extractSwitcherCurrentBadge($addr4->body));
        $this->assertSame('Paused', $this->extractSwitcherOtherBadge($admin1->get('/admin.php')->body, self::$secondPublicId));
        $this->assertSame('Paused', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites')->body, self::$secondPublicId));
        $this->assertSame('Paused', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites&action=overview')->body, self::$secondPublicId));

        // Saving other fields on Settings -> Address while (paused, 1) preserves maintenance='1'
        $saveAgain = $this->saveAddressSettings(['maintenance' => '1', 'maintenance_text' => 'Still paused', 'indexing' => '1']);
        $this->assertSame(302, $saveAgain->status);
        $this->assertSame('1', (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'maintenance'"));

        // Turning sites.status back to 'live' leaves maintenance='1' active, so all 4 displays still show Paused until maintenance is turned off
        $this->saveSiteStatus('live');
        $this->assertSame(503, $site->client('v5')->get('/', $this->onSecond())->status);
        $addr5 = $admin2->get('/admin.php?module=settings&tab=address', $this->onSecond());
        $this->assertStringContainsString('type="radio" name="maintenance" value="1" checked', $addr5->body);
        $this->assertSame('Paused', $this->extractSwitcherCurrentBadge($addr5->body));
        $this->assertSame('Paused', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites')->body, self::$secondPublicId));
        $this->assertSame('Paused', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites&action=overview')->body, self::$secondPublicId));

        // Turning maintenance off makes all 4 displays show Live and visitors get HTTP 200 immediately
        $this->assertSame(302, $this->saveAddressSettings(['maintenance' => '0', 'maintenance_text' => 'Still paused', 'indexing' => '1'])->status);
        $this->assertSame(200, $site->client('v6')->get('/', $this->onSecond())->status);
        $addr6 = $admin2->get('/admin.php?module=settings&tab=address', $this->onSecond());
        $this->assertStringContainsString('type="radio" name="maintenance" value="0" checked', $addr6->body);
        $this->assertSame('Live', $this->extractSwitcherCurrentBadge($addr6->body));
        $this->assertSame('Live', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites')->body, self::$secondPublicId));
        $this->assertSame('Live', $this->extractTableRowBadge($admin1->get('/admin.php?module=sites&action=overview')->body, self::$secondPublicId));
    }
}
