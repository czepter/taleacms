<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\Modules\Settings as SettingsModule;
use Talea\Admin\Modules\Sites as SitesModule;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Mail;
use Talea\Core\Migrator;
use Talea\Core\Request;
use Talea\Core\Session;
use Talea\Core\Settings;
use Talea\Core\Sites;
use Talea\Mcp\Tools;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * TALEA-211: A newly created site must not copy SMTP credentials, sender identity or other mail secrets from the
 * template/source site unless explicitly chosen; even when mail transport is adopted, sender address and name stay empty,
 * only administrators who may manage the source site's credentials may adopt them, and a site without its own mail
 * settings never silently falls back to another site's settings.
 */
#[CoversClass(Sites::class)]
#[CoversClass(Settings::class)]
final class SiteMailIsolationTest extends DatabaseTestCase
{
    private const array ALL_MAIL_KEYS = [
        'mail_mode', 'mail_from', 'mail_from_name', 'mail_reply_to', 'mail_reply_to_name',
        'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_user', 'smtp_password', 'smtp_provider',
        'site_email', 'newsletter_service', 'newsletter_key', 'newsletter_list', 'newsletter_webhook', 'newsletter_previous',
    ];

    private const array NEVER_COPIED_EVEN_ON_ADOPTION = [
        'mail_from', 'mail_from_name', 'mail_reply_to', 'mail_reply_to_name',
        'site_email', 'newsletter_service', 'newsletter_key', 'newsletter_list', 'newsletter_webhook', 'newsletter_previous',
    ];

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
                Sites::add($this->db(), 'Empty default', 'empty-default');                  // tl2_
                Sites::add($this->db(), 'Copy default', 'copy-default', 1, true);           // tl3_
                Sites::add($this->db(), 'Empty adopt', 'empty-adopt', 1, false, '', 0, 1);  // tl4_
                Sites::add($this->db(), 'Copy adopt', 'copy-adopt', 1, true, '', 0, 1);     // tl5_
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

    /** @return array<string, mixed> */
    private function row(string $prefix): array
    {
        return (array) $this->db()->one('SELECT * FROM {sites} WHERE prefix = ?', [$prefix]);
    }

    private function seedSourceMailAndAccountSettings(): void
    {
        $this->db()->update('sites', ['name' => 'Main Studio'], ['site_id' => 1]);
        $values = [
            'mail_mode' => 'smtp',
            'smtp_host' => 'smtp-relay.brevo.com',
            'smtp_port' => '587',
            'smtp_encryption' => 'tls',
            'smtp_user' => 'relay-user@smtp-brevo.com',
            'smtp_password' => 'super-secret-smtp-key',
            'smtp_provider' => 'brevo',
            'mail_from' => 'sender@template.example',
            'mail_from_name' => 'Template Site',
            'mail_reply_to' => 'reply@template.example',
            'mail_reply_to_name' => 'Template Reply',
            'site_email' => 'owner@template.example',
            'newsletter_service' => 'brevo',
            'newsletter_key' => 'xkeysib-secret-newsletter-api-key',
            'newsletter_list' => '42',
            'newsletter_webhook' => 'https://hooks.template.example/sub',
            'newsletter_previous' => '{"1":{"service":"brevo","key":"old-key","list":"41","webhook":""}}',
            'time_zone' => 'Europe/Berlin',
            'site_language' => 'de',
            'ai_key' => 'sk-ant-test-key',
        ];
        foreach ($values as $name => $value) {
            $this->db()->upsert('settings', ['name' => $name, 'value' => $value], ['name']);
        }
    }

    public function testAccountAndMailTransportConstantsAreCleanlySeparated(): void
    {
        foreach (self::ALL_MAIL_KEYS as $key) {
            $this->assertNotContains($key, Settings::ACCOUNT, $key . ' must not be in Settings::ACCOUNT');
        }
        foreach (self::NEVER_COPIED_EVEN_ON_ADOPTION as $key) {
            $this->assertNotContains($key, Settings::MAIL_TRANSPORT, $key . ' must not be in Settings::MAIL_TRANSPORT');
        }
    }

