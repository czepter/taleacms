<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\Modules\Collections;
use Talea\Admin\Modules\Media;
use Talea\Admin\Modules\Menu;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Db;
use Talea\Core\Look;
use Talea\Core\Request;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Verifies O(1) read query bounds and exact behavioral parity for CollectionOrderActions,
 * Menu::actionList/actionSave, and Media::actionSaveAlts.
 */
#[CoversClass(Collections::class)]
#[CoversClass(Menu::class)]
#[CoversClass(Media::class)]
final class AdminBulkPreloadTest extends DatabaseTestCase
{
    /** @param array<string, string> $get @param array<string, mixed> $post @param array<string, mixed> $user */
    private function makeApp(array $get, array $post, string $method, array $user): App
    {
        $_SESSION = ['_csrf' => 'test-csrf'];
        $_POST = $post;
        $req = new Request($get, $post, ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/admin.php', 'SCRIPT_NAME' => '/admin.php', 'HTTP_HOST' => 'localhost']);
        $app = new App(['db' => $this->dbConfig()], $req);
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());
        (new \ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $user);
        $app->settings()->get('site_url');

        return $app;
    }

    /** @return array<string, mixed> */
    private function createUser(int $admin): array
    {
        $db = $this->db();
        $id = $db->insert('users', [
            'username' => 'bulk_' . $admin . '_' . bin2hex(random_bytes(3)),
            'email' => 'bulk-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'name' => 'Bulk User',
            'admin' => $admin,
        ]);

        return (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    private function resetIdMemos(Db $db): void
    {
        (new \ReflectionProperty(Db::class, 'publicIds'))->setValue($db, []);
        (new \ReflectionProperty(Db::class, 'internalIds'))->setValue($db, []);
    }

    public function testCollectionSaveOrderUsesConstantReadQueriesAndRespectsRules(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $admin = $this->createUser(2);
        $author = $this->createUser(0);

        $colId = $db->insert('collections', ['name' => 'Catalog', 'slug' => 'catalog', 'fields' => '[]', 'updated_at' => $now]);
        $colUuid = (string) $db->value('SELECT public_id FROM {collections} WHERE collection_id = ?', [$colId]);
        $otherColId = $db->insert('collections', ['name' => 'Other', 'slug' => 'other-col', 'fields' => '[]', 'updated_at' => $now]);
        $otherItemId = $db->insert('collection_items', ['collection_id' => $otherColId, 'name' => 'Foreign', 'slug' => 'foreign', 'data' => '{}', 'sort_order' => 1, 'visible' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $otherItemUuid = (string) $db->value('SELECT public_id FROM {collection_items} WHERE item_id = ?', [$otherItemId]);
        $trashedItemId = $db->insert('collection_items', ['collection_id' => $colId, 'name' => 'Trashed', 'slug' => 'trashed', 'data' => '{}', 'sort_order' => 1, 'visible' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $now]);
        $trashedItemUuid = (string) $db->value('SELECT public_id FROM {collection_items} WHERE item_id = ?', [$trashedItemId]);

        $items = [];
        for ($i = 1; $i <= 50; $i++) {
            $id = $db->insert('collection_items', [
                'collection_id' => $colId,
                'name' => "Item {$i}",
                'slug' => "item-{$i}",
                'data' => '{}',
                'sort_order' => $i,
                'visible' => $i === 2 ? 0 : 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $items[$i] = ['id' => $id, 'uuid' => (string) $db->value('SELECT public_id FROM {collection_items} WHERE item_id = ?', [$id])];
        }

        // Post all 50 items (+ foreign + trashed + invalid UUID) where only item #1 changes
        $order = [$otherItemUuid => '99', $trashedItemUuid => '99', 'not-a-uuid' => '5'];
        foreach ($items as $i => $item) {
            $order[$item['uuid']] = (string) ($i === 1 ? 500 : $i);
        }

        $app = $this->makeApp(['module' => 'collections', 'action' => 'save_order'], ['collection_id' => $colUuid, 'order' => $order], 'POST', $admin);
        $mod = new Collections(new AdminKernel($app));
        $saveOrder = new \ReflectionMethod(Collections::class, 'actionSaveOrder');

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $saveOrder->invoke($mod);
        $queries = $db->queryCount;

        // 1 internalId(collection) + 1 KolekceObsahu::byId + 1 preloadInternalIds + 1 batched SELECT + 1 UPDATE = 5 queries
        $this->assertLessThanOrEqual(6, $queries, 'actionSaveOrder must use O(1) read queries for 50 posted items');
        $this->assertSame(500, (int) $db->value('SELECT sort_order FROM {collection_items} WHERE item_id = ?', [$items[1]['id']]));
        $this->assertSame(1, (int) $db->value('SELECT sort_order FROM {collection_items} WHERE item_id = ?', [$otherItemId]), 'items from other collections are untouched');
        $this->assertSame(1, (int) $db->value('SELECT sort_order FROM {collection_items} WHERE item_id = ?', [$trashedItemId]), 'trashed items are untouched');

        // Non-publisher may only reorder hidden items, not published ones
        $authorOrder = [$items[1]['uuid'] => '777', $items[2]['uuid'] => '888'];
        $authorApp = $this->makeApp(['module' => 'collections', 'action' => 'save_order'], ['collection_id' => $colUuid, 'order' => $authorOrder], 'POST', $author);
        $authorMod = new Collections(new AdminKernel($authorApp));
        $saveOrder->invoke($authorMod);

        $this->assertSame(500, (int) $db->value('SELECT sort_order FROM {collection_items} WHERE item_id = ?', [$items[1]['id']]), 'published item stayed unchanged for non-publisher');
        $this->assertSame(888, (int) $db->value('SELECT sort_order FROM {collection_items} WHERE item_id = ?', [$items[2]['id']]), 'hidden item reordered for non-publisher');
    }

    public function testMenuListAndSaveUseConstantPublicAndInternalIdQueries(): void
    {
        $db = $this->db();
        $admin = $this->createUser(2);
        $now = date('Y-m-d H:i:s');

        $pageIds = [];
        $pageUuids = [];
        for ($i = 1; $i <= 40; $i++) {
            $pid = $db->insert('pages', [
                'title' => "Menu Page {$i}",
                'slug' => "menu-page-{$i}",
                'description' => '',
                'text' => '',
                'visible' => 1,
                'in_menu' => 1,
                'sort_order' => $i,
            ]);
            $pageIds[$i] = $pid;
            $pageUuids[$i] = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$pid]);
        }
        // Extra trashed page referenced by saved menu to verify preloadPublicIds() fallback
        $trashedId = $db->insert('pages', [
            'title' => 'Trashed Menu Page',
            'slug' => 'trashed-menu-page',
            'description' => '',
            'text' => '',
            'visible' => 1,
            'deleted_at' => $now,
        ]);
        $trashedUuid = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$trashedId]);

        // Nested menu: top-level + children + grandchildren (40 active + 1 trashed)
        $postedItems = [];
        for ($i = 1; $i <= 38; $i++) {
            $postedItems[] = ['type' => 'page', 'page_id' => $pageUuids[$i], 'text' => "Item {$i}"];
        }
        $postedItems[] = [
            'type' => 'page',
            'page_id' => $pageUuids[39],
            'text' => 'Parent',
            'children' => [
                ['type' => 'page', 'page_id' => $pageUuids[40], 'text' => 'Child'],
                [
                    'type' => 'group',
                    'text' => 'Column',
                    'children' => [['type' => 'page', 'page_id' => $trashedUuid, 'text' => 'Grandchild']],
                ],
            ],
        ];

        // Menu::actionSave() must resolve all 41 nested UUIDs in 1 preloadInternalIds() query
        $saveApp = $this->makeApp(['module' => 'menu', 'action' => 'save', 'location' => 'main'], ['items' => (string) json_encode($postedItems)], 'POST', $admin);
        $saveMod = new Menu(new AdminKernel($saveApp));
        $actionSave = new \ReflectionMethod(Menu::class, 'actionSave');

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $actionSave->invoke($saveMod);
        $saveQueries = $db->queryCount;

        // 1 preloadInternalIds + 1 settings upsert (Look::setMenu) = 2 queries
        $this->assertLessThanOrEqual(3, $saveQueries, 'Menu::actionSave must batch all nested page UUID lookups into 1 query');

        [, $stored] = Look::menuForEditing($db, $saveApp->settings(), 'main', '');
        $this->assertIsArray($stored);
        $this->assertSame($pageIds[1], $stored[0]['page_id']);
        $this->assertSame($pageIds[39], $stored[38]['page_id']);
        $this->assertSame($pageIds[40], $stored[38]['children'][0]['page_id']);
        $this->assertSame($trashedId, $stored[38]['children'][1]['children'][0]['page_id']);

        // Menu::actionList() remembers active pages (0 queries) and batches the 1 trashed page (1 query)
        $listApp = $this->makeApp(['module' => 'menu', 'location' => 'main'], [], 'GET', $admin);
        $listMod = new Menu(new AdminKernel($listApp));
        $actionList = new \ReflectionMethod(Menu::class, 'actionList');

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $response = $actionList->invoke($listMod);
        $listQueries = $db->queryCount;

        $this->assertSame(200, $response->status);
        $this->assertStringContainsString($pageUuids[1], $response->body);
        $this->assertStringContainsString($trashedUuid, $response->body);
        $this->assertLessThanOrEqual(12, $listQueries, 'Menu::actionList must not run per-item publicId() queries for 41 items');
    }

    public function testMediaSaveAltsFiltersBlanksAndBatchesLookupsAndOwnership(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $admin = $this->createUser(2);
        $author = $this->createUser(0);

        $authorMedia = [];
        $adminMedia = [];
        for ($i = 1; $i <= 25; $i++) {
            $aid = $db->insert('media', ['name' => '', 'image_path' => "media/2026/10/alt-a-{$i}.jpg", 'thumb_path' => "media/2026/10/alt-a-{$i}-t.jpg", 'owner_id' => $author['user_id'], 'created_at' => $now]);
            $authorMedia[] = ['id' => $aid, 'uuid' => (string) $db->value('SELECT public_id FROM {media} WHERE media_id = ?', [$aid])];
            $bid = $db->insert('media', ['name' => '', 'image_path' => "media/2026/10/alt-b-{$i}.jpg", 'thumb_path' => "media/2026/10/alt-b-{$i}-t.jpg", 'owner_id' => $admin['user_id'], 'created_at' => $now]);
            $adminMedia[] = ['id' => $bid, 'uuid' => (string) $db->value('SELECT public_id FROM {media} WHERE media_id = ?', [$bid])];
        }

        // Non-admin posts 50 fields: 40 blank, 5 own filled, 5 admin-owned filled (+ 1 invalid UUID)
        $postAlts = ['not-a-uuid' => 'Ignored'];
        foreach ($authorMedia as $idx => $m) {
            $postAlts[$m['uuid']] = $idx < 5 ? "Author alt {$idx}" : '   ';
        }
        foreach ($adminMedia as $idx => $m) {
            $postAlts[$m['uuid']] = $idx < 5 ? "Forbidden alt {$idx}" : '';
        }

        $authorApp = $this->makeApp(['module' => 'media', 'action' => 'save_alts'], ['alt' => $postAlts], 'POST', $author);
        $authorMod = new Media(new AdminKernel($authorApp));
        $saveAlts = new \ReflectionMethod(Media::class, 'actionSaveAlts');

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $saveAlts->invoke($authorMod);
        $authorQueries = $db->queryCount;

        // 1 preloadInternalIds + 1 batched ownership SELECT + 5 UPDATEs + 1 ChangeLog INSERT = 8 queries
        $this->assertLessThanOrEqual(10, $authorQueries, 'non-admin actionSaveAlts must batch UUIDs and ownership check');
        for ($idx = 0; $idx < 5; $idx++) {
            $this->assertSame("Author alt {$idx}", (string) $db->value('SELECT name FROM {media} WHERE media_id = ?', [$authorMedia[$idx]['id']]));
            $this->assertSame('', (string) $db->value('SELECT name FROM {media} WHERE media_id = ?', [$adminMedia[$idx]['id']]), 'non-admin must not update files owned by others');
        }

        // Admin posts 50 fields: 45 blank, 5 admin-owned filled -> skips ownership SELECT completely
        $adminAlts = [];
        foreach ($authorMedia as $m) {
            $adminAlts[$m['uuid']] = '';
        }
        foreach ($adminMedia as $idx => $m) {
            $adminAlts[$m['uuid']] = $idx < 5 ? "Admin alt {$idx}" : '';
        }
        $adminApp = $this->makeApp(['module' => 'media', 'action' => 'save_alts'], ['alt' => $adminAlts], 'POST', $admin);
        $adminMod = new Media(new AdminKernel($adminApp));

        $this->resetIdMemos($db);
        $db->queryCount = 0;
        $saveAlts->invoke($adminMod);
        $adminQueries = $db->queryCount;

        // 1 preloadInternalIds + 0 ownership SELECT + 5 UPDATEs + 1 ChangeLog INSERT = 7 queries
        $this->assertSame(7, $adminQueries, 'admin actionSaveAlts must skip ownership SELECT completely');
        for ($idx = 0; $idx < 5; $idx++) {
            $this->assertSame("Admin alt {$idx}", (string) $db->value('SELECT name FROM {media} WHERE media_id = ?', [$adminMedia[$idx]['id']]));
        }
    }
}
