<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Builder\Build;
use Talea\Builder\Experiments;
use Talea\Builder\FormRecords;
use Talea\Core\AgentJournal;
use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\Members;
use Talea\Core\Request;
use Talea\Core\Uuid;
use Talea\Mcp\Server;
use Talea\Mcp\Tools;
use Talea\Tests\Support\DatabaseTestCase;

/** Bounded DB query counts and output parity for batched MCP list/schema/write tools and Experiments::all(). */
#[CoversClass(Experiments::class)]
#[CoversClass(Tools::class)]
final class McpRemainingBatchQueriesTest extends DatabaseTestCase
{
    /** @return array{0: App, 1: Server, 2: \ReflectionMethod, 3: int} */
    private function bootServer(int $adminLevel = 2): array
    {
        $db = $this->db();
        $userId = $db->insert('users', [
            'username' => 'mcp_user_' . bin2hex(random_bytes(4)),
            'email' => 'mcp-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'admin' => $adminLevel,
            'name' => 'MCP User',
        ]);
        $user = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]);

        $request = new Request([], [], [], ['HTTPS' => 'on', 'HTTP_HOST' => 'example.test', 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp', 'SCRIPT_NAME' => '/index.php']);
        $app = new App(['db' => $this->dbConfig()], $request);
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $db);
        $app->settings()->set('site_url', 'https://example.test');
        $app->settings()->set('extensions', 'news,claude,short_links,enquiries,page_check,stats,members');
        $app->settings()->get('site_url');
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

    public function testExperimentsAllAndListExperimentsBatchCountsAndPublicIds(): void
    {
        [$app, $server, $process] = $this->bootServer();
        $db = $app->db();
        $now = date('Y-m-d H:i:s');
        $today = date('Y-m-d');

        // Empty table guard
        $db->queryCount = 0;
        $this->assertSame([], Experiments::all($db));
        $this->assertSame(1, $db->queryCount);
        $db->queryCount = 0;
        $this->assertSame([], $this->callTool($server, $process, 'list_experiments'));
        $this->assertSame(1, $db->queryCount);

        $pageIds = [];
        for ($i = 1; $i <= 30; $i++) {
            $pageIds[] = $db->insert('pages', [
                'title' => "Exp Page {$i}",
                'slug' => "exp-page-{$i}",
                'text' => '',
                'visible' => 1,
            ]);
        }
        $compIds = [];
        for ($i = 1; $i <= 10; $i++) {
            $compIds[] = $db->insert('components', [
                'name' => "Exp Comp {$i}",
                'properties' => '[]',
                'build' => Build::toJson(['v' => 1, 'children' => []]),
                'site_id' => 1,
                'updated_at' => $now,
            ]);
        }

        $expIds = [];
        for ($i = 0; $i < 20; $i++) {
            $isPage = $i >= 10;
            $expId = $db->insert('experiments', [
                'name' => sprintf('Experiment %02d', $i + 1),
                'kind' => $isPage ? 'page' : 'element',
                'page_id' => $pageIds[$i % 10],
                'element_id' => $isPage ? null : 'el' . ($i + 1),
                'variant_page_id' => $isPage ? $pageIds[10 + ($i % 10)] : null,
                'variant_component_id' => $isPage ? null : $compIds[$i % 10],
                'goal_type' => 'page',
                'goal_target' => '',
                'goal_page_id' => $pageIds[20 + ($i % 10)],
                'status' => 'running',
                'started_at' => date('Y-m-d H:i:s', time() - 10 * 86400),
                'created_at' => $now,
            ]);
            $expIds[] = $expId;
            if ($i < 18) { // leave last 2 without stats rows to test empty fallback
                $db->upsert('stats_experiments', ['day' => $today, 'experiment_id' => $expId, 'variant' => 'a', 'views' => 250 + $i, 'goals' => 10 + $i], ['day', 'experiment_id', 'variant']);
                $db->upsert('stats_experiments', ['day' => $today, 'experiment_id' => $expId, 'variant' => 'b', 'views' => 260 + $i, 'goals' => 25 + $i], ['day', 'experiment_id', 'variant']);
            }
        }

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $all = Experiments::all($db);
        $this->assertCount(20, $all);
        $this->assertSame(2, $db->queryCount, 'Experiments::all() should fetch experiments and batch stats_experiments in 2 queries');

        // Public IDs for experiments and primary pages were remembered with 0 extra DB hits
        $db->queryCount = 0;
        foreach ($all as $row) {
            $this->assertSame((string) $row['public_id'], $db->publicId('experiments', (int) $row['experiment_id']));
            $this->assertSame((string) $row['page_public_id'], $db->publicId('pages', (int) $row['page_id']));
        }
        $this->assertSame(0, $db->queryCount, 'rememberPublicId() should prevent per-row publicId lookups');

        // Output parity with single-row describe()
        $byId = array_column($all, null, 'experiment_id');
        foreach ($expIds as $idx => $expId) {
            $expectedCounts = $idx < 18
                ? ['a' => ['views' => 250 + $idx, 'goals' => 10 + $idx], 'b' => ['views' => 260 + $idx, 'goals' => 25 + $idx]]
                : ['a' => ['views' => 0, 'goals' => 0], 'b' => ['views' => 0, 'goals' => 0]];
            $this->assertSame($expectedCounts, $byId[$expId]['counts']);
        }

        // list_experiments MCP tool should run in 4 queries total
        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $listed = $this->callTool($server, $process, 'list_experiments');
        $this->assertCount(20, $listed);
        $this->assertLessThanOrEqual(4, $db->queryCount, 'list_experiments should batch stats and public_ids across pages and components');

        foreach ($listed as $item) {
            $this->assertTrue(Uuid::valid($item['id']));
            $this->assertTrue(Uuid::valid($item['page']));
            if ($item['kind'] === 'page') {
                $this->assertTrue(Uuid::valid($item['version_b']['page']));
            } else {
                $this->assertTrue(Uuid::valid($item['version_b']['component']));
            }
            $this->assertMatchesRegularExpression('/^page [0-9a-f-]{36}$/', $item['goal']);
        }
    }

    public function testBuilderSchemaOmitsComponentBlobsAndBatchesPublicIds(): void
    {
        [$app, $server, $process] = $this->bootServer();
        $db = $app->db();
        $now = date('Y-m-d H:i:s');

        $expectedCompPids = [];
        for ($i = 1; $i <= 30; $i++) {
            $cid = $db->insert('components', [
                'name' => sprintf('Comp %02d', $i),
                'properties' => json_encode([['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Hi']]),
                'build' => Build::toJson(['v' => 1, 'children' => [['id' => 'a', 'type' => 'section', 'children' => []]]]),
                'build_draft' => Build::toJson(['v' => 1, 'children' => [['id' => 'b', 'type' => 'section', 'children' => []]]]),
                'site_id' => 1,
                'updated_at' => $now,
            ]);
            $expectedCompPids[sprintf('Comp %02d', $i)] = $db->publicId('components', $cid);
        }
        $expectedSecPids = [];
        for ($i = 1; $i <= 40; $i++) {
            $sid = $db->insert('sections', [
                'name' => sprintf('Section %02d', $i),
                'element' => json_encode(['id' => "s{$i}", 'type' => 'section', 'children' => []]),
                'updated_at' => $now,
            ]);
            $expectedSecPids[sprintf('Section %02d', $i)] = $db->publicId('sections', $sid);
        }

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $schema = $this->callTool($server, $process, 'builder_schema');
        $this->assertLessThanOrEqual(3, $db->queryCount, 'builder_schema should query components, sections, and classes without per-row publicId lookups');

        $this->assertArrayHasKey('note', $schema['components']);
        $this->assertArrayHasKey('note', $schema['saved_sections']);

        $comps = array_values(array_filter($schema['components'], 'is_array'));
        $this->assertCount(30, $comps);
        foreach ($comps as $comp) {
            $this->assertSame($expectedCompPids[$comp['name']], $comp['id']);
            $this->assertCount(1, $comp['properties']);
            $this->assertSame('heading', $comp['properties'][0]['key']);
        }

        $secs = array_values(array_filter($schema['saved_sections'], 'is_array'));
        $this->assertCount(40, $secs);
        foreach ($secs as $sec) {
            $this->assertSame($expectedSecPids[$sec['name']], $sec['id']);
        }
    }

    public function testListFormLinksBatchesFormsAndItemPublicIds(): void
    {
        [$app, $server, $process] = $this->bootServer();
        $db = $app->db();
        $now = date('Y-m-d H:i:s');

        // Empty list guard
        $db->queryCount = 0;
        $this->assertSame(['links' => []], $this->callTool($server, $process, 'list_form_links'));
        $this->assertSame(1, $db->queryCount);

        $colId = $db->insert('collections', ['name' => 'Testimonials', 'slug' => 'testimonials', 'fields' => json_encode([['key' => 'quote', 'label' => 'Quote', 'type' => 'text']]), 'detail' => 1]);
        $itemIds = [];
        $itemPids = [];
        for ($i = 1; $i <= 50; $i++) {
            $iid = $db->insert('collection_items', [
                'collection_id' => $colId,
                'name' => "Item {$i}",
                'slug' => "fl-item-{$i}",
                'data' => json_encode(['quote' => "Quote {$i}"]),
                'visible' => 1,
                'created_at' => $now,
            ]);
            $itemIds[] = $iid;
            $itemPids[$iid] = $db->publicId('collection_items', $iid);
        }

        $formIds = [];
        $formPids = [];
        $firstFieldKeys = [];
        $firstFieldLabel = '';
        for ($i = 1; $i <= 5; $i++) {
            $formBuild = FormRecords::starterBuild('enquiry');
            $formBuild['children'][0]['content']['access'] = 'link';
            $fieldKey = (string) $formBuild['children'][0]['content']['fields'][0]['key'];
            $firstFieldLabel = (string) $formBuild['children'][0]['content']['fields'][0]['label'];
            $fid = $db->insert('forms', [
                'name' => "Link Form {$i}",
                'build' => Build::toJson($formBuild),
                'build_draft' => Build::toJson($formBuild),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $formIds[] = $fid;
            $formPids[$fid] = $db->publicId('forms', $fid);
            $firstFieldKeys[$fid] = $fieldKey;
        }

        $expectedLinkPids = [];
        for ($i = 0; $i < 50; $i++) {
            $fid = $formIds[$i % 5];
            $key = $firstFieldKeys[$fid];
            $drafts = $i % 2 === 0
                ? [['at' => $now, 'by' => 'site', 'values' => [$key => "Site {$i}"]], ['at' => $now, 'by' => 'person', 'values' => [$key => "Visitor {$i}"]]]
                : [['at' => $now, 'by' => 'site', 'values' => [$key => "Site {$i}"]]];
            $lid = $db->insert('form_links', [
                'form_id' => $fid,
                'token_hash' => hash('sha256', "fl-token-{$i}"),
                'email' => "p{$i}@example.test",
                'label' => "Person {$i}",
                'created_at' => $now,
                'expires_at' => date('Y-m-d H:i:s', time() + 30 * 86400),
                'drafts' => json_encode($drafts),
                'item_id' => $itemIds[$i],
                'target_item_id' => $itemIds[($i + 1) % 50],
                'state' => 'waiting',
            ]);
            $expectedLinkPids["Person {$i}"] = $db->publicId('form_links', $lid);
        }

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $result = $this->callTool($server, $process, 'list_form_links');
        $this->assertLessThanOrEqual(3, $db->queryCount, 'list_form_links should run in 3 queries: links, forms, and preloaded item public_ids');

        $this->assertCount(50, $result['links']);
        $byLabel = array_column($result['links'], null, 'label');
        for ($i = 0; $i < 50; $i++) {
            $link = $byLabel["Person {$i}"];
            $this->assertSame($expectedLinkPids["Person {$i}"], $link['id']);
            $this->assertSame($formPids[$formIds[$i % 5]], $link['form']);
            $this->assertSame('Link Form ' . (($i % 5) + 1), $link['form_name']);
            $this->assertSame($itemPids[$itemIds[$i]], $link['answer_item']);
            $this->assertSame($itemPids[$itemIds[($i + 1) % 50]], $link['reviews']);
            if ($i % 2 === 0) {
                $this->assertSame([$firstFieldLabel => "Visitor {$i}"], $link['prefill']);
                $this->assertSame(['prefill'], $link['untrusted']);
            } else {
                $this->assertSame([$firstFieldLabel => "Site {$i}"], $link['prefill']);
                $this->assertArrayNotHasKey('untrusted', $link);
            }
        }
    }

    public function testListOwnerSitesRemembersPublicIdsForRedirectsAndLookParents(): void
    {
        $prevEnv = getenv('TALEA_MULTISITE');
        putenv('TALEA_MULTISITE=1');
        $_ENV['TALEA_MULTISITE'] = '1';
        $_SERVER['TALEA_MULTISITE'] = '1';

        try {
            [$app, $server, $process] = $this->bootServer();
            $db = $app->db();
            $now = date('Y-m-d H:i:s');

            // Ensure site 1 exists and measure with 2 sites vs 8 sites
            $site1Id = (int) $db->value('SELECT site_id FROM {sites} ORDER BY site_id LIMIT 1');
            $site1Pid = $db->publicId('sites', $site1Id);

            $site2Id = $db->insert('sites', [
                'name' => 'Site 2',
                'slug' => 'site-2',
                'prefix' => 'tl2_',
                'status' => 'archived',
                'redirect_to_site_id' => $site1Id,
                'created_at' => $now,
            ]);
            $site2Pid = $db->publicId('sites', $site2Id);

            $this->resetIdMemos($db);
            $db->queryCount = 0;
            $twoSites = $this->callTool($server, $process, 'list_owner_sites');
            $queriesForTwo = $db->queryCount;

            $prevId = $site2Id;
            $expectedRefs = [$site2Pid => ['redirect_to' => $site1Pid, 'look_parent' => null]];
            for ($i = 3; $i <= 8; $i++) {
                $isArchived = $i % 2 === 0;
                $sid = $db->insert('sites', [
                    'name' => "Site {$i}",
                    'slug' => "site-{$i}",
                    'prefix' => "tl{$i}_",
                    'status' => $isArchived ? 'archived' : 'paused',
                    'redirect_to_site_id' => $isArchived ? $prevId : null,
                    'look_parent_id' => $isArchived ? null : $prevId,
                    'created_at' => $now,
                ]);
                $pid = $db->publicId('sites', $sid);
                $prevPid = $db->publicId('sites', $prevId);
                $expectedRefs[$pid] = [
                    'redirect_to' => $isArchived ? $prevPid : null,
                    'look_parent' => $isArchived ? null : $prevPid,
                ];
                $prevId = $sid;
            }

            $this->resetIdMemos($db);
            $db->queryCount = 0;
            $eightSites = $this->callTool($server, $process, 'list_owner_sites');
            $queriesForEight = $db->queryCount;

            $this->assertCount(2, $twoSites['sites']);
            $this->assertCount(8, $eightSites['sites']);
            $this->assertSame($queriesForTwo, $queriesForEight, 'list_owner_sites query count must not grow with redirect_to_site_id / look_parent_id references');

            $byId = array_column($eightSites['sites'], null, 'id');
            foreach ($expectedRefs as $pid => $refs) {
                $this->assertSame($refs['redirect_to'], $byId[$pid]['redirect_to']);
                $this->assertSame($refs['look_parent'], $byId[$pid]['look_parent']);
            }
        } finally {
            if ($prevEnv === false) {
                putenv('TALEA_MULTISITE');
                unset($_ENV['TALEA_MULTISITE'], $_SERVER['TALEA_MULTISITE']);
            } else {
                putenv('TALEA_MULTISITE=' . $prevEnv);
                $_ENV['TALEA_MULTISITE'] = $prevEnv;
                $_SERVER['TALEA_MULTISITE'] = $prevEnv;
            }
        }
    }

    public function testMoveMediaBatchesQueriesRespectsNullOwnerSkipAndSupportsUndoJournal(): void
    {
        if ($this->db()->pdo()->inTransaction()) {
            $this->db()->pdo()->rollBack(); // AgentJournal::undo() opens its own transaction
        }
        [$app, $server, $process, $adminId] = $this->bootServer(2);
        $db = $app->db();
        $now = date('Y-m-d H:i:s');

        try {
            $otherUserId = $db->insert('users', [
                'username' => 'other_editor_' . bin2hex(random_bytes(4)),
                'email' => 'editor-' . bin2hex(random_bytes(4)) . '@example.test',
                'password' => password_hash('secret', PASSWORD_DEFAULT),
                'admin' => 1,
                'name' => 'Other Editor',
            ]);
            $folderId = $db->insert('media_folders', ['name' => 'Batch Folder']);
            $folderPid = $db->publicId('media_folders', $folderId);

            // Empty ids guard (0 DB queries in handler)
            $tools = new Tools($app);
            $db->queryCount = 0;
            $emptyResult = $tools->call('move_media', ['ids' => [], 'folder' => $folderId]);
            $this->assertSame(['moved' => [], 'folder' => $folderId], $emptyResult);
            $this->assertSame(0, $db->queryCount);

            $insertMedia = static fn (?int $ownerId, int $n): int => $db->insert('media', [
                'name' => "File {$n}",
                'image_path' => "media/file-{$n}.jpg",
                'thumb_path' => "media/file-{$n}-thumb.jpg",
                'image_width' => 200,
                'image_height' => 200,
                'image_size' => 1024,
                'owner_id' => $ownerId,
                'created_at' => $now,
            ]);

            $adminFiles = [];
            for ($i = 1; $i <= 25; $i++) {
                $adminFiles[] = $insertMedia($adminId, $i);
            }
            $nullOwnerFiles = [$insertMedia(null, 101), $insertMedia(null, 102)];
            $otherFiles = [$insertMedia($otherUserId, 201), $insertMedia($otherUserId, 202)];

            // Handler-level query budget: 1 SELECT + 1 UPDATE for 25+2 files (even with skipped null owners and duplicates)
            $orderedInput = [$adminFiles[4], $nullOwnerFiles[0], $adminFiles[0], $otherFiles[0], $adminFiles[2], $nullOwnerFiles[1], $adminFiles[0], ...array_slice($adminFiles, 5)];
            $db->queryCount = 0;
            $handlerRes = $tools->call('move_media', ['ids' => $orderedInput, 'folder' => $folderId]);
            $this->assertSame(2, $db->queryCount, 'toolMoveMedia should batch owner lookup and UPDATE into 2 queries');
            $expectedOrder = [$adminFiles[4], $adminFiles[0], $otherFiles[0], $adminFiles[2], ...array_slice($adminFiles, 5)];
            $this->assertSame($expectedOrder, $handlerRes['moved'], 'moved ids must preserve input order and skip owner_id IS NULL even for admins');
            $this->assertSame(2, $handlerRes['skipped']);
            $this->assertNull($db->value('SELECT folder_id FROM {media} WHERE media_id = ?', [$nullOwnerFiles[0]]));
            $this->assertNull($db->value('SELECT folder_id FROM {media} WHERE media_id = ?', [$nullOwnerFiles[1]]));

            // Reset folder_id to NULL and test full MCP call with AgentJournal + undo
            $db->run('UPDATE {media} SET folder_id = NULL');
            $journalPids = array_map(fn (int $id): string => $db->publicId('media', $id), [$adminFiles[1], $nullOwnerFiles[0], $adminFiles[3], $otherFiles[1]]);
            $mcpRes = $this->callTool($server, $process, 'move_media', ['ids' => $journalPids, 'folder' => $folderPid]);
            $this->assertSame([
                $db->publicId('media', $adminFiles[1]),
                $db->publicId('media', $adminFiles[3]),
                $db->publicId('media', $otherFiles[1]),
            ], $mcpRes['moved']);
            $this->assertSame(1, $mcpRes['skipped']);

            $sessionId = (int) $db->value('SELECT MAX(id) FROM {agent_sessions}');
            $this->assertGreaterThan(0, $sessionId);
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {agent_journal} WHERE session_id = ? AND untracked IS NOT NULL', [$sessionId]), 'batched UPDATE must be tracked row-by-row by AgentJournal::aroundRaw()');
            $this->assertSame(3, (int) $db->value("SELECT COUNT(*) FROM {agent_journal} WHERE session_id = ? AND tbl = 'media'", [$sessionId]));

            $undone = AgentJournal::undo($app, $sessionId);
            $this->assertSame(3, $undone['restored']);
            $this->assertSame([], $undone['conflicts']);
            $this->assertSame([], $undone['untracked']);
            foreach ([$adminFiles[1], $adminFiles[3], $otherFiles[1]] as $id) {
                $this->assertNull($db->value('SELECT folder_id FROM {media} WHERE media_id = ?', [$id]));
            }

            // Non-admin user can move only their own files (not admin's and not owner_id IS NULL)
            $otherUser = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$otherUserId]);
            $app->auth()->signInAs($otherUser);
            $editorRes = $tools->call('move_media', ['ids' => [$adminFiles[0], $otherFiles[0], $nullOwnerFiles[0], $otherFiles[1]], 'folder' => $folderId]);
            $this->assertSame([$otherFiles[0], $otherFiles[1]], $editorRes['moved']);
            $this->assertSame(2, $editorRes['skipped']);
        } finally {
            $db->emptyTables(['agent_journal', 'agent_sessions', 'media', 'media_folders', 'change_log', 'events']);
        }
    }

    public function testSavePartVariantBatchesPageValidationAndPreservesOrder(): void
    {
        [$app] = $this->bootServer();
        $db = $app->db();
        $tools = new Tools($app);
        $now = date('Y-m-d H:i:s');

        $validIds = [];
        for ($i = 1; $i <= 20; $i++) {
            $validIds[] = $db->insert('pages', ['title' => "PV {$i}", 'slug' => "pv-{$i}", 'text' => '', 'visible' => 1, 'language' => '']);
        }
        $trashedId = $db->insert('pages', ['title' => 'Trashed', 'slug' => 'pv-trashed', 'text' => '', 'visible' => 1, 'language' => '', 'deleted_at' => $now]);
        $otherLangId = $db->insert('pages', ['title' => 'German', 'slug' => 'pv-de', 'text' => '', 'visible' => 1, 'language' => 'de']);

        // Empty pages guard
        $db->queryCount = 0;
        $emptyRes = $tools->call('save_part_variant', ['part' => 'header', 'name' => 'Empty Header', 'pages' => []]);
        $this->assertSame([], $emptyRes['pages']);
        $emptyQueries = $db->queryCount;

        // 20 valid pages (reversed) + invalid/trashed/wrong-language ids: only +1 query over empty
        $reversed = array_reverse($validIds);
        $input = [...array_slice($reversed, 0, 10), $trashedId, $otherLangId, 999999, 0, ...array_slice($reversed, 10)];
        $db->queryCount = 0;
        $res = $tools->call('save_part_variant', ['part' => 'header', 'name' => 'Landing Header', 'pages' => $input]);
        $this->assertSame($reversed, $res['pages'], 'valid pages must preserve original input order while dropping trashed, wrong-language, and missing pages');
        $this->assertLessThanOrEqual($emptyQueries + 1, $db->queryCount, 'save_part_variant should validate all pages in 1 batched SELECT');
    }

    public function testSetContentGroupsBatchesGroupExistenceCheck(): void
    {
        if ($this->db()->pdo()->inTransaction()) {
            $this->db()->pdo()->rollBack(); // Members::setContentGroupIds() opens its own transaction
        }
        [$app] = $this->bootServer();
        $db = $app->db();
        $tools = new Tools($app);
        $now = date('Y-m-d H:i:s');

        try {
            $pageId = $db->insert('pages', ['title' => 'Gated', 'slug' => 'gated-page', 'text' => '', 'visible' => 1]);
            $groupIds = [];
            for ($i = 1; $i <= 20; $i++) {
                $groupIds[] = $db->insert('member_groups', ['name' => sprintf('Group %02d', $i), 'created_at' => $now]);
            }

            // Warm identity/schema metadata before comparing 2 vs 20 groups
            $tools->call('set_content_groups', ['type' => 'page', 'id' => $pageId, 'groups' => [$groupIds[0]]]);

            // Compare handler query count for 2 groups vs 20 groups:
            // Members::setContentGroupIds inserts 1 row per group (+18 queries for 18 more groups),
            // while validation stays O(1) (1 COUNT query instead of 20).
            $db->queryCount = 0;
            $tools->call('set_content_groups', ['type' => 'page', 'id' => $pageId, 'groups' => array_slice($groupIds, 0, 2)]);
            $queriesFor2 = $db->queryCount;

            $db->queryCount = 0;
            $res = $tools->call('set_content_groups', ['type' => 'page', 'id' => $pageId, 'groups' => [...$groupIds, $groupIds[0]]]);
            $queriesFor20 = $db->queryCount;

            $this->assertCount(21, $res['groups']);
            $this->assertSame($groupIds, Members::contentGroupIds($db, 'page', $pageId));
            $this->assertLessThanOrEqual($queriesFor2 + 18, $queriesFor20, 'validation should stay 1 query (growth is only the 18 extra content_groups inserts)');

            // Empty groups guard clears gating without querying member_groups
            $tools->call('set_content_groups', ['type' => 'page', 'id' => $pageId, 'groups' => []]);
            $this->assertSame([], Members::contentGroupIds($db, 'page', $pageId));

            // Unknown group throws InvalidArgumentException
            try {
                $tools->call('set_content_groups', ['type' => 'page', 'id' => $pageId, 'groups' => [$groupIds[0], 999999]]);
                $this->fail('Expected InvalidArgumentException for unknown group');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('A group does not exist. Use list_member_groups.', $e->getMessage());
            }

            // Negative group id rejected before querying member_groups
            $db->queryCount = 0;
            try {
                $tools->call('set_content_groups', ['type' => 'page', 'id' => $pageId, 'groups' => [-5]]);
                $this->fail('Expected InvalidArgumentException for negative group id');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('A group does not exist. Use list_member_groups.', $e->getMessage());
                $this->assertSame(1, $db->queryCount, 'negative group id should fail without querying member_groups (only the page lookup runs)');
            }
        } finally {
            $db->emptyTables(['content_groups', 'member_groups', 'pages', 'change_log']);
        }
    }
}
