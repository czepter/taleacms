<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Context;
use Talea\Builder\Elements\News as NewsElement;
use Talea\Core\App;
use Talea\Core\Images;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Core\View;
use Talea\Front\Kernel;
use Talea\Front\NewsRepository;
use Talea\Front\Seo;
use Talea\Tests\Support\DatabaseTestCase;
use Talea\Tests\Support\SharedMediaFolder;

#[Group('integration')]
final class NewsListSrcsetTest extends DatabaseTestCase
{
    use SharedMediaFolder;

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, mixed> */
    private array $savedGet = [];

    /** @var array<string, mixed> */
    private array $savedPost = [];

    /** @var array<string, mixed> */
    private array $savedCookie = [];

    /** @var list<array{0: string, 1: string}> */
    private array $createdImages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedPost = $_POST;
        $this->savedCookie = $_COOKIE;
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];

        $settings = new Settings($this->db());
        $settings->set('site_url', 'http://localhost');
        $settings->set('site_name', 'Test Site');
        $settings->set('page_cache', '0');
        $settings->set('secret_key', bin2hex(random_bytes(32)));
        Language::setSite($settings, Language::defaults($settings));
    }

    protected function tearDown(): void
    {
        foreach ($this->createdImages as [$image, $thumb]) {
            Images::delete($image, $thumb);
        }
        $this->createdImages = [];
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        $_COOKIE = $this->savedCookie;
        parent::tearDown();
    }

    private function makeApp(string $uri, string $scriptName = '/index.php'): App
    {
        $_GET = [];
        $_POST = [];
        $_COOKIE = [];
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'localhost',
            'SCRIPT_NAME' => $scriptName,
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'Mozilla/5.0',
        ];
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return $app;
    }

    /** @return array{image_path: string, thumb_path: string} */
    private function createTestImage(string $name): array
    {
        @mkdir(TALEA_ROOT . '/media/' . date('Y/m'), 0775, true);
        $tmp = tempnam(sys_get_temp_dir(), 'news-int');
        $canvas = imagecreatetruecolor(1600, 1000);
        imagejpeg($canvas, $tmp, 85);
        try {
            $saved = Images::saveFile($tmp, $name);
        } finally {
            @unlink($tmp);
        }
        $this->createdImages[] = [$saved['image_path'], $saved['thumb_path']];

        return $saved;
    }

    /** @return array<string, string> */
    private function srcsetCache(): array
    {
        $vars = (new \ReflectionMethod(Images::class, 'srcset'))->getStaticVariables();

        return is_array($vars['cache'] ?? null) ? $vars['cache'] : [];
    }

    public function testPublicNewsListsAndBuilderNewsElementEmitSrcset(): void
    {
        $db = $this->db();
        $cover = $this->createTestImage('public-list-cover.jpg');
        $inline = $this->createTestImage('public-list-inline.jpg');

        $catId = $db->insert('categories', ['name' => 'Releases', 'slug' => 'releases', 'description' => '', 'language' => '']);
        $tagId = $db->insert('tags', ['name' => 'Speed', 'slug' => 'speed', 'description' => '']);
        $newsId = $db->insert('news', [
            'slug' => 'faster-images',
            'title' => 'Faster Images',
            'intro' => '<p>Intro with <img src="/' . $inline['image_path'] . '" alt="inline"> text.</p>',
            'text' => '<p>Full body text.</p>',
            'image' => $cover['image_path'],
            'category_id' => $catId,
            'published_at' => '2026-01-10 10:00:00',
            'visible' => true,
            'language' => '',
        ]);
        $db->insert('news_tags', ['news_id' => $newsId, 'tag_id' => $tagId]);

        // Builder News element with images=false: zero Images::srcset() calls
        $app = $this->makeApp('/');
        $ctx = new Context($app);
        $noImgHtml = NewsElement::render(['content' => ['heading' => '', 'count' => 3, 'category' => '', 'images' => false]], '', '', $ctx);
        $this->assertStringContainsString('Faster Images', $noImgHtml);
        $this->assertStringNotContainsString('<img', $noImgHtml);
        $cache = $this->srcsetCache();
        $this->assertArrayNotHasKey($cover['image_path'] . '|', $cache, 'text-only News element skips cover srcset');
        $this->assertArrayNotHasKey($inline['image_path'] . '|', $cache, 'text-only News element skips inline srcset');

        // Builder News element with images=true: emits srcset + sizes for cover, skips inline intro image
        $withImgHtml = NewsElement::render(['content' => ['heading' => '', 'count' => 3, 'category' => 'releases', 'images' => true]], '', '', $ctx);
        $this->assertStringContainsString('src="/' . $cover['image_path'] . '"', $withImgHtml);
        $this->assertStringContainsString('srcset="/' . $cover['thumb_path'] . ' 640w', $withImgHtml);
        $this->assertStringContainsString('sizes="auto, (max-width: 700px) 100vw, 400px"', $withImgHtml);
        $cache = $this->srcsetCache();
        $this->assertArrayHasKey($cover['image_path'] . '|', $cache, 'card cover computed srcset');
        $this->assertArrayNotHasKey($inline['image_path'] . '|', $cache, 'Builder News element skips inline intro srcset');

        // Public /news, /news/category/releases, /news/tag/speed all emit srcset on the card image
        foreach (['/news', '/news/category/releases', '/news/tag/speed'] as $path) {
            $res = (new Kernel($this->makeApp($path)))->handle();
            $this->assertSame(200, $res->status, $path);
            $this->assertStringContainsString('srcset="/' . $cover['thumb_path'] . ' 640w', $res->body, $path . ' emits card srcset');
            $this->assertStringContainsString('sizes="auto, (max-width: 700px) 100vw, 400px"', $res->body, $path . ' emits card sizes');
        }
    }

    public function testRssAndJsonFeedSkipSrcsetAndKeepSubfolderImageUrlIdentical(): void
    {
        $db = $this->db();
        $cover = $this->createTestImage('feed-only-cover.jpg');

        $catId = $db->insert('categories', ['name' => 'Announcements', 'slug' => 'announcements', 'description' => '', 'language' => '']);
        $db->insert('news', [
            'slug' => 'feed-post',
            'title' => 'Feed Post',
            'intro' => '<p>Feed summary paragraph.</p>',
            'text' => '<p>Feed body paragraph.</p>',
            'image' => $cover['image_path'],
            'category_id' => $catId,
            'published_at' => '2026-02-01 12:00:00',
            'visible' => true,
            'language' => '',
        ]);

        // Subfolder install (/web) verifies $this->base normalization is preserved for feeds
        $rssApp = $this->makeApp('/web/rss.xml', '/web/index.php');
        $rssRes = (new Kernel($rssApp))->handle();
        $this->assertSame(200, $rssRes->status);

        $jsonApp = $this->makeApp('/web/feed.json', '/web/index.php');
        $jsonRes = (new Kernel($jsonApp))->handle();
        $this->assertSame(200, $jsonRes->status);

        // Neither feed called Images::srcset()
        $cache = $this->srcsetCache();
        $this->assertArrayNotHasKey($cover['image_path'] . '|/web', $cache, 'RSS and JSON feeds perform 0 Images::srcset() calls');

        // JSON feed preserves subfolder base path in absolute image URL
        $decoded = json_decode($jsonRes->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('http://localhost/web/' . $cover['image_path'], $decoded['items'][0]['image']);

        // Byte-for-byte identical to preparing items with withSrcset: true
        $repo = new NewsRepository($db, $jsonApp->settings(), $jsonApp->request->basePath());
        $expectedRss = (new View([TALEA_SYSTEM . '/views/front']))->render('rss', [
            'web' => $rssApp->settings(),
            'news' => $repo->listPublished(1, 20, withSrcset: true)[0],
            'url' => $rssApp->request->origin() . $rssApp->url(''),
        ]);
        $expectedJson = (string) json_encode((new Seo($jsonApp))->jsonFeed($repo->listPublished(1, 20, true, withSrcset: true)[0]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertSame($expectedRss, $rssRes->body, 'RSS output is byte-for-byte identical');
        $this->assertSame($expectedJson, $jsonRes->body, 'JSON feed output is byte-for-byte identical');
    }
}
