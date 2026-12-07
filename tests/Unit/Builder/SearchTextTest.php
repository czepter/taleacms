<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\SearchText;
use Talea\Core\Db;

final class SearchTextTest extends TestCase
{
    private function text(array $children): string
    {
        return SearchText::of((new \ReflectionClass(Db::class))->newInstanceWithoutConstructor(), ['v' => 1, 'children' => $children]);
    }

    public function testTabsGalleryAndImageDescriptionsAreText(): void
    {
        $text = $this->text([
            ['type' => 'tabs', 'content' => ['tabs' => [['name' => 'Delivery', 'content' => '<p>Ships in two days</p>'], ['name' => '', 'content' => '<p>Nameless</p>']]]],
            ['type' => 'gallery', 'content' => ['caption' => 'Our workshop', 'photos' => [['src' => '/media/a.jpg', 'alt' => 'The lathe at dawn'], ['src' => '/media/b.jpg', 'alt' => '']]]],
            ['type' => 'image', 'content' => ['src' => '/media/c.jpg', 'alt' => 'A red bicycle']],
            ['type' => 'carousel', 'content' => [], 'children' => [['type' => 'text', 'content' => ['html' => '<p>Second slide words</p>']]]],
        ]);
        foreach (['Delivery', 'Ships in two days', 'Our workshop', 'The lathe at dawn', 'A red bicycle', 'Second slide words'] as $word) {
            $this->assertStringContainsString($word, $text);
        }
        $this->assertStringNotContainsString('Nameless', $text, 'a tab without a name is not shown');
    }

    public function testCustomHtmlGivesItsTextWithoutScriptsAndStyles(): void
    {
        $text = $this->text([['type' => 'custom_html', 'content' => ['code' => '<style>.x{color:red}</style><div class="x">Opening hours: nine to five</div><script>var secret = 1;</script>']]]);
        $this->assertStringContainsString('Opening hours: nine to five', $text);
        $this->assertStringNotContainsString('color', $text);
        $this->assertStringNotContainsString('secret', $text);
    }

    public function testHiddenElementsAreNotSearchable(): void
    {
        $text = $this->text([
            ['type' => 'tabs', 'content' => ['tabs' => [['name' => 'Members area', 'content' => '<p>Private offer</p>']]], 'conditions' => ['signed_in' => 'yes']],
            ['type' => 'section', 'conditions' => ['url_parameter' => ['name' => 'promo']], 'children' => [['type' => 'image', 'content' => ['src' => '/media/c.jpg', 'alt' => 'Promo banner']]]],
        ]);
        $this->assertSame('', $text);
    }

    public function testAsTextCarriesTabsAndGalleryCaptions(): void
    {
        $html = Build::asText(['v' => 1, 'children' => [['type' => 'tabs', 'content' => ['tabs' => [['name' => 'Rates', 'content' => '<p>Per hour</p>']]]]]]);
        $this->assertSame("<h3>Rates</h3><p>Per hour</p>", $html);
    }
}
