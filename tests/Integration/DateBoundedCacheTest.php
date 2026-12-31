<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Build;
use Talea\Core\App;
use Talea\Core\Notices;
use Talea\Core\Request;
use Talea\Core\Response;
use Talea\Core\Routes;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Front\Kernel;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Date-only (YYYY-MM-DD) pop-ups, element display conditions, and notice board items keep pages in the cache
 * bounded to local midnight instead of bypassing the page cache, while per-request conditions still bypass it.
 */
#[Group('integration')]
final class DateBoundedCacheTest extends DatabaseTestCase
{
    private const string SITE = 'datebound_';

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedGet = [];

    /** @var array<string, mixed> */
    private array $savedCookie = [];

    private string $savedTimezone = 'UTC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedCookie = $_COOKIE;
        $this->savedTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        $_GET = [];
        $_COOKIE = [];
        Cache::useSite(self::SITE);
        $this->emptyCache();
        Cache::clear();

        $settings = new Settings($this->db());
        $settings->set('site_url', 'http://localhost');
        $settings->set('page_cache', '1');
        $settings->set('time_zone', 'UTC');
    }

    protected function tearDown(): void
    {
        $this->emptyCache();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        Routes::setNewsSlug(null);
        date_default_timezone_set($this->savedTimezone);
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
        Routes::setNewsSlug(null);
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals(), null, $this->db());

        return (new Kernel($app))->handle();
    }

    /**
     * @return array{file: string, meta: array<string, mixed>, html: string}
     */
    private function singleCacheEntry(): array
    {
        $files = glob(Cache::folder() . '/*.html') ?: [];
        $this->assertCount(1, $files, 'expected exactly one cached page file');
        $file = $files[0];
        [$header, $html] = explode("\n", (string) file_get_contents($file), 2) + [1 => ''];
        $meta = json_decode($header, true);
        $this->assertIsArray($meta);

        return ['file' => $file, 'meta' => $meta, 'html' => $html];
    }

    public function testDateBoundedPopupCachesUntilMidnightAndExpiresImmediatelyAtRollover(): void
    {
        $db = $this->db();
        $yesterday = gmdate('Y-m-d', strtotime('-1 day'));
        $tomorrow = gmdate('Y-m-d', strtotime('+1 day'));

        $pageId = $db->insert('pages', [
            'slug' => 'promo',
            'title' => 'Promo',
            'text' => '<p>Promo page.</p>',
            'visible' => 1,
            'in_menu' => 1,
            'language' => '',
        ]);
        $popupBuild = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            ['type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'Seasonal Offer']],
        ]])[0]);
        $db->insert('popups', [
            'name' => 'Seasonal Offer',
            'slug' => 'seasonal-offer',
            'type' => 'top_bar',
            'trigger_type' => 'time',
            'value' => 1,
            'rules' => json_encode([
                'where' => 'selected',
                'pages' => [$pageId],
                'collections' => [],
                'news' => false,
                'language' => '',
                'from' => $yesterday,
                'to' => $tomorrow,
                'device' => 'all',
                'campaign' => '',
                'referrer' => '',
            ]),
            'frequency' => 'session',
            'days' => 7,
            'active' => 1,
            'build' => $popupBuild,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $maxUntilMidnight = max(1, (int) strtotime('tomorrow') - time());
        $first = $this->get('/promo');
        $this->assertSame(200, $first->status);
        $this->assertStringContainsString('Seasonal Offer', $first->body);
        $etag = $first->headers['ETag'] ?? '';
        $this->assertNotSame('', $etag);

        $entry = $this->singleCacheEntry();
        $lifetime = (int) ($entry['meta']['lifetime'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $lifetime);
        $this->assertLessThanOrEqual($maxUntilMidnight, $lifetime);
        $this->assertSame(gmdate('Y-m-d'), $entry['meta']['day'] ?? null);

        // Repeat request serves from cache with a single settings query
        $db->queryCount = 0;
        $hit = $this->get('/promo');
        $this->assertSame(200, $hit->status);
        $this->assertSame('talea', $hit->headers['X-Cache'] ?? null);
        $this->assertSame(1, $db->queryCount);

        // Conditional request within lifetime answers 304
        $reval = $this->get('/promo', ['HTTP_IF_NONE_MATCH' => $etag]);
        $this->assertSame(304, $reval->status);

        // Exact expiry boundary (mtime === time() - lifetime): must expire immediately and never confirm 304
        touch($entry['file'], time() - $lifetime);
        clearstatcache(true, $entry['file']);
        $atBoundary = $this->get('/promo', ['HTTP_IF_NONE_MATCH' => $etag]);
        $this->assertSame(200, $atBoundary->status);
        $this->assertArrayNotHasKey('X-Cache', $atBoundary->headers);

        // Calendar day rollover with an active regeneration lock: must skip the 60s stampede grace
        $entry = $this->singleCacheEntry();
        $staleMeta = $entry['meta'];
        $staleMeta['day'] = $yesterday;
        file_put_contents($entry['file'], json_encode($staleMeta) . "\n" . $entry['html']);
        touch($entry['file'], time());
        clearstatcache(true, $entry['file']);

        $lock = fopen($entry['file'] . '.lock', 'c');
        $this->assertNotFalse($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $afterMidnight = $this->get('/promo', ['HTTP_IF_NONE_MATCH' => $atBoundary->headers['ETag'] ?? '']);
            $this->assertSame(200, $afterMidnight->status);
            $this->assertArrayNotHasKey('X-Cache', $afterMidnight->headers);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($entry['file'] . '.lock');
        }
    }

    public function testDateBoundedElementAndNoticeBoardCacheUntilMidnight(): void
    {
        $db = $this->db();
        $yesterday = gmdate('Y-m-d', strtotime('-1 day'));
        $tomorrow = gmdate('Y-m-d', strtotime('+1 day'));

        // Active date-conditioned banner
        $bannerBuild = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            [
                'type' => 'section',
                'conditions' => ['from' => $yesterday, 'to' => $tomorrow],
                'children' => [
                    ['type' => 'heading', 'tag' => 'h1', 'content' => ['text' => 'Scheduled Banner']],
                ],
            ],
            ['type' => 'text', 'content' => ['html' => '<p>Body.</p>']],
        ]])[0]);
        $db->insert('pages', [
            'slug' => 'banner',
            'title' => 'Banner',
            'text' => '<p>Body.</p>',
            'build' => $bannerBuild,
            'visible' => 1,
            'in_menu' => 1,
            'language' => '',
        ]);

        $maxUntilMidnight = max(1, (int) strtotime('tomorrow') - time());
        $first = $this->get('/banner');
        $this->assertSame(200, $first->status);
        $this->assertStringContainsString('Scheduled Banner', $first->body);
        $entry = $this->singleCacheEntry();
        $this->assertLessThanOrEqual($maxUntilMidnight, (int) ($entry['meta']['lifetime'] ?? PHP_INT_MAX));
        $this->assertSame(gmdate('Y-m-d'), $entry['meta']['day'] ?? null);

        $db->queryCount = 0;
        $hit = $this->get('/banner');
        $this->assertSame('talea', $hit->headers['X-Cache'] ?? null);
        $this->assertSame(1, $db->queryCount);

        // Future date-conditioned element (hidden today, must still be day-bound so it appears tomorrow)
        $this->emptyCache();
        Cache::clear();
        $futureBuild = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            [
                'type' => 'heading',
                'tag' => 'h1',
                'conditions' => ['from' => $tomorrow],
                'content' => ['text' => 'Starts Tomorrow'],
            ],
            ['type' => 'text', 'content' => ['html' => '<p>Always shown.</p>']],
        ]])[0]);
        $db->insert('pages', [
            'slug' => 'upcoming',
            'title' => 'Upcoming',
            'text' => '<p>Always shown.</p>',
            'build' => $futureBuild,
            'visible' => 1,
            'in_menu' => 1,
            'language' => '',
        ]);

        $futureRes = $this->get('/upcoming');
        $this->assertSame(200, $futureRes->status);
        $this->assertStringNotContainsString('Starts Tomorrow', $futureRes->body);
        $futureEntry = $this->singleCacheEntry();
        $this->assertSame(gmdate('Y-m-d'), $futureEntry['meta']['day'] ?? null);

        // Notice board collection item
        $this->emptyCache();
        Cache::clear();
        $noticeTemplate = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            ['type' => 'heading', 'tag' => 'h1', 'content' => ['text' => '{{name}}']],
            ['type' => 'text', 'content' => ['html' => '<p><strong>{{notice_status}}</strong></p>']],
        ]])[0]);
        $collectionId = $db->insert('collections', [
            'name' => 'Notice Board',
            'slug' => 'notices',
            'preset' => Notices::PRESET,
            'detail' => 1,
            'fields' => json_encode([
                ['key' => 'posted', 'label' => 'Posted on', 'type' => 'date'],
                ['key' => 'taken_down', 'label' => 'Taken down on', 'type' => 'date'],
            ]),
            'build' => $noticeTemplate,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $db->insert('collection_items', [
            'collection_id' => $collectionId,
            'name' => 'Budget 2026',
            'slug' => 'budget-2026',
            'language' => '',
            'visible' => 1,
            'data' => json_encode(['posted' => $yesterday, 'taken_down' => $tomorrow]),
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $noticeFirst = $this->get('/notices/budget-2026');
        $this->assertSame(200, $noticeFirst->status);
        $this->assertStringContainsString('Budget 2026', $noticeFirst->body);
        $noticeEntry = $this->singleCacheEntry();
        $this->assertLessThanOrEqual($maxUntilMidnight, (int) ($noticeEntry['meta']['lifetime'] ?? PHP_INT_MAX));
        $this->assertSame(gmdate('Y-m-d'), $noticeEntry['meta']['day'] ?? null);

        $db->queryCount = 0;
        $noticeHit = $this->get('/notices/budget-2026');
        $this->assertSame('talea', $noticeHit->headers['X-Cache'] ?? null);
        $this->assertSame(1, $db->queryCount);
    }

    public function testPerRequestConditionsStillBypassCache(): void
    {
        $db = $this->db();
        $yesterday = gmdate('Y-m-d', strtotime('-1 day'));

        $cases = [
            'signed-in-only' => ['signed_in' => 'no'],
            'utm-param-only' => ['url_parameter' => ['name' => 'utm_campaign', 'value' => 'spring']],
            'date-plus-signed-in' => ['from' => $yesterday, 'signed_in' => 'no'],
        ];

        foreach ($cases as $slug => $conditions) {
            $this->emptyCache();
            Cache::clear();
            $build = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
                [
                    'type' => 'text',
                    'conditions' => $conditions,
                    'content' => ['html' => '<p>Dynamic block.</p>'],
                ],
            ]])[0]);
            $db->insert('pages', [
                'slug' => $slug,
                'title' => ucfirst($slug),
                'text' => '<p>Dynamic block.</p>',
                'build' => $build,
                'visible' => 1,
                'in_menu' => 1,
                'language' => '',
            ]);

            $first = $this->get('/' . $slug);
            $this->assertSame(200, $first->status, $slug);
            $this->assertSame([], glob(Cache::folder() . '/*.html') ?: [], $slug . ' must not write a cache file');

            $second = $this->get('/' . $slug);
            $this->assertSame(200, $second->status, $slug);
            $this->assertArrayNotHasKey('X-Cache', $second->headers, $slug . ' must not be served from cache');
        }
    }
}
