<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Support\TestDatabase;

/**
 * A save of settings that holds a protected change decides the proof before it writes anything: a refused value is never stored, not
 * even for a moment (a trigger records every write of the settings table), while the other fields of the same save are stored as before.
 */
#[Group('site')]
final class SettingsWriteOrderTest extends SiteTestCase
{
    /** An administrator whose sign-in was restored from "stay signed in": signed in, with no proof recorded in the session. */
    private function stale(): Http
    {
        $site = $this->site();
        $browser = $site->client('stale-' . bin2hex(random_bytes(3)));
        $csrf = $browser->get('/admin.php')->csrf();
        $browser->post('/admin.php', ['_csrf' => $csrf, 'username' => 'admin', 'password' => $site->password, 'remember' => '1']);
        $browser->dropCookie('talea');
        $this->assertStringContainsString('"csrf"', $browser->get('/admin.php?action=token')->body, 'the sign-in is restored');

        return $browser;
    }

    /** @param array<string, mixed> $fields */
    private function post(Http $as, string $path, array $fields): Response
    {
        $csrf = (string) ($as->get('/admin.php?action=token')->json()['csrf'] ?? '');

        return $as->post($path, $fields + ['_csrf' => $csrf]);
    }

    /** Every insert and update of tl_settings from now on is recorded by name in tl_test_setting_writes. */
    private function recordWrites(): void
    {
        $pdo = $this->site()->pdo;
        $pdo->exec('CREATE TABLE IF NOT EXISTS tl_test_setting_writes (name VARCHAR(100) NOT NULL)');
        $pdo->exec('DELETE FROM tl_test_setting_writes');
        if (TestDatabase::isPostgres()) {
            $pdo->exec('CREATE OR REPLACE FUNCTION tl_test_setting_write() RETURNS trigger AS $body$ BEGIN INSERT INTO tl_test_setting_writes (name) VALUES (NEW.name); RETURN NEW; END $body$ LANGUAGE plpgsql');
            $pdo->exec('DROP TRIGGER IF EXISTS tl_test_setting_written ON tl_settings');
            $pdo->exec('CREATE TRIGGER tl_test_setting_written AFTER INSERT OR UPDATE ON tl_settings FOR EACH ROW EXECUTE FUNCTION tl_test_setting_write()');

            return;
        }
        foreach (['INSERT' => 'tl_test_setting_inserted', 'UPDATE' => 'tl_test_setting_updated'] as $event => $name) {
            $pdo->exec("DROP TRIGGER IF EXISTS $name");
            $pdo->exec("CREATE TRIGGER $name AFTER $event ON tl_settings FOR EACH ROW BEGIN INSERT INTO tl_test_setting_writes (name) VALUES (NEW.name); END");
        }
    }

    /** @return list<string> the names written since recordWrites() */
    private function written(): array
    {
        return array_map('strval', array_column($this->site()->rows('SELECT name FROM tl_test_setting_writes'), 'name'));
    }

    public function testARefusedConnectionIsNeverWrittenAndTheOtherFieldsAre(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $hostBefore = $site->settingValue('smtp_host');
        $this->recordWrites();

        $this->post($stale, '/admin.php?module=settings&action=save', ['tab' => 'mail', 'mail_mode' => 'smtp', 'smtp_host' => 'smtp.elsewhere.example',
            'smtp_port' => '2525', 'smtp_password' => 'typed-password', 'mail_from_name' => 'Written Sender', 'current_password' => 'not-the-password']);

        $written = $this->written();
        foreach (['mail_mode', 'smtp_host', 'smtp_port', 'smtp_password'] as $key) {
            $this->assertNotContains($key, $written, "$key is not written while the proof is missing");
        }
        $this->assertContains('mail_from_name', $written, 'a field that needs no proof is saved with the same request');
        $this->assertSame('Written Sender', $site->settingValue('mail_from_name'));
        $this->assertSame($hostBefore, $site->settingValue('smtp_host'));

        $page = $stale->get('/admin.php?module=settings&tab=mail')->body;
        $this->assertStringContainsString('smtp.elsewhere.example', $page, 'what was typed goes back into the form');
        $this->assertStringNotContainsString('typed-password', $page, 'a secret is never printed back');
    }

    public function testARefusedWeakerSignInIsNeverWritten(): void
    {
        $site = $this->site();
        $site->setting('passkey_only', '1'); // not in force without a passkey of this host, so the administrator still signs in with the password
        $stale = $this->stale();
        $this->recordWrites();

        try {
            $this->post($stale, '/admin.php?module=settings&action=save', ['tab' => 'general', 'site_name' => 'Renamed Site', 'current_password' => 'not-the-password']); // passkey_only unticked

            $written = $this->written();
            $this->assertNotContains('passkey_only', $written, 'turning passkey-only off is not written while the proof is missing');
            $this->assertNotContains('require_2fa', $written);
            $this->assertSame('1', $site->settingValue('passkey_only'));
            $this->assertSame('Renamed Site', $site->settingValue('site_name'), 'the other fields are saved');
        } finally {
            $site->setting('passkey_only', '0');
        }
    }

    public function testAProvenChangeIsWrittenOnce(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $this->recordWrites();

        $this->post($stale, '/admin.php?module=settings&action=save', ['tab' => 'webhooks', 'webhook_url' => 'https://hooks.example.com/published', 'webhook_enquiries' => '', 'current_password' => $site->password]);

        $this->assertSame(['webhook_url'], array_values(array_filter($this->written(), static fn (string $name): bool => $name === 'webhook_url')), 'written once, not written and put back');
        $this->assertSame('https://hooks.example.com/published', $site->settingValue('webhook_url'));
    }
}
