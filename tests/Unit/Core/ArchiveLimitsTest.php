<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Talea\Core\ArchiveLimits;

/**
 * The entry count is read from the end of the file before libzip opens the archive (it keeps the whole directory in memory). Every
 * end record libzip may take is counted, the record has to end the file, and a count that only zip64 can carry needs zip64.
 */
#[CoversClass(ArchiveLimits::class)]
#[RequiresPhpExtension('zip')]
final class ArchiveLimitsTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/talea-entries-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0775, true);
    }

    protected function tearDown(): void
    {
        putenv('TALEA_IMPORT_ENTRIES');
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->folder);
    }

    /** An archive of $count small entries, with an optional comment (written into the end record by hand: libzip refuses binary ones). */
    private function zip(int $count, ?string $comment = null): string
    {
        $path = $this->folder . '/' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        for ($i = 0; $i < $count; $i++) {
            $zip->addFromString('f' . $i, '');
        }
        $zip->close();
        if ($comment !== null) {
            $bytes = (string) file_get_contents($path);
            file_put_contents($path, substr($bytes, 0, -2) . pack('v', strlen($comment)) . $comment);
        }

        return $path;
    }

    /** An end record: entries on this disk and in total, directory size and offset, comment length. */
    private static function record(int $entries, int $size = 0, int $offset = 0, int $comment = 0): string
    {
        return "PK\x05\x06" . pack('vvvvVVv', 0, 0, $entries, $entries, $size, $offset, $comment);
    }

    private function file(string $bytes): string
    {
        $path = $this->folder . '/' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($path, $bytes);

        return $path;
    }

    private static function refusal(callable $call): ?string
    {
        try {
            $call();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public function testAnArchiveWithACommentIsCounted(): void
    {
        $path = $this->zip(30, 'Exported by hand');

        $this->assertSame(30, ArchiveLimits::entryCount($path));
        $zip = ArchiveLimits::open($path);
        $this->assertInstanceOf(\ZipArchive::class, $zip);
        $this->assertSame(30, $zip->numFiles);
        $zip->close();
    }

    public function testARecordInsideTheCommentDoesNotReplaceTheRealCount(): void
    {
        $path = $this->zip(50, self::record(1));

        $this->assertSame(50, ArchiveLimits::entryCount($path), 'libzip reads the first record, the comment holds the second');
        $zip = ArchiveLimits::open($path);
        $this->assertInstanceOf(\ZipArchive::class, $zip);
        $this->assertSame(50, $zip->numFiles, 'the count libzip took');
        $zip->close();
        putenv('TALEA_IMPORT_ENTRIES=10');
        $this->assertSame(ArchiveLimits::TOO_MANY, self::refusal(static fn () => ArchiveLimits::open($path)));
    }

    public function testARecordAfterTheArchiveDoesNotReplaceTheRealCount(): void
    {
        $path = $this->zip(50);
        file_put_contents($path, self::record(1), FILE_APPEND);

        $this->assertSame(50, ArchiveLimits::entryCount($path));
    }

    public function testARecordThatDoesNotEndTheFileIsNotAnArchive(): void
    {
        $path = $this->zip(5);
        file_put_contents($path, str_repeat("\0", 40), FILE_APPEND);

        $this->assertNull(ArchiveLimits::entryCount($path));
        $this->assertNull(ArchiveLimits::open($path));
    }

    public function testATruncatedArchiveIsNotAnArchive(): void
    {
        $bytes = (string) file_get_contents($this->zip(5));

        $this->assertNull(ArchiveLimits::entryCount($this->file(substr($bytes, 0, -10))));
        $this->assertNull(ArchiveLimits::open($this->file(substr($bytes, 0, -10))));
        $this->assertNull(ArchiveLimits::entryCount($this->file(substr($bytes, 0, 15))));
        $this->assertNull(ArchiveLimits::entryCount($this->file('')));
    }

    public function testAnEmptyArchiveHoldsNothing(): void
    {
        $path = $this->file(self::record(0));

        $this->assertSame(0, ArchiveLimits::entryCount($path));
        $zip = ArchiveLimits::open($path);
        $this->assertInstanceOf(\ZipArchive::class, $zip);
        $this->assertSame(0, $zip->numFiles);
    }

    public function testTheZip64MarkWithoutZip64IsRefused(): void
    {
        $this->assertSame(ArchiveLimits::LIES, self::refusal(fn () => ArchiveLimits::entryCount($this->file(self::record(0xFFFF)))));
        $inComment = $this->zip(3, self::record(0xFFFF));
        $this->assertSame(ArchiveLimits::LIES, self::refusal(static fn () => ArchiveLimits::open($inComment)));
    }

    public function testAZip64LocatorThatPointsNowhereIsRefused(): void
    {
        $locator = "PK\x06\x07" . pack('VPV', 0, 1 << 40, 1);
        $this->assertSame(ArchiveLimits::LIES, self::refusal(fn () => ArchiveLimits::entryCount($this->file($locator . self::record(0xFFFF)))));
        $negative = "PK\x06\x07" . pack('VPV', 0, -5, 1);
        $this->assertSame(ArchiveLimits::LIES, self::refusal(fn () => ArchiveLimits::entryCount($this->file($negative . self::record(0xFFFF)))));
        $wrong = str_repeat("\0", 56) . "PK\x06\x07" . pack('VPV', 0, 0, 1);
        $this->assertSame(ArchiveLimits::LIES, self::refusal(fn () => ArchiveLimits::entryCount($this->file($wrong . self::record(0xFFFF)))));
    }

    public function testAZip64ArchiveIsCountedFromItsOwnRecord(): void
    {
        $path = $this->zip(0x10000); // libzip writes zip64 from 65,535 entries on

        $this->assertSame(0x10000, ArchiveLimits::entryCount($path));
        $zip = ArchiveLimits::open($path);
        $this->assertInstanceOf(\ZipArchive::class, $zip);
        $this->assertSame(0x10000, $zip->numFiles);
        $zip->close();
        putenv('TALEA_IMPORT_ENTRIES=1000');
        $this->assertSame(ArchiveLimits::TOO_MANY, self::refusal(static fn () => ArchiveLimits::open($path)));
    }
}
