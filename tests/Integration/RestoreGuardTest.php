<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Backup;
use Talea\Core\InstallIdentity;
use Talea\Core\NewsletterStarts;
use Talea\Core\RestoreGuard;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * A restore of an older backup of THIS installation must never undo what protects the site today, whatever the file holds (#360): the
 * installation is told by an identity of its own, not by whose accounts happen to be in the file. Every test makes a backup, changes the
 * database, restores the file and reads the tables.
 */
#[CoversClass(RestoreGuard::class)]
#[CoversClass(Backup::class)]
#[CoversClass(InstallIdentity::class)]
final class RestoreGuardTest extends DatabaseTestCase
{
    /** @var list<string> */
    private array $made = [];

    protected function tearDown(): void
    {
        set_time_limit(0); // a restore sets a limit on the process
        foreach ($this->made as $file) {
            @unlink(Backup::FOLDER . '/' . $file);
        }
        $this->made = [];
        $db = $this->db();
        if (!$db->pdo()->inTransaction()) { // the test left the transaction to restore: put the shared tables back to empty
            foreach (['api_tokens', 'user_permissions', 'newsletter_queue', 'newsletters', 'newsletter_starts', 'indexnow_urls', 'subscribers', 'member_sessions', 'member_tokens', 'member_group_links', 'members', 'news', 'categories', 'users'] as $table) {
                if ($db->tableExists($table)) {
                    $db->run('DELETE FROM {' . $table . '}');
                }
            }
            $db->run("DELETE FROM {settings} WHERE name IN ('secret_key', 'webhook_url', 'site_name')");
        }
        parent::tearDown();
    }

    /** A restore runs its own statements (DDL ends a transaction on MySQL), outside the test's transaction. */
    private function leaveTransaction(): void
    {
        $this->db()->pdo()->rollBack();
    }

    private function user(string $name, bool $admin = true): int
    {
        return $this->db()->insert('users', ['username' => $name, 'password' => 'hash-' . $name, 'name' => ucfirst($name), 'email' => $name . '@example.com', 'admin' => $admin ? 1 : 0]);
    }

    private function backup(): string
    {
        $file = Backup::create($this->db(), 'guardtest');
        $this->made[] = $file;

        return $file;
    }

    private function read(string $file): string
    {
        $path = Backup::FOLDER . '/' . $file;

        return (string) (str_ends_with($path, '.gz') ? gzdecode((string) file_get_contents($path)) : file_get_contents($path));
    }

    /** A copy of the file whose text went through $change. */
    private function rewritten(string $file, callable $change): string
    {
        $name = 'talea-20260101-000000-crafted-' . bin2hex(random_bytes(4)) . (str_ends_with($file, '.gz') ? '.sql.gz' : '.sql');
        $text = $change($this->read($file));
        file_put_contents(Backup::FOLDER . '/' . $name, str_ends_with($name, '.gz') ? gzencode($text) : $text);
        $this->made[] = $name;

        return $name;
    }

    private function blocked(string $name): ?int
    {
        $value = $this->db()->value('SELECT CASE WHEN blocked THEN 1 ELSE 0 END FROM {users} WHERE username = ?', [$name]);

        return $value === null ? null : (int) $value;
    }

    private function restore(string $file): void
    {
        Backup::restore($this->db(), $file);
    }

    public function testABackupOfThisInstallKeepsTodaysAccountsWhenNoneOfThemExistedWhenItWasMade(): void
    {
        $db = $this->db();
        $this->leaveTransaction();
        $alice = $this->user('alice');
        $db->insert('api_tokens', ['user_id' => $alice, 'name' => 'old token', 'token_hash' => hash('sha256', 'old'), 'created_at' => date('Y-m-d H:i:s')]);
        $db->upsert('settings', ['name' => 'secret_key', 'value' => 'signing-before'], ['name']);
        $file = $this->backup();

        // today: the compromised account was deleted and a new administrator made: not one account of today is in the file
        $db->run('DELETE FROM {api_tokens}');
        $db->run('DELETE FROM {users} WHERE user_id = ?', [$alice]);
        $this->user('bob');
        $db->upsert('settings', ['name' => 'secret_key', 'value' => 'signing-today'], ['name']);

        $this->restore($file);

        $this->assertSame(0, $this->blocked('bob'), 'the person who restores is still there and can sign in');
        $this->assertSame('hash-bob', $db->value('SELECT password FROM {users} WHERE username = ?', ['bob']));
        $this->assertSame(1, $this->blocked('alice'), 'the removed account comes back blocked');
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {api_tokens}'), 'its Claude token stays revoked');
        $this->assertSame('signing-today', $db->value("SELECT value FROM {settings} WHERE name = 'secret_key'"), 'the signing key is today\'s');
    }

    public function testAFileWithoutAnInstallIdentityIsOfThisInstallationToo(): void
    {
        $db = $this->db();
        $this->leaveTransaction();
        $alice = $this->user('alice');
        $file = $this->backup();
        $old = $this->rewritten($file, fn (string $text): string => (string) preg_replace('/^-- install: .*\R/m', '', $text)); // a backup of before the identity existed
        $db->run('DELETE FROM {users} WHERE user_id = ?', [$alice]);
        $this->user('bob');

        $this->restore($old);

        $this->assertSame(0, $this->blocked('bob'));
        $this->assertSame(1, $this->blocked('alice'));
    }

    public function testABackupOfAnotherInstallationBringsItsOwnAccountsAndItsIdentity(): void
    {
        $db = $this->db();
        $this->leaveTransaction();
        $alice = $this->user('alice');
        $file = $this->backup();
        $mine = InstallIdentity::id($db);
        $other = '11111111-2222-4333-8444-555555555555';
        $this->assertStringContainsString('-- install: ' . $mine, $this->read($file), 'the backup names the installation it was made on');
        $foreign = $this->rewritten($file, fn (string $text): string => str_replace($mine, $other, $text)); // the file as another installation wrote it
        $db->run('DELETE FROM {users} WHERE user_id = ?', [$alice]);
        $this->user('bob');

        $this->restore($foreign); // disaster recovery on a fresh installation: the old site's accounts are the ones to sign in with

        $this->assertSame(0, $this->blocked('alice'), 'the accounts of the file are active');
        $this->assertNull($this->blocked('bob'), 'the fresh installation\'s own account is the file\'s to replace');
        $this->assertSame($other, InstallIdentity::id($db), 'the restored site goes on as the installation it was');
    }

    public function testAnInstallationWithoutAccountsTakesTheFilesAccounts(): void
    {
        $db = $this->db();
        $this->leaveTransaction();
        $this->user('alice');
        $file = $this->backup();
        $db->run('DELETE FROM {users}');

        $this->restore($file);

        $this->assertSame(0, $this->blocked('alice'), 'nothing of today to keep: the file\'s accounts are the way in');
    }

    public function testTheIdentityIsCreatedOnceAndKeptOverARestoreOfAnOlderFile(): void
    {
        $db = $this->db();
        $this->leaveTransaction();
        $mine = InstallIdentity::id($db);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $mine);
        $this->assertSame($mine, InstallIdentity::id($db), 'read again, not made again');
        $this->user('alice');
        $file = $this->backup();
        $old = $this->rewritten($file, fn (string $text): string => (string) preg_replace('/^-- install: .*\R/m', '', str_replace("'install_id'", "'old_install_id'", $text))); // a file of before the identity existed

        $this->restore($old);

        $this->assertSame($mine, InstallIdentity::id($db), 'a file that lacks the identity does not take it away');
    }

    public function testANewsletterThatWentOutIsDraftedWhenARestoreBringsItBackAndItsQueueIsEmptied(): void
    {
        $db = $this->db();
        $this->leaveTransaction();
        $reader = $db->insert('subscribers', ['email' => 'reader@example.com', 'status' => 1, 'token' => bin2hex(random_bytes(16)), 'created_at' => date('Y-m-d H:i:s'), 'confirmed_at' => date('Y-m-d H:i:s')]);
        $due = date('Y-m-d H:i:s', time() + 86400);
        $scheduled = $db->insert('newsletters', ['subject' => 'Scheduled then sent', 'intro' => 'Hello', 'status' => 'scheduled', 'scheduled_at' => $due, 'created' => date('Y-m-d H:i:s')]);
        $sending = $db->insert('newsletters', ['subject' => 'Sending then sent', 'intro' => 'Hello', 'status' => 'sending', 'started_at' => date('Y-m-d H:i:s'), 'recipients' => 1, 'created' => date('Y-m-d H:i:s')]);
        $db->insert('newsletter_queue', ['newsletter_id' => $sending, 'subscriber_id' => $reader, 'attempts' => 0, 'next_attempt' => date('Y-m-d H:i:s')]);
        $waiting = $db->insert('newsletters', ['subject' => 'Never started', 'intro' => 'Hello', 'status' => 'scheduled', 'scheduled_at' => $due, 'created' => date('Y-m-d H:i:s')]);
        $ids = [$scheduled => $db->value('SELECT public_id FROM {newsletters} WHERE id = ?', [$scheduled]), $sending => $db->value('SELECT public_id FROM {newsletters} WHERE id = ?', [$sending])];
        $file = $this->backup();

        // both went out later and were deleted afterwards (a sent newsletter may be deleted); the third was never started
        foreach ($ids as $publicId) {
            NewsletterStarts::record($db, (string) $publicId);
        }
        $db->run('DELETE FROM {newsletter_queue}');
        $db->run('DELETE FROM {newsletters} WHERE id IN (?, ?)', [$scheduled, $sending]);

        $this->restore($file);

        foreach ([$scheduled, $sending] as $id) {
            $row = $db->one('SELECT status, scheduled_at FROM {newsletters} WHERE public_id = ?', [(string) $ids[$id]]);
            $this->assertNotNull($row, 'the newsletter is back as data');
            $this->assertSame('draft', $row['status'], 'but it does not go out again');
            $this->assertNull($row['scheduled_at']);
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {newsletter_queue}'), 'and nobody is in its queue');
        $this->assertSame('scheduled', $db->value('SELECT status FROM {newsletters} WHERE id = ?', [$waiting]), 'a newsletter that never started stays as the file has it');
        $this->assertSame(2, (int) $db->value('SELECT COUNT(*) FROM {newsletter_starts}'), 'a restore never touches the record of what went out');
        $this->assertStringNotContainsString('newsletter_starts', $this->read($file), 'it is no part of a backup');
    }

    public function testANewsAnnouncementIsNotMadeAgain(): void
    {
        $db = $this->db();
        $this->leaveTransaction();
        $db->insert('categories', ['name' => 'Stories', 'slug' => 'stories', 'description' => '', 'language' => '']);
        $category = (int) $db->value("SELECT category_id FROM {categories} WHERE slug = 'stories'");
        $news = $db->insert('news', ['slug' => 'fresh', 'title' => 'Fresh', 'intro' => '', 'text' => '', 'category_id' => $category, 'published_at' => date('Y-m-d H:i:s'), 'visible' => 1, 'language' => '']);
        $file = $this->backup(); // published, not announced yet
        $db->run('UPDATE {news} SET announced_at = ? WHERE news_id = ?', ['2026-12-01 10:00:00', $news]); // announced since

        $this->restore($file);

        $this->assertSame('2026-12-01 10:00:00', (string) $db->value('SELECT announced_at FROM {news} WHERE news_id = ?', [$news]), 'the webhook and IndexNow are not called again');
    }

    public function testMembersRemovedSinceTheBackupDoNotComeBack(): void
    {
        $db = $this->db();
        $this->leaveTransaction();
        $now = date('Y-m-d H:i:s');
        $gone = $db->insert('members', ['email' => 'gone@example.com', 'name' => 'Gone', 'created_at' => $now, 'confirmed_at' => $now]);
        $stays = $db->insert('members', ['email' => 'stays@example.com', 'name' => 'Stays', 'created_at' => $now, 'confirmed_at' => $now]);
        $file = $this->backup();
        $db->run('DELETE FROM {members} WHERE member_id = ?', [$gone]);
        $db->insert('members', ['email' => 'later@example.com', 'name' => 'Later', 'created_at' => $now, 'confirmed_at' => $now]);

        $this->restore($file);

        $this->assertSame(0, (int) $db->value("SELECT COUNT(*) FROM {members} WHERE email = 'gone@example.com'"), 'a member who was removed cannot ask for a sign-in link again');
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {members} WHERE member_id = ?", [$stays]), 'everybody else is there');
    }

    public function testAFailedGuardOnAnEngineWithoutATransactionBlocksTheAccountsOfTheFile(): void
    {
        if ($this->db()->dialect()->name() !== 'mysql') {
            $this->markTestSkipped('PostgreSQL and SQLite roll the whole restore back.');
        }
        $db = $this->db();
        $this->leaveTransaction();
        $alice = $this->user('alice');
        $file = $this->backup(); // no token in the file
        $db->run('DELETE FROM {users} WHERE user_id = ?', [$alice]);
        $bob = $this->user('bob');
        $db->insert('api_tokens', ['user_id' => $bob, 'name' => 'today token', 'token_hash' => hash('sha256', 'today'), 'created_at' => date('Y-m-d H:i:s')]);
        // the file's api_tokens needs a column that today's rows do not have: the file plays, putting today's token back fails
        $broken = $this->rewritten($file, fn (string $text): string => (string) preg_replace('/(CREATE TABLE `tl_api_tokens` \(\R)/', "$1  `must_have` int NOT NULL,\n", $text, 1));

        $failed = false;
        try {
            $this->restore($broken);
        } catch (\Throwable) {
            $failed = true;
        }

        try {
            $this->assertTrue($failed, 'the guard could not put today\'s tokens back: the restore says so');
            $this->assertSame(1, $this->blocked('alice'), 'an account that is not among today\'s must not be left able to sign in');
        } finally {
            Backup::restore($db, $file, false); // the table of the broken file is gone again
        }
    }
}
