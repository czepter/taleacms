<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Tests\Support\SharedMediaFolder;

final class ImagesTest extends TestCase
{
    use SharedMediaFolder;

    /** image sizes: tall screenshots are measured by width, srcset carries the real widths */
    public function testTallImagesAndSrcset(): void
    {
        $this->assertSame([0.5, 0.5], [\Talea\Core\Images::ratio(4000, 3000, 2000), \Talea\Core\Images::ratio(3000, 4000, 2000)], 'Images::ratio: a landscape and a portrait photo by the longer side');
        $this->assertSame([1.0, 0.72, 6000 / 9000], [\Talea\Core\Images::ratio(1440, 5000, 2000), round(\Talea\Core\Images::ratio(1440, 5000, 1200), 3), \Talea\Core\Images::ratio(1000, 9000, 2000)], 'Images::ratio: a full-page screenshot by width, height at most three times');
        $imageFolder = TALEA_ROOT . '/media/' . date('Y/m');
        @mkdir($imageFolder, 0775, true);
        $imageTmp = tempnam(sys_get_temp_dir(), 'obr');
        $imagePng = imagecreatetruecolor(1440, 5000);
        imagepng($imagePng, $imageTmp);
        $imageSaved = \Talea\Core\Images::saveFile($imageTmp, 'celostrankovy-snimek.png');
        $imageSrcset = \Talea\Core\Images::srcset($imageSaved['image_path'], '');
        $this->assertSame([1440, 5000, true], [$imageSaved['image_width'], $imageSaved['image_height'], (bool) preg_match('/-nahled\.png 553w, .*-1200\.png 1037w, .*\.png 1440w$/', $imageSrcset)], 'Images: a tall image keeps its width, srcset has the real variant widths');
        \Talea\Core\Images::delete($imageSaved['image_path'], $imageSaved['thumb_path']);
        @unlink($imageTmp);
    }

    /** the main image (loads at once, cannot use sizes="auto") is usually full width: a fixed 900 px picked the 1200 px variant for a 1920 px hero */
    public function testMainImageSizesAreFullWidth(): void
    {
        $this->assertSame(2560, \Talea\Core\Images::MAX_SIDE, 'uploads keep up to 2560 px, the same as MediaHygiene::OVERSIZED_WIDTH');
        @mkdir(TALEA_ROOT . '/media/' . date('Y/m'), 0775, true);
        $tmp = tempnam(sys_get_temp_dir(), 'obr');
        imagepng(imagecreatetruecolor(2000, 1000), $tmp);
        $saved = \Talea\Core\Images::saveFile($tmp, 'hero-test.png');
        $app = (new \ReflectionClass(\Talea\Core\App::class))->newInstanceWithoutConstructor();
        $request = new \Talea\Core\Request([], [], ['SCRIPT_NAME' => '/index.php', 'REQUEST_URI' => '/']);
        (function () use ($request): void { $this->request = $request; })->call($app); // the property is readonly: only App itself may set it
        $render = fn (bool $priority): string => \Talea\Builder\Elements\Image::render(['content' => ['src' => $saved['image_path'], 'alt' => '', 'caption' => '', 'link' => '', 'priority' => $priority]], '', '', new \Talea\Builder\Context($app));
        try {
            $this->assertStringContainsString('sizes="100vw" alt="" fetchpriority="high"', $render(true), 'main image: the browser is told it is as wide as the window');
            $this->assertStringContainsString('sizes="auto, (max-width: 900px) 100vw, 900px"', $render(false), 'a lazy image keeps auto');
        } finally {
            \Talea\Core\Images::delete($saved['image_path'], $saved['thumb_path']);
            @unlink($tmp);
        }
    }

    /** a variant the server will not remove keeps the main file too: the Media entry stays and its image still shows (no broken entry) */
    public function testTheMainImageStaysWhileAVariantCannotBeRemoved(): void
    {
        $folder = date('Y/m');
        $stem = 'media/' . $folder . '/delete-order-ab12cd';
        $staging = TALEA_ROOT . '/' . \Talea\Core\MediaStaging::FOLDER . '/media/' . $folder;
        @mkdir(TALEA_ROOT . '/media/' . $folder, 0775, true);
        @mkdir($staging, 0775, true);
        file_put_contents(TALEA_ROOT . '/' . $stem . '.jpg', 'main');
        file_put_contents(TALEA_ROOT . '/' . $stem . '.jpg.webp', 'variant');
        file_put_contents($staging . '/delete-order-ab12cd.jpg.avif', 'a copy the server will not let go');
        chmod($staging, 0555); // nothing in this folder can be unlinked
        try {
            if (is_writable($staging)) {
                $this->markTestSkipped('The folder stays writable (running as root): a variant cannot be made undeletable.');
            }
            $this->assertFalse(\Talea\Core\Images::delete($stem . '.jpg'), 'the variant is still there: false');
            $this->assertFileExists(TALEA_ROOT . '/' . $stem . '.jpg', 'the main image stays while a variant is left');
            $this->assertFileDoesNotExist(TALEA_ROOT . '/' . $stem . '.jpg.webp', 'what could be removed was removed');
            chmod($staging, 0775);
            $this->assertTrue(\Talea\Core\Images::delete($stem . '.jpg'), 'the next try finishes the job');
            $this->assertFileDoesNotExist(TALEA_ROOT . '/' . $stem . '.jpg');
        } finally {
            @chmod($staging, 0775);
            @unlink($staging . '/delete-order-ab12cd.jpg.avif');
            @unlink(TALEA_ROOT . '/' . $stem . '.jpg');
            @unlink(TALEA_ROOT . '/' . $stem . '.jpg.webp');
        }
    }

