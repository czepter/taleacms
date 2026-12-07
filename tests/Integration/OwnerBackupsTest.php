<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Backup;
use Talea\Core\Migrator;
use Talea\Core\OwnerFiles;
use Talea\Core\Owners;
use Talea\Core\Sites;
use Talea\Tests\Support\DatabaseTestCase;

/** A client's own backups: only its tables, in a folder of its own, restored without touching anybody else. */
#[CoversClass(OwnerFiles::class)]
#[CoversClass(Backup::class)]
final class OwnerBackupsTest extends DatabaseTestCase
{
    private static bool $made = false;

    /** @var list<string> */
    private static array $files = [];

    protected function setUp(): void
    {
        if (!self::$made) {
            try {
                $config = $this->dbConfig();
            } catch (\LogicException) {
                $config = null;
            }
            if ($config !== null) {
                putenv('TALEA_MULTISITE=1');
                putenv('TALEA_OWNERS=1');
                $db = $this->db();
                Owners::add($db, 'Beta', 'organisation', 'b@beta.example');
                Owners::add($db, 'Gamma', 'organisation', 'g@gamma.example');
                Owners::provisionPending($db, $config);
                Sites::add($db->forOwner('tlb_'), 'Beta two', 'two');
                Migrator::migrate($config);
                $db->forOwner('tlb_')->run('UPDATE {sites} SET ready_at = ? WHERE ready_at IS NULL', [date('Y-m-d H:i:s')]);
                putenv('TALEA_OWNERS');
                putenv('TALEA_MULTISITE');
                self::$made = true;
            }
        }
        parent::setUp();
        putenv('TALEA_MULTISITE=1');
        putenv('TALEA_OWNERS=1');
        Sites::forgetCurrent();
    }

