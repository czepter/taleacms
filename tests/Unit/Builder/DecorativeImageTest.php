<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\Check;
use Talea\Builder\Context;
use Talea\Builder\Elements\Gallery;
use Talea\Builder\Elements\Hotspots;
use Talea\Builder\Elements\Image;
use Talea\Builder\HtmlConverter;
use Talea\Builder\SearchText;
use Talea\Core\App;
use Talea\Core\ContentCheck;
use Talea\Core\Request;

/** The switch "Decorative image" (#366) on Image, Gallery and Hotspots. */
final class DecorativeImageTest extends TestCase
{
    private function context(): Context
    {
        return new Context(new App(['db' => ['driver' => 'mysql', 'host' => 'x', 'name' => 'x']], new Request([], [], ['REQUEST_URI' => '/', 'HTTP_HOST' => 'localhost'])));
    }

    /** @param array<string, mixed> $content */
    private function element(string $type, array $content, string $id = 'e1'): array
    {
        [$build, $errors] = Build::sanitize(['v' => 1, 'children' => [['id' => $id, 'type' => $type, 'content' => $content]]]);
        $this->assertSame([], $errors);

        return $build['children'][0];
    }

    public function testTheSwitchIsAContentFieldOfThreeElementsAndHidesTheDescription(): void
    {
        foreach ([Image::class, Gallery::class, Hotspots::class] as $class) {
            $properties = $class::properties();
            $this->assertSame('boolean', $properties['decorative']['type'], $class);
            $this->assertFalse($properties['decorative']['default'], $class . ': off unless somebody says so');
        }
        $this->assertSame(['decorative' => false], Image::properties()['alt']['when'], 'the description field goes away while the switch is on');
        $this->assertSame(['decorative' => false], Hotspots::properties()['alt']['when']);
        $this->assertSame(['@decorative' => false], Gallery::properties()['photos']['fields']['alt']['when'], 'a photo’s description follows the switch of the gallery');
    }

    public function testImageRendersEmptyAltAndAriaHiddenOnlyWhenSwitchedOn(): void
    {
        $k = $this->context();
        $plain = Image::render($this->element('image', ['src' => 'media/a.jpg', 'alt' => 'A chair']), '', '', $k);
        $this->assertStringContainsString(' alt="A chair"', $plain);
        $this->assertStringNotContainsString('aria-hidden', $plain, 'today’s output is unchanged');
        $decorative = Image::render($this->element('image', ['src' => 'media/a.jpg', 'alt' => 'A chair', 'decorative' => true]), '', '', $k);
        $this->assertStringContainsString(' alt="" aria-hidden="true"', $decorative, 'the typed description is not printed');
        $this->assertStringNotContainsString('A chair', $decorative);
    }

    public function testGalleryAndHotspotsRender(): void
    {
        $k = $this->context();
        $photos = [['src' => 'media/a.jpg', 'alt' => 'One'], ['src' => 'media/b.jpg', 'alt' => 'Two']];
        $gallery = Gallery::render($this->element('gallery', ['photos' => $photos]), '', '', $k);
        $this->assertSame(0, substr_count($gallery, 'aria-hidden'));
        $this->assertStringContainsString('alt="One"', $gallery);
        $gallery = Gallery::render($this->element('gallery', ['photos' => $photos, 'decorative' => true]), '', '', $k);
        $this->assertSame(2, substr_count($gallery, ' alt="" aria-hidden="true" loading="lazy"'));
        $this->assertSame(2, substr_count($gallery, 'aria-hidden="true"'));
        $this->assertStringNotContainsString('One', $gallery);
        $spots = ['src' => 'media/p.jpg', 'alt' => 'Plan', 'points' => [['x' => 10, 'y' => 20, 'name' => 'Door', 'description' => '']]];
        $this->assertStringContainsString('<img src="/media/p.jpg" alt="Plan" loading="lazy">', Hotspots::render($this->element('hotspots', $spots), '', '', $k));
        $html = Hotspots::render($this->element('hotspots', $spots + ['decorative' => true]), '', '', $k);
        $this->assertStringContainsString('<img src="/media/p.jpg" alt="" aria-hidden="true" loading="lazy">', $html);
        $this->assertStringContainsString('Door', $html, 'the points still carry the information');
    }

    /** @return list<string> */
    private function check(array $element): array
    {
        return array_column(Check::builds(['v' => 1, 'children' => [['id' => 's', 'type' => 'section', 'children' => [$element]]]], false), 'message');
    }

