<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Tests\Support\CssColor;

/**
 * What a visitor reads on a form stays legible in every look, light and dark: the computed colours of the CSS (tokens, color-mix in
 * OKLCh, opacity) are held to WCAG 2.2 AA – text 4.5 : 1, the outline of a field 3 : 1.
 */
final class FormLegibilityTest extends TestCase
{
    /** The label of a button waiting for its spam check (aria-busy) keeps 4.5 : 1, and the waiting shows by more than the pointer. */
    public function testWaitingButtonKeepsItsContrast(): void
    {
        $web = (string) file_get_contents(TALEA_ROOT . '/image/web.css');
        $busy = ':where(form) :where(button, input)[aria-busy="true"]';
        $opacity = (float) (CssColor::declaration($web, $busy, 'opacity') ?: 1);
        $weak = [];
        foreach (CssColor::designSystems() as $name => $ds) {
            foreach ([false, true] as $dark) {
                $t = CssColor::tokens($ds, $dark);
                $page = CssColor::resolve('var(--tl-color-background)', $t);
                [$r, $g, $b] = CssColor::resolve('var(--tl-color-primary)', $t);
                [$lr, $lg, $lb] = CssColor::resolve('var(--tl-color-on-primary)', $t);
                $face = CssColor::over([$r, $g, $b, $opacity], $page);
                $idle = CssColor::contrast([$lr, $lg, $lb, 1.0], [$r, $g, $b, 1.0]);
                $waiting = CssColor::contrast([$lr, $lg, $lb, $opacity], $face);
                if ($waiting < min(4.5, $idle) - 0.005) {
                    $weak[] = sprintf('%s %s: %.2f (idle %.2f)', $name, $dark ? 'dark' : 'light', $waiting, $idle);
                }
            }
        }
        $this->assertSame([], $weak, 'the label of a waiting button must not lose contrast (no fading)');
        $spinner = CssColor::declaration($web, ':where(form) :where(button)[aria-busy="true"]::after', 'border');
        $this->assertStringContainsString('currentColor', $spinner, 'a waiting button shows a spinner in its own text colour');
        $this->assertNotSame('', CssColor::declaration($web, ':where(form) :where(button)[aria-busy="true"]::after', 'animation'), 'the spinner turns');
        $this->assertSame('progress', CssColor::declaration($web, $busy, 'cursor'));
    }
}
