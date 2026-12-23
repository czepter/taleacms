<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\ArchiveLimits;
use Talea\Core\KaletaExport;
use Talea\Core\Settings;
use Talea\Core\SiteImport;
use Talea\Core\SiteImports;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * An archive cannot make the import unpack without bounds (docs/DEPLOYMENT.md, "Import limits"): the entries, the size of content.json,
 * of one file and of everything together, the length of a row, and the sizes an archive claims for itself. The archives are made here,
 * a few kilobytes of zeros, and the limits are lowered with TALEA_IMPORT_* so that nothing big is ever written.
 */
#[CoversClass(SiteImport::class)]
#[CoversClass(SiteImports::class)]
#[CoversClass(KaletaExport::class)]
#[CoversClass(ArchiveLimits::class)]
final class SiteImportLimitsTest extends DatabaseTestCase
{
    private const array KNOBS = ['ENTRIES', 'CONTENT', 'FILE', 'UNPACKED', 'LINE', 'WHOLE', 'SVG'];

    private string $folder = '';

    /** @var list<string> media folders this test made */
    private array $media = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir() . '/talea-limits-' . bin2hex(random_bytes(6));
        mkdir($this->folder, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (self::KNOBS as $knob) {
            putenv('TALEA_IMPORT_' . $knob);
        }
        foreach ([$this->folder, ...array_map(static fn (string $m): string => TALEA_ROOT . '/media/' . $m, $this->media)] as $dir) {
            foreach (glob($dir . '/{,*/}{,.}*', GLOB_BRACE) ?: [] as $path) {
                is_file($path) && @unlink($path);
            }
            foreach (glob($dir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
                @rmdir($sub);
            }
            @rmdir($dir);
        }
        parent::tearDown();
    }

    private function limit(string $knob, int $value): void
    {
        putenv('TALEA_IMPORT_' . $knob . '=' . $value);
    }

    private function content(string $extraRow = ''): string
    {
        return '{"format":"talea-export","format_version":3,"talea":"' . TALEA_VERSION . '","created_at":"2026-01-01T00:00:00+00:00","settings":{"site_name":"Limits"},' . "\n"
            . '"pages":[' . "\n"
            . '{"public_id":"11111111-1111-4111-8111-111111111111","title":"Home","slug":"home"}' . ($extraRow !== '' ? ',' : '') . "\n"
            . ($extraRow !== '' ? $extraRow . "\n" : '')
            . "]\n}\n";
    }

    /** A zip with honest sizes. @param array<string, string> $entries name => bytes */
    private function zip(array $entries, string $file = 'export.zip'): string
    {
        $path = $this->folder . '/' . $file;
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();

        return $path;
    }

    /** A zip whose headers claim another size than the data has. @param array<string, array{0: string, 1: int}> $entries name => [the real bytes, the size the archive claims] */
    private function lyingZip(array $entries, string $file = 'export.zip'): string
    {
        $local = '';
        $central = '';
        foreach ($entries as $name => [$bytes, $claimed]) {
            $data = (string) gzdeflate($bytes, 9);
            $crc = (int) hexdec(hash('crc32b', $bytes));
            $offset = strlen($local);
            $local .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, 0, 0x21, $crc, strlen($data), $claimed, strlen($name), 0) . $name . $data;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, 0, 0x21, $crc, strlen($data), $claimed, strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        $path = $this->folder . '/' . $file;
        file_put_contents($path, $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), strlen($local), 0));

