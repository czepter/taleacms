<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\Domains;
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
        $db->delete('settings', ['name' => 'site_url']);

        // Adding the first verified domain when site_url is empty makes it primary and derives site_url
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

        // Removing the primary domain promotes the next verified domain and derives site_url from it
        $this->assertNull(Sites::removeDomain($db, 1, $aliasId, 'other.example'));
        $this->assertSame('primary.example', Sites::primaryDomainHost($db, 1));
        $this->assertSame('https://primary.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));
    }

    public function testAddDomainNeverOverwritesExistingSiteUrlAndNeverSyncsUnverifiedHost(): void
    {
        $db = $this->db();

        // Site 1 has an existing non-empty site_url and no domains yet: adding a verified first host must NOT overwrite site_url
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://existing.example'], ['name']);
        $this->assertNull(Sites::addDomain($db, 1, 'new-first.example'));
        $this->assertSame('new-first.example', Sites::primaryDomainHost($db, 1));
        $this->assertSame('https://existing.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"), 'adding first verified domain never overwrites non-empty site_url');
        $this->assertSame([
            'site_url' => 'https://existing.example',
            'site_url_host' => 'existing.example',
            'primary_host' => 'new-first.example',
            'primary_verified' => true,
        ], SiteUrl::divergence($db, 1));

        // Explicit makePrimary updates site_url to the verified primary host
        $firstId = (int) $db->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['new-first.example']);
        $this->assertTrue(Sites::makePrimary($db, 1, $firstId));
        $this->assertSame('https://new-first.example', $db->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

        // Empty site_url + unverified host must NOT set site_url, and makePrimary / syncForSite must refuse unverified hosts
        $db->delete('site_domains', ['site_id' => 1]);
        $db->delete('settings', ['name' => 'site_url']);
        $this->assertNull(Sites::addDomain($db, 1, 'unverified.example', verify: true));
        $this->assertSame('', (string) ($db->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''), 'unverified first host must not set empty site_url');

        $unvId = (int) $db->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['unverified.example']);
        $this->assertFalse(Sites::makePrimary($db, 1, $unvId), 'makePrimary refuses unverified host');
        $this->assertFalse(SiteUrl::syncForSite($db, 1, 'unverified.example'), 'syncForSite refuses unverified host');
        $this->assertSame('', (string) ($db->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''));
    }

    public function testVerificationProvisionAndRemovalRespectNonEmptyAndUnverifiedRules(): void
    {
        $db = $this->db();
        $inTx = $db->pdo()->inTransaction();
        if ($inTx) {
            $db->pdo()->rollBack();
        }
        $createdPrefix = '';
        try {
            $direct = \Talea\Core\Db::fromConfig($this->dbConfig());
            $direct->delete('site_domains', ['site_id' => 1]);

            // 1. Provisioning with an unverified primary host must leave site_url empty; verifying it then fills empty site_url
            $createdPrefix = Sites::add($direct, 'Provisioned Unverified', 'prov-unv');
            Migrator::migrate($this->dbConfig());
            $siteRow = (array) $direct->one('SELECT * FROM {sites} WHERE prefix = ?', [$createdPrefix]);
            $siteId = (int) $siteRow['site_id'];
            $this->assertNull(Sites::addDomain($direct, $siteId, 'prov-unverified.example', verify: true));
            Sites::provision($direct, $siteRow);
            $siteDb = $direct->forSite($createdPrefix);
            $this->assertSame('', (string) ($siteDb->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''), 'provision must not derive site_url from unverified primary host');

            $provDomId = (int) $direct->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['prov-unverified.example']);
            $this->assertNull(Domains::markVerified($direct, $siteId, $provDomId));
            $this->assertSame('https://prov-unverified.example', (string) $siteDb->value("SELECT value FROM {settings} WHERE name = 'site_url'"), 'verifying primary host fills empty site_url');

            // 2. Verifying a primary host on Site 1 with existing non-empty site_url MUST NOT overwrite site_url
            $direct->upsert('settings', ['name' => 'site_url', 'value' => 'https://keep-existing.example'], ['name']);
            $this->assertNull(Sites::addDomain($direct, 1, 'pending-site1.example', verify: true));
            $this->assertSame('https://keep-existing.example', (string) $direct->value("SELECT value FROM {settings} WHERE name = 'site_url'"));
            $this->assertFalse(SiteUrl::divergence($direct, 1)['primary_verified'] ?? true);

            $pendingRow = (array) $direct->one('SELECT * FROM {site_domains} WHERE host = ?', ['pending-site1.example']);
            $prevTxt = Domains::$txt;
            $prevFetch = Domains::$fetch;
            Domains::$fetch = static fn (array $target): ?string => null;
            Domains::$txt = static fn (string $name): array => [Domains::txtValue((string) $pendingRow['token'])];
            try {
                $this->assertNull(Domains::check($direct, $pendingRow));
            } finally {
                Domains::$txt = $prevTxt;
                Domains::$fetch = $prevFetch;
            }
            $this->assertSame('https://keep-existing.example', (string) $direct->value("SELECT value FROM {settings} WHERE name = 'site_url'"), 'Domains::check must never overwrite non-empty site_url');
            $this->assertTrue(SiteUrl::divergence($direct, 1)['primary_verified'] ?? false);

            // 3. Removing primary when remaining host is unverified must NOT set site_url to the unverified host
            $direct->delete('site_domains', ['site_id' => 1]);
            $direct->upsert('settings', ['name' => 'site_url', 'value' => 'https://verified-a.example'], ['name']);
            $this->assertNull(Sites::addDomain($direct, 1, 'verified-a.example'));
            $this->assertNull(Sites::addDomain($direct, 1, 'only-unverified.example', verify: true));
            $verAId = (int) $direct->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['verified-a.example']);
            $this->assertNull(Sites::removeDomain($direct, 1, $verAId, 'other.example'));
            $this->assertSame('https://verified-a.example', (string) $direct->value("SELECT value FROM {settings} WHERE name = 'site_url'"), 'removeDomain must not set site_url to unverified next host');

            // 4. Removing primary prefers a verified remaining host over an older unverified one
            $direct->delete('site_domains', ['site_id' => 1]);
            $direct->upsert('settings', ['name' => 'site_url', 'value' => 'https://ver-primary.example'], ['name']);
            $this->assertNull(Sites::addDomain($direct, 1, 'ver-primary.example'));
            $this->assertNull(Sites::addDomain($direct, 1, 'older-unverified.example', verify: true));
            $this->assertNull(Sites::addDomain($direct, 1, 'newer-verified.example'));
            $verPrimaryId = (int) $direct->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['ver-primary.example']);
            $this->assertNull(Sites::removeDomain($direct, 1, $verPrimaryId, 'other.example'));
            $this->assertSame('newer-verified.example', Sites::primaryDomainHost($direct, 1));
            $this->assertSame('https://newer-verified.example', (string) $direct->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

            // 5. Removing primary on a diverged site must NOT silently overwrite the diverged site_url
            $direct->upsert('settings', ['name' => 'site_url', 'value' => 'https://diverged-keep.example'], ['name']);
            $this->assertNull(Sites::addDomain($direct, 1, 'another-verified.example'));
            $newerId = (int) $direct->value('SELECT domain_id FROM {site_domains} WHERE host = ?', ['newer-verified.example']);
            $this->assertNull(Sites::removeDomain($direct, 1, $newerId, 'other.example'));
            $this->assertSame('another-verified.example', Sites::primaryDomainHost($direct, 1));
            $this->assertSame('https://diverged-keep.example', (string) $direct->value("SELECT value FROM {settings} WHERE name = 'site_url'"), 'removeDomain must not silently overwrite diverged site_url');

            // Clean up
            Sites::dropTables($direct, $createdPrefix);
            $direct->delete('site_domains', ['site_id' => $siteId]);
            $direct->delete('sites', ['site_id' => $siteId]);
            $direct->delete('site_domains', ['site_id' => 1]);
            $direct->delete('settings', ['name' => 'site_url']);
        } finally {
            if ($createdPrefix !== '') {
                try {
                    $cleanup = \Talea\Core\Db::fromConfig($this->dbConfig());
                    if ($cleanup->value('SELECT 1 FROM {sites} WHERE prefix = ?', [$createdPrefix]) !== null) {
                        Sites::dropTables($cleanup, $createdPrefix);
                        $cleanup->delete('sites', ['prefix' => $createdPrefix]);
                    }
                } catch (\Throwable) {
                }
            }
            if ($inTx) {
                $db->pdo()->beginTransaction();
            }
        }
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
            'primary_verified' => true,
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

    public function testSetSinglePrimaryHostNeverVerifiesHostHeldVerifiedByAnotherOwnerOrSite(): void
    {
        $db = $this->db();
        $inTx = $db->pdo()->inTransaction();
        if ($inTx) {
            $db->pdo()->rollBack();
        }
        $owner2Prefix = '';
        $site2Prefix = '';
        try {
            $direct = \Talea\Core\Db::fromConfig($this->dbConfig());
            $direct->delete('site_domains', ['site_id' => 1]);
            $direct->upsert('settings', ['name' => 'site_url', 'value' => 'https://owner1-initial.example'], ['name']);
            $this->assertNull(Sites::setSinglePrimaryHost($direct, 'owner1-initial.example'));

            // Provision a second owner (`tlb_`) holding `claimed-by-owner2.example` verified and `unproven-by-owner2.example` unverified
            putenv('TALEA_MULTISITE=1');
            putenv('TALEA_OWNERS=1');
            $owner2Prefix = \Talea\Core\Owners::add($direct, 'Second Owner', 'organisation', 'o2@example.test');
            \Talea\Core\Owners::provisionPending($direct, $this->dbConfig());
            $owner2Db = $direct->forOwner($owner2Prefix);
            $owner2Db->insert('site_domains', ['site_id' => 1, 'host' => 'claimed-by-owner2.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s'), 'token' => null]);
            $owner2Db->insert('site_domains', ['site_id' => 1, 'host' => 'unproven-by-owner2.example', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => null, 'token' => Domains::newToken()]);

            // Also add an UNVERIFIED row for `claimed-by-owner2.example` and `unproven-by-owner2.example` on Owner 1's site 1
            $direct->insert('site_domains', ['site_id' => 1, 'host' => 'claimed-by-owner2.example', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => null, 'token' => Domains::newToken()]);
            $direct->insert('site_domains', ['site_id' => 1, 'host' => 'unproven-by-owner2.example', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => null, 'token' => Domains::newToken()]);

            // Also create a second site on Owner 1 holding `claimed-by-site2.example` verified
            $site2Prefix = Sites::add($direct, 'Owner1 Site2', 'o1-s2');
            $site2Id = (int) $direct->value('SELECT site_id FROM {sites} WHERE prefix = ?', [$site2Prefix]);
            $direct->insert('site_domains', ['site_id' => $site2Id, 'host' => 'claimed-by-site2.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s'), 'token' => null]);

            // 1. With TALEA_MULTISITE=1 & TALEA_OWNERS=1: setSinglePrimaryHost must refuse verifying `claimed-by-owner2.example`
            $this->assertSame('This host name is already used by a site.', Sites::setSinglePrimaryHost($direct, 'claimed-by-owner2.example'));
            $this->assertNull($direct->value('SELECT verified_at FROM {site_domains} WHERE site_id = 1 AND host = ?', ['claimed-by-owner2.example']), 'existing unverified row must stay unverified');
            $this->assertSame('owner1-initial.example', Sites::primaryDomainHost($direct, 1));
            $this->assertSame('https://owner1-initial.example', (string) $direct->value("SELECT value FROM {settings} WHERE name = 'site_url'"));

            // 2. With TALEA_MULTISITE off (single-site mode, as Settings::actionPrimaryHost runs): must STILL refuse `claimed-by-owner2.example` and `claimed-by-site2.example`
            putenv('TALEA_OWNERS');
            putenv('TALEA_MULTISITE');
            $this->assertSame('This host name is already used by a site.', Sites::setSinglePrimaryHost($direct, 'claimed-by-owner2.example'));
            $this->assertNull($direct->value('SELECT verified_at FROM {site_domains} WHERE site_id = 1 AND host = ?', ['claimed-by-owner2.example']));
            $this->assertSame('This host name is already used by a site.', Sites::setSinglePrimaryHost($direct, 'claimed-by-site2.example'));
            $this->assertSame('owner1-initial.example', Sites::primaryDomainHost($direct, 1));

            // 3. Verifying `unproven-by-owner2.example` (which Owner 2 only holds UNVERIFIED) succeeds and drops Owner 2's unverified claim
            $this->assertNull(Sites::setSinglePrimaryHost($direct, 'unproven-by-owner2.example'));
            $this->assertNotNull($direct->value('SELECT verified_at FROM {site_domains} WHERE site_id = 1 AND host = ?', ['unproven-by-owner2.example']));
            $this->assertSame('unproven-by-owner2.example', Sites::primaryDomainHost($direct, 1));
            $this->assertNull($owner2Db->value('SELECT 1 FROM {site_domains} WHERE host = ?', ['unproven-by-owner2.example']), 'competing unverified claim in other owner is dropped');
        } finally {
            putenv('TALEA_OWNERS');
            putenv('TALEA_MULTISITE');
            try {
                $cleanup = \Talea\Core\Db::fromConfig($this->dbConfig());
                if ($owner2Prefix !== '') {
                    $tables = array_values(array_filter($cleanup->dialect()->dumpTables($cleanup->pdo(), $owner2Prefix), static fn (string $t): bool => str_starts_with($t, $owner2Prefix)));
                    foreach ($cleanup->dialect()->dropTablesSql($tables) as $sql) {
                        $cleanup->run($sql);
                    }
                    if ($cleanup->tableExists('owners')) {
                        $cleanup->delete('owners', ['prefix' => $owner2Prefix]);
                    }
                }
                if ($site2Prefix !== '') {
                    $cleanup->delete('site_domains', ['host' => 'claimed-by-site2.example']);
                    $cleanup->delete('sites', ['prefix' => $site2Prefix]);
                }
                $cleanup->delete('site_domains', ['site_id' => 1]);
                $cleanup->delete('settings', ['name' => 'site_url']);
            } catch (\Throwable) {
            }
            if ($inTx) {
                $db->pdo()->beginTransaction();
            }
        }
    }
}
