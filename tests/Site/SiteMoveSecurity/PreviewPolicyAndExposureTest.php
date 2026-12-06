<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * Draft previews keep scripts from other servers out (#359), and the daily self-check finds private files the web server hands out:
 * a leaking server (no rules for storage/), a server that blocks them, a server that cannot reach itself.
 */
#[Group('site')]
final class PreviewPolicyAndExposureTest extends SiteTestCase
{
    public function testADraftPreviewCarriesAPolicyThatKeepsOtherServersScriptsOut(): void
    {
        $site = $this->site();
        $site->mcp('create_page', ['title' => 'Preview me', 'slug' => 'preview-me', 'visible' => true, 'in_menu' => false, 'content' => '<p>Hello</p>']);

        $public = $site->client('visitor')->get('/preview-me');
        $this->assertSame(200, $public->status);
        $this->assertArrayNotHasKey('content-security-policy', $public->headers, 'the published page keeps its own scripts: no policy');

        foreach (['?build=draft', '?build=draft&editor=1'] as $query) {
            $draft = $site->admin()->get('/preview-me' . $query);
            $this->assertSame(200, $draft->status, $query);
            $policy = $draft->headers['content-security-policy'] ?? '';
            $this->assertStringContainsString("script-src 'self' 'unsafe-inline'", $policy, "the preview $query runs its own scripts only");
            $this->assertDoesNotMatchRegularExpression('#https?://#', $policy, 'and names no other server');
        }

        $id = (string) $site->value("SELECT public_id FROM tl_pages WHERE slug = 'preview-me'");
        $this->assertSame(1, preg_match('/preview_key=([^"&\\\\\\s]+)/', $site->mcpText('preview_link', ['id' => $id]), $key), 'a signed preview link exists');
        $shared = $site->client('reviewer')->get('/preview-me?build=draft&preview_key=' . $key[1]);
        $this->assertSame(200, $shared->status);
        $this->assertStringContainsString("script-src 'self'", $shared->headers['content-security-policy'] ?? '', 'a shared preview link has the policy too');
    }

    /** @return array{state?: string, leaks?: list<string>, error?: string} */
    private function check(string $siteUrl): array
    {
        $site = $this->site();
        $real = $site->settingValue('site_url');
        $site->setting('site_url', $siteUrl);
        $site->exec("DELETE FROM tl_jobs WHERE name = 'exposure'");
        $answer = $site->runTasks();
        $site->setting('site_url', $real);
        $this->assertStringContainsString('exposure: ', $answer, 'the job ran from cron');

        return (array) json_decode($site->settingValue('exposure_check'), true);
    }

    public function testTheDailyCheckFindsPrivateFilesOnALeakingServer(): void
    {
        $site = $this->site();
        $router = $site->workDir('leak') . '/router.php';
        file_put_contents($router, "<?php\nreturn false; // serves every file as it is, like a server without rules for storage/\n");
        $port = $site->startPhp($site->root, $router);

        $result = $this->check('http://127.0.0.1:' . $port);
        $this->assertSame('leak', $result['state'] ?? null);
        $this->assertContains('storage/' . basename((string) ($result['leaks'][0] ?? '')), $result['leaks'] ?? [], 'storage/ is served');
        $this->assertCount(2, $result['leaks'], 'storage/ and storage/backups/');
        $this->assertSame([], glob($site->path('storage/exposure-probe-*')) ?: [], 'the probe files are removed');
        $this->assertSame([], glob($site->path('storage/backups/exposure-probe-*')) ?: []);
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_events WHERE type = 'security.exposed' AND severity = 'error'"), 'an alert-worthy event is recorded');

        $status = $site->admin()->get('/admin.php?module=status')->body;
        $this->assertStringContainsString('Private files', $status, 'System status has a row for it');
        $this->assertStringContainsString('the web server hands out storage/', $status);
    }

    public function testTheDailyCheckIsQuietOnAServerThatBlocksThem(): void
    {
        $site = $this->site();
        $result = $this->check($site->base);
        $this->assertSame('ok', $result['state'] ?? null, 'the site\'s own rules block storage/ and config.php');
        $this->assertSame([], $result['leaks'] ?? null);
        $this->assertStringContainsString('storage/ and config.php are not served', $site->admin()->get('/admin.php?module=status')->body);
    }

    public function testAServerThatCannotReachItselfIsNotSaid_ToBeSafe(): void
    {
        $result = $this->check('http://127.0.0.1:' . $this->site()->freePort());
        $this->assertSame('unreachable', $result['state'] ?? null);
        $this->assertStringContainsString('not checked: the server could not reach its own address', $this->site()->admin()->get('/admin.php?module=status')->body);
    }
}
