<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\Context;
use Talea\Builder\Elements\Text;
use Talea\Core\App;
use Talea\Core\Request;

/** The links of a Text element: as the site shows them, without underline until hover, or in the text colour (#366). */
final class LinkStyleTest extends TestCase
{
    private function html(array $content): string
    {
        [$build, $errors] = Build::sanitize(['v' => 1, 'children' => [['id' => 't1', 'type' => 'text', 'content' => $content + ['html' => '<p><a href="/a">A</a></p>']]]]);
        $this->assertSame([], $errors);
        $k = new Context(new App(['db' => ['driver' => 'mysql', 'host' => 'x', 'name' => 'x']], new Request([], [], ['REQUEST_URI' => '/', 'HTTP_HOST' => 'localhost'])));

        return Text::render($build['children'][0], '', '', $k);
    }

    public function testTheFieldAndItsOutput(): void
    {
        $field = Text::properties()['link_style'];
        $this->assertSame('choice', $field['type']);
        $this->assertSame('default', $field['default']);
        $this->assertSame(['default', 'subtle', 'text_colour'], array_keys($field['options']));
        $this->assertSame('<div class="tl-text"><p><a href="/a">A</a></p></div>', $this->html([]), 'today’s markup is unchanged');
        $this->assertSame('<div class="tl-text"><p><a href="/a">A</a></p></div>', $this->html(['link_style' => 'default']));
        $this->assertStringStartsWith('<div class="tl-text tl-text--links-subtle">', $this->html(['link_style' => 'subtle']));
        $this->assertStringStartsWith('<div class="tl-text tl-text--links-text">', $this->html(['link_style' => 'text_colour']));
        [$build, $errors] = Build::sanitize(['v' => 1, 'children' => [['id' => 't2', 'type' => 'text', 'content' => ['html' => '<p>x</p>', 'link_style' => 'blink']]]]);
        $this->assertSame('default', $build['children'][0]['content']['link_style'], 'an unknown word falls back to the default');
    }

    public function testTheCssIsLayeredAndOnlyForWhatTheMarkupEmits(): void
    {
        $css = Text::baseCss();
        $this->assertStringContainsString(':where(.tl-text--links-subtle a) { text-decoration: none; }', $css);
        $this->assertStringContainsString(':where(.tl-text--links-subtle a:is(:hover, :focus-visible)) { text-decoration: underline; }', $css);
        $this->assertStringContainsString(':where(.tl-text--links-text a) { color: inherit; }', $css);
        $this->assertStringNotContainsString('!important', $css);
    }
}
