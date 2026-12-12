<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/**
 * Was: section 40 of tools/test.sh – off-site copies of the database and the media, incrementally, against a fake S3 (a PHP router
 * that logs the PUTs). Needs from earlier sections: media files (28) and a recent backup (39) – otherwise the first page view makes an
 * automatic backup that is uploaded as well.
 */
#[Group('site')]
final class OffSiteCopiesTest extends SiteTestCase
{
    use SiteFixtures;

    private static string $log = '';

    private function backupNow(): void
    {
        $this->adminPost('/admin.php?module=settings&action=backup', [], '/admin.php?module=settings&tab=backups');
    }

    private function puts(): string
    {
        return is_file(self::$log) ? (string) file_get_contents(self::$log) : '';
    }

    private function clearPuts(): void
    {
        file_put_contents(self::$log, '');
    }

    private function putCount(string $pattern): int
    {
        return preg_match_all($pattern, $this->puts());
    }

    private function autoBackups(): int
    {
        return count(array_filter(glob($this->site()->path('storage/backups/*')) ?: [], static fn (string $f): bool => str_contains($f, '-auto-')));
    }

    public function testFakeS3IsConfigured(): void
    {
        $site = $this->site();
        $this->uploadPhoto($site);
        $this->backupNow(); // the recent backup of the earlier sections, still without a remote target

        $dir = $site->workDir('s3');
        self::$log = $dir . '/puts.log';
        file_put_contents($dir . '/router.php', <<<'PHP'
            <?php
            $h = array_change_key_case(getallheaders());
            file_put_contents(__DIR__ . '/puts.log', $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . ' ' . strlen(file_get_contents('php://input')) . ' ' . (str_starts_with($h['authorization'] ?? '', 'AWS4-HMAC-SHA256 ') ? 'signed' : 'unsigned') . "\n", FILE_APPEND);
            http_response_code(200); return true;
            PHP);
        $port = $site->startPhp($dir, 'router.php');
        $this->clearPuts();
        foreach (['remote_backup' => 's3', 'backup_host' => 's3.example.com', 'backup_user' => 'AKIDTEST', 'backup_password' => 'tajne-s3', 'backup_folder' => 'talea-backups',
            'backup_region' => 'eu-central-1', 'backup_test_url' => 'http://127.0.0.1:' . $port, 'backup_media' => '1', 'remote_media_status' => ''] as $key => $value) {
            $site->setting($key, $value);
        }
        @unlink($site->path('storage/backups/media-copy.json'));

        $this->assertSame('s3', $site->settingValue('remote_backup'), 'the fake S3 is configured');
    }

    #[Depends('testFakeS3IsConfigured')]
    public function testTheBackupAndEveryMediaFileAreUploadedSigned(): void
    {
        $site = $this->site();
        $mediaFiles = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($site->path('media'), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = $file->getFilename();
            $mediaFiles += $file->isFile() && $name[0] !== '.' && !str_ends_with($name, '.php') ? 1 : 0;
        }
        $this->assertGreaterThan(0, $mediaFiles, 'the site has media files');
        $this->backupNow();

        $this->assertSame(1, $this->putCount('#^PUT /talea-backups/talea-.*\.sql#m'), 'the backup is uploaded once');
        $this->assertSame($mediaFiles, $this->putCount('#^PUT /talea-backups/media/#m'), 'every media file is uploaded');
        $this->assertSame(0, $this->putCount('/unsigned/'), 'every request is signed');
        $this->assertSame('ok|0', implode('|', array_slice(explode('|', (string) $site->value("SELECT value FROM tl_settings WHERE name = 'remote_media_status'")), -2)), 'media status: complete');
        $this->assertPage('/admin.php?module=settings&tab=backups', 200, 'Media: the copy is complete', message: 'Backups show the media copy');
    }

    #[Depends('testTheBackupAndEveryMediaFileAreUploadedSigned')]
    public function testOnlyNewMediaIsCopiedAgain(): void
    {
        $site = $this->site();
        $this->clearPuts();
        $this->backupNow();
        $this->assertSame(0, $this->putCount('#^PUT /talea-backups/media/#m'), 'the next backup uploads no unchanged media');

        mkdir($site->path('media/2026/09'), 0775, true);
        file_put_contents($site->path('media/2026/09/novy-soubor.txt'), "novy\n");
        $this->clearPuts();
        $site->setting('media_sync_check', '0');
        $site->runTasks();

        $this->assertSame('PUT /talea-backups/media/2026/09/novy-soubor.txt 5 signed', trim($this->puts()), 'cron copies only the new file');
    }

