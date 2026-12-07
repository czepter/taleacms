<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Html;
use Talea\Core\Search;
use Talea\Core\WpContent;

/** A no-break space put there on purpose (v&nbsp;Praze, 10&nbsp;kg) stays; one beside a space or at a paragraph's edge does not. */
final class NoBreakSpaceTest extends TestCase
{
    private const NBSP = "\u{00A0}";

    private function tidy(string $html): string
    {
        return Html::transform($html, static function (\Dom\HTMLElement $body): void {
            Html::tidyNoBreakSpaces($body);
        });
    }

    public function testSafeHtmlKeepsThem(): void
    {
        $this->assertSame('<p>v&nbsp;Praze a 10&nbsp;kg</p>', Html::safe('<p>v&nbsp;Praze a 10&nbsp;kg</p>'), 'Html::safe: written once as &nbsp;, never as &amp;nbsp;');
        $this->assertSame('<p>v&nbsp;Praze</p>', Html::safe('<p>v' . self::NBSP . 'Praze</p>'), 'Html::safe: the character becomes the entity');
        $this->assertSame('<p title="10&nbsp;kg">x</p>', Html::safe('<p title="10&nbsp;kg">x</p>'), 'an attribute value keeps it too');
        $built = \Talea\Builder\Build::sanitize(['children' => [['type' => 'text', 'id' => 't1', 'content' => ['html' => '<p>v&nbsp;Praze a 10&nbsp;kg</p>']]]])[0]['children'][0]['content']['html'];
        $this->assertSame('<p>v&nbsp;Praze a 10&nbsp;kg</p>', $built, 'a builder text keeps them through the validator (MCP, import and the editor all end there)');
    }

    public function testTidyKeepsTheOnesPutThereOnPurpose(): void
    {
        $this->assertSame('<p>v&nbsp;Praze a 10&nbsp;kg</p>', $this->tidy('<p>v&nbsp;Praze a 10&nbsp;kg</p>'));
        $this->assertSame('<p><b>10</b>&nbsp;<i>kg</i></p>', $this->tidy('<p><b>10</b>&nbsp;<i>kg</i></p>'), 'between two inline elements it is in the middle of the line');
    }

    public function testTidyClearsTheOnesTypingLeavesBehind(): void
    {
        $this->assertSame('<p>a b</p>', $this->tidy('<p>a&nbsp; b</p>'), 'beside a space');
        $this->assertSame('<p>a b</p>', $this->tidy('<p>a &nbsp;b</p>'));
        $this->assertSame('<p>Text</p><h2>Title</h2>', $this->tidy('<p>&nbsp;Text&nbsp;</p><h2>&nbsp;Title&nbsp;&nbsp;</h2>'), 'at the edge of a paragraph and a heading');
        $this->assertSame('<ul><li>one</li></ul>', $this->tidy('<ul><li>one&nbsp;</li></ul>'), 'a list item');
        $this->assertSame('<p>a<br>b</p>', $this->tidy('<p>a&nbsp;<br>&nbsp;b</p>'), 'at a line break');
        $this->assertSame('<p><b>bold </b>next</p>', $this->tidy('<p><b>bold </b>&nbsp;next</p>'), 'a space in the element before it');
        $this->assertSame('<p><b>bold</b></p>', $this->tidy('<p><b>bold&nbsp;</b></p>'), 'inside the last inline element of the paragraph');
        $this->assertSame('<pre>a b</pre><p>x <code>c d</code></p>', $this->tidy('<pre>a&nbsp;b</pre><p>x <code>c&nbsp;d</code></p>'), 'in code every one is a plain space');
    }

    public function testImportKeepsThem(): void
    {
        $html = WpContent::sanitize('<p>Kancelář sídlí v&nbsp;Praze.&nbsp;</p><p>&nbsp;</p><p>Cena 10&nbsp;kg za&nbsp; kus</p>'); // check-english: allow
        $this->assertStringContainsString('v&nbsp;Praze.</p>', $html, 'the import keeps v&nbsp;Praze and drops the one at the paragraph end'); // check-english: allow
        $this->assertStringContainsString('10&nbsp;kg', $html);
        $this->assertStringContainsString('za kus', $html, 'one beside a space becomes a plain space');
        $this->assertStringNotContainsString('&nbsp;</p>', $html);
    }

    public function testSearchFindsTheWordsEitherWay(): void
    {
        $this->assertSame('v praze 10 kg', Search::normalize('<p>v&nbsp;Praze</p><p>10' . self::NBSP . 'kg</p>'), 'a no-break space separates words like a space');
        $snippet = \Talea\Core\SearchSnippet::html(\Talea\Core\SearchSnippet::plain('<p>We are in v&nbsp;Praze now</p>'), Search::tokens('v praze'));
        $this->assertSame('We are in <mark>v</mark> <mark>Praze</mark> now', $snippet, 'a no-break space is a space in the snippet and between the words');
        $this->assertSame('We are in v Praze now', Html::plain('<p>We are in v&nbsp;Praze now</p>'), 'the plain text of a description has a plain space');
    }
}
