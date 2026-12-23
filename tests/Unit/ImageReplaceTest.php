<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Core\Images;
use Talea\Core\MediaFolder;
use Talea\Core\MediaStaging;

/**
 * Media has no trash: replacing or shrinking an image either puts every new file in place or leaves every old one as it was.
 * Every test works in the media folder of an owner of its own: exports and imports of tests that run at the same time read the
 * whole folder of owner 1 and would copy the images.
 */
final class ImageReplaceTest extends TestCase
{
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

    /** PHP code that a child process runs before its call: the site's classes and the owner of this test. */
    private function boot(): string
    {
        return 'require ' . var_export(TALEA_ROOT . '/system/bootstrap.php', true) . '; Talea\Core\MediaFolder::useOwner(' . var_export(MediaFolder::owner(), true) . ');';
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

    /** @return array<string, array{string}> */
    public static function cutOff(): array
    {
        return ['jpg' => ['jpg'], 'gif' => ['gif']];
    }

    /** GD decodes a cut off JPEG or GIF with the rest grey or black: it must not take the place of the original */
    #[DataProvider('cutOff')]
    public function testACutOffImageChangesNothing(string $type): void
    {
        $path = $this->existing('jpg');
        $before = $this->snapshot();
        $whole = (string) file_get_contents($this->source($type, 1400, 900, noise: true));
        $cut = $this->work . '/cut.' . $type;
        foreach ([intdiv(strlen($whole), 3), (int) (strlen($whole) * 0.99), strlen($whole) - ($type === 'jpg' ? 2 : 1)] as $length) {
            file_put_contents($cut, substr($whole, 0, $length));
            $this->assertRefused(fn () => Images::replace($path, $cut));
            $this->assertSame($before, $this->snapshot(), "$type cut to $length bytes");
        }

        file_put_contents($cut, $whole . str_repeat("\0", 100)); // bytes after the end are no damage
        $this->assertSame(1400, Images::replace($path, $cut)['image_width']);
    }

    /** some phones write an odd scan header: GD decodes the photo in full and only warns, so it is as good as any other */
    public function testAWholePhotoWithAnOddHeaderIsAccepted(): void
    {
        $path = $this->existing('jpg');
        $jpeg = (string) file_get_contents($this->source('jpg', 1400, 900, noise: true));
        $scan = (int) strpos($jpeg, "\xFF\xDA");
        $jpeg[$scan + 5 + 2 * ord($jpeg[$scan + 4]) + 1] = "\0"; // the end of the spectral selection, 63 in a baseline JPEG
        $exif = "Exif\0\0" . file_get_contents($this->source('jpg', 160, 100)); // a preview inside, with an end marker of its own
        $jpeg = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
        $odd = $this->work . '/odd.jpg';

        file_put_contents($odd, substr($jpeg, 0, -500));
        $this->assertRefused(fn () => Images::replace($path, $odd));
        file_put_contents($odd, $jpeg);
        $this->assertSame(1400, Images::replace($path, $odd)['image_width']);
    }

    /** an import from cron has no time limit and must not get one from the images it saves */
    public function testSavingAnImageSetsNoTimeLimitWhereThereIsNone(): void
    {
        $path = $this->existing('jpg');
        $code = $this->boot()
            . 'Talea\Core\Images::shrinkFile(' . var_export($path, true) . '); echo ini_get("max_execution_time");';
        $this->assertSame('0', shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code)));
        $this->assertSame('90', shell_exec(escapeshellarg(PHP_BINARY) . ' -d max_execution_time=90 -d disable_functions=link,set_time_limit -r ' . escapeshellarg('ini_set("max_execution_time", "90");' . $code)), 'also where the server has switched these functions off');
    }

    /** shrinking waits while another replace or shrink holds the lock, so it cannot write an image it read before over a newer one */
    public function testReplacingAndShrinkingWaitForEachOther(): void
    {
        $path = $this->existing('jpg', 3000, 1500);
        $before = $this->snapshot();
        $lock = fopen(TALEA_ROOT . '/storage/images.lock', 'c');
        flock($lock, LOCK_EX);
        $code = $this->boot()
            . 'Talea\Core\Images::shrinkFile(' . var_export($path, true) . '); echo "saved";';
        $child = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w']], $pipes);
        usleep(1_500_000);
        $this->assertTrue(proc_get_status($child)['running'], 'it waits');
        $this->assertSame($before, $this->snapshot());

        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertSame('saved', stream_get_contents($pipes[1]));
        proc_close($child);
    }

    /** the files put back are the old files themselves, not fresh copies with other permissions and times */
    public function testARestoredFileKeepsItsPermissionsAndTime(): void
    {
        $path = $this->existing('jpg');
        foreach (glob(TALEA_ROOT . '/' . $this->stem($path) . '*') ?: [] as $file) {
            chmod($file, 0664);
            touch($file, 1_000_000_000);
        }
        $blocked = TALEA_ROOT . '/' . $path . '.webp'; // one of the last to be swapped
        unlink($blocked);
        mkdir($blocked);
        file_put_contents($blocked . '/block', 'x');

        $this->assertRefused(fn () => Images::replace($path, $this->source('png', 1500, 900)));

        clearstatcache();
        foreach (array_filter(glob(TALEA_ROOT . '/' . $this->stem($path) . '*') ?: [], is_file(...)) as $file) {
            $this->assertSame([0664, 1_000_000_000], [fileperms($file) & 0777, filemtime($file)], basename($file));
        }
    }

    /** tall images and rotated phone photos come close to the memory limit of the image (docker/php.ini) */
    public function testLargeImagesFitIntoTheMemoryLimit(): void
    {
        $tall = $this->existing('jpg', 2560, 7680);
        $photo = $this->work . '/photo.jpg';
        imagejpeg(imagecreatetruecolor(6600, 4400), $photo);
        $jpeg = (string) file_get_contents($photo); // the camera turned: Orientation 6 in EXIF
        $exif = "Exif\0\0II*\0" . pack('Vv', 8, 1) . pack('vvVV', 0x0112, 3, 1, 6) . pack('V', 0);
        file_put_contents($photo, substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));
        $png = $this->source('png', 2560, 7680);

        foreach ([
            'replace by PNG' => 'Talea\Core\Images::replace(' . var_export($tall, true) . ', ' . var_export($png, true) . ');',
            'replace by JPG' => 'Talea\Core\Images::replace(' . var_export($tall, true) . ', ' . var_export(TALEA_ROOT . '/' . $tall, true) . ');',
            'shrink' => 'Talea\Core\Images::shrinkFile(' . var_export($tall, true) . ');',
            'rotated upload' => 'Talea\Core\Images::saveFile(' . var_export($photo, true) . ", 'photo.jpg', true);",
        ] as $case => $call) {
            $code = $this->boot() . " $call echo 'saved';";
            $this->assertSame('saved', trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=256M -d display_errors=1 -r ' . escapeshellarg($code) . ' 2>&1')), $case);
        }
    }

    /** WebP holds 16383 px at most; uploads are shrunk below that, so only the writing half can be handed such an image */
    public function testAnImageThatCannotBeEncodedTouchesNoFile(): void
    {
        $path = $this->existing('webp');
        $before = $this->snapshot();
        $write = new \ReflectionMethod(Images::class, 'writeInPlace');

        $this->assertRefused(fn () => @$write->invoke(null, imagecreatetruecolor(17000, 10), $this->stem($path), 'webp'));
        $this->assertSame($before, $this->snapshot());
    }

    /**
     * The disk takes only a part of a file: a child process whose files may not grow over the limit, with the signal of the limit
     * ignored, so the write comes back short.
     */
    #[DataProvider('formats')]
    public function testAShortWriteChangesNothing(string $extension): void
    {
        $path = $this->existing($extension, noise: true);
        $new = $this->source('jpg', 1400, 900, noise: true);
        $before = $this->snapshot();

        $this->assertSame('refused', $this->limited('Talea\Core\Images::replace(' . var_export($path, true) . ', ' . var_export($new, true) . ');'), 'replace');
        $this->assertSame($before, $this->snapshot(), 'replace');
        $this->assertSame('refused', $this->limited('Talea\Core\Images::shrinkFile(' . var_export($path, true) . ');'), 'shrinkFile');
        $this->assertSame($before, $this->snapshot(), 'shrinkFile');
    }

    public function testAShortWriteOfAnUploadLeavesNothing(): void
    {
        $folder = MediaStaging::root(true) . '/' . MediaFolder::dir() . '/' . date('Y/m');
        foreach (['jpg', 'gif'] as $extension) {
            $source = $this->source($extension, 1400, 900, noise: true);
            $this->assertSame('refused', $this->limited('Talea\Core\Images::saveFile(' . var_export($source, true) . ", 'short.$extension', true);"), $extension);
            $this->assertSame([], glob("$folder/*"), $extension);
        }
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

    public function testAPaletteImageGoesIntoWebp(): void
    {
        foreach (['png', 'gif'] as $type) {
            $path = $this->existing('webp');
            $palette = imagecreate(800, 600);
            imagecolorallocate($palette, 20, 160, 60);
            $source = $this->work . '/palette.' . $type;
            $type === 'png' ? imagepng($palette, $source) : imagegif($palette, $source);

            $new = Images::replace($path, $source);

            $this->assertSame([800, 600], [$new['image_width'], $new['image_height']], $type);
            $this->assertSame([800, 600], array_slice((array) getimagesize(TALEA_ROOT . '/' . $path), 0, 2), $type);
            $this->assertNoLeftovers();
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

    /** a PNG may mark one colour as transparent instead of having an alpha channel */
    public function testAColourMarkedAsTransparentBecomesWhiteInJpg(): void
    {
        $path = $this->existing('jpg');
        $image = imagecreatetruecolor(1000, 600);
        $key = imagecolorallocate($image, 1, 2, 3);
        imagefill($image, 0, 0, $key);
        imagefilledrectangle($image, 0, 0, 100, 200, imagecolorallocate($image, 220, 0, 0));
        imagecolortransparent($image, $key);
        imagepng($image, $this->work . '/key.png');

        Images::replace($path, $this->work . '/key.png');

        $new = imagecreatefromjpeg(TALEA_ROOT . '/' . $path);
        $green = static fn (int $x, int $y): bool => ((imagecolorat($new, $x, $y) >> 8) & 0xFF) > 240;
        $this->assertSame([false, true, true, true], [$green(50, 50), $green(500, 50), $green(50, 300), $green(500, 590)], 'the shape once, white elsewhere');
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
    private function existing(string $extension, int $width = 1600, int $height = 1000, bool $noise = false): string
    {
        $base = $this->folder . '/replace-' . bin2hex(random_bytes(3));
        $image = $this->picture($width, $height, $noise);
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

    private function source(string $extension, int $width, int $height, bool $noise = false): string
    {
        $file = $this->work . '/source-' . bin2hex(random_bytes(3)) . '.' . $extension;
        $image = $this->picture($width, $height, $noise);
        match ($extension) {
            'jpg' => imagejpeg($image, $file),
            'png' => imagepng($image, $file),
            'gif' => imagegif($image, $file),
        };

        return $file;
    }

    /** noise does not compress: every encoded file is far over the limit of limited() */
    private function picture(int $width, int $height, bool $noise): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
        if ($noise) {
            mt_srand(7);
            for ($x = 0; $x < $width; $x += 2) {
                for ($y = 0; $y < $height; $y += 2) {
                    imagefilledrectangle($image, $x, $y, $x + 1, $y + 1, mt_rand(0, 0xFFFFFF));
                }
            }
        }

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

    /** Runs the call in a child whose files may have at most 100 blocks (50 or 100 kB, by the shell). */
    private function limited(string $call): string
    {
        $code = $this->boot()
            . 'try { ' . $call . ' echo "saved"; } catch (RuntimeException $e) { echo "refused"; }';

        return trim((string) shell_exec("trap '' XFSZ; ulimit -f 100; exec " . escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -r ' . escapeshellarg($code) . ' 2>/dev/null'));
    }
}
