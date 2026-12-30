<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * TALEA-210 server-locked address tests (TALEA_SITE_URL):
 * - Explains in Settings -> Address and visibility (and General) that the server sets the address.
 * - Site 1 cannot switch or remove its primary host name via Admin or MCP while TALEA_SITE_URL is set.
 * - Site 2 is NOT locked by TALEA_SITE_URL and can still change its primary host name freely.
 */
#[Group('site')]
final class SiteAddressLockedTest extends SiteTestCase
{
    private const string ALT_ONE = 'alt-one.test';
    private const string SECOND = 'second-locked.test';
    private const string SECOND_ALT = 'second-alt.test';
    private static string $secondId = '';

    protected static function siteOptions(): array
    {
        return ['env' => [
            'TALEA_MULTISITE' => '1',
            'TALEA_BACKGROUND' => '0',
            'TALEA_SITE_URL' => 'http://127.0.0.1:8080',
        ]];
    }

    public function testServerLockedSiteOneExplainsAndBlocksPrimaryChangesWhileSiteTwoStaysEditable(): void
    {
        $site = $this->site();
        $env = ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0', 'TALEA_SITE_URL' => 'http://127.0.0.1:8080'];
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 TALEA_SITE_URL=http://127.0.0.1:8080 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin());

        $site1Id = $site->publicId('sites', 1);
        $site->mcpResult('add_site_domain', ['id' => $site1Id, 'host' => self::ALT_ONE]);

        // Address and visibility explains TALEA_SITE_URL and hides Make primary / Remove on primary
        $addr = $site->admin()->get('/admin.php?module=settings&tab=address');
        $this->assertSame(200, $addr->status);
        $this->assertStringContainsString('TALEA_SITE_URL', $addr->body);
        $this->assertStringNotContainsString('action=domain_primary', $addr->body, 'locked site 1 hides Make primary button');

        // General also explains TALEA_SITE_URL and has no editable input
        $gen = $site->admin()->get('/admin.php?module=settings&tab=general');
        $this->assertStringContainsString('TALEA_SITE_URL', $gen->body);
        $this->assertStringNotContainsString('name="site_url"', $gen->body);

        // Direct POST to domain_primary on site 1 is refused
        $site->admin()->post('/admin.php?module=sites&action=domain_primary', [
            '_csrf' => $addr->csrf(),
            'id' => $site1Id,
            'host' => self::ALT_ONE,
            'return' => 'address',
        ]);
        $this->assertSame('127.0.0.1', (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 1 AND is_primary = TRUE'));

        // Direct POST to domain_remove on site 1's primary is refused
        $site->admin()->post('/admin.php?module=sites&action=domain_remove', [
            '_csrf' => $addr->csrf(),
            'id' => $site1Id,
            'host' => '127.0.0.1',
            'return' => 'address',
        ]);
        $this->assertSame('127.0.0.1', (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 1 AND is_primary = TRUE'));

        // MCP refuses making alt-one primary or removing 127.0.0.1 on site 1
        $mcpPrimary = $site->mcp('update_site_domain', ['id' => $site1Id, 'host' => self::ALT_ONE, 'primary' => true]);
        $this->assertTrue(($mcpPrimary['result']['isError'] ?? false) === true);
        $this->assertStringContainsString('TALEA_SITE_URL', (string) ($mcpPrimary['result']['content'][0]['text'] ?? ''));

        $mcpRemove = $site->mcp('remove_site_domain', ['id' => $site1Id, 'host' => '127.0.0.1']);
        $this->assertTrue(($mcpRemove['result']['isError'] ?? false) === true);
        $this->assertStringContainsString('TALEA_SITE_URL', (string) ($mcpRemove['result']['content'][0]['text'] ?? ''));

        // Unverified primary host on site 1 that diverges from TALEA_SITE_URL is refused by both Admin domain_check and MCP check_site_domain
        $site->exec("UPDATE tl_site_domains SET is_primary = FALSE WHERE site_id = 1");
        $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, kind, verified_at, token) VALUES (1, 'pending-locked.example.com', TRUE, FALSE, 'domain', NULL, '0123456789abcdef0123456789abcdef')");
        try {
            $mcpCheck = $site->mcp('check_site_domain', ['id' => $site1Id, 'host' => 'pending-locked.example.com']);
            $this->assertTrue(($mcpCheck['result']['isError'] ?? false) === true);
            $this->assertStringContainsString('TALEA_SITE_URL', (string) ($mcpCheck['result']['content'][0]['text'] ?? ''));

            $site->admin()->post('/admin.php?module=sites&action=domain_check', [
                '_csrf' => $addr->csrf(),
                'id' => $site1Id,
                'host' => 'pending-locked.example.com',
                'return' => 'address',
            ]);
            $this->assertNull($site->value("SELECT verified_at FROM tl_site_domains WHERE site_id = 1 AND host = 'pending-locked.example.com'"));
        } finally {
            $site->exec("DELETE FROM tl_site_domains WHERE site_id = 1 AND host = 'pending-locked.example.com'");
            $site->exec("UPDATE tl_site_domains SET is_primary = TRUE WHERE site_id = 1 AND host = '127.0.0.1'");
        }

        // Site 2 is NOT locked by TALEA_SITE_URL and can freely change its primary host
        $created = $site->mcpResult('create_site', ['name' => 'Second Unlocked']);
        self::$secondId = (string) $created['site']['id'];
        $site->mcpResult('add_site_domain', ['id' => self::$secondId, 'host' => self::SECOND]);
        $this->assertStringContainsString('site tl2_: ready', $site->cli(['system/docker.php', 'cron'], $env));
        $site->mcpResult('add_site_domain', ['id' => self::$secondId, 'host' => self::SECOND_ALT]);
        $site->mcpResult('update_site_domain', ['id' => self::$secondId, 'host' => self::SECOND_ALT, 'primary' => true]);
        $this->assertSame(self::SECOND_ALT, (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 2 AND is_primary = TRUE'));
        $this->assertSame('http://' . self::SECOND_ALT . ':' . $site->port, (string) $site->value("SELECT value FROM tl2_settings WHERE name = 'site_url'"));
    }
}
