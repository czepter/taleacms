<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * What an import archive may ask of the server (Core\SiteImport, SiteImportMedia, SiteImports, KaletaExport, Admin\Modules\Transfer).
 * An archive is untrusted: a few kilobytes of zip can inflate to gigabytes, claim sizes it does not have, hold millions of entries or
 * one endless line. The limits are generous – an export Talea writes itself (SiteExport: content.json, at most 1 GB of media, 200 MB a
 * file) is always inside them – and an operator with a very large site raises one with the environment variable TALEA_IMPORT_<NAME>
 * (docs/DEPLOYMENT.md, "Import limits"):
 *
 *   ENTRIES   entries in the archive: 200,000 (an image with its variants is 3 to 5 entries; 1 GB of media is far below)
 *   CONTENT   content.json unpacked: WpFile::MAX_BYTES (1 GB, the size of an import file itself)
 *   FILE      one media file unpacked: Files::MAX_BYTES (200 MB, what the media library takes)
 *   UNPACKED  everything that is unpacked together: content.json + SiteExport::MAX_MEDIA + 1 MB for the rest
 *   LINE      one row of content.json: 32 MB (a page or an article with all its drafts is a few MB)
 *   WHOLE     a JSON read whole: 64 MB (a Talea export laid out by hand, obsah.json of a Kaleta export)
 *   SVG       one SVG file: Svg::MAX_BYTES
 *
 * The size an archive states for an entry is never trusted: at most that many bytes plus one are copied, and a different count refuses
 * the file. Free disk space is looked at before anything is unpacked.
 */
final class ArchiveLimits
{
    private const array DEFAULTS = [
        'entries' => 200_000,
        'content' => WpFile::MAX_BYTES,
        'file' => Files::MAX_BYTES,
        'unpacked' => WpFile::MAX_BYTES + SiteExport::MAX_MEDIA + 1_048_576,
        'line' => 32 * 1_048_576,
        'whole' => 64 * 1_048_576,
        'svg' => Svg::MAX_BYTES,
    ];

    /** Free space that stays free over what is unpacked. */
    private const int RESERVE = 32 * 1_048_576;

    public const string TOO_MANY = 'The archive holds too many files.';
    public const string TOO_BIG = 'The archive is too large when unpacked.';
    public const string FILE_TOO_BIG = 'A file in the archive is too large when unpacked.';
    public const string LIES = 'The sizes in the archive are wrong: it may be damaged or crafted.';
    public const string INCOMPLETE = 'The archive could not be unpacked completely: it may be damaged, or the disk is full.';
    public const string LINE_TOO_LONG = 'The export contains a row that is too long.';
    public const string NO_SPACE = 'There is not enough free disk space to unpack the archive.';

    public static function get(string $name): int
    {
        $value = getenv('TALEA_IMPORT_' . strtoupper($name));

        return is_string($value) && ctype_digit($value) && (int) $value > 0 ? (int) $value : self::DEFAULTS[$name];
    }

    /**
     * How many entries the archive says it has, read from the end of the file (the central directory's record) without parsing the
     * directory: libzip keeps every entry in memory once it opens the file. null = the record is not where a zip has it.
     */
    public static function entryCount(string $path): ?int
    {
        $size = @filesize($path);
        $f = $size === false || $size === 0 ? false : @fopen($path, 'rb');
        if ($f === false || $size === false) {
            return null;
        }
        $tail = min($size, 22 + 65535 + 20);
        fseek($f, $size - $tail);
        $data = (string) fread($f, $tail);
        $at = strrpos($data, "PK\x05\x06");
        $count = null;
        if ($at !== false && strlen($data) >= $at + 22) {
            $count = (int) unpack('v', substr($data, $at + 10, 2))[1];
            if ($count === 0xFFFF && $at >= 20 && substr($data, $at - 20, 4) === "PK\x06\x07") { // zip64: the real count is in its own record
                fseek($f, (int) unpack('P', substr($data, $at - 12, 8))[1]);
                $record = (string) fread($f, 56);
                if (strlen($record) >= 40 && str_starts_with($record, "PK\x06\x06")) {
                    $count = (int) unpack('P', substr($record, 32, 8))[1];
                    $count = $count < 0 ? PHP_INT_MAX : $count;
                }
            }
        }
        fclose($f);

        return $count;
    }