    public function testEmptySiteCopiesNoMailCredentialsSenderOrMailSecretsByDefault(): void
    {
        $this->seedSourceMailAndAccountSettings();

        Sites::provision($this->db(), $this->row('tl2_'));

        $new = $this->db()->forSite('tl2_');
        foreach (self::ALL_MAIL_KEYS as $key) {
            $this->assertNull($new->value('SELECT value FROM {settings} WHERE name = ?', [$key]), $key . ' must not be copied to an empty site by default');
        }
        $this->assertSame('Europe/Berlin', $new->value("SELECT value FROM {settings} WHERE name = 'time_zone'"));
        $this->assertSame('de', $new->value("SELECT value FROM {settings} WHERE name = 'site_language'"));
        $this->assertNull($this->row('tl2_')['mail_source_site_id']);

        // Sending mail on the new site without own settings must not silently fall back to site 1's settings
        $newSettings = new Settings($new);
        $this->assertSame('mail', $newSettings->get('mail_mode'));
        $this->assertSame('', $newSettings->get('smtp_host'));
        $this->assertSame('', $newSettings->get('mail_from'));
        $this->assertFalse(Mail::send($newSettings, 'visitor@example.test', 'Hello', 'Body', queueOnFailure: false));
        $this->assertStringContainsString('both empty', Mail::$error);
    }

    public function testClonedSiteCopiesNoMailCredentialsSenderOrMailSecretsByDefault(): void
    {
        $this->seedSourceMailAndAccountSettings();
        $this->db()->insert('pages', ['slug' => 'home', 'title' => 'Home', 'text' => 'Welcome']);

        Sites::provision($this->db(), $this->row('tl3_'));

        $copy = $this->db()->forSite('tl3_');
        $this->assertSame('Welcome', $copy->value('SELECT text FROM {pages} WHERE slug = ?', ['home']));
        foreach (self::ALL_MAIL_KEYS as $key) {
            $this->assertNull($copy->value('SELECT value FROM {settings} WHERE name = ?', [$key]), $key . ' must not be copied to a cloned site by default');
        }
        $this->assertNull($this->row('tl3_')['mail_source_site_id']);
    }

    public function testExplicitMailAdoptionCopiesOnlySmtpTransportAndLeavesSenderEmpty(): void
    {
        $this->seedSourceMailAndAccountSettings();

        foreach (['tl4_', 'tl5_'] as $prefix) {
            Sites::provision($this->db(), $this->row($prefix));
            $site = $this->db()->forSite($prefix);

            $this->assertSame('smtp', $site->value("SELECT value FROM {settings} WHERE name = 'mail_mode'"), $prefix);
            $this->assertSame('smtp-relay.brevo.com', $site->value("SELECT value FROM {settings} WHERE name = 'smtp_host'"), $prefix);
            $this->assertSame('587', $site->value("SELECT value FROM {settings} WHERE name = 'smtp_port'"), $prefix);
            $this->assertSame('tls', $site->value("SELECT value FROM {settings} WHERE name = 'smtp_encryption'"), $prefix);
            $this->assertSame('relay-user@smtp-brevo.com', $site->value("SELECT value FROM {settings} WHERE name = 'smtp_user'"), $prefix);
            $this->assertSame('super-secret-smtp-key', $site->value("SELECT value FROM {settings} WHERE name = 'smtp_password'"), $prefix);
            $this->assertSame('brevo', $site->value("SELECT value FROM {settings} WHERE name = 'smtp_provider'"), $prefix);

            foreach (self::NEVER_COPIED_EVEN_ON_ADOPTION as $key) {
                $this->assertNull($site->value('SELECT value FROM {settings} WHERE name = ?', [$key]), $prefix . ' must leave ' . $key . ' empty');
            }
            $this->assertSame(1, (int) $this->row($prefix)['mail_source_site_id'], $prefix . ' keeps source site reference');
        }

        // Source site remains untouched
        $this->assertSame('sender@template.example', $this->db()->value("SELECT value FROM {settings} WHERE name = 'mail_from'"));
        $this->assertSame('Template Site', $this->db()->value("SELECT value FROM {settings} WHERE name = 'mail_from_name'"));
    }

