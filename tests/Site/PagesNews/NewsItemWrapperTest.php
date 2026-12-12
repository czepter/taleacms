<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/** The News item wrapper that places the title, date, category and cover itself, its "filled" condition and its News element. */
#[Group('site')]
final class NewsItemWrapperTest extends SiteTestCase
{
    /** @return array<string, mixed> */
    private function save(array $children, bool $publish = false): array
    {
        return $this->site()->mcpResult('save_build', ['part' => 'news_item', 'build' => ['v' => 1, 'children' => $children], 'publish' => $publish]);
    }

    private static function wrapper(bool $without = true, string $heading = 'h1'): array
    {
        return [
            ['type' => 'section', 'children' => [
                ['type' => 'heading', 'tag' => $heading, 'content' => ['text' => '{{title}}']],
                ['type' => 'text', 'content' => ['html' => '<p>{{date}} · {{category}} · {{unknown_token}}</p>']],
                ['type' => 'button', 'content' => ['text' => 'All {{category}}', 'link' => '{{category_url}}']],
                ['type' => 'image', 'content' => ['src' => '{{image}}']],
                ['type' => 'text', 'conditions' => ['filled' => ['image']], 'content' => ['html' => '<p>Has a cover</p>']],
            ]],
            ['type' => 'page_content', 'content' => ['without_header' => $without]],
            ['type' => 'news_list', 'content' => ['count' => 3]],
        ];
    }

    public function testTheBuilderShowsASampleWithoutNews(): void
    {
        $this->site()->exec('UPDATE tl_news SET deleted_at = NOW()');
        $saved = $this->save(self::wrapper());
        $this->assertStringContainsString('/news/sample?part=news_item&build=draft', (string) $saved['preview']);
        $body = $this->assertPage('/news/sample?part=news_item&build=draft&editor=1', 200, ['[Title]', 'data-tl-id'])->body;
        $this->assertStringNotContainsString('class="news-info"', $body, 'the canvas already leaves the header out');
        $this->assertSame(404, $this->site()->client('visitor')->get('/news/sample')->status, 'the sample is only the builder’s');
        $this->assertSame(404, $this->site()->client('visitor')->get('/news/sample?part=news_item&build=draft')->status);
    }

    #[Depends('testTheBuilderShowsASampleWithoutNews')]
    public function testTheWrapperPlacesThePartsOfTheNewsItem(): void
    {
        $site = $this->site();
        $site->mcp('create_category', ['name' => 'Company']);
        $site->mcp('create_news', ['title' => 'First roof', 'category' => 'Company', 'content' => '<p>One.</p>', 'publish' => true]);
        $site->mcp('create_news', ['title' => 'Second roof', 'category' => 'Company', 'content' => '<p>Two.</p>', 'publish' => true]);
        $site->exec("UPDATE tl_news SET image = 'media/2026/01/cover.jpg' WHERE slug = 'first-roof'");
        $saved = $this->save(self::wrapper(), true);
        $this->assertArrayNotHasKey('check', $saved, 'the placeholders, the filled condition and one h1 are all right: ' . json_encode($saved['check'] ?? null));
        $site->clearPageCache();

        $body = $site->client('visitor')->get('/news/first-roof')->body;
        $this->assertSame(1, preg_match_all('#<h1[\s>]#', $body), 'one main heading');
        $this->assertMatchesRegularExpression('#<h1[^>]*>First roof</h1>#', $body);
        $this->assertStringNotContainsString('class="news-info"', $body, 'the news item leaves its own header out');
        $this->assertStringNotContainsString('class="news-image"', $body);
        $this->assertStringContainsString('One.', $body, 'the text stays');
        $this->assertMatchesRegularExpression('#href="[^"]*/news/category/company"[^>]*>All Company<#', $body);
        $this->assertMatchesRegularExpression('#<img[^>]*src="[^"]*media/2026/01/cover\.jpg"[^>]*fetchpriority="high"#', $body, 'the cover above the text loads at once');
        $this->assertStringContainsString('Has a cover', $body, '"show only when filled" works in the wrapper');
        $this->assertStringContainsString('{{unknown_token}}', $body, 'another token is left as it was');
        preg_match_all('#<article class="tl-news">.*?</article>#s', $body, $cards);
        $this->assertStringContainsString('Second roof', implode('', $cards[0]));
        $this->assertStringNotContainsString('First roof', implode('', $cards[0]), 'the News element leaves out the item being read');

        $second = $site->client('visitor')->get('/news/second-roof')->body;
        preg_match('#<main[^>]*>\s*<section>.*?</section>#s', $second, $section);
        $this->assertStringContainsString('Second roof', $section[0]);
        $this->assertStringNotContainsString('<img', $section[0], 'no cover, no image');
        $this->assertStringNotContainsString('Has a cover', $second, 'no cover, the element is not shown');
        preg_match_all('#<article class="tl-news">.*?</article>#s', $second, $cards);
        $this->assertStringContainsString('First roof', implode('', $cards[0]));
    }

    #[Depends('testTheWrapperPlacesThePartsOfTheNewsItem')]
    public function testWarningsAndAWrapperWithoutPlaceholders(): void
    {
        $two = $this->save(self::wrapper(false));
        $this->assertStringContainsString('has two', json_encode($two['check'] ?? []), 'the header and the wrapper both print an h1');
        $none = $this->save(self::wrapper(true, 'h2'));
        $this->assertStringContainsString('has no title', json_encode($none['check'] ?? []));

        $this->save([['type' => 'page_content'], ['type' => 'text', 'content' => ['html' => '<p>Call us</p>']]], true);
        $this->site()->clearPageCache();
        $body = $this->site()->client('visitor')->get('/news/first-roof')->body;
        $this->assertStringContainsString('class="news-info"', $body, 'an existing wrapper keeps the header of the news item');
        $this->assertStringContainsString('class="news-image"', $body);
    }
}
