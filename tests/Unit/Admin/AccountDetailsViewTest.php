<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\View;
use Talea\Tests\Support\FakeSettings;

/** My details tab rendering on My account (TALEA-190). */
final class AccountDetailsViewTest extends TestCase
{
    private string $stubDir = '';

    protected function setUp(): void
    {
        $this->stubDir = sys_get_temp_dir() . '/talea-account-details-' . bin2hex(random_bytes(4));
        mkdir($this->stubDir . '/admin', 0o777, true);
        file_put_contents($this->stubDir . '/admin/fresh_proof.php', '<div class="row"><label>proof</label></div>');
    }

    protected function tearDown(): void
    {
        Language::set('en');
        Language::setAdminRegister('');
        if ($this->stubDir !== '' && is_file($this->stubDir . '/admin/fresh_proof.php')) {
            unlink($this->stubDir . '/admin/fresh_proof.php');
            rmdir($this->stubDir . '/admin');
            rmdir($this->stubDir);
        }
    }

    private function renderDetailsTab(string $lang, string $register, string $siteRegister = 'informal'): string
    {
        $request = new Request([], [], ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php']);
        $view = new View([$this->stubDir, TALEA_SYSTEM . '/views']);
        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => ['prefix' => 'tl_']]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('view')->setValue($app, $view);
        $settings = FakeSettings::site(['site_url' => 'https://example.test', 'site_language' => $lang, 'german_register' => $siteRegister]);
        $ref->getProperty('settings')->setValue($app, $settings);
        $user = [
            'username' => 'admin',
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'url' => '',
            'position' => '',
            'photo' => '',
            'bio' => '',
            'language' => $lang,
            'register' => $register,
            'admin' => 2,
            'totp_secret' => '',
        ];

        return Language::runWith($lang, fn (): string => $view->render('admin/account', [
            'app' => $app,
            'username' => $user,
            'csrf' => '<input type="hidden" name="_csrf" value="tok">',
            'tab' => 'details',
            'backupCodes' => [],
            'newSecret' => '',
            'uri' => '',
            'codesLeft' => 0,
            'claude' => false,
            'keys' => [],
            'passkeyOnlyWanted' => false,
            'siteRequires' => false,
            'workingKeys' => 0,
            'remembered' => 0,
            'tokens' => [],
            'apps' => [],
            'newToken' => '',
            'mcpUrl' => 'https://example.test/mcp',
        ]), 'admin-', Language::adminRegister($user, $settings));
    }

    public function testAdministrationLanguageHelpShowsOnlyEnglishCue(): void
    {
        $locales = [
            'en' => ['en', ''],
            'de-formal' => ['de', 'formal'],
            'de-informal' => ['de', 'informal'],
        ];

        foreach ($locales as $localeName => [$lang, $register]) {
            $html = $this->renderDetailsTab($lang, $register);

            $this->assertStringContainsString('</select><span class="help">Language</span></div></div>', $html, "{$localeName}: administration language help text is 'Language'");
            $this->assertStringNotContainsString('Jazyk', $html, "{$localeName}: Czech suffix is absent");
        }
    }

    public function testRegisterSelectorShowsEffectiveChoiceForEmptyAndExplicitUserRegister(): void
    {
        // No own choice (register = '') follows the website's register
        $emptyOnFormal = $this->renderDetailsTab('de', '', 'formal');
        $this->assertStringContainsString('<option value="formal" selected>', $emptyOnFormal, 'empty user register on formal site selects formal');
        $this->assertStringNotContainsString('<option value="informal" selected>', $emptyOnFormal);

        $emptyOnInformal = $this->renderDetailsTab('de', '', 'informal');
        $this->assertStringContainsString('<option value="informal" selected>', $emptyOnInformal, 'empty user register on informal site selects informal');
        $this->assertStringNotContainsString('<option value="formal" selected>', $emptyOnInformal);

        // Explicit choice always overrides the website's register
        $duOnFormal = $this->renderDetailsTab('de', 'informal', 'formal');
        $this->assertStringContainsString('<option value="informal" selected>', $duOnFormal, 'explicit informal on formal site selects informal');
        $this->assertStringNotContainsString('<option value="formal" selected>', $duOnFormal);

        $sieOnInformal = $this->renderDetailsTab('de', 'formal', 'informal');
        $this->assertStringContainsString('<option value="formal" selected>', $sieOnInformal, 'explicit formal on informal site selects formal');
        $this->assertStringNotContainsString('<option value="informal" selected>', $sieOnInformal);
    }
}
