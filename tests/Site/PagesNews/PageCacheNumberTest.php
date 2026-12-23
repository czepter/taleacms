<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/** ?page=N: only a news list reads it; every other page is one page with one cached file, whatever number is asked for. */
#[Group('site')]
final class PageCacheNumberTest extends SiteTestCase
{
    /** @return list<string> the cached pages (not the cached texts, not the other files of the folder) */
    private function files(): array
    {
        return array_values(preg_grep('#/[0-9a-f]{32}\.html$#', glob($this->site()->path('storage/cache/pages/*.html')) ?: []) ?: []);
    }

    private function visit(string $path, int $status = 200): Response
    {
        $response = $this->site()->client('visitor')->get($path);
        $this->assertSame($status, $response->status, $path);
        $this->assertFalse($response->hasPhpError(), $path);

        return $response;
    }

    private function cached(Response $response): bool
    {
        return ($response->headers['x-cache'] ?? '') === 'talea';
    }

    private function canonical(Response $response): string
    {
        preg_match('#<link rel="canonical" href="([^"]*)"#', $response->body, $m);

        return str_replace($this->site()->base, '', $m[1] ?? '');
    }

    /** @return list<string> */
    private function hreflang(Response $response): array
    {
        preg_match_all('#<link rel="alternate" hreflang="[^>]*>#', $response->body, $m);

        return $m[0];
    }

