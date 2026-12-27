<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Talea\Builder\Collections;
use Talea\Tests\Support\DatabaseTestCase;

/** The pages of a collection list hold every item exactly once, also when the sort values of many items are equal. */
#[CoversClass(Collections::class)]
final class CollectionItemsOrderTest extends DatabaseTestCase
{
    private const int ITEMS = 45;

    /** Equal items; the slugs and the order the rows were last written in differ from the order of the keys. @return array{0: int, 1: list<int>} */
    private function equalItems(): array
    {
        $db = $this->db();
        $collection = $db->insert('collections', ['name' => 'Ties', 'slug' => 'ties', 'fields' => '[{"key":"price","label":"Price","type":"number"}]']);
        $ids = [];
        for ($i = 0; $i < self::ITEMS; $i++) {
            $ids[] = $db->insert('collection_items', ['collection_id' => $collection, 'name' => 'Same', 'slug' => sprintf('s%02d', ($i * 17) % self::ITEMS),
                'data' => '{"price":"7"}', 'sort_order' => 10, 'created_at' => '2026-01-01 10:00:00']);
        }
        for ($i = 0; $i < self::ITEMS; $i++) {
            $db->update('collection_items', ['updated_at' => '2026-01-02 10:00:00'], ['item_id' => $ids[($i * 7) % self::ITEMS]]);
        }

        return [$collection, $ids];
    }

    /** @return array<string, array{0: string}> */
    public static function orders(): array
    {
        return ['order' => ['order'], 'name' => ['name'], 'newest' => ['newest'], 'field' => ['field'], 'field_descending' => ['field_descending']];
    }

    #[DataProvider('orders')]
    public function testEqualItemsAreEachOnExactlyOnePage(string $sort): void
    {
        [$collection, $ids] = $this->equalItems();
        $expected = $sort === 'newest' ? array_reverse($ids) : $ids;
        foreach ([3, 10, 12] as $size) {
            $seen = [];
            for ($page = 1; $page <= (int) ceil(self::ITEMS / $size); $page++) {
                [$items, $total] = Collections::items($this->db(), $collection, '', $size, $sort, null, $page, 'price');
                $this->assertSame(self::ITEMS, $total);
                $seen = [...$seen, ...array_map(fn (array $r): int => (int) $r['item_id'], $items)];
            }
            $this->assertCount(self::ITEMS, array_unique($seen), "$sort, $size a page: no item twice, none missing");
            $this->assertSame($expected, $seen, "$sort, $size a page: equal items in the order of their keys");
        }
    }
}
