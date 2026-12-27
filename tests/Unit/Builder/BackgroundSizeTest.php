<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\ElementSchema;
use Talea\Builder\Library;
use Talea\Builder\PartTemplates;
use Talea\Builder\Style;

/** Background size and position (#366): new style words, and the old output of a background image that sets neither stays byte-identical. */
final class BackgroundSizeTest extends TestCase
{
    /** The output of the builder before the two words existed: a background image that sets neither of them. */
    public function testABackgroundImageWithoutTheNewWordsIsByteIdentical(): void
    {
        $cover = 'background-image: linear-gradient(var(--tl-overlay, transparent), var(--tl-overlay, transparent)), url("/media/a.jpg"); background-size: cover; background-position: center;';
        $this->assertSame("#x { $cover }\n", Style::css('#x', ['base' => ['background_image' => 'media/a.jpg']]));
        $this->assertSame('#x { background-image: linear-gradient(180deg, transparent, rgb(0 0 0 / 0.55)); --tl-overlay: var(--tl-color-primary); background-image: linear-gradient(180deg, transparent, rgb(0 0 0 / 0.55)), linear-gradient(var(--tl-overlay, transparent), var(--tl-overlay, transparent)), url("/media/a.jpg"); background-size: cover; background-position: center; }' . "\n",
            Style::css('#x', ['base' => ['background_image' => '/media/a.jpg', 'gradient' => 'linear-gradient(180deg, transparent, rgb(0 0 0 / 0.55))', 'overlay' => 'primary']]));
        $this->assertSame("#x { background-image: linear-gradient(var(--tl-overlay, transparent), var(--tl-overlay, transparent)), url(\"/media/a.jpg\"); background-size: cover; background-position: 20% 80%; --tl-bg-focal: 20% 80%; }\n"
            . "@media (max-width: 1023px) { #x { background-position: 40% 40%; --tl-bg-focal: 40% 40%; } }\n"
            . "@media (max-width: 767px) { #x { background-image: linear-gradient(var(--tl-overlay, transparent), var(--tl-overlay, transparent)), url(\"/media/b.jpg\"); background-size: cover; background-position: center; } }\n",
            Style::css('#x', ['base' => ['background_image' => 'media/a.jpg', 'background_focal' => '20% 80%'], 'tablet' => ['background_focal' => '40% 40%'], 'mobile' => ['background_image' => 'media/b.jpg']]));
        $this->assertSame('#x { background-attachment: fixed; background-color: var(--tl-color-primary); --tl-field-line: var(--tl-field-line-primary); --tl-on: color(from var(--tl-color-primary) xyz-d65 calc(clamp(0, (0.179 - y) * 1000000, 1) * 0.9505) clamp(0, (0.179 - y) * 1000000, 1) calc(clamp(0, (0.179 - y) * 1000000, 1) * 1.089) / 1); --tl-card-text: var(--tl-color-text); --tl-card-soft: color-mix(in oklch, var(--tl-color-primary) 12%, var(--tl-color-background)); --tl-card-surface: color-mix(in oklch, var(--tl-color-text) 6%, var(--tl-color-background)); --tl-sel-ring: inset 0 0 0 2px currentColor; --tl-error-bg: color-mix(in oklch, #c4281c 12%, var(--tl-color-background)); --tl-error-pad: 0.3em 0.5em; --tl-focus-offset: 3px; --tl-focus-halo: 0 0 0 2px var(--tl-color-primary); --tl-focus-selected: inset 0 0 0 2px currentColor, 0 0 0 2px var(--tl-color-primary); --tl-error-halo: 0 0 0 3px var(--tl-color-background); --tl-button-ring: 0 0 0 2px var(--tl-on); background-image: linear-gradient(var(--tl-overlay, transparent), var(--tl-overlay, transparent)), url("https://example.com/a.jpg"); background-size: cover; background-position: center; }' . "\n",
            Style::css('#x', ['base' => ['background_image' => 'https://example.com/a.jpg', 'background_attachment' => 'fixed', 'background' => 'primary']]));
        $this->assertSame("#x { background-color: var(--tl-color-surface); --tl-field-line: var(--tl-field-line-surface); --tl-on: initial; --tl-card-text: initial; --tl-card-soft: initial; --tl-card-surface: initial; --tl-sel-ring: initial; --tl-error-bg: initial; --tl-error-pad: initial; --tl-link: initial; --tl-focus-offset: initial; --tl-focus-halo: initial; --tl-focus-selected: initial; --tl-error-halo: initial; --tl-button-ring: initial; min-height: 20rem; }\n#x:is(:hover, :focus-visible) { background-color: var(--tl-color-primary); }\n",
            Style::css('#x', ['base' => ['background' => 'surface', 'min_height' => '20rem'], 'hover' => ['background' => 'primary']]));
    }

