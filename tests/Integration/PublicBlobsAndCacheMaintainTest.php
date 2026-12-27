<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Build;
use Talea\Builder\Collections;
use Talea\Builder\Components;
use Talea\Builder\Context;
use Talea\Builder\Popups;
use Talea\Builder\Renderer;
use Talea\Core\App;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies Cache::maintain() warm fast-path, explicit public column lists omitting unused blobs
 * (Popups::forPage, Collections::items, Components::byId/builds), optional COUNT(*) skipping in
 * Collections::items / CollectionList / StoreLocator, and per-Context decoded component build memoization.
 */
#[Group('integration')]
final class PublicBlobsAndCacheMaintainTest extends DatabaseTestCase
{
    private const string SITE = 'pubblobs_';

    private string $savedTimezone = 'UTC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        Cache::useSite(self::SITE);
        $this->emptyCache();
        Cache::clear();

        $settings = new Settings($this->db());
        $settings->set('site_url', 'http://127.0.0.1:1');
        $settings->set('page_cache', '1');
        $settings->set('time_zone', 'UTC');
        $settings->set('indexing', '1');
    }

    protected function tearDown(): void
    {
        $this->emptyCache();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        date_default_timezone_set($this->savedTimezone);
        parent::tearDown();
    }

    private function emptyCache(): void
    {
        foreach (glob(Cache::folder() . '/*') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function app(): App
    {
        $req = new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'HTTP_HOST' => '127.0.0.1:1',
            'SCRIPT_NAME' => '/index.php',
        ]);
        $app = new App(['db' => $this->dbConfig()], $req, null, $this->db());
        $app->request->setOrigin('http://127.0.0.1:1');
        // Preload settings once, as Scheduler/Kernel does before maintain()
        $app->settings()->bool('page_cache');

        return $app;
    }

    public function testCacheMaintainRunsZeroQueriesWhenWarmAndRewarmsAfterClear(): void
    {
        $db = $this->db();
        $now = gmdate('Y-m-d H:i:s');
        for ($i = 1; $i <= 3; $i++) {
            $db->insert('pages', [
                'slug' => 'warm-page-' . $i,
                'title' => 'Warm Page ' . $i,
                'text' => '<p>Body ' . $i . '</p>',
                'visible' => 1,
                'in_menu' => 1,
                'language' => '',
                'updated_at' => $now,
            ]);
        }

        $app = $this->app();
        $genFile = Cache::folder() . '/generation';
        $warmedFile = Cache::folder() . '/warmed';
        touch($genFile, time() - 600);
        $key = TALEA_VERSION . ' ' . (string) file_get_contents($genFile);

        // Legacy warmed state without "done": one final sitemap check upgrades it to done=true
        file_put_contents($warmedFile, (string) json_encode(['key' => $key, 'next' => 50]));
        $db->queryCount = 0;
        $this->assertSame('warm', Cache::maintain($app, 20.0));
        $this->assertGreaterThan(0, $db->queryCount);
        $state = json_decode((string) file_get_contents($warmedFile), true);
        $this->assertIsArray($state);
        $this->assertTrue($state['done'] ?? false, 'completed warming marks done=true');

        // Subsequent warm ticks must skip sitemapXml() completely (0 DB queries)
        $db->queryCount = 0;
        $this->assertSame('warm', Cache::maintain($app, 20.0));
        $this->assertSame(0, $db->queryCount, 'warm Cache::maintain() executes 0 DB queries');

        // Clearing the cache bumps generation: within WARM_DELAY nothing runs, after WARM_DELAY it re-warms
        Cache::clear();
        $db->queryCount = 0;
        $this->assertSame('nothing to warm', Cache::maintain($app, 20.0));
        $this->assertSame(0, $db->queryCount);

        touch($genFile, time() - 600);
        $newKey = TALEA_VERSION . ' ' . (string) file_get_contents($genFile);
        $this->assertNotSame($key, $newKey);

        $db->queryCount = 0;
        $rewarmResult = Cache::maintain($app, 2.0);
        $this->assertStringStartsWith('warmed ', $rewarmResult, 'after Cache::clear(), maintain() rebuilds sitemap paths and re-warms');
        $this->assertGreaterThan(0, $db->queryCount);
        $newState = json_decode((string) file_get_contents($warmedFile), true);
        $this->assertIsArray($newState);
        $this->assertSame($newKey, $newState['key'] ?? null);
        $this->assertFalse($newState['done'] ?? true, 'incomplete warming keeps done=false so the next tick resumes');
    }

    public function testPopupsForPageOmitsBuildDraftAndPreservesRulesAndWrapper(): void
    {
        $db = $this->db();
        $now = gmdate('Y-m-d H:i:s');
        $publishedBuild = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            ['type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'Live Offer']],
        ]])[0]);
        $hugeDraft = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            ['type' => 'text', 'content' => ['html' => '<p>' . str_repeat('Draft copy ', 500) . '</p>']],
        ]])[0]);

        $db->insert('popups', [
            'name' => 'Spring Sale',
            'slug' => 'spring-sale',
            'type' => 'slide_in',
            'trigger_type' => 'scroll',
            'value' => 40,
            'rules' => json_encode(['where' => 'all', 'device' => 'desktop']),
            'frequency' => 'days',
            'days' => 14,
            'active' => 1,
            'sort_order' => 10,
            'build' => $publishedBuild,
            'build_draft' => $hugeDraft,
            'updated_at' => $now,
        ]);
        // Inactive or unpublished popups must stay excluded
        $db->insert('popups', [
            'name' => 'Draft Only',
            'slug' => 'draft-only',
            'type' => 'window',
            'trigger_type' => 'time',
            'value' => 5,
            'rules' => json_encode(Popups::defaultRules()),
            'frequency' => 'session',
            'days' => 7,
            'active' => 1,
            'build' => null,
            'build_draft' => $hugeDraft,
            'updated_at' => $now,
        ]);

        $popups = Popups::forPage($db, [
            'page_id' => 1,
            'collection' => null,
            'news' => false,
            'language' => 'en',
            'today' => gmdate('Y-m-d'),
        ]);

        $this->assertCount(1, $popups);
        $p = $popups[0];
        $this->assertArrayNotHasKey('build_draft', $p, 'Popups::forPage() omits build_draft');
        $this->assertSame($publishedBuild, $p['build']);
        $this->assertSame('Spring Sale', $p['name']);
        $this->assertSame(40, $p['value']);
        $this->assertSame(14, $p['days']);
        $this->assertSame('desktop', $p['rules']['device']);

        $wrapped = Popups::wrapper($p, '<p>Content</p>', '/popup');
        $this->assertStringContainsString('id="popup-spring-sale"', $wrapped);
        $this->assertStringContainsString('data-trigger="scroll"', $wrapped);
        $this->assertStringContainsString('data-device="desktop"', $wrapped);
    }

    public function testCollectionsItemsSkipsCountAndOmitsSearchTextInListsAndStoreLocator(): void
    {
        $db = $this->db();
        $now = gmdate('Y-m-d H:i:s');
        $colId = $db->insert('collections', [
            'name' => 'Branches',
            'slug' => 'branches',
            'preset' => 'branches',
            'fields' => json_encode([
                ['key' => 'address', 'label' => 'Address', 'type' => 'text'],
                ['key' => 'phone', 'label' => 'Phone', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text'],
                ['key' => 'location', 'label' => 'Location', 'type' => 'location'],
            ]),
            'detail' => 1,
            'updated_at' => $now,
        ]);

        for ($i = 1; $i <= 15; $i++) {
            $db->insert('collection_items', [
                'collection_id' => $colId,
                'name' => 'Branch ' . $i,
                'slug' => 'branch-' . $i,
                'data' => json_encode([
                    'address' => $i . ' Oak Ave',
                    'phone' => '+420 111 222 ' . sprintf('%03d', $i),
                    'email' => 'b' . $i . '@example.test',
                    'location' => '49.1951, 16.6068',
                ]),
                'search_text' => str_repeat('search blob text ' . $i . ' ', 100),
                'visible' => 1,
                'sort_order' => $i,
                'language' => '',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // countTotal: true runs SELECT + COUNT(*) and returns the true total (15)
        $db->queryCount = 0;
        [$pagedItems, $pagedTotal] = Collections::items($db, $colId, '', 5, countTotal: true);
        $this->assertSame(2, $db->queryCount);
        $this->assertCount(5, $pagedItems);
        $this->assertSame(15, $pagedTotal);
        $this->assertArrayNotHasKey('search_text', $pagedItems[0], 'Collections::items() omits search_text');

        // countTotal: false skips COUNT(*) and returns count($items)
        $db->queryCount = 0;
        [$unpagedItems, $unpagedTotal] = Collections::items($db, $colId, '', 5, countTotal: false);
        $this->assertSame(1, $db->queryCount, 'countTotal: false skips SELECT COUNT(*)');
        $this->assertCount(5, $unpagedItems);
        $this->assertSame(5, $unpagedTotal);
        $this->assertArrayNotHasKey('search_text', $unpagedItems[0]);

        // Non-paginated CollectionList runs 1 fewer query than paginated CollectionList
        $app = $this->app();
        $makeList = static fn (bool $pagination): array => Build::sanitize(['v' => 1, 'children' => [[
            'type' => 'collection_list',
            'content' => ['collection' => 'branches', 'count' => 5, 'pagination' => $pagination],
            'children' => [
                ['type' => 'heading', 'tag' => 'h2', 'content' => ['text' => '{{name}}']],
            ],
        ]]])[0];

        $db->queryCount = 0;
        $paginatedHtml = Renderer::html($makeList(true), new Context($app));
        $paginatedQueries = $db->queryCount;
        $this->assertStringContainsString('tl-collection-pages', $paginatedHtml);

        $db->queryCount = 0;
        $unpagedHtml = Renderer::html($makeList(false), new Context($app));
        $unpagedQueries = $db->queryCount;
        $this->assertStringNotContainsString('tl-collection-pages', $unpagedHtml);
        $this->assertStringContainsString('Branch 5', $unpagedHtml);
        $this->assertSame($paginatedQueries - 1, $unpagedQueries, 'non-paginated CollectionList skips COUNT(*)');

        // StoreLocator skips COUNT(*) (2 queries: Collections::bySlug + Collections::items)
        $locatorBuild = Build::sanitize(['v' => 1, 'children' => [[
            'type' => 'store_locator',
            'content' => ['collection' => 'branches'],
        ]]])[0];
        $db->queryCount = 0;
        $locatorHtml = Renderer::html($locatorBuild, new Context($app));
        $this->assertSame(2, $db->queryCount, 'StoreLocator runs bySlug + items without COUNT(*)');
        $this->assertStringContainsString('Branch 15', $locatorHtml);
        $this->assertStringContainsString('data-lat="49.1951"', $locatorHtml);
    }

    public function testComponentCoalesceFallbackFocusedDraftAndPerContextMemoization(): void
    {
        $db = $this->db();
        $now = gmdate('Y-m-d H:i:s');
        $app = $this->app();

        // 1. Unpublished component (build = NULL, only build_draft exists) MUST still render via COALESCE(build, build_draft)
        $draftOnlyBuild = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            ['type' => 'heading', 'tag' => 'h3', 'content' => ['text' => 'Unpublished {{label}}']],
        ]])[0]);
        $unpublishedId = $db->insert('components', [
            'name' => 'Draft Only Card',
            'properties' => json_encode([['key' => 'label', 'label' => 'Label', 'type' => 'text', 'default' => 'Default']]),
            'build' => null,
            'build_draft' => $draftOnlyBuild,
            'updated_at' => $now,
        ]);

        $unpublishedRow = Components::byId($db, $unpublishedId, false);
        $this->assertNotNull($unpublishedRow);
        $this->assertSame($draftOnlyBuild, $unpublishedRow['build'], 'COALESCE(build, build_draft) preserves unpublished fallback');
        $this->assertArrayNotHasKey('build_draft', $unpublishedRow);

        $allBuilds = Components::builds($db);
        $this->assertArrayHasKey($unpublishedId, $allBuilds, 'Components::builds() includes unpublished component via COALESCE');

        $kUnpub = new Context($app);
        $unpubHtml = Renderer::html(Build::sanitize(['v' => 1, 'children' => [[
            'type' => 'component',
            'content' => ['component' => (string) $unpublishedId, 'values' => ['label' => 'Preview']],
        ]]])[0], $kUnpub);
        $this->assertStringContainsString('Unpublished Preview', $unpubHtml);

        // 2. Published component with distinct draft: $focused renders draft ONLY on focused instance, published on siblings
        $pubBuild = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            ['type' => 'text', 'content' => ['html' => '<p>Published: {{title}}</p>']],
        ]])[0]);
        $draftBuild = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            ['type' => 'text', 'content' => ['html' => '<p>Draft: {{title}}</p>']],
        ]])[0]);
        $dualId = $db->insert('components', [
            'name' => 'Dual Card',
            'properties' => json_encode([['key' => 'title', 'label' => 'Title', 'type' => 'text', 'default' => '']]),
            'build' => $pubBuild,
            'build_draft' => $draftBuild,
            'updated_at' => $now,
        ]);

        // Unfocused instance before focused instance, and another unfocused instance after
        $threeUses = ['v' => 1, 'children' => [
            ['id' => 'use1', 'type' => 'component', 'content' => ['component' => (string) $dualId, 'values' => ['title' => 'First']]],
            ['id' => 'use2', 'type' => 'component', 'content' => ['component' => (string) $dualId, 'values' => ['title' => 'Second']]],
            ['id' => 'use3', 'type' => 'component', 'content' => ['component' => (string) $dualId, 'values' => ['title' => 'Third']]],
        ]];
        $kFocus = new Context($app);
        $kFocus->focus = [$dualId, 'use2'];
        $focusHtml = Renderer::html($threeUses, $kFocus);

        $this->assertStringContainsString('<p>Published: First</p>', $focusHtml, 'sibling before focused renders published');
        $this->assertStringContainsString('data-tl-focus', $focusHtml, 'focused instance gets focus wrapper');
        $this->assertStringContainsString('<p>Draft: Second</p>', $focusHtml, 'focused instance renders draft');
        $this->assertStringContainsString('<p>Published: Third</p>', $focusHtml, 'sibling after focused renders published');
        $this->assertArrayHasKey($dualId . ':0', $kFocus->componentBuilds);
        $this->assertArrayHasKey($dualId . ':1', $kFocus->componentBuilds);

        // Focused first instance followed by unfocused sibling
        $kFocusFirst = new Context($app);
        $kFocusFirst->focus = [$dualId, 'use1'];
        $focusFirstHtml = Renderer::html($threeUses, $kFocusFirst);
        $this->assertStringContainsString('<p>Draft: First</p>', $focusFirstHtml);
        $this->assertStringContainsString('<p>Published: Second</p>', $focusFirstHtml);

        // 3. 50-item CollectionList decodes component JSON once per Context and omits build_draft on public reads
        $colId = $db->insert('collections', [
            'name' => 'Items',
            'slug' => 'items-50',
            'fields' => json_encode([['key' => 'note', 'label' => 'Note', 'type' => 'text']]),
            'detail' => 0,
            'updated_at' => $now,
        ]);
        for ($i = 1; $i <= 50; $i++) {
            $db->insert('collection_items', [
                'collection_id' => $colId,
                'name' => 'Item ' . $i,
                'slug' => 'item-' . $i,
                'data' => json_encode(['note' => 'Note ' . $i]),
                'visible' => 1,
                'sort_order' => $i,
                'language' => '',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $listBuild = Build::sanitize(['v' => 1, 'children' => [[
            'type' => 'collection_list',
            'content' => ['collection' => 'items-50', 'count' => 50, 'pagination' => false],
            'children' => [[
                'type' => 'component',
                'content' => ['component' => (string) $dualId, 'values' => ['title' => '{{name}}']],
            ]],
        ]]])[0];

        $kList = new Context($app);
        $db->queryCount = 0;
        $listHtml = Renderer::html($listBuild, $kList);

        $this->assertSame(3, $db->queryCount, 'CollectionList (bySlug + items without COUNT) + single component load = 3 queries');
        $this->assertStringContainsString('<p>Published: Item 1</p>', $listHtml);
        $this->assertStringContainsString('<p>Published: Item 50</p>', $listHtml);
        $this->assertArrayNotHasKey('build_draft', $kList->components[$dualId], 'public render omits build_draft transfer');
        $this->assertSame([$dualId . ':0'], array_keys($kList->componentBuilds), 'exactly one decoded build memoized for all 50 cards');

        // Prove subsequent uses on the same Context reuse the memoized decoded array without calling Build::fromJson() again
        $kList->components[$dualId]['build'] = '{invalid-json';
        $reusedHtml = Renderer::html(['v' => 1, 'children' => [[
            'id' => 'extra1',
            'type' => 'component',
            'content' => ['component' => (string) $dualId, 'values' => ['title' => 'Reused']],
        ]]], $kList);
        $this->assertStringContainsString('<p>Published: Reused</p>', $reusedHtml, 'subsequent use reuses memoized decoded build without re-parsing JSON');

        // Prove memoization is scoped to Context (not static): a fresh Context sees updated DB content
        $updatedPub = Build::toJson(Build::sanitize(['v' => 1, 'children' => [
            ['type' => 'text', 'content' => ['html' => '<p>Updated: {{title}}</p>']],
        ]])[0]);
        $db->update('components', ['build' => $updatedPub], ['component_id' => $dualId]);
        $freshHtml = Renderer::html(['v' => 1, 'children' => [[
            'id' => 'extra2',
            'type' => 'component',
            'content' => ['component' => (string) $dualId, 'values' => ['title' => 'Fresh']],
        ]]], new Context($app));
        $this->assertStringContainsString('<p>Updated: Fresh</p>', $freshHtml, 'fresh Context loads updated component build (no stale static cache)');
    }
}
