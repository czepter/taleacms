<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\Collections;
use Talea\Builder\Renderer;

/** The display condition "filled": an element of an item (or a component) shows only when one of the named fields has a value. */
final class FilledConditionTest extends TestCase
{
    public function testSanitize(): void
    {
        $errors = [];
        $this->assertSame(['filled' => ['phone', 'email']], Build::sanitizeConditions(['filled' => ['phone', 'email', 'phone']], 'p', $errors), 'the fields are kept once each, in order');
        $this->assertSame(['filled' => ['phone']], Build::sanitizeConditions(['filled' => 'phone'], 'p', $errors), 'a bare string is one field');
        $this->assertSame([], $errors);
        $this->assertSame(['filled' => ['phone']], Build::sanitizeConditions(['filled' => ['phone', 'Bad Key', 7, '{{x}}']], 'p2', $errors), 'a value that is no field key is dropped with a message');
        $this->assertSame(['p2'], array_keys($errors));
        $this->assertSame([], Build::sanitizeConditions(['filled' => []], 'p3', $errors), 'an empty list is no condition');
        $this->assertSame(10, count(Build::sanitizeConditions(['filled' => array_map(static fn (int $i): string => 'f' . $i, range(1, 14))], 'p4', $errors)['filled']), 'at most ten fields');
        $built = Build::sanitize(['children' => [['type' => 'heading', 'id' => 'h1', 'conditions' => ['filled' => ['phone']]]]])[0]['children'][0];
        $this->assertSame(['filled' => ['phone']], $built['conditions'], 'a node keeps the condition through Build::sanitize');
    }

    public function testMeetsConditions(): void
    {
        $item = ['name' => ['Jane', 'text'], 'phone' => ['', 'text'], 'email' => [' ', 'text'], 'bio' => ['<p> </p>', 'html'], 'about' => ['<p>Hello <b>you</b></p>', 'html'], 'count' => ['0', 'text']];
        $context = new \Talea\Builder\Context(new \Talea\Core\App([], new \Talea\Core\Request([], [], [])));
        $context->item = $item;
        $meets = static fn (array $fields): bool => Renderer::meetsConditions(['filled' => $fields], $context);
        $this->assertSame([false, false, false, true, true, true, true], [
            $meets(['phone']), $meets(['email']), $meets(['bio']), $meets(['about']), $meets(['count']), $meets(['phone', 'name']), $meets(['unknown', 'about']),
        ], 'filled: empty, spaces only and formatted text without text are empty; 0 is a value; one filled field is enough');
        $this->assertFalse($meets(['unknown']), 'a field the item does not have is empty');
        $context->item = null;
        $this->assertFalse($meets(['name']), 'outside an item nothing is filled');
        $this->assertSame([false, false], [Build::conditionsBypassCache(['filled' => ['phone']]), Build::conditionsBypassCache(['filled' => ['phone'], 'languages' => ['de']])], 'filled depends on the item of the address: the page stays cacheable');
        $this->assertTrue(Build::conditionsBypassCache(['filled' => ['phone'], 'signed_in' => 'no']), 'with a condition that changes between visits it does not');
    }

    public function testTheGeneratedItemTemplateSkipsEmptyFields(): void
    {
        $fields = Collections::sanitizeFields([['label' => 'Phone', 'type' => 'text'], ['label' => 'Photo', 'type' => 'image'], ['label' => 'Website', 'type' => 'link'], ['label' => 'Bio', 'type' => 'html'], ['label' => 'Gallery', 'type' => 'gallery']]);
        $template = Collections::defaultTemplate(['fields' => $fields]);
        $children = $template['children'][0]['children'][0]['children'];
        $this->assertArrayNotHasKey('conditions', $children[0], 'the heading with the name has no condition');
        $this->assertSame([['phone'], ['photo'], ['website'], ['bio'], ['gallery']], array_map(static fn (array $c): array => $c['conditions']['filled'], array_slice($children, 1)),
            'every field line has the condition "filled" with its own field');
    }
}