    /** a WebP original gets only photo.webp.avif from Images (no WebP sibling): every server config must serve it, or the AVIF file is dead weight */
    public function testEveryServerServesTheAvifOfAWebpOriginal(): void
    {
        $htaccess = (string) file_get_contents(TALEA_ROOT . '/.htaccess');
        $this->assertMatchesRegularExpression('#image/avif\s+RewriteCond [^\n]*\.avif -f\s+RewriteRule \^\(media/\.\+\\\.\(\?:jpe\?g\|png\|webp\)\)\$#', $htaccess, '.htaccess: AVIF for jpg, png and webp');
        $this->assertDoesNotMatchRegularExpression('#image/webp\s+RewriteCond [^\n]*\.webp -f\s+RewriteRule \^\(media/\.\+\\\.\(\?:[^)]*webp#', $htaccess, '.htaccess: no WebP sibling of a WebP file');
        $this->assertMatchesRegularExpression('#@avif \{\s*path_regexp \(\?i\)\^/media/\.\+\\\.\(jpe\?g\|png\|webp\)\$#', (string) file_get_contents(TALEA_ROOT . '/docker/Caddyfile'), 'Caddy: AVIF for jpg, png and webp');
        $this->assertStringContainsString('location ~ \.(jpe?g|png|webp)$ {', (string) file_get_contents(TALEA_ROOT . '/system/nginx.example.conf'), 'nginx: the sibling lookup also runs for webp');
        $this->assertStringContainsString("preg_match('#^/media/.+\\.(jpe?g|png|webp)\$#i', \$path) && is_file(\$root . \$path . '.avif')", (string) file_get_contents(TALEA_ROOT . '/system/dev-router.php'), 'dev router: AVIF for jpg, png and webp');
    }

    /** a GIF with a valid header and a broken body is refused before anything is written; a good GIF stays byte-identical */
    public function testUndecodableGifLeavesNothingBehind(): void
    {
        $folder = TALEA_ROOT . '/media/' . date('Y/m');
        @mkdir($folder, 0775, true);
        $before = glob($folder . '/*') ?: [];
        $broken = tempnam(sys_get_temp_dir(), 'gif');
        file_put_contents($broken, 'GIF89a' . pack('vv', 10, 10) . "\x00\x00\x00" . str_repeat("\x00", 16) . 'not an image body');
        try {
            \Talea\Core\Images::saveFile($broken, 'broken.gif');
            $this->fail('A broken GIF must be refused.');
        } catch (\RuntimeException) {
        }
        $this->assertSame($before, glob($folder . '/*') ?: [], 'Images: nothing is left in media/ after a refused GIF');
        @unlink($broken);

        $good = tempnam(sys_get_temp_dir(), 'gif');
        $canvas = imagecreatetruecolor(12, 8);
        imagegif($canvas, $good);
        $saved = \Talea\Core\Images::saveFile($good, 'good.gif');
        $this->assertSame(file_get_contents($good), file_get_contents(TALEA_ROOT . '/' . $saved['image_path']), 'Images: a valid GIF is stored unchanged');
        \Talea\Core\Images::delete($saved['image_path'], $saved['thumb_path']);
        @unlink($good);
    }

    /** dominant image color */
    public function testDominantColour(): void
    {
        if (function_exists('imagecreatetruecolor')) {
            $temporary = tempnam(sys_get_temp_dir(), 'rs') . '.png';
            $canvas = imagecreatetruecolor(40, 20);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 200, 30, 60));
            imagepng($canvas, $temporary);
            $this->assertSame('#c81e3c', \Talea\Core\Images::color($temporary), 'Images::color: a single-colour image');
            unlink($temporary);
            $this->assertNull(\Talea\Core\Images::color($temporary), 'Images::color: a missing file');
        }
    }

    /** a colour placeholder behind a transparent WebP would show through as a box: it gets none, its thumbnail neither */
    public function testATransparentWebpHasNoPlaceholderColour(): void
    {
        @mkdir(TALEA_ROOT . '/media/' . date('Y/m'), 0775, true);
        foreach ([true, false] as $transparent) {
            $tmp = tempnam(sys_get_temp_dir(), 'obr');
            $image = imagecreatetruecolor(900, 600);
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 200, 30, 30, $transparent ? 127 : 0));
            imagefilledrectangle($image, 0, 0, 100, 100, imagecolorallocate($image, 10, 10, 10));
            imagewebp($image, $tmp, 85);
            $saved = \Talea\Core\Images::saveFile($tmp, 'logo.webp');
            foreach (['image_path', 'thumb_path'] as $file) {
                $path = TALEA_ROOT . '/' . $saved[$file];
                $this->assertSame($transparent, \Talea\Core\Images::transparentWebp($path), $file);
                $this->assertSame($transparent, \Talea\Core\Images::color($path) === null, $file);
            }
            \Talea\Core\Images::delete($saved['image_path'], $saved['thumb_path']);
            @unlink($tmp);
        }
        $this->assertFalse(\Talea\Core\Images::transparentWebp(__FILE__), 'anything else is not a transparent WebP');
    }
}
