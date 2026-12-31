<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Admin\Modules\Claude;
use Talea\Core\App;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\View;
use Talea\Tests\Support\FakeSettings;

/** View tests for Settings → AI (TALEA-213) and AI connections (TALEA-214) across EN, DE formal (Sie) and DE informal (du). */
final class AiSettingsAndConnectionsViewTest extends TestCase
{
    private string $stubDir = '';

    protected function setUp(): void
    {
        $this->stubDir = sys_get_temp_dir() . '/talea-ai-views-' . bin2hex(random_bytes(4));
        mkdir($this->stubDir . '/admin', 0o777, true);
        file_put_contents($this->stubDir . '/admin/fresh_proof.php', '<div class="row"><label>proof</label></div>');
        file_put_contents($this->stubDir . '/admin/claude_panel.php', '<section class="notice claude-status">status-panel</section>');
    }

    protected function tearDown(): void
    {
        Language::set('en');
        Language::setAdminRegister('');
        if ($this->stubDir !== '' && is_dir($this->stubDir)) {
            foreach (['fresh_proof.php', 'claude_panel.php'] as $file) {
                $path = $this->stubDir . '/admin/' . $file;
                if (is_file($path)) {
                    unlink($path);
                }
            }
            @rmdir($this->stubDir . '/admin');
            @rmdir($this->stubDir);
        }
    }

    private function fakeApp(string $lang = 'en'): App
    {
        $request = new Request([], [], ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php']);
        $view = new View([$this->stubDir, TALEA_SYSTEM . '/views']);
        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => ['prefix' => 'tl_']]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('view')->setValue($app, $view);
        $ref->getProperty('settings')->setValue($app, FakeSettings::site(['site_url' => 'https://example.test', 'site_language' => $lang]));

        return $app;
    }

