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

    public function testUnquotedAttributesDoNotBreakOutAndKeepFormattingBetweenTags(): void
    {
        $payloads = [
            'space' => 'a onmouseover=alert(1)',
            'tab' => "a\tonmouseover=alert(1)",
            'newline' => "a\nonmouseover=alert(1)",
            'equals' => 'a=b',
            'greater' => 'a>b',
            'backtick' => 'a`b',
            'backtick breakout' => 'a` onmouseover=alert(1)',
            'double quote' => 'a" onmouseover="alert(1)',
            'single quote' => "a' onmouseover='alert(1)",
            'empty' => '',
        ];

        foreach (['html', 'inline_text', 'code'] as $target) {
            foreach ($payloads as $case => $value) {
                $values = ['v' => [$value, 'text'], 'body' => ['<p class="lead">Hello <em>world</em></p>', 'html']];
                $filled = Collections::fill('<div><b title={{v}} data-keep="1">x</b></div>', $target, $values);
                $this->assertSame(['title' => $value, 'data-keep' => '1'], self::attributes($filled), "$target ($case)");
                $this->assertStringContainsString('title="', $filled, "$target ($case) must quote the attribute");

                $inTemplate = Collections::fill('<div><template><b title={{v}} data-keep="1">x</b></template></div>', $target, $values);
                $this->assertSame(['title' => $value, 'data-keep' => '1'], self::attributes($inTemplate, true), "$target template ($case)");
            }

            // Unquoted URL attribute with whitespace or '=' stays inside href
            $urlFilled = Collections::fill('<div><a href={{u}}>Go</a></div>', $target, ['u' => ['/search?q=1 onmouseover=alert(1)', 'text']]);
            $links = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $urlFilled, LIBXML_NOERROR, 'UTF-8')->querySelectorAll('a');
            $this->assertCount(1, $links);
            $linkAttrs = [];
            foreach ($links[0]->attributes as $attr) {
                $linkAttrs[$attr->name] = $attr->value;
            }
            $this->assertSame(['href' => '/search?q=1 onmouseover=alert(1)'], $linkAttrs, "$target unquoted href");
        }

        // Compound unquoted value where '=' comes from the literal prefix ("foo={{id}}") is also quoted
        $compound = Collections::fill('<div><b title=foo={{id}}>x</b></div>', 'code', ['id' => ['7', 'number']]);
        $this->assertSame(['title' => 'foo=7'], self::attributes($compound));
        $this->assertStringContainsString('title="foo=7"', $compound);

        // Duplicate attribute whose second occurrence is unquoted cannot inject attributes
        $duplicate = Collections::fill('<div><b title="safe" title={{v}}>x</b></div>', 'code', ['v' => ['a onmouseover=alert(1)', 'text']]);
        $this->assertSame(['title' => 'safe'], self::attributes($duplicate));

        // Formatting between tags stays intact when an unquoted attribute is quoted, and safe unquoted tokens stay as written
        $formatted = Collections::fill(
            '<div title={{v}}><p>Intro <strong>bold</strong></p><p>{{body}}</p></div>',
            'html',
            ['v' => ['a onmouseover=alert(1)', 'text'], 'body' => ['<p class="lead">Hello <em>world</em></p>', 'html']],
        );
        $this->assertSame('<div title="a onmouseover=alert(1)"><p>Intro <strong>bold</strong></p><p class="lead">Hello <em>world</em></p></div>', $formatted);

        $safeUnquoted = Collections::fill(
            '<div class={{cls}}><br/>{{name}}</div><p>{{body}}</p>',
            'html',
            ['cls' => ['card', 'text'], 'name' => ['Tom', 'text'], 'body' => ['<p class="x">Hello <em>there</em></p>', 'html']],
        );
        $this->assertSame('<div class=card><br/>Tom</div><p class="x">Hello <em>there</em></p>', $safeUnquoted);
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