    public function testAdoptionRequiresAdminPermissionOnAnEligibleSmtpConfiguredSourceSite(): void
    {
        $this->seedSourceMailAndAccountSettings();
        Sites::provision($this->db(), $this->row('tl2_')); // ready, but no SMTP configured

        $admin = ['user_id' => 1, 'admin' => Auth::ADMIN, 'sites_limited' => 0];
        $editor = ['user_id' => 2, 'admin' => Auth::EDITOR, 'sites_limited' => 0];
        $author = ['user_id' => 3, 'admin' => Auth::AUTHOR, 'sites_limited' => 0];
        $site1Id = (string) $this->row('tl_')['public_id'];
        $site2Id = (string) $this->row('tl2_')['public_id'];
        $pendingId = (string) $this->row('tl3_')['public_id'];

        $this->assertTrue(Sites::canManageMail($this->db(), $admin, 1));
        $this->assertFalse(Sites::canManageMail($this->db(), $editor, 1), 'editor cannot manage mail credentials');
        $this->assertFalse(Sites::canManageMail($this->db(), $author, 1), 'author cannot manage mail credentials');
        $this->assertFalse(Sites::canManageMail($this->db(), null, 1), 'anonymous cannot manage mail credentials');

        $this->assertSame([], Sites::mailSources($this->db(), $editor));
        $sources = Sites::mailSources($this->db(), $admin);
        $this->assertSame([$site1Id], array_column($sources, 'public_id'), 'only SMTP-configured ready sites are offered');
        $this->assertSame('Main Studio', $sources[0]['name']);

        [$row, $err] = Sites::checkMailSource($this->db(), $admin, $site1Id);
        $this->assertNotNull($row);
        $this->assertNull($err);

        [$row, $err] = Sites::checkMailSource($this->db(), $editor, $site1Id);
        $this->assertNull($row);
        $this->assertNotNull($err);

        [$row, $err] = Sites::checkMailSource($this->db(), $admin, $site2Id);
        $this->assertNull($row);
        $this->assertSame('The chosen site has no SMTP settings to copy.', $err);

        [$row, $err] = Sites::checkMailSource($this->db(), $admin, $pendingId);
        $this->assertNull($row);
        $this->assertNotNull($err);

        [$row, $err] = Sites::checkMailSource($this->db(), $admin, '3f9c1b6e-5d2a-4c1b-9a7e-0b1c2d3e4f5a');
        $this->assertNull($row);
        $this->assertNotNull($err);
    }

    public function testMailSourceNameAndClearWorkWhenMultisiteIsEnabled(): void
    {
        $this->seedSourceMailAndAccountSettings();
        Sites::provision($this->db(), $this->row('tl4_'));
        $site = $this->db()->forSite('tl4_');

        $previous = getenv('TALEA_MULTISITE');
        putenv('TALEA_MULTISITE=1');
        try {
            $this->assertSame('Main Studio', Sites::mailSourceName($site));
            Sites::clearMailSource($site);
            $this->assertNull(Sites::mailSourceName($site));
        } finally {
            putenv($previous === false ? 'TALEA_MULTISITE' : 'TALEA_MULTISITE=' . $previous);
        }
    }

