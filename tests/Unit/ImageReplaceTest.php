<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Core\Images;
use Talea\Core\MediaFolder;
use Talea\Core\MediaStaging;
use Talea\Tests\Support\SharedMediaFolder;

/**
 * Media has no trash: replacing or shrinking an image either puts every new file in place or leaves every old one as it was.
 * Every test works in the media folder of an owner of its own: exports and imports of tests that run at the same time read the
 * whole folder of owner 1 and would copy the images.
 */
final class ImageReplaceTest extends TestCase
{
    use SharedMediaFolder;

    private string $folder;

    private string $work;

    protected function setUp(): void
    {
        MediaFolder::useOwner('00000000-0000-4000-8000-' . bin2hex(random_bytes(6)));
        $this->folder = MediaFolder::dir() . '/2001/07';
        mkdir(TALEA_ROOT . '/' . $this->folder, 0775, true);
        $this->work = sys_get_temp_dir() . '/talea-replace-' . bin2hex(random_bytes(4));
        mkdir($this->work);
    }

    protected function tearDown(): void
    {
        foreach ([TALEA_ROOT . '/' . MediaFolder::dir(), MediaStaging::root(true) . '/' . MediaFolder::dir(), $this->work] as $folder) {
            $this->remove($folder);
        }
        MediaFolder::useOwner('');
    }

    private function remove(string $folder): void
    {
        foreach (array_diff(is_dir($folder) ? (array) scandir($folder) : [], ['.', '..']) as $name) {
            is_dir("$folder/$name") ? $this->remove("$folder/$name") : unlink("$folder/$name");
        }
        if (is_dir($folder)) {
            rmdir($folder);
        }
    }

    /** @return array<string, array{string}> */
    public static function formats(): array
    {
        return ['jpg' => ['jpg'], 'png' => ['png'], 'webp' => ['webp']];
    }

    #[DataProvider('formats')]
    public function testReplaceWritesTheNewImageAndRemovesStaleVariants(string $extension): void
    {
        $path = $this->existing($extension);
        $this->assertFileExists(TALEA_ROOT . '/' . $this->stem($path) . '-1200.' . $extension);

        $new = Images::replace($path, $this->source('png', 800, 500));

        $this->assertSame([800, 500, 640, 400], [$new['image_width'], $new['image_height'], $new['thumb_width'], $new['thumb_height']]);
        $this->assertSame([800, 500], array_slice((array) getimagesize(TALEA_ROOT . '/' . $path), 0, 2), 'the same address shows the new image');
        $this->assertSame(filesize(TALEA_ROOT . '/' . $path), $new['image_size']);
        $this->assertSame([], glob(TALEA_ROOT . '/' . $this->stem($path) . '-1200*'), 'the old medium variant and its siblings are gone');
        $this->assertNoLeftovers();
    }

    #[DataProvider('formats')]
    public function testShrinkMakesTheImageSmaller(string $extension): void
    {
        $path = $this->existing($extension, 3000, 1500);

        $new = Images::shrinkFile($path);

        $this->assertSame([Images::MAX_SIDE, 1280], [$new['image_width'], $new['image_height']]);
        $this->assertSame([Images::MAX_SIDE, 1280], array_slice((array) getimagesize(TALEA_ROOT . '/' . $path), 0, 2));
        $this->assertNoLeftovers();
    }

