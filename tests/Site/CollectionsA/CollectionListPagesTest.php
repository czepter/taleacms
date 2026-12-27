<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/** Collection lists: pages of a list that leaves out the shown item, and a filtered list inside the row of another list. */
#[Group('site')]
final class CollectionListPagesTest extends SiteTestCase
{
    use CollectionsHelpers;

    /** @param list<array<string, mixed>> $fields */
    private function collection(string $slug, array $fields): void
    {
        $this->mcpText('create_collection', ['name' => ucfirst($slug), 'slug' => $slug, 'item_pages' => true, 'fields' => $fields]);
        $this->assertSame('1', $this->sq('SELECT COUNT(*) FROM tl_collections WHERE slug = ?', [$slug]), "collection $slug");
    }

    /** @param array<string, string> $values */
    private function item(string $collection, string $slug, array $values): void
    {
        $this->assertStringContainsString($slug, $this->mcpText('save_collection_item', ['collection' => $collection, 'name' => ucfirst($slug), 'slug' => $slug, 'values' => $values, 'visible' => true]));
    }

    /** @param list<array<string, mixed>> $children @return array<string, mixed> */
    private static function build(array $children): array
    {
        return ['v' => 1, 'children' => [['type' => 'section', 'children' => $children]]];
    }

    /** @param array<string, mixed> $content @return array<string, mixed> */
    private static function listing(string $id, array $content, string $card): array
    {
        return ['id' => $id, 'type' => 'collection_list', 'content' => $content, 'children' => [['type' => 'heading', 'tag' => 'h3', 'content' => ['text' => $card]]]];
    }

    /** @param list<array<string, mixed>> $children */
    private function page(string $slug, array $children): string
    {
        $this->mcpText('create_page', ['title' => ucfirst($slug), 'slug' => $slug, 'visible' => true]);
        $id = $this->sq('SELECT public_id FROM tl_pages WHERE slug = ?', [$slug]);
        $this->assertStringContainsString('published', $this->mcpText('save_build', ['id' => $id, 'publish' => true, 'build' => self::build($children)]));

        return $this->visit("/$slug");
    }

    private function visit(string $path): string
    {
        $this->site()->clearPageCache();
        $response = $this->visitor()->get($path);
        $this->assertSame(200, $response->status, $path);

        return $response->body;
    }

    /** The items the related list of an item page shows, one array per page of the list, following its page links. @return list<list<string>> */
    private function relatedPages(string $collection, string $current): array
    {
        $first = $this->visit("/$collection/$current");
        preg_match_all('/href="[^"]*[?&](?:amp;)?s-rel1=(\d+)"/', $first, $links);
        $pages = [];
        foreach (range(1, max([1, ...array_map('intval', $links[1])])) as $number) {
            $body = $number === 1 ? $first : $this->visit("/$collection/$current?s-rel1=$number");
            preg_match_all('/<h3[^>]*>Related ([a-z0-9]+)<\/h3>/', $body, $m);
            $pages[] = $m[1];
        }

        return $pages;
    }

    private function relatedCollection(string $slug, int $items): void
    {
        $this->collection($slug, [['key' => 'role', 'label' => 'Role', 'type' => 'text']]);
        foreach (range(1, $items) as $i) {
            $this->item($slug, "p$i", ['role' => 'mason']);
        }
        $this->mcpText('save_build', ['collection' => $slug, 'publish' => true, 'build' => self::build([
            self::listing('rel1', ['collection' => $slug, 'filter_field' => 'role', 'filter_value' => '{{role}}', 'exclude_current' => true, 'count' => 3, 'pagination' => true], 'Related {{seo}}'),
        ])]);
    }

    /** @param list<int> $sizes */
    private function assertPagesHoldTheOthers(string $collection, int $items, array $sizes, string $current): void
    {
        $pages = $this->relatedPages($collection, $current);
        $this->assertSame($sizes, array_map('count', $pages), "$collection/$current: items on each page");
        $others = array_values(array_diff(array_map(fn (int $i): string => "p$i", range(1, $items)), [$current]));
        $this->assertSame($others, array_merge(...$pages), "$collection/$current: every other item once, the shown one never");
    }

    public function testThePagesOfAListWithoutTheShownItemHoldEveryOtherItemOnce(): void
    {
        $this->relatedCollection('crew', 8);
        foreach (['p1', 'p4', 'p8'] as $current) {
            $this->assertPagesHoldTheOthers('crew', 8, [3, 3, 1], $current);
        }
    }

