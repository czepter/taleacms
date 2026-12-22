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
        return self::process(self::uploaded($file), (string) ($file['name'] ?? 'image'), true);
    }

    /**
     * The temporary path of a file that came through a form; an upload error and any other path is refused.
     *
     * @param array<string, mixed> $file item from $_FILES
     */
    private static function uploaded(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new \RuntimeException(match ($file['error'] ?? 0) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => Files::limitMessage(),
                default => 'The file could not be uploaded.',
            });
        }

        return (string) $file['tmp_name'];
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
     * Checks and decodes an image: the type, the limits, the rotation by EXIF and the shrinking to MAX_SIDE. Nothing is written.
     *
     * @param bool $whole refuse a JPEG or GIF that is cut off: GD decodes it (the missing part grey or black), which an upload
     *     tolerates, but it must not take the place of an original. A cut off PNG or WebP is refused either way.
     * @return array{\GdImage, string, array<int|string, mixed>} the image, the extension of its type and getimagesize() of the file
     */
    private static function decode(string $tmp, bool $whole = false): array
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
        $data = (string) file_get_contents($tmp);
        $complete = !$whole || match ($extension) {
            'jpg' => self::wholeJpeg($data),
            'gif' => self::wholeGif($data),
            default => true,
        };
        $image = $complete ? @imagecreatefromstring($data) : false;
        unset($data);
        if ($image === false) {
            throw new \RuntimeException('The image is damaged and cannot be processed.');
        }
        // two statements: the unrotated image of a large phone photo must be freed before the smaller one is made
        $image = self::rotateByExif($image, $tmp, $extension);

        return [self::shrink($image, self::MAX_SIDE), $extension, $info];
    }

    /**
     * Whether the JPEG reaches its end marker: segments are walked by their lengths (a preview inside EXIF has an end marker of
     * its own), a scan up to its next real marker. GD's strict mode (gd.jpeg_ignore_warning) is no test for this: it also
     * refuses whole photos of some phones for a harmless oddity in the header.
     */
    private static function wholeJpeg(string $jpeg): bool
    {
        $at = 2;
        while (preg_match('/\xFF[^\x00\x01\xD0-\xD7\xFF]/', $jpeg, $m, PREG_OFFSET_CAPTURE, $at) === 1) {
            $marker = $m[0][0][1];
            $at = $m[0][1] + 2;
            if ($marker === "\xD9") {
                return true;
            }
            $length = $at + 2 > strlen($jpeg) ? 0 : unpack('n', $jpeg, $at)[1]; // counts its own two bytes
            $at += $length;
            if ($length < 2 || $at > strlen($jpeg)) {
                return false;
            }
        }

        return false;
    }

    /** Whether the GIF reaches its trailer: its blocks are walked by their own lengths, so a cut anywhere is noticed. */
    private static function wholeGif(string $gif): bool
    {
        $length = strlen($gif);
        $colours = static fn (int $flags): int => $flags & 0x80 ? 3 << (($flags & 7) + 1) : 0; // bytes of a colour table
        $at = 13 + $colours(ord($gif[10] ?? "\0"));
        while ($at < $length) {
            $block = $gif[$at];
            if ($block === ';') {
                return true;
            }
            if ($block === ',') {
                $at += 11 + $colours(ord($gif[$at + 9] ?? "\0")); // descriptor, colour table, code size
            } elseif ($block === '!') {
                $at += 2; // introducer and label
            } else {
                $at++; // a stray byte between blocks: GD skips it too
                continue;
            }
            while ($at < $length && $gif[$at] !== "\0") {
                $at += 1 + ord($gif[$at]);
            }
            $at++;
        }

        return false;
    }

    /**
     * @param bool $uploaded the file came through a form (a GIF is then moved with move_uploaded_file); otherwise it is only copied
     * @param string $root where the media/… paths are written (the site, or the staging folder of Core\MediaStaging)
     * @return array{image_path:string, image_width:int, image_height:int, image_size:int, thumb_path:string, thumb_width:int, thumb_height:int, name:string}
     */
    private static function process(string $tmp, string $fileName, bool $uploaded, string $root = TALEA_ROOT): array
    {
        [$image, $extension, $info] = self::decode($tmp);
        $name = pathinfo($fileName, PATHINFO_FILENAME);
        $folder = MediaFolder::dir() . '/' . date('Y/m');
        if (!is_dir($root . '/' . $folder) && !mkdir($root . '/' . $folder, 0775, true)) {
            throw new \RuntimeException('Cannot create the folder ' . $folder . ' - check the write permissions.');
        }
        $base = $folder . '/' . slugify($name, 60) . '-' . bin2hex(random_bytes(3));
        $target = $base . '.' . $extension;

        if ($extension === 'gif') {
            // a GIF can be animated - it is saved unchanged, the thumbnail is the first frame
            $size = (int) filesize($tmp);
            $preview = self::shrink($image, self::THUMBNAIL_SIDE);
            $thumbnailPath = $base . '-nahled.png';
            try {
                $copied = $uploaded ? move_uploaded_file($tmp, $root . '/' . $target) : @copy($tmp, $root . '/' . $target);
                clearstatcache();
                if (!$copied || filesize($root . '/' . $target) !== $size) {
                    throw new \RuntimeException('The file could not be saved.');
                }
                self::store($root . '/' . $base, 'png', static fn (string $temporary): array => self::encodeOne($preview, $temporary, '-nahled', 'png'));
            } catch (\RuntimeException $e) {
                if (is_file($root . '/' . $target)) {
                    @unlink($root . '/' . $target);
                }
                throw $e;
            }
            [$w, $h] = [$info[0], $info[1]];
        } else {
            $preview = self::shrink($image, self::THUMBNAIL_SIDE);
            $size = self::store($root . '/' . $base, $extension, static fn (string $temporary): array => self::encode($image, $preview, $temporary, $extension));
            [$w, $h] = [imagesx($image), imagesy($image)];
            $thumbnailPath = $base . '-nahled.' . $extension;
        }

        return [
            'image_path' => $target, 'image_width' => $w, 'image_height' => $h, 'image_size' => $size,
            'thumb_path' => $thumbnailPath, 'thumb_width' => imagesx($preview), 'thumb_height' => imagesy($preview),
            'name' => mb_substr(trim(str_replace(['_', '-'], ' ', $name)), 0, 150),
        ];
    }

    /**
     * Replacing an image while keeping its URL: the new file goes through the same checks and is written in place of the old one
     * (including variants and WebP), in the format of the old file – the URL does not change, links on the site keep working.
     * Media has no trash, so on any failure the old files stay as they were.
     *
     * @param array<string, mixed>|string $file item from $_FILES, or the path of a file on the server (MCP replace_media)
     * @return array{image_width:int, image_height:int, image_size:int, thumb_width:int, thumb_height:int}
     */
    public static function replace(string $old, array|string $file): array
    {
        if (!preg_match('#^(media/' . MediaFolder::OWNER . '\d{4}/\d{2}/[a-z0-9-]+)\.(jpg|png|webp)$#', $old, $m) || !MediaFolder::owns($old)) {
            throw new \RuntimeException('Only a JPG, PNG or WebP image can be replaced.');
        }
        $source = is_array($file) ? self::uploaded($file) : $file;
        if (!is_file($source)) {
            throw new \RuntimeException('The file could not be uploaded.');
        }

        return self::locked(static function () use ($source, $m): array {
            [$image, $type] = self::decode($source, true);
            if ($m[2] === 'webp') {
                imagepalettetotruecolor($image); // WebP takes no palette
                imagesavealpha($image, true);
            } elseif ($m[2] === 'jpg' && $type !== 'jpg') {
                self::onWhite($image);
            }

            return self::writeInPlace($image, $m[1], $m[2]);
        });
    }

    /**
     * An existing image made smaller in place (Media → Clean-up, 2.14): re-encoded through GD to MAX_SIDE at the usual
     * quality, with fresh variants and WebP/AVIF siblings – the URL stays, so every page that shows it keeps working.
     *
     * @return array{image_width:int, image_height:int, image_size:int, thumb_width:int, thumb_height:int}
     */
    public static function shrinkFile(string $path): array
    {
        if (!preg_match('#^(media/' . MediaFolder::OWNER . '\d{4}/\d{2}/[a-z0-9-]+)\.(jpg|png|webp)$#', $path, $m) || !MediaFolder::owns($path) || !Files::isFile($path)) {
            throw new \RuntimeException('Only a JPG, PNG or WebP image can be made smaller.');
        }
        return self::locked(static function () use ($path, $m): array {
            $image = @imagecreatefromstring((string) file_get_contents(TALEA_ROOT . '/' . $path));
            if ($image === false) {
                throw new \RuntimeException('The image is damaged and cannot be processed.');
            }
            imagepalettetotruecolor($image);
            imagesavealpha($image, true);

            return self::writeInPlace(self::shrink($image, self::MAX_SIDE), $m[1], $m[2]);
        });
    }

    /**
     * One replacing or shrinking at a time, from reading the old image to the last rename: two at once would mix their files,
     * or a shrink would write the image it read before over a newer one.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private static function locked(\Closure $work): mixed
    {
        $lock = @fopen(TALEA_ROOT . '/storage/images.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('The file could not be saved.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * JPG has no transparency and GD would write the hidden colour (mostly black): the image goes onto a white background. Done
     * in place, a strip at a time, because a second bitmap of a tall image does not fit into the memory limit.
     */
    private static function onWhite(\GdImage $image): void
    {
        imagepalettetotruecolor($image);
        [$width, $height] = [imagesx($image), imagesy($image)];
        $strip = imagecreatetruecolor($width, min(256, $height));
        imagealphablending($strip, false);
        $white = imagecolorallocate($strip, 255, 255, 255);
        for ($y = 0; $y < $height; $y += 256) {
            $rows = min(256, $height - $y);
            imagefilledrectangle($strip, 0, 0, $width - 1, $rows - 1, $white); // imagecopy leaves out a colour marked as transparent
            imagecopy($strip, $image, 0, 0, 0, $y, $width, $rows);
            imagealphablending($image, false);
            imagefilledrectangle($image, 0, $y, $width - 1, $y + $rows - 1, $white);
            imagealphablending($image, true);
            imagecopy($image, $strip, 0, $y, 0, 0, $width, $rows);
        }
    }

    /**
     * Writes an image as <base>.<extension> with its medium variant, thumbnail and WebP/AVIF siblings – the second half of
     * replace() and shrinkFile(), which only differ in where the image comes from.
     *
     * @return array{image_width:int, image_height:int, image_size:int, thumb_width:int, thumb_height:int}
     */
    private static function writeInPlace(\GdImage $image, string $base, string $extension): array
    {
        $preview = self::shrink($image, self::THUMBNAIL_SIDE);
        $size = self::store(TALEA_ROOT . '/' . $base, $extension, static fn (string $temporary): array => self::encode($image, $preview, $temporary, $extension));

        return ['image_width' => imagesx($image), 'image_height' => imagesy($image), 'image_size' => $size,
            'thumb_width' => imagesx($preview), 'thumb_height' => imagesy($preview)];
    }

    /**
     * The image with all its variants and siblings under a temporary name.
     *
     * @return array<string, int> name suffix (after the base) => size in bytes
     */
    private static function encode(\GdImage $image, \GdImage $preview, string $temporary, string $extension): array
    {
        $files = self::encodeOne($image, $temporary, '', $extension);
        if (self::ratio(imagesx($image), imagesy($image), self::MEDIUM_SIDE) < 1.0) {
            $files += self::encodeOne(self::shrink($image, self::MEDIUM_SIDE), $temporary, '-1200', $extension);
        }

        return $files + self::encodeOne($preview, $temporary, '-nahled', $extension);
    }

    /**
     * One size of the image and its smaller siblings for modern browsers: foto.jpg.webp (25–35 % smaller) and foto.jpg.avif
     * (another ~20 %), when PHP supports them. The server serves the one the browser accepts (.htaccess, nginx); a sibling
     * that cannot be encoded is left out.
     *
     * @return array<string, int> name suffix => size in bytes
     */
    private static function encodeOne(\GdImage $image, string $temporary, string $size, string $extension): array
    {
        $name = $size . '.' . $extension;
        if ($extension === 'png') {
            imagesavealpha($image, true);
        }
        $files = [$name => self::encodeTo($temporary . $name, static fn (): bool => match ($extension) {
            'jpg' => @imagejpeg($image, null, 85),
            'webp' => @imagewebp($image, null, 85),
            default => @imagepng($image, null, 7),
        })];
        if ($files[$name] === 0) {
            throw self::notSaved();
        }
        imagepalettetotruecolor($image);
        if ($extension !== 'webp' && function_exists('imagewebp')) {
            $files[$name . '.webp'] = self::encodeTo($temporary . $name . '.webp', static fn (): bool => @imagewebp($image, null, 82));
        }
        if (function_exists('imageavif')) {
            $files[$name . '.avif'] = self::encodeTo($temporary . $name . '.avif', static fn (): bool => @imageavif($image, null, 55, 8)); // speed 8: encoding does not slow down the upload
        }

        return array_filter($files);
    }

    /**
     * Writes what the encoder prints into a file, piece by piece, so a large PNG is never held in memory. GD writing the file
     * itself reports success also when the disk took only a part of it.
     *
     * @param \Closure(): bool $encode prints the encoded image
     * @return int the size; 0 when the image cannot be encoded
     * @throws \RuntimeException when the disk did not take all of it
     */
    private static function encodeTo(string $file, \Closure $encode): int
    {
        $handle = @fopen($file, 'xb');
        if ($handle === false) {
            throw self::notSaved();
        }
        $size = 0;
        $written = true;
        ob_start(static function (string $piece) use ($handle, &$size, &$written): string {
            $written = $written && ($piece === '' || @fwrite($handle, $piece) === strlen($piece));
            $size += strlen($piece);

            return '';
        }, 65536);
        try {
            $ok = $encode();
        } finally {
            ob_end_flush();
            $written = @fclose($handle) && $written;
        }
        if (!$written) {
            throw self::notSaved();
        }

        return $ok ? $size : 0;
    }

    private static function notSaved(): \RuntimeException
    {
        return new \RuntimeException('The image could not be saved - check the permissions of the media/ folder.');
    }

    /**
     * Puts the files of one image in place, all or nothing. Every file is first written whole under a temporary name, the old
     * files are kept aside and only then the new ones take their names, the main file last. A failure at any step puts the old
     * files back.
     *
     * @param string $base full path without the extension
     * @param \Closure(string): array<string, int> $encode writes the files under the temporary base it is given and returns
     *     name suffix => size; an old file of the image that is not among them is removed
     * @return int the size of the main file (0 when there is none among them)
     */
    private static function store(string $base, string $extension, \Closure $encode): int
    {
        $names = [];
        foreach (['-1200', '-nahled', ''] as $size) {
            array_push($names, $size . '.' . $extension . '.webp', $size . '.' . $extension . '.avif', $size . '.' . $extension);
        }
        $token = bin2hex(random_bytes(4));
        $temporary = $base . '-tmp' . $token;
        $aside = $base . '-old' . $token;
        $failure = self::notSaved();
        $copies = [];
        // left by a request the memory limit ended while encoding; the lock of replace() and shrinkFile() means nobody writes them now
        array_map(static fn (string $file): bool => @unlink($file), glob($base . '-tmp*') ?: []);
        try {
            $files = $encode($temporary);
            $limit = (int) ini_get('max_execution_time');
            if ($limit > 0 && function_exists('set_time_limit')) { // reached between the renames it would skip the rollback, so it starts anew; none (cron, imports) stays none
                @set_time_limit(max(60, $limit));
            }
            clearstatcache();
            foreach ($names as $name) {
                if (is_file($base . $name)) {
                    $copies[$name] = $aside . $name;
                    // a hard link keeps the file itself (owner, permissions, time) and takes no space; a copy where links cannot be made
                    if (!function_exists('link') || !@link($base . $name, $aside . $name)) {
                        if (!@copy($base . $name, $aside . $name) || filesize($aside . $name) !== filesize($base . $name)) {
                            throw $failure;
                        }
                        @chmod($aside . $name, fileperms($base . $name) & 0777);
                        @touch($aside . $name, (int) filemtime($base . $name));
                    }
                }
            }
            $changed = [];
            try {
                foreach ($names as $name) {
                    if (isset($files[$name])) {
                        $done = @rename($temporary . $name, $base . $name);
                    } elseif (isset($copies[$name])) {
                        $done = @unlink($base . $name); // a stale variant would still be served instead of the new image
                    } else {
                        continue;
                    }
                    if (!$done) {
                        throw $failure;
                    }
                    $changed[] = $name;
                }
            } catch (\Throwable $e) {
                foreach ($changed as $name) {
                    if (!isset($copies[$name])) {
                        @unlink($base . $name);
                        continue;
                    }
                    if (!@rename($copies[$name], $base . $name)) {
                        error_log('Images: an old file could not be put back, its copy stays at ' . $copies[$name]);
                    }
                    unset($copies[$name]); // put back, or the only whole copy left: never deleted
                }
                throw $e;
            }

            return $files['.' . $extension] ?? 0;
        } finally {
            foreach ([...array_map(static fn (string $name): string => $temporary . $name, $names), ...array_values($copies)] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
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

    /**
     * The srcset attribute for an image from media/ according to the existing variants; an empty string when there are none.
     *
     * @param string $path path from the site root without a leading slash (media/2026/09/foto.jpg)
     */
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
