<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Talea\Admin\Kernel;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\ErrorReport;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Response;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Integration tests for TALEA-252: database failures on Enquiries, Pages and Home must render
 * HTTP 200 with the error card instead of HTTP 500 from unguarded admin frame queries
 * (Kernel::waiting() and layout.php palette pages), while still logging the failure.
 */
#[Group('integration')]
#[CoversClass(Kernel::class)]
final class AdminLoadErrorCardTest extends DatabaseTestCase
{
    private const string CACHE_SITE = 'admin_load_error_card_';

    private ?string $originalLog = null;
    private bool $logExisted = false;

    protected function setUp(): void
    {
        parent::setUp();
        // Run table-renaming DDL outside the parent transaction so MySQL, PostgreSQL and SQLite behave identically.
        if ($this->db()->pdo()->inTransaction()) {
            $this->db()->pdo()->rollBack();
        }
        Cache::useSite(self::CACHE_SITE);
        Cache::clear();
        Language::set('en', 'admin-');
        Language::setAdminRegister('');
        $logFile = TALEA_ROOT . '/storage/log/errors.log';
        $this->logExisted = is_file($logFile);
        $this->originalLog = $this->logExisted ? (string) file_get_contents($logFile) : null;
    }

    protected function tearDown(): void
    {
        $logFile = TALEA_ROOT . '/storage/log/errors.log';
        if ($this->logExisted && $this->originalLog !== null) {
            file_put_contents($logFile, $this->originalLog);
        } elseif (!$this->logExisted && is_file($logFile)) {
            @unlink($logFile);
        }
        ErrorReport::reset();
        Language::set('en', 'admin-');
        Language::setAdminRegister('');
        Cache::clear();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function ensureAdmin(): array
    {
        $db = $this->db();
        $existing = $db->one("SELECT * FROM {users} WHERE username = 'errcard_admin'");
        if ($existing !== null) {
            return $existing;
        }
        $id = $db->insert('users', [
            'username' => 'errcard_admin',
            'name' => 'Error Admin',
            'email' => 'errcard@example.test',
            'password' => password_hash('secret123', PASSWORD_DEFAULT),
            'admin' => Auth::ADMIN,
            'language' => 'en',
        ]);

        return (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $user
     */
    private function dispatch(array $query, array $user): Response
    {
        $app = new App(
            ['db' => $this->dbConfig()],
            new Request($query, [], [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/admin.php' . ($query !== [] ? '?' . http_build_query($query) : ''),
                'HTTP_HOST' => 'example.test',
                'SCRIPT_NAME' => '/admin.php',
            ]),
            null,
            $this->db(),
        );
        $app->request->setOrigin('https://example.test');
        (new ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        $_SESSION['_csrf'] = 'test-csrf-token';
        (new ReflectionProperty($app->auth(), 'user'))->setValue($app->auth(), $user);
        $app->settings()->get('site_name');

        return (new Kernel($app))->handle();
    }

    /** Runs $callback while $table is temporarily renamed away, then restores it cleanly on all engines. */
    private function withUnavailableTable(string $table, callable $callback): void
    {
        $db = $this->db();
        $pdo = $db->pdo();
        $real = $db->table($table);
        $away = $real . '_away_252';
        $q = fn (string $name): string => $db->dialect()->quote($name);

        if ($this->isSqlite()) {
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->exec('PRAGMA legacy_alter_table = ON');
        }
        $pdo->exec('ALTER TABLE ' . $q($real) . ' RENAME TO ' . $q($away));
        try {
            $callback();
        } finally {
            $pdo->exec('ALTER TABLE ' . $q($away) . ' RENAME TO ' . $q($real));
            if ($this->isSqlite()) {
                $pdo->exec('PRAGMA legacy_alter_table = OFF');
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
        }
    }

    private function logDelta(int $beforeSize): string
    {
        $logFile = TALEA_ROOT . '/storage/log/errors.log';
        if (!is_file($logFile)) {
            return '';
        }
        $content = (string) file_get_contents($logFile);

        return substr($content, $beforeSize);
    }

    public function testEnquiriesListRendersErrorCardAndLogsWhenEnquiriesTableIsUnavailable(): void
    {
        $settings = new Settings($this->db());
        Extensions::save($settings, ['enquiries']);
        $admin = $this->ensureAdmin();

        $logFile = TALEA_ROOT . '/storage/log/errors.log';
        $before = is_file($logFile) ? (int) filesize($logFile) : 0;

        $this->withUnavailableTable('enquiries', function () use ($admin, $before): void {
            $res = $this->dispatch(['module' => 'enquiries'], $admin);
            $this->assertSame(200, $res->status, 'Enquiries screen must render HTTP 200 error card instead of HTTP 500');
            $this->assertStringContainsString('Enquiries could not be loaded.', $res->body);
            $this->assertStringContainsString('Reload', $res->body);
            $this->assertNotSame('', trim($this->logDelta($before)), 'database failure must still be logged');
        });
    }

    public function testPagesListRendersErrorCardAndLogsWhenPagesTableIsUnavailable(): void
    {
        $settings = new Settings($this->db());
        Extensions::save($settings, ['enquiries']);
        $admin = $this->ensureAdmin();

        $logFile = TALEA_ROOT . '/storage/log/errors.log';
        $before = is_file($logFile) ? (int) filesize($logFile) : 0;

        $this->withUnavailableTable('pages', function () use ($admin, $before): void {
            $res = $this->dispatch(['module' => 'pages'], $admin);
            $this->assertSame(200, $res->status, 'Pages screen must render HTTP 200 error card instead of HTTP 500');
            $this->assertStringContainsString('The pages could not be loaded.', $res->body);
            $this->assertStringContainsString('Your website is not affected. Please try again.', $res->body);
            $this->assertStringContainsString('Reload', $res->body);
            $this->assertNotSame('', trim($this->logDelta($before)), 'database failure must still be logged');

            $deDu = $admin;
            $deDu['language'] = 'de';
            $deDu['register'] = 'informal';
            $resDu = $this->dispatch(['module' => 'pages'], $deDu);
            $this->assertSame(200, $resDu->status);
            $this->assertStringContainsString('<h2>Die Seiten konnten nicht geladen werden.</h2>', $resDu->body);
            $this->assertStringContainsString('Deine Website ist davon nicht betroffen. Versuch es noch einmal.', $resDu->body);

            $deSie = $admin;
            $deSie['language'] = 'de';
            $deSie['register'] = 'formal';
            $resSie = $this->dispatch(['module' => 'pages'], $deSie);
            $this->assertSame(200, $resSie->status);
            $this->assertStringContainsString('<h2>Die Seiten konnten nicht geladen werden.</h2>', $resSie->body);
            $this->assertStringContainsString('Ihre Website ist davon nicht betroffen. Versuchen Sie es noch einmal.', $resSie->body);
        });
    }

    public function testDashboardRendersErrorCardAndLogsWhenEnquiriesOrPagesTableIsUnavailable(): void
    {
        $settings = new Settings($this->db());
        Extensions::save($settings, ['enquiries']);
        $admin = $this->ensureAdmin();
        $logFile = TALEA_ROOT . '/storage/log/errors.log';

        $beforeEnquiries = is_file($logFile) ? (int) filesize($logFile) : 0;
        $this->withUnavailableTable('enquiries', function () use ($admin, $beforeEnquiries): void {
            $res = $this->dispatch([], $admin);
            $this->assertSame(200, $res->status, 'Home screen must render HTTP 200 with error card when enquiries fails');
            $this->assertStringContainsString('home-error', $res->body);
            $this->assertStringContainsString('Reload', $res->body);
            $this->assertNotSame('', trim($this->logDelta($beforeEnquiries)), 'enquiries failure on Home must be logged');
        });

        $beforePages = is_file($logFile) ? (int) filesize($logFile) : 0;
        $this->withUnavailableTable('pages', function () use ($admin, $beforePages): void {
            $res = $this->dispatch([], $admin);
            $this->assertSame(200, $res->status, 'Home screen must render HTTP 200 with error card when pages fails');
            $this->assertStringContainsString('home-error', $res->body);
            $this->assertStringContainsString('Reload', $res->body);
            $this->assertNotSame('', trim($this->logDelta($beforePages)), 'pages failure on Home must be logged');
        });
    }
}