    public function testSettingsAiAvoidsDuplicateLabelAndInternalsInAllAdminLanguages(): void
    {
        $locales = [
            'en' => [
                'lang' => 'en', 'register' => '',
                'heading' => 'Instructions for the AI',
                'label' => 'Tone and house rules',
                'help' => 'Applies to all texts the AI writes for this website.',
                'off' => 'Writes and rewrites texts with your key from Anthropic, OpenAI, Google or Mistral. Currently off.',
                'offLink' => 'Turn on in Features',
                'connectionsLink' => 'AI connections',
                'dataNotice' => 'the text is sent to the chosen provider',
            ],
            'de-formal' => [
                'lang' => 'de', 'register' => 'formal',
                'heading' => 'Anweisungen für die AI',
                'label' => 'Ton und Hausregeln',
                'help' => 'Gilt für alle Texte, die die AI für diese Website schreibt.',
                'off' => 'Schreibt und überarbeitet Texte mit Ihrem Schlüssel von Anthropic, OpenAI, Google oder Mistral. Derzeit aus.',
                'offLink' => 'Unter Funktionen einschalten',
                'connectionsLink' => 'AI-Verbindungen',
                'dataNotice' => 'wird der Text an den gewählten Anbieter gesendet',
            ],
            'de-informal' => [
                'lang' => 'de', 'register' => 'informal',
                'heading' => 'Anweisungen für die AI',
                'label' => 'Ton und Hausregeln',
                'help' => 'Gilt für alle Texte, die die AI für diese Website schreibt.',
                'off' => 'Schreibt und überarbeitet Texte mit deinem Schlüssel von Anthropic, OpenAI, Google oder Mistral. Derzeit aus.',
                'offLink' => 'Unter Funktionen einschalten',
                'connectionsLink' => 'AI-Verbindungen',
                'dataNotice' => 'wird der Text an den gewählten Anbieter gesendet',
            ],
        ];

        $module = new class {
            public function url(string $action = '', array $params = []): string
            {
                return '/admin.php?module=settings' . ($action !== '' ? '&action=' . $action : '');
            }
        };
        $values = [
            'ai_provider' => 'anthropic',
            'ai_key' => '',
            'ai_model' => '',
            'claude_instructions' => '',
            'claude_change_limit' => '0',
            'claude_destructive' => '1',
            'claude_protected_pages' => '',
        ];

        foreach ($locales as $name => $l) {
            $app = $this->fakeApp($l['lang']);
            $offHtml = Language::runWith($l['lang'], fn (): string => $app->view->render('admin/settings/ai', [
                'app' => $app,
                'module' => $module,
                'values' => $values,
                'instructionsChange' => null,
                'assistant' => false,
                'models' => [],
                'modelsTime' => 0,
                'modelsError' => '',
            ]), 'admin-', $l['register']);

            $this->assertStringContainsString('<h2>' . $l['heading'] . '</h2>', $offHtml, "{$name}: instructions heading");
            $this->assertStringContainsString('<label for="claude_instructions">' . $l['label'] . '</label>', $offHtml, "{$name}: distinct field label");
            $this->assertSame(1, substr_count($offHtml, $l['heading']), "{$name}: heading not duplicated as label");
            $this->assertStringContainsString($l['help'], $offHtml, "{$name}: concise instructions help");
            $this->assertStringContainsString($l['off'], $offHtml, "{$name}: assistant-off text");
            $this->assertStringContainsString('>' . $l['offLink'] . '</a>', $offHtml, "{$name}: assistant-off link");
            $this->assertStringContainsString('>' . $l['connectionsLink'] . '</a>', $offHtml, "{$name}: tool-neutral AI connections link");
            $this->assertStringNotContainsString('talea://instructions', $offHtml, "{$name}: no internal resource URI");
            $this->assertStringNotContainsString('Claude', $offHtml, "{$name}: tool-neutral Settings → AI");

            $onHtml = Language::runWith($l['lang'], fn (): string => $app->view->render('admin/settings/ai', [
                'app' => $app,
                'module' => $module,
                'values' => $values,
                'instructionsChange' => null,
                'assistant' => true,
                'models' => [],
                'modelsTime' => 0,
                'modelsError' => '',
            ]), 'admin-', $l['register']);
            $this->assertStringContainsString($l['dataNotice'], $onHtml, "{$name}: provider data transfer notice kept");
        }
    }