    /**
     * Opens an archive for reading; null = it cannot be opened (or the zip extension is missing).
     *
     * @throws \RuntimeException the archive holds more entries than ENTRIES
     */
    public static function open(string $path): ?\ZipArchive
    {
        if (!class_exists(\ZipArchive::class)) {
            return null;
        }
        $count = self::entryCount($path);
        if ($count !== null && $count > self::get('entries')) {
            throw new \RuntimeException(self::TOO_MANY);
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        if ($zip->numFiles > self::get('entries')) {
            $zip->close();

            throw new \RuntimeException(self::TOO_MANY);
        }

        return $zip;
    }

    /**
     * The sizes the archive states, against the limits: content.json, and the files that would be unpacked (a media file over FILE is not one of
     * them – the media step skips it) together. Nothing is unpacked here.
     *
     * @return array{0: int, 1: int} the stated size of the content file, of everything that is unpacked
     * @throws \RuntimeException a limit is exceeded
     */
    public static function inspect(\ZipArchive $zip, string $content = 'content.json'): array
    {
        [$maxFile, $maxContent, $maxTotal] = [self::get('file'), self::get('content'), self::get('unpacked')];
        $total = 0;
        $contentSize = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $name = (string) $stat['name'];
            $size = (int) $stat['size'];
            if ($name === $content) {
                if ($size > $maxContent) {
                    throw new \RuntimeException(self::FILE_TOO_BIG);
                }
                $contentSize = $size;
                $total += $size;
            } elseif ($size <= $maxFile && ArchiveMedia::target($zip, $name) !== null) {
                $total += $size;
            }
            if ($total > $maxTotal) {
                throw new \RuntimeException(self::TOO_BIG);
            }
        }

        return [$contentSize, $total];
    }

    /** @throws \RuntimeException less than $bytes (and a reserve) is free where $folder is */
    public static function ensureSpace(string $folder, int $bytes): void
    {
        $free = @disk_free_space($folder);
        if ($free !== false && $bytes + self::RESERVE > $free) {
            throw new \RuntimeException(self::NO_SPACE);
        }
    }

    /**
     * One entry of the archive into a file. The size the entry states is the size it gets: at most that many bytes plus one are copied
     * and a different count refuses it, so an archive that inflates beyond what it says costs the server one byte more, not the disk.
     *
     * @throws \RuntimeException the entry is over $max, the sizes are false, the disk is full; $to is removed
     */
    public static function copyEntry(\ZipArchive $zip, string $name, string $to, int $max): void
    {
        $size = self::stated($zip, $name, $max);
        self::ensureSpace(dirname($to), $size);
        $in = $zip->getStream($name);
        $out = $in === false ? false : @fopen($to, 'wb');
        if ($in === false || $out === false) {
            is_resource($in) && fclose($in);
            throw new \RuntimeException(self::INCOMPLETE);
        }
        try {
            $written = stream_copy_to_stream($in, $out, $size + 1);
        } finally {
            fclose($in);
            fclose($out);
        }
        if ($written !== $size) {
            @unlink($to);

            throw new \RuntimeException($written !== false && $written > $size ? self::LIES : self::INCOMPLETE);
        }
    }

    /**
     * One entry of the archive as a string, under the same rules as copyEntry().
     *
     * @throws \RuntimeException the entry is over $max, or the sizes are false
     */
    public static function readEntry(\ZipArchive $zip, string $name, int $max): string
    {
        $size = self::stated($zip, $name, $max);
        $in = $zip->getStream($name);
        if ($in === false) {
            throw new \RuntimeException(self::INCOMPLETE);
        }
        try {
            $bytes = (string) stream_get_contents($in, $size + 1);
        } finally {
            fclose($in);
        }
        if (strlen($bytes) !== $size) {
            throw new \RuntimeException(strlen($bytes) > $size ? self::LIES : self::INCOMPLETE);
        }

        return $bytes;
    }

    private static function stated(\ZipArchive $zip, string $name, int $max): int
    {
        $stat = $zip->statName($name);
        if ($stat === false) {
            throw new \RuntimeException(self::INCOMPLETE);
        }
        if ((int) $stat['size'] > $max) {
            throw new \RuntimeException(self::FILE_TOO_BIG);
        }

        return (int) $stat['size'];
    }
}
