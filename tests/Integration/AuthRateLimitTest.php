<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Admin\PasswordReset;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Request;
use Talea\Core\Session;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** Rate-limit queries for sign-in, password reset and MCP align with the (type, target, ip, checked_at) index. */
#[CoversClass(Auth::class)]
#[CoversClass(PasswordReset::class)]
final class AuthRateLimitTest extends DatabaseTestCase
{
    public function testLoginCodeAndKeyRateLimitsUseTargetZero(): void
    {
        $db = $this->db();
        $session = new Session(false);
        (new \ReflectionProperty(Session::class, 'started'))->setValue($session, true);
        $auth = new Auth($db, $session, new Settings($db));
        $ip = '198.51.100.77';

        // 10 failed logins insert 10 rows with target = 0; the 11th is refused by the per-IP limit
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(Auth::SIGN_IN_FAILED, $auth->login('no-such-user', 'wrong', $ip));
        }
        $this->assertSame(10, (int) $db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'login' AND target = 0 AND ip = ?", [Antispam::hash($ip)]));
        $this->assertSame('Too many sign-in attempts. Try again in 15 minutes.', $auth->login('no-such-user', 'wrong', $ip));

        // verifyCode() and verifyKey() share the same (type = 'login', target = 0) limit
        $previousPending = $_SESSION['pending_user'] ?? null;
        try {
            $_SESSION['pending_user'] = ['user_id' => 1, 'time' => time(), 'remember' => false];
            $this->assertSame('Too many attempts. Try again in 15 minutes.', $auth->verifyCode('000000', $ip));
            $this->assertSame('Too many attempts. Try again in 15 minutes.', $auth->verifyKey([], 'https://example.test', $ip));
        } finally {
            if ($previousPending === null) {
                unset($_SESSION['pending_user']);
            } else {
                $_SESSION['pending_user'] = $previousPending;
            }
        }
    }

    public function testPasswordResetRateLimitUsesTargetZero(): void
    {
        $db = $this->db();
        $ip = '198.51.100.88';
        $request = new Request([], ['user_id' => 'nobody'], ['REMOTE_ADDR' => $ip, 'REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php?action=password', 'SCRIPT_NAME' => '/admin.php']);
        $app = new App(['db' => $this->dbConfig()], $request);
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $db);

        $reset = new PasswordReset($app);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(200, $reset->handle()->status);
        }
        $this->assertSame(5, (int) $db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'reset' AND target = 0 AND ip = ?", [Antispam::hash($ip)]));
        $this->assertSame(429, $reset->handle()->status, 'sixth password reset request in 15 minutes is rate-limited');
    }

    public function testNonZeroTargetRowsDoNotThrottleLoginOrPasswordReset(): void
    {
        $db = $this->db();
        $session = new Session(false);
        (new \ReflectionProperty(Session::class, 'started'))->setValue($session, true);
        $auth = new Auth($db, $session, new Settings($db));
        $now = date('Y-m-d H:i:s');

        $loginIp = '198.51.100.78';
        $loginHash = Antispam::hash($loginIp);
        for ($i = 0; $i < 10; $i++) {
            $db->insert('ip_checks', ['ip' => $loginHash, 'type' => 'login', 'target' => 1, 'checked_at' => $now]);
        }
        $this->assertSame(Auth::SIGN_IN_FAILED, $auth->login('no-such-user', 'wrong', $loginIp), 'target = 1 rows must not throttle login()');

        $previousPending = $_SESSION['pending_user'] ?? null;
        try {
            $_SESSION['pending_user'] = ['user_id' => 999999, 'time' => time(), 'remember' => false];
            $this->assertSame('The code is not correct.', $auth->verifyCode('000000', $loginIp), 'target = 1 rows must not throttle verifyCode()');
            $this->assertSame('This key does not belong to the account.', $auth->verifyKey([], 'https://example.test', $loginIp), 'target = 1 rows must not throttle verifyKey()');
        } finally {
            if ($previousPending === null) {
                unset($_SESSION['pending_user']);
            } else {
                $_SESSION['pending_user'] = $previousPending;
            }
        }

        $resetIp = '198.51.100.89';
        $resetHash = Antispam::hash($resetIp);
        for ($i = 0; $i < 10; $i++) {
            $db->insert('ip_checks', ['ip' => $resetHash, 'type' => 'reset', 'target' => 1, 'checked_at' => $now]);
        }
        $request = new Request([], ['user_id' => 'nobody'], ['REMOTE_ADDR' => $resetIp, 'REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/admin.php?action=password', 'SCRIPT_NAME' => '/admin.php']);
        $app = new App(['db' => $this->dbConfig()], $request);
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $db);

        $reset = new PasswordReset($app);
        $this->assertSame(200, $reset->handle()->status, 'target = 1 rows must not throttle password reset requests');
    }

    public function testIpChecksQueriesSeekFullCompositeIndexOnSqlite(): void
    {
        $db = $this->db();
        if ($db->dialect()->name() !== 'sqlite') {
            $this->markTestSkipped('EXPLAIN QUERY PLAN assertion is SQLite-specific.');
        }

        $ip = Antispam::hash('198.51.100.99');
        foreach (['login', 'reset', 'mcp'] as $type) {
            $plan = $db->all(
                "EXPLAIN QUERY PLAN SELECT COUNT(*) FROM {ip_checks} WHERE type = '{$type}' AND target = 0 AND ip = ? AND checked_at > NOW() - INTERVAL 15 MINUTE",
                [$ip],
            );
            $detail = implode(' ', array_column($plan, 'detail'));
            $this->assertStringContainsString('ix_ip_checks_type_target_ip_checked_at', $detail);
            $this->assertStringContainsString('(type=? AND target=? AND ip=? AND checked_at>?)', $detail);
        }
    }
}
