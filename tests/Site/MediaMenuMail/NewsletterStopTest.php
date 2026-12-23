<?php

declare(strict_types=1);

namespace Talea\Tests\Site\MediaMenuMail;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A sent e-mail cannot be taken back, so stopping a newsletter always works and nothing goes out against the operator's will: the feature
 * switched off, unscheduling what is already going out, and stopping over MCP under the owner's guardrails. Mail goes to tools/fake-smtp.php only.
 */
#[Group('site')]
final class NewsletterStopTest extends SiteTestCase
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

    /** Starts the fake SMTP server, sets the site up to send and leaves one confirmed subscriber and no newsletters. */
    private function prepare(): void
    {
        $site = $this->site();
        if (self::$smtp === null) {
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
        $site->exec('DELETE FROM tl_newsletter_queue');
        $site->exec('DELETE FROM tl_newsletters');
        $site->exec('DELETE FROM tl_subscribers');
        $site->exec('INSERT INTO tl_subscribers (email, status, token, created_at, confirmed_at) VALUES (?, 1, ?, NOW(), NOW())', ['anna@example.com', bin2hex(random_bytes(16))]);
        $site->setting('tasks_last_run', (string) time());
        array_map(unlink(...), glob($site->workDir('smtp') . '/*.eml') ?: []);
    }

    /** A newsletter to everyone, sent now (or at $at); returns its public id. */
    private function send(string $subject, ?string $at = null): string
    {
        $draft = $this->draft($subject);
        $this->site()->mcpConfirmedResult('send_newsletter', ['id' => $draft, 'audience' => 'all', 'recipients' => 1] + ($at === null ? [] : ['at' => $at]));

        return $draft;
    }

    private function draft(string $subject): string
    {
        return (string) $this->site()->mcpResult('draft_newsletter', ['subject' => $subject, 'intro' => 'Hello', 'news_mode' => 'none'])['id'];
    }

    private function later(): string
    {
        return date('Y-m-d H:i', time() + 3600);
    }

    private function stateOf(string $id): string
    {
        return (string) $this->site()->value("SELECT CONCAT(status, '/', notice) FROM tl_newsletters WHERE public_id = ?", [$id]);
    }

    private function sentMails(): int
    {
        return count(glob($this->site()->workDir('smtp') . '/*.eml') ?: []);
    }

    /** @return array{error: bool, text: string} */
    private function tool(string $tool, array $arguments): array
    {
        $result = $this->site()->mcp($tool, $arguments)['result'] ?? [];

        return ['error' => !empty($result['isError']), 'text' => (string) ($result['content'][0]['text'] ?? '')];
    }

    public function testWithTheFeatureSwitchedOffNoNewsletterMailLeaves(): void
    {
        $this->prepare();
        $site = $this->site();
        $sending = $this->send('Already going out');
        $scheduled = $this->send('Due in a moment', $this->later());
        $site->exec("UPDATE tl_newsletters SET scheduled_at = NOW() - INTERVAL 1 MINUTE WHERE public_id = ?", [$scheduled]);
        $on = $site->settingValue('extensions'); // '' = the default set
        try {
            $site->setting('extensions', 'news');
            $site->runTasks();
            $this->assertSame(0, $this->sentMails(), 'no newsletter mail leaves');
            $this->assertSame(['paused/feature_paused', 'draft/feature'], [$this->stateOf($sending), $this->stateOf($scheduled)]);
        } finally {
            $site->setting('extensions', $on);
        }
        $site->setting('tasks_last_run', (string) time());
        $site->runTasks();
        $this->assertSame(0, $this->sentMails(), 'switching it on again starts nothing by itself');
        $this->adminPost('/admin.php?module=newsletters&action=resume', ['id' => $sending], '/admin.php?module=newsletters');
        $site->runTasks();
        $this->assertSame(1, $this->sentMails(), 'a person resumes and the waiting recipient gets it');
    }

    public function testUnschedulingWhatIsAlreadyGoingOutSaysSoAndClaimsNoDraft(): void
    {
        $this->prepare();
        $site = $this->site();
        $sending = $this->send('Going out');
        $draft = $this->draft('Not scheduled');

        $answer = $this->adminPost('/admin.php?module=newsletters&action=unschedule', ['id' => $sending], '/admin.php?module=newsletters');
        $page = $site->admin()->get($answer->redirect)->body;
        $this->assertStringContainsString('already being sent', $page);
        $this->assertStringNotContainsString('Scheduling was cancelled', $page);
        $this->assertSame('sending/', $this->stateOf($sending));

        $mcp = $this->tool('send_newsletter', ['id' => $sending, 'unschedule' => true]);
        $this->assertTrue($mcp['error'], $mcp['text']);
        $this->assertStringContainsString('already being sent', $mcp['text']);
        $this->assertStringContainsString('pause_newsletter', $mcp['text']);
        $mcp = $this->tool('send_newsletter', ['id' => $draft, 'unschedule' => true]);
        $this->assertTrue($mcp['error']);
        $this->assertStringContainsString('not scheduled (it is draft)', $mcp['text']);

        $scheduled = $this->send('Scheduled', $this->later());
        $answer = $this->adminPost('/admin.php?module=newsletters&action=unschedule', ['id' => $scheduled], '/admin.php?module=newsletters');
        $this->assertStringContainsString('Scheduling was cancelled', $site->admin()->get($answer->redirect)->body);
        $this->assertSame('draft/', $this->stateOf($scheduled));
    }

    public function testUnschedulingWithoutThePublishingPermissionIsNotReportedAsDone(): void
    {
        $this->prepare();
        $site = $this->site();
        $scheduled = $this->send('Only an editor may', $this->later());
        $this->adminPost('/admin.php?module=roles&action=save', ['role_id' => 0, 'name' => 'Writer', 'level' => 0, 'modules' => ['newsletters']], '/admin.php?module=roles');
        $role = (int) $site->value('SELECT MAX(role_id) FROM tl_role');
        $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'username' => 'writer', 'password' => $site->password, 'admin' => "r$role"], '/admin.php?module=users');
        $writer = $site->client('writer');
        $site->signIn($writer, 'writer');

        $csrf = $writer->get('/admin.php?module=newsletters')->csrf();
        $answer = $writer->post('/admin.php?module=newsletters&action=unschedule', ['_csrf' => $csrf, 'id' => $scheduled]);
        $page = $writer->get($answer->redirect)->body;
        $this->assertStringContainsString('Sending to subscribers needs the publishing permission.', $page);
        $this->assertStringNotContainsString('Scheduling was cancelled', $page);
        $this->assertSame('scheduled/', $this->stateOf($scheduled));
    }

    /** Changes the hourly limit counts. */
    private function counted(): int
    {
        return (int) $this->site()->value("SELECT COUNT(*) FROM tl_change_log WHERE module = 'claude' AND via <> '' AND action <> 'stop_newsletter'");
    }

    public function testStoppingAlwaysWorksAndDoesNotCount(): void
    {
        $this->prepare();
        $site = $this->site();
        $sending = $this->send('Wrong link in it');
        $scheduled = $this->send('Scheduled by mistake', $this->later());
        $other = $this->draft('Never sent');
        $site->setting('claude_change_limit', '1');
        $site->setting('claude_destructive', '0');
        $before = $this->counted();

        $pause = $this->tool('pause_newsletter', ['id' => $sending]);
        $this->assertFalse($pause['error'], $pause['text']);
        $this->assertSame('paused/', $this->stateOf($sending));
        $mixed = $this->tool('send_newsletter', ['id' => $scheduled, 'unschedule' => true, 'audience' => 'all', 'recipients' => 1]);
        $this->assertTrue($mixed['error'], 'a call that also sends is not a stop: ' . $mixed['text']);
        $this->assertSame('scheduled/', $this->stateOf($scheduled));
        $unschedule = $this->tool('send_newsletter', ['id' => $scheduled, 'unschedule' => true, 'reason' => 'Sent by mistake']);
        $this->assertFalse($unschedule['error'], $unschedule['text']);
        $this->assertSame('draft/', $this->stateOf($scheduled));

        $this->assertSame(2, (int) $site->value("SELECT COUNT(*) FROM tl_change_log WHERE module = 'claude' AND action = 'stop_newsletter'"));
        $this->assertSame($before, $this->counted(), 'stopping does not use the limit up');
        $this->assertStringContainsString('"action":"stop_newsletter"', $this->tool('list_changes', ['by' => 'claude', 'limit' => 5])['text']);

        $send = $this->tool('send_newsletter', ['id' => $other, 'audience' => 'all', 'recipients' => 1]);
        $this->assertTrue($send['error'], $send['text']);
        $site->setting('claude_destructive', '1');
        $send = $this->tool('send_newsletter', ['id' => $other, 'audience' => 'all', 'recipients' => 1]);
        $this->assertStringContainsString('limit of 1 changes', $send['text'], 'a real send is held by the limit');
        $mixed = $this->tool('send_newsletter', ['id' => $scheduled, 'unschedule' => true, 'audience' => 'all', 'recipients' => 1]);
        $this->assertStringContainsString('limit of 1 changes', $mixed['text']);
        $this->assertSame('draft/', $this->stateOf($other));

        $site->setting('claude_change_limit', '0');
        $mixed = $this->tool('send_newsletter', ['id' => $scheduled, 'unschedule' => true, 'audience' => 'all', 'recipients' => 1]);
        $this->assertStringContainsString('confirmation_required', $mixed['text'], 'a mixed call asks for confirmation like a send');
    }
}
