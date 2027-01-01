<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Files;
use Talea\Tests\Support\SharedMediaFolder;

final class FilesTest extends TestCase
{
    use SharedMediaFolder;

    /** attachments */
    public function testAttachments(): void
    {
        $this->assertTrue(Files::isAttachment('Zpráva.PDF'), 'Files: a PDF is an attachment'); // check-english: allow
        $this->assertFalse(Files::isAttachment('shell.php'), 'Files: PHP is not an attachment');
        $this->assertFalse(Files::isAttachment('shell.pdf.php'), 'Files: a double extension');
        $this->assertFalse(Files::isAttachment('x.svg') || Files::isAttachment('x.html'), 'Soubory: SVG a HTML ne'); // check-english: allow
        $this->assertSame('2 kB', Files::size(1536), 'Soubory: velikost'); // check-english: allow
        $this->assertSame('5,0 MB', \Talea\Core\Language::runWith('cs', fn () => Files::size(5 * 1048576)), 'Files::size: MB, Czech decimal comma');
    }

    /** @return string the media path of a PDF saved under the given display name, as the site import saves its documents */
    private function saved(string $name): string
    {
        $temporary = sys_get_temp_dir() . '/talea-files-' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($temporary, "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF");
        try {
            return Files::saveFile($temporary, $name)['image_path'];
        } finally {
            @unlink($temporary);
        }
    }

    public function testAFileWithAnImportedNameCanBeDeleted(): void
    {
        foreach (['Price List 2024.pdf', 'Ceník – Preisliste (neu) 2024.PDF', '%C4%8Cen%C3%ADk.pdf', '....pdf'] as $name) { // check-english: allow
            $path = $this->saved($name);
            $this->assertFileExists(TALEA_ROOT . '/' . $path, $name);
            $this->assertTrue(Files::remove($path), $name);
            $this->assertFileDoesNotExist(TALEA_ROOT . '/' . $path, $name);
        }
    }

    public function testAFileThatCannotBeRemovedIsReportedNotForgotten(): void
    {
        $path = $this->saved('stuck.pdf');
        $folder = dirname(TALEA_ROOT . '/' . $path);
        chmod($folder, 0555); // nothing can be unlinked here
        try {
            if (is_writable($folder)) {
                $this->markTestSkipped('The file system ignores the folder permissions (running as root).');
            }
            $this->assertFalse(Files::remove($path), 'the caller keeps the Media row');
            $this->assertFileExists(TALEA_ROOT . '/' . $path);
        } finally {
            chmod($folder, 0775);
        }
        $this->assertTrue(Files::remove($path));
        $this->assertTrue(Files::remove($path), 'a file that is not there is gone');
    }
}
