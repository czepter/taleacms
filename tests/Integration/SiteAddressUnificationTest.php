<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\Migrator;
use Talea\Core\Sites;
use Talea\Core\SiteUrl;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * TALEA-210 integration tests: primary host name is the single source for changing the site address,
 * site_url is derived from it, server-locked TALEA_SITE_URL prevents changing site 1's primary host,
 * passkey fallback detection covers diverged hosts, and existing divergences are never silently overwritten.
 */
#[Group('integration')]
final class SiteAddressUnificationTest extends DatabaseTestCase
{
    public function testForHostPreservesSchemeAndPortAndFallsBackCleanly(): void
    {
        $db = $this->db();
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://old.example'], ['name']);
        $this->assertSame('https://new.example', SiteUrl::forHost($db, 1, 'New.Example'));

        $db->upsert('settings', ['name' => 'site_url', 'value' => 'http://127.0.0.1:8095'], ['name']);
        $this->assertSame('http://second.test:8095', SiteUrl::forHost($db, 1, 'second.test'));

        // Site 2 without its own site_url inherits scheme and non-default port from site 1
        $prefix2 = Sites::add($db, 'Second', 'second');
        $site2Id = (int) $db->value('SELECT site_id FROM {sites} WHERE prefix = ?', [$prefix2]);
        $this->assertSame('http://second.test:8095', SiteUrl::forHost($db, $site2Id, 'second.test'));

        // Neither site has a site_url -> defaults to https
        $db->delete('settings', ['name' => 'site_url']);
        $this->assertSame('https://fresh.example', SiteUrl::forHost($db, 1, 'fresh.example'));
    }