    /** The library sections and the header/footer templates carry no background size or position: nothing of them changed. */
    public function testReadyMadeBuildsEmitNoBackgroundSizeOrRepeat(): void
    {
        $css = '';
        $walk = static function (array $nodes) use (&$walk, &$css): void {
            foreach ($nodes as $node) {
                $css .= Style::css('#n', (array) ($node['style'] ?? []));
                $walk((array) ($node['children'] ?? []));
            }
        };
        foreach (Library::listAll() as $section) {
            $walk([Library::section($section['key'])['element']]);
        }
        foreach (['header', 'footer'] as $type) {
            foreach (PartTemplates::forType($type) as $template) {
                $walk((array) (PartTemplates::build($type, $template['key'], 'en')['children'] ?? []));
            }
        }
        $this->assertNotSame('', $css, 'the sweep did render something');
        $this->assertDoesNotMatchRegularExpression('/background-(size|repeat|position)/', $css, 'the ready-made builds never set a background image size or position');
    }

    public function testTheWordsAreValidatedAndKnownToTheSchema(): void
    {
        $errors = [];
        $style = ['base' => ['background_size' => 'contain', 'background_position' => 'top left'], 'mobile' => ['background_size' => 'repeat', 'background_position' => 'bottom']];
        $this->assertSame($style, Style::sanitize($style, 's', $errors));
        $this->assertSame([], $errors);
        foreach ([['background_size' => '50%'], ['background_size' => 'stretch'], ['background_position' => 'middle'], ['background_position' => '10px 20px'], ['background_position' => 'url(x)']] as $bad) {
            $errors = [];
            $this->assertSame([], Style::sanitize(['base' => $bad], 's', $errors), json_encode($bad));
            $this->assertCount(1, $errors, json_encode($bad));
        }
        $schema = ElementSchema::schema(false)['style'];
        $this->assertSame('background-size', $schema['background_size']['css']);
        $this->assertSame('background-position', $schema['background_position']['css']);
        $this->assertSame(['cover', 'contain', 'auto', 'repeat'], array_keys($schema['background_size']['options']));
        $this->assertContains('top right', array_keys($schema['background_position']['options']));
        $brief = ElementSchema::overview(ElementSchema::schema(false))['style'];
        $this->assertSame('background-size: cover|contain|auto|repeat', $brief['background_size']);
    }

