<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Core\ShortLinks;

#[CoversClass(ShortLinks::class)]
final class ShortLinksTest extends TestCase
{
    public function testRandomCodeShape(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->assertMatchesRegularExpression('#^s/[23456789abcdefghjkmnpqrstuvwxyz]{6}$#', ShortLinks::randomCode());
        }
    }

    public function testMergeAppendsAndOverrides(): void
    {
        $utm = ['utm_source' => 'flyer', 'utm_medium' => 'print', 'utm_campaign' => '', 'utm_term' => '', 'utm_content' => ''];
        $this->assertSame('/offers?utm_source=flyer&utm_medium=print', ShortLinks::merge('/offers', $utm));
        $this->assertSame('https://x.test/p?a=1&utm_source=flyer&utm_medium=print#top', ShortLinks::merge('https://x.test/p?utm_source=old&a=1#top', $utm));
        $this->assertSame('/offers', ShortLinks::merge('/offers', array_fill_keys(ShortLinks::UTM, '')));
    }

    public function testDomainIsNormalised(): void
    {
        $this->assertSame('go.example.com', ShortLinks::normalizeDomain(' GO.Example.com. ', 'https://example.com'));
        $this->assertSame('go.example.com', ShortLinks::normalizeDomain('go.example.com:443', 'https://example.com'));
        $this->assertSame('go.example.com:80', ShortLinks::normalizeDomain('go.example.com:80', 'https://example.com'));
        $this->assertSame('go.example.com', ShortLinks::normalizeDomain('go.example.com.:80', 'http://example.com'));
        $this->assertSame('127.0.0.1:8080', ShortLinks::normalizeDomain('127.0.0.1:8080', 'http://localhost:8080'));
        $this->assertSame('https://go.example.com', ShortLinks::normalizeDomain('https://go.example.com', 'https://example.com'), 'a URL is refused, not repaired');
    }

    public function testDomainFormatAndOwnHost(): void
    {
        foreach (['', 'go.example.com', 'www.example.com', 'xn--mller-kva.example', '192.0.2.7', 'go.test:8080'] as $fine) {
            $this->assertNull(ShortLinks::domainFormatError($fine, 'https://example.com'), $fine);
        }
        foreach (['https://go.example.com', 'go.example.com/x', 'go example.com', 'user@go.example.com', 'go.example.com?x', '::1', '[::1]', 'go_x.example.com',
            'go.example.com..', 'go.example.com:0', 'go.example.com:70000', str_repeat('a', 64) . '.example.com', str_repeat('abcdefgh.', 32) . 'com', 'müller.example'] as $bad) {
            $this->assertSame(ShortLinks::DOMAIN_FORMAT, ShortLinks::domainFormatError($bad, 'https://example.com'), $bad);
        }
        foreach (['example.com', 'example.com:8080'] as $own) {
            $this->assertSame('The short-link domain must differ from the site address.', ShortLinks::domainFormatError($own, 'https://Example.com.'), $own);
        }
        $this->assertNotNull(ShortLinks::domainFormatError('go.example.com', ''), 'without a site address there is nowhere to forward to');
    }

    public function testExpiryForms(): void
    {
        $this->assertSame('2027-03-31 23:59:00', ShortLinks::expiry('2027-03-31'));
        foreach (['2027-03-31 18:00', '2027-03-31 18:00:45', '2027-03-31T18:00', '2027-03-31T18:00:00'] as $value) {
            $this->assertSame('2027-03-31 18:00:00', ShortLinks::expiry($value), $value);
        }
        foreach (['2027-02-30', '2027-13-01', '2027-03-31 24:00', '2027-03-31 18:60', '2027-03-31 18:00+02:00', '2027-03-31T18:00Z', 'tomorrow', '31.03.2027', ''] as $value) {
            $this->assertNull(ShortLinks::expiry($value), $value);
        }
    }

    public function testTheLinkIsExpiredFromItsMomentOn(): void
    {
        $row = ['expires_at' => '2027-03-31 18:00:00'];
        $this->assertFalse(ShortLinks::isExpired($row, '2027-03-31 17:59:59'));
        $this->assertTrue(ShortLinks::isExpired($row, '2027-03-31 18:00:00'));
        $this->assertFalse(ShortLinks::isExpired(['expires_at' => null]));
        $this->assertTrue(ShortLinks::isExpired(['expires_at' => '2020-01-01 00:00:00']));
    }

    public function testThePublicDemoKeepsTheShortLinkDomain(): void
    {
        $this->assertTrue(\Talea\Core\Demo::blocksSetting('short_link_domain', 'text'));
    }
}
