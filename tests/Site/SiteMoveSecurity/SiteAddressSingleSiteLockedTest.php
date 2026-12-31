<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * TALEA-210 single-site server-locked address test (TALEA_SITE_URL without multisite):
 * - Explains in Settings -> Address and visibility (and General) that the server sets the address.
 * - No primary host input is offered and direct POSTs to primary_host are refused.
 */
#[Group('site')]
final class SiteAddressSingleSiteLockedTest extends SiteTestCase
{
    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_SITE_URL' => 'http://127.0.0.1:8080']];
    }

    public function testServerLockedSingleSiteExplainsAndBlocksPrimaryHostChanges(): void
    {
        $site = $this->site();
        $before = $site->settingValue('site_url');

        $addr = $site->admin()->get('/admin.php?module=settings&tab=address');
        $this->assertSame(200, $addr->status);
        $this->assertStringContainsString('TALEA_SITE_URL', $addr->body);
        $this->assertStringNotContainsString('name="primary_host"', $addr->body, 'locked single-site hides primary_host input');

        $gen = $site->admin()->get('/admin.php?module=settings&tab=general');
        $this->assertStringContainsString('TALEA_SITE_URL', $gen->body);
        $this->assertStringNotContainsString('name="site_url"', $gen->body);

        // Direct POST to primary_host is refused
        $site->admin()->post('/admin.php?module=settings&action=primary_host', [
            '_csrf' => $addr->csrf(),
            'primary_host' => 'override.test',
        ]);
        $this->assertSame($before, $site->settingValue('site_url'));
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_site_domains WHERE host = 'override.test'"));

        // MCP update_settings refuses site_url with TALEA_SITE_URL explanation
        $mcp = $site->mcpResult('update_settings', ['settings' => ['site_url' => 'https://override.test']]);
        $this->assertStringContainsString('TALEA_SITE_URL', (string) ($mcp['errors']['site_url'] ?? ''));
    }
}