    public function testSizeAndPositionInCss(): void
    {
        $image = 'background-image: linear-gradient(var(--tl-overlay, transparent), var(--tl-overlay, transparent)), url("/media/a.jpg");';
        $this->assertSame("#x { $image background-size: cover; background-position: center; }\n", Style::css('#x', ['base' => ['background_image' => 'media/a.jpg']]), 'unchanged without the words');
        $this->assertSame("#x { $image background-size: contain; background-position: center; background-repeat: no-repeat; }\n",
            Style::css('#x', ['base' => ['background_image' => 'media/a.jpg', 'background_size' => 'contain']]), 'the whole image, never tiled');
        $this->assertSame("#x { $image background-size: auto; background-position: center; background-repeat: no-repeat; }\n",
            Style::css('#x', ['base' => ['background_image' => 'media/a.jpg', 'background_size' => 'auto']]), 'original size');
        $this->assertSame("#x { $image background-size: auto; background-position: center; background-repeat: repeat; }\n",
            Style::css('#x', ['base' => ['background_image' => 'media/a.jpg', 'background_size' => 'repeat']]), 'a pattern');
        $this->assertSame("#x { $image background-size: cover; background-position: bottom right; background-repeat: no-repeat; }\n",
            Style::css('#x', ['base' => ['background_image' => 'media/a.jpg', 'background_size' => 'cover', 'background_position' => 'bottom right']]), 'a corner; cover set on purpose resets a tiled larger size');
        $this->assertSame("#x { $image background-size: cover; background-position: top; }\n",
            Style::css('#x', ['base' => ['background_image' => 'media/a.jpg', 'background_position' => 'top']]), 'a side alone leaves the size as it was');
        $this->assertSame("#x { $image background-size: cover; background-position: left; --tl-bg-focal: 20% 80%; }\n",
            Style::css('#x', ['base' => ['background_image' => 'media/a.jpg', 'background_position' => 'left', 'background_focal' => '20% 80%']]), 'a side set on purpose wins over the focal point of the same state');
        // a state without an image of its own changes how the image of the larger size sits
        $this->assertSame("@media (max-width: 767px) { #x { background-size: contain; background-position: top left; background-repeat: no-repeat; } }\n",
            Style::css('#x', ['mobile' => ['background_size' => 'contain', 'background_position' => 'top left']]));
    }

    public function testTheWordsNeedABackgroundImageAndNoHoverState(): void
    {
        $errors = [];
        [$build, $errors] = Build::sanitize(['v' => 1, 'children' => [
            ['id' => 'bg1', 'type' => 'section', 'style' => ['base' => ['background_image' => 'media/a.jpg', 'background_size' => 'contain'], 'mobile' => ['background_position' => 'top'], 'hover' => ['background_size' => 'auto']]],
            ['id' => 'bg2', 'type' => 'section', 'style' => ['base' => ['background_size' => 'contain', 'background_position' => 'top']]],
            ['id' => 'bg3', 'type' => 'section', 'content' => ['background_video' => 'media/v.mp4'], 'style' => ['base' => ['background_size' => 'contain']]],
        ]]);
        $this->assertSame(['base' => ['background_image' => 'media/a.jpg', 'background_size' => 'contain'], 'mobile' => ['background_position' => 'top']], $build['children'][0]['style'], 'kept with an image, not in hover');
        $this->assertArrayNotHasKey('style', $build['children'][1], 'a colour has no image to size');
        $this->assertArrayNotHasKey('style', $build['children'][2], 'a video follows the focal point, not these words');
        foreach (['children[0].style.hover.background_size', 'children[1].style.base.background_size', 'children[1].style.base.background_position', 'children[2].style.base.background_size'] as $path) {
            $this->assertArrayHasKey($path, $errors, "$path is reported");
        }
    }

    public function testHtmlConverterMapsBackgroundSizeAndPosition(): void
    {
        $this->assertSame(['background_size' => 'contain'], Style::fromCss('background-size', 'contain'));
        $this->assertSame(['background_size' => 'cover'], Style::fromCss('background-size', 'cover'));
        $this->assertSame(['background_size' => 'auto'], Style::fromCss('background-size', 'auto'));
        $this->assertNull(Style::fromCss('background-size', '50% 20px'), 'a measured size has no word');
        $this->assertSame(['background_size' => 'repeat'], Style::fromCss('background-repeat', 'repeat'), 'a pattern');
        $this->assertNull(Style::fromCss('background-repeat', 'no-repeat'), 'what the words already say stays out');
        $this->assertSame(['background_position' => 'top left'], Style::fromCss('background-position', 'left top'), 'the order of the two words does not matter');
        $this->assertSame(['background_position' => 'bottom'], Style::fromCss('background-position', 'center bottom'));
        $this->assertSame(['background_position' => 'right'], Style::fromCss('background-position', 'right center'));
        $this->assertSame(['background_position' => 'center'], Style::fromCss('background-position', 'center'));
        $this->assertSame(['background_focal' => '20% 80%'], Style::fromCss('background-position', '20% 80%'), 'a point is a focal point');
        $this->assertNull(Style::fromCss('background-position', '12px 4px'));
    }
}
