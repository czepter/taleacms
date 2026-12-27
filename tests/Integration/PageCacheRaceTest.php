<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\App;
use Talea\Core\ImportRecheck;
use Talea\Core\Request;
use Talea\Core\Routes;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Front\Kernel;
use Talea\Tests\Support\DatabaseTestCase;
use Talea\Tests\Support\HookedFiles;

/** A page built from an old state must not stay in the cache: the change that replaces it may run at any moment of the build. */
#[Group('integration')]
final class PageCacheRaceTest extends DatabaseTestCase
{
    private const string SITE = 'racetest_';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite(self::SITE); // a folder of its own, never the checkout's page cache
        $this->empty();
        Cache::clear(); // a first generation, as on any site that was ever changed
    }

    protected function tearDown(): void
    {
        $this->empty();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        parent::tearDown();
    }

    private function empty(): void
    {
        foreach (glob(Cache::folder() . '/*') ?: [] as $file) {
            unlink($file);
        }
    }

    /** @return list<string> the stored pages and texts */
    private function stored(): array
    {
        return array_map(basename(...), glob(Cache::folder() . '/*.html') ?: []);
    }

    /** A visitor's request: the App, then its settings, as the public kernel reads them before it looks into the cache. */
    private function visitor(): App
    {
        $app = new App(['db' => $this->dbConfig()], new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/race', 'HTTP_HOST' => 'localhost']));
        $app->settings()->get('site_name');

        return $app;
    }

    public function testAPageIsNotStoredWhenASettingWasSavedAfterTheRequestReadTheSettings(): void
    {
        $app = $this->visitor();
        Cache::clear(); // what an administrator's save does
        Cache::load($app);
        Cache::save($app, '<p>old settings</p>', null);

        $this->assertSame([], $this->stored());
    }

    public function testATextIsNotStoredWhenASettingWasSavedAfterTheRequestReadTheSettings(): void
    {
        $app = $this->visitor();
        Cache::clear();
        Cache::text($app, 'sitemap', fn (): string => 'old settings');

        $this->assertSame([], $this->stored());
    }

    public function testAPageSavedWhileTheCacheIsBeingClearedDoesNotSurvive(): void
    {
        $app = $this->visitor();
        Cache::load($app);
        file_put_contents(Cache::folder() . '/other.html', 'x');

        HookedFiles::during('unlink', '/\.html$/', fn () => Cache::save($app, '<p>old</p>', null), Cache::clear(...));

        $this->assertSame([], $this->stored());
    }

    public function testAPageDoesNotSurviveAClearBetweenTheCheckAndTheWrite(): void
    {
        $app = $this->visitor();
        Cache::load($app);

        HookedFiles::during('write', '/\.html$/', Cache::clear(...), fn () => Cache::save($app, '<p>old</p>', null));

        $this->assertSame([], $this->stored());
    }

    public function testATextDoesNotSurviveAClearBetweenTheCheckAndTheWrite(): void
    {
        $app = $this->visitor();

        HookedFiles::during('write', '/\.html$/', Cache::clear(...), fn () => Cache::text($app, 'sitemap', fn (): string => 'old'));

        $this->assertSame([], $this->stored());
    }

    public function testAnUndisturbedPageAndTextAreStored(): void
    {
        $app = $this->visitor();
        Cache::load($app);
        Cache::save($app, '<p>page</p>', null);
        Cache::text($app, 'sitemap', fn (): string => 'text');

        $this->assertCount(2, $this->stored());
    }

    public function testTheImportRecheckClearsTheCacheWhenItChangedSomething(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $category = $db->insert('categories', ['name' => 'Imported', 'slug' => 'imported', 'description' => '', 'language' => '']);
        $news = $db->insert('news', ['slug' => 'imported', 'title' => 'Imported', 'intro' => '', 'text' => '<p onclick="x()">Text</p>', 'category_id' => $category, 'published_at' => '2026-01-01 10:00:00', 'language' => '']);
        $db->insert('import_map', ['source' => 'web:old.example', 'type' => 'news', 'source_id' => '1', 'local_id' => $news]);
        ImportRecheck::start($settings);
        file_put_contents(Cache::folder() . '/page.html', 'the unsafe page');

        $state = ImportRecheck::run($db, $settings, 10.0);

        $this->assertSame(1, $state['changed'] ?? 0);
        $this->assertSame([], $this->stored());
    }

    public function testCanonicalCacheHitSkipsRedirectsAndNewsSlugQueries(): void
    {
        $db = $this->db();
        $db->upsert('settings', ['name' => 'site_url', 'value' => 'https://example.com'], ['name']);
        $db->upsert('settings', ['name' => 'page_cache', 'value' => '1'], ['name']);
        $db->upsert('settings', ['name' => 'url_slash', 'value' => 'none'], ['name']);
        $homeId = $db->insert('pages', ['slug' => 'home', 'title' => 'Home', 'text' => '<p>Home</p>', 'visible' => 1, 'language' => '']);
        $db->insert('pages', ['slug' => 'about', 'title' => 'About', 'text' => '<p>About</p>', 'visible' => 1, 'language' => '']);
        $db->upsert('settings', ['name' => 'home_page', 'value' => (string) $homeId], ['name']);
        $db->insert('redirects', ['from_path' => 'old', 'to_path' => 'about', 'type' => 301, 'match_type' => 'exact', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);

        $savedServer = $_SERVER;
        $savedGet = $_GET;
        $savedCookie = $_COOKIE;
        $_GET = [];
        $_COOKIE = [];
        try {
            // Warm cache for / and /about using the same DB transaction
            foreach (['/', '/about'] as $uri) {
                $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTP_HOST' => 'example.com', 'HTTPS' => 'on'];
                Routes::setNewsSlug(null);
                $warmApp = new App(['db' => $this->dbConfig()], Request::fromGlobals(), null, $db);
                $this->assertSame(200, (new Kernel($warmApp))->handle()->status);
            }

            // Canonical cache hits must issue only the single {settings} load query
            foreach (['/', '/about'] as $uri) {
                $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTP_HOST' => 'example.com', 'HTTPS' => 'on'];
                Routes::setNewsSlug(null);
                $db->queryCount = 0;
                $app = new App(['db' => $this->dbConfig()], Request::fromGlobals(), null, $db);
                $response = (new Kernel($app))->handle();
                $this->assertSame(200, $response->status);
                $this->assertSame('talea', $response->headers['X-Cache'] ?? null);
                $this->assertSame(1, $db->queryCount, 'canonical cache hit on ' . $uri . ' only loads settings');
            }

            // Non-canonical trailing slash without a redirect rule still gets a 301 slash redirect
            $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/about/', 'HTTP_HOST' => 'example.com', 'HTTPS' => 'on'];
            Routes::setNewsSlug(null);
            $slashApp = new App(['db' => $this->dbConfig()], Request::fromGlobals(), null, $db);
            $slashResponse = (new Kernel($slashApp))->handle();
            $this->assertSame(301, $slashResponse->status);
            $this->assertSame('/about', $slashResponse->headers['Location'] ?? null);

            // Non-canonical trailing slash WITH an exact redirect rule still goes to the rule target in one hop
            $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/old/', 'HTTP_HOST' => 'example.com', 'HTTPS' => 'on'];
            Routes::setNewsSlug(null);
            $ruleApp = new App(['db' => $this->dbConfig()], Request::fromGlobals(), null, $db);
            $ruleResponse = (new Kernel($ruleApp))->handle();
            $this->assertSame(301, $ruleResponse->status);
            $this->assertSame('/about', $ruleResponse->headers['Location'] ?? null);

            // Tampered DB news_slug = '/mcp' or 'mcp' is rejected when Kernel seeds Routes
            foreach (['/mcp', 'mcp'] as $tampered) {
                $db->upsert('settings', ['name' => 'news_slug', 'value' => $tampered], ['name']);
                $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/about', 'HTTP_HOST' => 'example.com', 'HTTPS' => 'on'];
                Routes::setNewsSlug(null);
                $tamperedApp = new App(['db' => $this->dbConfig()], Request::fromGlobals(), null, $db);
                new Kernel($tamperedApp);
                $this->assertSame('', Routes::newsSlug(null), 'tampered DB news_slug rejected: ' . $tampered);
            }
        } finally {
            $_SERVER = $savedServer;
            $_GET = $savedGet;
            $_COOKIE = $savedCookie;
            Routes::setNewsSlug(null);
        }
    }
}
