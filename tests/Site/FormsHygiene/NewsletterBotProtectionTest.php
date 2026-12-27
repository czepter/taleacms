<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The newsletter sign-up (Front\Subscription) under the product's own minimum time (Core\Antispam::MIN_SECONDS, the harness's shorter one
 * switched off): sent straight to POST /subscribe, a refused sign-up stores nothing and its message names what happened instead of blaming
 * the address; a wrong address still gets the address message.
 */
#[Group('site')]
final class NewsletterBotProtectionTest extends SiteTestCase
{
    private const string ADDRESS_MESSAGE = 'Please check the e-mail address.';
    private const string TOO_FAST_MESSAGE = 'The form was sent before we could check that a person is sending it. Please wait a moment and send it again.';

    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_ANTISPAM_MIN' => '']];
    }

    public function testSetUpThePage(): void
    {
        $site = $this->site();
        $site->setting('extensions', $site->settingValue('extensions') . ',newsletter_signup');
        foreach (['mail_mode' => 'smtp', 'smtp_host' => '127.0.0.1', 'smtp_port' => '9', 'smtp_encryption' => 'none', 'smtp_user' => ''] as $name => $value) {
            $site->setting($name, $value);
        }
        $created = $site->mcpConfirmedResult('create_page', ['title' => 'Join', 'slug' => 'join', 'visible' => true]);
        $site->mcpResult('save_build', ['id' => $created['id'], 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => [['type' => 'newsletter_signup']]]]]]);
        $site->clearPageCache();
        $this->assertStringContainsString('data-wait="4"', $site->client()->get('/join')->body, 'the form asks for the product’s four seconds');
    }

    #[Depends('testSetUpThePage')]
    public function testASignUpOneSecondAfterLoadingIsRefusedAsTooFast(): void
    {
        $fields = $this->fields();
        sleep(1);
        $back = $this->send($fields + ['email' => 'quick@example.org']);
        $this->assertSame('too_fast', $this->code($back), $back);
        $page = $this->site()->client()->get($this->path($back))->body;
        $this->assertStringContainsString(self::TOO_FAST_MESSAGE, $page, 'the message says it was too fast');
        $this->assertStringNotContainsString(self::ADDRESS_MESSAGE, $page, 'and does not blame the address');
        $this->assertStored(0, 'quick@example.org');
    }

    #[Depends('testSetUpThePage')]
    public function testATimeMovedBackUnderTheSameSignatureIsRefusedWithoutBlamingTheAddress(): void
    {
        $fields = $this->fields();
        sleep(5);
        $back = $this->send(['as_time' => (string) ((int) $fields['as_time'] - 10)] + $fields + ['email' => 'earlier@example.org']);
        $this->assertUnverified($back, 'earlier@example.org');
    }

    #[Depends('testSetUpThePage')]
    public function testASignUpWithoutTimeAndSignatureIsRefusedWithoutBlamingTheAddress(): void
    {
        $fields = $this->fields();
        unset($fields['as_time'], $fields['as_signature']);
        sleep(5);
        $this->assertUnverified($this->send($fields + ['email' => 'unsigned@example.org']), 'unsigned@example.org');
    }

    #[Depends('testSetUpThePage')]
    public function testAFilledHoneypotStoresNothing(): void
    {
        $fields = $this->fields();
        sleep(5);
        $this->send(['email' => 'pot@example.org', 'website' => 'https://spam.example'] + $fields);
        $this->assertStored(0, 'pot@example.org');
    }

    #[Depends('testSetUpThePage')]
    public function testTheSixthSignUpOfAVisitorInTenMinutesIsRefused(): void
    {
        $fields = $this->fields();
        sleep(5);
        for ($n = 1; $n <= 5; $n++) {
            $this->assertSame('ok', $this->code($this->send($fields + ['email' => "reader$n@example.org"])), "sign-up $n");
        }
        $this->assertSame('limit', $this->code($this->send($fields + ['email' => 'reader6@example.org'])), 'the sixth');
        $this->assertStored(0, 'reader6@example.org');
        $this->assertSame(5, (int) $this->site()->value("SELECT COUNT(*) FROM tl_subscribers WHERE email LIKE 'reader_@example.org'"), 'five stored');
    }

    #[Depends('testSetUpThePage')]
    public function testAWrongAddressStillGetsTheAddressMessage(): void
    {
        $fields = $this->fields();
        sleep(5);
        $back = $this->send($fields + ['email' => 'test@example']);
        $this->assertSame('error', $this->code($back), $back);
        $this->assertStringContainsString(self::ADDRESS_MESSAGE, $this->site()->client()->get($this->path($back))->body);
        $this->assertStored(0, 'test@example');
    }

    /** The hidden fields of a freshly loaded sign-up (and a clean slate for the per-visitor limit). @return array<string, string> */
    private function fields(): array
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_ip_checks');
        $body = $site->client()->get('/join')->body;
        $this->assertSame(1, preg_match('#<form[^>]*class="tl-newsletter"[^>]*>.*?</form>#s', $body, $form), 'the page has the sign-up');
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $form[0], $hidden, PREG_SET_ORDER);
        $fields = ['website' => ''];
        foreach ($hidden as $h) {
            $fields[$h[1]] = html_entity_decode($h[2]);
        }

        return $fields;
    }

    /** @param array<string, string> $fields @return string where the sign-up sends the visitor */
    private function send(array $fields): string
    {
        $answer = $this->site()->client()->post('/subscribe', $fields);
        $this->assertSame(303, $answer->status, 'the sign-up redirects');

        return $answer->redirect;
    }

    private function code(string $back): string
    {
        return preg_match('/[?&]subscription=(\w+)/', $back, $m) ? $m[1] : '?';
    }

    private function path(string $back): string
    {
        return (string) preg_replace('/^https?:\/\/[^\/]+|#.*$/', '', $back);
    }

    private function assertUnverified(string $back, string $email): void
    {
        $this->assertSame('verification', $this->code($back), $back);
        $page = $this->site()->client()->get($this->path($back))->body;
        $this->assertStringContainsString('The form could not be verified. Reload the page and try again.', $page, 'the message says the form could not be verified');
        $this->assertStringNotContainsString(self::ADDRESS_MESSAGE, $page, 'and does not blame the address');
        $this->assertStored(0, $email);
    }

    private function assertStored(int $count, string $email): void
    {
        $this->assertSame($count, (int) $this->site()->value('SELECT COUNT(*) FROM tl_subscribers WHERE email = ?', [$email]), "subscribers with $email");
    }
}
