<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\Totp;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Site\Support\SoftwareAuthenticator;

/**
 * TALEA-210 single-site end-to-end tests:
 * - Site address is display-only in General and never separately editable (admin form or MCP update_settings).
 * - Without multisite, the address can still be changed via the primary host name in Settings -> Address and visibility.
 * - Passkey warning before changing when passkeys would stop working; passkey login works before and falls back safely after.
 * - Diverged site_url and site_domains primary are never silently overwritten when saving other settings.
 */
#[Group('site')]
final class SiteAddressSingleSiteTest extends SiteTestCase
{
    use SoftwareAuthenticator;

    public function testSiteUrlIsNotEditableInGeneralOrMcp(): void
    {
        $site = $this->site();
        $before = $site->settingValue('site_url');

        // Settings -> General displays the site address read-only without an editable input
        $general = $site->admin()->get('/admin.php?module=settings&tab=general');
        $this->assertSame(200, $general->status);
        $this->assertStringContainsString($before, $general->body);
        $this->assertStringNotContainsString('name="site_url"', $general->body, 'site_url must not be an editable input in General');
        $this->assertStringContainsString('tab=address', $general->body, 'General points to Address and visibility');

        // Crafted POST to Settings -> General cannot overwrite site_url
        $site->admin()->post('/admin.php?module=settings&action=save', [
            '_csrf' => $general->csrf(),
            'tab' => 'general',
            'site_name' => 'Single Site Kept',
            'site_url' => 'https://hijacked.example',
            'site_email' => 'admin@example.test',
            'time_zone' => 'Europe/Prague',
            'site_language' => 'en',
            'german_register' => 'informal',
            'home_page' => '0',
            'news_per_page' => '9',
        ]);
        $this->assertSame('Single Site Kept', $site->settingValue('site_name'));
        $this->assertSame($before, $site->settingValue('site_url'), 'saving General ignores any posted site_url');

        // MCP update_settings refuses direct site_url edits and still returns the current read-only value
        $mcp = $site->mcpResult('update_settings', ['settings' => ['site_url' => 'https://hijacked-mcp.example']]);
        $this->assertArrayHasKey('site_url', $mcp['errors'] ?? [], 'MCP update_settings must reject site_url');
        $this->assertStringContainsString('primary host name', (string) $mcp['errors']['site_url']);
        $this->assertSame($before, $mcp['settings']['site_url'] ?? null);
        $this->assertSame($before, $site->settingValue('site_url'));
    }

