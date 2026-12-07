<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Backup;
use Talea\Core\RemoteBackup;

/** How long backups live (#360): local ones by count and age, off-site ones by the age of the upload; the newest one always stays. */
final class BackupRetentionTest extends TestCase
{
    private string $folder = '';

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/talea-retention-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->folder);
    }

    private function backup(string $name, int $ageDays): string
    {
        $file = $name . '.sql.gz';
        file_put_contents($this->folder . '/' . $file, 'x');
        touch($this->folder . '/' . $file, time() - $ageDays * 86400);

        return $file;
    }

    /** @return list<string> */
    private function left(): array
    {
        $files = array_map('basename', glob($this->folder . '/talea-*') ?: []);
        sort($files);

        return $files;
    }

    public function testBackupsOlderThanThirtyDaysGoButTheNewestStays(): void
    {
        $a = $this->backup('talea-20261201-000000-auto-aaaaaaaa', 2);
        $b = $this->backup('talea-20261101-000000-auto-bbbbbbbb', 31);
        $c = $this->backup('talea-20261001-000000-auto-cccccccc', 60);
        Backup::prune($this->folder);
        $this->assertSame([$a], $this->left(), 'only the one inside the age limit is left');

        $d = $this->backup('talea-20260901-000000-auto-dddddddd', 90);
        unlink($this->folder . '/' . $a);
        Backup::prune($this->folder);
        $this->assertSame([$d], $this->left(), 'a site that no longer makes backups keeps its last one, however old');
        $this->assertSame([], array_values(array_intersect([$b, $c], $this->left())), 'the others are gone');
    }

    public function testTheCountLimitStillHolds(): void
    {
        for ($i = 0; $i < 13; $i++) {
            $this->backup(sprintf('talea-20261201-0000%02d-auto-%08x', $i, $i), 0);
            touch($this->folder . '/' . sprintf('talea-20261201-0000%02d-auto-%08x', $i, $i) . '.sql.gz', time() - ($i * 60));
        }
        Backup::prune($this->folder);
        $this->assertCount(10, $this->left(), 'the ten newest');
    }

    public function testTheFileARestoreIsAboutToReadIsNeverDeleted(): void
    {
        $new = $this->backup('talea-20261201-000000-auto-aaaaaaaa', 1);
        $old = $this->backup('talea-20260101-000000-auto-bbbbbbbb', 300);
        Backup::prune($this->folder, $old);
        $this->assertEqualsCanonicalizing([$new, $old], $this->left());
    }

    public function testOffSiteCopiesAreDueByTheAgeOfTheirUpload(): void
    {
        $now = 1_800_000_000;
        $files = [
            'talea-20260101-000000-manual-aaaaaaaa.sql.gz' => $now - 120 * 86400,
            'talea-20260601-000000-manual-bbbbbbbb.sql.gz' => $now - 89 * 86400,
            'talea-20260901-000000-manual-cccccccc.sql.gz' => $now - 1 * 86400,
        ];
        $this->assertSame(['talea-20260101-000000-manual-aaaaaaaa.sql.gz'], RemoteBackup::due($files, 90, $now));
        $this->assertSame([], RemoteBackup::due($files, 0, $now), '0 = keep them all');
        $this->assertSame(['talea-20260101-000000-manual-aaaaaaaa.sql.gz', 'talea-20260601-000000-manual-bbbbbbbb.sql.gz'], RemoteBackup::due($files, 30, $now), 'oldest first');
    }

    public function testTheNewestOffSiteCopyIsNeverDue(): void
    {
        $now = 1_800_000_000;
        $this->assertSame([], RemoteBackup::due(['talea-20250101-000000-manual-aaaaaaaa.sql.gz' => $now - 900 * 86400], 30, $now), 'a target that stopped receiving backups is not emptied');
    }

    public function testOnlyNamesOfOwnBackupsAreEverDue(): void
    {
        $now = 1_800_000_000;
        $files = ['../../etc/passwd' => $now - 900 * 86400, 'media/2026/photo.jpg' => $now - 900 * 86400, 'talea-20250101-000000-manual-aaaaaaaa.sql.gz' => $now - 900 * 86400, 'talea-20261201-000000-manual-bbbbbbbb.sql.gz' => $now];
        $this->assertSame(['talea-20250101-000000-manual-aaaaaaaa.sql.gz'], RemoteBackup::due($files, 30, $now));
    }

    public function testTheFtpDeleteIsOneCommandForOneOwnBackupOverTls(): void
    {
        $options = RemoteBackup::ftpDeleteOptions('user', 'secret', '/backups/site/', 'talea-20250101-000000-manual-aaaaaaaa.sql.gz');
        $this->assertSame(['DELE backups/site/talea-20250101-000000-manual-aaaaaaaa.sql.gz'], $options[CURLOPT_QUOTE]);
        $this->assertSame(CURLUSESSL_ALL, $options[CURLOPT_USE_SSL], 'never plain FTP');
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertTrue($options[CURLOPT_NOBODY]);
        $this->assertSame('DELE talea-20250101-000000-manual-aaaaaaaa.sql.gz', RemoteBackup::ftpDeleteOptions('u', 'p', '', 'talea-20250101-000000-manual-aaaaaaaa.sql.gz')[CURLOPT_QUOTE][0]);
    }

    public function testTheFtpDeleteRefusesWhatIsNotAnOwnBackupOrCarriesASecondCommand(): void
    {
        foreach (['talea-1.sql.gz' . "\r\nRMD x", '../talea-1.sql', 'media/photo.jpg', 'talea-1.sql.gz/../../x', ''] as $name) {
            try {
                RemoteBackup::ftpDeleteOptions('u', 'p', 'folder', $name);
                $this->fail('refused: ' . json_encode($name));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        RemoteBackup::ftpDeleteOptions('u', 'p', "folder\r\nDELE x", 'talea-20250101-000000-manual-aaaaaaaa.sql.gz');
    }
}
