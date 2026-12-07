<?php

declare(strict_types=1);

namespace Talea\Tests\Site\MediaMenuMail;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * What a newsletter does with the addresses it must not write to, and what it does when sending goes wrong, against the fake SMTP server
 * (tools/fake-smtp.php: an address with "odmitnout" is refused as a missing mailbox, a message with REFUSE-THIS-MESSAGE like a spam filter):
 * the suppression list (erased, unsubscribed, bounced) is honoured and counted as skipped, a hard bounce is remembered but a server that
 * refuses everyone never fills the list, a newsletter can be paused, resumed and cancelled, and it pauses itself when the server keeps failing.
 */
#[Group('site')]
final class NewsletterSendingTest extends SiteTestCase
{
    /** @var resource|null */
    private static $smtp = null;

    public static function tearDownAfterClass(): void
    {
        if (self::$smtp !== null) {
            proc_terminate(self::$smtp);
            proc_close(self::$smtp);
            self::$smtp = null;
        }
        parent::tearDownAfterClass();
    }

    private function startSmtp(): void
    {
        if (self::$smtp !== null) {
            return;
        }
        $site = $this->site();
        $port = $site->freePort();
        self::$smtp = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/tools/fake-smtp.php', (string) $port, $site->workDir('smtp')], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port, $e, $m, 0.2) === false; $i++) {
            usleep(50_000);
        }
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $port, 'smtp_encryption' => 'none', 'smtp_user' => '', 'mail_from' => 'web@example.com',
            'company_name' => 'Example s.r.o.', 'company_street' => 'Main street 1', 'company_city' => 'Brno', 'company_postcode' => '60200'] as $k => $v) {
            $site->setting($k, $v);
        }
        $site->exec("UPDATE tl_users SET email = 'admin@example.com' WHERE username = 'admin'");
    }

    /** @param list<string> $addresses confirmed subscribers, and only these */
    private function subscribers(array $addresses): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_subscribers');
        foreach ($addresses as $address) {
            $site->exec('INSERT INTO tl_subscribers (email, status, token, created_at, confirmed_at) VALUES (?, 1, ?, NOW(), NOW())', [$address, bin2hex(random_bytes(16))]);
        }
        $site->setting('tasks_last_run', (string) time());
    }

    private function keep(string $address, string $reason): void
    {
        $this->site()->php('$app = new Talea\Core\App(require "config.php"); Talea\Core\Suppression::add($app->db(), ' . var_export($address, true) . ', ' . var_export($reason, true) . ');');
    }

    /** Drafts a newsletter for everyone and sends it now; returns its row id. */
    private function send(string $subject): int
    {
        $site = $this->site();
        $draft = $site->mcpResult('draft_newsletter', ['subject' => $subject, 'intro' => 'Hello, here is our news.', 'news_mode' => 'none']);
        $site->mcpConfirmedResult('send_newsletter', ['id' => $draft['id'], 'audience' => 'all', 'recipients' => (int) $draft['audiences']['all']]);

        return $site->rowId($draft['id']);
    }

    private function counts(int $id): string
    {
        return (string) $this->site()->value("SELECT CONCAT(status, '|', recipients, '|', sent_count, '|', failed_count, '|', skipped_count) FROM tl_newsletters WHERE id = ?", [$id]);
    }

    private function mailsTo(string $address): int
    {
        $count = 0;
        foreach (glob($this->site()->workDir('smtp') . '/*.eml') ?: [] as $file) {
            $count += str_contains((string) file_get_contents($file), "X-Rcpt-To: $address") ? 1 : 0;
        }

        return $count;
    }

    private function suppressions(string $reason): int
    {
        return (int) $this->site()->value('SELECT COUNT(*) FROM tl_suppressions WHERE reason = ?', [$reason]);
    }

    public function testErasedUnsubscribedAndBouncedAddressesAreNeverWrittenToAndAreCountedAsSkipped(): void
    {
        $this->startSmtp();
        $site = $this->site();
        $this->subscribers(['anna@example.com', 'ben@example.com', 'gone@example.com', 'erased@example.com', 'bounced@example.com', 'late@example.com']);
        $this->keep('gone@example.com', 'unsubscribed');
        $this->keep('Erased@Example.com', 'erased');
        $this->keep('bounced@example.com', 'bounced');
        $site->exec("INSERT INTO tl_subscribers (email, status, token, created_at) VALUES ('waiting@example.com', 0, ?, NOW())", [bin2hex(random_bytes(16))]);

        $id = $this->send('Skips the suppressed');
        $this->assertSame('sending|6|0|0|3', $this->counts($id), 'the audience is 6 confirmed subscribers, 3 of them are kept off the list: they are skipped at the start');
        $this->keep('late@example.com', 'unsubscribed'); // an address kept after the start, before its turn: skipped at its turn
        $site->runTasks();

        $this->assertSame('sent|6|2|0|4', $this->counts($id), 'recipients = sent + failed + skipped when the newsletter ends');
        $this->assertSame([1, 1, 0, 0, 0, 0], array_map($this->mailsTo(...), ['anna@example.com', 'ben@example.com', 'gone@example.com', 'erased@example.com', 'bounced@example.com', 'late@example.com']), 'nobody who is kept off the list got it');
        $this->assertSame(0, $this->mailsTo('waiting@example.com'), 'and nobody who has not confirmed');
    }

    #[Depends('testErasedUnsubscribedAndBouncedAddressesAreNeverWrittenToAndAreCountedAsSkipped')]
    public function testAMissingMailboxIsRememberedAsBouncedOnlyWhenTheServerAcceptedOtherMail(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_suppressions');
        $this->subscribers(['anna@example.com', 'odmitnout-1@example.com', 'odmitnout-2@example.com']);
        $id = $this->send('A list with dead addresses');
        $site->runTasks();
        $this->assertSame('sent|3|1|2|0', $this->counts($id), 'the two refused mailboxes are given up at once (no retry for an address that does not exist)');
        $this->assertSame(2, $this->suppressions('bounced'), 'and remembered as bounced – as fingerprints');
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_suppressions WHERE fingerprint LIKE '%odmitnout%'"), 'never as addresses');

        $next = $this->send('The next one');
        $this->assertSame('sending|3|0|0|2', $this->counts($next), 'the next newsletter skips the bounced addresses from the start');
        $site->runTasks();
        $this->assertSame('sent|3|1|0|2', $this->counts($next));
    }

    #[Depends('testAMissingMailboxIsRememberedAsBouncedOnlyWhenTheServerAcceptedOtherMail')]
    public function testAServerThatRefusesEveryoneNeverFillsTheList(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_suppressions');
        $this->subscribers(['odmitnout-3@example.com', 'odmitnout-4@example.com', 'odmitnout-5@example.com']);
        $id = $this->send('Everything is refused');
        $site->runTasks();
        $this->assertSame(0, $this->suppressions('bounced'), 'nothing was accepted in this run, so the refusals say nothing about the addresses');
        $this->assertSame('sending|3|0|0|0', $this->counts($id), 'they wait for a retry like any failed e-mail');
        $this->assertSame(3, (int) $site->value('SELECT COUNT(*) FROM tl_newsletter_queue WHERE newsletter_id = ? AND attempts = 1 AND next_attempt > NOW()', [$id]));
    }

    #[Depends('testAServerThatRefusesEveryoneNeverFillsTheList')]
    public function testARefusedMessageIsNotABouncedAddress(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_suppressions');
        $this->subscribers(['anna@example.com', 'ben@example.com']);
        $id = $this->send('Spam filter says REFUSE-THIS-MESSAGE');
        $site->runTasks();
        $this->assertSame(0, $this->suppressions('bounced'), 'a spam filter refusing the message (5.7.1) is not the address');
        $this->assertSame('sending|2|0|0|0', $this->counts($id));
    }
}
