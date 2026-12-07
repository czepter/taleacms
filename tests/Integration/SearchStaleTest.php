<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Builder\Components;
use Talea\Core\Db;
use Talea\Core\Search;
use Talea\Core\SearchStale;
use Talea\Tests\Support\DatabaseTestCase;

/** The search text of a page holds the text of its components and that of an item depends on its collection's fields: changing those empties the index of what depends on them. */
#[CoversClass(SearchStale::class)]
#[CoversClass(Db::class)]
final class SearchStaleTest extends DatabaseTestCase
{
    private function text(string $words): string
    {
        return (string) json_encode(['v' => 1, 'children' => [['id' => 't' . crc32($words), 'type' => 'text', 'content' => ['html' => '<p>' . $words . '</p>']]]]);
    }

    private function component(string $words, array $more = []): int
    {
        return Components::create($this->db(), ['name' => 'Block ' . $words, 'properties' => '[]', 'build' => $this->text($words)] + $more);
    }

    /** @param list<int|string> $components */
    private function page(string $slug, array $components): int
    {
        $children = array_map(fn (int|string $id): array => ['id' => 'c' . $id, 'type' => 'component', 'content' => ['component' => (string) $id, 'values' => []]], $components);
        $page = $this->db()->insert('pages', ['slug' => $slug, 'title' => $slug, 'text' => '', 'visible' => 1, 'build' => json_encode(['v' => 1, 'children' => $children])]);
        Search::indexPage($this->db(), $page);

        return $page;
    }

    private function indexed(int $page): ?string
    {
        $value = $this->db()->value('SELECT search_text FROM {pages} WHERE page_id = ?', [$page]);

        return $value === null ? null : (string) $value;
    }

    public function testAnIndexedPageHoldsTheTextOfItsComponent(): void
    {
        $c = $this->component('Opening hours nine to five');
        $this->assertStringContainsString('opening hours nine to five', (string) $this->indexed($this->page('hours', [$c])));
    }

    public function testChangingTheBuildOfAComponentEmptiesTheIndexOfTheOnesThatUseItAndOnlyThose(): void
    {
        $c = $this->component('Old promise');
        $other = $this->component('Something else');
        $uses = $this->page('uses', [$c]);
        $both = $this->page('both', [$other, $c]);
        $unrelated = $this->page('unrelated', [$other]);
        $this->db()->update('components', ['build' => $this->text('New promise')], ['component_id' => $c]);
        $this->assertNull($this->indexed($uses), 'a changed text must not stay searchable');
        $this->assertNull($this->indexed($both));
        $this->assertNotNull($this->indexed($unrelated), 'a page that does not use it keeps its index');
        Search::indexPage($this->db(), $uses);
        $this->assertStringContainsString('new promise', (string) $this->indexed($uses));
        $this->assertStringNotContainsString('old promise', (string) $this->indexed($uses));
    }

    public function testAnUpdateThatChangesNothingKeepsTheIndex(): void
    {
        $c = $this->component('Same words');
        $page = $this->page('same', [$c]);
        $this->db()->update('components', ['build' => $this->text('Same words'), 'name' => 'Renamed'], ['component_id' => $c]);
        $this->assertNotNull($this->indexed($page), 'the same build, the same text');
        $this->db()->update('components', ['name' => 'Renamed again'], ['component_id' => $c]);
        $this->assertNotNull($this->indexed($page), 'a name is not searched');
    }

    public function testAComponentInsideAComponentReachesThePage(): void
    {
        $inner = $this->component('Inner words');
        $outer = Components::create($this->db(), ['name' => 'Outer', 'properties' => '[]', 'build' => (string) json_encode(['v' => 1, 'children' => [['id' => 'o1', 'type' => 'component', 'content' => ['component' => (string) $inner]]]])]);
        $page = $this->page('nested', [$outer]);
        $this->assertStringContainsString('inner words', (string) $this->indexed($page));
        $this->db()->update('components', ['build' => $this->text('Changed inner words')], ['component_id' => $inner]);
        $this->assertNull($this->indexed($page), 'the page shows the inner component through the outer one');
    }

    public function testDeletingAComponentEmptiesTheIndexOfItsPages(): void
    {
        $c = $this->component('Gone soon');
        $page = $this->page('goes', [$c]);
        $this->db()->delete('components', ['component_id' => $c]);
        $this->assertNull($this->indexed($page), 'a deleted component is not searchable on the pages that used it');
        Search::indexPage($this->db(), $page);
        $this->assertStringNotContainsString('gone soon', (string) $this->indexed($page));
    }

    public function testTheFieldsOfACollectionDecideWhatTheTextOfAnItemIs(): void
    {
        $fields = fn (string $type): string => (string) json_encode([['key' => 'bio', 'label' => 'Bio', 'type' => $type]]);
        $collection = $this->db()->insert('collections', ['name' => 'Team', 'slug' => 'team', 'fields' => $fields('text'), 'detail' => 1]);
        $item = $this->db()->insert('collection_items', ['collection_id' => $collection, 'name' => 'Ann', 'slug' => 'ann', 'data' => '{"bio":"Likes quokkas"}', 'visible' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $other = $this->db()->insert('collections', ['name' => 'Shop', 'slug' => 'shop', 'fields' => $fields('text'), 'detail' => 1]);
        $unrelated = $this->db()->insert('collection_items', ['collection_id' => $other, 'name' => 'Cup', 'slug' => 'cup', 'data' => '{"bio":"Blue"}', 'visible' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        Search::indexItem($this->db(), $item);
        Search::indexItem($this->db(), $unrelated);
        $this->assertStringContainsString('likes quokkas', (string) $this->db()->value('SELECT search_text FROM {collection_items} WHERE item_id = ?', [$item]));

        $this->db()->update('collections', ['fields' => $fields('text'), 'name' => 'Team'], ['collection_id' => $collection]);
        $this->assertNotNull($this->db()->value('SELECT search_text FROM {collection_items} WHERE item_id = ?', [$item]), 'saving the same fields changes nothing');
        $this->db()->update('collections', ['fields' => $fields('image')], ['collection_id' => $collection]); // the field is no longer text
        $this->assertNull($this->db()->value('SELECT search_text FROM {collection_items} WHERE item_id = ?', [$item]), 'a retyped field value must not stay searchable');
        $this->assertNotNull($this->db()->value('SELECT search_text FROM {collection_items} WHERE item_id = ?', [$unrelated]), 'another collection keeps its index');
        Search::indexItem($this->db(), $item);
        $this->assertStringNotContainsString('quokkas', (string) $this->db()->value('SELECT search_text FROM {collection_items} WHERE item_id = ?', [$item]));
    }
}
