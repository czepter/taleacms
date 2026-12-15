<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Collections;
use Talea\Builder\Components;
use Talea\Builder\Context;
use Talea\Builder\Renderer;

final class ComponentsTest extends TestCase
{
    /** a choice property keeps its options; its default and the value of a use must be one of them */
    public function testChoiceProperty(): void
    {
        $properties = Components::sanitizeProperties([
            ['label' => 'Layout', 'type' => 'radio', 'options' => "grid\nlarge first\ngrid", 'default' => 'large first'],
            ['label' => 'Frame', 'type' => 'radio', 'options' => "box\nopen", 'default' => 'nonsense'],
            ['label' => 'Size', 'type' => 'radio', 'options' => '', 'default' => 'big'],
        ]);

        $this->assertSame(['layout', 'radio', ['grid', 'large first'], 'large first'], [$properties[0]['key'], $properties[0]['type'], $properties[0]['options'], $properties[0]['default']], 'options without duplicates, a valid default stays');
        $this->assertSame('', $properties[1]['default'], 'a default that is not an option is dropped');
        $this->assertSame(['text', 'big'], [$properties[2]['type'], $properties[2]['default']], 'a choice without options is a short text');

        $component = ['properties' => $properties];
        $this->assertSame(['grid', 'radio'], Components::values($component, ['layout' => 'grid'])['layout'], 'the value of a use');
        $this->assertSame(['large first', 'radio'], Components::values($component, ['layout' => '<b>other</b>'])['layout'], 'a value that is not an option falls back to the default');
    }

    /** a choice property fed by {{field}} of a choice field takes the stored option; inside, the text is shown translated */
    public function testChoicePropertyFromAPlaceholder(): void
    {
        $options = ['on site', 'hybrid', 'remote'];
        $collection = ['slug' => 'jobs', 'detail' => true, 'preset' => '', 'fields' => [['key' => 'remote', 'label' => 'Workplace', 'type' => 'radio', 'options' => $options]]];
        $item = fn (string $value, string $language = 'de'): array => \Talea\Core\Language::runWith($language, fn (): array => Collections::values($collection, ['name' => 'Joiner', 'slug' => 'joiner', 'created_at' => '2026-10-02 10:00:00', 'data' => ['remote' => $value]], fn (string $p): string => '/' . $p));
        $component = fn (array $placeOptions, array $children): array => ['build' => json_encode(['v' => 1, 'children' => $children]), 'build_draft' => null, 'properties' => [
            ['key' => 'place', 'label' => 'Place', 'type' => 'radio', 'options' => $placeOptions, 'default' => 'hybrid'],
            ['key' => 'label', 'label' => 'Label', 'type' => 'text', 'default' => ''],
        ]];
        $badge = fn (array $placeOptions): array => $component($placeOptions, [['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p>Badge: {{place}} / {{label}}.</p>']]]);
        $use = fn (string $id, array $values): array => ['id' => 'u' . $id, 'type' => 'component', 'content' => ['component' => $id, 'values' => $values]];
        // a component use in an item template (German page): the text the use shows
        $render = function (array $components, array $uses, array $itemValues): string {
            $k = new Context(new \Talea\Core\App([], new \Talea\Core\Request([], [], [])));
            $k->item = $itemValues;
            $k->components = $components;

            return \Talea\Core\Language::runWith('de', fn (): string => Renderer::html(['children' => $uses], $k));
        };
        $fed = ['place' => '{{remote}}', 'label' => '{{remote}}'];

        $this->assertStringContainsString('Badge: Vor Ort / Vor Ort.', $render([7 => $badge($options)], [$use('7', $fed)], $item('on site')), 'the stored option is taken, shown translated; a text property gets the shown text');
        $this->assertStringContainsString('Badge: Vor Ort / Vor Ort.', $render([7 => $badge(['Vor Ort', 'Hybrid'])], [$use('7', $fed)], $item('on site')), 'options written in the page language: the shown text is tried as before');
        $this->assertStringContainsString('Badge: hybrid / Vor Ort.', $render([7 => $badge(['hybrid', 'remote'])], [$use('7', $fed)], $item('on site')), 'a value that is not an option falls back to the default');
        $this->assertStringContainsString('Badge: remote / .', $render([7 => $badge($options)], [$use('7', ['place' => 'remote'])], $item('on site')), 'a value written as it is stays as it is, not translated');
        $this->assertStringContainsString('Badge: hybrid / .', $render([7 => $badge($options)], [$use('7', ['place' => '{{remote}}'])], $item('')), 'an item without a value: the default');

        // a component inside a component gets the stored option again
        $outer = $component($options, [['id' => 'n1', 'type' => 'component', 'content' => ['component' => '7', 'values' => ['place' => '{{place}}']]]]);
        $this->assertStringContainsString('Badge: Vor Ort / .', $render([7 => $badge($options), 8 => $outer], [$use('8', ['place' => '{{remote}}'])], $item('on site')), 'a nested component takes the stored option too');
        // a value written literally is not translated, also where a nested component takes it over; a text property is not translated either
        $this->assertStringContainsString('Badge: on site / .', $render([7 => $badge($options), 8 => $outer], [$use('8', ['place' => 'on site'])], $item('')), 'a literal option stays as written in a nested component');
        $this->assertStringContainsString('Badge: on site / .', $render([7 => $badge($options)], [$use('7', ['place' => '{{note}}'])], ['note' => ['on site', 'text']]), 'a text property feeding a choice property stays as written');
        $this->assertStringContainsString('Badge: Vor Ort / .', $render([7 => $badge($options)], [$use('7', ['place' => ' {{remote}} '])], $item('on site')), 'a placeholder with spaces around it still finds the option');
        $this->assertSame([['Vor Ort', 'text'], ['on site', 'text']], [$item('on site')['remote'], $item('on site')['_choice_remote']], 'the item shows the translated text and keeps the stored option');
        $this->assertSame([['on site', 'text'], ['on site', 'text']], [$item('on site', 'en')['remote'], $item('on site', 'en')['_choice_remote']], 'in English both are the same');

        // a composed text outside ({{a}} / {{b}}) is one option of the outer property; the nested component takes it as the stored option, not by comparing the shown text
        $pair = ['on site / hybrid', 'hybrid / remote'];
        $two = ['slug' => 'jobs', 'detail' => true, 'preset' => '', 'fields' => [['key' => 'a', 'label' => 'A', 'type' => 'radio', 'options' => $options], ['key' => 'b', 'label' => 'B', 'type' => 'radio', 'options' => $options]]];
        $pairItem = \Talea\Core\Language::runWith('de', fn (): array => Collections::values($two, ['name' => 'Joiner', 'slug' => 'joiner', 'created_at' => '2026-10-02 10:00:00', 'data' => ['a' => 'on site', 'b' => 'hybrid']], fn (string $p): string => '/' . $p));
        $outerPair = $component($pair, [['id' => 'n1', 'type' => 'component', 'content' => ['component' => '7', 'values' => ['place' => '{{place}}']]]]);
        $html = $render([7 => $badge($pair), 8 => $outerPair], [$use('8', ['place' => '{{a}} / {{b}}'])], $pairItem);
        $this->assertStringContainsString('Badge: Vor Ort / Hybrid / .', $html, 'a composed text keeps the option through a nested component');
    }
}
