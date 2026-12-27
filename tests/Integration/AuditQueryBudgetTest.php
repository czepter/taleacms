<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Audit;
use Talea\Core\Blueprint;
use Talea\Core\Events;
use Talea\Core\Facts;
use Talea\Core\InternalLinks;
use Talea\Core\Links;
use Talea\Core\NotFound;
use Talea\Core\PgStatement;
use Talea\Core\Request;
use Talea\Core\Routes;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

#[CoversClass(Audit::class)]
#[CoversClass(Blueprint::class)]
#[CoversClass(NotFound::class)]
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

    /**
     * Records every SQL statement executed through the shared PDO during $fn.
     *
     * @template T
     * @param callable(): T $fn
     * @return array{0: T, 1: list<string>}
     */
    private function recordQueries(callable $fn): array
    {
        $pdo = $this->db()->pdo();
        $previous = $this->isPostgres() ? [PgStatement::class] : [PDOStatement::class];
        AuditQuerySpyStatement::$queries = [];
        AuditQuerySpyStatement::$normalizeBools = $this->isPostgres();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AuditQuerySpyStatement::class]);
        try {
            $result = $fn();

            return [$result, AuditQuerySpyStatement::$queries];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previous);
        }
    }

    public function testAuditResolvesStaysConstantQueriesInAuditRunAndStandalone(): void
    {
        $app = $this->app();
        $db = $app->db();
        $app->settings()->set('extensions', 'news,short_links,stats,languages');
        $app->settings()->set('site_url', 'https://example.test');
        $app->settings()->set('additional_languages', 'de');
        $now = date('Y-m-d H:i:s');

        // Pages: 12 visible default-language, 2 visible German, 1 hidden, 1 trashed
        $largeBuild = $this->sampleBuild('big', 'Big', '<p>' . str_repeat('Body ', 100) . '</p>');
        for ($i = 1; $i <= 12; $i++) {
            $db->insert('pages', [
                'slug' => "p-{$i}",
                'title' => "Page {$i}",
                'description' => "Desc {$i}",
                'text' => "<p>Page {$i}</p>",
                'build' => $largeBuild,
                'visible' => 1,
            ]);
        }
        $db->insert('pages', ['slug' => 'ueber-uns', 'language' => 'de', 'title' => 'Ueber uns', 'description' => 'DE', 'text' => '<p>DE</p>', 'visible' => 1]);
        $db->insert('pages', ['slug' => 'p-1', 'language' => 'de', 'title' => 'Seite 1', 'description' => 'DE', 'text' => '<p>DE</p>', 'visible' => 1]);
        $hiddenPageId = $db->insert('pages', ['slug' => 'secret-page', 'title' => 'Secret', 'description' => '', 'text' => '<p>Hidden</p>', 'visible' => 0]);
        $db->insert('pages', ['slug' => 'trashed-page', 'title' => 'Trashed', 'description' => '', 'text' => '<p>Gone</p>', 'visible' => 1, 'deleted_at' => $now]);

        // Detail collection vs non-detail collection
        $detailColId = $db->insert('collections', ['name' => 'Projects', 'slug' => 'projects', 'fields' => '[]', 'detail' => 1]);
        $nonDetailColId = $db->insert('collections', ['name' => 'FAQ', 'slug' => 'faq', 'fields' => '[]', 'detail' => 0]);
        for ($i = 1; $i <= 10; $i++) {
            $db->insert('collection_items', [
                'collection_id' => $detailColId,
                'name' => "Project {$i}",
                'slug' => "proj-{$i}",
                'data' => '{"body":"' . str_repeat('x', 200) . '"}',
                'visible' => 1,
                'created_at' => $now,
            ]);
        }
        $db->insert('collection_items', ['collection_id' => $detailColId, 'language' => 'de', 'name' => 'Projekt DE', 'slug' => 'projekt-de', 'data' => '{}', 'visible' => 1, 'created_at' => $now]);
        $db->insert('collection_items', ['collection_id' => $detailColId, 'name' => 'Hidden Proj', 'slug' => 'hidden-proj', 'data' => '{}', 'visible' => 0, 'created_at' => $now]);
        $db->insert('collection_items', ['collection_id' => $detailColId, 'name' => 'Trashed Proj', 'slug' => 'trashed-proj', 'data' => '{}', 'visible' => 1, 'deleted_at' => $now, 'created_at' => $now]);
        $db->insert('collection_items', ['collection_id' => $nonDetailColId, 'name' => 'Q1', 'slug' => 'q-1', 'data' => '{}', 'visible' => 1, 'created_at' => $now]);
        $db->insert('collection_items', ['collection_id' => $nonDetailColId, 'name' => 'Q2', 'slug' => 'q-2', 'data' => '{}', 'visible' => 1, 'created_at' => $now]);

        // News, categories (language-scoped), tags (not language-scoped)
        $catId = $db->insert('categories', ['name' => 'Cat 1', 'slug' => 'cat-1', 'description' => '']);
        $db->insert('categories', ['name' => 'Cat 2', 'slug' => 'cat-2', 'description' => '']);
        $db->insert('categories', ['name' => 'Cat 3', 'slug' => 'cat-3', 'description' => '']);
        $db->insert('categories', ['name' => 'Kat DE', 'slug' => 'kat-de', 'language' => 'de', 'description' => '']);
        for ($i = 1; $i <= 4; $i++) {
            $db->insert('tags', ['name' => "Tag {$i}", 'slug' => "tag-{$i}"]);
        }
        for ($i = 1; $i <= 5; $i++) {
            $db->insert('news', ['slug' => "article-{$i}", 'title' => "Article {$i}", 'intro' => '', 'text' => '', 'category_id' => $catId, 'published_at' => $now, 'visible' => 1]);
        }
        // Scheduled (future) visible news item must still resolve (matching original resolves() without published_at filter)
        $db->insert('news', ['slug' => 'article-6', 'title' => 'Scheduled', 'intro' => '', 'text' => '', 'category_id' => $catId, 'published_at' => date('Y-m-d H:i:s', strtotime('+3 days')), 'visible' => 1]);
        $db->insert('news', ['slug' => 'draft-article', 'title' => 'Draft', 'intro' => '', 'text' => '', 'category_id' => $catId, 'published_at' => $now, 'visible' => 0]);
        $db->insert('news', ['slug' => 'trashed-article', 'title' => 'Trashed', 'intro' => '', 'text' => '', 'category_id' => $catId, 'published_at' => $now, 'visible' => 1, 'deleted_at' => $now]);

        // Redirects: active exact, inactive exact, active non-exact
        for ($i = 1; $i <= 3; $i++) {
            $db->insert('redirects', ['from_path' => "old-{$i}", 'to_path' => '/p-1', 'type' => 301, 'match_type' => 'exact', 'active' => 1, 'created_at' => $now]);
        }
        $db->insert('redirects', ['from_path' => 'de/alt-1', 'to_path' => '/de/ueber-uns', 'type' => 301, 'match_type' => 'exact', 'active' => 1, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => 'inactive-old', 'to_path' => '/p-1', 'type' => 301, 'match_type' => 'exact', 'active' => 0, 'created_at' => $now]);
        $db->insert('redirects', ['from_path' => 'prefix-old', 'to_path' => '/p-1', 'type' => 301, 'match_type' => 'starts', 'active' => 1, 'created_at' => $now]);

        // 50 unique paths covering every branch & edge case (expected bool)
        $cases = [
            '/p-1' => true, '/p-2' => true, '/p-3' => true, '/p-4' => true, '/p-5' => true,
            '/p-6' => true, '/p-7' => true, '/p-8' => true, '/p-9' => true, '/p-10' => true,
            '/P-11' => true, '/P-12' => true,
            '/de/ueber-uns' => true, '/de/Ueber-Uns' => true, '/ueber-uns' => false,
            '/secret-page' => false, '/trashed-page' => false,
            '/projects/proj-1' => true, '/projects/proj-2' => true, '/projects/proj-3' => true,
            '/projects/proj-4' => true, '/projects/proj-5' => true, '/projects/proj-6' => true,
            '/projects/proj-7' => true, '/projects/proj-8' => true, '/Projects/Proj-9' => true,
            '/projects/PROJ-10' => true, '/de/projects/projekt-de' => true, '/projects/projekt-de' => false,
            '/projects/hidden-proj' => false, '/projects/trashed-proj' => false,
            '/faq/q-1' => false, '/faq/q-2' => false,
            '/news' => true, '/news/article-1' => true, '/news/ARTICLE-2' => true, '/news/article-6' => true,
            '/news/draft-article' => false, '/news/trashed-article' => false,
            '/news/category/cat-1' => true, '/news/category/CAT-2' => true, '/de/news/category/kat-de' => true,
            '/news/category/kat-de' => false, '/de/news/category/cat-1' => false,
            '/news/tag/tag-1' => true, '/news/tag/TAG-2' => true, '/de/news/tag/tag-3' => true, '/news/tag/missing-tag' => false,
            '/old-1' => true, '/OLD-2' => true, '/de/alt-1' => true, '/de/old-1' => true,
            '/inactive-old' => false, '/prefix-old' => false,
            '/missing-a' => false, '/missing-b' => false, '/missing-dir/sub' => false,
        ];
        $this->assertGreaterThanOrEqual(45, count($cases));

        // 1. Standalone Audit::resolves() (as NotFound::pending() uses it): O(1) queries, never loads build/data blobs
        $app->settings()->get('additional_languages');
        Routes::publicPath('news', $db);
        $standaloneAudit = new Audit($app);
        [$results, $standaloneQueries] = $this->recordQueries(static function () use ($standaloneAudit, $cases): array {
            $out = [];
            foreach ($cases as $path => $_expected) {
                $out[$path] = $standaloneAudit->resolves($path);
            }

            return $out;
        });
        foreach ($cases as $path => $expected) {
            $this->assertSame($expected, $results[$path], "Standalone resolves('{$path}')");
        }
        $this->assertSame(6, count($standaloneQueries), 'Standalone resolves() loads at most 6 lightweight lookup sets: ' . implode(' | ', $standaloneQueries));
        foreach ($standaloneQueries as $sql) {
            $this->assertStringNotContainsString('build', strtolower($sql), 'Standalone resolves() must not load page build blobs');
            $this->assertStringNotContainsString('data', strtolower($sql), 'Standalone resolves() must not load collection item data blobs');
        }

        // 2. NotFound::pending() on 15 paths (5 resolved, 10 broken): O(1) lookup queries and cleans up resolved rows
        foreach (['p-1', 'projects/proj-1', 'old-1', 'news/article-1', 'P-12'] as $resolvedPath) {
            $db->insert('not_found', ['path' => $resolvedPath, 'count' => 5, 'first_seen_at' => $now, 'last_seen_at' => $now, 'referrer' => '']);
        }
        for ($i = 1; $i <= 10; $i++) {
            $db->insert('not_found', ['path' => "still-404-{$i}", 'count' => 5, 'first_seen_at' => $now, 'last_seen_at' => $now, 'referrer' => '']);
        }
        [$pending, $pendingQueries] = $this->recordQueries(static fn (): array => NotFound::pending($app, 30, 50));
        $this->assertCount(10, $pending);
        $selectQueries = array_values(array_filter($pendingQueries, static fn (string $sql): bool => str_starts_with(ltrim(strtoupper($sql)), 'SELECT')));
        // 1 query for {not_found} + 4 lookup sets reached (pages, detail items, news, redirects) = 5 SELECTs total
        $this->assertLessThanOrEqual(7, count($selectQueries), 'NotFound::pending() SELECT count must stay O(1)');
        foreach ($selectQueries as $sql) {
            $this->assertStringNotContainsString('build', strtolower($sql), 'NotFound::pending() must not load page build blobs');
        }
        // Clear remaining not_found rows before Audit::run() comparison
        $db->run('DELETE FROM {not_found}');

        // 3. Inside Audit::run(): adding 25+ more unique internal links keeps exact same query count
        $initialLinks = [
            '/p-1', '/p-2', '/projects/proj-1', '/faq/q-1', '/news', '/news/article-1',
            '/news/category/cat-1', '/news/tag/tag-1', '/old-1', '/secret-page', '/missing-a',
        ];
        $linkHubId = $db->insert('pages', [
            'slug' => 'link-hub',
            'title' => 'Link Hub',
            'description' => 'Links',
            'text' => '<p>' . implode(' ', array_map(static fn (string $u): string => "<a href=\"{$u}\">Go</a>", $initialLinks)) . '</p>',
            'visible' => 1,
        ]);
        $app->settings()->set('home_page', (string) $linkHubId);

        Cache::clear();
        Facts::all($app);
        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $db->queryCount = 0;
        (new Audit($app))->run();
        $queriesWith10Links = $db->queryCount;

        // Expand page to all 50+ unique links (pages, mixed-case, hidden, detail vs non-detail items, news, categories, tags, redirects, broken)
        $allLinksHtml = '<p>' . implode(' ', array_map(static fn (string $u): string => "<a href=\"{$u}\">Go</a>", array_keys($cases))) . '</p>';
        $db->update('pages', ['text' => $allLinksHtml], ['page_id' => $linkHubId]);

        Cache::clear();
        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $db->queryCount = 0;
        $audit = new Audit($app);
        $findings = $audit->run();
        $queriesWith50Links = $db->queryCount;

        $this->assertSame($queriesWith10Links, $queriesWith50Links, 'Audit::run() query count must stay O(1) as unique internal links scale from 10 to 50+');

        $brokenMessages = array_column(array_filter($findings, static fn (array $f): bool => $f['kind'] === 'link'), 'message');
        $brokenText = implode("\n", $brokenMessages);
        foreach ($cases as $path => $expected) {
            if ($expected) {
                $this->assertStringNotContainsString("The link {$path} leads", $brokenText, "Valid link {$path} must not be flagged as broken");
            } else {
                $this->assertStringContainsString("The link {$path} leads", $brokenText, "Invalid link {$path} must be flagged as broken");
            }
        }

        // 4. Re-running Audit::run() on the SAME instance resets lookup sets and sees newly published pages
        $db->update('pages', ['visible' => 1], ['page_id' => $hiddenPageId]);
        Cache::clear();
        $rerunFindings = $audit->run();
        $rerunBrokenText = implode("\n", array_column(array_filter($rerunFindings, static fn (array $f): bool => $f['kind'] === 'link'), 'message'));
        $this->assertStringNotContainsString('The link /secret-page leads', $rerunBrokenText, 'Audit::run() must reset lookup caches between runs');
    }

    public function testBlueprintFindingsSkipsFactsWhenEmptyAndBatchesAllRuleTypes(): void
    {
        $app = $this->app();
        $db = $app->db();
        $now = date('Y-m-d H:i:s');
        $factsCacheProp = new \ReflectionProperty(Facts::class, 'cache');

        // 1. No blueprint applied: returns [] in 1 query (skips Facts::all())
        $factsCacheProp->setValue(null, []);
        $db->queryCount = 0;
        $this->assertSame([], Blueprint::findings($app));
        $this->assertSame(1, $db->queryCount, 'Blueprint::findings() with no blueprints must run exactly 1 query');

        // 2. Blueprint without any 'fact' check must NOT query {facts}
        [$noFactBp, $errors] = Blueprint::sanitize([
            'talea_blueprint' => 1,
            'key' => 'no_fact_bp',
            'name' => 'No Fact BP',
            'audit' => [
                ['check' => 'setting', 'setting' => 'company_name', 'message' => 'Set company name'],
                ['check' => 'page', 'slugs' => ['privacy'], 'message' => 'Add privacy page'],
            ],
        ]);
        $this->assertSame([], $errors);
        $db->insert('blueprints', ['bkey' => 'no_fact_bp', 'name' => 'No Fact BP', 'manifest' => (string) json_encode($noFactBp), 'applied_at' => $now]);

        $factsCacheProp->setValue(null, []);
        $app->settings()->get('company_name'); // warm settings once
        [$noFactFindings, $noFactQueries] = $this->recordQueries(static fn (): array => Blueprint::findings($app));
        $this->assertCount(2, $noFactFindings);
        $this->assertCount(2, $noFactQueries, 'Expected 2 queries (blueprints + pages), got: ' . implode(' | ', $noFactQueries));
        foreach ($noFactQueries as $sql) {
            $this->assertStringNotContainsString('facts', strtolower($sql), 'Blueprint::findings() must not load facts when no fact rule exists');
        }
        $db->delete('blueprints', ['bkey' => 'no_fact_bp']);

        // 3. Full batching test covering all 5 rule types & edge cases:
        //    - Two collections sharing preset 'references': ORDER BY collection_id LIMIT 1 picks the first one (only 1 visible item + 2 hidden -> fails min:3)
        //    - 'price_list' has an old visible item + a fresh HIDDEN item -> stale_items includes hidden items, so NOT stale
        //    - 'products' has only an old HIDDEN item -> stale_items flags it with products collection public_id
        //    - 'events' has only a deleted item -> MAX(...) is null -> NOT stale
        //    - 'people' has no collection -> preset_items fails (generic collections link), stale_items passes
        $refCol1 = $db->insert('collections', ['name' => 'Refs First', 'slug' => 'refs-1', 'fields' => '[]', 'detail' => 1, 'preset' => 'references']);
        $refCol2 = $db->insert('collections', ['name' => 'Refs Second', 'slug' => 'refs-2', 'fields' => '[]', 'detail' => 1, 'preset' => 'references']);
        $refCol1PublicId = (string) $db->value('SELECT public_id FROM {collections} WHERE collection_id = ?', [$refCol1]);
        $svcCol = $db->insert('collections', ['name' => 'Services', 'slug' => 'services', 'fields' => '[]', 'detail' => 1, 'preset' => 'services']);
        $priceCol = $db->insert('collections', ['name' => 'Price List', 'slug' => 'prices', 'fields' => '[]', 'detail' => 0, 'preset' => 'price_list']);
        $prodCol = $db->insert('collections', ['name' => 'Products', 'slug' => 'products', 'fields' => '[]', 'detail' => 1, 'preset' => 'products']);
        $prodColPublicId = (string) $db->value('SELECT public_id FROM {collections} WHERE collection_id = ?', [$prodCol]);
        $eventsCol = $db->insert('collections', ['name' => 'Events', 'slug' => 'events', 'fields' => '[]', 'detail' => 1, 'preset' => 'events']);

        // refCol1: 1 visible + 2 hidden; refCol2: 5 visible
        $db->insert('collection_items', ['collection_id' => $refCol1, 'name' => 'R1', 'slug' => 'r1', 'data' => '{}', 'visible' => 1, 'created_at' => $now]);
        $db->insert('collection_items', ['collection_id' => $refCol1, 'name' => 'R2', 'slug' => 'r2', 'data' => '{}', 'visible' => 0, 'created_at' => $now]);
        $db->insert('collection_items', ['collection_id' => $refCol1, 'name' => 'R3', 'slug' => 'r3', 'data' => '{}', 'visible' => 0, 'created_at' => $now]);
        for ($i = 1; $i <= 5; $i++) {
            $db->insert('collection_items', ['collection_id' => $refCol2, 'name' => "R2-{$i}", 'slug' => "r2-{$i}", 'data' => '{}', 'visible' => 1, 'created_at' => $now]);
        }
        // svcCol: 2 visible (passes min:1)
        $db->insert('collection_items', ['collection_id' => $svcCol, 'name' => 'S1', 'slug' => 's1', 'data' => '{}', 'visible' => 1, 'created_at' => $now]);
        // priceCol: old visible + fresh hidden (updated_at 5 days ago) -> NOT stale
        $db->insert('collection_items', ['collection_id' => $priceCol, 'name' => 'P1', 'slug' => 'p1', 'data' => '{}', 'visible' => 1, 'created_at' => date('Y-m-d H:i:s', strtotime('-400 days'))]);
        $db->insert('collection_items', ['collection_id' => $priceCol, 'name' => 'P2', 'slug' => 'p2', 'data' => '{}', 'visible' => 0, 'created_at' => date('Y-m-d H:i:s', strtotime('-400 days')), 'updated_at' => date('Y-m-d H:i:s', strtotime('-5 days'))]);
        // prodCol: old hidden only -> STALE
        $db->insert('collection_items', ['collection_id' => $prodCol, 'name' => 'Prod1', 'slug' => 'prod1', 'data' => '{}', 'visible' => 0, 'created_at' => date('Y-m-d H:i:s', strtotime('-200 days'))]);
        // eventsCol: only soft-deleted old item -> NOT stale
        $db->insert('collection_items', ['collection_id' => $eventsCol, 'name' => 'Ev1', 'slug' => 'ev1', 'data' => '{}', 'visible' => 1, 'created_at' => date('Y-m-d H:i:s', strtotime('-400 days')), 'deleted_at' => $now]);

        // Pages, facts, settings
        $db->insert('pages', ['slug' => 'privacy-policy', 'title' => 'Privacy', 'description' => '', 'text' => '', 'visible' => 1]);
        $db->insert('pages', ['slug' => 'imprint', 'title' => 'Imprint', 'description' => '', 'text' => '', 'visible' => 0]);
        $db->insert('facts', ['fact_key' => 'focus_area', 'language' => '', 'label' => 'Focus', 'type' => 'text', 'value' => 'Web design', 'updated_at' => $now]);
        $db->insert('facts', ['fact_key' => 'founded_year', 'language' => '', 'label' => 'Founded', 'type' => 'year', 'value' => '', 'updated_at' => $now]);
        $app->settings()->set('company_name', 'Acme GmbH');
        $app->settings()->set('company_phone', '');

        [$bp1, $err1] = Blueprint::sanitize([
            'talea_blueprint' => 1,
            'key' => 'bp_one',
            'name' => 'Blueprint One',
            'facts' => [
                ['key' => 'focus_area', 'label' => 'Focus', 'type' => 'text'],
                ['key' => 'founded_year', 'label' => 'Founded', 'type' => 'year'],
            ],
            'audit' => [
                ['check' => 'fact', 'fact' => 'focus_area', 'message' => 'Focus missing'],
                ['check' => 'fact', 'fact' => 'founded_year', 'message' => 'Founded missing'],
                ['check' => 'setting', 'setting' => 'company_name', 'message' => 'Name missing'],
                ['check' => 'setting', 'setting' => 'company_phone', 'message' => 'Phone missing'],
                ['check' => 'page', 'slugs' => ['privacy', 'privacy-policy'], 'message' => 'Privacy missing'],
                ['check' => 'page', 'slugs' => ['imprint', 'impressum'], 'message' => 'Imprint missing'],
            ],
        ]);
        [$bp2, $err2] = Blueprint::sanitize([
            'talea_blueprint' => 1,
            'key' => 'bp_two',
            'name' => 'Blueprint Two',
            'audit' => [
                ['check' => 'preset_items', 'preset' => 'references', 'min' => 3, 'message' => 'Need 3 refs'],
                ['check' => 'preset_items', 'preset' => 'services', 'min' => 1, 'message' => 'Need 1 service'],
                ['check' => 'preset_items', 'preset' => 'people', 'min' => 1, 'message' => 'Need 1 person'],
                ['check' => 'stale_items', 'preset' => 'price_list', 'days' => 180, 'message' => 'Prices stale'],
                ['check' => 'stale_items', 'preset' => 'products', 'days' => 90, 'message' => 'Products stale'],
                ['check' => 'stale_items', 'preset' => 'events', 'days' => 90, 'message' => 'Events stale'],
                ['check' => 'stale_items', 'preset' => 'people', 'days' => 90, 'message' => 'People stale'],
            ],
        ]);
        $this->assertSame([], $err1);
        $this->assertSame([], $err2);
        $db->insert('blueprints', ['bkey' => 'bp_one', 'name' => 'Blueprint One', 'manifest' => (string) json_encode($bp1), 'applied_at' => '2026-10-01 00:00:00']);
        $db->insert('blueprints', ['bkey' => 'bp_two', 'name' => 'Blueprint Two', 'manifest' => (string) json_encode($bp2), 'applied_at' => '2026-10-02 00:00:00']);

        $factsCacheProp->setValue(null, []);
        (new \ReflectionProperty($db, 'publicIds'))->setValue($db, []);
        $db->queryCount = 0;

        $findings = Blueprint::findings($app);

        // 1 {blueprints} + 1 {facts} + 1 {collections} + 1 {collection_items} grouped + 1 {pages} = 5 queries for all 13 rules across 2 blueprints
        $this->assertSame(5, $db->queryCount, 'Blueprint::findings() must batch all rules across applied blueprints into 5 queries');
        $this->assertSame([
            ['Blueprint One', 'Founded missing', 'admin.php?module=facts'],
            ['Blueprint One', 'Phone missing', 'admin.php?module=settings&action=company'],
            ['Blueprint One', 'Imprint missing', 'admin.php?module=pages'],
            ['Blueprint Two', 'Need 3 refs', 'admin.php?module=collections&action=items&id=' . $refCol1PublicId],
            ['Blueprint Two', 'Need 1 person', 'admin.php?module=collections'],
            ['Blueprint Two', 'Products stale', 'admin.php?module=collections&action=items&id=' . $prodColPublicId],
        ], $findings);
    }
}

/** @internal PDOStatement recorder for query assertions in AuditQueryBudgetTest. */
final class AuditQuerySpyStatement extends PDOStatement
{
    /** @var list<string> */
    public static array $queries = [];

    public static bool $normalizeBools = false;

    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        self::$queries[] = $this->queryString;

        return parent::execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);

        return $row === false || !self::$normalizeBools ? $row : self::ints($row);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);

        return self::$normalizeBools ? array_map(self::ints(...), $rows) : $rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if (!self::$normalizeBools) {
            return parent::fetchColumn($column);
        }
        $row = parent::fetch(PDO::FETCH_NUM);

        return $row === false ? false : self::ints($row[$column] ?? null);
    }

    private static function ints(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return is_array($value) ? array_map(self::ints(...), $value) : $value;
    }
}