        return $path;
    }

    /** @return array<string, mixed> */
    private function prepare(string $file = 'export.zip'): array
    {
        $state = SiteImport::newState($file, $this->folder);
        SiteImport::prepare($state);

        return $state;
    }

    /** What prepare() refuses leaves nothing of its own behind: no working folder content, no half-written content.json. */
    private function assertNoLeftovers(): void
    {
        $work = glob($this->folder . '/talea-*/*') ?: [];
        $this->assertSame([], $work, 'nothing is left in the working folder');
    }

    private function assertRefused(string $file, string $why): void
    {
        $refused = null;
        try {
            $this->prepare($file);
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }
        $this->assertNotNull($refused, $why . ': the import was not refused');
        $this->assertNotSame('', $refused, $why);
        $this->assertNoLeftovers();
    }

    public function testAnOrdinaryExportIsPrepared(): void
    {
        $this->zip(['content.json' => $this->content(), 'README.txt' => 'x', 'media/limits-test/a.png' => 'png', 'media/limits-test/b.png' => 'png']);

        $state = $this->prepare();

        $this->assertSame(['pages' => 1], $state['counts']);
        $this->assertSame(2, $state['media_total']);
    }

    public function testAContentFileBeyondTheLimitIsRefusedBeforeItIsUnpacked(): void
    {
        $this->limit('CONTENT', 65536);
        $this->zip(['content.json' => $this->content('{"public_id":"22222222-2222-4222-8222-222222222222","text":"' . str_repeat('a', 200000) . '"}')]);

        $this->assertRefused('export.zip', 'content.json over the limit');
    }

    public function testTooManyEntriesAreRefused(): void
    {
        $this->limit('ENTRIES', 50);
        $entries = ['content.json' => $this->content()];
        for ($i = 0; $i < 80; $i++) {
            $entries['media/limits-test/f' . $i . '.png'] = 'x';
        }
        $this->zip($entries);

        $this->assertRefused('export.zip', 'more entries than the limit');
    }

    public function testTheSumOfWhatIsUnpackedIsLimited(): void
    {
        $this->limit('UNPACKED', 100000);
        $entries = ['content.json' => $this->content()];
        foreach (['a', 'b', 'c'] as $name) {
            $entries['media/limits-test/' . $name . '.png'] = str_repeat("\0", 60000); // each file alone is fine, together they are not
        }
        $this->zip($entries);

        $this->assertRefused('export.zip', 'the sum over the limit');
    }

    public function testASizeTheArchiveClaimsFalselyIsNotTrusted(): void
    {
        $this->lyingZip(['content.json' => [$this->content('{"public_id":"22222222-2222-4222-8222-222222222222","text":"' . str_repeat('a', 400000) . '"}'), 600]]);

        $this->assertRefused('export.zip', 'content.json bigger than the archive says');
    }

    public function testARowLongerThanTheLimitIsRefused(): void
    {
        $this->limit('LINE', 65536);
        $this->limit('WHOLE', 131072); // a file laid out by hand is read whole only up to this size
        $this->zip(['content.json' => $this->content('{"public_id":"22222222-2222-4222-8222-222222222222","text":"' . str_repeat('a', 200000) . '"}')]);

        $this->assertRefused('export.zip', 'a row over the limit in a file too large to read whole');
    }

    public function testAPlainJsonExportBeyondTheLimitIsRefused(): void
    {
        $this->limit('CONTENT', 65536);
        file_put_contents($this->folder . '/export.json', $this->content('{"public_id":"22222222-2222-4222-8222-222222222222","text":"' . str_repeat('a', 200000) . '"}'));

        $this->assertRefused('export.json', 'a JSON file over the limit');
    }

    public function testAKaletaExportBeyondTheLimitIsRefused(): void
    {
        $this->limit('WHOLE', 131072);
        $kaleta = json_encode(['format' => 'kaleta-export', 'verze_formatu' => 2, 'kaleta' => '3.7', 'vytvoreno' => '2026-01-01', 'nastaveni' => ['site_name' => 'Old', 'padding' => str_repeat('a', 300000)]]);
        $this->zip(['obsah.json' => (string) $kaleta]);

        $this->assertRefused('export.zip', 'obsah.json over the limit');
        $this->assertFileDoesNotExist($this->folder . '/export.zip.converted');
    }

    public function testASiteImportOfAnArchiveWithTooManyFilesIsRefused(): void
    {
        $this->limit('ENTRIES', 50);
        $entries = ['content.json' => $this->content()];
        for ($i = 0; $i < 80; $i++) {
            $entries['media/limits-test/f' . $i . '.png'] = 'x';
        }
        $path = $this->zip($entries);

        $refused = null;
        try {
            SiteImports::looksLikeExport($path, 'zip');
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }
        $this->assertNotNull($refused, 'the upload was not refused');
        $this->assertStringContainsString('too many files', (string) $refused);
    }

    public function testTheEntriesAreCountedFromTheEndOfTheFile(): void
    {
        $entries = ['content.json' => $this->content()];
        for ($i = 0; $i < 120; $i++) {
            $entries['media/limits-test/f' . $i . '.png'] = 'x';
        }
        $path = $this->zip($entries);

        $this->assertSame(121, ArchiveLimits::entryCount($path), 'read from the record at the end, without opening the archive');
        $this->assertNull(ArchiveLimits::entryCount($this->folder . '/missing.zip'));
    }

    public function testNotEnoughRoomIsRefusedBeforeAnythingIsUnpacked(): void
    {
        $refused = null;
        try {
            ArchiveLimits::ensureSpace($this->folder, PHP_INT_MAX >> 1);
        } catch (\RuntimeException $e) {
            $refused = $e->getMessage();
        }

        $this->assertSame(ArchiveLimits::NO_SPACE, $refused);
        ArchiveLimits::ensureSpace($this->folder, 1024); // a little is always there
    }

    /** The media step: a file over the limit, one that is bigger than the archive says and an SVG over the limit are skipped and counted; the others come in. */
    public function testTheMediaStepSkipsWhatIsTooLargeAndKeepsTheRest(): void
    {
        $this->limit('FILE', 50000);
        $this->limit('SVG', 50000);
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $this->media[] = 'limits-test';
        $this->zip(['content.json' => $this->content(), 'media/limits-test/ok.png' => $png,
            'media/limits-test/big.png' => $png . str_repeat("\0", 100000), 'media/limits-test/big.svg' => '<svg xmlns="http://www.w3.org/2000/svg">' . str_repeat(' ', 100000) . '</svg>']);
        $state = $this->prepare();
        $state['phase'] = 'media';

        $import = new SiteImport($this->db(), new Settings($this->db()), 1);
        $import->importMedia($state);

        $this->assertSame(1, $state['media']['saved'], 'the file within the limits is saved');
        $this->assertSame(2, $state['media']['skipped'], 'the two that are too large are skipped and reported');
        $this->assertFileExists(TALEA_ROOT . '/media/limits-test/ok.png');
        $this->assertFileDoesNotExist(TALEA_ROOT . '/media/limits-test/big.png');
        $this->assertFileDoesNotExist(TALEA_ROOT . '/media/limits-test/big.svg');
        $this->assertSame([], glob($this->folder . '/talea-*/media-*.tmp') ?: [], 'no half-written file is left');
    }

    public function testAMediaFileBiggerThanTheArchiveSaysIsSkipped(): void
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $this->media[] = 'limits-test';
        $this->lyingZip(['content.json' => [$this->content(), strlen($this->content())], 'media/limits-test/liar.png' => [$png . str_repeat("\0", 300000), strlen($png)]]);
        $state = $this->prepare();
        $state['phase'] = 'media';

        (new SiteImport($this->db(), new Settings($this->db()), 1))->importMedia($state);

        $this->assertSame(1, $state['media']['skipped'], 'a file that is not the size the archive says is skipped');
        $this->assertFileDoesNotExist(TALEA_ROOT . '/media/limits-test/liar.png');
        $this->assertSame([], glob($this->folder . '/talea-*/media-*.tmp') ?: []);
    }
}