    public function testThePrePublishCheckForgetsTheDescriptionButNotALinkWithoutAName(): void
    {
        $image = ['id' => 'i', 'type' => 'image', 'content' => ['src' => 'media/a.jpg', 'alt' => '']];
        $this->assertSame(['The image has no description for blind visitors (alt).'], $this->check($image));
        $image['content']['decorative'] = true;
        $this->assertSame([], $this->check($image), 'a decorative image needs no description');
        $image['content']['link'] = '/contact';
        $linked = ['A decorative image cannot be a link: a link needs a name. Describe the image or take the link away.'];
        $this->assertSame($linked, $this->check($image), 'a link needs a name');
        $image['content']['alt'] = 'Contact us';
        $this->assertSame($linked, $this->check($image), 'a description typed earlier does not name a decorative link (it is not printed)');

        $gallery = ['id' => 'g', 'type' => 'gallery', 'content' => ['photos' => [['src' => 'media/a.jpg', 'alt' => '']], 'label' => '']];
        $this->assertSame(['The gallery has no name for screen readers.', 'The gallery has photos without a description for blind visitors (alt).'], $this->check($gallery));
        $gallery['content']['decorative'] = true;
        $this->assertSame([], $this->check($gallery), 'decorative photos need neither a description nor a name for screen readers');
        $gallery['content']['decorative'] = false;
        $gallery['content']['label'] = 'Workshop';
        $this->assertSame(['The gallery has photos without a description for blind visitors (alt).'], $this->check($gallery));
    }

    public function testTheSeoMarksSearchTextAndTextOfTheBuildSkipADecorativeImage(): void
    {
        $build = ['v' => 1, 'children' => [
            ['id' => 'a', 'type' => 'image', 'content' => ['src' => 'media/a.jpg', 'alt' => '']],
            ['id' => 'b', 'type' => 'image', 'content' => ['src' => 'media/b.jpg', 'alt' => 'Hidden words', 'decorative' => true]],
        ]];
        $this->assertSame(['a' => 'Image without description (alt)'], ContentCheck::marks($build, []));
        $text = Build::asText($build);
        $this->assertStringContainsString('<img src="media/b.jpg" alt="" aria-hidden="true">', $text);
        $db = (new \ReflectionClass(\Talea\Core\Db::class))->newInstanceWithoutConstructor();
        $this->assertStringNotContainsString('Hidden words', SearchText::of($db, $build));
    }

    public function testTheImagesAltCheckOfAPageTextLeavesADecorativeImageAlone(): void
    {
        $run = static fn (array $content): array => array_column(ContentCheck::run(['title' => 'A title that is long enough for the check', 'description' => '', 'title_is_h1' => false,
            'html' => Build::asText(['v' => 1, 'children' => [['id' => 'b', 'type' => 'image', 'content' => $content]]])]), 'ok', 'check');
        $this->assertFalse($run(['src' => 'media/b.jpg', 'alt' => ''])['images_alt'], 'without a description the check fails');
        $this->assertTrue($run(['src' => 'media/b.jpg', 'alt' => '', 'decorative' => true])['images_alt'], 'a decorative image passes it');
        $this->assertTrue($run(['src' => 'media/b.jpg', 'alt' => 'A chair'])['images_alt']);
    }

    public function testThePageCheckStillFlagsADecorativeImageThatIsALink(): void
    {
        $named = 'A decorative image cannot be a link: a link needs a name. Describe the image or take the link away.';
        $build = ['v' => 1, 'children' => [
            ['id' => 'a', 'type' => 'image', 'content' => ['src' => 'media/a.jpg', 'alt' => '', 'decorative' => true, 'link' => '/contact']],
            ['id' => 'b', 'type' => 'image', 'content' => ['src' => 'media/b.jpg', 'alt' => '', 'decorative' => true]],
        ]];
        $this->assertSame(['a' => $named], ContentCheck::marks($build, []), 'the preview marks only the decorative image with a link');

        $run = static fn (string $html): bool => array_column(ContentCheck::run(['title' => 'A title that is long enough for the check', 'description' => '', 'title_is_h1' => false, 'html' => $html]), 'ok', 'check')['images_alt'];
        $this->assertTrue($run('<img src="/b.jpg" alt="" aria-hidden="true">'), 'a decorative image on its own passes');
        $this->assertFalse($run('<a href="/contact"><img src="/b.jpg" alt="" aria-hidden="true"></a>'), 'a hidden image is the only content of the link: the link has no name');
        $this->assertTrue($run('<a href="/contact"><img src="/b.jpg" alt="" aria-hidden="true"> Contact</a>'), 'the link has text of its own');
        $this->assertFalse($run(Build::asText(['v' => 1, 'children' => [$build['children'][0]]])), 'the text of the build keeps the link');
        $this->assertTrue($run(Build::asText(['v' => 1, 'children' => [$build['children'][1]]])));
    }

    public function testImportsAndHtmlNeverMarkAnImageDecorative(): void
    {
        $converted = HtmlConverter::convert('<section><img src="/media/a.jpg" alt=""><figure><img src="/media/b.jpg" alt=""><figcaption>C</figcaption></figure></section>');
        [$build] = Build::sanitize($converted['build']);
        $images = Build::elementsOfType($build, static fn (string $class): bool => $class === Image::class);
        $this->assertNotSame([], $images);
        foreach ($images as $image) {
            $this->assertFalse($image['content']['decorative'], 'an empty alt in a foreign page is not the owner’s decision');
        }
    }
}
