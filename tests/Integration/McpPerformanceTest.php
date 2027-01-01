<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\Request;
use Talea\Core\Requests;
use Talea\Core\ShortLinks;
use Talea\Core\Uuid;
use Talea\Mcp\PublicIds;
use Talea\Mcp\Server;
use Talea\Mcp\Tools;
use Talea\Tests\Support\DatabaseTestCase;

/** Bounded DB query counts and exact output parity for batched MCP lookups and list/get tools. */
#[CoversClass(PublicIds::class)]
#[CoversClass(Server::class)]
#[CoversClass(Tools::class)]
#[CoversClass(Requests::class)]
#[CoversClass(ShortLinks::class)]
final class McpPerformanceTest extends DatabaseTestCase
{
    /** @return array{0: App, 1: Server, 2: \ReflectionMethod, 3: int} */
    private function bootServer(): array
    {
        $db = $this->db();
        $userId = $db->insert('users', [
            'username' => 'mcp_admin_' . bin2hex(random_bytes(4)),
            'email' => 'mcp-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'admin' => 2,
            'name' => 'MCP Admin',
        ]);
        $user = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]);

        $request = new Request([], [], [], ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php']);
        $app = new App(['db' => $this->dbConfig()], $request);
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $db);
        $app->settings()->set('site_url', 'https://example.test');
        $app->settings()->set('extensions', 'news,claude,short_links,enquiries,page_check');
        $app->settings()->get('site_url'); // warm Settings cache as Server::gate() does before process()
        $app->auth()->signInAs($user);
        $app->auth()->useConnection('Test', 'full', 'all');

        $server = new Server($app);
        $process = new \ReflectionMethod(Server::class, 'process');

        return [$app, $server, $process, $userId];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callTool(Server $server, \ReflectionMethod $process, string $tool, array $arguments = []): array
    {
        $response = $process->invoke($server, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ]);
        $this->assertIsArray($response);
        $this->assertArrayHasKey('result', $response);
        $this->assertEmpty($response['result']['isError'] ?? false, (string) ($response['result']['content'][0]['text'] ?? ''));

        $decoded = json_decode((string) $response['result']['content'][0]['text'], true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /** Clears Db public/internal id memos to simulate a fresh HTTP request on the same transaction. */
    private function resetIdMemos(Db $db): void
    {
        (new \ReflectionProperty(Db::class, 'publicIds'))->setValue($db, []);
        (new \ReflectionProperty(Db::class, 'internalIds'))->setValue($db, []);
    }

    public function testListPagesUsesBoundedQueriesForFiftyPages(): void
    {
        [$app, $server, $process] = $this->bootServer();
        $db = $app->db();
        for ($i = 1; $i <= 50; $i++) {
            $db->insert('pages', [
                'title' => "Page {$i}",
                'slug' => "perf-page-{$i}",
                'text' => "<p>Content {$i}</p>",
                'visible' => 1,
                'in_menu' => 1,
                'sort_order' => $i,
            ]);
        }

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $pages = $this->callTool($server, $process, 'list_pages');

        $this->assertCount(50, $pages);
        foreach ($pages as $page) {
            $this->assertTrue(Uuid::valid($page['id']));
        }
        $this->assertLessThanOrEqual(3, $db->queryCount, 'list_pages should batch all public_id lookups into 1 query');
    }

    public function testGetPageFetchesRowOnceAndPreservesShapeAndSecurity(): void
    {
        [$app, $server, $process] = $this->bootServer();
        $db = $app->db();
        $pageId = $db->insert('pages', [
            'title' => 'Locked Page',
            'slug' => 'locked-page',
            'description' => 'A well-written description for search engines that meets length targets.',
            'text' => '<h1>Locked Page</h1><p>Body text for locked page.</p>',
            'visible' => 1,
            'in_menu' => 1,
            'sort_order' => 1,
            'password_hash' => password_hash('page-secret', PASSWORD_DEFAULT),
            'focus_keywords' => 'locked page',
        ]);
        $uuid = $db->publicId('pages', $pageId);

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $page = $this->callTool($server, $process, 'get_page', ['id' => $uuid]);

        $this->assertSame($uuid, $page['id']);
        $this->assertSame('Locked Page', $page['title']);
        $this->assertTrue($page['password_protected']);
        $this->assertArrayHasKey('content_check', $page);
        $this->assertArrayHasKey('seo_analysis', $page);
        $this->assertArrayHasKey('content', $page);
        $this->assertArrayNotHasKey('password_hash', $page);
        $this->assertArrayNotHasKey('build', $page);
        $this->assertArrayNotHasKey('build_draft', $page);
        $this->assertArrayNotHasKey('head_code', $page);
        $this->assertLessThanOrEqual(9, $db->queryCount, 'get_page should fetch {pages} once and avoid redundant PublicIds queries');

        // A second call on the same Server/Db hits internalId() and publicId() memos with 0 ID queries
        $db->queryCount = 0;
        $again = $this->callTool($server, $process, 'get_page', ['id' => $uuid]);
        $this->assertSame($uuid, $again['id']);
        $this->assertLessThanOrEqual(6, $db->queryCount, 'repeated get_page should skip PublicIds DB queries');

        // Verify an invalid UUID is still strictly rejected via the fallback pass
        $bad = $process->invoke($server, [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'get_page', 'arguments' => ['id' => '00000000-0000-4000-8000-000000000000']],
        ]);
        $this->assertTrue((bool) ($bad['result']['isError'] ?? false));
    }

    public function testListRequestsFiltersOpenInSqlAndBatchesRelations(): void
    {
        [$app, $server, $process, $userId] = $this->bootServer();
        $db = $app->db();
        $now = date('Y-m-d H:i:s');

        $catId = $db->insert('categories', ['name' => 'Updates', 'slug' => 'updates', 'description' => '']);
        $pageId = $db->insert('pages', ['title' => 'Pricing', 'slug' => 'pricing', 'text' => '', 'visible' => 1]);
        $newsId = $db->insert('news', ['title' => 'Launch', 'slug' => 'launch', 'intro' => '', 'text' => '', 'category_id' => $catId, 'author_id' => $userId, 'published_at' => $now, 'visible' => 1]);
        $colId = $db->insert('collections', ['name' => 'Team', 'slug' => 'team', 'fields' => '[]', 'detail' => 1]);
        $itemId = $db->insert('collection_items', ['collection_id' => $colId, 'name' => 'Alice', 'slug' => 'alice', 'data' => '{}', 'visible' => 1, 'created_at' => $now]);

        $mediaIds = [];
        for ($i = 1; $i <= 4; $i++) {
            $mediaIds[] = $db->insert('media', [
                'name' => "Attachment {$i}",
                'image_path' => "media/att-{$i}.jpg",
                'thumb_path' => "media/att-{$i}-thumb.jpg",
                'image_width' => 400,
                'image_height' => 300,
                'image_size' => 2048,
                'owner_id' => $userId,
                'created_at' => $now,
            ]);
        }

        for ($i = 1; $i <= 100; $i++) {
            $db->insert('requests', [
                'created_at' => $now,
                'updated_at' => $now,
                'done_at' => $now,
                'author_id' => $userId,
                'title' => "Closed {$i}",
                'text' => "Done body {$i}",
                'about' => "page:{$pageId}",
                'attachments' => json_encode([$mediaIds[0]]),
                'status' => 'done',
            ]);
        }
        $abouts = ["page:{$pageId}", "news:{$newsId}", "item:{$itemId}", '/custom-path'];
        for ($i = 1; $i <= 20; $i++) {
            $reqId = $db->insert('requests', [
                'created_at' => $now,
                'updated_at' => $now,
                'author_id' => $userId,
                'title' => "Open {$i}",
                'text' => "Please handle {$i}",
                'about' => $abouts[$i % count($abouts)],
                'attachments' => json_encode([$mediaIds[$i % 4], $mediaIds[($i + 1) % 4]]),
                'status' => $i <= 10 ? 'new' : 'in_progress',
            ]);
            $db->insert('request_messages', [
                'request_id' => $reqId,
                'sender' => 'claude',
                'sender_name' => 'Claude',
                'text' => "Note {$i}",
                'links' => null,
                'created_at' => $now,
            ]);
        }

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $five = $this->callTool($server, $process, 'list_requests', ['status' => 'open', 'limit' => 5]);
        $queriesFor5 = $db->queryCount;
        $this->assertSame(5, $five['count']);

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $result = $this->callTool($server, $process, 'list_requests', ['status' => 'open', 'limit' => 20]);
        $queriesFor20 = $db->queryCount;

        $this->assertSame(20, $result['count']);
        $this->assertCount(20, $result['requests']);
        foreach ($result['requests'] as $req) {
            $this->assertContains($req['status'], ['new', 'in_progress']);
            $this->assertTrue(Uuid::valid($req['id']));
            $this->assertCount(2, $req['attachments']);
            $this->assertTrue(Uuid::valid($req['attachments'][0]['id']));
            $this->assertCount(1, $req['messages']);
            if ($req['about'] !== null && $req['about']['type'] !== 'url') {
                $this->assertTrue(Uuid::valid($req['about']['id']));
            }
        }
        $this->assertLessThanOrEqual(14, $queriesFor20, 'list_requests should batch about, attachments, messages, and public_ids');
        $this->assertLessThanOrEqual($queriesFor5, $queriesFor20, 'list_requests query count must be O(1) and not grow with result size');
    }

    public function testListShortLinksBatchesDomainTargetsAndPublicIds(): void
    {
        [$app, $server, $process, $userId] = $this->bootServer();
        $db = $app->db();
        $now = date('Y-m-d H:i:s');
        // a day back: PostgreSQL's NOW() is the start of the test's transaction, which this time must not pass however long the setup takes
        $publishedAt = date('Y-m-d H:i:s', time() - 86400);

        $catId = $db->insert('categories', ['name' => 'Blog', 'slug' => 'blog', 'description' => '']);
        $livePage = $db->insert('pages', ['title' => 'Live', 'slug' => 'live', 'text' => '', 'visible' => 1]);
        $trashedPage = $db->insert('pages', ['title' => 'Gone', 'slug' => 'gone', 'text' => '', 'visible' => 1, 'deleted_at' => $now]);
        $liveNews = $db->insert('news', ['title' => 'Post', 'slug' => 'post', 'intro' => '', 'text' => '', 'category_id' => $catId, 'author_id' => $userId, 'published_at' => $publishedAt, 'visible' => 1]);
        $colId = $db->insert('collections', ['name' => 'Items', 'slug' => 'items', 'fields' => '[]', 'detail' => 1]);
        $liveItem = $db->insert('collection_items', ['collection_id' => $colId, 'name' => 'One', 'slug' => 'one', 'data' => '{}', 'visible' => 1, 'created_at' => $now]);

        for ($i = 1; $i <= 50; $i++) {
            $data = [
                'path' => "sl-{$i}",
                'label' => "Short {$i}",
                'created_at' => $now,
                'utm_source' => 'print',
                'utm_medium' => '',
                'utm_campaign' => '',
                'utm_term' => '',
                'utm_content' => '',
                'expires_at' => $i === 1 ? '2020-01-01 00:00:00' : null,
            ];
            if ($i === 2) {
                $data += ['target_type' => 'page', 'target_id' => $trashedPage, 'target_url' => null];
            } elseif ($i % 4 === 0) {
                $data += ['target_type' => 'page', 'target_id' => $livePage, 'target_url' => null];
            } elseif ($i % 4 === 1) {
                $data += ['target_type' => 'news', 'target_id' => $liveNews, 'target_url' => null];
            } elseif ($i % 4 === 2) {
                $data += ['target_type' => 'item', 'target_id' => $liveItem, 'target_url' => null];
            } else {
                $data += ['target_type' => 'url', 'target_id' => null, 'target_url' => 'https://example.test/promo'];
            }
            $db->insert('short_links', $data);
        }

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $result = $this->callTool($server, $process, 'list_short_links');

        $this->assertCount(50, $result['short_links']);
        $byPath = array_column($result['short_links'], null, 'path');
        $this->assertTrue($byPath['sl-1']['expired']);
        $this->assertFalse($byPath['sl-2']['target_public']);
        $this->assertTrue($byPath['sl-4']['target_public']);
        $this->assertTrue($byPath['sl-5']['target_public']);
        $this->assertTrue($byPath['sl-6']['target_public']);
        $this->assertTrue($byPath['sl-3']['target_public']);
        foreach ($result['short_links'] as $link) {
            $this->assertTrue(Uuid::valid($link['id']));
            if ($link['target']['type'] !== 'url') {
                $this->assertTrue(Uuid::valid($link['target']['id']));
            }
        }
        $this->assertLessThanOrEqual(10, $db->queryCount, 'list_short_links should batch target resolution and public_id lookups');
    }

    public function testPublicIdsInAndBuildInBatchLookupsAndPreserveErrors(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $mediaIds = [];
        $mediaUuids = [];
        for ($i = 1; $i <= 50; $i++) {
            $id = $db->insert('media', [
                'name' => "File {$i}",
                'image_path' => "media/2026/10/mcp-in-{$i}.jpg",
                'thumb_path' => "media/2026/10/mcp-in-{$i}-thumb.jpg",
                'created_at' => $now,
            ]);
            $mediaIds[] = $id;
            $mediaUuids[] = (string) $db->value('SELECT public_id FROM {media} WHERE media_id = ?', [$id]);
        }

        // 50 UUIDs in PublicIds::in() must resolve in 1 query
        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $unresolved = false;
        $resolved = PublicIds::in($db, 'move_media', ['ids' => $mediaUuids], true, $unresolved);
        $this->assertFalse($unresolved);
        $this->assertSame($mediaIds, $resolved['ids']);
        $this->assertSame(1, $db->queryCount, 'PublicIds::in() with 50 UUIDs must issue 1 DB query');

        // Soft mode marks unresolved without throwing
        $missingUuid = Uuid::v4();
        $this->resetIdMemos($db);
        $soft = PublicIds::in($db, 'move_media', ['ids' => [$mediaUuids[0], $missingUuid]], false, $unresolved);
        $this->assertTrue($unresolved);
        $this->assertSame($mediaIds[0], $soft['ids'][0]);
        $this->assertSame($missingUuid, $soft['ids'][1]);

        // Strict mode preserves the exact error message on invalid and missing UUIDs
        try {
            PublicIds::in($db, 'get_page', ['id' => 'not-a-uuid']);
            $this->fail('Expected InvalidArgumentException for malformed UUID');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('The id given as “id” is not valid: rows are named by their public id (UUID), exactly as the list and get tools return it.', $e->getMessage());
        }
        try {
            PublicIds::in($db, 'get_page', ['id' => $missingUuid]);
            $this->fail('Expected InvalidArgumentException for unknown UUID');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('The id given as “id” is not valid: rows are named by their public id (UUID), exactly as the list and get tools return it.', $e->getMessage());
        }

        // PublicIds::buildIn() batches component and booking_service lookups to 1 query per table
        $compIds = [];
        $compUuids = [];
        $serviceIds = [];
        $serviceUuids = [];
        for ($i = 1; $i <= 10; $i++) {
            $cid = $db->insert('components', ['name' => "Comp {$i}", 'properties' => '[]', 'updated_at' => $now]);
            $compIds[] = $cid;
            $compUuids[] = (string) $db->value('SELECT public_id FROM {components} WHERE component_id = ?', [$cid]);
            $sid = $db->insert('booking_services', ['name' => "Service {$i}", 'duration_min' => 30]);
            $serviceIds[] = $sid;
            $serviceUuids[] = (string) $db->value('SELECT public_id FROM {booking_services} WHERE id = ?', [$sid]);
        }
        $children = [];
        foreach ($compUuids as $idx => $cuuid) {
            $children[] = ['type' => 'component', 'content' => ['component' => $cuuid]];
            $children[] = ['type' => 'booking', 'content' => ['service' => $serviceUuids[$idx]]];
        }
        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $converted = PublicIds::buildIn($db, ['v' => 1, 'children' => $children]);
        $this->assertSame(2, $db->queryCount, 'PublicIds::buildIn() should issue 1 query per referenced table');
        foreach ($compIds as $idx => $cid) {
            $this->assertSame($cid, $converted['children'][$idx * 2]['content']['component']);
            $this->assertSame($serviceIds[$idx], $converted['children'][$idx * 2 + 1]['content']['service']);
        }
    }

    public function testValidMcpTokenSkipsIpChecksWhileInvalidTokensStillCapAtTwenty(): void
    {
        [$app, $server, , $userId] = $this->bootServer();
        $db = $app->db();
        $rawToken = 'talea_' . bin2hex(random_bytes(24));
        $db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => 'Perf token',
            'token_hash' => hash('sha256', $rawToken),
            'access' => 'full',
            'tool_set' => 'all',
            'kind' => 'personal',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $userMethod = new \ReflectionMethod(Server::class, 'user');
        $previousHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
        try {
            // Valid token: 1 query (token + user join), 0 {ip_checks} queries
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $rawToken;
            $db->queryCount = 0;
            $authenticated = $userMethod->invoke($server);
            $this->assertIsArray($authenticated);
            $this->assertSame($userId, (int) $authenticated['user_id']);
            $this->assertSame(1, $db->queryCount, 'valid MCP token must not query {ip_checks}');
            $this->assertSame(0, (int) $db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'mcp'"));

            // Invalid tokens: recorded up to the 20-row cap per 15 minutes
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer talea_' . str_repeat('a', 48);
            for ($i = 0; $i < 25; $i++) {
                $this->assertNull($userMethod->invoke($server));
            }
            $this->assertSame(20, (int) $db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'mcp' AND target = 0"), 'invalid MCP tokens cap {ip_checks} writes at 20');

            // After hitting the cap, another invalid attempt runs token lookup + ip_checks count only (no insert)
            $db->queryCount = 0;
            $this->assertNull($userMethod->invoke($server));
            $this->assertSame(2, $db->queryCount, 'capped invalid token skips {ip_checks} insert');

            // A valid token from the same IP still succeeds in 1 query (never refused, 0 {ip_checks} queries)
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $rawToken;
            $db->queryCount = 0;
            $afterCap = $userMethod->invoke($server);
            $this->assertIsArray($afterCap);
            $this->assertSame($userId, (int) $afterCap['user_id']);
            $this->assertSame(1, $db->queryCount, 'valid MCP token still skips {ip_checks} after invalid attempts');
        } finally {
            if ($previousHeader === null) {
                unset($_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['HTTP_AUTHORIZATION'] = $previousHeader;
            }
        }
    }

    public function testRejectedRealMcpTokensStillRecordIpChecks(): void
    {
        [$app, $server, , $userId] = $this->bootServer();
        $db = $app->db();
        $now = date('Y-m-d H:i:s');

        $blockedUserId = $db->insert('users', [
            'username' => 'mcp_blocked_' . bin2hex(random_bytes(4)),
            'email' => 'mcp-blocked-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'admin' => 2,
            'name' => 'Blocked MCP User',
            'blocked' => true,
        ]);

        $expiredToken = 'talea_oa_' . bin2hex(random_bytes(24));
        $db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => 'Expired OAuth token',
            'token_hash' => hash('sha256', $expiredToken),
            'access' => 'full',
            'tool_set' => 'all',
            'kind' => 'access',
            'expires_at' => date('Y-m-d H:i:s', time() - 3600),
            'created_at' => $now,
        ]);

        // Use a bearer-shaped token so the lookup reaches CONNECTION_SQL and exercises t.kind <> 'refresh'
        $refreshToken = 'talea_oa_' . bin2hex(random_bytes(24));
        $db->insert('api_tokens', [
            'user_id' => $userId,
            'name' => 'Refresh token',
            'token_hash' => hash('sha256', $refreshToken),
            'access' => 'full',
            'tool_set' => 'all',
            'kind' => 'refresh',
            'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            'created_at' => $now,
        ]);

        $blockedToken = 'talea_' . bin2hex(random_bytes(24));
        $db->insert('api_tokens', [
            'user_id' => $blockedUserId,
            'name' => 'Blocked user token',
            'token_hash' => hash('sha256', $blockedToken),
            'access' => 'full',
            'tool_set' => 'all',
            'kind' => 'personal',
            'created_at' => $now,
        ]);

        $userMethod = new \ReflectionMethod(Server::class, 'user');
        $previousHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
        try {
            $this->assertSame(0, (int) $db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'mcp' AND target = 0"));

            foreach ([$expiredToken => 'expired token', $refreshToken => 'refresh token', $blockedToken => 'blocked user token'] as $raw => $label) {
                $before = (int) $db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'mcp' AND target = 0");
                $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $raw;
                $this->assertNull($userMethod->invoke($server), $label . ' must be rejected');
                $this->assertSame($before + 1, (int) $db->value("SELECT COUNT(*) FROM {ip_checks} WHERE type = 'mcp' AND target = 0"), $label . ' must still be recorded in {ip_checks}');
            }
        } finally {
            if ($previousHeader === null) {
                unset($_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['HTTP_AUTHORIZATION'] = $previousHeader;
            }
        }
    }
}