    public function testSingleSiteCanChangeAddressViaPrimaryHostWithPasskeyWarningAndLoginFlow(): void
    {
        $site = $this->site();
        $originalUrl = $site->settingValue('site_url');
        $port = $site->port;

        // Register a passkey for 127.0.0.1 and verify passkey login works
        $site->exec('DELETE FROM tl_user_passkeys');
        [$backupCodes, $backupJson] = Totp::backupCodes();
        $site->exec("UPDATE tl_users SET totp_backup_codes = ? WHERE username = 'admin'", [$backupJson]);
        [$key, $credId] = $this->registerKey('admin', '21000000-1111-4222-8333-444444444444', '127.0.0.1');

        $pkClient = $site->client('single-pk-before');
        $this->assertSame(200, $this->signInWithKey($pkClient, $key, $credId)->status, 'passkey signs in before host change');
        $this->assertStringContainsString('"csrf"', $pkClient->get('/admin.php?action=token')->body);

        // Address and visibility shows the primary host name form + passkey warning notice
        $addr = $site->admin()->get('/admin.php?module=settings&tab=address');
        $this->assertSame(200, $addr->status);
        $this->assertStringContainsString('name="primary_host"', $addr->body);
        $this->assertStringContainsString($originalUrl, $addr->body);
        $this->assertStringContainsString('passkeys', strtolower($addr->body));

        // Attempting to change primary host without confirmation is REFUSED with a warning and keeps both values intact
        $r1 = $site->admin()->post('/admin.php?module=settings&action=primary_host', [
            '_csrf' => $addr->csrf(),
            'primary_host' => 'new-single.test',
        ]);
        $this->assertSame(302, $r1->status);
        $this->assertSame($originalUrl, $site->settingValue('site_url'), 'site_url is unchanged before passkey confirmation');
        $afterWarn = $site->admin()->get('/admin.php?module=settings&tab=address');
        $this->assertStringContainsString('1 account(s)', $afterWarn->body);
        $this->assertStringContainsString('name="primary_host_confirm"', $afterWarn->body);
        $this->assertStringContainsString('value="new-single.test"', $afterWarn->body, 'typed host name is retained');

        // Passkey login STILL works after the refused change
        $pkStill = $site->client('single-pk-still');
        $this->assertSame(200, $this->signInWithKey($pkStill, $key, $credId)->status);

        // Confirming the warning applies the new primary host and derives site_url (preserving http + port)
        $r2 = $site->admin()->post('/admin.php?module=settings&action=primary_host', [
            '_csrf' => $afterWarn->csrf(),
            'primary_host' => 'new-single.test',
            'primary_host_confirm' => '1',
        ]);
        $this->assertSame(302, $r2->status);
        $expectedUrl = 'http://new-single.test:' . $port;
        $this->assertSame($expectedUrl, $site->settingValue('site_url'), 'site_url is derived from the new primary host');
        $this->assertSame('new-single.test', (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 1 AND is_primary = TRUE'));

        // Public canonical link reflects the new derived site address
        $home = $site->client('visitor')->get('/');
        $this->assertStringContainsString($expectedUrl, $home->body);

        // After host change, account can still sign in with password + backup code (no lockout)
        $fallbackClient = $site->client('single-fallback');
        $lp = $fallbackClient->get('/admin.php');
        $step2 = $fallbackClient->post('/admin.php', ['_csrf' => $lp->csrf(), 'username' => 'admin', 'password' => $site->password]);
        $this->assertSame(200, $step2->status);
        $done = $fallbackClient->post('/admin.php', ['_csrf' => $step2->csrf(), 'step' => 'code', 'code' => $backupCodes[0]]);
        $this->assertSame(302, $done->status, 'fallback sign-in with password + backup code still works after host change');

        // Restore original host for subsequent tests
        $restorePage = $site->admin()->get('/admin.php?module=settings&tab=address');
        $site->admin()->post('/admin.php?module=settings&action=primary_host', [
            '_csrf' => $restorePage->csrf(),
            'primary_host' => '127.0.0.1',
        ]);
        $this->assertSame($originalUrl, $site->settingValue('site_url'));
        $site->exec('DELETE FROM tl_user_passkeys');
        $site->exec("UPDATE tl_users SET totp_backup_codes = '' WHERE username = 'admin'");
    }

    public function testSingleSitePrimaryHostChangeWithPasskeyAndExpiredProofUsingPassword(): void
    {
        $site = $this->site();
        $originalUrl = $site->settingValue('site_url');
        $port = $site->port;

        // Sign in with remember-me and drop session cookie -> restored session WITHOUT fresh proof; then register passkey for 127.0.0.1
        $site->exec('DELETE FROM tl_user_passkeys');
        $stale = $site->client('single-stale-pw');
        $loginPage = $stale->get('/admin.php');
        $loginRes = $stale->post('/admin.php', [
            '_csrf' => $loginPage->csrf(),
            'username' => 'admin',
            'password' => $site->password,
            'remember' => '1',
        ]);
        $this->assertSame(302, $loginRes->status);
        $stale->dropCookie('talea');
        $this->registerKey('admin', '22800000-1111-4222-8333-444444444444', '127.0.0.1');

        try {
            // 1. First submit with valid password (no passkey confirmation yet): refused with passkey warning,
            //    retains primary_host as unsaved for reauth so the next submit opens the password dialog again.
            $addr = $stale->get('/admin.php?module=settings&tab=address');
            $this->assertSame(200, $addr->status);
            $r1 = $stale->post('/admin.php?module=settings&action=primary_host', [
                '_csrf' => $addr->csrf(),
                'primary_host' => 'pw-single.test',
                'current_password' => $site->password,
                'reauth_dialog' => 'primary-host-single',
            ]);
            $this->assertSame(302, $r1->status);
            $this->assertSame($originalUrl, $site->settingValue('site_url'));

            $afterWarn = $stale->get('/admin.php?module=settings&tab=address');
            $this->assertStringContainsString('name="primary_host_confirm"', $afterWarn->body);
            $this->assertStringContainsString('value="pw-single.test"', $afterWarn->body);
            $this->assertStringContainsString('data-reauth-unsaved="primary_host"', $afterWarn->body, 'passkey warning keeps primary_host unsaved for reauth');

            // 2. Submitting with checkbox ticked but wrong password keeps checkbox visible and checked (no loop dropping it)
            $rWrong = $stale->post('/admin.php?module=settings&action=primary_host', [
                '_csrf' => $afterWarn->csrf(),
                'primary_host' => 'pw-single.test',
                'primary_host_confirm_shown' => '1',
                'primary_host_confirm' => '1',
                'current_password' => 'wrong-password',
                'reauth_dialog' => 'primary-host-single',
            ]);
            $this->assertSame(302, $rWrong->status);
            $this->assertSame($originalUrl, $site->settingValue('site_url'));

            $afterWrong = $stale->get('/admin.php?module=settings&tab=address');
            $this->assertStringContainsString('name="primary_host_confirm" value="1" checked', $afterWrong->body, 'wrong password keeps primary_host_confirm checked');
            $this->assertStringContainsString('data-reauth-unsaved="primary_host"', $afterWrong->body);

            // 3. Confirming with checkbox ticked and valid password succeeds and updates primary host + site_url
            $r2 = $stale->post('/admin.php?module=settings&action=primary_host', [
                '_csrf' => $afterWrong->csrf(),
                'primary_host' => 'pw-single.test',
                'primary_host_confirm_shown' => '1',
                'primary_host_confirm' => '1',
                'current_password' => $site->password,
                'reauth_dialog' => 'primary-host-single',
            ]);
            $this->assertSame(302, $r2->status);
            $this->assertSame('http://pw-single.test:' . $port, $site->settingValue('site_url'));
            $this->assertSame('pw-single.test', (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 1 AND is_primary = TRUE'));
        } finally {
            // Restore original host and clean up passkeys
            $restorePage = $site->admin()->get('/admin.php?module=settings&tab=address');
            $site->admin()->post('/admin.php?module=settings&action=primary_host', [
                '_csrf' => $restorePage->csrf(),
                'primary_host' => '127.0.0.1',
                'primary_host_confirm' => '1',
            ]);
            $site->exec('DELETE FROM tl_user_passkeys');
        }
    }

    public function testDivergedSingleSiteValuesAreNotSilentlyOverwritten(): void
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_site_domains WHERE site_id = 1");
        $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, verified_at) VALUES (1, 'legacy-domain.test', TRUE, FALSE, CURRENT_TIMESTAMP)");
        $storedUrl = 'http://127.0.0.1:' . $site->port;
        $site->setting('site_url', $storedUrl);

        // Address and visibility shows mismatch warning and does not overwrite anything
        $addr = $site->admin()->get('/admin.php?module=settings&tab=address');
        $this->assertSame(200, $addr->status);
        $this->assertStringContainsString('legacy-domain.test', $addr->body);
        $this->assertStringContainsString($storedUrl, $addr->body);
        $this->assertStringContainsString('does not match', $addr->body);

        // Saving other settings in Address and visibility keeps both diverged values intact
        $site->admin()->post('/admin.php?module=settings&action=save', [
            '_csrf' => $addr->csrf(),
            'tab' => 'address',
            'maintenance' => '0',
            'maintenance_text' => 'Maintenance',
            'indexing' => '1',
            'redirect_to_site_url' => '0',
            'short_link_domain' => '',
        ]);
        $this->assertSame($storedUrl, $site->settingValue('site_url'));
        $this->assertSame('legacy-domain.test', (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 1 AND is_primary = TRUE'));

        // Saving General settings also keeps both diverged values intact
        $gen = $site->admin()->get('/admin.php?module=settings&tab=general');
        $site->admin()->post('/admin.php?module=settings&action=save', [
            '_csrf' => $gen->csrf(),
            'tab' => 'general',
            'site_name' => 'Still Diverged',
            'site_email' => 'admin@example.test',
            'time_zone' => 'Europe/Prague',
            'site_language' => 'en',
            'german_register' => 'informal',
            'home_page' => '0',
            'news_per_page' => '9',
        ]);
        $this->assertSame($storedUrl, $site->settingValue('site_url'));
        $this->assertSame('legacy-domain.test', (string) $site->value('SELECT host FROM tl_site_domains WHERE site_id = 1 AND is_primary = TRUE'));
    }

    public function testEmptySiteUrlIsNeverPrefilledFromUnconfirmedRequestHost(): void
    {
        $site = $this->site();
        $originalUrl = 'http://127.0.0.1:' . $site->port;
        $hostHeaders = ['Host: unconfirmed-header.test:' . $site->port];

        try {
            // Sign in on the unconfirmed host while site_url is empty and 0 verified domain rows exist
            $site->exec('DELETE FROM tl_site_domains WHERE site_id = 1');
            $site->setting('site_url', '');

            $admin = $site->client('single-unconfirmed-host');
            $login = $admin->get('/admin.php', $hostHeaders);
            $this->assertSame(302, $admin->post('/admin.php', [
                '_csrf' => $login->csrf(),
                'username' => 'admin',
                'password' => $site->password,
            ], $hostHeaders)->status);

            // 1. Empty site_url and 0 verified domain rows: admin GET with unconfirmed HTTP_HOST must NOT write HTTP_HOST into site_url
            $res = $admin->get('/admin.php?module=settings&tab=address', $hostHeaders);
            $this->assertSame(200, $res->status);
            $this->assertSame('', $site->settingValue('site_url'), 'empty site_url must never be pre-filled from unconfirmed HTTP_HOST');

            // 2. Empty site_url WITH a verified primary domain row in site_domains: admin GET derives site_url from the DB row, never HTTP_HOST
            $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, verified_at) VALUES (1, 'confirmed-db.test', TRUE, FALSE, CURRENT_TIMESTAMP)");
            $res2 = $admin->get('/admin.php?module=settings&tab=address', $hostHeaders);
            $this->assertSame(200, $res2->status);
            $this->assertSame('https://confirmed-db.test', $site->settingValue('site_url'), 'empty site_url derives from verified primary domain in DB, never HTTP_HOST');
        } finally {
            $site->exec('DELETE FROM tl_site_domains WHERE site_id = 1');
            $site->exec("INSERT INTO tl_site_domains (site_id, host, is_primary, redirect_to_primary, verified_at) VALUES (1, '127.0.0.1', TRUE, FALSE, CURRENT_TIMESTAMP)");
            $site->setting('site_url', $originalUrl);
        }
    }
}