    public function testADamagedFileChangesNothing(): void
    {
        $path = $this->existing('jpg');
        $before = $this->snapshot();
        $broken = $this->work . '/broken.png';
        file_put_contents($broken, "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NNCCCCC', 10, 10, 8, 2, 0, 0, 0) . 'garbage');

        $this->assertRefused(fn () => Images::replace($path, $broken));
        $this->assertSame($before, $this->snapshot());

        file_put_contents(TALEA_ROOT . '/' . $path, 'not an image any more');
        $before = $this->snapshot();
        $this->assertRefused(fn () => Images::shrinkFile($path));
        $this->assertSame($before, $this->snapshot());
    }

    /**
     * A directory sits where a new file should go: the variants already swapped are put back. The images are small: Xdebug keeps
     * the arguments of a thrown exception, the decoded image among them, and the suite runs in one process.
     */
    public function testARenameFailingHalfwayRestoresTheOldFiles(): void
    {
        foreach (['replace', 'shrinkFile'] as $method) {
            foreach (['-nahled.jpg', '.jpg.webp'] as $blocked) {
                $path = $this->existing('jpg');
                $target = TALEA_ROOT . '/' . $this->stem($path) . $blocked;
                unlink($target);
                mkdir($target);
                file_put_contents($target . '/block', 'x');
                unlink(TALEA_ROOT . '/' . $this->stem($path) . '-1200.jpg.webp'); // a file that did not exist before must not exist after
                $before = $this->snapshot();

                $this->assertRefused(fn () => $method === 'replace' ? Images::replace($path, $this->source('png', 1400, 900)) : Images::shrinkFile($path));
                $this->assertSame($before, $this->snapshot(), "$method, blocked $blocked");
                $this->tearDown();
                $this->setUp();
            }
        }
    }

    public function testATransparentImageGoesIntoJpgOnWhite(): void
    {
        $path = $this->existing('jpg');
        $logo = imagecreatetruecolor(1400, 900);
        imagealphablending($logo, false);
        imagesavealpha($logo, true);
        imagefill($logo, 0, 0, imagecolorallocatealpha($logo, 0, 0, 0, 127));
        imagepng($logo, $this->work . '/logo.png');

        Images::replace($path, $this->work . '/logo.png');

        foreach ([$path, $path . '.webp', $this->stem($path) . '-1200.jpg', $this->stem($path) . '-nahled.jpg', $this->stem($path) . '-nahled.jpg.webp'] as $file) {
            $image = imagecreatefromstring((string) file_get_contents(TALEA_ROOT . '/' . $file));
            $this->assertGreaterThan(240, (imagecolorat($image, 5, 5) >> 8) & 0xFF, "$file: white, not black");
        }
    }

    public function testAnotherOwnersImageIsRefused(): void
    {
        $owner = '00000000-0000-4000-8000-' . bin2hex(random_bytes(6));
        $folder = TALEA_ROOT . "/media/$owner/2001/07";
        mkdir($folder, 0775, true);
        imagejpeg(imagecreatetruecolor(100, 100), "$folder/theirs.jpg");
        $before = hash_file('sha1', "$folder/theirs.jpg");
        try {
            $this->assertRefused(fn () => Images::replace("media/$owner/2001/07/theirs.jpg", $this->source('png', 50, 50)));
            $this->assertRefused(fn () => Images::shrinkFile("media/$owner/2001/07/theirs.jpg"));
            $this->assertSame([$before, ["$folder/theirs.jpg"]], [hash_file('sha1', "$folder/theirs.jpg"), glob("$folder/*")]);
        } finally {
            array_map(unlink(...), glob("$folder/*") ?: []);
            rmdir($folder);
            rmdir(dirname($folder));
            rmdir(dirname($folder, 2));
        }
    }

    /** An image as an upload would have left it: main file, variants and siblings. */
    private function existing(string $extension, int $width = 1600, int $height = 1000): string
    {
        $base = $this->folder . '/replace-' . bin2hex(random_bytes(3));
        $image = $this->picture($width, $height);
        foreach (['' => $image, '-1200' => imagescale($image, 1200), '-nahled' => imagescale($image, 640)] as $size => $variant) {
            $file = TALEA_ROOT . '/' . $base . $size . '.' . $extension;
            match ($extension) {
                'jpg' => imagejpeg($variant, $file, 60),
                'png' => imagepng($variant, $file),
                'webp' => imagewebp($variant, $file, 60),
            };
            file_put_contents($file . '.avif', "old avif $size");
            if ($extension !== 'webp') {
                file_put_contents($file . '.webp', "old webp $size");
            }
        }

        return $base . '.' . $extension;
    }

    private function source(string $extension, int $width, int $height): string
    {
        $file = $this->work . '/source-' . bin2hex(random_bytes(3)) . '.' . $extension;
        $image = $this->picture($width, $height);
        match ($extension) {
            'jpg' => imagejpeg($image, $file),
            'png' => imagepng($image, $file),
            'gif' => imagegif($image, $file),
        };

        return $file;
    }

    private function picture(int $width, int $height): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));

        return $image;
    }

    private function stem(string $path): string
    {
        return substr($path, 0, (int) strrpos($path, '.'));
    }

    /** @return array<string, string> every file of the test folder => its hash */
    private function snapshot(): array
    {
        clearstatcache();
        $files = [];
        foreach (glob(TALEA_ROOT . '/' . $this->folder . '/*') ?: [] as $file) {
            $files[basename($file)] = is_dir($file) ? 'folder' : (string) hash_file('sha1', $file);
        }

        return $files;
    }

    private function assertNoLeftovers(): void
    {
        $this->assertSame([], preg_grep('/-(tmp|old)[0-9a-f]{8}/', array_keys($this->snapshot())), 'no temporary files or copies are left');
    }

    private function assertRefused(\Closure $call): void
    {
        try {
            $call();
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('It must be refused.');
    }
}
