<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\Check;
use Talea\Builder\Collections;
use Talea\Builder\Context;
use Talea\Builder\Renderer;

/** The display conditions "equals" and "not_equals": an element of an item shows by the stored option of a choice field. */
final class ChoiceConditionTest extends TestCase
{
    private const array OPTIONS = ['on site', 'hybrid', 'remote'];

    public function testSanitizeShape(): void
    {
        $errors = [];
        $clean = static function (array $input) use (&$errors): array {
            $errors = [];

            return Build::sanitizeConditions($input, 'p', $errors);
        };
        $this->assertSame(['equals' => ['status' => ['A']]], $clean(['equals' => ['status' => 'A']]), 'a bare value is a list of one');
        $this->assertSame(['equals' => ['status' => ['A', 'B']], 'not_equals' => ['status' => ['C']]], $clean(['equals' => ['status' => ['A', 'B', 'A']], 'not_equals' => ['status' => ['C']]]), 'lists without duplicates, both operators');
        $this->assertSame([], $errors);
        $this->assertSame(['equals' => ['level' => ['3', '1.5']]], $clean(['equals' => ['level' => [3, 1.5]]]), 'numbers are written as text');
        $this->assertSame(['equals' => ['status' => ['A b']]], $clean(['equals' => ['status' => ' <b>A</b> b ']]), 'values are cleaned like options (trimmed, no tags)');
        $this->assertEquals(['equals' => ['status' => ['A']], 'filled' => ['photo']], $clean(['equals' => ['status' => 'A'], 'filled' => ['photo']]), 'next to filled');
        foreach ([['equals' => []], ['equals' => ['status' => []]], ['equals' => ['status' => '']], ['not_equals' => ['status' => [null, '', false]]], ['equals' => ''], ['equals' => null], ['equals' => false]] as $empty) {
            $this->assertSame([], $clean($empty), 'empty: no condition');
            $this->assertSame([], $errors, 'empty: no message');
        }
        // what is no field map, no field key, no value
        $this->assertSame([], $clean(['equals' => ['A', 'B']]));
        $this->assertStringContainsString('equals', $errors['p']);
        $this->assertStringContainsString('shows without this restriction', $errors['p']);
        $this->assertSame([], $clean(['equals' => 'A']));
        $this->assertCount(1, $errors);
        $this->assertSame(['equals' => ['ok' => ['A']]], $clean(['equals' => ['Bad Key' => 'A', 'ok' => 'A']]), 'a field key that is no key is left out');
        $this->assertCount(1, $errors);
        $this->assertSame(['equals' => ['ok' => ['A']]], $clean(['equals' => ['ok' => ['A', ['x'], true]]]), 'an array or a bool is no value');
        $this->assertCount(1, $errors);
        $this->assertSame([], $clean(['equals' => ['s' => true]]));
        $this->assertCount(1, $errors);
        // limits
        $fields = array_combine(array_map(static fn (int $i): string => 'f' . $i, range(1, 12)), array_fill(0, 12, 'A'));
        $this->assertCount(Build::FILLED_MAX, $clean(['equals' => $fields])['equals'], 'at most ten fields');
        $this->assertCount(1, $errors);
        $many = $clean(['equals' => ['s' => array_map(static fn (int $i): string => 'v' . $i, range(1, 40))]]);
        $this->assertCount(Build::VALUES_MAX, $many['equals']['s'], 'at most thirty values');
        $this->assertCount(1, $errors);
        $this->assertSame(80, mb_strlen($clean(['equals' => ['s' => str_repeat('x', 200)]])['equals']['s'][0]), 'a value is cut at 80 characters');
    }

