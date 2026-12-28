<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Request;
use Talea\Core\Sites;

/**
 * Unit tests for centralized sign-in cookie prefixes (__Host- on HTTPS root), flow hashing and strict landing validation.
 */
final class CentralAuthTest extends TestCase
{
    public function testFlowAndClaimCookiesUseHostPrefixOnHttpsRoot(): void
    {
        $httpsRoot = new Request([], [], ['HTTPS' => 'on', 'SCRIPT_NAME' => '/admin.php', 'REQUEST_URI' => '/admin/handoff']);
        $this->assertTrue(Sites::useHostCookiePrefix($httpsRoot));
        $this->assertSame('__Host-tl_auth_flow', Sites::flowCookieName($httpsRoot));
        $this->assertSame('__Host-tl_handoff_claim', Sites::claimCookieName($httpsRoot));

        $forwardedHttps = new Request([], [], ['HTTP_X_FORWARDED_PROTO' => 'https', 'SCRIPT_NAME' => '/admin.php', 'REQUEST_URI' => '/admin/handoff']);
        $this->assertSame('__Host-tl_auth_flow', Sites::flowCookieName($forwardedHttps));
        $this->assertSame('__Host-tl_handoff_claim', Sites::claimCookieName($forwardedHttps));

        $httpLocal = new Request([], [], ['SCRIPT_NAME' => '/admin.php', 'REQUEST_URI' => '/admin/handoff']);
        $this->assertFalse(Sites::useHostCookiePrefix($httpLocal));
        $this->assertSame('tl_auth_flow', Sites::flowCookieName($httpLocal));
        $this->assertSame('tl_handoff_claim', Sites::claimCookieName($httpLocal));

        // RFC 6265bis: __Host- cookies require Path=/ so subpath installations keep the plain cookie name
        $httpsSubpath = new Request([], [], ['HTTPS' => 'on', 'SCRIPT_NAME' => '/cms/admin.php', 'REQUEST_URI' => '/cms/admin/handoff']);
        $this->assertFalse(Sites::useHostCookiePrefix($httpsSubpath));
        $this->assertSame('tl_auth_flow', Sites::flowCookieName($httpsSubpath));
        $this->assertSame('tl_handoff_claim', Sites::claimCookieName($httpsSubpath));
    }

    public function testLandingAllowsOnlySafeAdminQueriesAndBlocksOpenRedirects(): void
    {
        foreach ([
            'module=pages',
            'module=enquiries&action=detail&id=6f1d0c9e-0b0e-4a53-9a58-3c1f6f0f2b02',
            'module=settings&tab=address',
            'action=oauth',
            'action=account',
            'action=account&tab=claude',
            'action=account&tab=sign-in',
        ] as $valid) {
            $this->assertSame($valid, Sites::landing($valid), $valid);
        }

        foreach ([
            '',
            'https://evil.example/admin',
            '//evil.example/admin',
            '/admin/pages',
            'action=logout',
            'action=handoff',
            'action=account&tab=../../etc',
            'module=pages&to=https://evil.example',
            "module=pages\r\nLocation: https://evil.example",
            'module=pages&action=' . str_repeat('a', 60),
        ] as $bad) {
            $this->assertNull(Sites::landing($bad), 'must reject: ' . $bad);
        }
    }

    public function testFlowHashIsDomainSeparatedAndDeterministic(): void
    {
        $secret = str_repeat('a', 64);
        $hash = Sites::flowHash($secret);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $hash);
        $this->assertSame($hash, Sites::flowHash($secret));
        $this->assertNotSame(hash('sha256', $secret), $hash);
        $this->assertNotSame($hash, Sites::flowHash(str_repeat('b', 64)));
    }
}
