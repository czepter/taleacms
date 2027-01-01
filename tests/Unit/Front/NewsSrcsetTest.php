<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Front;

use PHPUnit\Framework\TestCase;
use Talea\Core\Db;
use Talea\Core\Images;
use Talea\Core\Settings;
use Talea\Core\View;
use Talea\Front\NewsRepository;
use Talea\Tests\Support\SharedMediaFolder;

final class NewsSrcsetTest extends TestCase
{
    use SharedMediaFolder;

    /** @var list<array{0: string, 1: string}> */
    private array $createdImages = [];

    protected function tearDown(): void
    {
        foreach ($this->createdImages as [$image, $thumb]) {
            Images::delete($image, $thumb);
        }
        $this->createdImages = [];
        parent::tearDown();
    }

    /** @return array{image_path: string, thumb_path: string} */
    private function createTestImage(string $name): array
    {
        @mkdir(TALEA_ROOT . '/media/' . date('Y/m'), 0775, true);
        $tmp = tempnam(sys_get_temp_dir(), 'news-srcset');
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

    private function makeRepository(string $base = ''): NewsRepository
    {
        $db = (new \ReflectionClass(Db::class))->newInstanceWithoutConstructor();
        $settings = (new \ReflectionClass(Settings::class))->newInstanceWithoutConstructor();

        return new NewsRepository($db, $settings, $base);
    }

    /** @return array<string, string> */
    private function srcsetCache(): array
    {
        $vars = (new \ReflectionMethod(Images::class, 'srcset'))->getStaticVariables();

        return is_array($vars['cache'] ?? null) ? $vars['cache'] : [];
    }

    public function testPrepareWithSrcsetFalseNormalizesBasePathAndSkipsDiskLookups(): void
    {
        $cover = $this->createTestImage('feed-cover.jpg');
        $inline = $this->createTestImage('feed-inline.jpg');
        $repo = $this->makeRepository('/web');

        $raw = [
            'image' => $cover['image_path'],
            'intro' => '<p>Intro <img src="/web/' . $inline['image_path'] . '" alt="a"></p>',
            'text' => '<p>Body <img src="/web/' . $inline['image_path'] . '" alt="b"></p>',
        ];

        $prepared = $repo->prepare($raw, withSrcset: false);

        $this->assertSame('/web/' . $cover['image_path'], $prepared['image'], 'subfolder base path is still prepended');
        $this->assertSame('', $prepared['image_srcset']);
        $this->assertSame($raw['intro'], $prepared['intro']);
        $this->assertSame($raw['text'], $prepared['text']);

        $cache = $this->srcsetCache();
        $this->assertArrayNotHasKey($cover['image_path'] . '|/web', $cache, 'cover image did not trigger Images::srcset()');
        $this->assertArrayNotHasKey($inline['image_path'] . '|/web', $cache, 'inline image did not trigger Images::srcset()');
    }

    public function testPrepareWithInlineSrcsetFalseComputesCoverOnly(): void
    {
        $cover = $this->createTestImage('card-cover.jpg');
        $inline = $this->createTestImage('card-inline.jpg');
        $repo = $this->makeRepository('/web');

        $raw = [
            'image' => $cover['image_path'],
            'intro' => '<p>Intro <img src="/web/' . $inline['image_path'] . '" alt="a"></p>',
            'text' => '<p>Body <img src="/web/' . $inline['image_path'] . '" alt="b"></p>',
        ];

        $prepared = $repo->prepare($raw, withSrcset: true, withInlineSrcset: false);

        $this->assertSame('/web/' . $cover['image_path'], $prepared['image']);
        $this->assertStringContainsString('/web/' . $cover['thumb_path'] . ' 640w', $prepared['image_srcset']);
        $this->assertStringContainsString('/web/' . $cover['image_path'] . ' 1600w', $prepared['image_srcset']);
        $this->assertStringNotContainsString('srcset=', $prepared['intro']);
        $this->assertStringNotContainsString('srcset=', $prepared['text']);

        $cache = $this->srcsetCache();
        $this->assertArrayHasKey($cover['image_path'] . '|/web', $cache, 'cover image computed srcset');
        $this->assertArrayNotHasKey($inline['image_path'] . '|/web', $cache, 'inline image skipped Images::srcset()');
    }

    public function testFrontListViewEmitsImageSrcset(): void
    {
        $cover = $this->createTestImage('list-view-cover.jpg');
        $repo = $this->makeRepository('');
        $prepared = $repo->prepare([
            'slug' => 'autumn-release',
            'title' => 'Autumn release',
            'intro' => '<p>Summary text.</p>',
            'text' => '',
            'image' => $cover['image_path'],
            'published_at' => '2026-09-15 10:00:00',
            'category_slug' => 'updates',
            'category_name' => 'Updates',
        ]);

        $html = (new View([TALEA_SYSTEM . '/views/front']))->render('list', [
            'heading' => 'News',
            'description' => '',
            'news' => [$prepared],
            'total' => 1,
            'page' => 1,
            'pagesCount' => 1,
            'pageUrl' => static fn (int $p): string => '/news?page=' . $p,
            'url' => static fn (string $path): string => '/' . ltrim($path, '/'),
        ]);

        $this->assertStringContainsString('src="/' . $cover['image_path'] . '"', $html);
        $this->assertStringContainsString('srcset="' . $prepared['image_srcset'] . '"', $html);
        $this->assertStringContainsString('sizes="auto, (max-width: 700px) 100vw, 400px"', $html);
    }
}
