<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Db;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Session;
use Talea\Core\View;
use Talea\Mcp\Prompts;
use Talea\Tests\Support\FakeSettings;

/**
 * Unit tests for primary-host reauth, confirmation dialog, CSS scoping, and MCP prompt/wording fixes
 * (TALEA-228, TALEA-229, TALEA-230, TALEA-231).
 */
final class PrimaryHostReauthFollowupTest extends TestCase
{
    private string $stubDir = '';

    protected function setUp(): void
    {
        $this->stubDir = sys_get_temp_dir() . '/talea-address-hosts-view-' . bin2hex(random_bytes(4));
        mkdir($this->stubDir . '/admin', 0o777, true);
        file_put_contents($this->stubDir . '/admin/fresh_proof.php', '<div class="row"><label>proof</label><div><input class="textfield" type="password" name="current_password" data-reauth-input></div></div>');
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

    /**
     * @param array<string, mixed> $addressOverrides
     * @param array<string, string> $values
     * @param list<string> $invalidFields
     * @param list<string> $proofFields
     */
    private function renderSingleSiteAddressHosts(
        array $addressOverrides = [],
        array $values = [],
        array $invalidFields = [],
        array $proofFields = [],
    ): string {
        $request = new Request([], [], ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php']);
        $view = new View([$this->stubDir, TALEA_SYSTEM . '/views']);
        $db = new Db('sqlite::memory:', '', '', 'tl_');
        $db->pdo()->exec('CREATE TABLE tl_user_passkeys (passkey_id INTEGER PRIMARY KEY, user_id INTEGER, rp_id TEXT)');

        $_SESSION = [];
        $session = new Session(false);
        (new \ReflectionProperty(Session::class, 'started'))->setValue($session, true);
        $authRef = new \ReflectionClass(Auth::class);
        $auth = $authRef->newInstanceWithoutConstructor();
        $authRef->getProperty('session')->setValue($auth, $session);
        $authRef->getProperty('db')->setValue($auth, $db);

        $ref = new \ReflectionClass(App::class);
        $app = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('config')->setValue($app, ['db' => ['prefix' => 'tl_']]);
        $ref->getProperty('request')->setValue($app, $request);
        $ref->getProperty('view')->setValue($app, $view);
        $ref->getProperty('db')->setValue($app, $db);
        $ref->getProperty('auth')->setValue($app, $auth);
        $ref->getProperty('settings')->setValue($app, FakeSettings::site(['site_url' => 'https://example.test']));

        $module = new class () {
            public function url(string $action): string
            {
                return '/admin.php?module=settings&action=' . $action;
            }
        };

        $address = array_merge([
            'multisite' => false,
            'site' => null,
            'host' => 'example.test',
            'dnsOnly' => false,
            'locked' => false,
            'siteUrl' => 'https://example.test',
            'primaryDomainHost' => 'example.test',
            'divergence' => null,
            'passkeyCount' => 1,
        ], $addressOverrides);

        return Language::runWith('en', fn (): string => $view->render('admin/settings/address_hosts', [
            'app' => $app,
            'module' => $module,
            'csrf' => '<input type="hidden" name="_csrf" value="tok">',
            'address' => $address,
            'values' => $values,
            'invalidFields' => $invalidFields,
            'proofFields' => $proofFields,
        ]), 'admin-');
    }

    /** TALEA-228: after passkey warning reload, reauth dialog still treats primary_host as unsaved and preserves checkbox state. */
    public function testSingleSitePasskeyConfirmKeepsReauthUnsavedAndCheckedState(): void
    {
        $html = $this->renderSingleSiteAddressHosts(
            values: ['primary_host' => 'new.test', 'primary_host_confirm' => '1'],
            invalidFields: ['primary_host', 'primary_host_confirm'],
            proofFields: [],
        );

        $this->assertStringContainsString('data-reauth-unsaved="primary_host"', $html, 'passkey confirmation retry must trigger reauth dialog');
        $this->assertStringContainsString('name="primary_host_confirm" value="1" checked', $html, 'ticked confirmation checkbox survives a reauth refusal');
        $this->assertMatchesRegularExpression('/data-reauth="[^"]*primary_host_confirm[^"]*"/', $html, 'reauth dialog watches primary_host_confirm as well');
    }

    /** TALEA-231(3): single-site divergent site_url marks primary_host unsaved so Save opens reauth without a failing round-trip. */
    public function testSingleSiteDivergenceMarksPrimaryHostUnsavedForReauth(): void
    {
        $html = $this->renderSingleSiteAddressHosts(
            addressOverrides: [
                'siteUrl' => 'https://old.test',
                'primaryDomainHost' => 'example.test',
                'divergence' => [
                    'site_url' => 'https://old.test',
                    'site_url_host' => 'old.test',
                    'primary_host' => 'example.test',
                    'primary_verified' => true,
                ],
                'passkeyCount' => 0,
            ],
        );

        $this->assertStringContainsString('data-reauth-unsaved="primary_host"', $html, 'divergent single-site primary host must open reauth dialog on first click');
    }

    /** TALEA-229: admin.js skips data-confirm when submitting from inside dialog.reauth so multisite actions are not confirmed twice. */
    public function testAdminJsSkipsDataConfirmForReauthDialogSubmission(): void
    {
        $js = (string) file_get_contents(TALEA_ROOT . '/image/admin.js');
        $this->assertStringContainsString("closest('dialog.reauth')", $js, 'data-confirm submit handler must not re-fire when submitting from dialog.reauth');
    }

    /** TALEA-230: dialog.reauth layout styles apply outside .form (e.g. form.inline in table cells) and dialogs reset nowrap/wrap buttons. */
    public function testReauthDialogCssWorksOutsideFormAndResetsTableCellWrapping(): void
    {
        $adminCss = (string) file_get_contents(TALEA_ROOT . '/image/admin.css');
        $editorCss = (string) file_get_contents(TALEA_ROOT . '/image/editor.css');

        $this->assertDoesNotMatchRegularExpression('/\.form\s+dialog\.reauth\b/', $adminCss, 'dialog.reauth rules must not require a .form ancestor');
        $this->assertStringContainsString('dialog.reauth .row {', $adminCss);
        $this->assertStringContainsString('dialog.reauth .row .textfield {', $adminCss);
        $this->assertStringContainsString('dialog.reauth .help', $adminCss);
        $this->assertStringContainsString('dialog.reauth .error-field', $adminCss);
        $this->assertStringContainsString('table.listing dialog.confirmation button.navigation', $adminCss, 'buttons inside dialogs within listings keep standard dialog button sizing');
        $this->assertMatchesRegularExpression('/\.confirmation\s*\{[^}]*white-space:\s*normal/', $editorCss, 'confirmation dialogs reset white-space inherited from table action cells');
        $this->assertMatchesRegularExpression('/\.confirmation\s+div\s*\{[^}]*flex-wrap:\s*wrap/', $editorCss, 'confirmation dialog button row wraps cleanly on narrow screens');
    }

    /** TALEA-231(1): MCP launch_site and migrate_site prompts do not recommend update_settings for read-only site_url. */
    public function testMcpPromptsDoNotRecommendUpdateSettingsForSiteUrl(): void
    {
        $launch = Prompts::get('launch_site', [])['messages'][0]['content']['text'];
        $migrate = Prompts::get('migrate_site', ['old_url' => 'https://old.example'])['messages'][0]['content']['text'];

        $this->assertStringNotContainsString('update_settings` (`site_url`', $launch, 'launch_site must not recommend update_settings for site_url');
        $this->assertStringContainsString('Address and visibility', $launch);
        $this->assertStringContainsString('update_site_domain', $launch);

        $this->assertStringNotContainsString('(`site_url`) follows with `update_settings`', $migrate, 'migrate_site must not recommend update_settings for site_url');
        $this->assertStringContainsString('Address and visibility', $migrate);
        $this->assertStringContainsString('update_site_domain', $migrate);
    }

    /** TALEA-231(2): German error message uses consistent "Haupt-Hostname" wording. */
    public function testGermanPrimaryHostNotChangedUsesHauptHostname(): void
    {
        /** @var array<string, string> $de */
        $de = require TALEA_SYSTEM . '/languages/admin-de.php';
        $this->assertSame(
            'Der Haupt-Hostname wurde nicht geändert: %s',
            $de['The primary host name was not changed: %s'] ?? null,
        );
    }

    /**
     * Multisite Address and visibility renders reauth dialogs when adding the first immediately verified primary host
     * (including when only a preview subdomain exists), retains a refused host input, omits the dialog once a domain
     * host exists, and renders a reauth dialog on Check now when verifying an unverified primary host.
     */
    public function testMultisiteFirstDomainAddAndUnverifiedPrimaryCheckRenderReauthDialog(): void
    {
        // 1. Site has only a preview row (0 kind=domain rows): domain_add renders add-primary-host-dialog and retains refused host
        $previewOnlySite = [
            'site_id' => 2,
            'public_id' => '22222222-2222-4222-8222-222222222222',
            'domains' => [
                ['domain_id' => 10, 'host' => 'shop.preview.test', 'is_primary' => false, 'redirect_to_primary' => false, 'kind' => 'preview', 'verified_at' => '2026-12-30 00:00:00', 'token' => null],
            ],
        ];
        $htmlFirst = $this->renderSingleSiteAddressHosts(
            addressOverrides: [
                'multisite' => true,
                'site' => $previewOnlySite,
                'siteUrl' => '',
                'primaryDomainHost' => null,
                'passkeyCount' => 0,
            ],
            values: ['host' => 'www.shop.test'],
            invalidFields: ['host'],
            proofFields: ['host'],
        );

        $this->assertStringContainsString('id="add-primary-host-dialog"', $htmlFirst, 'first verified domain add must render reauth dialog');
        $this->assertStringContainsString('data-reauth="host"', $htmlFirst);
        $this->assertStringContainsString('data-reauth-unsaved="host"', $htmlFirst, 'refused host input must stay marked unsaved for reauth');
        $this->assertStringContainsString('name="host" value="www.shop.test"', $htmlFirst, 'typed host value must be retained on refusal');

        // 2. Site already has a verified primary domain: adding a secondary alias does not render add-primary-host-dialog
        $hasPrimarySite = [
            'site_id' => 2,
            'public_id' => '22222222-2222-4222-8222-222222222222',
            'domains' => [
                ['domain_id' => 11, 'host' => 'www.shop.test', 'is_primary' => true, 'redirect_to_primary' => false, 'kind' => 'domain', 'verified_at' => '2026-12-30 00:00:00', 'token' => null],
            ],
        ];
        $htmlAlias = $this->renderSingleSiteAddressHosts(
            addressOverrides: [
                'multisite' => true,
                'site' => $hasPrimarySite,
                'siteUrl' => 'https://www.shop.test',
                'primaryDomainHost' => 'www.shop.test',
                'passkeyCount' => 0,
            ],
        );
        $this->assertStringNotContainsString('id="add-primary-host-dialog"', $htmlAlias, 'adding a secondary alias must not ask for fresh proof');

        // 3. Site has an unverified primary domain: Check now renders check-primary reauth dialog
        $unverifiedPrimarySite = [
            'site_id' => 2,
            'public_id' => '22222222-2222-4222-8222-222222222222',
            'domains' => [
                ['domain_id' => 12, 'host' => 'pending-shop.test', 'is_primary' => true, 'redirect_to_primary' => false, 'kind' => 'domain', 'verified_at' => null, 'token' => str_repeat('a', 32)],
            ],
        ];
        $htmlUnv = $this->renderSingleSiteAddressHosts(
            addressOverrides: [
                'multisite' => true,
                'site' => $unverifiedPrimarySite,
                'siteUrl' => '',
                'primaryDomainHost' => 'pending-shop.test',
                'passkeyCount' => 0,
            ],
        );
        $this->assertStringContainsString('id="check-primary-12-dialog"', $htmlUnv, 'verifying an unverified primary domain must render reauth dialog');
    }
}