    protected function tearDown(): void
    {
        putenv('TALEA_OWNERS');
        putenv('TALEA_MULTISITE');
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$files as $file) {
            is_file($file) && @unlink($file);
        }
        self::$files = [];
        self::$made = false;
        Sites::forgetCurrent();
        parent::tearDownAfterClass();
    }

    private function setting(\Talea\Core\Db $db, string $value): void
    {
        $db->upsert('settings', ['name' => 'owner_note', 'value' => $value], ['name']);
    }

    private function read(string $path): string
    {
        return (string) (str_ends_with($path, '.gz') ? gzdecode((string) file_get_contents($path)) : file_get_contents($path));
    }

    public function testABackupHoldsOnlyTheOwnersTablesInItsOwnFolder(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $file = Backup::createForOwner($beta);
        $path = Backup::pathForOwner($beta, $file) ?? '';
        self::$files[] = $path;
        $this->assertSame(OwnerFiles::folder($beta) . '/' . $file, $path);
        $text = $this->read($path);
        $this->assertStringContainsString('-- prefixes: tlb_,tlb2_', $text);
        $this->assertMatchesRegularExpression('/tlb_pages/', $text);
        $this->assertMatchesRegularExpression('/tlb2_pages/', $text);
        preg_match_all('/`(tl_[a-z_]+)`/', $text, $found);
        $this->assertSame([], array_values(array_unique($found[1])), 'no table of the install or owner 1');
        $this->assertStringNotContainsString('tlc_', $text);
        $this->assertSame([$file], array_column(Backup::listForOwner($beta), 'file'));
        $this->assertNotContains($file, array_column(Backup::listAll(), 'file'), 'the install\'s list does not show it');
    }

    public function testAClientCannotReachAnotherOwnersFiles(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $gamma = $db->forOwner('tlc_');
        $file = Backup::createForOwner($beta);
        self::$files[] = OwnerFiles::folder($beta) . '/' . $file;
        $this->assertNull(Backup::pathForOwner($gamma, $file));
        $this->assertSame([], Backup::listForOwner($gamma));
        $this->assertNull(Backup::pathForOwner($beta, '../' . $file));
        $this->assertNull(Backup::pathForOwner($beta, '../../talea-x.sql'));
        $this->assertNull(Backup::path($file, $beta), 'the install\'s lookup is refused to a client');
        $this->assertNull(Backup::pathForOwner($db, $file), 'owner 1 has no own folder');
        $this->expectException(\RuntimeException::class);
        Backup::restoreForOwner($gamma, $file);
    }

    public function testARestoreBringsBackOnlyThatOwnersTables(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $gamma = $db->forOwner('tlc_');
        $db->pdo()->rollBack(); // a restore runs its own statements, outside the test's transaction
        $this->setting($beta, 'one');
        $this->setting($beta->forSite('tlb2_'), 'one-too');
        $file = Backup::createForOwner($beta);
        self::$files[] = OwnerFiles::folder($beta) . '/' . $file;
        $this->setting($beta, 'two');
        $this->setting($beta->forSite('tlb2_'), 'two-too');
        $this->setting($gamma, 'gamma-changed');
        $this->setting($db, 'owner-one-changed');

        try {
            Backup::restoreForOwner($beta, $file);
        } finally {
            set_time_limit(0);
        }

        $this->assertSame('one', $beta->value("SELECT value FROM {settings} WHERE name = 'owner_note'"));
        $this->assertSame('one-too', $beta->forSite('tlb2_')->value("SELECT value FROM {settings} WHERE name = 'owner_note'"));
        $this->assertSame('gamma-changed', $gamma->value("SELECT value FROM {settings} WHERE name = 'owner_note'"), 'another owner is not touched');
        $this->assertSame('owner-one-changed', $db->value("SELECT value FROM {settings} WHERE name = 'owner_note'"));
        $db->run("DELETE FROM {settings} WHERE name = 'owner_note'");
        $gamma->run("DELETE FROM {settings} WHERE name = 'owner_note'");
    }

    public function testRestoringTheOldestOfTenOwnerBackupsKeepsItsFile(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $db->pdo()->rollBack(); // a restore runs its own statements, outside the test's transaction
        $folder = OwnerFiles::folder($beta);
        foreach (Backup::listForOwner($beta) as $old) {
            @unlink($folder . '/' . $old['file']);
        }
        $made = [];
        for ($i = 0; $i < 10; $i++) {
            $made[] = Backup::createForOwner($beta);
            self::$files[] = $folder . '/' . end($made);
            touch($folder . '/' . end($made), time() - (20 - $i) * 60); // the first is the oldest
        }
        $oldest = $made[0];
        self::$files[] = $folder . '/' . $oldest;

        $safety = Backup::createForOwner($beta, 'before_restore', $oldest);
        self::$files[] = $folder . '/' . $safety;
        $this->assertFileExists($folder . '/' . $oldest, 'the safety backup does not rotate the file about to be restored');
        try {
            $this->assertGreaterThan(0, Backup::restoreForOwner($beta, $oldest));
        } finally {
            set_time_limit(0);
        }
        $this->assertCount(11, Backup::listForOwner($beta), 'the folder holds one over the limit until the next backup prunes it');
    }

    public function testTheDailyJobAppliesTheAgeLimitToEveryOwnersFolder(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $gamma = $db->forOwner('tlc_');
        $db->pdo()->rollBack(); // backups are files; the settings below are written outside the test's transaction
        foreach ([$beta, $gamma] as $owner) {
            foreach (Backup::listForOwner($owner) as $old) {
                @unlink(OwnerFiles::folder($owner) . '/' . $old['file']); // what other tests made is newer than these
            }
        }
        $made = [];
        foreach ([[$beta, 60], [$beta, 40], [$beta, 35], [$gamma, 50], [$gamma, 45]] as [$owner, $days]) {
            $folder = OwnerFiles::folder($owner);
            $file = Backup::createForOwner($owner);
            self::$files[] = $folder . '/' . $file;
            $made[$owner->ownerPrefix][$days] = $folder . '/' . $file;
        }
        foreach ($made as $files) { // aged after all were made: making a backup prunes its own folder
            foreach ($files as $days => $path) {
                touch($path, time() - $days * 86400);
            }
        }
        $db->upsert('settings', ['name' => 'auto_backups', 'value' => '0'], ['name']);
        try {
            Backup::createAutomatic($db, new \Talea\Core\Settings($db)); // nothing is made (switched off): only the age limit runs
        } finally {
            $db->run("DELETE FROM {settings} WHERE name = 'auto_backups'");
        }

        $this->assertFileDoesNotExist($made['tlb_'][60]);
        $this->assertFileDoesNotExist($made['tlb_'][40]);
        $this->assertFileExists($made['tlb_'][35], 'the newest backup of an owner is never deleted for its age');
        $this->assertFileDoesNotExist($made['tlc_'][50], 'another owner\'s folder as well');
        $this->assertFileExists($made['tlc_'][45]);
    }

    public function testAFileNamingAnotherOwnersPrefixesIsRefused(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $folder = OwnerFiles::folder($beta);
        @mkdir($folder, 0775, true);
        $file = 'talea-20261108-000000-forged.sql';
        file_put_contents($folder . '/' . $file, "-- Talea test\n-- engine: " . $db->dialect()->name() . "\n-- prefixes: tlb_,tlc_\nDELETE FROM \"tlc_pages\";\n");
        self::$files[] = $folder . '/' . $file;
        try {
            Backup::restoreForOwner($beta, $file);
            $this->fail('A file with another owner\'s prefix must stop the restore.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('other table prefixes', $e->getMessage());
        }
    }

    public function testAnExportTakesTheMediaOfTheOwnersFolderOnlyAndStaysInItsFolder(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $gamma = $db->forOwner('tlc_');
        $id = Owners::publicIdOf($db, 'tlb_');
        $mine = 'media/' . $id . '/2026/10/export-mine-' . bin2hex(random_bytes(3)) . '.jpg';
        $first = 'media/2026/10/export-first-' . bin2hex(random_bytes(3)) . '.jpg';
        foreach ([$mine, $first] as $path) {
            @mkdir(dirname(TALEA_ROOT . '/' . $path), 0775, true);
            imagejpeg(imagecreatetruecolor(4, 4), TALEA_ROOT . '/' . $path);
            self::$files[] = TALEA_ROOT . '/' . $path;
        }
        $result = \Talea\Core\SiteExport::create($beta, new \Talea\Core\Settings($beta));
        self::$files[] = OwnerFiles::folder($beta) . '/' . $result['file'];
        $this->assertMatchesRegularExpression('/^export-\d{8}-\d{6}-s1-[0-9a-f]{16}\.zip$/', $result['file']);
        $zip = new \ZipArchive();
        $zip->open(OwnerFiles::folder($beta) . '/' . $result['file']);
        $this->assertNotFalse($zip->locateName($mine));
        $this->assertFalse($zip->locateName($first), 'owner 1\'s files are not in a client\'s export');
        $zip->close();
        $this->assertSame([$result['file']], array_column(\Talea\Core\SiteExport::listAll($beta), 'file'));
        $this->assertSame([], \Talea\Core\SiteExport::listAll($gamma));
        $this->assertNull(\Talea\Core\SiteExport::path($result['file'], $gamma));
        $this->assertNull(\Talea\Core\SiteExport::path($result['file']), 'not in the install\'s folder');
        @rmdir(TALEA_ROOT . '/media/' . $id . '/2026/10');
        @rmdir(TALEA_ROOT . '/media/' . $id . '/2026');
        @rmdir(TALEA_ROOT . '/media/' . $id);
    }

    public function testARestoreBringsBackContentOnlyNeverHostsAccountsOrTokens(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $db->pdo()->rollBack();
        $now = date('Y-m-d H:i:s');
        $user = $beta->insert('users', ['username' => 'keeper-b', 'password' => 'old-hash', 'name' => 'Keeper', 'email' => 'k@beta.example', 'admin' => 2, 'language' => '', 'confirmed_at' => $now]);
        $beta->insert('site_domains', ['site_id' => 1, 'host' => 'restore-probe.test', 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => $now]);
        $tokenHash = hash('sha256', bin2hex(random_bytes(8)));
        $beta->insert('api_tokens', ['user_id' => $user, 'name' => 'Old', 'token_hash' => $tokenHash, 'created_at' => $now]);
        $this->setting($beta, 'at-backup');
        $file = Backup::createForOwner($beta);
        self::$files[] = OwnerFiles::folder($beta) . '/' . $file;
        $text = $this->read(OwnerFiles::folder($beta) . '/' . $file);
        foreach (Backup::OWNER_KEPT as $table) {
            $this->assertDoesNotMatchRegularExpression('/(CREATE TABLE|INSERT INTO|DROP TABLE IF EXISTS) [`"]tlb_' . $table . '[`"]/', $text, $table . ' is not in the file');
        }

        // later: the host is lost to (and verified by) another owner, the user is blocked and the token revoked, the content changes
        $beta->run("DELETE FROM {site_domains} WHERE host = 'restore-probe.test'");
        $beta->run('UPDATE {users} SET blocked = TRUE, password = ? WHERE user_id = ?', ['new-hash', $user]);
        $beta->run('DELETE FROM {api_tokens} WHERE token_hash = ?', [$tokenHash]);
        $this->setting($beta, 'after-backup');
        try {
            Backup::restoreForOwner($beta, $file);
        } finally {
            set_time_limit(0);
        }

        $this->assertSame('at-backup', $beta->value("SELECT value FROM {settings} WHERE name = 'owner_note'"), 'content is back to the backup');
        $this->assertNull($beta->value("SELECT 1 FROM {site_domains} WHERE host = 'restore-probe.test'"), 'a host is not revived');
        $this->assertSame(1, (int) $beta->value('SELECT blocked FROM {users} WHERE user_id = ?', [$user]), 'a blocked account stays blocked');
        $this->assertSame('new-hash', $beta->value('SELECT password FROM {users} WHERE user_id = ?', [$user]), 'an old password is not revived');
        $this->assertNull($beta->value('SELECT 1 FROM {api_tokens} WHERE token_hash = ?', [$tokenHash]), 'a revoked token stays revoked');
        $beta->run('DELETE FROM {users} WHERE user_id = ?', [$user]);
        $beta->run("DELETE FROM {settings} WHERE name = 'owner_note'");
    }

    public function testASiteMadeSinceTheBackupStopsTheRestore(): void
    {
        $db = $this->db();
        $beta = $db->forOwner('tlb_');
        $file = Backup::createForOwner($beta);
        self::$files[] = OwnerFiles::folder($beta) . '/' . $file;
        $folder = OwnerFiles::folder($beta);
        $forged = 'talea-20261108-000001-forged.sql';
        file_put_contents($folder . '/' . $forged, "-- Talea test\n-- engine: " . $db->dialect()->name() . "\n-- prefixes: tlb_\n");
        self::$files[] = $folder . '/' . $forged;
        $this->expectExceptionMessage('sites changed since');
        Backup::restoreForOwner($beta, $forged);
    }
}
