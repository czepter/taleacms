<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Talea\Core\ClaudeConnection;
use Talea\Core\Db;
use Talea\Front\OAuth;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies per-connection advisory locking between My account site-selection updates and OAuth token refresh
 * across MySQL, PostgreSQL and SQLite: a saved restriction is never overwritten by a concurrent refresh.
 */
#[Group('integration')]
#[CoversClass(ClaudeConnection::class)]
#[CoversClass(OAuth::class)]
final class ConnectionSiteSelectionConcurrencyTest extends DatabaseTestCase
{
    public function testConcurrentRefreshWaitsForSiteRestrictionAndKeepsNewSelection(): void
    {
        $db = $this->db();
        if ($db->pdo()->inTransaction()) {
            $db->pdo()->rollBack(); // separate process must observe committed rows
        }

        $clientId = bin2hex(random_bytes(16));
        $refreshPlain = 'talea_or_' . bin2hex(random_bytes(24));
        $accessPlain = 'talea_oa_' . bin2hex(random_bytes(24));
        $now = date('Y-m-d H:i:s');
        $userId = $db->insert('users', ['username' => 'raceuser_' . substr($clientId, 0, 8), 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT), 'email' => 'race@example.test', 'admin' => 2]);
        $db->insert('oauth_clients', ['client_id' => $clientId, 'secret_hash' => '', 'name' => 'RaceApp', 'redirect_uris' => '["http://localhost/cb"]', 'created_at' => $now]);
        $db->upsert('settings', ['name' => 'ext_claude', 'value' => '1'], ['name']);
        $db->insert('api_tokens', [
            'user_id' => $userId, 'name' => 'RaceApp', 'client_id' => $clientId, 'kind' => 'access', 'access' => 'full',
            'tool_set' => 'all', 'allowed_sites' => '[1,2]', 'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'token_hash' => hash('sha256', $accessPlain), 'created_at' => $now,
        ]);
        $db->insert('api_tokens', [
            'user_id' => $userId, 'name' => 'RaceApp', 'client_id' => $clientId, 'kind' => 'refresh', 'access' => 'full',
            'tool_set' => 'all', 'allowed_sites' => '[1,2]', 'expires_at' => date('Y-m-d H:i:s', time() + 86400),
            'token_hash' => hash('sha256', $refreshPlain), 'created_at' => $now,
        ]);

        $lockName = $db->ownerPrefix . 'oauth-conn-' . $userId . '-' . $clientId;
        $configJson = (string) json_encode(['db' => $this->dbConfig()], JSON_THROW_ON_ERROR);
        $childCode = <<<'PHP'
require $argv[1] . '/system/bootstrap.php';
$config = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
$_SERVER = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/oauth/token', 'HTTP_HOST' => 'localhost', 'HTTPS' => 'on', 'REMOTE_ADDR' => '127.0.0.1'];
$_POST = ['grant_type' => 'refresh_token', 'client_id' => $argv[3], 'refresh_token' => $argv[4]];
$_GET = [];
$app = new Talea\Core\App($config, Talea\Core\Request::fromGlobals());
$resp = (new Talea\Front\OAuth($app))->handle('/oauth/token');
echo json_encode(['status' => $resp?->status, 'body' => $resp?->body]);
PHP;

