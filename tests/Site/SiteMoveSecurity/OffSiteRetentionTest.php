<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * Off-site copies are pruned (#360): after an upload the copies this site uploaded earlier and that are older than the setting
 * `remote_backup_keep_days` are deleted from the target; a copy is forgotten only when the target confirms the delete, a file the site
 * did not upload is never touched, 0 keeps everything. The target is a fake S3 (a PHP router) that logs every request.
 */
#[Group('site')]
final class OffSiteRetentionTest extends SiteTestCase
{
    use SiteFixtures;

    private string $dir = '';

    private function target(int $keepDays): void
    {
        $site = $this->site();
        $this->dir = $site->workDir('s3-retention');
        file_put_contents($this->dir . '/router.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/requests.log', $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);
            if ($_SERVER['REQUEST_METHOD'] === 'DELETE' && is_file(__DIR__ . '/deny')) {
                http_response_code(403); return true;
            }
            http_response_code($_SERVER['REQUEST_METHOD'] === 'DELETE' ? 204 : 200); return true;
            PHP);
        $port = $site->startPhp($this->dir, 'router.php');
        foreach (['remote_backup' => 's3', 'backup_host' => 's3.example.com', 'backup_user' => 'AKIDTEST', 'backup_password' => 'tajne-s3', 'backup_folder' => 'talea-backups',
            'backup_region' => 'eu-central-1', 'backup_test_url' => 'http://127.0.0.1:' . $port, 'backup_media' => '0', 'remote_backup_keep_days' => (string) $keepDays] as $key => $value) {
            $site->setting($key, $value);
        }
        @unlink($this->dir . '/requests.log');
    }

    /** @param array<string, int> $files name => age in days */
    private function uploadedBefore(array $files): void
    {
        $manifest = ['target' => sha1('s3|s3.example.com|talea-backups'), 'files' => []];
        foreach ($files as $name => $days) {
            $manifest['files'][$name] = time() - $days * 86400;
        }
        @mkdir($this->site()->path('storage/backups'), 0775, true);
        file_put_contents($this->site()->path('storage/backups/offsite-copies.json'), json_encode($manifest));
    }

    /** @return array<string, int> */
    private function manifest(): array
    {
        $json = json_decode((string) @file_get_contents($this->site()->path('storage/backups/offsite-copies.json')), true);

        return is_array($json) ? $json['files'] : [];
    }

    private function requests(): string
    {
        return is_file($this->dir . '/requests.log') ? (string) file_get_contents($this->dir . '/requests.log') : '';
    }

    private function backupNow(): void
    {
        $this->adminPost('/admin.php?module=settings&action=backup', [], '/admin.php?module=settings&tab=backups');
    }

    public function testOldCopiesThisSiteUploadedAreDeletedAfterAnUploadAndNothingElse(): void
    {
        $this->target(90);
        $this->uploadedBefore([
            'talea-20260101-000000-manual-aaaaaaaa.sql.gz' => 120,
            'talea-20260801-000000-manual-bbbbbbbb.sql.gz' => 5,
        ]);
        $this->backupNow();

        $requests = $this->requests();
        $this->assertStringContainsString('DELETE /talea-backups/talea-20260101-000000-manual-aaaaaaaa.sql.gz', $requests, 'the old copy is deleted');
        $this->assertSame(1, substr_count($requests, 'DELETE '), 'one delete only');
        $this->assertStringNotContainsString('bbbbbbbb', $requests, 'a recent copy stays');
        $this->assertStringNotContainsString('DELETE /talea-backups/media', $requests);
        $this->assertArrayNotHasKey('talea-20260101-000000-manual-aaaaaaaa.sql.gz', $this->manifest(), 'it leaves the list once the target confirmed');
        $this->assertArrayHasKey('talea-20260801-000000-manual-bbbbbbbb.sql.gz', $this->manifest());
        $this->assertSame(1, (int) $this->site()->value("SELECT COUNT(*) FROM tl_events WHERE type = 'backup.pruned'"), 'the number deleted is reported');
    }

    public function testACopyTheTargetDidNotConfirmStaysOnTheListAndIsTriedAgain(): void
    {
        $this->target(90);
        $old = 'talea-20260102-000000-manual-cccccccc.sql.gz';
        $this->uploadedBefore([$old => 200]);
        touch($this->dir . '/deny'); // 403 on every delete
        $this->backupNow();

        $this->assertStringContainsString('DELETE /talea-backups/' . $old, $this->requests(), 'a delete was tried');
        $this->assertArrayHasKey($old, $this->manifest(), 'a refused delete is not counted: the copy stays on the list');
        $reported = (int) $this->site()->value("SELECT COUNT(*) FROM tl_events WHERE type = 'backup.pruned'");

        unlink($this->dir . '/deny');
        @unlink($this->dir . '/requests.log');
        sleep(1);
        $this->backupNow();
        $this->assertStringContainsString('DELETE /talea-backups/' . $old, $this->requests(), 'tried again at the next backup');
        $this->assertArrayNotHasKey($old, $this->manifest());
        $this->assertSame($reported + 1, (int) $this->site()->value("SELECT COUNT(*) FROM tl_events WHERE type = 'backup.pruned'"), 'only the confirmed delete is reported');
    }

    public function testZeroKeepsEveryCopyAndAFileThatIsNotOnTheListIsNeverDeleted(): void
    {
        $this->target(0);
        $this->uploadedBefore(['talea-20250101-000000-manual-dddddddd.sql.gz' => 900]);
        $this->backupNow();
        $this->assertStringNotContainsString('DELETE', $this->requests(), '0 = keep them all');

        // a file that was never uploaded by this site is not on the list: not even a very old one is asked for
        $this->site()->setting('remote_backup_keep_days', '30');
        @unlink($this->dir . '/requests.log');
        sleep(1);
        $this->backupNow();
        $requests = $this->requests();
        $this->assertStringContainsString('DELETE /talea-backups/talea-20250101-000000-manual-dddddddd.sql.gz', $requests, 'a listed old copy goes');
        $this->assertSame(1, substr_count($requests, 'DELETE '), 'and nothing else: the target may hold other files this site never saw');
    }

    public function testAnotherTargetStartsANewList(): void
    {
        $this->target(30);
        $this->uploadedBefore(['talea-20250101-000000-manual-eeeeeeee.sql.gz' => 900]);
        $this->site()->setting('backup_folder', 'another-bucket'); // the list belongs to the old target
        $this->backupNow();
        $this->assertStringNotContainsString('DELETE', $this->requests(), 'what was uploaded to another place is not deleted here');
    }
}
