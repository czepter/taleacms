<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The short-link domain with several websites: only a verified host name of this site that is not the primary one and answers on its
 * own. Site 1 answers to 127.0.0.1, the second site to second.test. The tests build on each other.
 */
#[Group('site')]
final class ShortLinkDomainTest extends SiteTestCase
{
    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0']];
    }

    private function on(string $host, string $path): Response
    {
        return $this->site()->client('visitor')->get($path, ['Host: ' . $host]);
    }

    /** @return array<string, mixed> */
    private function set(string $domain): array
    {
        return (array) $this->site()->mcpResult('update_settings', ['settings' => ['short_link_domain' => $domain]]);
    }

    private function printed(): string
    {
        return (string) $this->site()->mcpResult('list_short_links')['short_links'][0]['url'];
    }

    public function testOnlyAHostOfThisSiteThatAnswersOnItsOwn(): void
    {
        $site = $this->site();
        $site->setting('extensions', implode(',', array_unique([...\Talea\Core\Extensions::fromValue($site->settingValue('extensions')), 'short_links'])));
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin()); // the first sign-in came before site 1 had a domain
        $site->exec("INSERT INTO tl_sites (public_id, name, slug, prefix, status, created_at, ready_at) VALUES ('6f1d0c9e-0b0e-4a53-9a58-3c1f6f0f2b02', 'Second', 'second', 'tl2_', 'live', NOW(), NOW())");
        $domain = fn (int $siteId, string $host, int $primary, int $redirect, bool $verified, string $kind = 'domain') => $site->exec(
            'INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, verified_at, kind) VALUES (?, ?, ' . ($primary ? 'TRUE' : 'FALSE') . ', ' . ($redirect ? 'TRUE' : 'FALSE') . ', ' . ($verified ? 'CURRENT_TIMESTAMP' : 'NULL') . ', ?)',
            [$siteId, $host, $kind],
        );
        $domain(2, 'second.test', 1, 0, true);
        $domain(2, 'other.test', 0, 0, true);
        $domain(1, 'go.test', 0, 0, true);
        $domain(1, 'pending.test', 0, 0, false);
        $domain(1, 'moved.test', 0, 1, true);
        $domain(1, 'preview.test', 0, 0, true, 'preview');
        $this->assertStringContainsString('"id"', $site->mcpText('save_short_link', ['name' => 'flyer', 'target' => ['type' => 'url', 'url' => '/offers']]));

        foreach (['second.test', 'other.test', 'unknown.test', 'pending.test', 'moved.test', 'preview.test'] as $host) {
            $result = $this->set($host);
            $this->assertStringContainsString('under Host names', (string) ($result['errors']['short_link_domain'] ?? ''), $host);
            $this->assertSame('', $site->settingValue('short_link_domain'), $host);
        }
        $this->assertStringContainsString('must differ', (string) ($this->set('127.0.0.1')['errors']['short_link_domain'] ?? ''), 'the primary host is the site address');

        $this->assertSame('go.test', $this->set('go.test')['saved']['short_link_domain'] ?? null);
        $r = $this->on('go.test', '/flyer');
        $this->assertSame([302, $site->base . '/offers'], [$r->status, $r->headers['location']]);
        $this->assertSame($site->base . '/nothing', $this->on('go.test', '/nothing')->headers['location']);
        $this->assertSame('http://go.test/flyer', $this->printed());
    }

    public function testAHostThatChangesItsRoleGoesOutOfUse(): void
    {
        $site = $this->site();
        foreach (['is_primary', 'redirect_to_primary'] as $column) {
            $site->exec("UPDATE tl_site_domains SET $column = TRUE WHERE host = 'go.test'");
            $this->assertSame($site->base . '/flyer', $this->printed(), $column);
            $site->exec("UPDATE tl_site_domains SET $column = FALSE WHERE host = 'go.test'");
        }
        $this->assertSame('http://go.test/flyer', $this->printed());
        $site->exec("DELETE FROM tl_site_domains WHERE host = 'go.test'");
        $this->assertSame($site->base . '/flyer', $this->printed(), 'a removed host is not in use');
        $this->assertSame(404, $this->on('go.test', '/flyer')->status);
        $this->assertStringContainsString('is not in use', $site->admin()->get('/admin.php?module=settings&tab=address')->body);
    }
}
