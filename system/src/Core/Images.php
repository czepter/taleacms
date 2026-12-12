<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Receiving uploaded images: verification, shrinking to a reasonable size, thumbnail, saving to media/YYYY/MM/.
 * The image is always re-encoded through GD - this removes EXIF (location from a phone) and any smuggled-in code.
 *
 * Every image gets variants: <name>-1200.<ext> (medium) and <name>-nahled.<ext> (640 px) for srcset,
 * and each of them a sibling <file>.webp, which the server serves to browsers with WebP support (.htaccess).
 */
final class Images
{
    public const int MAX_SIDE = 2560; // = MediaHygiene::OVERSIZED_WIDTH: a full-width hero stays sharp on a 1280 px wide screen at 2x
    public const int THUMBNAIL_SIDE = 640;
    public const int MEDIUM_SIDE = 1200;
    private const int MAX_BYTES = 20 * 1024 * 1024;
    private const int MAX_PIXELS = 50_000_000;

    private const array TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];

    /**
     * @param array<string, mixed> $file item from $_FILES
     * @return array{image_path:string, image_width:int, image_height:int, image_size:int, thumb_path:string, thumb_width:int, thumb_height:int, name:string}
     * @throws \RuntimeException with a Czech message for the user
     */
    public static function save(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new \RuntimeException(match ($file['error'] ?? 0) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => Files::limitMessage(),
                default => 'The file could not be uploaded.',
            });
        }

        return self::process((string) $file['tmp_name'], (string) ($file['name'] ?? 'image'), true);
    }

    /**
     * An image that already lies on the server (downloaded during an import from WordPress): it goes the same way as an uploaded one,
     * so it is indistinguishable from it - re-encoding through GD, shrinking, thumbnail, WebP. The source file stays in place.
     * $staged: the files wait for approval outside the web root (Core\MediaStaging); the paths returned are the public ones.
     *
     * @return array{image_path:string, image_width:int, image_height:int, image_size:int, thumb_path:string, thumb_width:int, thumb_height:int, name:string}
     * @throws \RuntimeException with a Czech message for the user
     */
    public static function saveFile(string $path, string $name, bool $staged = false): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException('The file could not be uploaded.');
        }

        return self::process($path, $name, false, MediaStaging::root($staged));
    }

    /**
     * @param bool $uploaded the file came through a form (it is moved with move_uploaded_file); otherwise it is only copied
     * @param string $root where the media/… paths are written (the site, or the staging folder of Core\MediaStaging)
     * @return array{image_path:string, image_width:int, image_height:int, image_size:int, thumb_path:string, thumb_width:int, thumb_height:int, name:string}
     */
    private static function process(string $tmp, string $fileName, bool $uploaded, string $root = TALEA_ROOT): array
    {
        if (!extension_loaded('gd')) {
            throw new \RuntimeException('The GD extension for image processing is missing on the server.');
        }
        $info = @getimagesize($tmp);
        if ($info === false || !isset(self::TYPES[$info[2]])) {
            throw new \RuntimeException('Only JPG, PNG, WebP and GIF images are allowed.');
        }
        if (filesize($tmp) > self::MAX_BYTES || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new \RuntimeException('The image is too large (20 MB and 50 megapixels at most).');
        }

        $extension = self::TYPES[$info[2]];
        $name = pathinfo($fileName, PATHINFO_FILENAME);
        $folder = MediaFolder::dir() . '/' . date('Y/m');
        if (!is_dir($root . '/' . $folder) && !mkdir($root . '/' . $folder, 0775, true)) {
            throw new \RuntimeException('Cannot create the folder ' . $folder . ' - check the write permissions.');
        }
        $base = $folder . '/' . slugify($name, 60) . '-' . bin2hex(random_bytes(3));

        if ($extension === 'gif') {
            // a GIF can be animated - it is saved unchanged, the thumbnail is the first frame
            $image = @imagecreatefromgif($tmp);
            if ($image === false) {
                throw new \RuntimeException('The image is damaged and cannot be processed.');
            }
            $target = $base . '.gif';
            if (!($uploaded ? move_uploaded_file($tmp, $root . '/' . $target) : copy($tmp, $root . '/' . $target))) {
                throw new \RuntimeException('The file could not be saved.');
            }
            [$w, $h] = [$info[0], $info[1]];
        } else {
            $image = @imagecreatefromstring((string) file_get_contents($tmp));
            if ($image === false) {
                throw new \RuntimeException('The image is damaged and cannot be processed.');
            }
            $image = self::rotateByExif($image, $tmp, $extension);
            $image = self::shrink($image, self::MAX_SIDE);
            [$w, $h] = [imagesx($image), imagesy($image)];
            $target = $base . '.' . $extension;
            self::write($image, $root . '/' . $target, $extension);
            self::webp($image, $root . '/' . $target, $extension);
            if (self::ratio($w, $h, self::MEDIUM_SIDE) < 1.0) {
                $medium = self::shrink($image, self::MEDIUM_SIDE);
                $mediumPath = $root . '/' . $base . '-1200.' . $extension;
                self::write($medium, $mediumPath, $extension);
                self::webp($medium, $mediumPath, $extension);
            }
        }

        $preview = self::shrink($image, self::THUMBNAIL_SIDE);
        $thumbnailExtension = $extension === 'gif' ? 'png' : $extension;
        $thumbnailPath = $base . '-nahled.' . $thumbnailExtension;
        self::write($preview, $root . '/' . $thumbnailPath, $thumbnailExtension);
        self::webp($preview, $root . '/' . $thumbnailPath, $thumbnailExtension);

        return [
            'image_path' => $target, 'image_width' => $w, 'image_height' => $h, 'image_size' => (int) filesize($root . '/' . $target),
            'thumb_path' => $thumbnailPath, 'thumb_width' => imagesx($preview), 'thumb_height' => imagesy($preview),
            'name' => mb_substr(trim(str_replace(['_', '-'], ' ', $name)), 0, 150),
        ];
    }

    /**
     * Replacing an image while keeping its URL: the new file goes through the same processing and is written in place of the old one
     * (including variants and WebP), in the format of the old file – the URL does not change, links on the site keep working.
     *
     * @param array<string, mixed>|string $file item from $_FILES, or the path of a file on the server (MCP replace_media) named $name
     * @return array{image_width:int, image_height:int, image_size:int, thumb_width:int, thumb_height:int}
     */
    public static function replace(string $old, array|string $file, string $name = 'image'): array
    {
        if (!preg_match('#^(media/' . MediaFolder::OWNER . '\d{4}/\d{2}/[a-z0-9-]+)\.(jpg|png|webp)$#', $old, $m)) {
            throw new \RuntimeException('Only a JPG, PNG or WebP image can be replaced.');
        }
        $new = is_array($file) ? self::save($file) : self::saveFile($file, $name); // verifies, shrinks and re-encodes the new file
        $image = @imagecreatefromstring((string) file_get_contents(TALEA_ROOT . '/' . $new['image_path']));
        self::delete($new['image_path'], $new['thumb_path']);
        if ($image === false) {
            throw new \RuntimeException('The image is damaged and cannot be processed.');
        }
        self::delete($old, $m[1] . '-nahled.' . $m[2]);

        return self::writeInPlace($image, $m[1], $m[2]);
    }

    /**
     * An existing image made smaller in place (Media → Clean-up, 2.14): re-encoded through GD to MAX_SIDE at the usual
     * quality, with fresh variants and WebP/AVIF siblings – the URL stays, so every page that shows it keeps working.
     *
     * @return array{image_width:int, image_height:int, image_size:int, thumb_width:int, thumb_height:int}
     */
    public static function shrinkFile(string $path): array
    {
        if (!preg_match('#^(media/' . MediaFolder::OWNER . '\d{4}/\d{2}/[a-z0-9-]+)\.(jpg|png|webp)$#', $path, $m) || !Files::isFile($path)) {
            throw new \RuntimeException('Only a JPG, PNG or WebP image can be made smaller.');
        }
        $image = @imagecreatefromstring((string) file_get_contents(TALEA_ROOT . '/' . $path));
        if ($image === false) {
            throw new \RuntimeException('The image is damaged and cannot be processed.');
        }
        imagepalettetotruecolor($image);
        imagesavealpha($image, true);
        self::delete($path, $m[1] . '-nahled.' . $m[2]);

        return self::writeInPlace(self::shrink($image, self::MAX_SIDE), $m[1], $m[2]);
    }

    /**
     * Writes an image as <base>.<extension> with its medium variant, thumbnail and WebP/AVIF siblings – the second half of
     * replace() and shrinkFile(), which only differ in where the image comes from.
     *
     * @return array{image_width:int, image_height:int, image_size:int, thumb_width:int, thumb_height:int}
     */
    private static function writeInPlace(\GdImage $image, string $base, string $extension): array
    {
        $path = $base . '.' . $extension;
        self::write($image, TALEA_ROOT . '/' . $path, $extension);
        self::webp($image, TALEA_ROOT . '/' . $path, $extension);
        if (self::ratio(imagesx($image), imagesy($image), self::MEDIUM_SIDE) < 1.0) {
            $medium = self::shrink($image, self::MEDIUM_SIDE);
            self::write($medium, TALEA_ROOT . '/' . $base . '-1200.' . $extension, $extension);
            self::webp($medium, TALEA_ROOT . '/' . $base . '-1200.' . $extension, $extension);
        }
        $preview = self::shrink($image, self::THUMBNAIL_SIDE);
        self::write($preview, TALEA_ROOT . '/' . $base . '-nahled.' . $extension, $extension);
        self::webp($preview, TALEA_ROOT . '/' . $base . '-nahled.' . $extension, $extension);

        return ['image_width' => imagesx($image), 'image_height' => imagesy($image), 'image_size' => (int) filesize(TALEA_ROOT . '/' . $path),
            'thumb_width' => imagesx($preview), 'thumb_height' => imagesy($preview)];
    }

    /**
     * Deletes the image's files; ignores paths outside media/. False when a file is still there because the server would not remove it.
     * Together with an image its variants for srcset and WebP go too, also a copy waiting for approval (MediaStaging). The files themselves
     * go last, and only when every variant is gone: a variant the server will not remove would leave a Media entry whose image (or
     * thumbnail) is already missing.
     */
    public static function delete(string ...$paths): bool
    {
        $remove = static function (string $file): bool {
            $gone = true;
            foreach ([TALEA_ROOT, MediaStaging::root(true)] as $root) {
                if (is_file($root . '/' . $file)) {
                    $gone = @unlink($root . '/' . $file) && $gone;
                }
            }

            return $gone;
        };
        $images = [];
        $gone = true;
        foreach ($paths as $path) {
            if (!preg_match('#^(media/' . MediaFolder::OWNER . '\d{4}/\d{2}/[a-z0-9-]+)\.(jpg|png|webp|gif|svg)$#', $path, $m) || !MediaFolder::owns($path)) {
                continue;
            }
            $images[] = $path;
            foreach ([$path . '.webp', $path . '.avif', $m[1] . '-1200.' . $m[2], $m[1] . '-1200.' . $m[2] . '.webp', $m[1] . '-1200.' . $m[2] . '.avif'] as $variant) {
                $gone = $remove($variant) && $gone;
            }
        }
        foreach ($gone ? $images : [] as $path) {
            $gone = $remove($path) && $gone;
        }

        return $gone;
    }

    /**
     * Shrink ratio for the given side. A common image fits by its longer side; a tall one (height over twice the width – full-page
     * screenshots, infographics) is measured by width and the height can be up to three times that, otherwise only a narrow blurry strip would remain.
     */
    public static function ratio(int $w, int $h, int $pageNumber): float
    {
        if ($w < 1 || $h < 1) {
            return 1.0;
        }

        return $h > 2 * $w ? min(1.0, $pageNumber / $w, 3 * $pageNumber / $h) : min(1.0, $pageNumber / max($w, $h));
    }

    private static function shrink(\GdImage $image, int $maxSide): \GdImage
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        $ratio = self::ratio($w, $h, $maxSide);
        if ($ratio >= 1.0) {
            return $image;
        }
        $new = imagecreatetruecolor(max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio)));
        imagealphablending($new, false);
        imagesavealpha($new, true);
        imagecopyresampled($new, $image, 0, 0, 0, 0, imagesx($new), imagesy($new), $w, $h);

        return $new;
    }

    private static function write(\GdImage $image, string $file, string $extension): void
    {
        $ok = match ($extension) {
            'jpg' => imagejpeg($image, $file, 85),
            'webp' => imagewebp($image, $file, 85),
            default => (function () use ($image, $file): bool {
                imagesavealpha($image, true);

                return imagepng($image, $file, 7);
            })(),
        };
        if (!$ok) {
            throw new \RuntimeException('The image could not be saved - check the permissions of the media/ folder.');
        }
    }

    /**
     * Smaller siblings for modern browsers: foto.jpg.webp (25–35 % smaller) and foto.jpg.avif (another ~20 %),
     * when PHP supports them. The server serves the one the browser accepts (.htaccess, nginx).
     */
    private static function webp(\GdImage $image, string $file, string $extension): void
    {
        imagepalettetotruecolor($image);
        if ($extension !== 'webp' && function_exists('imagewebp')) {
            @imagewebp($image, $file . '.webp', 82);
        }
        if (function_exists('imageavif')) {
            @imageavif($image, $file . '.avif', 55, 8); // speed 8: encoding does not slow down the upload
        }
    }

    /**
     * The srcset attribute for an image from media/ according to the existing variants; an empty string when there are none.
     *
     * @param string $path path from the site root without a leading slash (media/2026/09/foto.jpg)
     */
    /**
     * A WebP with transparency, told from the first bytes of the file (the alpha flag of VP8X and VP8L): nothing is decoded,
     * and the encoder sets the flag only when the image really has a transparent pixel. Every other or missing file: false.
     */
    public static function transparentWebp(string $file): bool
    {
        $head = is_file($file) ? (string) @file_get_contents($file, false, null, 0, 25) : '';
        if (strlen($head) < 25 || !str_starts_with($head, 'RIFF') || substr($head, 8, 4) !== 'WEBP') {
            return false;
        }

        return match (substr($head, 12, 4)) {
            'VP8X' => (ord($head[20]) & 0x10) !== 0,
            'VP8L' => (ord($head[24]) & 0x10) !== 0,
            default => false,
        };
    }

    /**
     * The dominant color of the image as #rrggbb (average over the whole area); null when the file cannot be loaded or is a
     * WebP with transparency.
     */
    public static function color(string $file): ?string
    {
        if (self::transparentWebp($file)) {
            return null; // the colour is a placeholder behind the image and would show through
        }
        $type = is_file($file) ? @getimagesize($file) : false;
        $image = match ($type[2] ?? 0) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            IMAGETYPE_PNG => @imagecreatefrompng($file),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
            default => false,
        };
        if ($image === false) {
            return null;
        }
        $pixel = imagecreatetruecolor(1, 1);
        imagefill($pixel, 0, 0, imagecolorallocate($pixel, 255, 255, 255)); // transparent PNG on a white background
        imagecopyresampled($pixel, $image, 0, 0, 0, 0, 1, 1, imagesx($image), imagesy($image));
        $rgb = imagecolorat($pixel, 0, 0);

        return sprintf('#%02x%02x%02x', ($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
    }

    /** Sizes of the site icon: browser tab, iPhone home screen, Android and site installation. */
    public const array ICON_SIZES = [32, 180, 192, 512];

    /**
     * Square PNG site icons (media/icon-<n>.png) from an image in Media: crops the center to a square and shrinks it.
     * Returns false when the source is not a raster image (an SVG icon is then used only as rel=icon).
     */
    public static function icons(string $source): bool
    {
        $type = is_file($source) ? @getimagesize($source) : false;
        $image = match ($type[2] ?? 0) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($source),
            IMAGETYPE_PNG => @imagecreatefrompng($source),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($source) : false,
            default => false,
        };
        if ($image === false) {
            return false;
        }
        $pageNumber = min(imagesx($image), imagesy($image));
        [$x, $y] = [intdiv(imagesx($image) - $pageNumber, 2), intdiv(imagesy($image) - $pageNumber, 2)];
        if (!is_dir(TALEA_ROOT . '/' . MediaFolder::dir())) {
            @mkdir(TALEA_ROOT . '/' . MediaFolder::dir(), 0775, true); // a further owner's folder exists once it has something in it
        }
        foreach (self::ICON_SIZES as $n) {
            $icon = imagecreatetruecolor($n, $n);
            imagealphablending($icon, false);
            imagesavealpha($icon, true);
            imagefill($icon, 0, 0, imagecolorallocatealpha($icon, 0, 0, 0, 127));
            imagecopyresampled($icon, $image, 0, 0, $x, $y, $n, $n, $pageNumber, $pageNumber);
            imagepng($icon, TALEA_ROOT . '/' . MediaFolder::icon($n), 9);
        }

        return true;
    }

    public static function srcset(string $path, string $base): string
    {
        // the same image is often on a page several times (lead image, list, block): disk lookups once per request are enough
        static $cache = [];
        if (isset($cache[$path . '|' . $base])) {
            return $cache[$path . '|' . $base];
        }
        if (!preg_match('#^(media/' . MediaFolder::OWNER . '\d{4}/\d{2}/[a-z0-9-]+?)(-1200|-nahled)?\.(jpg|png|webp)$#', $path, $m)) {
            return '';
        }
        $variants = [];
        $widths = [];
        foreach (['-nahled', '-1200', ''] as $extension) {
            $file = $m[1] . $extension . '.' . $m[3];
            // the actual width of each variant: earlier images were shrunk by the longer side, so for tall images „1200“ did not mean the width
            $info = Files::isFile($file) ? @getimagesize(TALEA_ROOT . '/' . $file) : false; // a 4 000-character address in a text must not crash the page
            if ($info !== false && !isset($widths[$info[0]])) {
                $widths[$info[0]] = true;
                $variants[] = $base . '/' . $file . ' ' . $info[0] . 'w';
            }
        }

        return $cache[$path . '|' . $base] = count($variants) > 1 ? implode(', ', $variants) : '';
    }

    /** Photos from a phone are often stored lying sideways with a rotation flag in EXIF. */
    private static function rotateByExif(\GdImage $image, string $file, string $extension): \GdImage
    {
        if ($extension !== 'jpg' || !function_exists('exif_read_data')) {
            return $image;
        }
        $angle = match ((int) (@exif_read_data($file)['Orientation'] ?? 1)) {
            3 => 180, 6 => 270, 8 => 90, default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}
