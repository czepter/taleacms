<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Front;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Talea\Core\App;
use Talea\Core\Request;
use Talea\Front\Cache;

/** Weak ETag matching behind reverse-proxy compression, cache visit guards and conditional responses. */
final class CacheEtagTest extends TestCase
{
    private const string SITE = 'etagunit_';

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedGet = [];

    /** @var array<string, mixed> */
    private array $savedCookie = [];

    private \ReflectionProperty $incomplete;

    /** @var array<string, true> */
    private array $savedIncomplete = [];

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedCookie = $_COOKIE;
        $_GET = [];
        $_COOKIE = [];
        $this->incomplete = new \ReflectionProperty(Cache::class, 'incomplete');
        $this->savedIncomplete = $this->incomplete->getValue();
        $this->incomplete->setValue(null, []);
        Cache::useSite(self::SITE);
        Cache::clear();
    }

    protected function tearDown(): void
    {
        foreach (glob(Cache::folder() . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(Cache::folder());
        Cache::useSite(null);
        $this->incomplete->setValue(null, $this->savedIncomplete);
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $_COOKIE = $this->savedCookie;
    }

    public function testWeakEtagWrapsToken(): void
    {
        $this->assertSame('W/"0123456789abcdef"', Cache::weakEtag('0123456789abcdef'));
    }

    /** @return array<string, array{0: ?string, 1: string, 2: bool}> */
    public static function etagCases(): array
    {
        $weak = 'W/"0123456789abcdef"';
        $strong = '"0123456789abcdef"';

        return [
            'exact weak match (Caddy zstd/gzip)' => [$weak, $weak, true],
            'strong client tag matches weak server tag' => [$strong, $weak, true],
            'weak client tag matches strong server tag' => [$weak, $strong, true],
            'exact strong match' => [$strong, $strong, true],
            'Apache -gzip suffix (strong)' => ['"0123456789abcdef-gzip"', $weak, true],
            'Apache -gzip suffix (weak)' => ['W/"0123456789abcdef-gzip"', $weak, true],
            'zstd suffix' => ['W/"0123456789abcdef-zstd"', $weak, true],
            'br suffix' => ['"0123456789abcdef-br"', $weak, true],
            'deflate suffix' => ['"0123456789abcdef-deflate"', $weak, true],
            'comma-separated list with match' => ['"aaaaaaaaaaaaaaaa", W/"0123456789abcdef-gzip", "bbbbbbbbbbbbbbbb"', $weak, true],
            'wildcard matches any valid tag' => ['*', $weak, true],
            'wildcard with surrounding spaces' => ['  *  ', $weak, true],
            'mismatch' => ['W/"fedcba9876543210"', $weak, false],
            'comma-separated list without match' => ['"aaaaaaaaaaaaaaaa", W/"bbbbbbbbbbbbbbbb"', $weak, false],
            'unknown suffix is not stripped' => ['"0123456789abcdef-custom"', $weak, false],
            'null header' => [null, $weak, false],
            'empty header' => ['', $weak, false],
            'whitespace header' => ['   ', $weak, false],
            'unquoted token' => ['0123456789abcdef', $weak, false],
            'malformed target tag' => ['*', '', false],
        ];
    }

    #[DataProvider('etagCases')]
    public function testEtagMatches(?string $header, string $etag, bool $expected): void
    {
        $this->assertSame($expected, Cache::etagMatches($header, $etag));
    }

    public function testConditionalResponseEmitsWeakEtagAndRevalidates(): void
    {
        unset($_SERVER['HTTP_IF_NONE_MATCH']);
        $body = "User-agent: *\nDisallow:\n";
        $first = Cache::conditionalResponse($body, 'text/plain; charset=utf-8');

        $this->assertSame(200, $first->status);
        $this->assertSame($body, $first->body);
        $this->assertSame('text/plain; charset=utf-8', $first->headers['Content-Type'] ?? '');
        $this->assertSame('no-cache', $first->headers['Cache-Control'] ?? '');
        $etag = $first->headers['ETag'] ?? '';
        $this->assertMatchesRegularExpression('/^W\/"[0-9a-f]{16}"$/', $etag);

        // Repeat with Caddy weak tag
        $revalidated = Cache::conditionalResponse($body, 'text/plain; charset=utf-8', $etag);
        $this->assertSame(304, $revalidated->status);
        $this->assertSame('', $revalidated->body);
        $this->assertSame($etag, $revalidated->headers['ETag'] ?? '');
        $this->assertSame('no-cache', $revalidated->headers['Cache-Control'] ?? '');

        // Repeat with Apache -gzip suffix
        $gzipTag = (string) preg_replace('/"$/', '-gzip"', $etag);
        $revalidatedGzip = Cache::conditionalResponse($body, 'text/plain; charset=utf-8', $gzipTag);
        $this->assertSame(304, $revalidatedGzip->status);
        $this->assertSame('', $revalidatedGzip->body);

        // Changed content immediately returns 200 with a new ETag
        $updated = Cache::conditionalResponse("User-agent: *\nDisallow: /\n", 'text/plain; charset=utf-8', $etag);
        $this->assertSame(200, $updated->status);
        $this->assertNotSame($etag, $updated->headers['ETag'] ?? '');
        $this->assertSame('no-cache', $updated->headers['Cache-Control'] ?? '');
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testSaveReturnsMatchingWeakEtagAndNullWhenIncomplete(): void
    {
        $app = $this->memoryApp('/news/hello');
        $etag = Cache::save($app, '<p>Hello world</p>', 1);

        $this->assertNotNull($etag);
        $this->assertMatchesRegularExpression('/^W\/"[0-9a-f]{16}"$/', $etag);

        // Fresh ETag matches Cache::load() on the very next request
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/news/hello', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'HTTP_IF_NONE_MATCH' => $etag];
        $hit = Cache::load($app);
        $this->assertNotNull($hit);
        $this->assertSame(304, $hit->status);
        $this->assertSame('', $hit->body);
        $this->assertSame($etag, $hit->headers['ETag'] ?? '');
        $this->assertSame('no-cache', $hit->headers['Cache-Control'] ?? '');

        // Incomplete request is not stored and returns null
        Cache::clear();
        $app2 = $this->memoryApp('/news/incomplete');
        Cache::lostRead(new \PDOException('read failed'));
        $this->assertNull(Cache::save($app2, '<p>Partial</p>', 1));
        $this->assertSame([], glob(Cache::folder() . '/*.html') ?: []);
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testLoadRevalidatesWeakAndGzipEtagsAndSkipsVisitWriteOn304BotAndPrefetch(): void
    {
        $app = $this->memoryApp('/news/post');
        $etag = Cache::save($app, '<p>Article body</p>', 1);
        $this->assertNotNull($etag);

        $visits = fn (): int => (int) $app->db()->value('SELECT visit FROM {news} WHERE news_id = 1');
        $this->assertSame(0, $visits());

        // 1. 304 via weak ETag (Caddy): no DB write
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/news/post', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'HTTP_IF_NONE_MATCH' => $etag];
        $resWeak = Cache::load($app);
        $this->assertNotNull($resWeak);
        $this->assertSame(304, $resWeak->status);
        $this->assertSame('', $resWeak->body);
        $this->assertSame(0, $visits(), '304 revalidation must not write news.visit');

        // 2. 304 via Apache -gzip suffix: no DB write
        $strongGzip = '"' . trim(substr($etag, 2), '"') . '-gzip"';
        $_SERVER['HTTP_IF_NONE_MATCH'] = $strongGzip;
        $resGzip = Cache::load($app);
        $this->assertNotNull($resGzip);
        $this->assertSame(304, $resGzip->status);
        $this->assertSame(0, $visits(), '304 via -gzip suffix must not write news.visit');

        // 3. Bot request (200): no DB write
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/news/post', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Googlebot/2.1'];
        $resBot = Cache::load($app);
        $this->assertNotNull($resBot);
        $this->assertSame(200, $resBot->status);
        $this->assertSame(0, $visits(), 'crawler must not write news.visit');

        // 4. Prefetch request (200): no DB write
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/news/post', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Mozilla/5.0', 'HTTP_SEC_PURPOSE' => 'prefetch'];
        $resPrefetch = Cache::load($app);
        $this->assertNotNull($resPrefetch);
        $this->assertSame(200, $resPrefetch->status);
        $this->assertSame(0, $visits(), 'prefetch must not write news.visit');

        // 5. Real visitor (200): increments news.visit once
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/news/post', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64)'];
        $resReal = Cache::load($app);
        $this->assertNotNull($resReal);
        $this->assertSame(200, $resReal->status);
        $this->assertSame($etag, $resReal->headers['ETag'] ?? '');
        $this->assertSame(1, $visits(), 'real visitor 200 increments news.visit');
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testSaveClearsStatCacheWhenOverwritingExpiredCacheFile(): void
    {
        $app = $this->memoryApp('/news/expired');
        $firstEtag = Cache::save($app, '<p>Old body</p>', null);
        $this->assertNotNull($firstEtag);

        $files = glob(Cache::folder() . '/*.html') ?: [];
        $this->assertCount(1, $files);
        $cacheFile = $files[0];

        // Age the file beyond LINK_LIFETIME so Cache::load() caches the old mtime in PHP's stat cache and expires it
        $expiredMtime = time() - 90000;
        $expiredEtag = Cache::weakEtag(substr(md5($cacheFile . $expiredMtime), 0, 16));
        touch($cacheFile, $expiredMtime);
        clearstatcache(true, $cacheFile);
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/news/expired', 'HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Mozilla/5.0'];
        $this->assertNull(Cache::load($app), 'expired cache file triggers regeneration');

        // Save overwrites the file in the same PHP process and must clear PHP's stat cache so it returns the fresh mtime's ETag
        $newEtag = Cache::save($app, '<p>Fresh body</p>', null);
        $this->assertNotNull($newEtag);
        $this->assertNotSame($expiredEtag, $newEtag);

        // Next request with $newEtag immediately gets 304 (even after an explicit stat cache clear)
        clearstatcache(true, $cacheFile);
        $_SERVER['HTTP_IF_NONE_MATCH'] = $newEtag;
        $reval = Cache::load($app);
        $this->assertNotNull($reval);
        $this->assertSame(304, $reval->status);
        $this->assertSame($newEtag, $reval->headers['ETag'] ?? '');
    }

    private function memoryApp(string $uri): App
    {
        $app = new App(
            ['db' => ['driver' => 'sqlite', 'name' => ':memory:', 'prefix' => 'tl_']],
            new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTP_HOST' => 'localhost']),
        );
        $pdo = $app->db()->pdo();
        $pdo->exec('CREATE TABLE tl_settings (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $pdo->exec("INSERT INTO tl_settings (name, value) VALUES ('page_cache', '1')");
        $pdo->exec('CREATE TABLE tl_news (news_id INTEGER PRIMARY KEY, visit INTEGER NOT NULL DEFAULT 0)');
        $pdo->exec('INSERT INTO tl_news (news_id, visit) VALUES (1, 0)');
        $app->settings()->get('page_cache');

        return $app;
    }
}
