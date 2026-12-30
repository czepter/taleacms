<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * TALEA-210 end-to-end verification tests (TALEA_MULTISITE=1, TALEA_OWNERS=1):
 * - Unverified hosts added by a client owner (Admin or MCP) NEVER set or overwrite site_url, even when site_url is empty.
 * - Unverified hosts cannot be made primary via Admin domain_primary or MCP add_site_domain(primary:true)/update_site_domain(primary:true).
 * - Verifying a primary host fills an empty site_url, and NEVER overwrites an existing non-empty (diverging) site_url.
 * - Removing a primary host when only an unverified host remains NEVER sets site_url to the unverified host.
 */
#[Group('site')]
final class SiteAddressVerificationTest extends SiteTestCase
{
    private const string BETA = 'localhost';
    private const string BETA_SECOND = 'beta-second.test';
    private static string $betaOwner = '';
    private static string $betaToken = '';
    private static string $betaSite1Id = '';
    private static string $betaSite2Id = '';

    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_MULTISITE' => '1', 'TALEA_OWNERS' => '1', 'TALEA_BACKGROUND' => '0', 'TALEA_TRUSTED_PROXIES' => '127.0.0.1']];
    }

    /** @return array<string, string> */
    private function env(): array
    {
        return ['TALEA_MULTISITE' => '1', 'TALEA_OWNERS' => '1', 'TALEA_BACKGROUND' => '0', 'TALEA_TRUSTED_PROXIES' => '127.0.0.1'];
    }

    /** @return list<string> */
    private function onHost(string $host): array
    {
        return ['Host: ' . $host . ':' . $this->site()->port];
    }

    private function betaAdmin(string $name = 'beta-admin', bool $stale = false, string $host = self::BETA): Http
    {
        $client = $this->site()->client($name);
        $login = $client->get('/admin.php', $this->onHost($host));
        $client->post('/admin.php', ['_csrf' => $login->csrf(), 'username' => 'client', 'password' => $this->site()->password] + ($stale ? ['remember' => '1'] : []), $this->onHost($host));
        if ($stale) {
            $client->dropCookie('talea');
        }

        return $client;
    }

    /** @param array<string, mixed> $arguments @return array{error: bool, text: string} */
    private function betaMcp(string $tool, array $arguments = [], ?string $host = null, bool $confirm = false): array
    {
        $send = function (array $args) use ($tool, $host): array {
            $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $args]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers = array_merge($this->onHost($host ?? self::BETA), ['X-Forwarded-Proto: https', 'Authorization: Bearer ' . self::$betaToken, 'Content-Type: application/json']);
            $res = $this->site()->client('beta-mcp')->post('/mcp', $body, $headers);
            $this->assertSame(200, $res->status, 'MCP HTTP 200 on ' . ($host ?? self::BETA) . ': ' . $res->body);
            $raw = (array) $res->json();
            $result = $raw['result'] ?? [];

            return ['error' => ($result['isError'] ?? false) === true, 'text' => (string) ($result['content'][0]['text'] ?? '')];
        };
        $first = $send($arguments);
        if (!$confirm || $first['error']) {
            return $first;
        }
        $decoded = json_decode($first['text'], true);
        if (is_array($decoded) && !empty($decoded['confirmation_required']) && is_string($decoded['confirmation'] ?? null)) {
            return $send($arguments + ['confirmation' => $decoded['confirmation']]);
        }

        return $first;
    }

    public function testSetupClientOwnerWithSecondSite(): void
    {
        $site = $this->site();
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 TALEA_OWNERS=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin());

        $new = $site->admin()->get('/admin.php?module=owners&action=new');
        $site->admin()->post('/admin.php?module=owners&action=create', ['_csrf' => $new->csrf(), 'name' => 'Beta GmbH', 'kind' => 'organisation', 'admin_email' => 'boss@beta.example']);
        self::$betaOwner = (string) $site->value("SELECT public_id FROM tl_owners WHERE prefix = 'tlb_'");
        $this->assertStringContainsString('owner tlb_: ready', $site->cli(['system/docker.php', 'cron'], $this->env()));

        // Operator adds verified host localhost to Beta site 1 (empty site_url -> derived automatically)
        $edit = $site->admin()->get('/admin.php?module=owners&action=edit&id=' . self::$betaOwner);
        $site->admin()->post('/admin.php?module=owners&action=domain_add', ['_csrf' => $edit->csrf(), 'id' => self::$betaOwner, 'host' => self::BETA]);
        $this->assertSame('http://' . self::BETA . ':' . $site->port, (string) $site->value("SELECT value FROM tlb_settings WHERE name = 'site_url'"));

        // Create client admin + full-access MCP token on Beta
        $site->exec("INSERT INTO tlb_users (username, password, name, email, admin, language) SELECT 'client', password, 'Client admin', 'client@beta.example', 2, '' FROM tl_users WHERE username = 'admin'");
        self::$betaToken = 'talea_' . bin2hex(random_bytes(24));
        $site->exec("INSERT INTO tlb_api_tokens (user_id, name, token_hash, access, created_at) SELECT user_id, 'test', ?, 'full', NOW() FROM tlb_users WHERE username = 'client'", [hash('sha256', self::$betaToken)]);
        $site->exec("INSERT INTO tlb_settings (name, value) SELECT name, value FROM tl_settings WHERE name IN ('extensions', 'tasks_token')");
        self::$betaSite1Id = (string) $site->value('SELECT public_id FROM tlb_sites WHERE site_id = 1');

        // Client creates site 2 (no domains yet, provisioned with empty site_url)
        $created = $this->betaMcp('create_site', ['name' => 'Beta Second']);
        $this->assertFalse($created['error'], $created['text']);
        self::$betaSite2Id = (string) (json_decode($created['text'], true)['site']['id'] ?? '');
        $this->assertStringContainsString('site tlb2_: ready', $site->cli(['system/docker.php', 'cron'], $this->env()));
        $site->exec("DELETE FROM tlb2_settings WHERE name IN ('extensions', 'tasks_token')");
        $site->exec("INSERT INTO tlb2_settings (name, value) SELECT name, value FROM tl_settings WHERE name IN ('extensions', 'tasks_token')");
        $this->assertSame('', (string) ($site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'") ?? ''));
    }

    public function testUnverifiedHostsNeverSetSiteUrlViaAdminOrMcpAndVerificationFillsEmptyOnly(): void
    {
        $site = $this->site();
        $client = $this->betaAdmin('beta-unv');
        $csrf = $client->get('/admin.php?module=sites&action=edit&id=' . self::$betaSite2Id, $this->onHost(self::BETA))->csrf();

        // 1. Client Admin adds an unverified first host to site 2 (empty site_url): must NOT set site_url
        $client->post('/admin.php?module=sites&action=domain_add', [
            '_csrf' => $csrf,
            'id' => self::$betaSite2Id,
            'host' => 'unv-admin.test',
        ], $this->onHost(self::BETA));
        $this->assertNull($site->value("SELECT verified_at FROM tlb_site_domains WHERE host = 'unv-admin.test'"));
        $this->assertSame('', (string) ($site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'") ?? ''), 'Admin addDomain with unverified host must not set empty site_url');

        // Admin domain_primary on unverified host is refused and leaves site_url empty
        $client->post('/admin.php?module=sites&action=domain_primary', [
            '_csrf' => $csrf,
            'id' => self::$betaSite2Id,
            'host' => 'unv-admin.test',
        ], $this->onHost(self::BETA));
        $this->assertSame('', (string) ($site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'") ?? ''));

        // Remove unv-admin.test so site 2 has 0 domains again
        $client->post('/admin.php?module=sites&action=domain_remove', [
            '_csrf' => $csrf,
            'id' => self::$betaSite2Id,
            'host' => 'unv-admin.test',
        ], $this->onHost(self::BETA));
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tlb_site_domains WHERE site_id = 2 AND kind = 'domain'"));

        // 2. Client MCP add_site_domain WITH primary:true on unverified host is refused BEFORE inserting
        $refusedAdd = $this->betaMcp('add_site_domain', ['id' => self::$betaSite2Id, 'host' => self::BETA_SECOND, 'primary' => true]);
        $this->assertTrue($refusedAdd['error'], 'MCP add_site_domain with primary:true must refuse unverified host');
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tlb_site_domains WHERE site_id = 2 AND kind = 'domain'"));
        $this->assertSame('', (string) ($site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'") ?? ''));

        // 3. Client MCP add_site_domain WITHOUT primary adds unverified host and leaves site_url empty
        $added = $this->betaMcp('add_site_domain', ['id' => self::$betaSite2Id, 'host' => self::BETA_SECOND]);
        $this->assertFalse($added['error'], $added['text']);
        $this->assertNull($site->value('SELECT verified_at FROM tlb_site_domains WHERE host = ?', [self::BETA_SECOND]));
        $this->assertSame('', (string) ($site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'") ?? ''), 'MCP add_site_domain with unverified host must not set empty site_url');

        // 4. Client MCP update_site_domain(primary:true) on unverified host is refused
        $refusedUpd = $this->betaMcp('update_site_domain', ['id' => self::$betaSite2Id, 'host' => self::BETA_SECOND, 'primary' => true]);
        $this->assertTrue($refusedUpd['error'], 'MCP update_site_domain must refuse unverified host');
        $this->assertSame('', (string) ($site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'") ?? ''));

        // 5. Operator verifies beta-second.test via Owners::actionDomainVerify -> empty site_url is now derived!
        $opEdit = $site->admin()->get('/admin.php?module=owners&action=edit&id=' . self::$betaOwner);
        $site->admin()->post('/admin.php?module=owners&action=domain_verify', [
            '_csrf' => $opEdit->csrf(),
            'id' => self::$betaOwner,
            'host' => self::BETA_SECOND,
        ]);
        $this->assertNotNull($site->value('SELECT verified_at FROM tlb_site_domains WHERE host = ?', [self::BETA_SECOND]));
        $this->assertSame('http://' . self::BETA_SECOND . ':' . $site->port, (string) $site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'"), 'verifying primary host fills empty site_url');

        // Set site 2 live so it can also receive requests on BETA_SECOND
        $this->betaMcp('update_site', ['id' => self::$betaSite2Id, 'status' => 'live']);
    }

    public function testClientSiteOneWithDivergingSiteUrlSurvivesUnverifiedAddAndVerification(): void
    {
        $site = $this->site();
        $divergedUrl = 'http://beta-legacy.test:' . $site->port;
        $betaPrimary = 'beta-site1.test';

        // Put Beta site 1 into a state with non-empty diverging site_url and 0 domain hosts
        $site->exec("DELETE FROM tlb_site_domains WHERE site_id = 1 AND kind = 'domain'");
        $site->exec("UPDATE tlb_settings SET value = ? WHERE name = 'site_url'", [$divergedUrl]);

        // Client MCP on site 2 (BETA_SECOND) adds unverified public host beta-site1.test to Beta site 1
        $add = $this->betaMcp('add_site_domain', ['id' => self::$betaSite1Id, 'host' => $betaPrimary], self::BETA_SECOND);
        $this->assertFalse($add['error'], $add['text']);
        $this->assertNotSame('', $add['text']);
        $this->assertNull($site->value('SELECT verified_at FROM tlb_site_domains WHERE site_id = 1 AND host = ?', [$betaPrimary]));
        $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tlb_settings WHERE name = 'site_url'"), 'unverified first host must not change diverging site_url');

        // Operator verifies beta-site1.test via Owners::actionDomainVerify: MUST STILL NOT overwrite diverging non-empty site_url!
        $opEdit = $site->admin()->get('/admin.php?module=owners&action=edit&id=' . self::$betaOwner);
        $site->admin()->post('/admin.php?module=owners&action=domain_verify', [
            '_csrf' => $opEdit->csrf(),
            'id' => self::$betaOwner,
            'host' => $betaPrimary,
        ]);
        $this->assertNotNull($site->value('SELECT verified_at FROM tlb_site_domains WHERE site_id = 1 AND host = ?', [$betaPrimary]));
        $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tlb_settings WHERE name = 'site_url'"), 'verifying primary host must never overwrite existing non-empty site_url');

        // Beta site 1 Address tab shows the divergence notice and align button; stale session is refused by requireFresh
        $stale = $this->betaAdmin('beta-div-stale', stale: true, host: $betaPrimary);
        $addr = $stale->get('/admin.php?module=settings&tab=address', $this->onHost($betaPrimary));
        $this->assertSame(200, $addr->status);
        $this->assertStringContainsString('does not match', $addr->body);
        $this->assertStringContainsString($divergedUrl, $addr->body);
        $this->assertStringContainsString('Use ' . $betaPrimary . ' as the site address', $addr->body);

        $stale->post('/admin.php?module=sites&action=domain_primary', [
            '_csrf' => $addr->csrf(),
            'id' => self::$betaSite1Id,
            'host' => $betaPrimary,
            'return' => 'address',
        ], $this->onHost($betaPrimary));
        $this->assertSame($divergedUrl, (string) $site->value("SELECT value FROM tlb_settings WHERE name = 'site_url'"));

        // Fresh Admin session explicitly aligns site_url
        $fresh = $this->betaAdmin('beta-div-fresh', host: $betaPrimary);
        $freshCsrf = $fresh->get('/admin.php?module=settings&tab=address', $this->onHost($betaPrimary))->csrf();
        $fresh->post('/admin.php?module=sites&action=domain_primary', [
            '_csrf' => $freshCsrf,
            'id' => self::$betaSite1Id,
            'host' => $betaPrimary,
            'return' => 'address',
        ], $this->onHost($betaPrimary));
        $this->assertSame('http://' . $betaPrimary . ':' . $site->port, (string) $site->value("SELECT value FROM tlb_settings WHERE name = 'site_url'"));

        // Restore localhost as site 1's verified primary host for the next test
        $opEdit2 = $site->admin()->get('/admin.php?module=owners&action=edit&id=' . self::$betaOwner);
        $site->admin()->post('/admin.php?module=owners&action=domain_add', ['_csrf' => $opEdit2->csrf(), 'id' => self::$betaOwner, 'host' => self::BETA]);
        $fresh2 = $this->betaAdmin('beta-restore', host: $betaPrimary);
        $fresh2Csrf = $fresh2->get('/admin.php?module=settings&tab=address', $this->onHost($betaPrimary))->csrf();
        $fresh2->post('/admin.php?module=sites&action=domain_primary', ['_csrf' => $fresh2Csrf, 'id' => self::$betaSite1Id, 'host' => self::BETA, 'return' => 'address'], $this->onHost($betaPrimary));
    }

    public function testRemovingPrimaryWhenOnlyUnverifiedRemainsNeverSetsSiteUrlToUnverified(): void
    {
        $site = $this->site();
        $originalUrl = 'http://' . self::BETA_SECOND . ':' . $site->port;
        $this->assertSame($originalUrl, (string) $site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'"));

        // Add unverified alias still-pending.test to Beta site 2
        $added = $this->betaMcp('add_site_domain', ['id' => self::$betaSite2Id, 'host' => 'still-pending.test']);
        $this->assertFalse($added['error'], $added['text']);

        // Remove verified primary beta-second.test via MCP (confirmed destructive call on site 1's localhost)
        $removed = $this->betaMcp('remove_site_domain', ['id' => self::$betaSite2Id, 'host' => self::BETA_SECOND], confirm: true);
        $this->assertFalse($removed['error'], $removed['text']);
        $this->assertSame('still-pending.test', (string) $site->value("SELECT host FROM tlb_site_domains WHERE site_id = 2 AND is_primary = TRUE AND kind = 'domain'"));
        $this->assertSame($originalUrl, (string) $site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'"), 'MCP remove_site_domain must not set site_url to unverified next host');

        // Also check Admin domain_remove: re-add verified host, make it primary, then remove it while unverified host remains
        $this->betaMcp('add_site_domain', ['id' => self::$betaSite2Id, 'host' => self::BETA_SECOND]);
        $opEdit = $site->admin()->get('/admin.php?module=owners&action=edit&id=' . self::$betaOwner);
        $site->admin()->post('/admin.php?module=owners&action=domain_verify', [
            '_csrf' => $opEdit->csrf(),
            'id' => self::$betaOwner,
            'host' => self::BETA_SECOND,
        ]);
        $this->assertFalse($this->betaMcp('update_site_domain', ['id' => self::$betaSite2Id, 'host' => self::BETA_SECOND, 'primary' => true])['error']);

        $client = $this->betaAdmin('beta-rem');
        $csrf = $client->get('/admin.php?module=sites&action=edit&id=' . self::$betaSite2Id, $this->onHost(self::BETA))->csrf();
        $client->post('/admin.php?module=sites&action=domain_remove', [
            '_csrf' => $csrf,
            'id' => self::$betaSite2Id,
            'host' => self::BETA_SECOND,
        ], $this->onHost(self::BETA));
        $this->assertSame($originalUrl, (string) $site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'"), 'Admin domain_remove must not set site_url to unverified next host');
    }

    public function testOperatorsFirstHostAddVerifyAndClientPrimaryCheckRequireFreshProof(): void
    {
        $site = $this->site();

        // Build a stale operator session on owner 1
        $staleOp = $site->client('op-stale-f01');
        $lp = $staleOp->get('/admin.php');
        $this->assertSame(302, $staleOp->post('/admin.php', [
            '_csrf' => $lp->csrf(),
            'username' => 'admin',
            'password' => $site->password,
            'remember' => '1',
        ])->status);
        $staleOp->dropCookie('talea');

        // Create a third owner Gamma with empty site_url and 0 domains on site 1
        $site->signIn($site->admin());
        $new = $site->admin()->get('/admin.php?module=owners&action=new');
        $site->admin()->post('/admin.php?module=owners&action=create', ['_csrf' => $new->csrf(), 'name' => 'Gamma GmbH', 'kind' => 'organisation', 'admin_email' => 'boss@gamma.example']);
        $gammaOwner = (string) $site->value("SELECT public_id FROM tl_owners WHERE prefix = 'tlc_'");
        $this->assertStringContainsString('owner tlc_: ready', $site->cli(['system/docker.php', 'cron'], $this->env()));

        // 1. Stale operator cannot set Gamma's first verified primary host via Owners::actionDomainAdd without password
        $opEdit = $staleOp->get('/admin.php?module=owners&action=edit&id=' . $gammaOwner);
        $this->assertStringContainsString('reauth', $opEdit->body, 'Owners edit page renders reauth dialog for first primary host add');
        $staleOp->post('/admin.php?module=owners&action=domain_add', [
            '_csrf' => $opEdit->csrf(),
            'id' => $gammaOwner,
            'host' => 'gamma-stale.test',
        ]);
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tlc_site_domains WHERE site_id = 1 AND kind = 'domain'"), 'stale operator must not add first verified primary host');
        $this->assertSame('', (string) ($site->value("SELECT value FROM tlc_settings WHERE name = 'site_url'") ?? ''));

        // With valid current_password, Owners::actionDomainAdd succeeds
        $staleOp->post('/admin.php?module=owners&action=domain_add', [
            '_csrf' => $opEdit->csrf(),
            'id' => $gammaOwner,
            'host' => 'gamma-verified.test',
            'current_password' => $site->password,
        ]);
        $this->assertSame('gamma-verified.test', (string) $site->value("SELECT host FROM tlc_site_domains WHERE site_id = 1 AND is_primary = TRUE AND kind = 'domain'"));

        // 2. Client site 2 (tlb2_) has an unverified primary domain (still-pending.test from previous test); clear site_url to test activation guards
        $site->exec("UPDATE tlb2_settings SET value = '' WHERE name = 'site_url'");
        $this->assertSame('still-pending.test', (string) $site->value("SELECT host FROM tlb_site_domains WHERE site_id = 2 AND is_primary = TRUE AND verified_at IS NULL"));

        // Stale client admin cannot verify unverified primary domain via Sites::actionDomainCheck without password
        $staleClient = $this->betaAdmin('beta-stale-check', stale: true);
        $clientCsrf = $staleClient->get('/admin.php?module=sites&action=edit&id=' . self::$betaSite2Id, $this->onHost(self::BETA))->csrf();
        $staleClient->post('/admin.php?module=sites&action=domain_check', [
            '_csrf' => $clientCsrf,
            'id' => self::$betaSite2Id,
            'host' => 'still-pending.test',
        ], $this->onHost(self::BETA));
        $this->assertNull($site->value("SELECT verified_at FROM tlb_site_domains WHERE site_id = 2 AND host = 'still-pending.test'"), 'stale client session must not verify primary host');

        // Stale operator cannot vouch-verify unverified primary domain via Owners::actionDomainVerify without password
        $opBetaEdit = $staleOp->get('/admin.php?module=owners&action=edit&id=' . self::$betaOwner);
        $staleOp->post('/admin.php?module=owners&action=domain_verify', [
            '_csrf' => $opBetaEdit->csrf(),
            'id' => self::$betaOwner,
            'host' => 'still-pending.test',
        ]);
        $this->assertNull($site->value("SELECT verified_at FROM tlb_site_domains WHERE site_id = 2 AND host = 'still-pending.test'"), 'stale operator must not vouch-verify primary host');
        $this->assertSame('', (string) ($site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'") ?? ''));

        // With valid current_password, operator vouch-verification succeeds and derives empty site_url
        $staleOp->post('/admin.php?module=owners&action=domain_verify', [
            '_csrf' => $opBetaEdit->csrf(),
            'id' => self::$betaOwner,
            'host' => 'still-pending.test',
            'current_password' => $site->password,
        ]);
        $this->assertNotNull($site->value("SELECT verified_at FROM tlb_site_domains WHERE site_id = 2 AND host = 'still-pending.test'"));
        $this->assertSame('http://still-pending.test:' . $site->port, (string) $site->value("SELECT value FROM tlb2_settings WHERE name = 'site_url'"));
    }
}
