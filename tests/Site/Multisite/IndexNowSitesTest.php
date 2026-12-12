<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Support\TestDatabase;

/**
 * Instant indexing on a further site (Core\IndexNow, docs/specs/indexnow.md), through the container's cron: it has no App::$site, so a paused
 * site and a preview address are read from the registry. A new site starts paused on its preview address and must report nothing.
 */
#[Group('site')]
final class IndexNowSitesTest extends SiteTestCase
{
    private const array ENV = ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0', 'TALEA_PREVIEW_DOMAIN' => 'preview.test'];

    protected static function siteOptions(): array
    {
        return ['env' => self::ENV];
    }

    private function secondSetting(string $name, string $value): void
    {
        $this->site()->exec(strtr(TestDatabase::dialect()->upsert('settings', ['name', 'value'], ['name'], ['value']), ['{settings}' => TestDatabase::dialect()->quote('tl2_settings')]), [$name, $value]);
    }

    /** Runs the cron of the second site only. */
    private function cron(): string
    {
        $this->site()->exec("DELETE FROM tl2_jobs WHERE name = 'indexnow'");

        return $this->site()->cli(['system/docker.php', 'cron', 'tl2_'], self::ENV);
    }

    private function requests(): int
    {
        return count(array_filter(explode("\n", $this->site()->fakeLog('indexnow'))));
    }

    public function testAPausedSiteAndAPreviewAddressReportNothing(): void
    {
        $site = $this->site();
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin());
        $admin = $site->admin();
        $post = fn (string $action, array $fields) => $admin->post('/admin.php?module=sites&action=' . $action, ['_csrf' => $site->csrf($admin, '/admin.php')] + $fields);
        $post('create', ['name' => 'Second', 'from' => '']);
        $second = $site->publicId('sites', 2);
        $post('domain_add', ['id' => $second, 'host' => 'second.test']);
        $this->assertStringContainsString('site tl2_: ready', $site->cli(['system/docker.php', 'cron'], self::ENV));
        $this->assertSame('preview', $site->value("SELECT kind FROM tl_site_domains WHERE host = 'second.preview.test'"), 'the cron gave the site its preview address');
        $this->assertSame('paused', $site->value('SELECT status FROM tl_sites WHERE site_id = 2'), 'a new site starts paused');

        $this->secondSetting('indexnow', '1');
        $this->secondSetting('indexnow_test_url', 'http://127.0.0.1:' . $site->port('fake'));
        $this->secondSetting('site_url', 'https://second.test');
        $this->assertStringContainsString('indexnow: waits: The site is paused or archived.', $this->cron());
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl2_indexnow_urls'), 'the table is not touched');

        $post('save', ['id' => $second, 'name' => 'Second', 'status' => 'live', 'redirect_to' => '']);
        $this->secondSetting('site_url', 'https://second.preview.test');
        $this->assertStringContainsString('indexnow: waits: This is a preview address that is never indexed.', $this->cron(), 'a live site on its preview host');
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl2_indexnow_urls'));

        $this->secondSetting('site_url', 'https://second.test');
        $this->assertStringContainsString('indexnow: recorded', $this->cron(), 'live on its own host: the first run records');
        $this->assertGreaterThan(0, (int) $site->value('SELECT COUNT(*) FROM tl2_indexnow_urls'));
        $this->assertSame(0, $this->requests(), 'and sends nothing');

        $site->exec("UPDATE tl_sites SET status = 'archived' WHERE site_id = 2");
        $this->assertStringContainsString('indexnow: waits: The site is paused or archived.', $this->cron(), 'archived');
    }
}
