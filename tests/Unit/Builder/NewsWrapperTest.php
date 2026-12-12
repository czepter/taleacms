<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Check;
use Talea\Builder\Collections;
use Talea\Builder\NewsWrapper;
use Talea\Builder\Renderer;
use Talea\Builder\Context;

/** The News item wrapper that places the news item's title, date, category and cover itself. */
final class NewsWrapperTest extends TestCase
{
    /** @param list<array<string, mixed>> $children */
    private static function build(array $children): array
    {
        return ['v' => 1, 'children' => $children];
    }

    /** @param array<string, mixed> $content */
    private static function el(string $type, array $content = [], string $tag = 'div', string $id = 'x'): array
    {
        return ['id' => $id, 'type' => $type, 'tag' => $tag, 'content' => $content];
    }

    public function testAWrapperWithoutPlaceholdersIsNotTouched(): void
    {
        $plain = self::build([self::el('page_content'), self::el('text', ['html' => '<p>{{company_phone}} {{ext.a.b}}</p>'])]);
        $this->assertFalse(NewsWrapper::isUsed($plain));
        $this->assertFalse(NewsWrapper::withoutHeader($plain));
        $this->assertTrue(NewsWrapper::isUsed(self::build([self::el('heading', ['text' => '{{title}}'])])));
        $this->assertTrue(NewsWrapper::isUsed(self::build([['id' => 'c', 'type' => 'container', 'conditions' => ['filled' => ['image']], 'content' => []]])), 'a condition alone needs the values');
        $this->assertTrue(NewsWrapper::isUsed(self::build([self::el('page_content', ['without_header' => true])])));
    }

    public function testOnlyTheNewsKeysAreFilled(): void
    {
        $values = ['title' => ['Roof', 'text'], 'category' => ['', 'text']];
        $this->assertSame('Roof {{company_phone}} and ', Collections::fill('{{title}} {{company_phone}} and {{category}}', 'text', $values, true), 'another token stays as written, an empty value of the news item leaves nothing');
        $this->assertSame('{{phone}}', Collections::fill('{{phone}}', 'text', $values, true));
        $this->assertSame('', Collections::fill('{{phone}}', 'text', $values), 'an item of a collection leaves an unknown token out, as before');
    }

    public function testFilledReadsTheNewsItem(): void
    {
        $context = new Context(new \Talea\Core\App([], new \Talea\Core\Request([], [], [])));
        $context->newsItem = ['title' => ['Roof', 'text'], 'image' => ['', 'image']];
        $this->assertSame([true, false], [Renderer::meetsConditions(['filled' => ['title']], $context), Renderer::meetsConditions(['filled' => ['image']], $context)]);
        $context->item = ['title' => ['', 'text']];
        $this->assertFalse(Renderer::meetsConditions(['filled' => ['title']], $context), 'inside a list or component its own item applies');
    }

    public function testValuesOfANewsItem(): void
    {
        $values = NewsWrapper::values(['title' => 'Roof', 'published_at' => '2026-03-04 10:00:00', 'category_name' => 'Jobs', 'category_slug' => 'jobs', 'image' => '/media/2026/01/a.jpg',
            'image_alt' => 'A roof', 'image_caption_html' => '<figcaption class="article-caption">Old &amp; new <span class="article-photo-author">Photo: Eve</span></figcaption>'], fn (string $path): string => '/' . $path);
        $this->assertSame(['Roof', 'Jobs', '/news/category/jobs', '/media/2026/01/a.jpg', 'Old & new · Photo: Eve', 'A roof'],
            [$values['title'][0], $values['category'][0], $values['category_url'][0], $values['image'][0], $values['image_caption'][0], $values['_alt'][0]]);
        $this->assertSame(NewsWrapper::KEYS, array_values(array_diff(array_keys($values), ['_alt'])));
        $this->assertSame(NewsWrapper::KEYS, array_column(NewsWrapper::builderFields(), 'key'));
    }

    public function testTheCoverAboveTheContentLoadsAtOnce(): void
    {
        $cover = self::el('image', ['src' => '{{image}}', 'priority' => false], 'img', 'a');
        $built = NewsWrapper::prioritizeCover(self::build([['id' => 's', 'type' => 'section', 'content' => [], 'children' => [$cover]], self::el('page_content')]));
        $this->assertTrue($built['children'][0]['children'][0]['content']['priority']);
        $below = NewsWrapper::prioritizeCover(self::build([self::el('page_content'), $cover]));
        $this->assertFalse($below['children'][1]['content']['priority']);
    }

    public function testOneMainHeadingOnly(): void
    {
        $title = self::el('heading', ['text' => '{{title}}'], 'h1', 'h');
        $content = self::el('page_content', [], 'div', 'p');
        $without = self::el('page_content', ['without_header' => true], 'div', 'p');
        $this->assertSame([], Check::newsWrapper(self::build([$content])), 'the news item prints its own title');
        $this->assertSame(['h'], array_column(Check::newsWrapper(self::build([$title, $content])), 'id'), 'two: the header and the wrapper');
        $this->assertSame(['h'], array_column(Check::newsWrapper(self::build([self::el('heading', ['text' => 'News'], 'h1', 'h'), $content])), 'id'));
        $this->assertSame([], Check::newsWrapper(self::build([$title, $without])));
        $this->assertSame(['p'], array_column(Check::newsWrapper(self::build([$without])), 'id'), 'none');
        $this->assertSame(['p'], array_column(Check::newsWrapper(self::build([self::el('heading', ['text' => '{{title}}'], 'h2'), $without])), 'id'));
        $this->assertSame([], Check::newsWrapper(self::build([self::el('text', ['html' => '<h1>{{title}}</h1>']), $without])));
        $this->assertSame(['h2'], array_column(Check::newsWrapper(self::build([$title, self::el('heading', ['text' => 'More'], 'h1', 'h2'), $without])), 'id'), 'two without the header');
    }
}
