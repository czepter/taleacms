<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\Db;
use Talea\Core\Uuid;
use Talea\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/** HF-16: rows that are addressed from outside carry a unique UUID v4, filled by Db::insert and by the column default. */
#[CoversClass(Db::class)]
#[CoversClass(Uuid::class)]
final class PublicIdTest extends DatabaseTestCase
{
    public function testEveryListedTableHasAUniquePublicIdColumn(): void
    {
        foreach (Db::PUBLIC_ID_TABLES as $table) {
            $sql = $this->isSqlite()
                ? "SELECT COUNT(*) FROM pragma_index_list(?) il WHERE il.\"unique\" = 1 AND il.origin = 'c' AND (SELECT group_concat(name) FROM pragma_index_info(il.name)) = 'public_id'"
                : ($this->isPostgres()
                ? "SELECT COUNT(*) FROM pg_index i JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY (i.indkey) WHERE i.indrelid = ?::regclass AND i.indisunique AND NOT i.indisprimary AND a.attname = 'public_id' AND i.indnatts = 1"
                : "SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND column_name = 'public_id' AND non_unique = 0 AND index_name <> 'PRIMARY'");
            $this->assertSame(1, (int) $this->db()->value($sql, [$this->isPostgres() ? '"' . $this->db()->prefix . $table . '"' : $this->db()->prefix . $table]), "$table: unique public_id");
        }
    }

    public function testInsertFillsAUuidV4(): void
    {
        $id = $this->db()->insert('categories', ['name' => 'A', 'slug' => 'a', 'description' => '']);
        $uuid = (string) $this->db()->value('SELECT public_id FROM {categories} WHERE category_id = ?', [$id]);

        $this->assertTrue(Uuid::valid($uuid), $uuid);
    }

    public function testARawInsertGetsAValidUniqueUuidFromTheColumnDefault(): void
    {
        $this->db()->run("INSERT INTO {categories} (name, slug, description) VALUES ('B', 'b', ''), ('C', 'c', '')");
        $uuids = array_column($this->db()->all("SELECT public_id FROM {categories} WHERE slug IN ('b', 'c')"), 'public_id');

        $this->assertCount(2, array_unique($uuids));
        foreach ($uuids as $uuid) {
            $this->assertTrue(Uuid::valid($uuid), (string) $uuid);
        }
    }

    public function testLookupByPublicIdRejectsMalformedInputBeforeSql(): void
    {
        $id = $this->db()->insert('tags', ['name' => 'T', 'slug' => 't', 'description' => '']);
        $uuid = (string) $this->db()->value('SELECT public_id FROM {tags} WHERE tag_id = ?', [$id]);

        $this->assertSame($id, (int) $this->db()->byPublicId('tags', $uuid)['tag_id']);
        $this->assertNull($this->db()->byPublicId('tags', "$id"), 'an integer id is not accepted');
        $this->assertNull($this->db()->byPublicId('tags', "' OR 1=1 --"));
        $this->assertNull($this->db()->byPublicId('settings', $uuid), 'a table without public ids');
    }