    public function testSetUp(): void
    {
        $site = $this->site();
        $site->setting('additional_languages', 'de');
        $site->setting('news_per_page', '2');
        $site->mcp('create_page', ['title' => 'Plain', 'slug' => 'plain', 'content' => '<p>Text.</p>', 'visible' => true]);
        $plain = $site->publicId('pages', (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'plain'"));
        $site->mcp('create_page', ['title' => 'Schlicht', 'slug' => 'schlicht', 'language' => 'de', 'translation_of' => $plain, 'content' => '<p>Text.</p>', 'visible' => true]);
        $home = $site->publicId('pages', (int) $site->settingValue('home_page'));
        $site->mcp('create_page', ['title' => 'Start', 'slug' => 'start', 'language' => 'de', 'translation_of' => $home, 'content' => '<p>Start.</p>', 'visible' => true]);
        $site->exec("INSERT INTO tl_categories (name, slug, description, language) VALUES ('Listed', 'listed', '', '')");
        $category = (int) $site->value("SELECT category_id FROM tl_categories WHERE slug = 'listed'");
        foreach (range(1, 5) as $n) {
            $site->exec("INSERT INTO tl_news (slug, title, intro, text, category_id, published_at, announced_at, visible, language) VALUES (?, ?, '', '<p>Text.</p>', ?, ?, '2026-01-01 10:00:00', TRUE, '')",
                ['post-' . $n, 'Post ' . $n, $category, '2026-01-0' . $n . ' 10:00:00']);
        }
        $site->runTasks(); // the background jobs a visit would start (they clear the cache) are not due later

        $this->assertNotSame([], $this->hreflang($this->visit('/plain')), 'the page has a counterpart in the other language');
    }

    /** @return iterable<string, array{string}> */
    public static function pagesWithoutAList(): iterable
    {
        yield 'a page' => ['/plain'];
        yield 'the home page' => ['/'];
        yield 'a news item' => ['/news/post-1'];
    }

    #[Depends('testSetUp')]
    #[\PHPUnit\Framework\Attributes\DataProvider('pagesWithoutAList')]
    public function testAPageWithoutAListIsOnePageWhateverTheNumber(string $path): void
    {
        $this->site()->clearPageCache();
        $plain = $this->visit($path);
        foreach (['7', '1000', '-3', '-4', '0', '1'] as $number) {
            $response = $this->visit($path . '?page=' . $number);
            $this->assertSame($this->canonical($plain), $this->canonical($response), "canonical of page=$number");
            $this->assertSame($this->hreflang($plain), $this->hreflang($response), "hreflang of page=$number");
            $this->assertSame($plain->body, $response->body, "page=$number is the page itself");
        }
        $this->assertCount(1, $this->files(), 'one file for all of them');

        // the numbered request first: it stores the page, and what it stored carries no number
        $this->site()->clearPageCache();
        $first = $this->visit($path . '?page=7');
        $this->assertFalse($this->cached($first));
        $this->assertSame($plain->body, $first->body, 'built for a numbered address, the page is the same');
        $this->assertTrue($this->cached($this->visit($path)), 'the plain address is served from it');
        $this->assertTrue($this->cached($this->visit($path . '?page=1234')), 'and so is a number never seen before');

        $this->site()->clearPageCache();
        $this->visit($path);
        $this->assertTrue($this->cached($this->visit($path . '?page=5555')), 'plain first: a number never seen before comes from the cache');
        $this->assertCount(1, $this->files());
    }

    /** @return iterable<string, array{string}> */
    public static function lists(): iterable
    {
        yield 'all news' => ['/news'];
        yield 'a category' => ['/news/category/listed'];
    }

    #[Depends('testSetUp')]
    #[\PHPUnit\Framework\Attributes\DataProvider('lists')]
    public function testThePagesOfANewsListStayApart(string $path): void
    {
        $this->site()->clearPageCache();
        $first = $this->visit($path);
        $second = $this->visit($path . '?page=2');
        $this->assertFalse($this->cached($second), 'page 1 in the cache is never served as page 2');
        $this->assertStringEndsWith($path . '?page=2', $this->canonical($second));
        $this->assertNotSame($first->body, $second->body);
        $again = $this->visit($path . '?page=2');
        $this->assertTrue($this->cached($again));
        $this->assertSame($second->body, $again->body);
        $this->assertStringEndsWith($path, $this->canonical($this->visit($path)));
        $this->assertCount(2, $this->files());

        foreach (['999', '100001', '999999999999999999'] as $number) {
            $this->visit($path . '?page=' . $number, 404);
        }
        $this->assertCount(2, $this->files(), 'a number behind the last page stores nothing');
        $this->assertTrue($this->cached($this->visit($path . '?page=-3')), 'below 1 is page 1');
        $this->assertCount(2, $this->files());
    }

    #[Depends('testSetUp')]
    public function testACollectionListPagesByItsOwnParameter(): void
    {
        $site = $this->site();
        $this->adminPost('/admin.php?module=collections&action=save', ['collection_id' => 0, 'name' => 'Team', 'detail' => 1, 'fields' => [['label' => 'Role', 'type' => 'text']]], '/admin.php?module=collections');
        foreach (['Anna', 'Berta'] as $name) {
            $site->mcp('save_collection_item', ['collection' => 'team', 'name' => $name, 'visible' => true]);
        }
        $site->mcp('create_page', ['title' => 'People', 'slug' => 'people', 'content' => '<p>.</p>', 'visible' => true]);
        $id = $site->publicId('pages', (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'people'"));
        $site->mcp('save_build', ['id' => $id, 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [
            ['id' => 'vyp1', 'type' => 'collection_list', 'content' => ['collection' => 'team', 'count' => 1, 'sort' => 'name', 'pagination' => true],
                'children' => [['type' => 'heading', 'tag' => 'h3', 'content' => ['text' => '{{name}}']]]],
        ]]]]]);
        $site->clearPageCache();

        $plain = $this->visit('/people');
        $this->assertStringContainsString('href="/people?s-vyp1=2"', $plain->body);
        $this->assertStringContainsString('<h3>Anna</h3>', $plain->body);
        $this->assertStringContainsString('<h3>Berta</h3>', $this->visit('/people?s-vyp1=2')->body);
        $this->assertStringContainsString('<h3>Anna</h3>', $this->visit('/people?page=2')->body);
        $this->assertCount(1, $this->files());
    }

    #[Depends('testSetUp')]
    public function testAFileStoredWithoutTheNewHeaderIsNotServedForANumber(): void
    {
        $this->site()->clearPageCache();
        $this->visit('/plain');
        [$file] = $this->files();
        file_put_contents($file, preg_replace('/^.*\n/', '{"news_id":null}' . "\n", (string) file_get_contents($file), 1));

        $this->assertTrue($this->cached($this->visit('/plain')), 'the old file still serves its own address');
        $this->assertFalse($this->cached($this->visit('/plain?page=3')), 'whether it reads the number is unknown');
    }
}