    public function testDomainOperationsSyncSiteUrlOnlyWhenPrimaryChanges(): void
    {
        $db = $this->db();
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://initial.example'], ['name']);

        // Adding the first domain makes it primary and derives site_url
        $this->assertNull(Sites::addDomain($db, 1, 'primary.example'));
        $this->assertSame('https://primary.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

        // Adding a secondary alias does NOT change site_url
        $this->assertNull(Sites::addDomain($db, 1, 'alias.example'));
        $this->assertSame('https://primary.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

        // Making the alias primary updates site_url
        $aliasId = (int) $db->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['alias.example']);
        $this->assertTrue(Sites::makePrimary($db, 1, $aliasId));
        $this->assertSame('https://alias.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

        // Removing a non-primary domain does NOT change site_url
        $this->assertNull(Sites::addDomain($db, 1, 'extra.example'));
        $extraId = (int) $db->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['extra.example']);
        $this->assertNull(Sites::removeDomain($db, 1, $extraId, 'alias.example'));
        $this->assertSame('https://alias.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

        // Removing the primary domain promotes the next domain and derives site_url from it
        $this->assertNull(Sites::removeDomain($db, 1, $aliasId, 'other.example'));
        $this->assertSame('primary.example', Sites::primaryDomainHost($db, 1));
        $this->assertSame('https://primary.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));
    }

    public function testSingleSitePrimaryHostUpdatesBothDomainAndSiteUrl(): void
    {
        $db = $this->db();
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://solo-old.example'], ['name']);

        // Single-site starts with empty site_domains
        $this->assertNull(Sites::primaryDomainHost($db, 1));
        $this->assertNull(Sites::setSinglePrimaryHost($db, 'Solo-New.Example'));
        $this->assertSame('solo-new.example', Sites::primaryDomainHost($db, 1));
        $this->assertSame('https://solo-new.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

        // Changing again updates the single primary row cleanly without accumulating stale hosts
        $this->assertNull(Sites::setSinglePrimaryHost($db, 'solo-third.example'));
        $this->assertSame('solo-third.example', Sites::primaryDomainHost($db, 1));
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {site_domains} WHERE site_id = 1 AND kind = 'domain'"));
        $this->assertSame('https://solo-third.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

        // Invalid host name is refused and leaves both untouched
        $this->assertNotNull(Sites::setSinglePrimaryHost($db, 'https://bad.example/path'));
        $this->assertSame('solo-third.example', Sites::primaryDomainHost($db, 1));
        $this->assertSame('https://solo-third.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));
    }

    public function testServerLockedSiteOneRefusesPrimaryHostChanges(): void
    {
        $db = $this->db();
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://locked.example'], ['name']);
        $this->assertNull(Sites::addDomain($db, 1, 'locked.example'));
        $this->assertNull(Sites::addDomain($db, 1, 'secondary.example'));
        $lockedId = (int) $db->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['locked.example']);
        $secondaryId = (int) $db->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['secondary.example']);

        putenv('TALEA_SITE_URL=https://locked.example');
        try {
            $this->assertFalse(Sites::makePrimary($db, 1, $secondaryId), 'locked site 1 cannot switch primary');
            $this->assertSame('locked.example', Sites::primaryDomainHost($db, 1));
            $this->assertSame('https://locked.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

            $this->assertStringContainsString('TALEA_SITE_URL', (string) Sites::removeDomain($db, 1, $lockedId, 'secondary.example'), 'locked primary cannot be removed');
            $this->assertStringContainsString('TALEA_SITE_URL', (string) Sites::setSinglePrimaryHost($db, 'other.example'), 'single-site locked primary cannot be changed');

            // Removing a non-primary alias on locked site 1 is still allowed
            $this->assertNull(Sites::removeDomain($db, 1, $secondaryId, 'locked.example'));
        } finally {
            putenv('TALEA_SITE_URL');
        }
    }

    public function testDivergenceIsDetectedAndNeverSilentlyOverwrittenByMigrationOrNonPrimaryActions(): void
    {
        $db = $this->db();
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://stored-url.example'], ['name']);
        $db->insert('site_domains', ['site_id' => 1, 'host' => 'domain-primary.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s')]);

        $div = SiteUrl::divergence($db, 1);
        $this->assertSame([
            'site_url' => 'https://stored-url.example',
            'site_url_host' => 'stored-url.example',
            'primary_host' => 'domain-primary.example',
        ], $div);

        // Adding and removing a secondary alias does not overwrite either diverged value
        $this->assertNull(Sites::addDomain($db, 1, 'extra-alias.example'));
        $extraId = (int) $db->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['extra-alias.example']);
        Sites::setRedirect($db, 1, $extraId, true);
        $this->assertNull(Sites::removeDomain($db, 1, $extraId, 'domain-primary.example'));

        $this->assertSame('https://stored-url.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));
        $this->assertSame('domain-primary.example', Sites::primaryDomainHost($db, 1));

        // Running migrations does not overwrite diverged values either
        $inTx = $db->pdo()->inTransaction();
        if ($inTx) {
            $db->pdo()->rollBack();
        }
        try {
            $direct = \Talea\Core\Db::fromConfig($this->dbConfig());
            $direct->upsert('settings', ['name' => 'site_url', 'value' => 'https://stored-url.example'], ['name']);
            $direct->delete('site_domains', ['site_id' => 1]);
            $direct->insert('site_domains', ['site_id' => 1, 'host' => 'domain-primary.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s')]);
            Migrator::migrate($this->dbConfig());
            $this->assertSame('https://stored-url.example', $direct->value("SELECT value FROM {settings} WHERE name = 'site_url'"));
            $this->assertSame('domain-primary.example', Sites::primaryDomainHost($direct, 1));
            $direct->delete('site_domains', ['site_id' => 1]);
            $direct->delete('settings', ['name' => 'site_url']);
        } finally {
            if ($inTx) {
                $db->pdo()->beginTransaction();
            }
        }
    }

    public function testPasskeyFallbacksForHostsCountsAcrossDivergedHosts(): void
    {
        $db = $this->db();
        $u1 = $db->insert('users', ['username' => 'pk1', 'password' => 'x', 'email' => 'pk1@example.test', 'admin' => 2]);
        $u2 = $db->insert('users', ['username' => 'pk2', 'password' => 'x', 'email' => 'pk2@example.test', 'admin' => 2]);
        $u3 = $db->insert('users', ['username' => 'pk3', 'password' => 'x', 'email' => 'pk3@example.test', 'admin' => 2]);

        $addKey = static fn (int $uid, string $id, string $rpId) => $db->insert('user_passkeys', [
            'user_id' => $uid, 'name' => $id, 'credential_hash' => hash('sha256', $id), 'credential_id' => $id,
            'public_key' => 'pem', 'alg' => -7, 'rp_id' => $rpId, 'sign_count' => 0, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $addKey($u1, 'c1', 'domain-primary.example');
        $addKey($u2, 'c2', 'stored-url.example');
        $addKey($u3, 'c3', 'stored-url.example');
        $addKey($u3, 'c4', 'target.example');

        // Moving to target.example affects u1 (primary) and u2 (stored url), NOT u3 (already has target.example)
        $this->assertSame(2, SiteUrl::passkeyFallbacksForHosts($db, ['domain-primary.example', 'stored-url.example'], 'target.example'));
        // Aligning site_url to domain-primary.example affects u2 and u3 (both only on stored-url.example, not on domain-primary.example)
        $this->assertSame(2, SiteUrl::passkeyFallbacksForHosts($db, ['domain-primary.example', 'stored-url.example'], 'domain-primary.example'));
    }
}
