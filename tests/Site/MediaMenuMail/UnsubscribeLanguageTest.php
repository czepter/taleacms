<?php

declare(strict_types=1);

namespace Talea\Tests\Site\MediaMenuMail;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The unsubscribe link is in the subscriber's language (the newsletter e-mail, the List-Unsubscribe header, the CSV export), and a link that is
 * already in somebody's inbox keeps working after that language version is gone.
 */
#[Group('site')]
final class UnsubscribeLanguageTest extends SiteTestCase
{
    /** @var resource|null */
    private static $smtp = null;
    /** @var array<string, string> e-mail => token */
    private static array $tokens = [];

    public static function tearDownAfterClass(): void
    {
        if (self::$smtp !== null) {
            proc_terminate(self::$smtp);
            proc_close(self::$smtp);
            self::$smtp = null;
        }
        parent::tearDownAfterClass();
    }

    public function testEachSubscriberGetsTheLinkInTheirOwnLanguage(): void
    {
        $site = $this->site();
        $port = $site->freePort();
        self::$smtp = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/tools/fake-smtp.php', (string) $port, $site->workDir('smtp')], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port, $e, $m, 0.2) === false; $i++) {
            usleep(50_000);
        }
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => (string) $port, 'smtp_encryption' => 'none', 'smtp_user' => '', 'mail_from' => 'web@example.com',
            'company_name' => 'Example s.r.o.', 'company_street' => 'Main street 1', 'company_city' => 'Brno', 'additional_languages' => 'de'] as $k => $v) {
            $site->setting($k, $v);
        }
        foreach (['de@example.com' => 'de', 'en@example.com' => '', 'off@example.com' => 'fr'] as $email => $language) {
            self::$tokens[$email] = bin2hex(random_bytes(16));
            $site->exec('INSERT INTO tl_subscribers (email, status, language, token, created_at, confirmed_at) VALUES (?, 1, ?, ?, NOW(), NOW())', [$email, $language, self::$tokens[$email]]);
        }
        $site->runTasks(); // cron runs: the site may send newsletters
        $draft = $site->mcpResult('draft_newsletter', ['subject' => 'Letter', 'intro' => 'Hello, here is our news.', 'news_mode' => 'none', 'audience' => 'all']);
        $site->mcpConfirmedResult('send_newsletter', ['id' => $draft['id'], 'audience' => 'all', 'recipients' => $draft['audiences']['all']]);
        $site->runTasks();

        foreach ($this->links() as $email => $link) {
            $mail = $this->waitForMail($email);
            $this->assertStringContainsString('List-Unsubscribe: <' . $link . '>', $mail, "$email: the one-click header");
            $this->assertStringContainsString("Unsubscribe: $link", $mail, "$email: the link in the text");
        }
        $csv = $site->admin()->get('/admin.php?module=subscribers&action=csv')->body;
        foreach ($this->links() as $email => $link) {
            $this->assertStringContainsString($link, $csv, "$email: the export");
        }
        $page = $site->client('reader')->get('/de/subscribe?unsubscribe=' . self::$tokens['de@example.com'])->body;
        $this->assertStringContainsString('<html lang="de"', $page);
        $this->assertStringContainsString('Möchtest du wirklich keine Neuigkeiten mehr an de@example.com erhalten?', $page);
    }

    /** A link sent before the version was removed: it opens in the default language, without a redirect, and the one-click POST unsubscribes. */
    #[Depends('testEachSubscriberGetsTheLinkInTheirOwnLanguage')]
    public function testLinksAlreadySentSurviveTheRemovalOfTheLanguage(): void
    {
        $site = $this->site();
        $token = self::$tokens['de@example.com'];
        $site->setting('additional_languages', '');
        foreach (['' => '/de/subscribe', 'slash' => '/de/subscribe/', 'html' => '/de/subscribe.html'] as $mode => $path) {
            $site->setting('url_slash', $mode);
            $answer = $site->client('gone-' . $mode)->get($path . '?unsubscribe=' . $token);
            $this->assertSame([200, ''], [$answer->status, $answer->redirect], "$path");
            $this->assertStringContainsString('Do you really no longer want to receive news at de@example.com?', $answer->body);
            $this->assertSame(200, $site->client('plain-' . $mode)->get(str_replace('/de/', '/', $path) . '?unsubscribe=' . $token)->status, 'a link without a prefix');
        }
        $site->setting('url_slash', '');
        $this->assertStringContainsString('Confirm subscription', $site->client('confirm')->get('/de/subscribe?confirm=' . $token)->body);
        $this->assertSame(404, $site->client('other')->get('/de/subscribe')->status, 'nothing else of the removed version');
        $this->assertSame(404, $site->client('other')->get('/de/join-us')->status);
        $this->assertSame(404, $site->client('other')->get('/xx/subscribe?unsubscribe=' . $token)->status, 'not a language');

        // the whole feature "language versions" switched off, and maintenance mode on top
        $site->setting('additional_languages', 'de');
        $extensions = $site->settingValue('extensions');
        $site->setting('extensions', str_replace('languages', '', $extensions));
        $site->setting('maintenance', '1');
        $answer = $site->client('mail-client')->post('/de/subscribe?unsubscribe=' . $token, 'List-Unsubscribe=One-Click', ['Content-Type: application/x-www-form-urlencoded']);
        $this->assertSame([200, ''], [$answer->status, $answer->redirect], 'one click in maintenance mode');
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_subscribers WHERE email = 'de@example.com'"));
        $site->setting('maintenance', '0');
        $site->setting('extensions', $extensions);
    }

    /** @return array<string, string> */
    private function links(): array
    {
        $base = $this->site()->base;

        return ['de@example.com' => $base . '/de/subscribe?unsubscribe=' . self::$tokens['de@example.com'],
            'en@example.com' => $base . '/subscribe?unsubscribe=' . self::$tokens['en@example.com'],
            'off@example.com' => $base . '/subscribe?unsubscribe=' . self::$tokens['off@example.com']]; // French is not switched on: the default language
    }

    /** The message to the address, headers plus the decoded parts. */
    private function waitForMail(string $address): string
    {
        for ($i = 0; $i < 50; $i++) {
            foreach (glob($this->site()->workDir('smtp') . '/*.eml') ?: [] as $file) {
                $raw = (string) file_get_contents($file);
                if (!str_contains($raw, "X-Rcpt-To: $address")) {
                    continue;
                }
                preg_match_all('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $raw, $parts);

                return $raw . "\n" . implode("\n", array_map(fn (string $p): string => (string) base64_decode($p), $parts[1]));
            }
            usleep(100_000);
        }
        $this->fail("No mail for $address arrived.");
    }
}
