<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Downloadable attachments in Media: PDF, documents, spreadsheets, audio and video. Images are handled by Core\Images.
 *
 * Only the listed extensions are allowed; the file gets a new safe name and is never executed
 * (media/.htaccess). HTML, SVG and scripts cannot be uploaded - the browser would open them as part of the site.
 */
final class Files
{
    /** The kinds of the Media type filter (Admin\Modules\Media): attachments by extension; every other attachment is a document. */
    public const array AUDIO_EXTENSIONS = ['mp3', 'm4a', 'ogg', 'wav'];
    public const array VIDEO_EXTENSIONS = ['mp4', 'webm'];
    public const array FILE_EXTENSIONS = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv', 'zip', 'epub', 'gpx', 'ics', ...self::AUDIO_EXTENSIONS, ...self::VIDEO_EXTENSIONS, 'woff2', 'woff'];
    private const int MAX_BYTES = 200 * 1024 * 1024;
    private const string FORBIDDEN_TYPES = '#html|php|javascript|svg|x-sh|x-dosexec|x-executable|x-mach|x-msdownload#i';

    /**
     * Does the content say HTML, PHP, a script, SVG or a program, whatever the extension claims? The browser could open such
     * a file as part of the site. Shared by uploads and the site import.
     */
    public static function forbiddenContent(string $path): bool
    {
        // without the fileinfo extension only a file whose first bytes are a known harmless format passes
        return self::mime($path) === '' ? !self::finfoAvailable() : preg_match(self::FORBIDDEN_TYPES, self::mime($path)) === 1;
    }

    /** The first bytes of the formats a visitor may send, for a server without the fileinfo extension: signature => content type. */
    private const array SIGNATURES = [
        "%PDF-" => 'application/pdf', "\x89PNG" => 'image/png', "\xFF\xD8\xFF" => 'image/jpeg', "GIF8" => 'image/gif',
        "PK\x03\x04" => 'application/zip', "\xD0\xCF\x11\xE0" => 'application/x-ole-storage',
    ];

    public static function finfoAvailable(): bool
    {
        return class_exists(\finfo::class);
    }

    /** The content type of a file by what is in it ('' when the server cannot tell: no fileinfo extension and no known signature). */
    public static function mime(string $path): string
    {
        if (self::finfoAvailable()) {
            return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        }
        $head = (string) @file_get_contents($path, false, null, 0, 12);
        foreach (self::SIGNATURES as $signature => $type) {
            if (str_starts_with($head, $signature)) {
                return $type;
            }
        }

        return str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' ? 'image/webp' : '';
    }

    /**
     * Is there a file at this path of the site (relative: media/… or image/…)? Refuses a '..' segment, any other folder, a NUL
     * byte and an over-long path before the disk is asked: outside open_basedir or past the platform's path limit is_file()
     * warns, and the error handler turns that into a crash of the page. $root is another folder holding the same tree (the
     * files waiting for approval, MediaStaging::root(true)).
     */
    public static function isFile(string $path, string $root = TALEA_ROOT): bool
    {
        return strlen($path) <= 500 && preg_match('#^(media|image)/#', $path) === 1 && !in_array('..', explode('/', $path), true)
            && !str_contains($path, "\0") && strlen($root . '/' . $path) < PHP_MAXPATHLEN - 1 && is_file($root . '/' . $path);
    }

    /** How many bytes one uploaded file can have: the smaller of upload_max_filesize and post_max_size (0 = no limit). */
    public static function limit(): int
    {
        $limits = array_filter([self::iniBytes((string) ini_get('upload_max_filesize')), self::iniBytes((string) ini_get('post_max_size'))]);

        return $limits === [] ? 0 : min($limits);
    }

    /** Whether PHP dropped the request body for being larger than post_max_size: then $_POST and $_FILES are empty, the CSRF token too. */
    public static function bodyTooLarge(Request $request): bool
    {
        $limit = self::iniBytes((string) ini_get('post_max_size'));

        return $request->isPost() && $limit > 0 && (int) ($request->serverValues()['CONTENT_LENGTH'] ?? 0) > $limit;
    }

    /** "64M" from php.ini → bytes (0 = no limit). */
    public static function iniBytes(string $ini): int
    {
        $number = (int) $ini;

        return $number <= 0 ? 0 : $number * match (strtolower(substr(trim($ini), -1))) {
            'g' => 1024 ** 3, 'm' => 1024 ** 2, 'k' => 1024, default => 1,
        };
    }

    /** The limit for humans: „2 MB“ instead of the shorthand from php.ini („2M“). */
    public static function limitText(): string
    {
        $mb = self::limit() / 1024 / 1024;

        return $mb <= 0 ? '' : (fmod($mb, 1.0) === 0.0 ? (string) (int) $mb : number_format($mb, 1, Language::code() === 'cs' ? ',' : '.', '')) . ' MB';
    }