    public function testEveryConditionIsChecked(): void
    {
        $errors = [];
        $this->assertSame([], Build::sanitizeConditions(['p5' => 'de', 'jazyky' => 'de'], 'p', $errors));
        $this->assertSame(['p'], array_keys($errors));
        $this->assertSame(2, substr_count($errors['p'], 'is not known'), 'two different unknown names are two messages, joined');
        $this->assertStringContainsString('“p5”', $errors['p']);
        $this->assertStringContainsString('“jazyky”', $errors['p']);
        $this->assertStringContainsString(implode(', ', Build::CONDITIONS), $errors['p'], 'the message lists the known names');
        foreach ([['signed_in' => 'maybe'], ['languages' => 'de'], ['filled' => 5], ['from' => ['2026-01-01']], ['to' => true], ['url_parameter' => 5], ['equals' => 'A'], ['not_equals' => [1, 2]]] as $wrong) {
            $errors = [];
            $this->assertSame([], Build::sanitizeConditions($wrong, 'p', $errors), json_encode($wrong));
            $this->assertArrayHasKey('p', $errors, 'a wrong shape is reported: ' . json_encode($wrong));
        }
        foreach ([['signed_in' => ''], ['signed_in' => null], ['languages' => []], ['languages' => ''], ['filled' => ''], ['filled' => []], ['from' => ''], ['url_parameter' => ['name' => '', 'value' => '']], ['url_parameter' => '']] as $empty) {
            $errors = [];
            Build::sanitizeConditions($empty, 'p', $errors);
            $this->assertSame([], $errors, 'an empty value stays silent: ' . json_encode($empty));
        }
        // different messages of one element are joined, the same one stays once
        $errors = [];
        Build::sanitizeConditions(['from' => 'x', 'to' => 'y', 'signed_in' => 'maybe', 'languages' => ['xx', 'yy']], 'p', $errors);
        $this->assertSame(1, substr_count($errors['p'], 'form YYYY-MM-DD'));
        $this->assertSame(1, substr_count($errors['p'], 'language version code'));
        $this->assertStringContainsString('signed_in', $errors['p']);
        // through the sanitizer: the path is the element's conditions
        [$build, $found] = Build::sanitize(['children' => [['type' => 'heading', 'id' => 'h1', 'conditions' => 'yes'], ['type' => 'heading', 'id' => 'h2', 'conditions' => ['equals' => ['s' => 'A'], 'bogus' => 1]], ['type' => 'heading', 'id' => 'h3', 'conditions' => '']]]);
        $this->assertArrayHasKey('children[0].conditions', $found);
        $this->assertArrayHasKey('children[1].conditions', $found);
        $this->assertArrayNotHasKey('children[2].conditions', $found);
        $this->assertSame(['equals' => ['s' => ['A']]], $build['children'][1]['conditions'], 'the rest of the conditions stays');
    }

