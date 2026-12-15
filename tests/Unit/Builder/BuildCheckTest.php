<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;

final class BuildCheckTest extends TestCase
{
    public function testPrePublishCheck(): void
    {
        $buildCheck = \Talea\Builder\Check::builds(['v' => 1, 'children' => [['id' => 's', 'type' => 'section', 'children' => [
            ['id' => 'a', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'Služby']], // check-english: allow
            ['id' => 'b', 'type' => 'heading', 'tag' => 'h4', 'content' => ['text' => 'Detail']],
            ['id' => 'c', 'type' => 'button', 'content' => ['text' => 'Poptat', 'link' => '#']],
            ['id' => 'd', 'type' => 'image', 'content' => ['src' => 'media/a.jpg', 'alt' => '']],
            ['id' => 'e', 'type' => 'image', 'content' => ['src' => '{{photo}}', 'alt' => '']],
            ['id' => 'f', 'type' => 'heading', 'tag' => 'p', 'content' => ['text' => '01']],
        ]]]], true);
        $this->assertSame(['c', 'd', 'a', 'b'], array_column($buildCheck, 'id'), 'Build check: button without a link, image without alt, missing h1 and a skipped level');
    }

    public function testBrokenFormRulesAreReported(): void
    {
        $form = ['id' => 'f', 'type' => 'form', 'content' => ['name' => 'Quote', 'logic' => ['rules' => [
            ['label' => 'Fine', 'match' => 'all', 'when' => [], 'then' => [['do' => 'add', 'amount' => 1]]],
            ['broken' => true, 'label' => 'Old colour', 'match' => 'all', 'when' => [], 'then' => [['do' => 'add', 'amount' => 1]]],
            ['broken' => true, 'label' => '', 'match' => 'all', 'when' => [], 'then' => [['do' => 'add', 'amount' => 1]]],
        ], 'results' => []]]];
        $findings = \Talea\Builder\Check::builds(['v' => 1, 'children' => [['id' => 's', 'type' => 'section', 'children' => [$form]]]], false);
        $this->assertSame([['id' => 'f', 'message' => 'The form “Quote” has rules that do nothing until you fix them in the form logic: “Old colour”, #3.']], $findings);
        $form['content']['logic']['rules'] = [$form['content']['logic']['rules'][0]];
        $this->assertSame([], \Talea\Builder\Check::builds(['v' => 1, 'children' => [$form]], false), 'a form without broken rules is fine');
    }

    public function testAFilterNothingCanFillIsReported(): void
    {
        $list = static fn (string $id, string $value, array $children = []): array => ['id' => $id, 'type' => 'collection_list', 'content' => ['collection' => 'team', 'filter_field' => 'role', 'filter_value' => $value], 'children' => $children];
        $message = 'The list is filtered by a value from an item, but there is no item here (only an item page, another list or a component has one) – nothing fills the filter and every item shows.';
        $page = ['v' => 1, 'children' => [['id' => 's', 'type' => 'section', 'children' => [
            $list('a', '{{role}}'),                 // an ordinary page has no item
            $list('b', 'Carpenter'),                // a fixed value is fine
            $list('c', '{{role}}', [$list('d', '{{role}}')]), // the outer list is flagged, the inner reads the outer item
        ]]]];
        $this->assertSame([['id' => 'a', 'message' => $message], ['id' => 'c', 'message' => $message]], \Talea\Builder\Check::builds($page, false), 'Check: {{field}} as a filter value on a page, outside any item');
        $this->assertSame([], \Talea\Builder\Check::builds($page, false, item: true), 'Check: in an item template or a component the same filter has an item to read');
        $withoutField = $page;
        $withoutField['children'][0]['children'][0]['content']['filter_field'] = '';
        $this->assertSame(['c'], array_column(\Talea\Builder\Check::builds($withoutField, false), 'id'), 'Check: a list without a filter field is not filtered at all');
    }

    public function testTheH1OfAComponentCountsForThePage(): void
    {
        $hero = ['v' => 1, 'children' => [['id' => 'h', 'type' => 'heading', 'tag' => 'h1', 'content' => ['text' => '{{title}}']]]];
        $page = ['v' => 1, 'children' => [
            ['id' => 'use', 'type' => 'component', 'content' => ['component' => 7]],
            ['id' => 'a', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'Services']],
        ]];
        $this->assertSame([], \Talea\Builder\Check::builds($page, true, components: [7 => $hero]), 'The hero component carries the page’s h1');
        $this->assertSame(['use', 'a'], array_column(\Talea\Builder\Check::outline($page, [7 => $hero]), 0), 'Its headings count under the use’s id');
        $this->assertSame(['a'], array_column(\Talea\Builder\Check::builds($page, true), 'id'), 'Without the component builds the h1 is missing');
        $self = ['v' => 1, 'children' => [['id' => 'loop', 'type' => 'component', 'content' => ['component' => 8]]]];
        $this->assertSame([], \Talea\Builder\Check::outline($self, [8 => $self]), 'A component inside itself ends');
    }

    public function testABlankHeadingIsNotInTheOutline(): void
    {
        $hero = ['v' => 1, 'children' => [['id' => 'h', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => '{{title}}']]],
            'properties' => [['key' => 'title', 'label' => 'Title', 'type' => 'text', 'default' => '']]];
        $use = static fn (array $values): array => ['v' => 1, 'children' => [['id' => 'use', 'type' => 'component', 'content' => ['component' => 7, 'values' => $values]]]];
        $this->assertSame([], \Talea\Builder\Check::outline($use([]), [7 => $hero]), 'A use without the value prints no heading');
        $this->assertSame([['use', 2, 'Hi']], \Talea\Builder\Check::outline($use(['title' => 'Hi']), [7 => $hero]), 'With the value it counts');
        $direct = ['v' => 1, 'children' => [['id' => 'a', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => '&nbsp;']]]];
        $this->assertSame([], \Talea\Builder\Check::outline($direct, []), 'A directly placed blank heading is left out');
    }

    public function testAFilledConditionWithoutAnItemOrWithAnUnknownFieldIsReported(): void
    {
        $filled = static fn (string $id, array $keys, array $children = [], string $type = 'text'): array => ['id' => $id, 'type' => $type, 'conditions' => ['filled' => $keys], 'content' => ['collection' => 'team'], 'children' => $children];
        $page = ['v' => 1, 'children' => [['id' => 's', 'type' => 'section', 'children' => [
            $filled('a', ['phone']),                                              // an ordinary page has no item
            ['id' => 'b', 'type' => 'text', 'content' => []],                       // no condition, no finding
            $filled('c', [], [], 'text'),                                          // an empty condition is dropped by the validator, nothing to say
            $filled('d', ['phone'], [$filled('e', ['phone'])], 'collection_list'), // the list's own item is there for the children, not for the list itself
        ]]]];
        $outside = array_column(\Talea\Builder\Check::builds($page, false), 'id');
        $this->assertSame(['a', 'd'], $outside, 'Check: filled on a page, outside any item, shows nothing');
        $this->assertSame([], \Talea\Builder\Check::builds($page, false, item: true), 'Check: an item template or a component has an item (fields unknown here)');

        $known = \Talea\Builder\Check::itemKeys([['key' => 'phone'], ['key' => 'price']], true);
        $template = ['v' => 1, 'children' => [['id' => 's', 'type' => 'section', 'children' => [
            $filled('f', ['phone', 'phnoe']),            // a typo
            $filled('g', ['name', 'price_raw', 'phone_url']), // built-in values and derived keys are known
            $filled('h', ['phone'], [$filled('i', ['anything'])], 'collection_list'), // a list's item belongs to another collection: its keys are not checked here
        ]]]];
        $found = \Talea\Builder\Check::builds($template, false, item: true, itemKeys: $known);
        $this->assertSame(['f'], array_column($found, 'id'));
        $this->assertStringContainsString('phnoe', $found[0]['message']);
        $this->assertStringNotContainsString('phone,', $found[0]['message'], 'only the unknown keys are named');
    }

    /** keys the site computes for an events collection, a notice board or a document library are known; a typo is still reported */
    public function testComputedKeysAreKnown(): void
    {
        $collection = ['slug' => 'events', 'detail' => true, 'preset' => 'events', 'fields' => array_map(fn (array $f): array => ['key' => $f[0], 'label' => $f[1], 'type' => $f[2]] + ($f[2] === 'radio' ? ['options' => (array) ($f[3]['options'] ?? [])] : []), \Talea\Builder\Presets::get('events')['fields'])];
        $template = fn (array $keys): array => ['v' => 1, 'children' => [['id' => 'a', 'type' => 'text', 'conditions' => ['filled' => $keys], 'content' => []]]];
        $keys = \Talea\Builder\Collections::knownKeys($collection);
        $this->assertSame([], \Talea\Builder\Check::builds($template(['places_left', 'event_status', 'ical', 'when', 'where', 'course_status', 'places_left_line', 'waiting_list', 'start_iso']), false, item: true, itemKeys: $keys), 'what the site computes for events is known');
        $found = \Talea\Builder\Check::builds($template(['places_lef', 'notice_status']), false, item: true, itemKeys: $keys);
        $this->assertStringContainsString('places_lef', $found[0]['message'] ?? '', 'a typo is reported');
        $this->assertStringContainsString('notice_status', $found[0]['message'] ?? '', 'a key of another kind of collection is not known here');
    }
}
