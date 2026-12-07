<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\ImageDownloader;
use Talea\Core\MigrationReport;
use Talea\Core\Request;
use Talea\Tests\Support\DatabaseTestCase;

/** Where an old address leads on this site when it is a news item, the news list, a category or a tag page. */
#[CoversClass(MigrationReport::class)]
final class MigrationReportNewsTest extends DatabaseTestCase
{
    private function report(bool $news = true): MigrationReport
    {
        $this->db()->run("DELETE FROM {settings} WHERE name = 'extensions'");
        $this->db()->insert('settings', ['name' => 'extensions', 'value' => $news ? 'news,redirects' : 'redirects']);

        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db()); // the test's own connection: its transaction holds the rows

        return new MigrationReport($app, new ImageDownloader('https://old.example'));
    }

    private function item(string $slug, string $text, string $image = ''): void
    {
        $category = (int) ($this->db()->value('SELECT category_id FROM {categories} ORDER BY category_id LIMIT 1') ?? $this->db()->insert('categories', ['name' => 'Updates', 'slug' => 'updates', 'description' => '', 'language' => '']));
        $now = date('Y-m-d H:i:s');
        $this->db()->insert('news', ['slug' => $slug, 'title' => 'Post', 'intro' => '', 'seo_title' => '', 'image' => $image, 'text' => $text, 'category_id' => $category, 'language' => '',
            'author_id' => null, 'published_at' => $now, 'visible' => 1, 'edited_at' => $now, 'announced_at' => $now]);
    }

    public function testTheLeadImageOfANewsItemCounts(): void
    {
        $this->item('with-lead', '<p>Text</p><img src="/media/a.jpg" alt="">', 'media/2026/12/lead.jpg');
        $this->item('lead-in-text', '<p>Text</p><img src="/media/2026/12/lead2.jpg" alt="">', 'media/2026/12/lead2.jpg');
        $this->item('no-lead', '<p>Text</p>');
        $report = $this->report();
        $this->assertSame([2, 1, 0], [$report->resolve('news/with-lead')['images'], $report->resolve('news/lead-in-text')['images'], $report->resolve('news/no-lead')['images']],
            'the lead image beside the text is one more picture; one that is also in the text is counted once');
    }

    public function testTheNewsListACategoryAndATagPageAreFound(): void
    {
        $this->item('x', '<p>Text</p>');
        $this->db()->insert('tags', ['name' => 'Summer', 'slug' => 'summer']);
        $report = $this->report();
        $found = fn (string $path): array => [$report->resolve($path)['status'], $report->resolve($path)['type'], $report->resolve($path)['title']];
        $this->assertSame(['ok', 'news_list', 'News'], $found('news'));
        $this->assertSame(['ok', 'news_list', 'Updates'], $found('news/category/updates'));
        $this->assertSame(['ok', 'news_list', 'Summer'], $found('news/tag/summer'));
        $this->assertSame('missing', $report->resolve('news/tag/winter')['status'], 'a tag that does not exist is no page');
        $this->assertSame('missing', $report->resolve('news/category/nothing')['status']);
    }

    public function testAnOldBlogAddressThatRedirectsToTheListIsNoLongerMissing(): void
    {
        $this->db()->insert('redirects', ['from_path' => 'blog', 'to_path' => 'news', 'match_type' => 'exact', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db()->insert('redirects', ['from_path' => 'tag/summer', 'to_path' => 'news/tag/summer', 'match_type' => 'exact', 'active' => 1, 'created_at' => date('Y-m-d H:i:s')]);
        $this->db()->insert('tags', ['name' => 'Summer', 'slug' => 'summer']);
        $report = $this->report();
        $this->assertSame(['redirect', 'redirect'], [$report->resolve('blog')['status'], $report->resolve('tag/summer')['status']]);
    }

    public function testWithNewsOffTheListIsMissing(): void
    {
        $this->assertSame('missing', $this->report(false)->resolve('news')['status']);
    }
}
