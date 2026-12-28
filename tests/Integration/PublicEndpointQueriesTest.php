<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Context;
use Talea\Builder\Elements\News as NewsElement;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Conversions;
use Talea\Core\FormLinks;
use Talea\Core\Language;
use Talea\Core\NotFound;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Core\WebVitals;
use Talea\Front\Kernel;
use Talea\Front\NewsRepository;
use Talea\Front\Stats;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies the hot public-endpoint query optimizations:
 *  - composite (language, slug) seeks with cross-language fallback in NewsRepository, Elements\News and FormLinkPages,
 *  - PK point lookups on stats_pages in WebVitals and Conversions,
 *  - Stats::view() new-visitor shortcut (while keeping Antispam::tally()) and Stats::countingChange() LIMIT 1,
 *  - Kernel::notFound() PK-first check skipping COUNT(*) on repeat 404s while preserving spike thresholds and the 2000-row cap.
 */
#[Group('integration')]
final class PublicEndpointQueriesTest extends DatabaseTestCase
{
    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedGet = [];

    /** @var array<string, mixed> */
    private array $savedPost = [];

    /** @var array<string, mixed> */
    private array $savedCookie = [];

    /** @var list<string> */
    private array $tallyKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedPost = $_POST;
        $this->savedCookie = $_COOKIE;
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];

        $settings = new Settings($this->db());
        $settings->set('site_url', 'http://localhost');
        $settings->set('page_cache', '0');
        $settings->set('languages', 'de');
        $settings->set('secret_key', bin2hex(random_bytes(32)));
        Language::setSite($settings, Language::defaults($settings));
    }

    protected function tearDown(): void
    {
        $folder = Antispam::limitsFolder();
        foreach ($this->tallyKeys as $key) {
            foreach (glob($folder . '/view-*-' . substr(hash('sha256', $key), 0, 24)) ?: [] as $file) {
                @unlink($file);
            }
        }
        $this->tallyKeys = [];
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        $_COOKIE = $this->savedCookie;
        parent::tearDown();
    }

    /** @param array<string, string> $post @param array<string, string> $serverExtra */
    private function makeApp(string $method, string $uri, array $post = [], array $serverExtra = []): App
    {
        $_GET = [];
        $_POST = $post;
        $_COOKIE = [];
        $_SERVER = $serverExtra + [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'localhost',
            'SCRIPT_NAME' => '/index.php',
            'REMOTE_ADDR' => '198.51.100.42',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36',
        ];
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return $app;
    }

    public function testNewsBySlugUsesCompositeSeekAndPreservesCrossLanguageFallback(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $catDefault = $db->insert('categories', ['name' => 'General', 'slug' => 'general', 'description' => '', 'language' => '']);
        $catDe = $db->insert('categories', ['name' => 'Allgemein', 'slug' => 'general', 'description' => '', 'language' => 'de']);

        // Shared slug published in both languages
        $db->insert('news', [
            'slug' => 'shared-post', 'title' => 'Default Post', 'intro' => '', 'text' => '',
            'category_id' => $catDefault, 'published_at' => '2026-01-01 10:00:00', 'visible' => true, 'language' => '',
        ]);
        $db->insert('news', [
            'slug' => 'shared-post', 'title' => 'German Post', 'intro' => '', 'text' => '',
            'category_id' => $catDe, 'published_at' => '2026-01-01 10:00:00', 'visible' => true, 'language' => 'de',
        ]);

        // Only published in German (missing in default language)
        $db->insert('news', [
            'slug' => 'only-german', 'title' => 'Only German', 'intro' => '', 'text' => '',
            'category_id' => $catDe, 'published_at' => '2026-01-01 10:00:00', 'visible' => true, 'language' => 'de',
        ]);

        // Unpublished in default language, published in German
        $db->insert('news', [
            'slug' => 'draft-default', 'title' => 'Draft Default', 'intro' => '', 'text' => '',
            'category_id' => $catDefault, 'published_at' => '2026-01-01 10:00:00', 'visible' => false, 'language' => '',
        ]);
        $db->insert('news', [
            'slug' => 'draft-default', 'title' => 'Published German', 'intro' => '', 'text' => '',
            'category_id' => $catDe, 'published_at' => '2026-01-01 10:00:00', 'visible' => true, 'language' => 'de',
        ]);

        $repo = new NewsRepository($db, $settings);

        // Current-language hit: single composite index seek (no image => exactly 1 query)
        $before = $db->queryCount;
        $hit = $repo->bySlug('shared-post');
        $this->assertSame(1, $db->queryCount - $before, 'current-language bySlug runs a single query');
        $this->assertNotNull($hit);
        $this->assertSame('Default Post', $hit['title']);
        $this->assertSame('', $hit['language']);

        // Missing in current language: falls back to German for 301 redirect
        $before = $db->queryCount;
        $fallback = $repo->bySlug('only-german');
        $this->assertSame(2, $db->queryCount - $before, 'cross-language fallback runs primary seek then fallback');
        $this->assertNotNull($fallback);
        $this->assertSame('Only German', $fallback['title']);
        $this->assertSame('de', $fallback['language']);

        // Unpublished in current language: falls back to published German item
        $unpublishedFallback = $repo->bySlug('draft-default');
        $this->assertNotNull($unpublishedFallback);
        $this->assertSame('Published German', $unpublishedFallback['title']);
        $this->assertSame('de', $unpublishedFallback['language']);

        // Preview mode ($includeUnpublished = true): hits current-language draft directly in 1 query
        $before = $db->queryCount;
        $preview = $repo->bySlug('draft-default', true);
        $this->assertSame(1, $db->queryCount - $before);
        $this->assertNotNull($preview);
        $this->assertSame('Draft Default', $preview['title']);
        $this->assertSame('', $preview['language']);

        if ($this->isSqlite()) {
            $plan = implode(' | ', array_column($db->all(
                'EXPLAIN QUERY PLAN SELECT c.* FROM {news} c WHERE c.language = ? AND c.slug = ? AND c.deleted_at IS NULL AND c.visible = TRUE AND c.published_at <= NOW() LIMIT 1',
                ['', 'shared-post'],
            ), 'detail'));
            $this->assertStringContainsString('uq_news_language_slug', $plan);
            $this->assertStringNotContainsString('TEMP B-TREE', $plan);
        }
    }

    public function testNewsElementAndFormLinkPageSeekCompositeSlugWithFallback(): void
    {
        $db = $this->db();
        $catDefault = $db->insert('categories', ['name' => 'Updates', 'slug' => 'updates', 'description' => '', 'language' => '']);
        $catDe = $db->insert('categories', ['name' => 'Neuigkeiten', 'slug' => 'updates', 'description' => '', 'language' => 'de']);
        $catOnlyDe = $db->insert('categories', ['name' => 'Nur DE', 'slug' => 'nur-de', 'description' => '', 'language' => 'de']);

        $db->insert('news', [
            'slug' => 'default-update', 'title' => 'Default Update', 'intro' => 'Hello', 'text' => '',
            'category_id' => $catDefault, 'published_at' => '2026-01-01 10:00:00', 'visible' => true, 'language' => '',
        ]);
        $db->insert('news', [
            'slug' => 'de-update', 'title' => 'German Update', 'intro' => 'Hallo', 'text' => '',
            'category_id' => $catDe, 'published_at' => '2026-01-01 10:00:00', 'visible' => true, 'language' => 'de',
        ]);
        $db->insert('news', [
            'slug' => 'de-only-item', 'title' => 'German Only Item', 'intro' => 'Hallo', 'text' => '',
            'category_id' => $catOnlyDe, 'published_at' => '2026-01-01 10:00:00', 'visible' => true, 'language' => 'de',
        ]);

        // Elements\News: prefers current-language category in 1 category query, falls back when slug only exists in another language
        $app = $this->makeApp('GET', '/');
        $ctx = new Context($app);
        $app->settings()->get('site_url');
        $ctx->url('news/warm');
        $before = $db->queryCount;
        $html = NewsElement::render(['content' => ['heading' => '', 'count' => 3, 'category' => 'updates', 'images' => false]], '', '', $ctx);
        $hitQueries = $db->queryCount - $before;
        $this->assertStringContainsString('Default Update', $html);
        $this->assertStringNotContainsString('German Update', $html);

        $before = $db->queryCount;
        NewsElement::render(['content' => ['heading' => '', 'count' => 3, 'category' => 'nur-de', 'images' => false]], '', '', $ctx);
        $fallbackQueries = $db->queryCount - $before;
        $this->assertSame(2, $hitQueries, 'current-language category runs 1 category seek + 1 news query');
        $this->assertSame(3, $fallbackQueries, 'missing current-language category falls back across languages');

        // FormLinkPages: prefers current-language link page and falls back to another language
        $defaultBuild = json_encode(['v' => 1, 'children' => [['id' => 't1', 'type' => 'text', 'tag' => 'div', 'content' => ['html' => '<p>Default Link Page for {name}</p>'], 'style' => [], 'classes' => []]]], JSON_THROW_ON_ERROR);
        $deBuild = json_encode(['v' => 1, 'children' => [['id' => 't2', 'type' => 'text', 'tag' => 'div', 'content' => ['html' => '<p>German Link Page for {name}</p>'], 'style' => [], 'classes' => []]]], JSON_THROW_ON_ERROR);
        $db->insert('pages', ['slug' => 'invite', 'title' => 'Invite EN', 'text' => '', 'build' => $defaultBuild, 'visible' => true, 'language' => '']);
        $db->insert('pages', ['slug' => 'invite', 'title' => 'Invite DE', 'text' => '', 'build' => $deBuild, 'visible' => true, 'language' => 'de']);
        $db->insert('pages', ['slug' => 'only-de-invite', 'title' => 'Only DE', 'text' => '', 'build' => $deBuild, 'visible' => true, 'language' => 'de']);

        $makeFormAndToken = function (string $linkPage) use ($db, $app): string {
            $formBuild = json_encode(['v' => 1, 'children' => [['id' => 'f1', 'type' => 'form', 'tag' => 'form', 'content' => ['access' => 'link', 'link_page' => $linkPage, 'fields' => []], 'style' => [], 'classes' => []]]], JSON_THROW_ON_ERROR);
            $formId = $db->insert('forms', ['name' => 'Invite Form ' . $linkPage, 'build' => $formBuild, 'created_at' => date('Y-m-d H:i:s')]);
            $form = $db->one('SELECT * FROM {forms} WHERE form_id = ?', [$formId]);
            $created = FormLinks::create($app, (array) $form, 0, false, 'Ada Lovelace');

            return basename((string) parse_url($created['link'], PHP_URL_PATH));
        };

        $tokenShared = $makeFormAndToken('/invite');
        $resShared = (new Kernel($this->makeApp('GET', '/_f/' . $tokenShared)))->handle();
        $this->assertSame(200, $resShared->status);
        $this->assertStringContainsString('Default Link Page for Ada Lovelace', $resShared->body);

        $tokenFallback = $makeFormAndToken('/only-de-invite');
        $resFallback = (new Kernel($this->makeApp('GET', '/_f/' . $tokenFallback)))->handle();
        $this->assertSame(200, $resFallback->status);
        $this->assertStringContainsString('German Link Page for Ada Lovelace', $resFallback->body);
    }

    public function testWebVitalsAndConversionsAcceptTodayAndYesterdayAndRejectUnknownPaths(): void
    {
        $db = $this->db();
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $twoDaysAgo = date('Y-m-d', strtotime('-2 days'));

        $db->insert('stats_pages', ['day' => $today, 'path' => '/today-page', 'views' => 1]);
        $db->insert('stats_pages', ['day' => $yesterday, 'path' => '/yesterday-page', 'views' => 1]);
        $db->insert('stats_pages', ['day' => $twoDaysAgo, 'path' => '/old-page', 'views' => 1]);

        foreach (['/today-page', '/yesterday-page', '/old-page', '/never-seen'] as $i => $path) {
            $ip = '198.51.100.' . (10 + $i);
            $vRes = WebVitals::record($this->makeApp('POST', '/vitals', ['path' => $path, 'lcp' => '1500'], ['REMOTE_ADDR' => $ip]));
            $this->assertSame(204, $vRes->status);

            $cRes = Conversions::record($this->makeApp('POST', '/conversion', ['path' => $path, 'type' => 'tel'], ['REMOTE_ADDR' => $ip]));
            $this->assertSame(204, $cRes->status);
        }

        $vitalsPaths = array_column($db->all('SELECT DISTINCT path FROM {web_vitals} ORDER BY path'), 'path');
        $this->assertSame(['/today-page', '/yesterday-page'], $vitalsPaths);

        $conversionPaths = array_column($db->all('SELECT DISTINCT path FROM {stats_conversions} ORDER BY path'), 'path');
        $this->assertSame(['/today-page', '/yesterday-page'], $conversionPaths);

        if ($this->isSqlite()) {
            $plan = implode(' | ', array_column($db->all(
                'EXPLAIN QUERY PLAN SELECT 1 FROM {stats_pages} WHERE day IN (?, ?) AND path = ? LIMIT 1',
                [$today, $yesterday, '/today-page'],
            ), 'detail'));
            $this->assertStringContainsString('day=?', $plan);
            $this->assertStringContainsString('path=?', $plan);
        }
    }

    public function testStatsViewNewVisitorSavesTwoQueriesTalliesAndIncrementsOnSecondView(): void
    {
        $db = $this->db();
        $today = date('Y-m-d');
        $ip = '203.0.113.77';
        $ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36';

        $sigApp = $this->makeApp('GET', '/landing', [], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
        $sig = Stats::viewSignature($sigApp, '/landing', '');
        $salt = (new Antispam($db, $sigApp->settings()))->key() . $today;
        $hash = substr(hash('sha256', $salt . '|' . $ip . '|' . $ua), 0, 32);
        $this->tallyKeys[] = $hash;

        // 1st view (new visitor): skips UPDATE + SELECT on stats_visitors -> 4 queries (or 7 if 1/200 cleanup fires), never 6/9
        $app1 = $this->makeApp('POST', '/_view', ['path' => '/landing', 'news' => '', 'sig' => $sig, 'ref' => '', 'query' => ''], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
        $app1->settings()->get('site_url'); // warm settings cache before measuring Stats::view queries
        $before = $db->queryCount;
        $res1 = Stats::view($app1);
        $newVisitorQueries = $db->queryCount - $before;

        $this->assertSame(204, $res1->status);
        $this->assertContains($newVisitorQueries, [4, 7], 'new visitor skips UPDATE and SELECT on stats_visitors (saves 2 queries)');

        $visitor = $db->one('SELECT views, machine FROM {stats_visitors} WHERE day = ? AND visitor_hash = ?', [$today, $hash]);
        $this->assertNotNull($visitor);
        $this->assertSame(1, (int) $visitor['views']);
        $this->assertSame(0, (int) $visitor['machine']);

        // 2nd view (returning visitor): increments views cleanly to 2 without bumping visits
        $app2 = $this->makeApp('POST', '/_view', ['path' => '/landing', 'news' => '', 'sig' => $sig, 'ref' => '', 'query' => ''], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
        $app2->settings()->get('site_url');
        $before = $db->queryCount;
        $res2 = Stats::view($app2);
        $repeatVisitorQueries = $db->queryCount - $before;

        $this->assertSame(204, $res2->status);
        $this->assertContains($repeatVisitorQueries, [4, 7]);

        $visitor = $db->one('SELECT views, machine FROM {stats_visitors} WHERE day = ? AND visitor_hash = ?', [$today, $hash]);
        $this->assertSame(2, (int) $visitor['views']);
        $dayRow = $db->one('SELECT visits, views FROM {stats_days} WHERE day = ?', [$today]);
        $this->assertSame(1, (int) $dayRow['visits']);
        $this->assertSame(2, (int) $dayRow['views']);

        // Verify the 1st view ran Antispam::tally(): views 3..9 succeed (total 9 views), view 10 (= MACHINE_VIEWS) triggers machine flag
        for ($n = 3; $n <= Stats::MACHINE_VIEWS; $n++) {
            $appN = $this->makeApp('POST', '/_view', ['path' => '/landing', 'news' => '', 'sig' => $sig, 'ref' => '', 'query' => ''], ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $ua]);
            Stats::view($appN);
        }
        $visitorAfterBurst = $db->one('SELECT views, machine FROM {stats_visitors} WHERE day = ? AND visitor_hash = ?', [$today, $hash]);
        $this->assertSame(1, (int) $visitorAfterBurst['machine'], 'burst starting from 1st new-visitor view must trigger machine detection at exact MACHINE_VIEWS');
        $dayAfterBurst = $db->one('SELECT views FROM {stats_days} WHERE day = ?', [$today]);
        $this->assertSame(Stats::MACHINE_VIEWS - 1, (int) $dayAfterBurst['views'], 'exact MACHINE_VIEWS-th request is dropped as machine');
    }

    public function testStatsCountingChangeUsesExistenceCheck(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $cutoff = '2026-06-01';
        $settings->set('stats_counting_since', $cutoff);

        // Only rows on or after cutoff => null
        $db->insert('stats_days', ['day' => $cutoff, 'visits' => 5, 'views' => 10]);
        $this->assertNull(Stats::countingChange($db, $settings));

        // Add older row => returns cutoff
        $db->insert('stats_days', ['day' => '2026-05-31', 'visits' => 3, 'views' => 7]);
        $this->assertSame($cutoff, Stats::countingChange($db, $settings));
    }

    public function testNotFoundSkipsCountOnRepeat404AndTriggersSpikeAtExactThreshold(): void
    {
        $db = $this->db();
        $settings = new Settings($db);
        $homeId = $db->insert('pages', ['slug' => 'home', 'title' => 'Home', 'text' => '<p>Home</p>', 'visible' => true, 'in_menu' => true, 'language' => '']);
        $settings->set('home_page', (string) $homeId);

        // Pre-seed a repeat 404 path at count = SPIKE - 2 (18)
        $now = date('Y-m-d H:i:s');
        $db->insert('not_found', ['path' => 'repeat-target', 'count' => NotFound::SPIKE - 2, 'last_seen_at' => $now, 'first_seen_at' => $now, 'referrer' => '']);

        // Warm up once, then measure baseline query count on a bot path (skips the not_found tracking block completely)
        (new Kernel($this->makeApp('GET', '/wp-login.php')))->notFound();
        $botKernel = new Kernel($this->makeApp('GET', '/wp-login.php'));
        $before = $db->queryCount;
        $botKernel->notFound();
        $botBaseline = $db->queryCount - $before;

        // 19th hit (SPIKE - 1): repeat path => exactly 2 not_found queries (PK SELECT count + upsert), no COUNT(*), no spike event yet
        $k19 = new Kernel($this->makeApp('GET', '/repeat-target'));
        $before = $db->queryCount;
        $res19 = $k19->notFound();
        $this->assertSame(404, $res19->status);
        $this->assertSame($botBaseline + 2, $db->queryCount - $before, 'repeat 404 runs only PK SELECT count + upsert');
        $this->assertSame(NotFound::SPIKE - 1, (int) $db->value('SELECT count FROM {not_found} WHERE path = ?', ['repeat-target']));
        $this->assertSame(0, (int) $db->value("SELECT COUNT(*) FROM {events} WHERE type = 'notfound.spike'"));

        // 20th hit (exact SPIKE): triggers notfound.spike once
        $k20 = new Kernel($this->makeApp('GET', '/repeat-target'));
        $k20->notFound();
        $this->assertSame(NotFound::SPIKE, (int) $db->value('SELECT count FROM {not_found} WHERE path = ?', ['repeat-target']));
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {events} WHERE type = 'notfound.spike'"));

        // 21st hit (SPIKE + 1): still only 2 not_found queries and does NOT emit a second spike event
        $k21 = new Kernel($this->makeApp('GET', '/repeat-target'));
        $before = $db->queryCount;
        $k21->notFound();
        $this->assertSame($botBaseline + 2, $db->queryCount - $before);
        $this->assertSame(NotFound::SPIKE + 1, (int) $db->value('SELECT count FROM {not_found} WHERE path = ?', ['repeat-target']));
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {events} WHERE type = 'notfound.spike'"));

        // Fill table to the 2000-row cap: repeat 404 STILL runs only 2 queries and increments; brand-new 404 is rejected
        $stmt = $db->pdo()->prepare($db->sql('INSERT INTO {not_found} (path, count, last_seen_at, first_seen_at, referrer) VALUES (?, 1, ?, ?, ?)'));
        for ($i = 1; $i <= 2000; $i++) {
            $stmt->execute(["cap-fill-$i", $now, $now, '']);
        }

        $kRepeatAtCap = new Kernel($this->makeApp('GET', '/repeat-target'));
        $before = $db->queryCount;
        $kRepeatAtCap->notFound();
        $this->assertSame($botBaseline + 2, $db->queryCount - $before, 'repeat 404 at 2000-row cap still runs only PK SELECT count + upsert');
        $this->assertSame(NotFound::SPIKE + 2, (int) $db->value('SELECT count FROM {not_found} WHERE path = ?', ['repeat-target']));

        $kBrandNewAtCap = new Kernel($this->makeApp('GET', '/brand-new-over-cap'));
        $before = $db->queryCount;
        $kBrandNewAtCap->notFound();
        $this->assertSame($botBaseline + 2, $db->queryCount - $before, 'brand-new 404 at cap runs PK SELECT count + COUNT(*) and skips upsert');
        $this->assertNull($db->value('SELECT 1 FROM {not_found} WHERE path = ?', ['brand-new-over-cap']));
    }
}