    public function testAiConnectionsListAndEditViewsAcrossLocales(): void
    {
        $this->assertSame('AI connections', Claude::NAME);

        $module = new class {
            public function url(string $action = '', array $params = []): string
            {
                return '/admin.php?module=claude' . ($action !== '' ? '&action=' . $action : '') . ($params !== [] ? '&' . http_build_query($params) : '');
            }
        };

        $locales = [
            'en' => [
                'lang' => 'en', 'register' => '',
                'empty' => 'No AI connected yet.',
                'edit' => 'Edit',
                'revoke' => 'Revoke',
                'confirm' => 'Own Token loses access immediately. Revoke?',
                'otherTools' => 'Other AI tools',
            ],
            'de-formal' => [
                'lang' => 'de', 'register' => 'formal',
                'empty' => 'Noch keine AI verbunden.',
                'edit' => 'Bearbeiten',
                'revoke' => 'Widerrufen',
                'confirm' => 'Own Token verliert sofort den Zugriff. Widerrufen?',
                'otherTools' => 'Andere AI-Tools',
            ],
            'de-informal' => [
                'lang' => 'de', 'register' => 'informal',
                'empty' => 'Noch keine AI verbunden.',
                'edit' => 'Bearbeiten',
                'revoke' => 'Widerrufen',
                'confirm' => 'Own Token verliert sofort den Zugriff. Widerrufen?',
                'otherTools' => 'Andere AI-Tools',
            ],
        ];

        $connections = [
            [
                'kind' => 'token',
                'id' => '11111111-1111-4111-8111-111111111111',
                'owner_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                'name' => 'Own Token',
                'username' => 'Admin',
                'access' => 'drafts',
                'tool_set' => 'essentials',
                'allowed_sites' => null,
                'created_at' => '2026-12-28 10:00:00',
                'used_at' => null,
                'expires_at' => null,
                'is_own' => true,
                'can_revoke' => true,
            ],
            [
                'kind' => 'app',
                'id' => str_repeat('b', 32),
                'owner_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
                'name' => 'Foreign App',
                'username' => 'Eva',
                'access' => 'full',
                'tool_set' => 'all',
                'allowed_sites' => null,
                'created_at' => '2026-12-28 10:00:00',
                'used_at' => null,
                'expires_at' => '2027-12-28 10:00:00',
                'is_own' => false,
                'can_revoke' => true,
            ],
            [
                'kind' => 'app',
                'id' => '',
                'owner_id' => '',
                'name' => 'Out Of Scope App',
                'username' => 'Operator',
                'access' => 'full',
                'tool_set' => 'all',
                'allowed_sites' => null,
                'created_at' => '2026-12-28 10:00:00',
                'used_at' => null,
                'expires_at' => '2027-12-28 10:00:00',
                'is_own' => false,
                'can_revoke' => false,
            ],
        ];

        foreach ($locales as $name => $l) {
            $app = $this->fakeApp($l['lang']);

            // Empty state
            $emptyHtml = Language::runWith($l['lang'], fn (): string => $app->view->render('admin/claude/list', [
                'app' => $app,
                'module' => $module,
                'csrf' => '<input type="hidden" name="_csrf" value="tok">',
                'isAdmin' => true,
                'isOperator' => false,
                'connections' => [],
                'selectableSites' => [],
            ]), 'admin-', $l['register']);
            $this->assertStringContainsString($l['empty'], $emptyHtml, "{$name}: empty state");
            $this->assertStringContainsString('<details class="advanced claude-guide">', $emptyHtml, "{$name}: guide is collapsible");
            $this->assertLessThan(strpos($emptyHtml, '<details class="advanced claude-guide">'), strpos($emptyHtml, $l['empty']), "{$name}: list/empty state sits above collapsible guide");
            $this->assertStringContainsString($l['otherTools'], $emptyHtml, "{$name}: guide includes short path for other tools");

            // Populated list: own row gets Edit & Revoke; revocable foreign row gets Revoke ONLY (no Edit); out-of-scope row gets neither
            $listHtml = Language::runWith($l['lang'], fn (): string => $app->view->render('admin/claude/list', [
                'app' => $app,
                'module' => $module,
                'csrf' => '<input type="hidden" name="_csrf" value="tok">',
                'isAdmin' => true,
                'isOperator' => false,
                'connections' => $connections,
                'selectableSites' => [],
            ]), 'admin-', $l['register']);
            $this->assertLessThan(strpos($listHtml, '<details class="advanced claude-guide">'), strpos($listHtml, '<table'), "{$name}: table sits above collapsible guide");
            $this->assertSame(1, substr_count($listHtml, '>' . $l['edit'] . '</a>'), "{$name}: only own row gets Edit");
            $this->assertSame(2, substr_count($listHtml, '>' . $l['revoke'] . '</button>'), "{$name}: own row and in-scope foreign row get Revoke");
            $this->assertStringContainsString('data-confirm="' . $l['confirm'] . '"', $listHtml, "{$name}: own revoke confirmation text");
            $this->assertStringContainsString('Foreign App', $listHtml);
            $this->assertStringNotContainsString('action=edit&amp;kind=app&amp;id=' . str_repeat('b', 32), $listHtml, "{$name}: foreign connection has no Edit link");
            $this->assertStringNotContainsString('Out Of Scope App loses', $listHtml, "{$name}: out-of-scope row has no Revoke button");

            // Edit view renders access, tool_set, multisite sites, and reauth attributes in all locales
            $selectableSites = [
                ['site_id' => 1, 'public_id' => '11111111-1111-4111-8111-111111111111', 'name' => 'Studio', 'host' => 'studio.test', 'current' => true],
                ['site_id' => 2, 'public_id' => '22222222-2222-4222-8222-222222222222', 'name' => 'Shop', 'host' => 'shop.test', 'current' => false],
            ];
            $editHtml = Language::runWith($l['lang'], fn (): string => $app->view->render('admin/claude/edit', [
                'app' => $app,
                'module' => $module,
                'csrf' => '<input type="hidden" name="_csrf" value="tok">',
                'connection' => $connections[0],
                'role' => 'Administrator',
                'offered' => ['essentials', 'all'],
                'selectedAccess' => 'drafts',
                'selectedToolSet' => 'essentials',
                'selectableSites' => $selectableSites,
                'selectedSites' => ['11111111-1111-4111-8111-111111111111'],
                'commonAllowedPublicIds' => ['11111111-1111-4111-8111-111111111111'],
                'weakestAccessRank' => 1,
                'ownFresh' => 0,
                'reauthError' => null,
            ]), 'admin-', $l['register']);
            $this->assertStringContainsString('data-reauth-raises="access"', $editHtml, "{$name}: edit dialog watches access escalation");
            $this->assertStringContainsString('data-reauth-access-level="1"', $editHtml, "{$name}: edit dialog carries weakest rank");
            $this->assertStringContainsString('data-reauth-adds="sites[]"', $editHtml, "{$name}: edit dialog watches site expansion");
            $this->assertStringContainsString('data-reauth-allowed="11111111-1111-4111-8111-111111111111"', $editHtml, "{$name}: edit dialog carries allowed sites");
            $this->assertStringNotContainsString('Claude', $editHtml, "{$name}: edit view is tool-neutral");
        }
    }

