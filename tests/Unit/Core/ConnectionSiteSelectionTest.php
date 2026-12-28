<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Core\App;
use Talea\Core\ClaudeConnection;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\View;
use Talea\Mcp\Catalog;
use Talea\Tests\Support\FakeSettings;

/** Unit tests for per-connection multisite site selection (TALEA-183): parsing, encoding, fail-closed behaviour and views. */
#[CoversClass(ClaudeConnection::class)]
final class ConnectionSiteSelectionTest extends TestCase
{
    private string $stubDir = '';

    protected function setUp(): void
    {
        $this->stubDir = sys_get_temp_dir() . '/talea-site-sel-' . bin2hex(random_bytes(4));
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

    public function testParseAllowedSitesNullIsUnrestrictedAndValidListsDecode(): void
    {
        $this->assertNull(ClaudeConnection::parseAllowedSites(null));
        $this->assertSame([1], ClaudeConnection::parseAllowedSites('[1]'));
        $this->assertSame([2, 5], ClaudeConnection::parseAllowedSites('[2, 5, 2]'));
    }

    public function testParseAllowedSitesFailsClosedOnEmptyOrMalformedValues(): void
    {
        foreach (['', ' ', '[]', '{}', 'not-json', 'null', '1', '"1"', '["1"]', '[0]', '[-1]', '[1, 0]', '[1, "2"]', '[1, null]', '[true]', '{"0":1}', '[1.5]'] as $bad) {
            $this->assertSame([], ClaudeConnection::parseAllowedSites($bad), "Expected fail-closed [] for: {$bad}");
        }
    }

    public function testEncodeAllowedSitesSortsDeduplicatesAndPreservesNull(): void
    {
        $this->assertNull(ClaudeConnection::encodeAllowedSites(null));
        $this->assertSame('[1,2,3]', ClaudeConnection::encodeAllowedSites([3, 1, 2, 1]));
        $this->assertSame('[]', ClaudeConnection::encodeAllowedSites([]));
        $this->assertSame('[]', ClaudeConnection::encodeAllowedSites([0, -5]));
    }

    public function testSiteSummaryIntersectsWithSelectableSites(): void
    {
        $selectable = [
            ['site_id' => 1, 'public_id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Main', 'host' => 'main.test', 'current' => true],
            ['site_id' => 2, 'public_id' => '22222222-2222-4222-8222-222222222222', 'name' => 'Shop', 'host' => 'shop.test', 'current' => false],
        ];

        $unrestricted = ClaudeConnection::siteSummary(null, $selectable);
        $this->assertTrue($unrestricted['unrestricted']);
        $this->assertSame(['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222'], $unrestricted['selected_public_ids']);

        $partial = ClaudeConnection::siteSummary('[2, 3]', $selectable);
        $this->assertFalse($partial['unrestricted']);
        $this->assertSame(['22222222-2222-4222-8222-222222222222'], $partial['selected_public_ids']);
        $this->assertSame(['Shop'], $partial['names']);

        $broken = ClaudeConnection::siteSummary('corrupt', $selectable);
        $this->assertFalse($broken['unrestricted']);
        $this->assertSame([], $broken['selected_public_ids']);
        $this->assertSame([], $broken['names']);
    }

    public function testNoMcpToolChangesTokenSiteSelection(): void
    {
        foreach (array_keys(Catalog::TOOLS) as $tool) {
            $this->assertStringNotContainsString('token', $tool, 'MCP exposes no token management tools');
            $this->assertStringNotContainsString('allowed_sites', $tool);
        }
    }

    public function testOAuthAndAccountViewsRenderSiteSelectionInEnDeFormalAndDeInformal(): void
    {
        $selectable = [
            ['site_id' => 1, 'public_id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Studio', 'host' => 'studio.test', 'current' => true],
            ['site_id' => 2, 'public_id' => '22222222-2222-4222-8222-222222222222', 'name' => 'Courses', 'host' => 'courses.test', 'current' => false],
        ];
        $request = new Request([], [], ['HTTP_HOST' => 'studio.test', 'REQUEST_URI' => '/admin.php']);
        $view = new View([$this->stubDir, TALEA_SYSTEM . '/views']);
        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => ['prefix' => 'tl_']]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('view')->setValue($app, $view);
        $ref->getProperty('settings')->setValue($app, FakeSettings::site(['site_name' => 'Studio', 'site_url' => 'https://studio.test']));

        $locales = [
            ['en', '', 'Which sites may this connection access?', 'You can change this selection at any time', 'Change sites', 'Save sites', 'all allowed sites'],
            ['de', 'formal', 'Auf welche Websites darf diese Verbindung zugreifen?', 'Sie können diese Auswahl jederzeit', 'Websites ändern', 'Websites speichern', 'alle erlaubten Websites'],
            ['de', '', 'Auf welche Websites darf diese Verbindung zugreifen?', 'Du kannst diese Auswahl jederzeit', 'Websites ändern', 'Websites speichern', 'alle erlaubten Websites'],
        ];

        foreach ($locales as [$lang, $register, $heading, $helpSnippet, $changeSites, $saveSites, $allAllowed]) {
            $oauthHtml = Language::runWith($lang, fn (): string => $view->render('admin/oauth', [
                'app' => $app,
                'csrf' => '<input type="hidden" name="_csrf" value="tok">',
                'pending' => ['name' => 'Claude', 'redirect_uri' => 'https://claude.ai/cb'],
                'nonce' => 'abc',
                'error' => null,
                'username' => ['username' => 'admin', 'admin' => 2],
                'url' => 'claude.ai',
                'connected' => true,
                'selectableSites' => $selectable,
                'selectedSites' => ['11111111-1111-4111-8111-111111111111'],
                'selectedAccess' => 'drafts',
                'selectedToolSet' => 'essentials',
            ]), 'admin-', $register);

            $this->assertStringContainsString($heading, $oauthHtml, "{$lang}/{$register} consent heading");
            $this->assertStringContainsString($helpSnippet, $oauthHtml, "{$lang}/{$register} consent help");
            $this->assertMatchesRegularExpression('/value="11111111-1111-4111-8111-111111111111" checked/', $oauthHtml, 'current site pre-checked');
            $this->assertDoesNotMatchRegularExpression('/value="22222222-2222-4222-8222-222222222222" checked/', $oauthHtml, 'second site not pre-checked');

            $accountHtml = Language::runWith($lang, fn (): string => $view->render('admin/account', [
                'app' => $app,
                'username' => ['username' => 'admin', 'name' => 'Admin', 'email' => 'admin@example.test', 'admin' => 2, 'totp_secret' => ''],
                'csrf' => '<input type="hidden" name="_csrf" value="tok">',
                'tab' => 'claude',
                'backupCodes' => [],
                'newSecret' => '',
                'uri' => '',
                'codesLeft' => 0,
                'claude' => true,
                'keys' => [],
                'passkeyOnlyWanted' => false,
                'siteRequires' => false,
                'workingKeys' => 0,
                'remembered' => 0,
                'tokens' => [[
                    'public_id' => '33333333-3333-4333-8333-333333333333',
                    'name' => 'Legacy token',
                    'access' => 'full',
                    'tool_set' => 'all',
                    'allowed_sites' => null,
                    'created_at' => '2026-12-27 10:00:00',
                    'used_at' => null,
                    'expires_at' => null,
                ]],
                'apps' => [[
                    'client_id' => str_repeat('a', 32),
                    'name' => 'Claude',
                    'access' => 'drafts',
                    'tool_set' => 'essentials',
                    'allowed_sites' => '[1]',
                    'created_at' => '2026-12-27 10:00:00',
                    'used_at' => null,
                ]],
                'selectableSites' => $selectable,
                'newToken' => '',
                'mcpUrl' => 'https://studio.test/mcp',
            ]), 'admin-', $register);

            $this->assertStringContainsString($changeSites, $accountHtml, "{$lang}/{$register} change sites");
            $this->assertStringContainsString($saveSites, $accountHtml, "{$lang}/{$register} save sites");
            $this->assertStringContainsString($allAllowed, $accountHtml, "{$lang}/{$register} legacy badge");
            $this->assertStringContainsString('name="op" value="connection_sites"', $accountHtml);
            $this->assertStringContainsString('Studio', $accountHtml);
            $this->assertStringContainsString('Courses', $accountHtml);
        }

        // Without multisite (empty selectableSites), neither OAuth nor Account renders site selection controls
        $singleOAuth = Language::runWith('en', fn (): string => $view->render('admin/oauth', [
            'app' => $app, 'csrf' => '', 'pending' => ['name' => 'Claude', 'redirect_uri' => 'https://claude.ai/cb'], 'nonce' => 'abc',
            'error' => null, 'username' => ['username' => 'admin', 'admin' => 2], 'url' => 'claude.ai', 'connected' => true,
            'selectableSites' => [], 'selectedSites' => [], 'selectedAccess' => 'drafts', 'selectedToolSet' => 'essentials',
        ]), 'admin-');
        $this->assertStringNotContainsString('name="sites[]"', $singleOAuth);
    }
}
