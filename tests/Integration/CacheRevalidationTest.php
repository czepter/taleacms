<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\App;
use Talea\Core\Request;
use Talea\Core\Response;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Front\Kernel;
use Talea\Tests\Support\DatabaseTestCase;

/** End-to-end ETag/304 revalidation, news visit write guards and feed/SEO conditional responses. */
#[Group('integration')]
final class CacheRevalidationTest extends DatabaseTestCase
{
    private const string SITE = 'revaltest_';

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedGet = [];

    /** @var array<string, mixed> */
    private array $savedCookie = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedCookie = $_COOKIE;
        $_GET = [];
        $_COOKIE = [];
        Cache::useSite(self::SITE);
        $this->emptyCache();
        Cache::clear();

        $db = $this->db();
        $settings = new Settings($db);
        $settings->set('site_url', 'http://localhost');
        $settings->set('page_cache', '1');
        $settings->set('llms_txt', '1');
        $settings->set('indexing', '1');

        $homeId = $db->insert('pages', [
            'slug' => 'home',
            'title' => 'Home',
            'text' => '<p>Welcome home.</p>',
            'visible' => 1,
            'in_menu' => 1,
            'language' => '',
        ]);
        $settings->set('home_page', (string) $homeId);

        $catId = $db->insert('categories', ['name' => 'News', 'slug' => 'news', 'description' => '', 'language' => '']);
        $db->insert('news', [
            'slug' => 'launch',
            'title' => 'Launch',
            'intro' => '<p>We launched.</p>',
            'text' => '<p>Full announcement.</p>',
            'category_id' => $catId,
            'published_at' => '2026-01-01 10:00:00',
            'announced_at' => '2026-01-01 10:00:00',
            'visible' => 1,
            'language' => '',
            'visit' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        $this->emptyCache();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $_COOKIE = $this->savedCookie;
        parent::tearDown();
    }

    private function emptyCache(): void
    {
        foreach (glob(Cache::folder() . '/*') ?: [] as $file) {
            @unlink($file);
        }
    }

    /** @param array<string, string> $extra */
    private function get(string $uri, array $extra = []): Response
    {
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_SERVER = $extra + [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'localhost',
            'SCRIPT_NAME' => '/index.php',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64)',
        ];

        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        // reuse the open transaction connection so inserts from setUp() are visible to Kernel
        $prop = new \ReflectionProperty(App::class, 'db');
        $prop->setValue($app, $this->db());

        return (new Kernel($app))->handle();
    }

    public function testFreshPageEmitsWeakEtagAndRevalidatesAcrossProxyTransformations(): void
    {
        $first = $this->get('/news/launch');
        $this->assertSame(200, $first->status);
        $etag = $first->headers['ETag'] ?? '';
        $this->assertMatchesRegularExpression('/^W\/"[0-9a-f]{16}"$/', $etag, 'fresh cached response emits weak ETag');
        $this->assertSame('no-cache', $first->headers['Cache-Control'] ?? '');
        $this->assertSame(1, (int) $this->db()->value("SELECT visit FROM {news} WHERE slug = 'launch'"));

        // Revalidate using the exact weak ETag emitted on the fresh 200 (Caddy keeps W/"...")
        $revalWeak = $this->get('/news/launch', ['HTTP_IF_NONE_MATCH' => $etag]);
        $this->assertSame(304, $revalWeak->status);
        $this->assertSame('', $revalWeak->body);
        $this->assertSame($etag, $revalWeak->headers['ETag'] ?? '');
        $this->assertSame('no-cache', $revalWeak->headers['Cache-Control'] ?? '');
        $this->assertSame(1, (int) $this->db()->value("SELECT visit FROM {news} WHERE slug = 'launch'"), '304 does not increment visit');

        // Revalidate using Apache mod_deflate -gzip suffix
        $gzipTag = (string) preg_replace('/"$/', '-gzip"', $etag);
        $revalGzip = $this->get('/news/launch', ['HTTP_IF_NONE_MATCH' => $gzipTag]);
        $this->assertSame(304, $revalGzip->status);
        $this->assertSame('', $revalGzip->body);
        $this->assertSame(1, (int) $this->db()->value("SELECT visit FROM {news} WHERE slug = 'launch'"));
    }

    public function testUncachedAndCachedNewsVisitCounterSkipsBotsAndPrefetch(): void
    {
        // Uncached bot
        $this->get('/news/launch', ['HTTP_USER_AGENT' => 'Googlebot/2.1']);
        $this->assertSame(0, (int) $this->db()->value("SELECT visit FROM {news} WHERE slug = 'launch'"));

        // Cached bot (cache was populated by the previous request)
        $this->get('/news/launch', ['HTTP_USER_AGENT' => 'curl/8.0']);
        $this->assertSame(0, (int) $this->db()->value("SELECT visit FROM {news} WHERE slug = 'launch'"));

        // Cached prefetch
        $this->get('/news/launch', ['HTTP_SEC_PURPOSE' => 'prefetch']);
        $this->assertSame(0, (int) $this->db()->value("SELECT visit FROM {news} WHERE slug = 'launch'"));

        // Uncached prefetch
        Cache::clear();
        $this->get('/news/launch', ['HTTP_SEC_PURPOSE' => 'prefetch;prerender']);
        $this->assertSame(0, (int) $this->db()->value("SELECT visit FROM {news} WHERE slug = 'launch'"));

        // Real visitor (cached)
        $this->get('/news/launch');
        $this->assertSame(1, (int) $this->db()->value("SELECT visit FROM {news} WHERE slug = 'launch'"));
    }

