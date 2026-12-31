<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use ReflectionProperty;
use Talea\Admin\Kernel;
use Talea\Admin\Modules\Wizard;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Session;
use Talea\Core\Settings;
use Talea\Core\SiteWizard;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Integration tests verifying that database exceptions in SiteWizard and Wizard are not
 * swallowed as user-facing RuntimeExceptions containing raw database messages.
 */
#[Group('integration')]
#[CoversClass(SiteWizard::class)]
#[CoversClass(Wizard::class)]
final class WizardDatabaseErrorTest extends DatabaseTestCase
{
    private const string CACHE_SITE = 'wizard_db_error_';

    /** @var resource|null */
    private static $fakeAiProc = null;
    private static string $fakeAiUrl = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            return;
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', TALEA_ROOT . '/tools', TALEA_ROOT . '/tools/fake-services.php'];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($proc)) {
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::$fakeAiProc = $proc;
            self::$fakeAiUrl = 'http://127.0.0.1:' . $port . '/ai/v1/messages';
            $until = microtime(true) + 3.0;
            while (microtime(true) < $until) {
                $conn = @fsockopen('127.0.0.1', $port, $e, $s, 0.1);
                if ($conn !== false) {
                    fclose($conn);
                    break;
                }
                usleep(50_000);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$fakeAiProc)) {
            proc_terminate(self::$fakeAiProc);
            proc_close(self::$fakeAiProc);
            self::$fakeAiProc = null;
        }
        putenv('TALEA_AI_URL');
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if ($this->db()->pdo()->inTransaction()) {
            $this->db()->pdo()->rollBack();
        }
        Cache::useSite(self::CACHE_SITE);
        Cache::clear();
        Language::set('en', 'admin-');
        Language::setAdminRegister('');
        if (self::$fakeAiUrl !== '') {
            putenv('TALEA_AI_URL=' . self::$fakeAiUrl);
        }
    }

    protected function tearDown(): void
    {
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
        $existing = $db->one("SELECT * FROM {users} WHERE username = 'wizard_err_admin'");
        if ($existing !== null) {
            return $existing;
        }
        $id = $db->insert('users', [
            'username' => 'wizard_err_admin',
            'name' => 'Wizard Admin',
            'email' => 'wizard-err@example.test',
            'password' => password_hash('secret123', PASSWORD_DEFAULT),
            'admin' => Auth::ADMIN,
            'language' => 'en',
        ]);

        return (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    /** @param array<string, string> $query @param array<string, mixed> $post */
    private function makeApp(array $query, array $post, array $user, bool $json = true): App
    {
        $server = [
            'REQUEST_METHOD' => $post !== [] ? 'POST' : 'GET',
            'REQUEST_URI' => '/admin.php?' . http_build_query($query),
            'HTTP_HOST' => 'example.test',
            'SCRIPT_NAME' => '/admin.php',
        ];
        if ($json) {
            $server['HTTP_ACCEPT'] = 'application/json';
        }
        $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request($query, $post, $server), null, $this->db());
        $app->request->setOrigin('https://example.test');
        (new ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        $_SESSION['_csrf'] = 'test-csrf-token';
        (new ReflectionProperty($app->auth(), 'user'))->setValue($app->auth(), $user);

        return $app;
    }

    private function withUnavailableTable(string $table, callable $callback): void
    {
        $db = $this->db();
        $pdo = $db->pdo();
        $real = $db->table($table);
        $away = $real . '_away_wiz';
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

    public function testApplyAndApplyPagesRethrowDatabaseErrorsInsteadOfLeakingInternals(): void
    {
        $this->assertNotSame('', self::$fakeAiUrl, 'fake AI server must be running');
        $settings = new Settings($this->db());
        $settings->set('ai_provider', 'anthropic');
        $settings->set('ai_key', 'test-key');
        Extensions::save($settings, ['assistant', 'short_links']);
        $admin = $this->ensureAdmin();

        $answers = [
            'name' => 'Studio Test',
            'blueprint' => '',
            'type' => 'studio',
            'services' => 'Design',
            'tone' => 'friendly and personal',
            'language' => 'en',
            'company_email' => '',
            'company_phone' => '',
            'company_street' => '',
            'company_postcode' => '',
            'company_city' => '',
        ];
        $pages = [['title' => 'About Studio', 'brief' => 'About our studio.']];

        // 1. SiteWizard::apply() rethrows non-row PDOException instead of leaking SQLSTATE into failed_pages
        $this->withUnavailableTable('short_links', function () use ($admin, $answers, $pages): void {
            $app = $this->makeApp(['module' => 'wizard', 'action' => 'apply'], ['_csrf' => 'test-csrf-token'], $admin);
            $thrown = null;
            try {
                SiteWizard::apply($app, $answers, ['blueprint' => '', 'look' => '', 'pages' => $pages]);
            } catch (\PDOException $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf(\PDOException::class, $thrown, 'SiteWizard::apply() must not swallow database errors into failed_pages');
        });

        // 2. SiteWizard::applyPages() rethrows non-row PDOException instead of leaking SQLSTATE into failed_pages
        $this->withUnavailableTable('short_links', function () use ($admin, $answers, $pages): void {
            $app = $this->makeApp(['module' => 'wizard', 'action' => 'retry_pages'], ['_csrf' => 'test-csrf-token'], $admin);
            $thrown = null;
            try {
                SiteWizard::applyPages($app, $answers, $pages);
            } catch (\PDOException $e) {
                $thrown = $e;
            }
            $this->assertInstanceOf(\PDOException::class, $thrown, 'SiteWizard::applyPages() must not swallow database errors into failed_pages');
        });
    }

    public function testWizardActionUploadLogoRethrowsPdoException(): void
    {
        $admin = $this->ensureAdmin();
        $app = $this->makeApp(
            ['module' => 'wizard', 'action' => 'upload_logo'],
            ['_csrf' => 'test-csrf-token'],
            $admin,
        );
        // Reset Auth::$user to false (unloaded) with an active session cookie so isAdmin() queries {users}.
        (new ReflectionProperty($app->auth(), 'user'))->setValue($app->auth(), false);
        $_SESSION['user_id'] = (int) $admin['user_id'];
        $_COOKIE[Session::COOKIE] = 'test-session-id';

        try {
            $this->withUnavailableTable('users', function () use ($app): void {
                $this->expectException(\PDOException::class);
                (new Wizard(new Kernel($app)))->handle('upload_logo');
            });
        } finally {
            unset($_COOKIE[Session::COOKIE], $_SESSION['user_id']);
        }
    }

    public function testWizardActionPlanDoesNotSwallowPdoException(): void
    {
        $source = (string) file_get_contents(TALEA_ROOT . '/system/src/Admin/Modules/Wizard.php');
        $start = strpos($source, 'protected function actionPlan(');
        $this->assertIsInt($start);
        $body = substr($source, $start, 1000);
        $pdoCatch = strpos($body, 'catch (\PDOException');
        $runtimeCatch = strpos($body, 'catch (\RuntimeException');
        $this->assertIsInt($pdoCatch, 'actionPlan() must handle PDOException separately before RuntimeException');
        $this->assertIsInt($runtimeCatch);
        $this->assertLessThan($runtimeCatch, $pdoCatch);
    }
}