    public function testCacheAndText(): void
    {
        $this->assertSame([false, false, true], [
            Build::conditionsBypassCache(['equals' => ['s' => ['A']]]), Build::conditionsBypassCache(['not_equals' => ['s' => ['A']], 'filled' => ['x']]),
            Build::conditionsBypassCache(['equals' => ['s' => ['A']], 'signed_in' => 'no']),
        ], 'depends on the item of the address only: the page stays cacheable');
        $this->assertFalse(Build::hidesText(['equals' => ['s' => ['A']], 'not_equals' => ['s' => ['B']]]));
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function item(string $value, string $language = 'en', array $extra = []): array
    {
        $collection = ['slug' => 'jobs', 'detail' => true, 'preset' => '', 'fields' => [['key' => 'remote', 'label' => 'Workplace', 'type' => 'radio', 'options' => self::OPTIONS],
            ['key' => 'price', 'label' => 'Price', 'type' => 'number'], ['key' => 'price_raw_choice', 'label' => 'x', 'type' => 'radio', 'options' => ['a', 'b']]]];

        return \Talea\Core\Language::runWith($language, fn (): array => Collections::values($collection, ['name' => 'Joiner', 'slug' => 'joiner', 'created_at' => '2026-10-02 10:00:00', 'data' => ['remote' => $value, 'price' => '12'] + $extra], fn (string $p): string => '/' . $p));
    }

    private function meets(array $conditions, ?array $item, ?array $news = null, string $language = 'en'): bool
    {
        $k = new Context(new \Talea\Core\App([], new \Talea\Core\Request([], [], [])));
        $k->item = $item;
        $k->newsItem = $news;

        return \Talea\Core\Language::runWith($language, fn (): bool => Renderer::meetsConditions($conditions, $k));
    }

    public function testTable(): void
    {
        $item = $this->item('hybrid');
        $cases = [
            [['equals' => ['remote' => ['hybrid']]], true], [['equals' => ['remote' => ['remote', 'hybrid']]], true], [['equals' => ['remote' => ['remote']]], false],
            [['not_equals' => ['remote' => ['remote']]], true], [['not_equals' => ['remote' => ['hybrid', 'remote']]], false],
            [['equals' => ['remote' => ['hybrid']], 'not_equals' => ['remote' => ['remote']]], true], [['equals' => ['remote' => ['hybrid']], 'not_equals' => ['remote' => ['hybrid']]], false],
            [['equals' => ['remote' => ['Hybrid']]], false], // strict: no case folding
            [['equals' => ['nothing' => ['hybrid']]], false], [['not_equals' => ['nothing' => ['hybrid']]], false], // no such choice field: hidden for both
            [['equals' => ['name' => ['Joiner']]], false], [['not_equals' => ['name' => ['x']]], false], // a shown value is no stored option
            [['equals' => ['price' => ['12']]], false], // not a choice field
        ];
        foreach ($cases as $i => [$conditions, $expected]) {
            $this->assertSame($expected, $this->meets($conditions, $item), 'case ' . $i . ' ' . json_encode($conditions));
        }
        $empty = $this->item('');
        $this->assertSame([false, true, true, false], [
            $this->meets(['equals' => ['remote' => ['hybrid']]], $empty), $this->meets(['not_equals' => ['remote' => ['hybrid']]], $empty),
            $this->meets(['not_equals' => ['remote' => ['hybrid']], 'filled' => ['name']], $empty), $this->meets(['equals' => ['remote' => ['hybrid']], 'filled' => ['name']], $empty),
        ], 'an item without a value: equals hides, not_equals shows; filled is combined');
        $this->assertSame([true, false], [$this->meets(['equals' => ['remote' => ['hybrid']], 'filled' => ['name']], $item), $this->meets(['equals' => ['remote' => ['hybrid']], 'filled' => ['remote_missing']], $item)]);
        $this->assertSame(['', 'text'], Collections::sample(['fields' => [['key' => 'remote', 'label' => 'W', 'type' => 'radio', 'options' => ['a']]]])['_choice_remote'], 'the sample item has an empty option');
    }

    public function testNoItemAndNewsItem(): void
    {
        foreach (['equals', 'not_equals'] as $operator) {
            $this->assertFalse($this->meets([$operator => ['remote' => ['hybrid']]], null), $operator . ': no item');
            $this->assertFalse($this->meets([$operator => ['category' => ['News']]], null, ['category' => ['News', 'text']]), $operator . ': a news item has no choice field');
        }
    }

    public function testTranslatedOption(): void
    {
        $item = $this->item('on site', 'de');
        $this->assertSame('Vor Ort', $item['remote'][0], 'the page shows the translation');
        $this->assertTrue($this->meets(['equals' => ['remote' => ['on site']]], $item, null, 'de'), 'the stored option is compared, on a German page too');
        $this->assertFalse($this->meets(['equals' => ['remote' => ['Vor Ort']]], $item, null, 'de'), 'the translation is not an option');
        $this->assertTrue($this->meets(['not_equals' => ['remote' => ['Vor Ort']]], $item, null, 'de'));
    }

    public function testFieldNamedLikeADerivedKey(): void
    {
        $collection = ['slug' => 'x', 'detail' => true, 'preset' => '', 'fields' => [['key' => 'price', 'label' => 'Price', 'type' => 'number'], ['key' => 'price_raw', 'label' => 'Mode', 'type' => 'radio', 'options' => ['a', 'b']]]];
        $item = Collections::values($collection, ['name' => 'X', 'slug' => 'x', 'created_at' => '2026-10-02 10:00:00', 'data' => ['price' => '12', 'price_raw' => 'b']], fn (string $p): string => '/' . $p);
        $this->assertTrue($this->meets(['equals' => ['price_raw' => ['b']]], $item), 'a choice field whose key looks like a derived one keeps its own option');
        $this->assertFalse($this->meets(['equals' => ['price' => ['12']]], $item), 'the number is no choice');
    }

    public function testWaitingList(): void
    {
        $collection = ['slug' => 'courses', 'detail' => true, 'preset' => 'courses', 'fields' => [['key' => 'waiting_list', 'label' => 'Waiting list', 'type' => 'radio', 'options' => ['on', 'off']], ['key' => 'start', 'label' => 'Start', 'type' => 'datetime']]];
        $db = (new \ReflectionClass(\Talea\Core\Db::class))->newInstanceWithoutConstructor();
        $item = Collections::values($collection, ['name' => 'X', 'slug' => 'x', 'created_at' => '2026-10-02 10:00:00', 'data' => ['waiting_list' => 'on']], fn (string $p): string => '/' . $p, $db);
        $this->assertTrue($this->meets(['equals' => ['waiting_list' => ['on']]], $item), 'the field is comparable');
        $this->assertFalse($this->meets(['equals' => ['waiting_list' => ['off']]], $item));
    }

    /** a component's radio properties: the stored value, a default, a placeholder, a nested use */
    public function testComponentProperties(): void
    {
        $properties = [['key' => 'place', 'label' => 'Place', 'type' => 'radio', 'options' => self::OPTIONS, 'default' => 'hybrid'], ['key' => 'label', 'label' => 'Label', 'type' => 'text', 'default' => '']];
        $text = static fn (string $id, string $words, array $conditions): array => ['id' => $id, 'type' => 'text', 'content' => ['html' => '<p>' . $words . '</p>'], 'conditions' => $conditions];
        $inner = ['build' => json_encode(['v' => 1, 'children' => [
            $text('t1', 'is hybrid', ['equals' => ['place' => ['hybrid']]]), $text('t2', 'is remote', ['equals' => ['place' => ['remote']]]), $text('t3', 'is not remote', ['not_equals' => ['place' => ['remote']]]),
            $text('t4', 'label is a choice', ['equals' => ['label' => ['x']]]),
        ]]), 'build_draft' => null, 'properties' => $properties];
        $outer = ['build' => json_encode(['v' => 1, 'children' => [['id' => 'n1', 'type' => 'component', 'content' => ['component' => '7', 'values' => ['place' => '{{place}}']]]]]), 'build_draft' => null, 'properties' => $properties];
        $use = static fn (string $id, array $values): array => ['id' => 'u' . $id, 'type' => 'component', 'content' => ['component' => $id, 'values' => $values]];
        $render = function (array $uses, array $item = [], string $language = 'en') use ($inner, $outer): string {
            $k = new Context(new \Talea\Core\App([], new \Talea\Core\Request([], [], [])));
            $k->components = [7 => $inner, 8 => $outer];
            $k->item = $item === [] ? null : $item;

            return \Talea\Core\Language::runWith($language, fn (): string => Renderer::html(['children' => $uses], $k));
        };
        $shown = static fn (string $html): array => array_values(array_filter(['is hybrid', 'is remote', 'is not remote', 'label is a choice'], static fn (string $w): bool => str_contains($html, $w)));
        $this->assertSame(['is remote'], $shown($render([$use('7', ['place' => 'remote'])])), 'a literal value');
        $this->assertSame(['is hybrid', 'is not remote'], $shown($render([$use('7', [])])), 'the default');
        $this->assertSame(['is hybrid', 'is not remote'], $shown($render([$use('7', ['place' => 'nonsense'])])), 'a value that is no option falls back to the default');
        $this->assertSame([], array_intersect($shown($render([$use('7', ['label' => 'x'])])), ['label is a choice']), 'a text property is no choice');
        $item = $this->item('remote', 'de');
        $this->assertSame(['is remote'], $shown($render([$use('7', ['place' => '{{remote}}'])], $item, 'de')), 'fed by a placeholder: the stored option on a German page');
        $this->assertSame(['is remote'], $shown($render([$use('8', ['place' => '{{remote}}'])], $item, 'de')), 'a nested use');
        $this->assertSame(['is remote'], $shown($render([$use('8', ['place' => 'remote'])])), 'a nested use with a literal value');
    }

    /** @return array{0: array<string, mixed>, 1: array<string, string>} */
    private function conditions(array $input): array
    {
        $errors = [];

        return [Build::sanitizeConditions($input, 'p', $errors), $errors];
    }

    public function testUrlParameterShape(): void
    {
        foreach ([['utm_campaign' => 'jaro'], ['jaro'], ['name' => ['a']], ['name' => 'a', 'value' => ['b']]] as $wrong) {
            [$conditions, $errors] = $this->conditions(['url_parameter' => $wrong]);
            $this->assertSame([], $conditions, json_encode($wrong));
            $this->assertStringContainsString('“url_parameter” must be', $errors['p'] ?? '', 'the wrong shape is reported: ' . json_encode($wrong));
        }
        $this->assertSame([[], []], $this->conditions(['url_parameter' => ['name' => '', 'value' => '']]), 'empty stays silent');
        $this->assertSame([[], []], $this->conditions(['url_parameter' => []]));
        $this->assertSame([['url_parameter' => ['name' => 'utm_campaign', 'value' => 'jaro']], []], $this->conditions(['url_parameter' => ['name' => 'utm_campaign', 'value' => 'jaro']]));
        $this->assertSame([['url_parameter' => ['name' => 'ref']], []], $this->conditions(['url_parameter' => 'ref']));
        [$conditions, $errors] = $this->conditions(['url_parameter' => ['name' => 'a', 'value' => 'b', 'extra' => 'x']]);
        $this->assertSame(['url_parameter' => ['name' => 'a', 'value' => 'b']], $conditions, 'name and value are kept, other keys are left out');
        $this->assertStringContainsString('other keys are left out', $errors['p'] ?? '', 'the other keys are reported');
        $this->assertStringNotContainsString('without this restriction', $errors['p'] ?? '', 'the condition still holds');
    }

    public function testSignedInFalseIsReported(): void
    {
        [$conditions, $errors] = $this->conditions(['signed_in' => false]);
        $this->assertSame([], $conditions);
        $this->assertArrayHasKey('p', $errors);
        $this->assertSame([[], []], $this->conditions(['signed_in' => '']));
        $this->assertSame([[], []], $this->conditions(['signed_in' => null]));
        $this->assertSame([[], []], $this->conditions(['signed_in' => []]));
    }

    public function testValuesThatCleanToNothingAndTheLimit(): void
    {
        foreach (['<18', '<XL>', ' <b></b> '] as $value) {
            [$conditions, $errors] = $this->conditions(['equals' => ['size' => $value]]);
            $this->assertSame([], $conditions, $value);
            $this->assertStringContainsString('empty once its tags are removed', $errors['p'] ?? '', $value);
            $this->assertStringContainsString('shows without this restriction', $errors['p'], 'the field is dropped');
        }
        [$conditions, $errors] = $this->conditions(['equals' => ['size' => ['M', '<18']]]);
        $this->assertSame(['equals' => ['size' => ['M']]], $conditions);
        $this->assertStringNotContainsString('shows without', $errors['p'], 'a part remains: only what was left out');
        $this->assertStringContainsString('left out.', $errors['p']);
        // thirty distinct, cleaned values count, not the given ones
        [$conditions, $errors] = $this->conditions(['equals' => ['s' => array_fill(0, 31, 'A')]]);
        $this->assertSame(['equals' => ['s' => ['A']]], $conditions);
        $this->assertSame([], $errors, '31 times the same value is fine');
        [$conditions, $errors] = $this->conditions(['equals' => ['s' => array_map(static fn (int $i): string => ' v' . $i . ' ', array_merge(range(1, 30), [31]))]]);
        $this->assertCount(Build::VALUES_MAX, $conditions['equals']['s']);
        $this->assertStringContainsString('at most 30 values', $errors['p']);
        $this->assertStringNotContainsString('shows without', $errors['p']);
        $this->assertSame(30, count($this->conditions(['equals' => ['s' => array_map(static fn (int $i): string => 'v' . $i, range(1, 30))]])[0]['equals']['s']));
        $this->assertSame([], $this->conditions(['equals' => ['s' => array_map(static fn (int $i): string => 'v' . $i, range(1, 30))]])[1], 'exactly thirty is silent');
    }

    /** the sentence "shows without this restriction" belongs to a message exactly when the condition is really dropped */
    public function testTheRestrictionSentence(): void
    {
        $says = static fn (array $errors): bool => str_contains($errors['p'] ?? '', 'shows without this restriction');
        foreach ([['equals' => ['s' => ['A', ['x']]]], ['languages' => ['de', 'xx']], ['filled' => ['phone', 'Bad Key']], ['equals' => ['ok' => 'A', 'Bad Key' => 'B']] ] as $rest) {
            [$conditions, $errors] = $this->conditions($rest);
            $this->assertNotSame([], $conditions, json_encode($rest));
            $this->assertArrayHasKey('p', $errors, json_encode($rest));
            $this->assertSame(json_encode($rest) === '{"equals":{"ok":"A","Bad Key":"B"}}', $says($errors), 'part remains: ' . json_encode($rest));
        }
        foreach ([['languages' => ['xx']], ['filled' => ['Bad Key']], ['from' => 'x'], ['url_parameter' => ['name' => 'Bad Name!']], ['url_parameter' => ['name' => 'ok', 'value' => 'bad value!']], ['signed_in' => 'maybe'], ['bogus' => 1], ['equals' => ['Bad Key' => 'A']]] as $dropped) {
            [$conditions, $errors] = $this->conditions($dropped);
            $this->assertSame([], $conditions, json_encode($dropped));
            $this->assertTrue($says($errors), 'dropped: ' . json_encode($dropped));
        }
        [, $errors] = $this->conditions(['equals' => array_fill_keys(array_map(static fn (int $i): string => 'f' . $i, range(1, 12)), 'A')]);
        $this->assertTrue($says($errors), 'the fields beyond ten are dropped');
    }

    public function testMessageNamesTheFieldAsThePersonKnowsIt(): void
    {
        $find = static fn (array $field): string => Check::choiceConditions(['children' => [['id' => 'a', 'type' => 'section', 'conditions' => ['equals' => [$field['key'] => ['gone']]], 'children' => []]]], [$field + ['type' => 'radio', 'options' => ['x']]], static fn (): array => [])[0]['message'];
        $this->assertStringContainsString('in the field “Workplace (remote)”,', $find(['key' => 'remote', 'label' => 'Workplace']));
        $this->assertStringContainsString('in the field “remote”,', $find(['key' => 'remote', 'label' => 'remote']), 'label and key are the same');
        $this->assertStringContainsString('in the field “remote”,', $find(['key' => 'remote', 'label' => '']), 'no label');
    }

    public function testChoiceConditionsWalker(): void
    {
        $fields = [['key' => 'status', 'label' => 'Status', 'type' => 'radio', 'options' => ['open', 'full']], ['key' => 'note', 'label' => 'Note', 'type' => 'text']];
        $el = static fn (string $id, array $conditions, array $children = [], array $content = [], string $type = 'section'): array => ['id' => $id, 'type' => $type, 'conditions' => $conditions, 'children' => $children, 'content' => $content];
        $calls = 0;
        $collections = function () use (&$calls): array {
            $calls++;

            return ['rooms' => [['key' => 'size', 'type' => 'radio', 'options' => ['s', 'm']]]];
        };
        $find = static fn (array $children, ?array $f, callable $c): array => Check::choiceConditions(['children' => $children], $f, $c);

        // no item
        $found = $find([$el('a', ['equals' => ['status' => ['open']]])], null, $collections);
        $this->assertSame([['id' => 'a', 'path' => 'children[0].conditions']], array_map(static fn (array $f): array => ['id' => $f['id'], 'path' => $f['path']], $found));
        $this->assertStringContainsString('needs an item', $found[0]['message']);
        $this->assertSame(0, $calls, 'the collections are not loaded without a need');
        // fine
        $this->assertSame([], $find([$el('a', ['equals' => ['status' => ['open']], 'not_equals' => ['status' => ['full']]]), $el('b', ['filled' => ['note']])], $fields, $collections));
        $this->assertSame(0, $calls, 'no list, no load');
        // not a choice field (missing, another type): one finding per element
        $found = $find([$el('a', ['equals' => ['note' => ['x'], 'ghost' => ['y']], 'not_equals' => ['ghost' => ['z']]])], $fields, $collections);
        $this->assertCount(1, $found);
        $this->assertSame('The display condition on a field’s value names “note”, “ghost”, which is not a choice field of this item – this element never appears.', $found[0]['message']);
        // an option that does not exist: one per field and operator
        $found = $find([$el('a', ['equals' => ['status' => ['open', 'gone']], 'not_equals' => ['status' => ['old']]])], $fields, $collections);
        $this->assertSame(['The display condition looks for “gone” in the field “Status (status)”, which is not one of its options. Options: “open”, “full”.', 'The display condition looks for “old” in the field “Status (status)”, which is not one of its options. Options: “open”, “full”.'], array_column($found, 'message'));
        // nested path
        $found = $find([$el('a', [], [$el('b', [], []), $el('c', [], [$el('d', ['equals' => ['status' => ['x']]])])])], $fields, $collections);
        $this->assertSame(['children[0].children[1].children[0].conditions'], array_column($found, 'path'));
        $this->assertSame(['d'], array_column($found, 'id'));
        // a news item wrapper has no choice fields
        $this->assertStringContainsString('not a choice field', $find([$el('a', ['equals' => ['category' => ['x']]])], [], $collections)[0]['message']);
        // lists: the item inside is the list's collection, loaded once; the condition of the list itself reads the outer item
        $list = $el('l', ['equals' => ['status' => ['open']]], [$el('i', ['equals' => ['size' => ['m']]]), $el('j', ['equals' => ['size' => ['xl']]]), $el('k', ['equals' => ['status' => ['open']]])], ['collection' => 'rooms'], 'collection_list');
        $other = $el('o', [], [$el('p', ['equals' => ['size' => ['s']]])], ['collection' => 'rooms'], 'collection_list');
        $found = $find([$list, $other], $fields, $collections);
        $this->assertSame(1, $calls, 'loaded once');
        $this->assertSame([['j', 'children[0].children[1].conditions'], ['k', 'children[0].children[2].conditions']], array_map(static fn (array $f): array => [$f['id'], $f['path']], $found));
        $this->assertStringContainsString('xl', $found[0]['message']);
        $this->assertStringContainsString('in the field “size”,', $found[0]['message'], 'a field without a label is named by its key');
        $this->assertStringContainsString('not a choice field', $found[1]['message']);
        // a condition on the list itself without an outer item
        $found = $find([$el('l', ['equals' => ['status' => ['open']]], [], ['collection' => 'rooms'], 'collection_list')], null, $collections);
        $this->assertSame(['l'], array_column($found, 'id'));
        // an unknown list: its children are skipped entirely
        $unknown = $el('u', [], [$el('v', ['equals' => ['size' => ['m']]])], ['collection' => 'nothing'], 'collection_list');
        $this->assertSame([], $find([$unknown, $el('w', [], [], ['collection' => ''], 'collection_list')], $fields, $collections));
    }
}