    public function testFeedsAndSeoEndpointsEmitWeakEtagNoCacheAndRevalidateImmediately(): void
    {
        $paths = [
            '/rss.xml' => 'application/rss+xml; charset=utf-8',
            '/feed.json' => 'application/feed+json; charset=utf-8',
            '/sitemap.xml' => 'application/xml; charset=utf-8',
            '/robots.txt' => 'text/plain; charset=utf-8',
            '/llms.txt' => 'text/plain; charset=utf-8',
            '/manifest.webmanifest' => 'application/manifest+json; charset=utf-8',
        ];

        $etags = [];
        foreach ($paths as $path => $contentType) {
            $res = $this->get($path);
            $this->assertSame(200, $res->status, $path);
            $this->assertSame($contentType, $res->headers['Content-Type'] ?? '', $path);
            $this->assertSame('no-cache', $res->headers['Cache-Control'] ?? '', $path . ' must use Cache-Control: no-cache');
            $etag = $res->headers['ETag'] ?? '';
            $this->assertMatchesRegularExpression('/^W\/"[0-9a-f]{16}"$/', $etag, $path . ' emits weak ETag');
            $this->assertNotSame('', $res->body, $path);
            $etags[$path] = $etag;

            // Matching weak ETag -> 304
            $reval = $this->get($path, ['HTTP_IF_NONE_MATCH' => $etag]);
            $this->assertSame(304, $reval->status, $path . ' returns 304 on weak ETag match');
            $this->assertSame('', $reval->body, $path . ' 304 has empty body');
            $this->assertSame($etag, $reval->headers['ETag'] ?? '', $path);
            $this->assertSame('no-cache', $reval->headers['Cache-Control'] ?? '', $path);

            // Matching Apache -gzip ETag -> 304
            $gzipTag = (string) preg_replace('/"$/', '-gzip"', $etag);
            $revalGzip = $this->get($path, ['HTTP_IF_NONE_MATCH' => $gzipTag]);
            $this->assertSame(304, $revalGzip->status, $path . ' returns 304 on -gzip ETag match');
        }

        // Toggling indexing=0 immediately invalidates /robots.txt ETag
        (new Settings($this->db()))->set('indexing', '0');
        $robotsAfter = $this->get('/robots.txt', ['HTTP_IF_NONE_MATCH' => $etags['/robots.txt']]);
        $this->assertSame(200, $robotsAfter->status, 'toggling indexing=0 immediately returns 200');
        $this->assertStringContainsString('Disallow: /', $robotsAfter->body);
        $this->assertNotSame($etags['/robots.txt'], $robotsAfter->headers['ETag'] ?? '');

        // Changing site_name immediately invalidates /manifest.webmanifest ETag
        (new Settings($this->db()))->set('site_name', 'Updated Brand');
        $manifestAfter = $this->get('/manifest.webmanifest', ['HTTP_IF_NONE_MATCH' => $etags['/manifest.webmanifest']]);
        $this->assertSame(200, $manifestAfter->status);
        $this->assertStringContainsString('Updated Brand', $manifestAfter->body);
        $this->assertNotSame($etags['/manifest.webmanifest'], $manifestAfter->headers['ETag'] ?? '');

        // Publishing a news item and clearing cache immediately invalidates RSS, JSON feed, sitemap and llms.txt
        $catId = (int) $this->db()->value("SELECT category_id FROM {categories} WHERE slug = 'news'");
        $this->db()->insert('news', [
            'slug' => 'second-post',
            'title' => 'Second Post',
            'intro' => '<p>Another update.</p>',
            'text' => '<p>More text.</p>',
            'category_id' => $catId,
            'published_at' => '2026-01-02 10:00:00',
            'announced_at' => '2026-01-02 10:00:00',
            'visible' => 1,
            'language' => '',
            'visit' => 0,
        ]);
        Cache::clear();
        foreach (['/rss.xml', '/feed.json', '/sitemap.xml', '/llms.txt'] as $path) {
            $updated = $this->get($path, ['HTTP_IF_NONE_MATCH' => $etags[$path]]);
            $this->assertSame(200, $updated->status, $path . ' immediately returns 200 after publishing news');
            $this->assertStringContainsString('second-post', $updated->body, $path);
            $this->assertNotSame($etags[$path], $updated->headers['ETag'] ?? '', $path);
        }
    }
}