    public function testTheShownItemDoesNotCountTowardsThePages(): void
    {
        $this->relatedCollection('team', 7);
        foreach (['p1', 'p7'] as $current) {
            $this->assertPagesHoldTheOthers('team', 7, [3, 3], $current);
        }
    }

    public function testAListInARowWithAnEmptyFieldShowsNothing(): void
    {
        $this->collection('places', [['key' => 'note', 'label' => 'Note', 'type' => 'text']]);
        $this->item('places', 'yard', []);
        $this->collection('groups', [['key' => 'code', 'label' => 'Code', 'type' => 'text'], ['key' => 'place', 'label' => 'Place', 'type' => 'item', 'collection' => 'places']]);
        $this->item('groups', 'north', ['code' => 'n', 'place' => 'yard']);
        $this->item('groups', 'south', []);
        $this->collection('members', [['key' => 'group', 'label' => 'Group', 'type' => 'item', 'collection' => 'groups'], ['key' => 'code', 'label' => 'Code', 'type' => 'text'],
            ['key' => 'place', 'label' => 'Place', 'type' => 'item', 'collection' => 'places']]);
        $this->item('members', 'ada', ['group' => 'north', 'code' => 'n', 'place' => 'yard']);
        $this->item('members', 'bob', ['group' => 'south']);
        $this->item('members', 'cyd', []);

        $lists = [];
        foreach (['bygroup' => ['group', '{{seo}}'], 'bycode' => ['code', '{{code}}'], 'byplace' => ['place', '{{place_seo}}']] as $name => [$field, $value]) {
            $lists[] = self::listing($name, ['collection' => 'members', 'filter_field' => $field, 'filter_value' => $value, 'empty_text' => "none $name"], "$name {{seo}}");
        }
        $groups = self::listing('grp1', ['collection' => 'groups', 'sort' => 'name'], 'Row {{seo}}');
        $groups['children'] = [...$groups['children'], ...$lists];
        $rows = explode('>Row ', $this->page('groups-page', [$groups]));
        $this->assertCount(3, $rows, 'two groups');

        $this->assertSame(['bygroup ada', 'bycode ada', 'byplace ada'], self::cards($rows[1]), 'north has its values: exactly its members');
        $this->assertStringStartsWith('south', $rows[2]);
        $this->assertSame(['bygroup bob'], self::cards($rows[2]), 'south leaves code and place empty: no members by those');
        $this->assertStringContainsString('none bycode', $rows[2]);
        $this->assertStringContainsString('none byplace', $rows[2]);
        $this->assertStringNotContainsString('none ', $rows[1]);
    }

    /** @return list<string> */
    private static function cards(string $html): array
    {
        preg_match_all('/>((?:bygroup|bycode|byplace|all) [a-z]+)</', $html, $m);

        return $m[1];
    }

    public function testAnEmptyComponentPropertyAndAnEmptyFilterValueStayUnfiltered(): void
    {
        $this->collection('gear', [['key' => 'kind', 'label' => 'Kind', 'type' => 'text']]);
        $this->item('gear', 'axe', ['kind' => 'cut']);
        $this->item('gear', 'saw', []);
        $this->collection('shelves', [['key' => 'note', 'label' => 'Note', 'type' => 'text']]);
        $this->item('shelves', 'top', []);

        $component = $this->mcpData('save_component', ['name' => 'Tool list', 'properties' => [['key' => 'kind', 'label' => 'Kind', 'type' => 'text', 'default' => '']]]);
        $this->mcpText('save_build', ['component' => $component['id'], 'publish' => true, 'build' => self::build([
            self::listing('cmp1', ['collection' => 'gear', 'filter_field' => 'kind', 'filter_value' => '{{kind}}'], 'all {{seo}}'),
        ])]);
        $use = ['type' => 'component', 'content' => ['component' => $component['id']]];
        $this->assertSame(['all axe', 'all saw'], self::cards($this->page('component-page', [$use])), 'a component on a page');

        $rows = self::listing('shl1', ['collection' => 'shelves'], 'Row {{seo}}');
        $rows['children'][] = $use;
        $this->assertSame(['all axe', 'all saw'], self::cards($this->page('component-rows', [$rows])), 'a component in a row');

        $rows = self::listing('shl2', ['collection' => 'shelves'], 'Row {{seo}}');
        $rows['children'][] = self::listing('pln1', ['collection' => 'gear', 'filter_field' => 'kind', 'filter_value' => ''], 'all {{seo}}');
        $this->assertSame(['all axe', 'all saw'], self::cards($this->page('plain-rows', [$rows])), 'a nested list with no filter value');
    }
}
