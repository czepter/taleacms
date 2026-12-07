<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Captcha;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * #358: a CAPTCHA secret that is stored but cannot be opened (TALEA_SECRET_KEY changed) must not switch the CAPTCHA off. It stays on,
 * cannot check an answer, and captcha_fail_open decides. Outside the base class's transaction, like SealedSecretsTest.
 */
#[CoversClass(Captcha::class)]
final class CaptchaSecretTest extends DatabaseTestCase
{
    private const string SECRET = '5f0c6e1a9b2d4f8e7a3c1b0d9e8f7a6b5c4d3e2f1a0b9c8d7e6f5a4b3c2d1e0f';
    private const string OTHER = 'aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->pdo()->commit();
        putenv('TALEA_SECRET_KEY');
        $this->clean();
    }

    protected function tearDown(): void
    {
        putenv('TALEA_SECRET_KEY');
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        $this->db()->run("DELETE FROM {settings} WHERE name IN ('captcha_provider', 'captcha_site_key', 'captcha_secret', 'captcha_fail_open', 'secret_key')");
    }

    private function settings(): Settings
    {
        return new Settings($this->db());
    }

    private function configure(): void
    {
        putenv('TALEA_SECRET_KEY=' . self::SECRET);
        $settings = $this->settings();
        $settings->set('captcha_provider', 'hcaptcha');
        $settings->set('captcha_site_key', 'site-key');
        $settings->set('captcha_secret', 'the-secret');
    }

    public function testAReadableSecretKeepsTheCaptchaOn(): void
    {
        $this->configure();
        $this->assertSame('hcaptcha', Captcha::provider($this->settings()));
        $this->assertNull(Captcha::secretProblem($this->settings()), 'System status has nothing to say');
    }

    public function testNoSecretAtAllStillMeansOff(): void
    {
        putenv('TALEA_SECRET_KEY=' . self::SECRET);
        $settings = $this->settings();
        $settings->set('captcha_provider', 'hcaptcha');
        $settings->set('captcha_site_key', 'site-key');
        $this->assertNull(Captcha::provider($this->settings()), 'a provider without a secret is not set up');
    }

    public function testAnUnreadableSecretKeepsItOnAndTheFailOpenSettingDecides(): void
    {
        $this->configure();
        putenv('TALEA_SECRET_KEY=' . self::OTHER);
        $settings = $this->settings();
        $this->assertSame('', $settings->get('captcha_secret'), 'the secret reads as empty');
        $this->assertSame('hcaptcha', Captcha::provider($settings), 'but the CAPTCHA does not turn itself off');
        $this->assertNotSame('', Captcha::widget($settings), 'the forms still carry the widget');

        $request = new Request([], ['h-captcha-response' => 'an-answer'], ['REQUEST_METHOD' => 'POST']);
        $verified = Captcha::verify($settings, $request);
        $this->assertNull($verified, 'an answer cannot be checked without the secret – no answer is sent to the provider');
        $this->assertTrue(Captcha::accepted($settings, $verified), 'fail-open (the default): the form is accepted on the built-in protection alone');
        $this->assertStringContainsString('accepted on the built-in protection alone', (string) Captcha::secretProblem($settings), 'System status flags it and says what happens to the forms');
        $settings->set('captcha_fail_open', '0');
        $this->assertStringContainsString('forms are refused', (string) Captcha::secretProblem($this->settings()));
        $this->assertFalse(Captcha::accepted($this->settings(), Captcha::verify($this->settings(), $request)), 'fail-closed: the form is refused');
    }
}