    public function testAdminFormAndSettingsMailFlowWithFreshProofAndMcpCreateSite(): void
    {
        $this->seedSourceMailAndAccountSettings();
        Sites::provision($this->db(), $this->row('tl4_'));
        $db = $this->db();
        $site1PublicId = (string) $this->row('tl_')['public_id'];
        $adminId = $db->insert('users', [
            'username' => 'mail_admin',
            'password' => password_hash('ValidPass123!', PASSWORD_BCRYPT),
            'email' => 'mail_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);
        $adminRow = $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]);

        $prevMulti = getenv('TALEA_MULTISITE');
        $prevBg = getenv('TALEA_BACKGROUND');
        putenv('TALEA_MULTISITE=1');
        putenv('TALEA_BACKGROUND=0');
        $oldSession = $_SESSION ?? null;
        $oldPost = $_POST;
        try {
            $makeApp = function (\Talea\Core\Db $siteDb, array $siteMeta, string $method, array $get = [], array $post = [], array $sessionData = []) use ($adminRow): App {
                $_SESSION = $sessionData;
                $_POST = $post;
                $app = new App(
                    ['db' => $this->dbConfig() + ['site_prefix' => $siteDb->prefix]],
                    new Request($get, $post, ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'main.example', 'SCRIPT_NAME' => '/admin.php']),
                    $siteMeta,
                    $siteDb,
                );
                (new ReflectionProperty(Session::class, 'started'))->setValue($app->session, true);
                (new ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $adminRow);

                return $app;
            };
            $site1Meta = ['site_id' => 1, 'public_id' => $site1PublicId, 'prefix' => 'tl_', 'owner_prefix' => 'tl_', 'status' => 'live', 'ready' => true, 'host' => 'main.example'];
            $site4Row = $this->row('tl4_');
            $site4Meta = ['site_id' => (int) $site4Row['site_id'], 'public_id' => (string) $site4Row['public_id'], 'prefix' => 'tl4_', 'owner_prefix' => 'tl_', 'status' => 'paused', 'ready' => true, 'host' => 'adopted.example'];
            $freshSession = ['user_id' => $adminId, 'csrf' => 'tok', 'proof' => ['at' => time(), 'kind' => 'password', 'user' => $adminId]];
            $staleSession = ['user_id' => $adminId, 'csrf' => 'tok'];

            // 1. New site form shows default "Set up later" and "Copy from Main Studio"
            $formResp = (new SitesModule(new AdminKernel($makeApp($db, $site1Meta, 'GET', ['module' => 'sites', 'action' => 'new'], [], $freshSession))))->handle('new');
            $this->assertStringContainsString('name="mail_source"', $formResp->body);
            $this->assertStringContainsString('Set up later', $formResp->body);
            $this->assertStringContainsString('Copy from Main Studio', $formResp->body);

            // 2. Adopting mail without fresh proof is refused and creates no site
            $refusedResp = (new SitesModule(new AdminKernel($makeApp($db, $site1Meta, 'POST', ['module' => 'sites', 'action' => 'create'], [
                '_csrf' => 'tok', 'from' => '', 'name' => 'No Proof Site', 'mail_source' => $site1PublicId, 'reauth_dialog' => 'import-proof',
            ], $staleSession))))->handle('create');
            $this->assertSame(200, $refusedResp->status);
            $this->assertStringContainsString('Nothing was created:', $refusedResp->body);
            $this->assertNull($db->one("SELECT * FROM {sites} WHERE name = 'No Proof Site'"));

            // 3. Creating without mail_source needs no fresh proof and records mail_source_site_id = NULL
            $defaultResp = (new SitesModule(new AdminKernel($makeApp($db, $site1Meta, 'POST', ['module' => 'sites', 'action' => 'create'], [
                '_csrf' => 'tok', 'from' => '', 'name' => 'Form Default Site', 'mail_source' => '',
            ], $staleSession))))->handle('create');
            $this->assertSame(302, $defaultResp->status);
            $this->assertNull($db->value("SELECT mail_source_site_id FROM {sites} WHERE name = 'Form Default Site'"));

            // 4. Adopting mail WITH fresh proof records mail_source_site_id = 1
            $adoptResp = (new SitesModule(new AdminKernel($makeApp($db, $site1Meta, 'POST', ['module' => 'sites', 'action' => 'create'], [
                '_csrf' => 'tok', 'from' => '', 'name' => 'Form Adopt Site', 'mail_source' => $site1PublicId,
            ], $freshSession))))->handle('create');
            $this->assertSame(302, $adoptResp->status);
            $this->assertSame(1, (int) $db->value("SELECT mail_source_site_id FROM {sites} WHERE name = 'Form Adopt Site'"));

            // 5. Sites → Edit on an adopted site names the source website
            $editResp = (new SitesModule(new AdminKernel($makeApp($db, $site1Meta, 'GET', ['module' => 'sites', 'action' => 'edit', 'id' => (string) $site4Row['public_id']], [], $freshSession))))->handle('edit');
            $this->assertStringContainsString('E-mail sending: SMTP settings copied from Main Studio.', $editResp->body);

            // 6. Settings → Mail on the adopted site names the source website and notes empty sender
            $site4Db = $db->forSite('tl4_');
            $mailTabResp = (new SettingsModule(new AdminKernel($makeApp($site4Db, $site4Meta, 'GET', ['module' => 'settings', 'tab' => 'mail'], [], $freshSession))))->handle('list');
            $this->assertStringContainsString('The SMTP settings were copied from Main Studio. Sender address and sender name are empty', $mailTabResp->body);

            // 7. Saving only sender address/name keeps the adopted-from notice; changing SMTP host clears it
            $saveSender = (new SettingsModule(new AdminKernel($makeApp($site4Db, $site4Meta, 'POST', ['module' => 'settings', 'action' => 'save'], [
                '_csrf' => 'tok', 'tab' => 'mail', 'mail_mode' => 'smtp', 'smtp_provider' => 'brevo', 'smtp_host' => 'smtp-relay.brevo.com',
                'smtp_port' => '587', 'smtp_encryption' => 'tls', 'smtp_user' => 'relay-user@smtp-brevo.com', 'smtp_password' => '',
                'mail_from' => 'hello@own-domain.example', 'mail_from_name' => 'Own Site', 'mail_reply_to' => '', 'mail_reply_to_name' => '',
                'newsletter_hourly_limit' => '300', 'newsletter_footer' => 'Footer',
            ], $freshSession))))->handle('save');
            $this->assertSame(302, $saveSender->status);
            $this->assertSame('Main Studio', Sites::mailSourceName($site4Db), 'setting only sender keeps adopted SMTP source notice');

            $saveResp = (new SettingsModule(new AdminKernel($makeApp($site4Db, $site4Meta, 'POST', ['module' => 'settings', 'action' => 'save'], [
                '_csrf' => 'tok', 'tab' => 'mail', 'mail_mode' => 'smtp', 'smtp_provider' => 'other', 'smtp_host' => 'smtp.own-domain.example',
                'smtp_port' => '587', 'smtp_encryption' => 'tls', 'smtp_user' => 'own@example.test', 'smtp_password' => '',
                'mail_from' => 'hello@own-domain.example', 'mail_from_name' => 'Own Site', 'mail_reply_to' => '', 'mail_reply_to_name' => '',
                'newsletter_hourly_limit' => '300', 'newsletter_footer' => 'Footer',
            ], $freshSession))))->handle('save');
            $this->assertSame(302, $saveResp->status);
            $this->assertNull(Sites::mailSourceName($site4Db));

            // 8. MCP create_site (empty and clone_of) never sets mail_source_site_id
            $mcpApp = $makeApp($db, $site1Meta, 'POST', [], [], $freshSession);
            $tools = new Tools($mcpApp);
            $tools->call('create_site', ['name' => 'Mcp Empty Site']);
            $tools->call('create_site', ['name' => 'Mcp Clone Site', 'clone_of' => $site1PublicId]);
            $this->assertNull($db->value("SELECT mail_source_site_id FROM {sites} WHERE name = 'Mcp Empty Site'"));
            $this->assertNull($db->value("SELECT mail_source_site_id FROM {sites} WHERE name = 'Mcp Clone Site'"));
        } finally {
            putenv($prevMulti === false ? 'TALEA_MULTISITE' : 'TALEA_MULTISITE=' . $prevMulti);
            putenv($prevBg === false ? 'TALEA_BACKGROUND' : 'TALEA_BACKGROUND=' . $prevBg);
            $_POST = $oldPost;
            if ($oldSession === null) {
                unset($_SESSION);
            } else {
                $_SESSION = $oldSession;
            }
        }
    }
}