    #[Depends('testOnlyNewMediaIsCopiedAgain')]
    public function testAutomaticBackupIsDailyWhenSomethingChangedOtherwiseWeekly(): void
    {
        $site = $this->site();
        $site->setting('auto_backups', '1');
        $site->setting('remote_backup', 'off');
        $site->exec("INSERT INTO tl_change_log (created_at, module, action) VALUES (NOW(), 'test', 'change')");
        $age = static function () use ($site): void {
            foreach (glob($site->path('storage/backups/talea-*')) ?: [] as $file) {
                touch($file, time() - 2 * 86400);
            }
        };
        $age();
        $before = $this->autoBackups();
        $site->admin()->get('/admin.php');
        $this->assertSame($before, $this->autoBackups(), 'an admin page view makes no backup (#337)');
        $site->runTasks();
        $this->assertSame($before + 1, $this->autoBackups(), 'a change since the last backup (older than a day) makes a new automatic one in the background job');

        $age();
        $site->exec('UPDATE tl_change_log SET created_at = NOW() - INTERVAL 3 DAY WHERE created_at > NOW() - INTERVAL 3 DAY');
        $site->exec('UPDATE tl_enquiries SET created_at = NOW() - INTERVAL 3 DAY WHERE created_at > NOW() - INTERVAL 3 DAY');
        $site->runTasks();
        $this->assertSame($before + 1, $this->autoBackups(), 'without a change no new backup before the week is over');
    }

