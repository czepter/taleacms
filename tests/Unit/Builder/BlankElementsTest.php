<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\Context;
use Talea\Builder\Elements\Text;
use Talea\Builder\Renderer;
use Talea\Core\App;
use Talea\Core\Request;

/** A Heading or Text that is blank once filled (a component used without its value) prints nothing on the site (TALEA-47). */
final class BlankElementsTest extends TestCase
{
    private function render(array $element, bool $editor = false): array
    {
        [$build, $errors] = Build::sanitize(['v' => 1, 'children' => [$element]]);
        $this->assertSame([], $errors);
        $k = new Context(new App(['db' => ['driver' => 'mysql', 'host' => 'x', 'name' => 'x']], new Request([], [], ['REQUEST_URI' => '/', 'HTTP_HOST' => 'localhost'])), $editor);

        return [Renderer::html($build, $k), $k];
    }

    private function heading(string $text, bool $styled = true): array
    {
        return ['id' => 'h1', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => $text]] + ($styled ? ['style' => ['base' => ['text_align' => 'center']]] : []);
    }

    private function text(string $html): array
    {
        return ['id' => 't1', 'type' => 'text', 'content' => ['html' => $html]];
    }

    /** @return iterable<string, array{string}> */
    public static function blankHeadings(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces' => ['  '];
        yield 'nbsp entity' => ['&nbsp;'];
        yield 'empty tags' => ['<strong></strong><br>'];
        yield 'zero width' => ["\u{200B}\u{FEFF}"];
    }

    #[DataProvider('blankHeadings')]
    public function testABlankHeadingPrintsNothingAndLeavesNoStyle(string $text): void
    {
        [$html, $k] = $this->render($this->heading($text));
        $this->assertSame('', $html);
        $this->assertSame('', $k->css);
        $this->assertSame([], $k->styles);
        $this->assertArrayNotHasKey('heading', $k->types);
    }

    public function testAHeadingWithTextIsUnchanged(): void
    {
        [$html, $k] = $this->render($this->heading('Hi'));
        $this->assertStringContainsString('>Hi</h2>', $html);
        $this->assertStringContainsString('text-align: center', $k->css);
    }

    /** @return iterable<string, array{string}> */
    public static function blankTexts(): iterable
    {
        yield 'empty paragraph' => ['<p></p>'];
        yield 'break' => ['<p><br></p>'];
        yield 'nbsp' => ['<p>&nbsp;</p>'];
        yield 'empty list' => ['<ul><li></li></ul>'];
    }

    #[DataProvider('blankTexts')]
    public function testABlankTextPrintsNothing(string $html): void
    {
        [$out] = $this->render($this->text($html));
        $this->assertSame('', $out);
    }

    /** @return iterable<string, array{string}> */
    public static function keptTexts(): iterable
    {
        yield 'image' => ['<p><img src="/media/a.jpg" alt=""></p>'];
        yield 'table' => ['<table><tr><td></td></tr></table>'];
        yield 'rule' => ['<hr>'];
        yield 'text' => ['<p>Hello</p>'];
    }

    #[DataProvider('keptTexts')]
    public function testATextWithContentStays(string $html): void
    {
        [$out] = $this->render($this->text($html));
        $this->assertStringStartsWith('<div class="tl-text">', $out);
    }

    public function testAnEmptyTagWithAnIdIsAJumpTarget(): void
    {
        // Build::sanitize drops such a tag from stored text; a value filled into a component can still bring one
        $this->assertFalse(Text::isBlank(['content' => ['html' => '<p><span id="x"></span></p>']]));
        $this->assertTrue(Text::isBlank(['content' => ['html' => '<p><span class="x"></span></p>']]));
    }

    public function testTheEditorKeepsABlankHeading(): void
    {
        [$html] = $this->render($this->heading(''), true);
        $this->assertStringContainsString('data-tl-type="heading"', $html);
        $this->assertStringContainsString('data-tl-id=', $html);
    }
}
