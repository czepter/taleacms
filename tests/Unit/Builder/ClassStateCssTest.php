<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\HtmlConverter;
use Talea\Builder\Style;

/** Custom CSS closes what it opens, and the states of a shared class keep the declarations the builder has no field for. */
final class ClassStateCssTest extends TestCase
{
    public function testAnUnclosedBracketOrQuoteIsRefused(): void
    {
        foreach (['width: calc(100% - 2px', 'content: "a', "font-family: 'a", 'width: a)', 'content: "a\'" \'b', 'grid-template-areas: [a', "color: red\x0c"] as $broken) {
            $discarded = [];
            $this->assertSame('', Style::customCss($broken, $discarded), $broken);
            $this->assertCount(1, $discarded, $broken);
        }
        $discarded = [];
        $this->assertSame('color: red;', Style::customCss('width: calc(100% - 2px; color: red', $discarded), 'only the broken declaration goes');
        $this->assertSame(['width: calc(100% - 2px'], $discarded);
        foreach (['width: calc(100% - (2px + 1em));', 'content: ")";', "content: 'a\"b';", 'color: red; content: ")";'] as $fine) {
            $discarded = [];
            $this->assertSame($fine, Style::customCss($fine, $discarded), $fine);
            $this->assertSame([], $discarded);
        }
    }

    public function testStoredCssIsUntouchedUnlessItWouldBreakThePage(): void
    {
        $this->assertSame('a:b;  C: D', Style::storedCss('a:b;  C: D'), 'a closed value is not rewritten');
        $this->assertSame('color: red;', Style::storedCss('width: calc(100% - 2px; color: red;'));
    }

    public function testAFreeStyleValueClosesItsBrackets(): void
    {
        $this->assertNull(Style::value('width', 'calc((1px)'));
        $this->assertSame('calc((1px) * 2)', Style::value('width', 'calc((1px) * 2)'));
    }

    public function testAClassKeepsOwnDeclarationsPerStateAndAnElementDoesNot(): void
    {
        $style = ['hover' => ['color' => 'primary'], 'css' => ['hover' => 'filter: blur(2px); background: url(x); color: red !important', 'mobile' => 'float: left']];
        $errors = [];
        $clean = Style::sanitize($style, 'card', $errors, true);

        $this->assertSame(['hover' => 'filter: blur(2px); color: red;', 'mobile' => 'float: left;'], $clean['css']);
        $this->assertStringContainsString('background: url(x)', $errors['card.css.hover'], 'what is not allowed is named');
        $this->assertSame("#x:is(:hover, :focus-visible) { color: var(--tl-color-primary); filter: blur(2px); color: red; }\n@media (max-width: 767px) { #x { float: left; } }\n", Style::css('#x', $clean));

        $errors = [];
        $this->assertSame(['hover' => ['color' => 'primary']], Style::sanitize($style, 'e', $errors));
        $this->assertArrayHasKey('e.css', $errors);
        [$build] = Build::sanitize(['children' => [['type' => 'section', 'style' => $style]]]);
        $this->assertArrayNotHasKey('css', $build['children'][0]['style']);

        $errors = [];
        $this->assertSame([], Style::sanitize(['css' => ['base' => 'color: red', 'print' => 'x: y']], 'card', $errors, true));
        $this->assertSame(['card.css.base', 'card.css.print'], array_keys($errors), 'the base state has its own column');
    }

    public function testStoredStateCssIsCleanedOnOutput(): void
    {
        $this->assertSame("#x:active { float: left; }\n", Style::css('#x', ['css' => ['active' => 'width: calc(1px; float: left']]));
    }

    public function testStylesWithoutStateCssAreRenderedAsBefore(): void
    {
        $style = ['base' => ['color' => 'primary'], 'hover' => ['color' => 'secondary'], 'mobile' => ['columns' => '1'], 'hover_tablet' => ['scale' => '1.05']];

        $this->assertSame("#x { color: var(--tl-color-primary); }\n#x:is(:hover, :focus-visible) { color: var(--tl-color-secondary); }\n"
            . "@media (max-width: 1023px) { #x:is(:hover, :focus-visible) { scale: 1.05; } }\n@media (max-width: 767px) { #x { grid-template-columns: repeat(1, minmax(0, 1fr)); } }\n", Style::css('#x', $style));
    }

    public function testSavingAStateReplacesThatStateOnly(): void
    {
        $previous = ['base' => ['color' => 'primary'], 'hover' => ['color' => 'secondary'], 'css' => ['hover' => 'filter: none;', 'mobile' => 'float: left;', 'tablet' => 'float: right;']];

        $this->assertSame(['hover' => ['scale' => '1.05'], 'base' => ['color' => 'primary'], 'css' => ['mobile' => 'float: left;', 'tablet' => 'float: right;']],
            Style::mergeStates(['hover' => ['scale' => '1.05']], $previous), 'a property takes the whole state');
        $this->assertSame(['css' => ['mobile' => 'clip-path: none;', 'hover' => 'filter: none;', 'tablet' => 'float: right;'], 'base' => ['color' => 'primary'], 'hover' => ['color' => 'secondary']],
            $this->sortCss(Style::mergeStates(['css' => ['mobile' => 'clip-path: none;']], $previous)));
    }

    /** @param array<string, mixed> $style */
    private function sortCss(array $style): array
    {
        $css = $style['css'];
        unset($style['css']);

        return ['css' => ['mobile' => $css['mobile'], 'hover' => $css['hover'], 'tablet' => $css['tablet']]] + $style;
    }

    public function testStylesFromHtmlKeepWhatTheBuilderHasNoFieldFor(): void
    {
        $conversion = HtmlConverter::convert('<style>.card { color: red; } .card:hover { filter: brightness(1.1); color: #000 }
            @media (max-width: 767px) { .card { float: none; clip-path: inset(0 round 4px); --tl-color-text: #fff; background: linear-gradient(red, blue); background-color: red; width: expression(1) } }</style>');

        $style = $conversion['class_styles']['card'];
        $this->assertSame(['color' => '#000'], $style['hover']);
        $this->assertSame('filter: brightness(1.1);', $style['css']['hover']);
        $this->assertSame('float: none; clip-path: inset(0 round 4px); --tl-color-text: #fff; background: linear-gradient(red, blue); background-color: red;', $style['css']['mobile'], 'a longhand after its own shorthand stays after it');
        $this->assertStringContainsString('expression(1)', implode(' ', $conversion['notes']), 'what is not allowed is named');
        $this->assertStringNotContainsString('clip-path', implode(' ', $conversion['notes']));
    }

    public function testAFleetKitCarriesTheStateDeclarations(): void
    {
        $kit = \Talea\Fleet\Kit::sanitize(['classes' => ['card' => ['style' => ['css' => ['hover' => 'filter: none']], 'css' => 'width: calc(1px']]]);

        $this->assertSame(['card' => ['style' => ['css' => ['hover' => 'filter: none;']], 'css' => '']], $kit['classes']);
    }
}