    /** Message for a file over the server limit – translated, with the limit in MB and advice on what to do. */
    public static function limitMessage(): string
    {
        return t('The file is larger than the server allows (%s at most). Make it smaller or ask your hosting provider to raise the limit.', self::limitText());
    }

    public static function isAttachment(string $displayName): bool
    {
        return in_array(strtolower(pathinfo($displayName, PATHINFO_EXTENSION)), self::FILE_EXTENSIONS, true);
    }

    /**
     * @param array<string, mixed> $file item from $_FILES
     * @return array{image_path:string, image_width:int, image_height:int, image_size:int, thumb_path:string, thumb_width:int, thumb_height:int, name:string}
     * @throws \RuntimeException with a Czech message for the user
     */
    public static function save(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new \RuntimeException(match ($file['error'] ?? 0) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => self::limitMessage(),
                default => 'The file could not be uploaded.',
            });
        }

        return self::process((string) $file['tmp_name'], (string) ($file['name'] ?? ''), true);
    }

    /**
     * An attachment from a file already on disk (MCP, import) – the source stays, a copy is saved. $staged: it waits for approval
     * outside the web root (Core\MediaStaging); the path returned is the public one.
     *
     * @return array{image_path:string, image_width:int, image_height:int, image_size:int, thumb_path:string, thumb_width:int, thumb_height:int, name:string}
     */
    public static function saveFile(string $path, string $displayName, bool $staged = false): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException('The file could not be uploaded.');
        }

        return self::process($path, $displayName, false, MediaStaging::root($staged));
    }

    /** @return array{image_path:string, image_width:int, image_height:int, image_size:int, thumb_path:string, thumb_width:int, thumb_height:int, name:string} */
    private static function process(string $tmp, string $displayName, bool $uploaded, string $root = TALEA_ROOT): array
    {
        $extension = strtolower(pathinfo($displayName, PATHINFO_EXTENSION));
        if (!in_array($extension, self::FILE_EXTENSIONS, true)) {
            throw new \RuntimeException('This file type cannot be uploaded. Allowed are images and attachments: ' . implode(', ', self::FILE_EXTENSIONS) . '.');
        }
        if (self::forbiddenContent($tmp) || filesize($tmp) > self::MAX_BYTES) {
            throw new \RuntimeException(filesize($tmp) > self::MAX_BYTES ? 'The file is too large (200 MB at most).' : 'The file content does not match its extension.');
        }
        $folder = MediaFolder::dir() . '/' . date('Y/m');
        if (!is_dir($root . '/' . $folder) && !mkdir($root . '/' . $folder, 0775, true)) {
            throw new \RuntimeException('Cannot create the folder ' . $folder . ' - check the write permissions.');
        }
        $name = pathinfo($displayName, PATHINFO_FILENAME);
        $target = $folder . '/' . slugify($name, 60) . '-' . bin2hex(random_bytes(3)) . '.' . $extension;
        if (!($uploaded ? move_uploaded_file($tmp, $root . '/' . $target) : copy($tmp, $root . '/' . $target))) {
            throw new \RuntimeException('The file could not be saved.');
        }

        // an attachment is recognized in the media table by an empty thumbnail and zero dimensions
        return ['image_path' => $target, 'image_width' => 0, 'image_height' => 0, 'image_size' => (int) filesize($root . '/' . $target),
            'thumb_path' => '', 'thumb_width' => 0, 'thumb_height' => 0, 'name' => mb_substr($name, 0, 150)];
    }

    /**
     * Deletes an attachment, also a copy waiting for approval (Core\MediaStaging).
     *
     * @return bool false when a file is still there because the server would not remove it (the permissions of the media folder)
     */
    public static function delete(string $path): bool
    {
        $gone = true;
        foreach ([TALEA_ROOT, MediaStaging::root(true)] as $root) {
            if (preg_match('#^media/' . MediaFolder::OWNER . '\d{4}/\d{2}/[a-z0-9-]+\.(' . implode('|', self::FILE_EXTENSIONS) . ')$#', $path) && is_file($root . '/' . $path)) {
                $gone = @unlink($root . '/' . $path) && $gone;
            }
        }

        return $gone;
    }

    /**
     * Removes what a Media entry holds on disk – the image with its variants or the attachment. False when something is still there:
     * the entry then stays in Media (with a message) instead of vanishing while its file lives on.
     */
    public static function remove(string $imagePath, string $thumbPath = ''): bool
    {
        $images = Images::delete($imagePath, $thumbPath);

        return self::delete($imagePath) && $images;
    }

    public static function size(int $byteCount): string
    {
        return $byteCount >= 1048576 ? format_number($byteCount / 1048576) . ' MB' : max(1, (int) round($byteCount / 1024)) . ' kB';
    }
}
