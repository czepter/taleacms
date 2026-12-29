<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Core\Db;
use Talea\Core\SiteUrl;

/** TALEA-210: SiteUrl validation, host extraction and per-site server lock rules. */
#[CoversClass(SiteUrl::class)]
final class SiteUrlTest extends TestCase
{
    public function testIsValidAcceptsSchemeHostAndOptionalPortOnly(): void
    {
        foreach (['https://example.com', 'http://localhost', 'http://127.0.0.1:8080', 'https://sub.domain.example:8443'] as $good) {
            $this->assertTrue(SiteUrl::isValid($good), $good);
        }
        foreach (['', 'example.com', 'ftp://example.com', 'https://example.com/path', 'https://example.com?x=1', 'https://user@example.com', 'https://bad host'] as $bad) {
            $this->assertFalse(SiteUrl::isValid($bad), $bad);
        }
    }

    public function testHostOfExtractsLowercaseHostWithoutPort(): void
    {
        $this->assertSame('www.example.com', SiteUrl::hostOf('https://WWW.Example.COM:443/'));
        $this->assertSame('127.0.0.1', SiteUrl::hostOf('http://127.0.0.1:8095'));
        $this->assertSame('', SiteUrl::hostOf(''));
        $this->assertSame('', SiteUrl::hostOf('not-a-url'));
    }

    public function testLockedForSiteGuardsOwnerOneSiteOneFromAnySiteContext(): void
    {
        putenv('TALEA_SITE_URL=https://locked.example');
        try {
            $site1Db = new Db('mysql:host=x', '', '', 'tl_', 'tl_', 'tl_');
            $site2Db = new Db('mysql:host=x', '', '', 'tl2_', 'tl_', 'tl_');
            $owner2Db = new Db('mysql:host=x', '', '', 'tlb_', 'tlb_', 'tl_');

            $this->assertTrue(SiteUrl::lockedForSite($site1Db, 1));
            $this->assertTrue(SiteUrl::lockedForSite($site2Db, 1), 'site 1 stays locked even when managed from site 2');
            $this->assertFalse(SiteUrl::lockedForSite($site1Db, 2), 'site 2 is never locked by TALEA_SITE_URL');
            $this->assertFalse(SiteUrl::lockedForSite($site2Db, 2));
            $this->assertFalse(SiteUrl::lockedForSite($owner2Db, 1), 'another owner is never locked by install TALEA_SITE_URL');
        } finally {
            putenv('TALEA_SITE_URL');
        }
        $this->assertFalse(SiteUrl::lockedForSite(new Db('mysql:host=x', '', '', 'tl_'), 1), 'unlocked when TALEA_SITE_URL is unset');
    }
}