        try {
            // 1. Hold the per-connection lock (simulating My account updating allowed_sites mid-request)
            $this->assertTrue($db->lock($lockName, 5));
            try {
                // Spawn real concurrent PHP process performing POST /oauth/token (refresh_token)
                $proc = proc_open(
                    [PHP_BINARY, '-r', $childCode, '--', TALEA_ROOT, $configJson, $clientId, $refreshPlain],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                $this->assertIsResource($proc);

                // Give the refresh child time to perform its initial SELECT (reading old state) and block on the lock
                usleep(350_000);
                $statusBefore = proc_get_status($proc);
                if (!$statusBefore['running']) {
                    $this->fail('refresh process did not wait for connection lock; stderr=' . (string) stream_get_contents($pipes[2]) . ' stdout=' . (string) stream_get_contents($pipes[1]));
                }

                // Now My account restricts the connection from [1, 2] to [1] and commits before unlocking
                $db->transaction(static function (Db $tx) use ($clientId, $userId): void {
                    $tx->run("UPDATE {api_tokens} SET allowed_sites = '[1]' WHERE client_id = ? AND user_id = ? AND kind <> 'token'", [$clientId, $userId]);
                });
            } finally {
                $db->unlock($lockName);
            }

            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);

            $this->assertSame(0, $exit, 'child refresh exited cleanly: ' . $stderr);
            $res = json_decode($stdout, true);
            $this->assertSame(200, $res['status'] ?? null, 'refresh succeeded after lock release: ' . $stdout);
            $body = json_decode((string) ($res['body'] ?? ''), true);
            $newAccess = (string) ($body['access_token'] ?? '');
            $newRefresh = (string) ($body['refresh_token'] ?? '');
            $this->assertNotSame('', $newAccess);
            $this->assertNotSame('', $newRefresh);

            // Both the newly minted access token and newly minted refresh token MUST carry the new [1] restriction!
            $this->assertSame('[1]', $db->value('SELECT allowed_sites FROM {api_tokens} WHERE token_hash = ?', [hash('sha256', $newAccess)]), 'new access token kept restriction');
            $this->assertSame('[1]', $db->value('SELECT allowed_sites FROM {api_tokens} WHERE token_hash = ?', [hash('sha256', $newRefresh)]), 'new refresh token kept restriction');
            $all = array_unique(array_column($db->all('SELECT allowed_sites FROM {api_tokens} WHERE client_id = ? AND user_id = ?', [$clientId, $userId]), 'allowed_sites'));
            $this->assertSame(['[1]'], array_values($all), 'no row reverted to [1,2]');
        } finally {
            $db->delete('api_tokens', ['client_id' => $clientId]);
            $db->delete('oauth_codes', ['client_id' => $clientId]);
            $db->delete('oauth_clients', ['client_id' => $clientId]);
            $db->delete('users', ['user_id' => $userId]);
        }
    }

    public function testBusyConnectionLockFailsClosedWithoutRunningCallback(): void
    {
        $db = $this->db();
        if ($db->pdo()->inTransaction()) {
            $db->pdo()->rollBack();
        }
        $second = Db::fromConfig($this->dbConfig());
        $clientId = bin2hex(random_bytes(16));
        $lockName = $db->ownerPrefix . 'oauth-conn-999999-' . $clientId;

        $this->assertTrue($db->lock($lockName, 5));
        $ran = false;
        try {
            $result = ClaudeConnection::withConnectionLock(
                $second,
                999999,
                $clientId,
                static function () use (&$ran): string {
                    $ran = true;

                    return 'ran';
                },
                static fn (): string => 'busy',
                timeout: 0,
            );
            $this->assertFalse($ran, 'callback must not run when lock is held');
            $this->assertSame('busy', $result);
        } finally {
            $db->unlock($lockName);
        }
    }

    public function testSiteRestrictionWaitsForInFlightRefreshAndUpdatesNewlyMintedTokens(): void
    {
        $db = $this->db();
        if ($db->pdo()->inTransaction()) {
            $db->pdo()->rollBack();
        }

        $clientId = bin2hex(random_bytes(16));
        $refreshPlain = 'talea_or_' . bin2hex(random_bytes(24));
        $now = date('Y-m-d H:i:s');
        $userId = $db->insert('users', ['username' => 'revrace_' . substr($clientId, 0, 8), 'password' => password_hash('SecretPass123!', PASSWORD_DEFAULT), 'email' => 'revrace@example.test', 'admin' => 2]);
        $db->insert('oauth_clients', ['client_id' => $clientId, 'secret_hash' => '', 'name' => 'RevRaceApp', 'redirect_uris' => '["http://localhost/cb"]', 'created_at' => $now]);
        $db->insert('api_tokens', [
            'user_id' => $userId, 'name' => 'RevRaceApp', 'client_id' => $clientId, 'kind' => 'refresh', 'access' => 'full',
            'tool_set' => 'all', 'allowed_sites' => '[1,2]', 'expires_at' => date('Y-m-d H:i:s', time() + 86400),
            'token_hash' => hash('sha256', $refreshPlain), 'created_at' => $now,
        ]);

        $lockName = $db->ownerPrefix . 'oauth-conn-' . $userId . '-' . $clientId;
        $configJson = (string) json_encode($this->dbConfig(), JSON_THROW_ON_ERROR);
        $restrictChild = <<<'PHP'
require $argv[1] . '/system/bootstrap.php';
$db = Talea\Core\Db::fromConfig(json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR));
$userId = (int) $argv[3];
$clientId = $argv[4];
$ok = Talea\Core\ClaudeConnection::withConnectionLock($db, $userId, $clientId, static function () use ($db, $userId, $clientId): string {
    $db->transaction(static function (Talea\Core\Db $tx) use ($userId, $clientId): void {
        $tx->run("UPDATE {api_tokens} SET allowed_sites = '[1]' WHERE client_id = ? AND user_id = ? AND kind <> 'token'", [$clientId, $userId]);
    });
    return 'updated';
}, static fn (): string => 'busy');
echo $ok;
PHP;

        try {
            // 1. Hold lock simulating an in-flight OAuth refresh that deletes the old refresh row and inserts new access+refresh with [1,2]
            $this->assertTrue($db->lock($lockName, 5));
            try {
                $proc = proc_open(
                    [PHP_BINARY, '-r', $restrictChild, '--', TALEA_ROOT, $configJson, (string) $userId, $clientId],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                $this->assertIsResource($proc);
                usleep(300_000);
                if (!proc_get_status($proc)['running']) {
                    $this->fail('restriction did not wait while refresh held lock; stderr=' . (string) stream_get_contents($pipes[2]) . ' stdout=' . (string) stream_get_contents($pipes[1]));
                }

                $newAccessHash = hash('sha256', 'talea_oa_' . bin2hex(random_bytes(24)));
                $newRefreshHash = hash('sha256', 'talea_or_' . bin2hex(random_bytes(24)));
                $db->transaction(static function (Db $tx) use ($userId, $clientId, $refreshPlain, $newAccessHash, $newRefreshHash, $now): void {
                    $tx->run("DELETE FROM {api_tokens} WHERE token_hash = ? AND kind = 'refresh'", [hash('sha256', $refreshPlain)]);
                    $tx->insert('api_tokens', ['user_id' => $userId, 'name' => 'RevRaceApp', 'client_id' => $clientId, 'kind' => 'access', 'access' => 'full', 'tool_set' => 'all', 'allowed_sites' => '[1,2]', 'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'token_hash' => $newAccessHash, 'created_at' => $now]);
                    $tx->insert('api_tokens', ['user_id' => $userId, 'name' => 'RevRaceApp', 'client_id' => $clientId, 'kind' => 'refresh', 'access' => 'full', 'tool_set' => 'all', 'allowed_sites' => '[1,2]', 'expires_at' => date('Y-m-d H:i:s', time() + 86400), 'token_hash' => $newRefreshHash, 'created_at' => $now]);
                });
            } finally {
                $db->unlock($lockName);
            }

            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($proc), $stderr);
            $this->assertSame('updated', $stdout);

            // Both newly committed rows MUST have been narrowed to [1] by the waiting restriction!
            $rows = array_column($db->all('SELECT allowed_sites FROM {api_tokens} WHERE client_id = ? AND user_id = ?', [$clientId, $userId]), 'allowed_sites');
            $this->assertCount(2, $rows);
            $this->assertSame(['[1]', '[1]'], $rows, 'both freshly rotated tokens were narrowed once the waiting restriction acquired the lock');
        } finally {
            $db->delete('api_tokens', ['client_id' => $clientId]);
            $db->delete('oauth_clients', ['client_id' => $clientId]);
            $db->delete('users', ['user_id' => $userId]);
        }
    }
}
