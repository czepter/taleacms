<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\Migrator;
use Talea\Core\Sites;
use Talea\Core\SiteUrl;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Integration tests for hardened handoff tokens (browser flow binding, target-host binding, proof user binding,
 * passkey fallback counting and idempotent migration across MySQL, PostgreSQL and SQLite).
 */
#[Group('integration')]
final class CentralAuthHandoffTest extends DatabaseTestCase
{
    private int $secondId = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->db();
        $prefix = Sites::add($db, 'Second', 'second');
        $this->secondId = (int) $db->value('SELECT site_id FROM {sites} WHERE prefix = ?', [$prefix]);
        $db->update('sites', ['ready_at' => date('Y-m-d H:i:s'), 'status' => 'live'], ['site_id' => $this->secondId]);
        $db->insert('site_domains', ['site_id' => 1, 'host' => 'primary.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s')]);
        $db->insert('site_domains', ['site_id' => $this->secondId, 'host' => 'second.example', 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s')]);
        $db->insert('site_domains', ['site_id' => $this->secondId, 'host' => 'unverified.example', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => null]);
    }

    public function testEveryHandoffTokenRequiresBrowserBindingAndConfirmedTargetHost(): void
    {
        $db = $this->db();
        $user = $db->insert('users', ['username' => 'alice', 'password' => 'x', 'email' => 'alice@example.test', 'admin' => 2]);
        $flowSecret = bin2hex(random_bytes(32));
        $wrongSecret = bin2hex(random_bytes(32));

        // missing flow_hash is refused
        try {
            Sites::handoffToken($db, $user, $this->secondId, 'second.example', '', '198.51.100.9');
            $this->fail('empty flow_hash must throw');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // unverified or foreign target host is refused
        foreach (['unverified.example', 'evil.example', 'primary.example'] as $badHost) {
            try {
                Sites::handoffToken($db, $user, $this->secondId, $badHost, Sites::flowHash($flowSecret), '198.51.100.9');
                $this->fail('unconfirmed host must throw: ' . $badHost);
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $token = Sites::handoffToken($db, $user, $this->secondId, 'second.example', Sites::flowHash($flowSecret), '198.51.100.9', 'login', null, 'passkey', 'action=oauth');

        // same network/IP but wrong browser flow cookie: refused and token untouched (defeats login CSRF)
        $this->assertNull(Sites::claimHandoff($db, $token, $this->secondId, 'second.example', $wrongSecret, '198.51.100.9'));
        $this->assertNull(Sites::claimHandoff($db, $token, $this->secondId, 'second.example', '', '198.51.100.9'));
        $this->assertNull(Sites::claimHandoff($db, $token, $this->secondId, 'primary.example', $flowSecret, '198.51.100.9'), 'bound to target host');
        $this->assertNull($db->value('SELECT used_at FROM {handoff_tokens} WHERE token_hash = ?', [hash('sha256', $token)]));

        // matching browser flow cookie, confirmed host, site and network: claimed once
        $claimed = Sites::claimHandoff($db, $token, $this->secondId, 'second.example', $flowSecret, '198.51.100.9');
        $this->assertSame(['user_id' => $user, 'purpose' => 'login', 'remember' => null, 'proof_kind' => 'passkey', 'landing' => 'action=oauth', 'context' => null], $claimed);
        $this->assertNull(Sites::claimHandoff($db, $token, $this->secondId, 'second.example', $flowSecret, '198.51.100.9'), 'single use');
    }

    public function testCeremonyTokensAreBrowserNetworkBoundSingleUseAndCannotSignIn(): void
    {
        $db = $this->db();
        // Site-2-only editor (no Site 1 access!) must still be able to run passkey_setup and proof_start on Site 1
        $ed2 = $db->insert('users', ['username' => 'ed2_int', 'password' => 'x', 'email' => 'ed2_int@example.test', 'admin' => 1, 'sites_limited' => true]);
        $db->insert('user_sites', ['user_id' => $ed2, 'site_id' => $this->secondId]);
        $secondPublicId = (string) $db->value('SELECT public_id FROM {sites} WHERE site_id = ?', [$this->secondId]);

        $flowSecret = bin2hex(random_bytes(32));
        $wrongSecret = bin2hex(random_bytes(32));
        $token = Sites::handoffToken($db, $ed2, 1, 'primary.example', Sites::flowHash($flowSecret), '198.51.100.9', 'passkey_setup', null, null, null, [
            'origin_site_id' => $this->secondId,
            'origin_public_id' => $secondPublicId,
            'origin_host' => 'second.example',
            'device_name' => 'YubiKey',
        ]);

        // Wrong browser, wrong network, wrong host or wrong purpose are all refused
        $this->assertNull(Sites::pendingCeremonyHandoff($db, $token, 'primary.example', $wrongSecret, '198.51.100.9', 'passkey_setup'));
        $this->assertNull(Sites::pendingCeremonyHandoff($db, $token, 'primary.example', $flowSecret, '203.0.113.7', 'passkey_setup'));
        $this->assertNull(Sites::pendingCeremonyHandoff($db, $token, 'second.example', $flowSecret, '198.51.100.9', 'passkey_setup'));
        $this->assertNull(Sites::pendingCeremonyHandoff($db, $token, 'primary.example', $flowSecret, '198.51.100.9', 'proof_start'));

        // Cannot be redeemed on /admin/handoff to sign in on Site 1!
        $this->assertFalse(Sites::handoffPending($db, $token, 1, 'primary.example', ['login', 'switch', 'proof']));
        $this->assertNull(Sites::claimHandoff($db, $token, 1, 'primary.example', $flowSecret, '198.51.100.9'));

        // Valid pending check, then atomic single-use claim for passkey_setup
        $pending = Sites::pendingCeremonyHandoff($db, $token, 'primary.example', $flowSecret, '198.51.100.9', 'passkey_setup');
        $this->assertNotNull($pending);
        $this->assertSame('YubiKey', $pending['context']['device_name']);
        $claimed = Sites::claimHandoff($db, $token, 1, 'primary.example', $flowSecret, '198.51.100.9', null, ['passkey_setup']);
        $this->assertSame('passkey_setup', $claimed['purpose'] ?? null);
        // Second use is refused
        $this->assertNull(Sites::claimHandoff($db, $token, 1, 'primary.example', $flowSecret, '198.51.100.9', null, ['passkey_setup']));
        $this->assertNull(Sites::pendingCeremonyHandoff($db, $token, 'primary.example', $flowSecret, '198.51.100.9', 'passkey_setup'));
    }

    public function testProofTokenCanOnlyBeClaimedByTheExactSameSignedInUser(): void
    {
        $db = $this->db();
        $alice = $db->insert('users', ['username' => 'alice', 'password' => 'x', 'email' => 'alice@example.test', 'admin' => 2]);
        $bob = $db->insert('users', ['username' => 'bob', 'password' => 'x', 'email' => 'bob@example.test', 'admin' => 2]);
        $flowSecret = bin2hex(random_bytes(32));
        $token = Sites::handoffToken($db, $alice, $this->secondId, 'second.example', Sites::flowHash($flowSecret), '198.51.100.9', 'proof', null, 'passkey');

        // unauthenticated (null) and another user (bob) are both refused and do not consume the proof token
        $this->assertNull(Sites::claimHandoff($db, $token, $this->secondId, 'second.example', $flowSecret, '198.51.100.9', null));
        $this->assertNull(Sites::claimHandoff($db, $token, $this->secondId, 'second.example', $flowSecret, '198.51.100.9', $bob));
        $this->assertNull($db->value('SELECT used_at FROM {handoff_tokens} WHERE token_hash = ?', [hash('sha256', $token)]));

        // exact same signed-in user succeeds once
        $claimed = Sites::claimHandoff($db, $token, $this->secondId, 'second.example', $flowSecret, '198.51.100.9', $alice);
        $this->assertSame($alice, $claimed['user_id'] ?? null);
        $this->assertSame('proof', $claimed['purpose'] ?? null);
        $this->assertSame('passkey', $claimed['proof_kind'] ?? null);
        $this->assertNull(Sites::claimHandoff($db, $token, $this->secondId, 'second.example', $flowSecret, '198.51.100.9', $alice), 'single use');
    }

    public function testHardenHandoffTokensMigrationIsIdempotent(): void
    {
        $db = $this->db();
        $columns = $db->columns('handoff_tokens');
        foreach (['target_host', 'flow_hash', 'purpose', 'proof_kind', 'landing', 'context'] as $col) {
            $this->assertContains($col, $columns);
        }
        // release DatabaseTestCase's test transaction so SQLite does not lock while Migrator runs on its own connection
        $inTx = $db->pdo()->inTransaction();
        if ($inTx) {
            $db->pdo()->rollBack();
        }
        try {
            $direct = \Talea\Core\Db::fromConfig($this->dbConfig());
            $direct->run("DELETE FROM {migrations} WHERE version = '20261229100000'");
            Migrator::migrate($this->dbConfig());
            $this->assertSame(1, (int) $direct->value("SELECT COUNT(*) FROM {migrations} WHERE version = '20261229100000'"));
        } finally {
            if ($inTx) {
                $db->pdo()->beginTransaction();
            }
        }
    }

    public function testPasskeyFallbacksForHostCountsAffectedAccounts(): void
    {
        $db = $this->db();
        $u1 = $db->insert('users', ['username' => 'u1', 'password' => 'x', 'email' => 'u1@example.test', 'admin' => 2]);
        $u2 = $db->insert('users', ['username' => 'u2', 'password' => 'x', 'email' => 'u2@example.test', 'admin' => 2]);
        $db->insert('user_passkeys', ['user_id' => $u1, 'name' => 'k1', 'credential_hash' => hash('sha256', 'k1'), 'credential_id' => 'k1', 'public_key' => 'pem', 'alg' => -7, 'rp_id' => 'primary.example', 'sign_count' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        $db->insert('user_passkeys', ['user_id' => $u2, 'name' => 'k2', 'credential_hash' => hash('sha256', 'k2'), 'credential_id' => 'k2', 'public_key' => 'pem', 'alg' => -7, 'rp_id' => 'primary.example', 'sign_count' => 0, 'created_at' => date('Y-m-d H:i:s')]);
        $db->insert('user_passkeys', ['user_id' => $u2, 'name' => 'k3', 'credential_hash' => hash('sha256', 'k3'), 'credential_id' => 'k3', 'public_key' => 'pem', 'alg' => -7, 'rp_id' => 'new-primary.example', 'sign_count' => 0, 'created_at' => date('Y-m-d H:i:s')]);

        $this->assertSame(1, SiteUrl::passkeyFallbacksForHost($db, 'primary.example', 'new-primary.example'));
        $this->assertSame(2, SiteUrl::passkeyFallbacksForHost($db, 'primary.example', ''));
        $this->assertSame(0, SiteUrl::passkeyFallbacksForHost($db, 'primary.example', 'primary.example'));
    }
}
