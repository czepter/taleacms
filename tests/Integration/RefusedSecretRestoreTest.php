<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Admin\SensitiveSettings;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * A save of sensitive settings without a fresh proof puts the old values back. A sealed secret that cannot be opened (TALEA_SECRET_KEY
 * changed) reads as empty, so putting back "what it read" would erase it for good: the stored value itself goes back. Outside the base
 * class's transaction, like CaptchaSecretTest.
 */
#[CoversClass(SensitiveSettings::class)]
final class RefusedSecretRestoreTest extends DatabaseTestCase
{
    private const string SECRET = '5f0c6e1a9b2d4f8e7a3c1b0d9e8f7a6b5c4d3e2f1a0b9c8d7e6f5a4b3c2d1e0f';
    private const string OTHER = 'aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44ee55ff66aa11bb22cc33dd44';
    private const array KEYS = ['captcha_secret', 'smtp_password', 'smtp_host'];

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
        $this->db()->run("DELETE FROM {settings} WHERE name IN ('captcha_secret', 'smtp_password', 'smtp_host', 'secret_key')");
    }

    private function settings(): Settings
    {
        return new Settings($this->db());
    }

    /** What an admin save does with a refused proof: snapshot, the typed values land, then the old ones go back. */
    private function refusedSave(Settings $settings): void
    {
        $before = SensitiveSettings::snapshot($settings, self::KEYS);
        $stored = SensitiveSettings::stored($settings, self::KEYS);
        $settings->set('captcha_secret', 'typed-by-a-thief');
        $settings->set('smtp_host', 'evil.example');
        SensitiveSettings::restore($settings, SensitiveSettings::changed($settings, $before), $before, $stored);
    }

    public function testAnUnreadableSealedSecretStaysAsItWasWhenTheSaveIsRefused(): void
    {
        putenv('TALEA_SECRET_KEY=' . self::SECRET);
        $this->settings()->set('captcha_secret', 'the-secret');
        $this->settings()->set('smtp_host', 'mail.example');
        $sealed = $this->settings()->raw('captcha_secret');
        $this->assertStringStartsWith('sealed:', $sealed);

        putenv('TALEA_SECRET_KEY=' . self::OTHER); // the key is gone: the secret reads as empty
        $this->refusedSave($this->settings());

        $fresh = $this->settings();
        $this->assertSame($sealed, $fresh->raw('captcha_secret'), 'the stored value is back, not an empty string');
        $this->assertSame('mail.example', $fresh->get('smtp_host'), 'a plain value goes back as before');
        putenv('TALEA_SECRET_KEY=' . self::SECRET);
        $this->assertSame('the-secret', $this->settings()->get('captcha_secret'), 'and it opens again with the right key');
    }

    public function testAReadableSecretStaysTheSameWhenTheSaveIsRefused(): void
    {
        putenv('TALEA_SECRET_KEY=' . self::SECRET);
        $this->settings()->set('captcha_secret', 'the-secret');
        $this->refusedSave($this->settings());

        $this->assertSame('the-secret', $this->settings()->get('captcha_secret'));
    }

    public function testAPlainSecretWithoutAKeyComesBackPlain(): void
    {
        $this->settings()->set('smtp_password', 'plain-one');
        $settings = $this->settings();
        $before = SensitiveSettings::snapshot($settings, ['smtp_password']);
        $stored = SensitiveSettings::stored($settings, ['smtp_password']);
        $settings->set('smtp_password', 'changed');
        SensitiveSettings::restore($settings, ['smtp_password'], $before, $stored);

        $this->assertSame('plain-one', $this->settings()->get('smtp_password'));
    }
}
