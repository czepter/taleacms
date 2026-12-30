<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\Passkey;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Site\Support\SoftwareAuthenticator;

/**
 * TALEA-210 multisite end-to-end tests:
 * - Making a host primary (or removing a primary host) derives and updates site_url on that site.
 * - Site address is read-only everywhere (Settings -> General and MCP update_settings).
 * - Passkey warning appears before changing primary host (for site 1 central passkeys AND site 2 local passkeys).
 * - Centralized login (password & passkey) works after changing site 2's primary host.
 * - Diverged site_url vs primary host on existing installations is never silently overwritten (migration, other saves, non-primary host actions).
 */
#[Group('site')]
final class SiteAddressMultisiteTest extends SiteTestCase
{
    use SoftwareAuthenticator;

    private const string SECOND = 'second.test';
    private const string SECOND_NEW = 'second-new.test';
    private static string $secondId = '';

    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0', 'TALEA_TRUSTED_PROXIES' => '127.0.0.1']];
    }

    /** @return list<string> */
    private function onHost(string $host): array
    {
        return ['Host: ' . $host . ':' . $this->site()->port];
    }

    private function pathOf(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);

        return $path . ($query !== '' ? '?' . $query : '');
    }

    private function extractHidden(string $html, string $name): string
    {
        return preg_match('/name="' . preg_quote($name, '/') . '"\s+value="([^"]*)"/', $html, $m) === 1
            ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : '';
    }

    public function testSetupMultisiteAndVerifyProvisionDerivesSiteUrl(): void
    {
        $site = $this->site();
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin());

        $csrf = $site->admin()->get('/admin.php?module=sites&action=new')->csrf();
        $site->admin()->post('/admin.php?module=sites&action=create', ['_csrf' => $csrf, 'name' => 'Second Site', 'from' => '']);
        self::$secondId = $site->publicId('sites', 2);
        $editCsrf = $site->admin()->get('/admin.php?module=sites&action=edit&id=' . self::$secondId)->csrf();
        $site->admin()->post('/admin.php?module=sites&action=domain_add', ['_csrf' => $editCsrf, 'id' => self::$secondId, 'host' => self::SECOND]);
        $this->assertStringContainsString('site tl2_: ready', $site->cli(['system/docker.php', 'cron'], ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0']));
        $site->admin()->post('/admin.php?module=sites&action=save', ['_csrf' => $editCsrf, 'id' => self::$secondId, 'name' => 'Second Site', 'status' => 'live', 'redirect_to' => '']);

        // Provisioning derived site 2's site_url automatically from its primary host name
        $this->assertSame('http://' . self::SECOND . ':' . $site->port, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"));
    }

    public function testMakingPrimaryUpdatesSiteUrlAndKeepsCentralPasskeyLoginWorking(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_user_passkeys');
        [$primaryKey, $primaryCred] = $this->registerKey('admin', '21011111-1111-4222-8333-444444444444', '127.0.0.1');
        // Also register a legacy local passkey on second.test to test site 2 passkey warning
        $this->registerKey('admin', '21022222-1111-4222-8333-444444444444', self::SECOND);

        // Add second-new.test to site 2 via MCP
        $site->mcpResult('add_site_domain', ['id' => self::$secondId, 'host' => self::SECOND_NEW]);
        $this->assertSame('http://' . self::SECOND . ':' . $site->port, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"), 'adding alias does not change site_url');

        // MCP refuses changing site 2 primary host while a legacy passkey depends on second.test
        $mcpRefused = $site->mcp('update_site_domain', ['id' => self::$secondId, 'host' => self::SECOND_NEW, 'primary' => true]);
        $this->assertTrue(($mcpRefused['result']['isError'] ?? false) === true, 'MCP refuses primary host change when passkeys depend on the current host');
        $this->assertStringContainsString('passkeys', strtolower((string) ($mcpRefused['result']['content'][0]['text'] ?? '')));

        // Sign in on site 2 (second.test) via central login with primary passkey
        $second = $site->client('ms-second');
        $primary = $site->client('ms-primary');
        $r1 = $second->get('/admin', $this->onHost(self::SECOND));
        $this->assertSame(303, $r1->status);
        $lp = $primary->get($this->pathOf($r1->headers['location']));
        $ctx = [
            '_csrf' => $lp->csrf(),
            'central_target' => $this->extractHidden($lp->body, 'central_target'),
            'central_host' => $this->extractHidden($lp->body, 'central_host'),
            'central_flow' => $this->extractHidden($lp->body, 'central_flow'),
        ];
        $opts = $primary->post('/admin.php', $ctx + ['step' => 'passkey_options'])->json();
        $verified = $primary->post('/admin.php', $ctx + ['step' => 'key', 'answer' => $this->keyAnswer($primaryKey, $primaryCred, (string) $opts['challenge'], 0x05)])->json();
        $this->assertTrue($verified['ok'] ?? false);
        $second->post('/admin/handoff', ['token' => (string) $verified['handoff_token']], $this->onHost(self::SECOND));
        $this->assertSame(303, $second->get('/admin/handoff', $this->onHost(self::SECOND))->status);

        // Site 2's Address and visibility shows derived site_url and warns about 1 account's passkey before switching to second-new.test
        $addr2 = $second->get('/admin.php?module=settings&tab=address', $this->onHost(self::SECOND));
        $this->assertSame(200, $addr2->status);
        $this->assertStringContainsString('http://' . self::SECOND . ':' . $site->port, $addr2->body);
        $this->assertStringContainsString('1 account(s)', $addr2->body, 'site 2 warns about passkey that would become invalid');
        $this->assertStringContainsString('data-confirm=', $addr2->body);

        // Site 2's General tab has no editable site_url input
        $gen2 = $second->get('/admin.php?module=settings&tab=general', $this->onHost(self::SECOND));
        $this->assertStringNotContainsString('name="site_url"', $gen2->body);

        // Make second-new.test primary (session has fresh passkey proof from central login!)
        $makePrimary = $second->post('/admin.php?module=sites&action=domain_primary', [
            '_csrf' => $addr2->csrf(),
            'id' => self::$secondId,
            'host' => self::SECOND_NEW,
            'return' => 'address',
        ], $this->onHost(self::SECOND));
        $this->assertSame(302, $makePrimary->status);
        $this->assertSame(self::SECOND_NEW, (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 2 AND is_primary = TRUE'));
        $this->assertSame('http://' . self::SECOND_NEW . ':' . $site->port, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"), 'Make primary updates site_url automatically');

        // Public canonical link on site 2 immediately follows the new primary host
        $pub = $site->client('visitor')->get('/', $this->onHost(self::SECOND_NEW));
        $this->assertSame(200, $pub->status);
        $this->assertStringContainsString('http://' . self::SECOND_NEW . ':' . $site->port, $pub->body);

        // Centralized passkey login works on the NEW primary host second-new.test!
        $secondNew = $site->client('ms-second-new');
        $primaryNew = $site->client('ms-primary-new');
        $n1 = $secondNew->get('/admin', $this->onHost(self::SECOND_NEW));
        $this->assertSame(303, $n1->status);
        $nlp = $primaryNew->get($this->pathOf($n1->headers['location']));
        $this->assertStringContainsString(self::SECOND_NEW, $nlp->body);
        $nctx = [
            '_csrf' => $nlp->csrf(),
            'central_target' => $this->extractHidden($nlp->body, 'central_target'),
            'central_host' => $this->extractHidden($nlp->body, 'central_host'),
            'central_flow' => $this->extractHidden($nlp->body, 'central_flow'),
        ];
        $nopts = $primaryNew->post('/admin.php', $nctx + ['step' => 'passkey_options'])->json();
        $nver = $primaryNew->post('/admin.php', $nctx + ['step' => 'key', 'answer' => $this->keyAnswer($primaryKey, $primaryCred, (string) $nopts['challenge'], 0x05)])->json();
        $this->assertTrue($nver['ok'] ?? false);
        $secondNew->post('/admin/handoff', ['token' => (string) $nver['handoff_token']], $this->onHost(self::SECOND_NEW));
        $this->assertSame(303, $secondNew->get('/admin/handoff', $this->onHost(self::SECOND_NEW))->status);
        $this->assertStringContainsString('"csrf"', $secondNew->get('/admin.php?action=token', $this->onHost(self::SECOND_NEW))->body);

        $site->exec('DELETE FROM tl_user_passkeys');
    }

    public function testDivergedMultisiteValuesSurviveSavesMigrationAndCanBeAlignedExplicitly(): void
    {
        $site = $this->site();
        $divergedUrl = 'http://legacy-diverged.test:' . $site->port;
        $site->exec("UPDATE tl2_settings SET value = ? WHERE name = 'site_url'", [$divergedUrl]);

        // Running bin/migrate leaves diverged values untouched
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"));
        $this->assertSame(self::SECOND_NEW, (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 2 AND is_primary = TRUE'));

        // MCP update_settings on site 2 (other setting) leaves diverged site_url untouched, and refuses direct site_url edits
        $mcp = $site->mcpResult('update_settings', ['site' => self::$secondId, 'settings' => ['site_name' => 'Diverged Second', 'site_url' => 'https://nope.example']]);
        $this->assertArrayHasKey('site_url', $mcp['errors'] ?? []);
        $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"));

        // Saving Sites -> Edit leaves diverged site_url untouched
        $editPage = $site->admin()->get('/admin.php?module=sites&action=edit&id=' . self::$secondId);
        $site->admin()->post('/admin.php?module=sites&action=save', [
            '_csrf' => $editPage->csrf(),
            'id' => self::$secondId,
            'name' => 'Diverged Second Renamed',
            'status' => 'live',
            'redirect_to' => '',
        ]);
        $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"));

        // Sign in on site 2 via central login (password)
        $second = $site->client('div-second');
        $primary = $site->client('div-primary');
        $r1 = $second->get('/admin', $this->onHost(self::SECOND_NEW));
        $lp = $primary->get($this->pathOf($r1->headers['location']));
        $post = $primary->post('/admin.php', [
            '_csrf' => $lp->csrf(),
            'username' => 'admin',
            'password' => $site->password,
            'central_target' => $this->extractHidden($lp->body, 'central_target'),
            'central_host' => $this->extractHidden($lp->body, 'central_host'),
            'central_flow' => $this->extractHidden($lp->body, 'central_flow'),
        ]);
        $second->post('/admin/handoff', ['token' => $this->extractHidden($post->body, 'token')], $this->onHost(self::SECOND_NEW));
        $second->get('/admin/handoff', $this->onHost(self::SECOND_NEW));

        // Saving Address settings (indexing) does NOT overwrite diverged site_url
        $addr = $second->get('/admin.php?module=settings&tab=address', $this->onHost(self::SECOND_NEW));
        $this->assertStringContainsString('does not match', $addr->body);
        $this->assertStringContainsString($divergedUrl, $addr->body);
        $second->post('/admin.php?module=settings&action=save', [
            '_csrf' => $addr->csrf(),
            'tab' => 'address',
            'maintenance' => '0',
            'maintenance_text' => 'Maintenance',
            'indexing' => '1',
            'redirect_to_site_url' => '0',
            'short_link_domain' => '',
        ], $this->onHost(self::SECOND_NEW));
        $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"));

        // Explicit alignment via domain_primary aligns site_url to the primary host name
        $second->post('/admin.php?module=sites&action=domain_primary', [
            '_csrf' => $addr->csrf(),
            'id' => self::$secondId,
            'host' => self::SECOND_NEW,
            'return' => 'address',
        ], $this->onHost(self::SECOND_NEW));
        $this->assertSame('http://' . self::SECOND_NEW . ':' . $site->port, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"));
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function mcpOnHost(string $host, string $tool, array $arguments = [], ?string $token = null): array
    {
        $site = $this->site();
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers = array_merge($this->onHost($host), ['X-Forwarded-Proto: https', 'Authorization: Bearer ' . ($token ?? $site->mcpToken), 'Content-Type: application/json']);
        $res = $site->client('mcp-host')->post('/mcp', $body, $headers);
        $this->assertSame(200, $res->status, 'MCP HTTP 200 on ' . $host . ': ' . $res->body);

        return (array) $res->json();
    }

    public function testAddingFirstHostToSiteOneWithDivergingSiteUrlNeverOverwritesViaAdminOrMcp(): void
    {
        $site = $this->site();
        $site1Id = $site->publicId('sites', 1);
        $divergedUrl = 'http://diverged-site1.test:' . $site->port;

        // Ensure we have a signed-in admin session on site 2 (second-new.test) BEFORE removing site 1's domain
        $second = $site->client('site1-div-second');
        $primary = $site->client('site1-div-primary');
        $r1 = $second->get('/admin', $this->onHost(self::SECOND_NEW));
        $lp = $primary->get($this->pathOf($r1->headers['location']));
        $post = $primary->post('/admin.php', [
            '_csrf' => $lp->csrf(),
            'username' => 'admin',
            'password' => $site->password,
            'central_target' => $this->extractHidden($lp->body, 'central_target'),
            'central_host' => $this->extractHidden($lp->body, 'central_host'),
            'central_flow' => $this->extractHidden($lp->body, 'central_flow'),
        ]);
        $second->post('/admin/handoff', ['token' => $this->extractHidden($post->body, 'token')], $this->onHost(self::SECOND_NEW));
        $second->get('/admin/handoff', $this->onHost(self::SECOND_NEW));

        // Put site 1 into the pre-existing state: non-empty site_url and 0 domain hosts
        $site->exec("DELETE FROM tl_site_domains WHERE site_id = 1 AND kind = 'domain'");
        $site->exec("UPDATE tl_settings SET value = ? WHERE name = 'site_url'", [$divergedUrl]);

        try {
            // 1. Admin actionDomainAdd on site 1 adds the host as primary, MUST NOT overwrite site_url
            $csrf2 = $second->get('/admin.php?module=sites&action=edit&id=' . $site1Id, $this->onHost(self::SECOND_NEW))->csrf();
            $addRes = $second->post('/admin.php?module=sites&action=domain_add', [
                '_csrf' => $csrf2,
                'id' => $site1Id,
                'host' => '127.0.0.1',
            ], $this->onHost(self::SECOND_NEW));
            $this->assertSame(302, $addRes->status);
            $this->assertSame('127.0.0.1', (string) $site->value("SELECT host FROM tl_site_domains WHERE site_id = 1 AND is_primary = TRUE AND kind = 'domain'"));
            $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl_settings WHERE name = 'site_url'"), 'Admin actionDomainAdd must never overwrite existing non-empty site_url');

            // 2. Site 1 Address tab shows the divergence notice and passkey warning, and aligning requires fresh proof
            // Remember-me sign-in followed by dropping the session cookie restores the session WITHOUT fresh proof
            $staleAdmin = $site->client('site1-stale');
            $loginPage = $staleAdmin->get('/admin.php');
            $loginRes = $staleAdmin->post('/admin.php', ['_csrf' => $loginPage->csrf(), 'username' => 'admin', 'password' => $site->password, 'remember' => '1']);
            $this->assertSame(302, $loginRes->status, 'remember-me sign-in succeeds');
            $staleAdmin->dropCookie('talea');
            $this->registerKey('admin', '21033333-1111-4222-8333-444444444444', 'diverged-site1.test');
            $addr1 = $staleAdmin->get('/admin.php?module=settings&tab=address');
            $this->assertSame(200, $addr1->status);
            $this->assertStringContainsString('does not match', $addr1->body);
            $this->assertStringContainsString($divergedUrl, $addr1->body);
            $this->assertStringContainsString('Use 127.0.0.1 as the site address', $addr1->body);
            $this->assertStringContainsString('1 account(s)', $addr1->body);

            // Stale session cannot align site_url via domain_primary
            $staleAdmin->post('/admin.php?module=sites&action=domain_primary', [
                '_csrf' => $addr1->csrf(),
                'id' => $site1Id,
                'host' => '127.0.0.1',
                'return' => 'address',
            ]);
            $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl_settings WHERE name = 'site_url'"), 'aligning site_url requires requireFresh');

            // MCP update_site_domain(primary: true) is refused while passkeys exist on diverged-site1.test
            $mcpAlignRefused = $this->mcpOnHost('127.0.0.1', 'update_site_domain', ['id' => $site1Id, 'host' => '127.0.0.1', 'primary' => true]);
            $this->assertTrue(($mcpAlignRefused['result']['isError'] ?? false) === true, 'MCP refuses aligning diverged site_url while passkeys depend on the stored site_url host');
            $this->assertStringContainsString('diverged-site1.test', (string) ($mcpAlignRefused['result']['content'][0]['text'] ?? ''));
            $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl_settings WHERE name = 'site_url'"));

            // 3. MCP add_site_domain WITHOUT primary on site 1 with 0 domains and diverging site_url MUST NOT overwrite site_url
            $site->exec("DELETE FROM tl_site_domains WHERE site_id = 1 AND kind = 'domain'");
            $mcpAddNoPrimary = $this->mcpOnHost(self::SECOND_NEW, 'add_site_domain', ['id' => $site1Id, 'host' => '127.0.0.1']);
            $this->assertFalse(($mcpAddNoPrimary['result']['isError'] ?? false) === true);
            $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl_settings WHERE name = 'site_url'"), 'MCP add_site_domain without primary must never overwrite existing non-empty site_url');

            // 4. MCP add_site_domain WITH primary: true while passkeys depend on diverged site_url MUST refuse BEFORE inserting
            $site->exec("DELETE FROM tl_site_domains WHERE site_id = 1 AND kind = 'domain'");
            $mcpAddPrimary = $this->mcpOnHost(self::SECOND_NEW, 'add_site_domain', ['id' => $site1Id, 'host' => '127.0.0.1', 'primary' => true]);
            $this->assertTrue(($mcpAddPrimary['result']['isError'] ?? false) === true, 'MCP add_site_domain with primary:true refuses when passkeys depend on diverged site_url');
            $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_site_domains WHERE site_id = 1 AND kind = 'domain'"), 'refused primary add must not leave host inserted');
            $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tl_settings WHERE name = 'site_url'"));

            // 5. Restore 127.0.0.1 without primary, then explicit fresh Admin confirmation aligns site_url
            $site->exec('DELETE FROM tl_user_passkeys');
            $this->mcpOnHost(self::SECOND_NEW, 'add_site_domain', ['id' => $site1Id, 'host' => '127.0.0.1']);
            $freshAdmin = $site->client('site1-fresh-align');
            $site->signIn($freshAdmin);
            $freshCsrf = $freshAdmin->get('/admin.php?module=settings&tab=address')->csrf();
            $freshAdmin->post('/admin.php?module=sites&action=domain_primary', [
                '_csrf' => $freshCsrf,
                'id' => $site1Id,
                'host' => '127.0.0.1',
                'return' => 'address',
            ]);
            $this->assertSame('http://127.0.0.1:' . $site->port, (string) $site->value("SELECT value FROM tl_settings WHERE name = 'site_url'"), 'explicit fresh confirmation aligns diverged site_url');
        } finally {
            $site->exec('DELETE FROM tl_user_passkeys');
            if ($site->value("SELECT 1 FROM tl_site_domains WHERE site_id = 1 AND host = '127.0.0.1'") === null) {
                $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, verified_at) VALUES (1, '127.0.0.1', TRUE, FALSE, CURRENT_TIMESTAMP)");
            }
            $site->exec("UPDATE tl_settings SET value = ? WHERE name = 'site_url'", ['http://127.0.0.1:' . $site->port]);
        }
    }

    public function testEmptySiteUrlNeverSavesPreviewHostAndDerivesFromVerifiedPrimary(): void
    {
        $site = $this->site();
        $previewHost = 'second.preview.test';

        // Put site 2 into the newly-created state: only a preview host, 0 kind='domain' rows, and empty site_url
        $site->exec("DELETE FROM tl_site_domains WHERE site_id = 2");
        $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, kind, verified_at, created_at) VALUES (2, ?, FALSE, FALSE, 'preview', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", [$previewHost]);
        $site->exec("UPDATE tl2_settings SET value = '' WHERE name = 'site_url'");

        try {
            // Opening admin on site 2 via its preview host while site_url is empty must NOT persist the preview host into site_url
            $previewAdmin = $site->client('f03-preview');
            $loginPage = $previewAdmin->get('/admin.php?local=1', $this->onHost($previewHost));
            $this->assertSame(200, $loginPage->status);
            $loginRes = $previewAdmin->post('/admin.php', [
                '_csrf' => $loginPage->csrf(),
                'username' => 'admin',
                'password' => $site->password,
                'local_login' => '1',
            ], $this->onHost($previewHost));
            $this->assertSame(302, $loginRes->status);

            $addrPreview = $previewAdmin->get('/admin.php?module=settings&tab=address', $this->onHost($previewHost));
            $this->assertSame(200, $addrPreview->status);
            $this->assertSame('', (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"), 'F-03: opening admin over preview host must never save preview host into empty site_url');

            // If site_url is empty while a verified primary kind='domain' DOES exist, opening admin on preview host derives site_url from that verified primary domain (never from preview host)
            $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, kind, verified_at, created_at) VALUES (2, ?, TRUE, FALSE, 'domain', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", [self::SECOND_NEW]);
            $previewAdmin->get('/admin.php?module=settings&tab=address', $this->onHost($previewHost));
            $this->assertSame('http://' . self::SECOND_NEW . ':' . $site->port, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"), 'F-03: empty site_url is derived from verified primary domain, never preview host');
        } finally {
            $site->exec('DELETE FROM tl_site_domains WHERE site_id = 2 AND host = ?', [$previewHost]);
            if ($site->value('SELECT 1 FROM tl_site_domains WHERE site_id = 2 AND host = ?', [self::SECOND_NEW]) === null) {
                $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, kind, verified_at, created_at) VALUES (2, ?, TRUE, FALSE, 'domain', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", [self::SECOND_NEW]);
            }
            $site->exec("UPDATE tl2_settings SET value = ? WHERE name = 'site_url'", ['http://' . self::SECOND_NEW . ':' . $site->port]);
        }
    }

    public function testFirstVerifiedDomainAddRequiresFreshProofAndRendersReauthDialog(): void
    {
        $site = $this->site();
        $site2Id = self::$secondId;
        $previewHost = 'second.preview.test';

        // Put site 2 into a 0-domain state (only preview host) with empty site_url
        $site->exec("DELETE FROM tl_site_domains WHERE site_id = 2");
        $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, kind, verified_at, created_at) VALUES (2, ?, FALSE, FALSE, 'preview', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", [$previewHost]);
        $site->exec("UPDATE tl2_settings SET value = '' WHERE name = 'site_url'");

        try {
            $admin = $site->client('f01-stale-domain-add');
            $loginPage = $admin->get('/admin.php?local=1', $this->onHost($previewHost));
            $this->assertSame(200, $loginPage->status);
            $loginRes = $admin->post('/admin.php', [
                '_csrf' => $loginPage->csrf(),
                'username' => 'admin',
                'password' => $site->password,
                'local_login' => '1',
                'remember' => '1',
            ], $this->onHost($previewHost));
            $this->assertSame(302, $loginRes->status);

            // Address form shows reauth_dialog (add-primary-host-dialog) when 0 kind='domain' rows exist
            $addrBefore = $admin->get('/admin.php?module=settings&tab=address', $this->onHost($previewHost));
            $this->assertSame(200, $addrBefore->status);
            $this->assertStringContainsString('id="add-primary-host-dialog"', $addrBefore->body, 'F-01: address_hosts.php renders reauth_dialog for the first verified host name');

            // Drop session cookie so remember-me restores a STALE session (freshSeconds === 0)
            $admin->dropCookie('talea');
            $addrStale = $admin->get('/admin.php?module=settings&tab=address', $this->onHost($previewHost));
            $this->assertSame(200, $addrStale->status);

            // Stale session POST to actionDomainAdd for the first verified domain MUST be refused
            $staleAdd = $admin->post('/admin.php?module=sites&action=domain_add', [
                '_csrf' => $addrStale->csrf(),
                'id' => $site2Id,
                'host' => self::SECOND_NEW,
                'return' => 'address',
                'reauth_dialog' => 'add-primary-host',
            ], $this->onHost($previewHost));
            $this->assertSame(302, $staleAdd->status);
            $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_site_domains WHERE site_id = 2 AND kind = 'domain'"), 'F-01: stale session must not add first verified primary host');

            // With fresh password proof, actionDomainAdd succeeds and derives site_url cleanly
            $addrRetry = $admin->get('/admin.php?module=settings&tab=address', $this->onHost($previewHost));
            $freshAdd = $admin->post('/admin.php?module=sites&action=domain_add', [
                '_csrf' => $addrRetry->csrf(),
                'id' => $site2Id,
                'host' => self::SECOND_NEW,
                'return' => 'address',
                'reauth_dialog' => 'add-primary-host',
                'current_password' => $site->password,
            ], $this->onHost($previewHost));
            $this->assertSame(302, $freshAdd->status);
            $this->assertSame(self::SECOND_NEW, (string) $site->value("SELECT host FROM tl_site_domains WHERE site_id = 2 AND kind = 'domain' AND is_primary = TRUE"));
            $this->assertSame('http://' . self::SECOND_NEW . ':' . $site->port, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"), 'F-01: adding first verified host with fresh proof derives site_url cleanly');

            // Once a kind='domain' exists, address_hosts.php does NOT show add-primary-host-dialog and a stale session can still add a secondary alias
            $admin->dropCookie('talea');
            $addrWithDomain = $admin->get('/admin.php?module=settings&tab=address', $this->onHost($previewHost));
            $this->assertStringNotContainsString('id="add-primary-host-dialog"', $addrWithDomain->body);
            $aliasAdd = $admin->post('/admin.php?module=sites&action=domain_add', [
                '_csrf' => $addrWithDomain->csrf(),
                'id' => $site2Id,
                'host' => 'alias-stale.test',
                'return' => 'address',
            ], $this->onHost($previewHost));
            $this->assertSame(302, $aliasAdd->status);
            $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_site_domains WHERE site_id = 2 AND host = 'alias-stale.test'"), 'adding a secondary alias does not require fresh proof');
        } finally {
            $site->exec("DELETE FROM tl_site_domains WHERE site_id = 2 AND host IN (?, 'alias-stale.test')", [$previewHost]);
            if ($site->value('SELECT 1 FROM tl_site_domains WHERE site_id = 2 AND host = ?', [self::SECOND_NEW]) === null) {
                $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, kind, verified_at, created_at) VALUES (2, ?, TRUE, FALSE, 'domain', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)", [self::SECOND_NEW]);
            }
            $site->exec("UPDATE tl2_settings SET value = ? WHERE name = 'site_url'", ['http://' . self::SECOND_NEW . ':' . $site->port]);
        }
    }
}