    #[Depends('testAutomaticBackupIsDailyWhenSomethingChangedOtherwiseWeekly')]
    public function testAFailedCopyIsRecordedWithoutItsSecrets(): void
    {
        $site = $this->site();
        $dir = $site->workDir('s3-denied');
        file_put_contents($dir . '/router.php', <<<'PHP'
            <?php
            http_response_code(403);
            echo '<Error><Message>Denied for AKIDTEST with tajne-s3 to owner@example.com</Message></Error>';
            return true;
            PHP);
        $port = $site->startPhp($dir, 'router.php');
        foreach (['remote_backup' => 's3', 'backup_host' => 's3.example.com', 'backup_user' => 'AKIDTEST', 'backup_password' => 'tajne-s3', 'backup_folder' => 'talea-backups',
            'backup_region' => 'eu-central-1', 'backup_test_url' => 'http://127.0.0.1:' . $port, 'backup_media' => '1', 'remote_media_status' => ''] as $key => $value) {
            $site->setting($key, $value);
        }
        $site->exec("DELETE FROM tl_events WHERE type = 'backup.failed'");
        $this->backupNow();

        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_events WHERE type = 'backup.failed' AND data LIKE '%\"offsite\":true%'"), 'a failed manual copy is a backup failure');
        $row = $site->rows("SELECT message, data FROM tl_events WHERE type = 'backup.failed'")[0];
        $status = (string) $site->value("SELECT value FROM tl_settings WHERE name = 'remote_backup_status'");
        foreach (['AKIDTEST', 'tajne-s3', 'owner@example.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $row['message'] . $row['data'] . $status);
        }

        // the media copy: one event when it starts failing, none for every retry
        $site->exec("DELETE FROM tl_events WHERE type = 'backup.failed'");
        mkdir($site->path('media/2026/10'), 0775, true);
        file_put_contents($site->path('media/2026/10/denied.txt'), "denied\n");
        $site->setting('remote_media_status', date('Y-m-d H:i') . '|ok|0');
        foreach ([1, 2] as $run) {
            $site->setting('media_sync_check', '0');
            $site->runTasks();
        }
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_events WHERE type = 'backup.failed' AND data LIKE '%\"media\":true%'"), 'a failing media copy is recorded once');
    }

    /** One file the storage refuses does not stop the others: after three tries it is left out, named to the administrator and tried daily or when it changes. */
    #[Depends('testAFailedCopyIsRecordedWithoutItsSecrets')]
    public function testOneRefusedFileDoesNotStopTheCopy(): void
    {
        $site = $this->site();
        $dir = $site->workDir('s3-picky');
        self::$log = $dir . '/puts.log';
        file_put_contents($dir . '/router.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/puts.log', $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);
            if (str_contains($_SERVER['REQUEST_URI'], 'refused') && $_SERVER['REQUEST_METHOD'] === 'PUT') {
                http_response_code(403);
                echo '<Error><Code>AccessDenied</Code><Message>Not this one</Message></Error>';
                return true;
            }
            http_response_code($_SERVER['REQUEST_METHOD'] === 'DELETE' ? 204 : 200);
            return true;
            PHP);
        $port = $site->startPhp($dir, 'router.php');
        mkdir($site->path('media/2026/11'), 0775, true);
        file_put_contents($site->path('media/2026/11/a-refused.txt'), "refused\n");
        file_put_contents($site->path('media/2026/11/b-fine.txt'), "fine\n");
        $site->setting('auto_backups', '0');
        $site->setting('backup_test_url', 'http://127.0.0.1:' . $port);
        $site->setting('remote_media_status', '');
        @unlink($site->path('storage/backups/media-copy.json')); // without the failure notes of the outage before
        $site->exec("DELETE FROM tl_events WHERE type = 'backup.failed'");
        $run = function () use ($site): string {
            $this->clearPuts();
            $site->setting('media_sync_check', '0');
            $site->runTasks();

            return $this->puts();
        };
        $status = static fn (): string => substr((string) strstr((string) $site->value("SELECT value FROM tl_settings WHERE name = 'remote_media_status'"), '|'), 1);

        $first = $run();
        $this->assertStringContainsString('PUT /talea-backups/media/2026/11/b-fine.txt', $first, 'the file behind the refused one is copied in the same run');
        $this->assertStringContainsString('PUT /talea-backups/media/talea-check.tmp', $first, 'the storage is asked whether it takes files at all');
        $this->assertStringContainsString('rejected the upload (code 403)', $status());
        $run();
        $run();
        $this->assertSame('ok, 1 file(s) could not be copied|0', $status(), 'left out after three tries');
        $this->assertStringNotContainsString('a-refused', $run(), 'and not tried again on every run');
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_events WHERE type = 'backup.failed'"), 'one event when it started failing');

        $this->assertPage('/admin.php?module=settings&tab=backups', 200, 'Media: 1 file(s) could not be copied, the first is media/2026/11/a-refused.txt', message: 'Settings → Backups names the file');
        $this->assertPage('/admin.php?module=status', 200, 'media: 1 file(s) could not be copied, the first is media/2026/11/a-refused.txt', message: 'System status names it');
        $health = $site->mcpText('get_health', []);
        $this->assertStringContainsString('media: 1 file(s) could not be copied', $health);
        $this->assertStringNotContainsString('a-refused', $health, 'a file name does not leave the site');

        $manifest = json_decode((string) file_get_contents($site->path('storage/backups/media-copy.json')), true);
        $manifest['failed']['media/2026/11/a-refused.txt']['last'] = time() - 90000;
        file_put_contents($site->path('storage/backups/media-copy.json'), json_encode($manifest));
        $this->assertStringContainsString('a-refused', $run(), 'a day later it is tried again');

        file_put_contents($site->path('media/2026/11/a-refused.txt'), "changed and longer\n");
        $this->assertStringContainsString('a-refused', $run(), 'a changed file starts again');

        $run();
        $run();
        $this->clearPuts();
        $this->backupNow();
        $this->assertStringContainsString('a-refused', $this->puts(), 'Create backup now tries left-out files again');
    }

    /** A storage that takes nothing is the storage's problem: no file is given up for it, however long it lasts. */
    #[Depends('testOneRefusedFileDoesNotStopTheCopy')]
    public function testAStorageThatRefusesEverythingUsesUpNoTries(): void
    {
        $site = $this->site();
        $dir = $site->workDir('s3-shut');
        file_put_contents($dir . '/router.php', "<?php http_response_code(403); echo '<Error><Code>AccessDenied</Code></Error>'; return true;");
        $site->setting('backup_test_url', 'http://127.0.0.1:' . $site->startPhp($dir, 'router.php'));
        foreach (['c', 'd', 'e', 'f'] as $name) {
            file_put_contents($site->path('media/2026/11/' . $name . '.txt'), $name . "\n");
        }
        for ($i = 0; $i < 5; $i++) {
            $site->setting('media_sync_check', '0');
            $site->runTasks();
        }

        $manifest = json_decode((string) file_get_contents($site->path('storage/backups/media-copy.json')), true);
        $this->assertSame([0], array_values(array_unique(array_column(array_diff_key($manifest['failed'], ['media/2026/11/a-refused.txt' => 1]), 'tries'))), 'no try counted');
    }
}
