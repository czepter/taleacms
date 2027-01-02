<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Collections;
use Talea\Core\Language;

/** A {{placeholder}} inside an attribute gives it the value as plain text; between tags the value keeps its formatting. */
final class PlaceholderAttributeValuesTest extends TestCase
{
    protected function setUp(): void
    {
        Language::set('en', 'admin-');
    }

    public function testAFormattedValueStaysInsideTheAttribute(): void
    {
        $values = ['v' => ['<p>x" onmouseover="alert(1)</p>', 'html'], 't' => ['<table class="t"><tbody><tr><td>a onmouseover=alert(1)</td></tr></tbody></table>', 'html']];
        foreach (['html', 'code'] as $target) {
            $this->assertSame(['title' => 'x" onmouseover="alert(1)', 'data-note' => 'a onmouseover=alert(1)'],
                self::attributes(Collections::fill('<div><b title="{{v}}" data-note="{{t}}">x</b></div>', $target, $values)), $target);
            $this->assertSame(['title' => 'x" onmouseover="alert(1)'], self::attributes(Collections::fill('<div><template><b title="{{v}}">x</b></template></div>', $target, $values), true), $target);
        }
    }

    public function testAValueIsNotScannedAgain(): void
    {
        $values = ['v' => ['<p>{{other}}</p>', 'html'], 'other' => ['<p>" autofocus="</p>', 'html']];
        $this->assertSame(['title' => '{{other}}'], self::attributes(Collections::fill('<div><b title="{{v}}">x</b></div>', 'html', $values)));
    }

    public function testEveryPlaceholderOfOneAttributeAndLines(): void
    {
        $values = ['a' => ["one\ntwo", 'lines'], 'b' => ['<p>three</p>', 'html']];
        $this->assertSame(['title' => "one\ntwo, three {{later}}"], self::attributes(Collections::fill('<div><b title="{{a}}, {{b}} {{later}}">x</b></div>', 'html', $values, true)));
    }

    public function testOtherContentStaysAsItWasFilled(): void
    {
        $values = ['name' => ['Tom & "Co"', 'text'], 'body' => ['<p class="x">Hello <em>there</em></p>', 'html']];
        $written = '<div title="{{name}}" data-x=\'a "b" {{name}}\'><br/>{{name}}</div><p>{{body}}</p>';
        $this->assertSame('<div title="Tom &amp; &quot;Co&quot;" data-x=\'a "b" Tom &amp; &quot;Co&quot;\'><br/>Tom &amp; &quot;Co&quot;</div><p class="x">Hello <em>there</em></p>',
            Collections::fill($written, 'html', $values));
    }

    /** The attributes of the only <b> of the markup, or of the one its template holds. @return array<string, string> */
    private static function attributes(string $html, bool $inTemplate = false): array
    {
        $parse = static fn (string $markup): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $markup, LIBXML_NOERROR, 'UTF-8');
        $document = $parse($html);
        if ($inTemplate) {
            $document = $parse((string) $document->querySelector('template')?->innerHTML);
        }
        $found = $document->querySelectorAll('b');
        self::assertCount(1, $found, $html);
        $attributes = [];
        foreach ($found[0]->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }
}
