<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Audit;
use Talea\Core\Events;
use Talea\Core\Facts;
use Talea\Core\InternalLinks;
use Talea\Core\Links;
use Talea\Core\Request;
use Talea\Core\Routes;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

#[CoversClass(Audit::class)]
#[CoversClass(InternalLinks::class)]
#[CoversClass(Links::class)]
#[CoversClass(Facts::class)]
#[CoversClass(Events::class)]
final class AuditQueryBudgetTest extends DatabaseTestCase
{
    private const string SITE = 'audit_query_budget_';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite(self::SITE);
        $this->emptyCache();
        Cache::clear();
    }

    protected function tearDown(): void
    {
        $this->emptyCache();
        @rmdir(Cache::folder());
        Cache::useSite(null);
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
        $app = new App(['db' => $this->dbConfig()], new Request([], [], ['HTTP_HOST' => 'example.test', 'HTTPS' => 'on']));
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return $app;
    }

    /** Builds a minimal valid builder JSON tree with a heading, text and button. */
    private function sampleBuild(string $id, string $heading, string $html, string $buttonText = 'Open page', string $link = '/home'): string
    {
        return (string) json_encode([
            'v' => 1,
            'children' => [[
                'id' => "sec_{$id}",
                'type' => 'section',
                'tag' => 'section',
                'content' => [],
                'style' => [],
                'classes' => [],
                'children' => [
                    ['id' => "h_{$id}", 'type' => 'heading', 'tag' => 'h1', 'content' => ['text' => $heading], 'style' => [], 'classes' => [], 'children' => []],
                    ['id' => "t_{$id}", 'type' => 'text', 'tag' => 'div', 'content' => ['html' => $html], 'style' => [], 'classes' => [], 'children' => []],
                    ['id' => "b_{$id}", 'type' => 'button', 'tag' => 'a', 'content' => ['text' => $buttonText, 'link' => $link], 'style' => [], 'classes' => [], 'children' => []],
                ],
            ]],
        ], JSON_UNESCAPED_SLASHES);
    }

    public function testAuditRunOutputAndBoundedQueryCount(): void
    {
        $app = $this->app();
        $db = $app->db();
        $app->settings()->set('extensions', 'news,short_links,stats');
        $app->settings()->set('site_url', 'https://example.test');
        $now = date('Y-m-d H:i:s');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $in10Days = date('Y-m-d', strtotime('+10 days'));

        $adminId = $db->insert('users', [
            'username' => 'admin1',
            'email' => 'admin1@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'name' => 'Admin One',
            'admin' => 2,
            'confirmed_at' => date('Y-m-d H:i:s', strtotime('-120 days')),
        ]);
        $adminPublicId = (string) $db->value('SELECT public_id FROM {users} WHERE user_id = ?', [$adminId]);

        $catId = $db->insert('categories', ['name' => 'News', 'slug' => 'general', 'description' => '']);

        $homeId = $db->insert('pages', [
            'slug' => 'home',
            'title' => 'Home',
            'description' => 'Home description',
            'text' => 'Home text',
            'build' => $this->sampleBuild('home', 'Welcome', '<p>Welcome to our site.</p>', 'Go home', '/home'),
            'visible' => 1,
        ]);
        $app->settings()->set('home_page', (string) $homeId);

        $issuePageId = $db->insert('pages', [
            'slug' => 'services',
            'title' => 'Duplicate Title',
            'description' => '',
            'text' => '',
            'build' => $this->sampleBuild('srv', 'Services', '<p><a href="/missing-target">click here</a> [Placeholder]</p>', 'Click here', '/home'),
            'visible' => 1,
            'review_by' => $yesterday,
        ]);
        $issuePagePublicId = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$issuePageId]);

        $db->insert('pages', [
            'slug' => 'services-copy',
            'title' => 'Duplicate Title',
            'description' => 'Has description',
            'text' => '<p>Plain text page with <a href="/home">home link</a>.</p>',
            'build' => null,
            'visible' => 1,
        ]);
        $hiddenPageId = $db->insert('pages', [
            'slug' => 'hidden-page',
            'title' => 'Hidden',
            'description' => '',
            'text' => '<p>Hidden</p>',
            'visible' => 0,
        ]);

        $newsId = $db->insert('news', [
            'slug' => 'launch',
            'title' => 'Launch',
            'intro' => '<p>Intro [Placeholder]</p>',
            'text' => '<p><a href="/home">read more</a></p>',
            'category_id' => $catId,
            'published_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
            'visible' => 1,
            'review_by' => $yesterday,
        ]);
        $newsPublicId = (string) $db->value('SELECT public_id FROM {news} WHERE news_id = ?', [$newsId]);
        $futureNewsId = $db->insert('news', [
            'slug' => 'future-news',
            'title' => 'Future',
            'intro' => '<p>Scheduled</p>',
            'text' => '<p>Later</p>',
            'category_id' => $catId,
            'published_at' => date('Y-m-d H:i:s', strtotime('+2 days')),
            'visible' => 1,
        ]);

        $fields = (string) json_encode([['key' => 'summary', 'label' => 'Summary', 'type' => 'lines']]);
        $colId = $db->insert('collections', [
            'name' => 'Cases',
            'slug' => 'cases',
            'fields' => $fields,
            'detail' => 1,
            'build' => $this->sampleBuild('col', 'Case', '<p>Template</p>'),
        ]);
        $colPublicId = (string) $db->value('SELECT public_id FROM {collections} WHERE collection_id = ?', [$colId]);
        $db->insert('collection_templates', ['collection_id' => $colId, 'language' => 'de', 'build' => $this->sampleBuild('colde', 'Fall', '<p>DE</p>')]);

        $redirectColId = $db->insert('collections', [
            'name' => 'Archive',
            'slug' => 'archive',
            'fields' => $fields,
            'detail' => 1,
            'hidden_redirect' => '/home',
        ]);
        $jobsColId = $db->insert('collections', ['name' => 'Jobs', 'slug' => 'jobs', 'fields' => $fields, 'detail' => 1, 'preset' => 'jobs']);
        $docsColId = $db->insert('collections', ['name' => 'Docs', 'slug' => 'docs', 'fields' => $fields, 'detail' => 1, 'preset' => 'documents']);

        $itemId = $db->insert('collection_items', [
            'collection_id' => $colId,
            'name' => 'Case One',
            'slug' => 'case-one',
            'description' => '',
            'data' => (string) json_encode(['summary' => '']),
            'visible' => 1,
            'review_by' => $yesterday,
            'created_at' => $now,
        ]);
        $itemPublicId = (string) $db->value('SELECT public_id FROM {collection_items} WHERE item_id = ?', [$itemId]);

        $hiddenItemNoRedirect = $db->insert('collection_items', [
            'collection_id' => $colId,
            'name' => 'Hidden Case',
            'slug' => 'hidden-case',
            'data' => '{}',
            'visible' => 0,
            'created_at' => $now,
        ]);
        $hiddenItemWithRedirect = $db->insert('collection_items', [
            'collection_id' => $redirectColId,
            'name' => 'Redirected Case',
            'slug' => 'redirected-case',
            'data' => '{}',
            'visible' => 0,
            'created_at' => $now,
        ]);
        $db->insert('collection_items', ['collection_id' => $jobsColId, 'name' => 'Engineer', 'slug' => 'engineer', 'data' => '{}', 'visible' => 1, 'created_at' => $now]);
        $db->insert('collection_items', ['collection_id' => $docsColId, 'name' => 'Policy', 'slug' => 'policy', 'data' => '{}', 'visible' => 1, 'valid_until' => $in10Days, 'created_at' => $now]);

        $db->insert('components', ['name' => 'Comp 1', 'properties' => '[]', 'build' => $this->sampleBuild('c1', 'Comp', '<p>Comp</p>')]);
        $popupId = $db->insert('popups', ['name' => 'Pop 1', 'slug' => 'pop-1', 'rules' => '{}', 'active' => 1, 'review_by' => $yesterday, 'build' => $this->sampleBuild('p1', 'Pop', '<p>Pop</p>')]);
        $popupPublicId = (string) $db->value('SELECT public_id FROM {popups} WHERE popup_id = ?', [$popupId]);

        // Short links covering every branch of reachability and expiry
        $db->insert('short_links', ['path' => 'ok-page', 'target_type' => 'page', 'target_id' => $homeId, 'created_at' => $now]);
        $db->insert('short_links', ['path' => 'bad-page', 'target_type' => 'page', 'target_id' => $hiddenPageId, 'created_at' => $now]);
        $db->insert('short_links', ['path' => 'ok-news', 'target_type' => 'news', 'target_id' => $newsId, 'created_at' => $now]);
        $db->insert('short_links', ['path' => 'bad-news', 'target_type' => 'news', 'target_id' => $futureNewsId, 'created_at' => $now]);
        $db->insert('short_links', ['path' => 'ok-item', 'target_type' => 'item', 'target_id' => $itemId, 'created_at' => $now]);
        $db->insert('short_links', ['path' => 'ok-redirect-item', 'target_type' => 'item', 'target_id' => $hiddenItemWithRedirect, 'created_at' => $now]);
        $db->insert('short_links', ['path' => 'bad-item', 'target_type' => 'item', 'target_id' => $hiddenItemNoRedirect, 'created_at' => $now]);
        $db->insert('short_links', ['path' => 'expired-url', 'target_type' => 'url', 'target_url' => '/home', 'expires_at' => date('Y-m-d H:i:s', strtotime('-1 day')), 'created_at' => $now]);

        // Clear the page/orphan cache so Audit::run() measures full uncached execution including InternalLinks::compute()
        Cache::clear();
        Facts::all($app);
        Routes::publicPath('news', $db);
        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $db->queryCount = 0;
        $audit = new Audit($app);
        $findings = $audit->run();
        $baseQueries = $db->queryCount;

        // Verify expected findings and public_id edit links
        $kinds = array_values(array_unique(array_column($findings, 'kind')));
        foreach (['sample', 'short_link', 'link', 'orphan', 'description', 'title', 'review', 'job', 'document', 'accessibility', 'handover'] as $expectedKind) {
            $this->assertContains($expectedKind, $kinds, "Expected finding kind: {$expectedKind}");
        }

        $shortLinkWheres = array_column(array_filter($findings, static fn (array $f): bool => $f['kind'] === 'short_link'), 'where');
        $this->assertSame(['/bad-page', '/bad-news', '/bad-item', '/expired-url'], array_values($shortLinkWheres));

        $edits = array_column($findings, 'edit');
        $this->assertNotEmpty(array_filter($edits, static fn (string $e): bool => str_contains($e, $issuePagePublicId)), 'page public_id in edit URL');
        $this->assertNotEmpty(array_filter($edits, static fn (string $e): bool => str_contains($e, $newsPublicId)), 'news public_id in edit URL');
        $this->assertNotEmpty(array_filter($edits, static fn (string $e): bool => str_contains($e, $colPublicId) && str_contains($e, $itemPublicId)), 'collection & item public_ids in edit URL');
        $this->assertNotEmpty(array_filter($edits, static fn (string $e): bool => str_contains($e, $popupPublicId)), 'popup public_id in edit URL');
        $this->assertNotEmpty(array_filter($edits, static fn (string $e): bool => str_contains($e, $adminPublicId)), 'user public_id in handover edit URL');

        // Scale up content significantly: query count must NOT scale with N
        for ($i = 1; $i <= 20; $i++) {
            $pid = $db->insert('pages', [
                'slug' => "extra-page-{$i}",
                'title' => "Extra Page {$i}",
                'description' => "Desc {$i}",
                'text' => "Text {$i}",
                'build' => $this->sampleBuild("ep{$i}", "Extra {$i}", '<p><a href="/home">Home</a></p>', 'Visit', '/home'),
                'visible' => 1,
                'review_by' => $yesterday,
            ]);
            $nid = $db->insert('news', [
                'slug' => "extra-news-{$i}",
                'title' => "Extra News {$i}",
                'intro' => '<p>Intro</p>',
                'text' => '<p>Body</p>',
                'category_id' => $catId,
                'published_at' => date('Y-m-d H:i:s', strtotime("-{$i} minutes")),
                'visible' => 1,
                'review_by' => $yesterday,
            ]);
            $iid = $db->insert('collection_items', [
                'collection_id' => $colId,
                'name' => "Extra Item {$i}",
                'slug' => "extra-item-{$i}",
                'description' => "Item desc {$i}",
                'data' => (string) json_encode(['summary' => 'ok']),
                'visible' => 1,
                'review_by' => $yesterday,
                'created_at' => $now,
            ]);
            $db->insert('short_links', ['path' => "extra-sp-{$i}", 'target_type' => 'page', 'target_id' => $pid, 'created_at' => $now]);
            $db->insert('short_links', ['path' => "extra-sn-{$i}", 'target_type' => 'news', 'target_id' => $nid, 'created_at' => $now]);
            $db->insert('short_links', ['path' => "extra-si-{$i}", 'target_type' => 'item', 'target_id' => $iid, 'created_at' => $now]);
            $db->insert('broken_links', ['kind' => 'page', 'target_id' => $pid, 'url' => "https://dead.example/{$i}", 'status' => 404, 'checked_at' => $now]);
        }
        for ($i = 1; $i <= 5; $i++) {
            $extraCol = $db->insert('collections', ['name' => "Extra Col {$i}", 'slug' => "extra-col-{$i}", 'fields' => $fields, 'detail' => 1, 'build' => $this->sampleBuild("ec{$i}", 'T', '<p>T</p>')]);
            $db->insert('collection_templates', ['collection_id' => $extraCol, 'language' => 'de', 'build' => $this->sampleBuild("ect{$i}", 'T', '<p>T</p>')]);
            $db->insert('components', ['name' => "Extra Comp {$i}", 'properties' => '[]', 'build' => $this->sampleBuild("excomp{$i}", 'C', '<p>C</p>')]);
            $db->insert('popups', ['name' => "Extra Pop {$i}", 'slug' => "extra-pop-{$i}", 'rules' => '{}', 'active' => 1, 'review_by' => $yesterday, 'build' => $this->sampleBuild("expop{$i}", 'P', '<p>P</p>')]);
        }

        // Re-running on the same Audit instance must reset caches and pick up new rows
        Cache::clear();
        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $scaledFindings = $audit->run();
        $this->assertGreaterThan(count($findings), count($scaledFindings), 'Audit::run() resets per-run caches and picks up newly added rows');

        // A fresh uncached Audit::run() on the scaled dataset must use the exact same query count (O(1) with respect to content size)
        Cache::clear();
        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $db->queryCount = 0;
        (new Audit($app))->run();
        $scaledQueries = $db->queryCount;

        $this->assertSame($baseQueries, $scaledQueries, 'Audit::run() query count must stay constant when scaling content rows');
    }

    public function testLinksBrokenReturnsPublicIdsInConstantQueries(): void
    {
        $app = $this->app();
        $db = $app->db();
        $now = date('Y-m-d H:i:s');
        $catId = $db->insert('categories', ['name' => 'Cat', 'slug' => 'cat', 'description' => '']);
        $colId = $db->insert('collections', ['name' => 'Products', 'slug' => 'products', 'fields' => '[]', 'detail' => 1]);
        $colPublicId = (string) $db->value('SELECT public_id FROM {collections} WHERE collection_id = ?', [$colId]);

        $trashedPageId = $db->insert('pages', ['slug' => 'trashed', 'title' => 'Trashed', 'text' => '', 'deleted_at' => $now]);
        $db->insert('broken_links', ['kind' => 'page', 'target_id' => $trashedPageId, 'url' => 'https://dead.example/trashed', 'status' => 404, 'checked_at' => $now]);

        $expectedPublicIds = [];
        for ($i = 1; $i <= 10; $i++) {
            $pid = $db->insert('pages', [
                'slug' => "lp-{$i}",
                'title' => "Link Page {$i}",
                'text' => '',
                'build' => $i % 2 === 0 ? $this->sampleBuild("lp{$i}", 'H', '<p>T</p>') : null,
            ]);
            $nid = $db->insert('news', [
                'slug' => "ln-{$i}",
                'title' => "Link News {$i}",
                'intro' => '',
                'text' => '',
                'category_id' => $catId,
                'published_at' => $now,
                'visible' => 1,
            ]);
            $iid = $db->insert('collection_items', [
                'collection_id' => $colId,
                'name' => "Link Item {$i}",
                'slug' => "li-{$i}",
                'data' => '{}',
                'created_at' => $now,
            ]);
            $expectedPublicIds["page:{$pid}"] = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$pid]);
            $expectedPublicIds["news:{$nid}"] = (string) $db->value('SELECT public_id FROM {news} WHERE news_id = ?', [$nid]);
            $expectedPublicIds["item:{$iid}"] = (string) $db->value('SELECT public_id FROM {collection_items} WHERE item_id = ?', [$iid]);

            $db->insert('broken_links', ['kind' => 'page', 'target_id' => $pid, 'url' => "https://dead.example/p{$i}", 'element' => "el{$i}", 'status' => 404, 'checked_at' => $now]);
            $db->insert('broken_links', ['kind' => 'news', 'target_id' => $nid, 'url' => "https://dead.example/n{$i}", 'status' => 500, 'checked_at' => $now]);
            $db->insert('broken_links', ['kind' => 'item', 'target_id' => $iid, 'url' => "https://dead.example/i{$i}", 'status' => 0, 'checked_at' => $now]);
        }

        // Pre-load settings once and clear publicIds memo
        $app->settings()->get('site_url');
        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $db->queryCount = 0;

        $broken = Links::broken($app, 100);

        $this->assertSame(1, $db->queryCount, 'Links::broken() must execute a single query regardless of broken link count');
        $this->assertCount(30, $broken, 'trashed page link excluded, 30 live broken links returned');
        foreach ($broken as $row) {
            $kind = $row['kind'];
            $targetId = $kind === 'item' ? (int) $row['target']['item'] : (int) $row['target'][$kind];
            $expectedUuid = $expectedPublicIds["{$kind}:{$targetId}"];
            $this->assertSame($expectedUuid, $row['id']);
            $this->assertStringContainsString($expectedUuid, $row['edit']);
            if ($kind === 'item') {
                $this->assertStringContainsString($colPublicId, $row['edit']);
            }
        }
    }

    public function testFactsTextsReturnsPublicIdsInSixQueries(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $catId = $db->insert('categories', ['name' => 'Cat', 'slug' => 'facts-cat', 'description' => '']);
        $colId = $db->insert('collections', ['name' => 'Catalog', 'slug' => 'catalog', 'fields' => '[]', 'detail' => 1]);
        $colPublicId = (string) $db->value('SELECT public_id FROM {collections} WHERE collection_id = ?', [$colId]);

        $pagePublicIds = [];
        $newsPublicIds = [];
        $itemPublicIds = [];
        for ($i = 1; $i <= 15; $i++) {
            $pid = $db->insert('pages', ['slug' => "fp-{$i}", 'title' => "Fact Page {$i}", 'text' => "<p>Page {$i}</p>", 'build' => $i % 2 === 0 ? $this->sampleBuild("fp{$i}", "H {$i}", "<p>Text {$i}</p>") : null]);
            $nid = $db->insert('news', ['slug' => "fn-{$i}", 'title' => "Fact News {$i}", 'intro' => "Intro {$i}", 'text' => "Body {$i}", 'category_id' => $catId, 'published_at' => $now, 'visible' => 1]);
            $iid = $db->insert('collection_items', ['collection_id' => $colId, 'name' => "Fact Item {$i}", 'slug' => "fi-{$i}", 'description' => "Desc {$i}", 'data' => '{"summary":"Val"}', 'created_at' => $now]);
            $pagePublicIds[$pid] = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$pid]);
            $newsPublicIds[$nid] = (string) $db->value('SELECT public_id FROM {news} WHERE news_id = ?', [$nid]);
            $itemPublicIds[$iid] = (string) $db->value('SELECT public_id FROM {collection_items} WHERE item_id = ?', [$iid]);
        }
        $popupPublicIds = [];
        $compPublicIds = [];
        for ($i = 1; $i <= 5; $i++) {
            $popId = $db->insert('popups', ['name' => "Fact Pop {$i}", 'slug' => "fpop-{$i}", 'rules' => '{}', 'build' => $this->sampleBuild("fpop{$i}", 'P', '<p>Pop</p>')]);
            $compId = $db->insert('components', ['name' => "Fact Comp {$i}", 'properties' => '[]', 'build' => $this->sampleBuild("fcomp{$i}", 'C', '<p>Comp</p>')]);
            $popupPublicIds[$popId] = (string) $db->value('SELECT public_id FROM {popups} WHERE popup_id = ?', [$popId]);
            $compPublicIds[$compId] = (string) $db->value('SELECT public_id FROM {components} WHERE component_id = ?', [$compId]);
        }

        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $db->queryCount = 0;

        $texts = iterator_to_array(Facts::texts($db));

        $this->assertSame(6, $db->queryCount, 'Facts::texts() must run exactly 6 queries regardless of content size');
        $this->assertCount(55, $texts);
        foreach ($texts as $t) {
            match ($t['kind']) {
                'page' => $this->assertStringContainsString($pagePublicIds[(int) $t['target']['page']], $t['edit']),
                'news' => $this->assertStringContainsString($newsPublicIds[(int) $t['target']['news']], $t['edit']),
                'item' => $this->assertSame('admin.php?module=collections&action=item&id=' . $colPublicId . '&item=' . $itemPublicIds[(int) $t['target']['item']], $t['edit']),
                'popup' => $this->assertStringContainsString($popupPublicIds[(int) $t['target']['popup']], $t['edit']),
                'component' => $this->assertStringContainsString($compPublicIds[(int) $t['target']['component']], $t['edit']),
                default => null,
            };
        }
    }

    public function testEventsSinceBatchesPublicIdLookupsAndHandlesEdgeCases(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $catId = $db->insert('categories', ['name' => 'Cat', 'slug' => 'ev-cat', 'description' => '']);
        $colId = $db->insert('collections', ['name' => 'Items', 'slug' => 'ev-items', 'fields' => '[]', 'detail' => 1]);

        $pageUuids = [];
        $newsUuids = [];
        $itemUuids = [];
        $popupUuids = [];
        $userUuids = [];
        for ($i = 1; $i <= 12; $i++) {
            $pid = $db->insert('pages', ['slug' => "ev-p-{$i}", 'title' => "Ev Page {$i}", 'text' => '']);
            $nid = $db->insert('news', ['slug' => "ev-n-{$i}", 'title' => "Ev News {$i}", 'intro' => '', 'text' => '', 'category_id' => $catId, 'published_at' => $now, 'visible' => 1]);
            $iid = $db->insert('collection_items', ['collection_id' => $colId, 'name' => "Ev Item {$i}", 'slug' => "ev-i-{$i}", 'data' => '{}', 'created_at' => $now]);
            $popId = $db->insert('popups', ['name' => "Ev Pop {$i}", 'slug' => "ev-pop-{$i}", 'rules' => '{}']);
            $uid = $db->insert('users', ['username' => "evuser{$i}", 'email' => "evuser{$i}@example.test", 'password' => 'x', 'name' => "Ev User {$i}"]);

            $pageUuids[$pid] = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$pid]);
            $newsUuids[$nid] = (string) $db->value('SELECT public_id FROM {news} WHERE news_id = ?', [$nid]);
            $itemUuids[$iid] = (string) $db->value('SELECT public_id FROM {collection_items} WHERE item_id = ?', [$iid]);
            $popupUuids[$popId] = (string) $db->value('SELECT public_id FROM {popups} WHERE popup_id = ?', [$popId]);
            $userUuids[$uid] = (string) $db->value('SELECT public_id FROM {users} WHERE user_id = ?', [$uid]);

            Events::record($db, 'build.published', 'info', "Page {$i}", ['page' => $pid, 'username' => $uid]);
            Events::record($db, 'content.review', 'info', "News {$i}", ['kind' => 'news', 'id' => $nid]);
            Events::record($db, 'content.review', 'info', "Item {$i}", ['item' => $iid]);
            Events::record($db, 'content.review', 'info', "Popup {$i}", ['kind' => 'popup', 'id' => $popId]);
        }

        // Edge cases: missing row, zero id, string username, unknown kind, empty data
        Events::record($db, 'content.review', 'info', 'Missing page', ['page' => 999999]);
        Events::record($db, 'content.review', 'info', 'Zero page', ['page' => 0]);
        Events::record($db, 'security.account_suspended', 'warning', 'String username', ['username' => 'alice']);
        Events::record($db, 'custom.event', 'info', 'Unknown kind', ['kind' => 'other', 'id' => 42]);
        Events::record($db, 'backup.created', 'info', 'Empty data', []);

        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $db->queryCount = 0;

        $events = Events::since($db, 0, [], 500);

        // 1 query for {events} + 5 batched IN (...) queries (pages, news, collection_items, popups, users)
        $this->assertSame(6, $db->queryCount, 'Events::since() must batch public_id resolution to 1 query per referenced table');
        $this->assertCount(53, $events);

        // Verify resolved UUIDs for the first 48 events
        $pageIds = array_keys($pageUuids);
        $newsIds = array_keys($newsUuids);
        $itemIds = array_keys($itemUuids);
        $popupIds = array_keys($popupUuids);
        $userIds = array_keys($userUuids);
        for ($i = 0; $i < 12; $i++) {
            $this->assertSame($pageUuids[$pageIds[$i]], $events[$i * 4]['data']['page']);
            $this->assertSame($userUuids[$userIds[$i]], $events[$i * 4]['data']['username']);
            $this->assertSame($newsUuids[$newsIds[$i]], $events[$i * 4 + 1]['data']['id']);
            $this->assertSame($itemUuids[$itemIds[$i]], $events[$i * 4 + 2]['data']['item']);
            $this->assertSame($popupUuids[$popupIds[$i]], $events[$i * 4 + 3]['data']['id']);
        }

        // Verify edge cases
        $this->assertSame('', $events[48]['data']['page']);
        $this->assertSame('', $events[49]['data']['page']);
        $this->assertSame('alice', $events[50]['data']['username']);
        $this->assertSame(42, $events[51]['data']['id']);
        $this->assertSame([], $events[52]['data']);
    }
}
