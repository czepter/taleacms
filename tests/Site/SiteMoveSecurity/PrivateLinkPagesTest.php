<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/** A page opened by a customer's link loads no tracking or head code, and its token never reaches the log of addresses not found. */
#[Group('site')]
final class PrivateLinkPagesTest extends SiteTestCase
{
    private const array CODE = ['chat.example.test', 'G-PRIV55', 'fbq('];

    protected function setUp(): void
    {
        parent::setUp();
        $site = $this->site();
        $site->setting('ga4_id', 'G-PRIV55');
        $site->setting('head_code', '<script src="https://chat.example.test/priv55.js"></script>');
        $site->setting('meta_pixel_id', '55555');
        $site->setting('cookies_mode', 'builtin');
        if (!in_array('members', explode(',', $site->settingValue('extensions')), true)) {
            $site->setting('extensions', $site->settingValue('extensions') . ',members');
        }
        $site->clearPageCache();
    }

    public function testPagesOfCustomerLinksLoadNoTrackingCode(): void
    {
        $visitor = $this->site()->client('visitor');
        $public = $visitor->get('/');
        foreach (self::CODE as $code) {
            $this->assertStringContainsString($code, $public->body, "an ordinary page carries $code");
        }

        $token = str_repeat('0123456789abcdef', 2);
        foreach (["/_booking/cancel/$token" => 404, "/_booking/choose/$token" => null, "/_reservation/cancel/$token" => null,
            "/_f/$token" => 404, "/subscribe?unsubscribe=$token" => 200, '/member/verify?token=x' => 400] as $path => $status) {
            $page = $visitor->get($path);
            if ($status !== null) {
                $this->assertSame($status, $page->status, $path);
            }
            $this->assertPrivate($page, $path);
        }
    }

    public function testAMangledLinkIsNotWrittenToTheLog(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_not_found');
        $visitor = $site->client('visitor');
        foreach (['/_booking/cancel/zzzz-not-a-token', '/de/_f/abc'] as $path) {
            $page = $visitor->get($path);
            $this->assertSame(404, $page->status, $path);
            $this->assertPrivate($page, $path);
        }
        $this->assertSame(404, $visitor->get('/no-such-page-55')->status);
        $this->assertSame(['no-such-page-55'], array_column($site->rows('SELECT path FROM tl_not_found'), 'path'), 'only the ordinary unknown address is recorded');
    }

    private function assertPrivate(Response $page, string $path): void
    {
        foreach (self::CODE as $code) {
            $this->assertStringNotContainsString($code, $page->body, "$path carries no $code");
        }
        $this->assertStringContainsString('<main', $page->body, "$path is a page of the site");
        $this->assertSame('private, no-store', $page->headers['cache-control'] ?? '', $path);
        $this->assertSame('same-origin', $page->headers['referrer-policy'] ?? '', $path);
        $this->assertStringContainsString("script-src 'self'", $page->headers['content-security-policy'] ?? '', $path);
    }
}