    /** TALEA-227: OAuth consent, user reactivation, settings, health, audit, report, restore and guardrails use neutral/AI wording. */
    public function testOAuthConsentAndAdminTextsUseAiInsteadOfClaude(): void
    {
        foreach (['en' => ['en', ''], 'de-formal' => ['de', 'formal'], 'de-informal' => ['de', 'informal']] as $name => [$lang, $register]) {
            $app = $this->fakeApp($lang);
            $oauthHtml = Language::runWith($lang, fn (): string => $app->view->render('admin/oauth', [
                'app' => $app,
                'csrf' => '<input type="hidden" name="_csrf" value="tok">',
                'error' => null,
                'nonce' => 'n1',
                'pending' => ['name' => 'Example Client', 'redirect_uri' => 'https://client.example/cb'],
                'username' => ['username' => 'admin', 'admin' => 2],
                'url' => 'client.example',
                'connected' => false,
                'selectableSites' => [],
                'selectedSites' => [],
                'selectedAccess' => 'drafts',
                'selectedToolSet' => 'essentials',
            ]), 'admin-', $register);
            $this->assertStringNotContainsString('Claude', $oauthHtml, "{$name}: OAuth consent must be tool-neutral");

            $kept = Language::runWith($lang, static fn (): string => \Talea\Core\RestoreGuard::keptText(), 'admin-', $register);
            $this->assertStringNotContainsString('Claude', $kept, "{$name}: RestoreGuard::keptText() must say AI instead of Claude");
        }

        // Check updated source strings in users/form, Users, settings/general, Health, Audit, ReportPage, Guardrails
        foreach ([
            'system/views/admin/users/form.php' => 'keep its Claude connections',
            'system/src/Admin/Modules/Users.php' => 'Its Claude connections',
            'system/views/admin/settings/general.php' => 'revoke Claude connections',
            'system/src/Core/Health.php' => 'Unused Claude connections',
            'system/src/Core/Audit.php' => 'The Claude connection',
            'system/src/Core/ReportPage.php' => 'Unused Claude connections',
            'system/src/Core/Guardrails.php' => 'Your Claude connections reached',
        ] as $file => $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                (string) file_get_contents(TALEA_ROOT . '/' . $file),
                "$file must use neutral/AI wording instead of '$forbidden'"
            );
        }
    }
}
