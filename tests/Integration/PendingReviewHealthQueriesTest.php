<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\ClaudeConnection;
use Talea\Core\Db;
use Talea\Core\Extensions;
use Talea\Core\Health;
use Talea\Core\PendingReview;
use Talea\Core\Request;
use Talea\Core\Search;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies correctness and bounded DB query counts for:
 * - PendingReview::find() fetch-first (LIMIT 6) across all 7 buckets including hidden_items multi-collection detection
 * - Health::checks() batched user public_id preloading
 * - Search::pending() single-query scalar subqueries
 * - ClaudeConnection::facts() 0-query short-circuit when the claude extension is disabled
 */
#[CoversClass(PendingReview::class)]
#[CoversClass(Health::class)]
#[CoversClass(Search::class)]
#[CoversClass(ClaudeConnection::class)]
final class PendingReviewHealthQueriesTest extends DatabaseTestCase
{
    protected function tearDown(): void
    {
        (new ReflectionProperty(ClaudeConnection::class, 'cache'))->setValue(null, []);
        parent::tearDown();
    }

    private function makeAdminApp(int $adminId): App
    {
        $db = $this->db();
        $app = new App(
            ['db' => $this->dbConfig()],
            new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'HTTP_HOST' => 'localhost', 'SCRIPT_NAME' => '/admin.php']),
            null,
            $db,
        );
        (new ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $db->one('SELECT * FROM {users} WHERE user_id = ?', [$adminId]));
        $app->settings()->get('site_name'); // preload settings as in a real request

        return $app;
    }

    private function clearPublicIdMemos(): void
    {
        (new ReflectionProperty(Db::class, 'publicIds'))->setValue($this->db(), []);
        (new ReflectionProperty(Db::class, 'internalIds'))->setValue($this->db(), []);
        (new ReflectionProperty(ClaudeConnection::class, 'cache'))->setValue(null, []);
    }

    public function testPendingReviewFetchFirstCountsCollectionsAndExamplesAcrossZeroThreeAndEightItems(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $future = date('Y-m-d H:i:s', time() + 86400);
        $futureEnd = date('Y-m-d H:i:s', time() + 86400 + 1800);

        $adminId = $db->insert('users', [
            'username' => 'pr_admin',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'pr_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);

        $settings = new Settings($db);
        $settings->set('site_url', 'http://localhost');
        Extensions::save($settings, ['pages', 'news', 'collections', 'media', 'bookings', 'claude']);

        $app = $this->makeAdminApp($adminId);
        $modules = [
            'bookings' => 'bookings',
            'requests' => 'requests',
            'pages' => 'pages',
            'news' => 'news',
            'collections' => 'collections',
            'media' => 'media',
            'notebook' => 'notebook',
        ];

        // 1. 0 items across all 7 buckets: 1 query per bucket + 1 for draft_comments = 8 queries (half of previous 16)
        $this->clearPublicIdMemos();
        $db->queryCount = 0;
        $empty = PendingReview::all($app, $modules);
        $this->assertSame([], $empty);
        $this->assertSame(8, $db->queryCount, '0 items across 7 buckets must run 8 queries (no COUNT(*) queries)');

        // Seed prerequisites
        $svcId = $db->insert('booking_services', ['name' => 'Consult', 'duration_min' => 30]);
        $stfId = $db->insert('booking_staff', ['name' => 'Alex']);
        $catId = $db->insert('categories', ['name' => 'Updates', 'slug' => 'updates', 'description' => '']);
        $col1Id = $db->insert('collections', ['name' => 'Reviews', 'slug' => 'reviews', 'fields' => '[]', 'detail' => false, 'admin_menu' => true, 'hidden_redirect' => '', 'preset' => '', 'updated_at' => $now]);
        $col2Id = $db->insert('collections', ['name' => 'Team', 'slug' => 'team', 'fields' => '[]', 'detail' => false, 'admin_menu' => true, 'hidden_redirect' => '', 'preset' => '', 'updated_at' => $now]);
        $col1PublicId = (string) $db->value('SELECT public_id FROM {collections} WHERE collection_id = ?', [$col1Id]);

        $seedCommon = static function (int $start, int $end) use ($db, $adminId, $svcId, $stfId, $catId, $now, $future, $futureEnd): void {
            for ($i = $start; $i <= $end; $i++) {
                $ts = date('Y-m-d H:i:s', time() - (100 - $i) * 60);
                $db->insert('bookings', [
                    'service_id' => $svcId,
                    'staff_id' => $stfId,
                    'starts_at' => $future,
                    'ends_at' => $futureEnd,
                    'name' => "Customer $i",
                    'status' => 'pending',
                    'token_hash' => hash('sha256', "pr-bk-$i"),
                    'created_at' => $now,
                ]);
                $reqId = $db->insert('requests', [
                    'author_id' => $adminId,
                    'title' => "Request $i",
                    'text' => 'Work',
                    'status' => 'done',
                    'done_at' => $ts,
                    'created_at' => $ts,
                    'updated_at' => $ts,
                ]);
                $db->insert('request_messages', [
                    'request_id' => $reqId,
                    'sender' => 'claude',
                    'text' => 'Finished',
                    'created_at' => $ts,
                ]);
                $db->insert('pages', [
                    'slug' => "pr-page-$i",
                    'title' => "Draft Page $i",
                    'text' => 'body',
                    'build_draft' => '{"v":1,"children":[]}',
                    'visible' => true,
                    'updated_at' => $ts,
                ]);
                $db->insert('news', [
                    'category_id' => $catId,
                    'slug' => "pr-news-$i",
                    'title' => "Draft News $i",
                    'intro' => '',
                    'text' => 'body',
                    'visible' => false,
                    'published_at' => $ts,
                    'edited_at' => $ts,
                    'author_id' => $adminId,
                ]);
                $db->insert('media', [
                    'image_path' => "media/2026/10/pr-staged-$i.jpg",
                    'name' => "Waiting Photo $i",
                    'staged_at' => $ts,
                    'created_at' => $ts,
                ]);
                $db->insert('notebook', [
                    'topic' => 'other',
                    'title' => "Proposal $i",
                    'text' => 'Note',
                    'pinned' => false,
                    'proposal' => true,
                    'author' => 'Claude',
                    'created_at' => $ts,
                    'updated_at' => $ts,
                ]);
            }
        };

        $seedHiddenItem = static function (int $colId, int $n, string $updatedAt) use ($db): void {
            $db->insert('collection_items', [
                'collection_id' => $colId,
                'name' => "Hidden Item $n",
                'slug' => "hidden-item-$n",
                'data' => '{}',
                'visible' => false,
                'language' => '',
                'created_at' => $updatedAt,
                'updated_at' => $updatedAt,
            ]);
        };

        // 2. 3 items per bucket (all 3 hidden items in col1): 8 queries total, single-collection URL without publicId() lookup
        $seedCommon(1, 3);
        for ($i = 1; $i <= 3; $i++) {
            $seedHiddenItem($col1Id, $i, date('Y-m-d H:i:s', time() - (100 - $i) * 60));
        }

        $this->clearPublicIdMemos();
        $db->queryCount = 0;
        $three = array_column(PendingReview::all($app, $modules), null, 'kind');
        $threeQueries = $db->queryCount;

        $this->assertSame(8, $threeQueries, '3 items per bucket must run 8 queries (1 per bucket + draft_comments)');
        $expectedKinds = ['booking_requests', 'requests_done', 'page_drafts', 'news_drafts', 'hidden_items', 'waiting_files', 'notebook_proposals'];
        $this->assertSame($expectedKinds, array_keys($three));
        foreach ($expectedKinds as $kind) {
            $this->assertSame(3, $three[$kind]['count'], "bucket $kind must report count 3");
            $this->assertCount(3, $three[$kind]['examples'], "bucket $kind must carry 3 examples");
        }
        $this->assertSame('admin.php?module=collections&action=items&id=' . $col1PublicId, $three['hidden_items']['url']);
        $this->assertSame(['Hidden Item 3 (Reviews)', 'Hidden Item 2 (Reviews)', 'Hidden Item 1 (Reviews)'], $three['hidden_items']['examples']);

        // 3. 6 items in col1 (triggers >5 overflow while still 1 collection): URL stays col1, 2 queries for hidden_items
        for ($i = 4; $i <= 6; $i++) {
            $seedHiddenItem($col1Id, $i, date('Y-m-d H:i:s', time() - (100 - $i) * 60));
        }
        $this->clearPublicIdMemos();
        $db->queryCount = 0;
        $sixSingleCol = PendingReview::all($app, ['collections' => 'collections']);
        $this->assertSame(2, $db->queryCount, '6 hidden items in 1 collection must run 2 queries');
        $this->assertCount(1, $sixSingleCol);
        $this->assertSame(6, $sixSingleCol[0]['count']);
        $this->assertCount(PendingReview::EXAMPLES, $sixSingleCol[0]['examples']);
        $this->assertSame('admin.php?module=collections&action=items&id=' . $col1PublicId, $sixSingleCol[0]['url']);

        // 4. Add a 7th (OLDER) hidden item in col2: LIMIT 6 sees only col1, so COUNT(DISTINCT p.collection_id) must detect col2!
        $seedHiddenItem($col2Id, 7, date('Y-m-d H:i:s', time() - 3 * 86400));
        $this->clearPublicIdMemos();
        $db->queryCount = 0;
        $sevenTwoCols = PendingReview::all($app, ['collections' => 'collections']);
        $this->assertSame(2, $db->queryCount, '7 hidden items (6 newest in col1 + 7th older in col2) must run 2 queries');
        $this->assertSame(7, $sevenTwoCols[0]['count']);
        $this->assertCount(PendingReview::EXAMPLES, $sevenTwoCols[0]['examples']);
        $this->assertSame('admin.php?module=collections', $sevenTwoCols[0]['url'], '7th item in 2nd collection must switch URL to collections overview');

        // 5. Add an 8th (NEWEST) hidden item in col2 + bring all other buckets to 8 items:
        //    LIMIT 6 already sees 2 collections, so hidden_items runs COUNT(*) without DISTINCT; total 15 queries across 7 buckets
        $seedHiddenItem($col2Id, 8, date('Y-m-d H:i:s', time() - 10));
        $seedCommon(4, 8);

        $this->clearPublicIdMemos();
        $db->queryCount = 0;
        $eight = array_column(PendingReview::all($app, $modules), null, 'kind');
        $eightQueries = $db->queryCount;

        $this->assertSame(15, $eightQueries, '8 items per bucket must run 15 queries (2 per bucket + 1 for draft_comments)');
        foreach ($expectedKinds as $kind) {
            $this->assertSame(8, $eight[$kind]['count'], "bucket $kind must report exact count 8");
            $this->assertCount(PendingReview::EXAMPLES, $eight[$kind]['examples'], "bucket $kind must slice examples to 5");
        }
        $this->assertSame('admin.php?module=collections', $eight['hidden_items']['url']);
        $this->assertSame('Hidden Item 8 (Team)', $eight['hidden_items']['examples'][0]);
    }

    public function testHealthChecksPreloadsUserPublicIdsInConstantQueries(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $old = date('Y-m-d H:i:s', time() - 120 * 86400);

        $adminId = $db->insert('users', [
            'username' => 'h_admin',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'h_admin@example.test',
            'admin' => Auth::ADMIN,
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
            'last_login_at' => $now,
        ]);
        $settings = new Settings($db);
        $settings->set('site_url', 'http://localhost');
        $settings->set('time_zone', 'UTC');
        Extensions::save($settings, ['pages', 'claude']);

        $app = $this->makeAdminApp($adminId);

        $seedFlaggedSet = static function (int $start, int $end) use ($db, $now, $old): array {
            $ids = [];
            for ($i = $start; $i <= $end; $i++) {
                $ids['two_step'][] = $db->insert('users', [
                    'username' => "h_no2fa_$i",
                    'password' => password_hash('secret', PASSWORD_BCRYPT),
                    'email' => "h_no2fa_$i@example.test",
                    'admin' => Auth::ADMIN,
                    'totp_secret' => '',
                    'last_login_at' => $now,
                ]);
                $uUnused = $db->insert('users', [
                    'username' => "h_unused_$i",
                    'password' => password_hash('secret', PASSWORD_BCRYPT),
                    'email' => "h_unused_$i@example.test",
                    'admin' => Auth::EDITOR,
                    'last_login_at' => $old,
                ]);
                $ids['unused'][] = $uUnused;
                $db->insert('api_tokens', [
                    'user_id' => $uUnused,
                    'name' => "Legacy Token $i",
                    'token_hash' => hash('sha256', "h-tok-$i"),
                    'kind' => 'token',
                    'created_at' => $old,
                    'used_at' => $old,
                    'expires_at' => null,
                ]);
                $ids['blocked'][] = $db->insert('users', [
                    'username' => "h_blocked_$i",
                    'password' => password_hash('secret', PASSWORD_BCRYPT),
                    'email' => "h_blocked_$i@example.test",
                    'admin' => Auth::EDITOR,
                    'blocked' => true,
                    'last_login_at' => $now,
                ]);
            }

            return $ids;
        };

        // 1. Small set: 3 flagged users (1 per category)
        $seedFlaggedSet(1, 1);
        $this->clearPublicIdMemos();
        $db->queryCount = 0;
        $smallChecks = Health::checks($app);
        $smallQueries = $db->queryCount;

        // 2. Large set: 18 flagged users (6 per category) -> exact same query count!
        $moreIds = $seedFlaggedSet(2, 6);
        $this->clearPublicIdMemos();
        $db->queryCount = 0;
        $largeChecks = Health::checks($app);
        $largeQueries = $db->queryCount;

        $this->assertSame($smallQueries, $largeQueries, 'Health::checks() must use O(1) queries regardless of flagged user count');

        $byName = array_column($largeChecks, null, 'name');
        $this->assertCount(6, $byName['Two-step sign-in for administrators']['links'] ?? []);
        $this->assertCount(6, $byName['Unused accounts']['links'] ?? []);
        $this->assertCount(6, $byName['Unused Claude connections']['links'] ?? []);
        $this->assertCount(6, $byName['Connections without an expiry']['links'] ?? []);
        $this->assertCount(6, $byName['Blocked accounts']['links'] ?? []);

        // Verify actual public_ids appear in generated URLs
        $sampleTwoStepPub = (string) $db->value('SELECT public_id FROM {users} WHERE user_id = ?', [$moreIds['two_step'][0]]);
        $sampleBlockedPub = (string) $db->value('SELECT public_id FROM {users} WHERE user_id = ?', [$moreIds['blocked'][0]]);
        $twoStepUrls = array_column($byName['Two-step sign-in for administrators']['links'], 'url');
        $blockedUrls = array_column($byName['Blocked accounts']['links'], 'url');
        $this->assertTrue(in_array($app->url('admin.php?module=users&action=edit&id=' . $sampleTwoStepPub), $twoStepUrls, true));
        $this->assertTrue(in_array($app->url('admin.php?module=users&action=edit&id=' . $sampleBlockedPub), $blockedUrls, true));
    }

    public function testSearchPendingReturnsExactCountsInOneQuery(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');

        // Start from a clean state with everything indexed
        $db->run("UPDATE {news} SET search_text = 'indexed'");
        $db->run("UPDATE {pages} SET search_text = 'indexed'");
        $db->run("UPDATE {collection_items} SET search_text = 'indexed'");

        $catId = $db->insert('categories', ['name' => 'News', 'slug' => 'sp-news', 'description' => '']);
        $colId = $db->insert('collections', ['name' => 'Catalog', 'slug' => 'sp-catalog', 'fields' => '[]', 'detail' => false, 'admin_menu' => true, 'hidden_redirect' => '', 'preset' => '', 'updated_at' => $now]);

        // 2 unindexed + 1 indexed news
        for ($i = 1; $i <= 3; $i++) {
            $db->insert('news', [
                'category_id' => $catId,
                'slug' => "sp-article-$i",
                'title' => "Article $i",
                'intro' => '',
                'text' => 'body',
                'visible' => true,
                'published_at' => $now,
                'search_text' => $i === 3 ? 'indexed' : null,
            ]);
        }
        // 3 unindexed + 1 indexed pages
        for ($i = 1; $i <= 4; $i++) {
            $db->insert('pages', [
                'slug' => "sp-page-$i",
                'title' => "Page $i",
                'text' => 'body',
                'visible' => true,
                'search_text' => $i === 4 ? 'indexed' : null,
            ]);
        }
        // 4 unindexed + 1 indexed collection items
        for ($i = 1; $i <= 5; $i++) {
            $db->insert('collection_items', [
                'collection_id' => $colId,
                'name' => "Item $i",
                'slug' => "sp-item-$i",
                'data' => '{}',
                'visible' => true,
                'language' => '',
                'created_at' => $now,
                'search_text' => $i === 5 ? 'indexed' : null,
            ]);
        }

        $db->queryCount = 0;
        $pending = Search::pending($db);

        $this->assertSame(1, $db->queryCount, 'Search::pending() must execute exactly 1 query');
        $this->assertSame(['news' => 2, 'pages' => 3, 'items' => 4], $pending);
    }

    public function testClaudeConnectionFactsExecutesZeroQueriesWhenClaudeDisabled(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');

        $userId = $db->insert('users', [
            'username' => 'cc_off_admin',
            'password' => password_hash('secret', PASSWORD_BCRYPT),
            'email' => 'cc_off_admin@example.test',
            'admin' => Auth::ADMIN,
        ]);
        // Seed live token, active schedule, and waiting request to prove none of them are queried when disabled
        $db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => 'Claude',
            'token_hash' => hash('sha256', 'cc-off-token'),
            'kind' => 'token',
            'created_at' => $now,
            'used_at' => $now,
        ]);
        $db->insert('agent_schedules', [
            'name' => 'Requests check',
            'task' => 'requests',
            'text' => '',
            'cadence' => 'daily',
            'active' => true,
            'next_due' => date('Y-m-d H:i:s', time() + 3600),
            'created_at' => $now,
        ]);
        $db->insert('requests', [
            'author_id' => $userId,
            'title' => 'Waiting request',
            'text' => 'Pending',
            'status' => 'new',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $settings = new Settings($db);
        $settings->get('site_name'); // preload settings
        Extensions::save($settings, ['pages']); // claude disabled

        $db->queryCount = 0;
        $facts = ClaudeConnection::facts($db, $settings);

        $this->assertSame(0, $db->queryCount, 'ClaudeConnection::facts() must run 0 DB queries when claude extension is disabled');
        $this->assertSame([
            'enabled' => false,
            'connections' => 0,
            'last_call' => null,
            'expires' => null,
            'schedules' => [],
            'waiting' => 0,
            'oldest_waiting' => null,
        ], $facts);

        $db->queryCount = 0;
        $status = ClaudeConnection::status($db, $settings, true);
        $this->assertSame(0, $db->queryCount, 'ClaudeConnection::status() must run 0 DB queries when claude extension is disabled');
        $this->assertSame('off', $status['state']);
        $this->assertNull($status['pickup']);
        $this->assertSame(0, $status['waiting']);
        $this->assertFalse($status['expiring']);
    }
}
