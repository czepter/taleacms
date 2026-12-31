<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Admin\ChangeLog;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Notifications;
use Talea\Core\Request;
use Talea\Tests\Support\DatabaseTestCase;

/** The change log is written with one query; records older than half a year go with the daily clean-up. */
#[Group('integration')]
final class ChangeLogRetentionTest extends DatabaseTestCase
{
    public function testWritingIsAlwaysOneQuery(): void
    {
        $db = $this->db();
        $app = $this->makeApp([], $this->createUser());
        $app->auth()->user();
        $db->queryCount = 0;
        for ($i = 0; $i < 2000; $i++) {
            ChangeLog::write($app, 'media', 'save');
        }

        $this->assertSame(2000, $db->queryCount);
    }

    public function testDailyCleanupDropsRecordsOlderThanHalfAYear(): void
    {
        $db = $this->db();
        foreach (['old' => 181, 'kept' => 179] as $module => $days) {
            $db->insert('change_log', ['created_at' => date('Y-m-d H:i:s', strtotime("-{$days} days")), 'user_name' => '', 'via' => '', 'module' => $module, 'action' => 'save', 'description' => '']);
        }

        $this->assertSame([], Notifications::purgePersonalData($this->makeApp()));

        $this->assertSame(['kept'], array_column($db->all('SELECT module FROM {change_log}'), 'module'));
    }

    /** @param array<string, mixed> $post @param array<string, mixed> $user */
    private function makeApp(array $post = [], array $user = []): App
    {
        $_SESSION = ['_csrf' => 'test-csrf'];
        $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request([], $post, [
            'REQUEST_METHOD' => $post !== [] ? 'POST' : 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test', 'REMOTE_ADDR' => '203.0.113.40', 'SCRIPT_NAME' => '/index.php',
        ]), null, $this->db());
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        if ($user !== []) {
            (new \ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $user);
        }
        $app->request->setOrigin('https://example.test');

        return $app;
    }

    /** @return array<string, mixed> */
    private function createUser(): array
    {
        $id = $this->db()->insert('users', ['username' => 'admin_' . bin2hex(random_bytes(3)), 'email' => 'admin-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT), 'name' => 'Admin', 'admin' => 2]);

        return (array) $this->db()->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }
}