    public function testV4HasVersionAndVariantBits(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->assertTrue(Uuid::valid(Uuid::v4()));
        }
        $this->assertFalse(Uuid::valid('00000000-0000-1000-8000-000000000000'), 'v1 is not v4');
    }

    public function testInternalAndPublicIdsMapBothWays(): void
    {
        $id = $this->db()->insert('tags', ['name' => 'Map', 'slug' => 'map', 'description' => '']);
        $uuid = $this->db()->publicId('tags', $id);

        $this->assertTrue(Uuid::valid($uuid));
        $this->assertSame($id, $this->db()->internalId('tags', $uuid));
        $this->assertSame(0, $this->db()->internalId('tags', (string) $id), 'an integer id from outside is refused');
        $this->assertSame(0, $this->db()->internalId('tags', 'not-a-uuid'));
        $this->assertSame(0, $this->db()->internalId('nope', $uuid));
        $this->assertSame('', $this->db()->publicId('tags', 0));
        $this->assertSame([], array_diff(Db::PUBLIC_ID_TABLES, array_keys(Db::PRIMARY_KEYS)), 'every table has its primary key listed');
    }

    public function testInternalIdMemoClearsOnDeleteWhilePublicIdRemembersDeletedRow(): void
    {
        $db = $this->db();
        $id = $db->insert('tags', ['name' => 'Del', 'slug' => 'del', 'description' => '']);
        $uuid = (string) $db->value('SELECT public_id FROM {tags} WHERE tag_id = ?', [$id]);

        // First internalId() queries DB and populates both memos
        $before = $db->queryCount;
        $this->assertSame($id, $db->internalId('tags', $uuid));
        $this->assertSame($before + 1, $db->queryCount);

        // Second internalId() and publicId() both hit memory with 0 DB queries
        $this->assertSame($id, $db->internalId('tags', $uuid));
        $this->assertSame($uuid, $db->publicId('tags', $id));
        $this->assertSame($before + 1, $db->queryCount);

        // Deleting the row invalidates internalId() so stale integer IDs are never returned,
        // while publicId() keeps the remembered UUID for PublicIds::out() on delete responses.
        $db->delete('tags', ['tag_id' => $id]);
        $this->assertSame(0, $db->internalId('tags', $uuid));

        $afterDelete = $db->queryCount;
        $this->assertSame($uuid, $db->publicId('tags', $id));
        $this->assertSame($afterDelete, $db->queryCount);
    }

    public function testPreloadPublicIdsBatchesMissingIdsAndPopulatesBothMemos(): void
    {
        $db = $this->db();
        $ids = [];
        for ($i = 1; $i <= 15; $i++) {
            $ids[] = $db->insert('tags', ['name' => "Batch {$i}", 'slug' => "batch-{$i}", 'description' => '']);
        }
        // Warm one ID beforehand; preload should skip it and fetch the rest in 1 query.
        $firstUuid = $db->publicId('tags', $ids[0]);
        $before = $db->queryCount;
        $db->preloadPublicIds('tags', [...$ids, 999999]);
        $this->assertSame($before + 1, $db->queryCount);

        // Subsequent publicId() and internalId() lookups hit memory with 0 queries.
        $afterPreload = $db->queryCount;
        $this->assertSame($firstUuid, $db->publicId('tags', $ids[0]));
        foreach ($ids as $id) {
            $uuid = $db->publicId('tags', $id);
            $this->assertTrue(Uuid::valid($uuid));
            $this->assertSame($id, $db->internalId('tags', $uuid));
        }
        $this->assertSame('', $db->publicId('tags', 999999));
        $this->assertSame($afterPreload, $db->queryCount);
    }

    public function testPreloadInternalIdsChunksDoesNotNegativeCacheAndClearsOnDelete(): void
    {
        $db = $this->db();
        $ids = [];
        $uuids = [];
        for ($i = 1; $i <= 10; $i++) {
            $id = $db->insert('tags', ['name' => "Preload {$i}", 'slug' => "preload-{$i}", 'description' => '']);
            $ids[] = $id;
            $uuids[] = (string) $db->value('SELECT public_id FROM {tags} WHERE tag_id = ?', [$id]);
        }

        // Warm one UUID beforehand; add >500 valid missing UUIDs + invalid strings to verify chunking at 500
        $firstId = $db->internalId('tags', $uuids[0]);
        $this->assertSame($ids[0], $firstId);

        $missingUuid = Uuid::v4();
        $extraMissing = [$missingUuid];
        for ($i = 0; $i < 509; $i++) {
            $extraMissing[] = Uuid::v4();
        }
        $input = [...$uuids, $uuids[1], 'not-a-uuid', '123', 456, ...$extraMissing];

        // 9 uncached existing + 510 missing = 519 unique valid uncached UUIDs -> 2 chunked queries (500 + 19)
        $before = $db->queryCount;
        $db->preloadInternalIds('tags', $input);
        $this->assertSame($before + 2, $db->queryCount, '519 uncached valid UUIDs should chunk into 2 queries');

        // All existing UUIDs hit memory for both internalId() and publicId() with 0 DB queries
        $afterPreload = $db->queryCount;
        foreach ($uuids as $idx => $uuid) {
            $this->assertSame($ids[$idx], $db->internalId('tags', $uuid));
            $this->assertSame($uuid, $db->publicId('tags', $ids[$idx]));
        }
        $this->assertSame($afterPreload, $db->queryCount);

        // Missing UUID must NOT be negative-cached: inserting a row with it later must resolve cleanly
        $insertedId = $db->insert('tags', ['public_id' => $missingUuid, 'name' => 'Later', 'slug' => 'later', 'description' => '']);
        $this->assertSame($insertedId, $db->internalId('tags', $missingUuid), 'missing UUIDs must never be cached as 0');

        // Unknown table and empty input run 0 queries
        $beforeNoop = $db->queryCount;
        $db->preloadInternalIds('nonexistent_table', [$missingUuid]);
        $db->preloadInternalIds('tags', ['', 'invalid', 0]);
        $this->assertSame($beforeNoop, $db->queryCount);

        // Deleting a row clears the internalId memo cleanly
        $db->delete('tags', ['tag_id' => $ids[1]]);
        $this->assertSame(0, $db->internalId('tags', $uuids[1]));
    }

    public function testEmptyTablesClearsInternalIdMemo(): void
    {
        $db = $this->db();
        $id = $db->insert('tags', ['name' => 'Empty', 'slug' => 'empty', 'description' => '']);
        $uuid = $db->publicId('tags', $id);
        $this->assertSame($id, $db->internalId('tags', $uuid));

        $db->emptyTables(['tags']);
        $this->assertSame(0, $db->internalId('tags', $uuid));
    }
}
