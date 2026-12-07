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
        $this->assertSame(1, (int) $site->value('SELECT COUNT(*) FROM tl_newsletter_starts WHERE newsletter = ?', [$site->publicId('newsletters', $id)]), 'the start is remembered outside the backups, so a restore never sends it again');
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
    /** The administrator's button on the newsletter list/edit page: one POST. */
    private function control(string $action, int $id): void
    {
        $this->adminPost('/admin.php?module=newsletters&action=' . $action, ['id' => $this->site()->publicId('newsletters', $id)], '/admin.php?module=newsletters');
    }

    private function stateOf(int $id): string
    {
        return (string) $this->site()->value("SELECT CONCAT(status, '/', notice) FROM tl_newsletters WHERE id = ?", [$id]);
    }

    #[Depends('testARefusedMessageIsNotABouncedAddress')]
    public function testFiveFailuresAmongTheLastFiftyPauseTheSendAndTellTheAuthor(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_suppressions');
        $this->subscribers(['a1@example.com', 'a2@example.com', 'a3@example.com', 'a4@example.com', 'a5@example.com', 'ben@example.com']);
        $site->exec('DELETE FROM tl_mail');
        array_map(unlink(...), glob($site->workDir('smtp') . '/*.eml') ?: []);
        $id = $this->send('The brake REFUSE-THIS-MESSAGE'); // the server refuses every message: that is a failing server, unlike a dead mailbox
        $site->runTasks();

        $this->assertSame('paused/brake', $this->stateOf($id), 'the fifth failure stops the send');
        $this->assertSame(0, $this->mailsTo('ben@example.com'), 'and nobody after it is written to');
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'admin@example.com' AND subject LIKE 'Newsletter paused:%'"), 'the author is told by e-mail');
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_events WHERE type = 'mail.newsletter_paused'"), 'and the problem log has it');
        $site->runTasks();
        $this->assertSame('paused/brake', $this->stateOf($id), 'a paused newsletter stays paused when cron runs again');
    }

    #[Depends('testFiveFailuresAmongTheLastFiftyPauseTheSendAndTellTheAuthor')]
    public function testAPausedNewsletterIsResumedByAPersonAndTheRestGoesOut(): void
    {
        $site = $this->site();
        $id = (int) $site->value("SELECT id FROM tl_newsletters WHERE status = 'paused' ORDER BY id DESC LIMIT 1");
        $site->exec("UPDATE tl_newsletters SET subject = REPLACE(subject, ' REFUSE-THIS-MESSAGE', ''), html = REPLACE(html, 'REFUSE-THIS-MESSAGE', 'ok'), text = REPLACE(text, 'REFUSE-THIS-MESSAGE', 'ok') WHERE id = ?", [$id]); // the server is fine again
        $this->control('resume', $id);
        $this->assertSame('sending/', $this->stateOf($id));
        $this->assertSame('', (string) $site->value('SELECT outcomes FROM tl_newsletters WHERE id = ?', [$id]), 'the brake counts afresh');
        $site->runTasks();
        $this->assertSame(1, $this->mailsTo('ben@example.com'), 'the rest goes out');
        $this->assertSame('sent', explode('/', $this->stateOf($id))[0]);
        $this->assertSame('sent|6|6|0|0', $this->counts($id), 'the addresses that were refused with the message are written to once the server accepts it');
    }

    public function testDeadMailboxesAmongManyDoNotPauseTheSendLikeAFailingServer(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_suppressions');
        $this->subscribers(['anna@example.com', 'odmitnout-a@example.com', 'odmitnout-b@example.com', 'odmitnout-c@example.com', 'odmitnout-d@example.com', 'odmitnout-e@example.com', 'odmitnout-f@example.com', 'ben@example.com']);
        array_map(unlink(...), glob($site->workDir('smtp') . '/*.eml') ?: []);
        $id = $this->send('An old list');
        $site->runTasks();
        $this->assertSame('sent|8|2|6|0', $this->counts($id), 'six dead mailboxes among eight are the list\'s fault: the send is not paused');
        $this->assertSame(6, $this->suppressions('bounced'), 'they are remembered as bounced');
        $this->assertSame(1, $this->mailsTo('ben@example.com'), 'and the people after them are written to');
    }

    public function testASendingNewsletterIsPausedThenCancelledAndNothingMoreGoesOut(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_suppressions');
        $this->subscribers(['anna@example.com', 'ben@example.com', 'cora@example.com']);
        array_map(unlink(...), glob($site->workDir('smtp') . '/*.eml') ?: []);
        $id = $this->send('Paused and cancelled');
        $this->control('pause', $id);
        $this->assertSame('paused/', $this->stateOf($id));
        $site->runTasks();
        $this->assertSame(0, $this->mailsTo('cora@example.com'), 'nothing goes out while it is paused');
        $this->assertSame(3, (int) $site->value('SELECT COUNT(*) FROM tl_newsletter_queue WHERE newsletter_id = ?', [$id]), 'the queue keeps its place');
        $this->control('cancel', $id);
        $this->assertSame('cancelled/', $this->stateOf($id));
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_newsletter_queue WHERE newsletter_id = ?', [$id]), 'what was not sent is dropped');
        $site->runTasks();
        $this->assertSame(0, $this->mailsTo('cora@example.com'));
        $this->control('resume', $id);
        $this->assertSame('cancelled/', $this->stateOf($id), 'a cancelled newsletter does not come back');
    }

    public function testClaudeMayPauseButNeverResumeOrCancel(): void
    {
        $site = $this->site();
        $this->subscribers(['anna@example.com', 'ben@example.com']);
        $id = $this->send('Claude pauses');
        $draft = $site->publicId('newsletters', $id);
        $site->mcpResult('pause_newsletter', ['id' => $draft]);
        $this->assertSame('paused/', $this->stateOf($id));
        $tools = array_column($site->mcp('tools/list')['result']['tools'] ?? [], 'name');
        $this->assertNotContains('resume_newsletter', $tools);
        $this->assertNotContains('cancel_newsletter', $tools);
        $this->control('cancel', $id);
    }

    public function testASendWhoseSubscriberCountChangedSendsNothingAndAsksAgain(): void
    {
        $site = $this->site();
        $this->subscribers(['anna@example.com', 'ben@example.com']);
        $draft = $site->mcpResult('draft_newsletter', ['subject' => 'Count changes', 'intro' => 'Hello', 'news_mode' => 'none']);
        $id = $site->rowId($draft['id']);
        $this->assertSame(2, (int) $draft['audiences']['all']);
        $this->subscribers(['anna@example.com', 'ben@example.com', 'cora@example.com']); // somebody confirmed in between

        $answer = $site->mcpConfirmed('send_newsletter', ['id' => $draft['id'], 'audience' => 'all', 'recipients' => 2]);
        $this->assertStringContainsString('changed from 2 to 3', json_encode($answer, JSON_UNESCAPED_UNICODE));
        $this->assertSame('draft/', $this->stateOf($id), 'nothing was sent');

        $this->adminPost('/admin.php?module=newsletters&action=send', ['id' => $draft['id'], 'recipients' => '2'], '/admin.php?module=newsletters');
        $this->assertSame('draft/', $this->stateOf($id), 'the administration refuses the stale number too');

        $site->mcpConfirmedResult('send_newsletter', ['id' => $draft['id'], 'audience' => 'all', 'recipients' => 3]);
        $this->assertSame('sending/', $this->stateOf($id), 'with the new number it goes');
        $this->control('cancel', $id);
    }

    /** @param array<string, string> $byLanguage address => language ('' = the default language) */
    private function languageSubscribers(array $byLanguage): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_subscribers');
        foreach ($byLanguage as $address => $language) {
            $site->exec('INSERT INTO tl_subscribers (email, status, token, language, created_at, confirmed_at) VALUES (?, 1, ?, ?, NOW(), NOW())', [$address, bin2hex(random_bytes(16)), $language]);
        }
    }

    public function testANewsletterForOneLanguageGoesOnlyToItsSubscribers(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_suppressions');
        $site->setting('extensions', $site->settingValue('extensions') . ',languages');
        $site->setting('additional_languages', 'de');
        $this->languageSubscribers(['anna@example.com' => '', 'ben@example.com' => 'de', 'cora@example.com' => 'de']);

        $draft = $site->mcpResult('draft_newsletter', ['subject' => 'Nur Deutsch', 'intro' => 'Hallo', 'news_mode' => 'none', 'audience' => 'de']);
        $this->assertSame(['all' => 3, 'en' => 1, 'de' => 2], $draft['audiences'], 'every audience the site has, with the number it goes to now');
        $this->assertSame('de', $draft['audience']);
        array_map(unlink(...), glob($site->workDir('smtp') . '/*.eml') ?: []);
        $site->mcpConfirmedResult('send_newsletter', ['id' => $draft['id'], 'audience' => 'de', 'recipients' => 2]);
        $id = $site->rowId($draft['id']);
        $this->assertSame('sending|2|0|0|0', $this->counts($id), 'the confirmed number is the number sent');
        $site->runTasks();
        $this->assertSame([0, 1, 1], array_map($this->mailsTo(...), ['anna@example.com', 'ben@example.com', 'cora@example.com']));
    }

    #[Depends('testANewsletterForOneLanguageGoesOnlyToItsSubscribers')]
    public function testAScheduledNewsletterWhoseAudienceTheSiteNoLongerHasIsRefusedNotWidened(): void
    {
        $site = $this->site();
        $this->languageSubscribers(['anna@example.com' => '', 'ben@example.com' => 'de']);
        $draft = $site->mcpResult('draft_newsletter', ['subject' => 'Scheduled for German', 'intro' => 'Hallo', 'news_mode' => 'none', 'audience' => 'de']);
        $id = $site->rowId($draft['id']);
        $site->mcpConfirmedResult('send_newsletter', ['id' => $draft['id'], 'audience' => 'de', 'recipients' => 1, 'at' => date('Y-m-d H:i', time() + 3600)]);
        $this->assertSame('scheduled/', $this->stateOf($id));

        $site->setting('additional_languages', ''); // the site drops its German version
        $site->exec('UPDATE tl_newsletters SET scheduled_at = NOW() - INTERVAL 1 MINUTE WHERE id = ?', [$id]);
        array_map(unlink(...), glob($site->workDir('smtp') . '/*.eml') ?: []);
        $site->runTasks();
        $this->assertSame('draft/audience', $this->stateOf($id), 'it goes back to a draft with the reason');
        $this->assertSame([0, 0], array_map($this->mailsTo(...), ['anna@example.com', 'ben@example.com']), 'and nobody is written to');
    }

    public function testAnAdministratorLiftsABouncedAddressButNeverAnErasedOne(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_suppressions');
        $this->subscribers(['bounced@example.com', 'erased@example.com']);
        $this->keep('bounced@example.com', 'bounced');
        $this->keep('erased@example.com', 'erased');
        $list = $site->admin()->get('/admin.php?module=subscribers')->body;
        $this->assertStringContainsString('no newsletters: address bounced', $list, 'the list says why a confirmed subscriber gets nothing');
        $this->assertStringContainsString('no newsletters: data erased', $list);

        $lift = fn (string $address, string $reason) => $this->adminPost('/admin.php?module=subscribers&action=lift',
            ['subscriber_id' => $site->publicId('subscribers', (int) $site->value('SELECT subscriber_id FROM tl_subscribers WHERE email = ?', [$address])), 'reason' => $reason], '/admin.php?module=subscribers');
        $lift('erased@example.com', 'erased');
        $this->assertSame(1, $this->suppressions('erased'), 'erased is never lifted');
        $lift('bounced@example.com', 'bounced');
        $this->assertSame(0, $this->suppressions('bounced'));
        $this->assertStringNotContainsString('no newsletters: address bounced', $site->admin()->get('/admin.php?module=subscribers')->body);
    }

    public function testNothingIsSentWithoutTheNameAndThePostalAddressOfTheSender(): void
    {
        $site = $this->site();
        $this->subscribers(['anna@example.com']);
        $draft = $site->mcpResult('draft_newsletter', ['subject' => 'No sender', 'intro' => 'Hello', 'news_mode' => 'none']);
        $id = $site->rowId($draft['id']);
        foreach (['company_name' => 'Example s.r.o.', 'company_street' => 'Main street 1'] as $key => $value) {
            $site->setting($key, '');
            $answer = $site->mcp('send_newsletter', ['id' => $draft['id'], 'audience' => 'all', 'recipients' => 1]);
            $answer = $site->mcpConfirmed('send_newsletter', ['id' => $draft['id'], 'audience' => 'all', 'recipients' => 1]);
            $this->assertStringContainsString('company name and the postal address', json_encode($answer, JSON_UNESCAPED_UNICODE), "without $key");
            $this->assertSame('draft/', $this->stateOf($id));
            $this->adminPost('/admin.php?module=newsletters&action=send', ['id' => $draft['id'], 'recipients' => '1'], '/admin.php?module=newsletters');
            $this->assertSame('draft/', $this->stateOf($id), 'the administration refuses it as well');
            $site->setting($key, $value);
        }
        $site->mcpConfirmedResult('send_newsletter', ['id' => $draft['id'], 'audience' => 'all', 'recipients' => 1]);
        $this->assertSame('sending/', $this->stateOf($id), 'with both it goes');
        $this->control('cancel', $id);
    }

    public function testTheFooterNamesTheSenderTheReasonAndThePrivacyPolicyOfTheLanguageVersion(): void
    {
        $site = $this->site();
        $site->setting('extensions', $site->settingValue('extensions') . (str_contains($site->settingValue('extensions'), 'languages') ? '' : ',languages'));
        $site->setting('additional_languages', 'de');
        foreach (['company_id' => '12345678', 'company_register' => 'Regional court Brno, C 1234', 'cookies_policy_url' => '/privacy-policy', 'cookies_policy_url_de' => '/de/datenschutz', 'newsletter_footer_de' => 'Sie erhalten diese E-Mail, weil Sie sich angemeldet haben.'] as $key => $value) {
            $site->setting($key, $value);
        }
        $this->languageSubscribers(['ben@example.com' => 'de']);
        array_map(unlink(...), glob($site->workDir('smtp') . '/*.eml') ?: []);
        $draft = $site->mcpResult('draft_newsletter', ['subject' => 'Footer', 'intro' => 'Hallo', 'news_mode' => 'none', 'language' => 'de', 'audience' => 'de']);
        $site->mcpConfirmedResult('send_newsletter', ['id' => $draft['id'], 'audience' => 'de', 'recipients' => 1]);
        $site->runTasks();
        $mail = '';
        foreach (glob($site->workDir('smtp') . '/*.eml') ?: [] as $file) {
            $raw = (string) file_get_contents($file);
            $mail .= $raw;
            if (preg_match_all('~\r?\n\r?\n((?:[A-Za-z0-9+/=]{20,}\r?\n)+)~', $raw, $parts) > 0) { // the text and HTML parts are base64
                $mail .= implode("\n", array_map(fn (string $part): string => (string) base64_decode($part), $parts[1]));
            }
        }
        foreach (['Example s.r.o.', 'Main street 1, 60200 Brno', '12345678', 'Regional court Brno, C 1234', 'Sie erhalten diese E-Mail, weil Sie sich angemeldet haben.', $site->base . '/de/datenschutz'] as $part) {
            $this->assertStringContainsString($part, $mail, "the footer of the German newsletter has: $part");
        }
        $this->assertStringNotContainsString($site->base . '/privacy-policy', $mail, 'and not the policy of the default language');
        $this->assertStringNotContainsString('You receive this e-mail because', $mail);
    }
}
