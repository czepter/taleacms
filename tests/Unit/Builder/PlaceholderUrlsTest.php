<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Builder\Collections;
use Talea\Core\Language;

/** An address written by hand around a {{placeholder}} is checked after the value is in it, whatever type the value has. */
final class PlaceholderUrlsTest extends TestCase
{
    private const array TARGETS = ['html', 'inline_text', 'code'];

    protected function setUp(): void
    {
        Language::set('en', 'admin-');
    }

    protected function tearDown(): void
    {
        Language::set('en', 'admin-');
    }

    public static function unsafe(): array
    {
        return array_map(static fn (string $v): array => [$v], ['script' => 'javascript:alert(1)', 'capitals' => 'JavaScript:alert(1)', 'broken up' => " java\tscr\nipt:alert(1)",
            'entity text' => 'javascript:alert(&quot;x&quot;)', 'data' => 'data:text/html,<script>alert(1)</script>', 'vbscript' => 'vbscript:msgbox(1)', 'file' => 'file:///etc/passwd']);
    }

    #[DataProvider('unsafe')]
    public function testOnlyAllowedSchemesReachAUrlAttribute(string $value): void
    {
        foreach (self::TARGETS as $target) {
            foreach (['text', 'lines'] as $type) {
                $values = ['v' => [$value, $type]];
                $this->assertSame('<p>Go</p>', Collections::fill('<p><a href="{{v}}">Go</a></p>', $target, $values), "$target, $type");
            }
        }
        $values = ['v' => [$value, 'text']];
        $this->assertSame('<iframe></iframe><form><button>Send</button></form><object></object>',
            Collections::fill('<iframe src="{{v}}"></iframe><form action="{{v}}"><button formaction="{{v}}">Send</button></form><object data="{{v}}"></object>', 'code', $values));
        foreach (['template', 'noscript', 'table', 'details'] as $wrapper) {
            $this->assertStringNotContainsString('href', Collections::fill('<' . $wrapper . '><a href="{{v}}">Go</a></' . $wrapper . '>', 'code', $values), $wrapper);
        }
        $this->assertStringNotContainsString('href', Collections::fill('<svg><a xlink:href="{{v}}"><text>Go</text></a></svg>', 'code', $values));
    }

    public function testAnAddressPutTogetherFromParts(): void
    {
        $values = ['scheme' => ['javascript', 'text'], 'rest' => ['alert(1)', 'text']];
        foreach (self::TARGETS as $target) {
            $this->assertSame('<p>Go</p>', Collections::fill('<p><a href="{{scheme}}:{{rest}}">Go</a></p>', $target, $values), $target);
        }
    }

    public static function safe(): array
    {
        return array_map(static fn (string $v): array => [$v], ['http' => 'http://example.test/a', 'https' => 'https://example.test/?a=1&b=%20"x\'#top', 'mailto' => 'mailto:info@example.de',
            'tel' => 'tel:+49 3641 123456', 'root' => '/kontakt', 'relative' => '../files/a.pdf', 'anchor' => '#top', 'query' => '?page=2', 'colon later' => 'a/b:c', 'empty' => '']);
    }

    #[DataProvider('safe')]
    public function testSafeAddressesStayAsWritten(string $value): void
    {
        foreach (self::TARGETS as $target) {
            $this->assertSame('<p class="x"><a href="' . e($value) . '">Go</a><br></p>', Collections::fill('<p class="x"><a href="{{v}}">Go</a><br></p>', $target, ['v' => [$value, 'text']]), $target);
        }
    }

    public function testAnUnknownPlaceholderStays(): void
    {
        $this->assertSame('<a href="{{later}}">Go</a>', Collections::fill('<a href="{{later}}">Go</a>', 'code', ['v' => ['x', 'text']], true));
    }

    public function testFormattedValueStaysInsideItsAttribute(): void
    {
        $values = ['v' => ['<p>https://example.test/a" onmouseover="alert(1)</p>', 'html'], 'other' => ['<img src=x onerror=alert(1)>', 'text']];
        foreach (self::TARGETS as $target) {
            $link = self::link(Collections::fill('<div><a href="{{v}}">Go</a></div>', $target, $values));
            $this->assertSame(['href'], array_keys($link), $target);
            $this->assertStringStartsWith('https://example.test/a', $link['href'], $target);
        }
        $link = self::link(Collections::fill('<div><a href="{{v}}">Go</a></div>', 'html', ['v' => ['<p>https://example.test/{{other}}</p>', 'html']] + $values));
        $this->assertStringNotContainsString('onerror', $link['href'], 'a filled-in value is not scanned again');
    }

    public function testAddressOnARightToLeftPage(): void
    {
        Language::set('ar');
        $this->assertSame(['href' => 'https://example.test/a'], self::link(Collections::fill('<div><a href="{{v}}">Go</a></div>', 'html', ['v' => ['https://example.test/a', 'text']])));
    }

    /** The attributes of the only link in the markup. @return array<string, string> */
    private static function link(string $html): array
    {
        $links = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8')->querySelectorAll('a');
        self::assertCount(1, $links, $html);
        $attributes = [];
        foreach ($links[0]->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }
}
