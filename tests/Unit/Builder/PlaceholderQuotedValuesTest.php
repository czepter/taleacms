<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Builder\Collections;
use Talea\Core\Language;

/** A formatted value without any tag still goes into an attribute escaped: its quotation marks are part of the value. */
final class PlaceholderQuotedValuesTest extends TestCase
{
    private const string DOUBLE = 'x" onmouseover="alert(1)';
    private const string SINGLE = "x' onmouseover='alert(1)";

    protected function setUp(): void
    {
        Language::set('en', 'admin-');
    }

    /** @return iterable<string, array{0: string}> */
    public static function targets(): iterable
    {
        yield 'html' => ['html'];
        yield 'code' => ['code'];
    }

    #[DataProvider('targets')]
    public function testQuotationMarksStayInsideTheAttribute(string $target): void
    {
        foreach (['"' => self::DOUBLE, "'" => self::SINGLE] as $quote => $value) {
            $values = ['v' => [$value, 'html']];
            foreach (['title', 'alt', 'data-note'] as $name) {
                $written = '<div><b ' . $name . '=' . $quote . '{{v}}' . $quote . '>x</b></div>';
                $this->assertSame([$name => $value], self::attributes(Collections::fill($written, $target, $values)), $written);
            }
        }
    }

    #[DataProvider('targets')]
    public function testQuotationMarksInAnAddress(string $target): void
    {
        foreach (['"' => '/a" onmouseover="alert(1)', "'" => "/a' onmouseover='alert(1)"] as $quote => $value) {
            $written = '<div><b href=' . $quote . '{{v}}' . $quote . '>x</b></div>';
            $this->assertSame(['href' => $value], self::attributes(Collections::fill($written, $target, ['v' => [$value, 'html']])), $written);
        }
    }

    public function testAttributesWithNothingToEscapeStayAsWritten(): void
    {
        $values = ['name' => ['Tom', 'text'], 'note' => ['Tom &amp; Co', 'html'], 'id' => ['7', 'number']];
        $written = '<div data-a="Tom\'s {{name}}" data-b=\'say "hi" {{name}}\' title="{{note}}"><br/><a href="/x?a=1&amp;b={{id}}" title="A &amp; B: {{name}}">{{note}}</a></div>';
        $this->assertSame('<div data-a="Tom\'s Tom" data-b=\'say "hi" Tom\' title="Tom &amp; Co"><br/><a href="/x?a=1&amp;b=7" title="A &amp; B: Tom">Tom &amp; Co</a></div>',
            Collections::fill($written, 'html', $values));
    }

    /** The attributes of the only <b> of the markup. @return array<string, string> */
    private static function attributes(string $html): array
    {
        $found = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8')->querySelectorAll('b');
        self::assertCount(1, $found, $html);
        $attributes = [];
        foreach ($found[0]->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }
}
