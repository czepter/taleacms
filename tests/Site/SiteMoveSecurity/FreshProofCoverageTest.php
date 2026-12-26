<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A stolen session must not change what runs on the site, where its data goes or where its backups go without a proof of identity
 * (#359): code for every page and for one page, connections, webhooks, backup settings, restoring a backup, importing and exporting a
 * site. What was typed stays in the form; a proof younger than ten minutes (a credential sign-in) or the password typed with the save is enough.
 */
#[Group('site')]
final class FreshProofCoverageTest extends SiteTestCase
{
    private const string CODE = '<script>var tracked = 1;</script>';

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

    /** @param array<string, mixed> $fields */
    private function saveSettings(Http $as, string $tab, array $fields): Response
    {
        return $this->post($as, '/admin.php?module=settings&action=save', ['tab' => $tab] + $fields);
    }

    private function backupFiles(string $pattern = '*'): array
    {
        return glob($this->site()->path('storage/backups/' . $pattern)) ?: [];
    }

    public function testSiteCodeNeedsAProofAndWhatWasTypedStays(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $tab = '/admin.php?module=settings&tab=analytics&service=custom-code';

        $this->saveSettings($stale, 'analytics', ['service' => 'custom-code', 'head_code' => self::CODE]);
        $this->assertSame('', $site->settingValue('head_code'), 'code for every page is not saved without proof');
        $page = $stale->get($tab);
        $this->assertStringContainsString('(code for every page)', $page->body, 'the refusal says what was not changed');
        $this->assertStringContainsString(htmlspecialchars(self::CODE), $page->body, 'what was typed stays in the form');
        $this->assertStringContainsString('aria-invalid="true"', $page->body, 'and the field is marked');
        $this->assertStringContainsString('name="current_password"', $page->body, 'the confirmation is asked for on the page');
        $this->assertStringNotContainsString(htmlspecialchars(self::CODE), $stale->get($tab)->body, 'it is shown once, the saved value is still empty');

        $this->saveSettings($stale, 'analytics', ['service' => 'custom-code', 'head_code' => self::CODE, 'current_password' => 'wrong password']);
        $this->assertSame('', $site->settingValue('head_code'), 'a wrong password is no proof');
        $this->saveSettings($stale, 'analytics', ['service' => 'custom-code', 'head_code' => self::CODE, 'current_password' => $site->password]);
        $this->assertSame(self::CODE, $site->settingValue('head_code'), 'with the password it is saved');

        $stale->get($tab); // the messages of the attempts so far are read
        $this->saveSettings($stale, 'analytics', ['service' => 'custom-code', 'head_code' => str_replace("\n", "\r\n", self::CODE)]);
        $this->assertSame(self::CODE, $site->settingValue('head_code'), 'the same code needs no proof, and its line endings do not count');
        $this->assertStringNotContainsString('were not changed (code', $stale->get($tab)->body, 'no refusal for what did not change');

        $this->saveSettings($stale, 'analytics', ['service' => 'custom-code', 'head_code' => '']);
        $this->assertSame(self::CODE, $site->settingValue('head_code'), 'removing it is a change too');
        $site->setting('head_code', '');
    }

    public function testScriptHostsAndTheCookieCodeNeedAProof(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $this->saveSettings($stale, 'analytics', ['service' => 'matomo', 'matomo_url' => 'https://stats.evil.example/', 'matomo_id' => '1']);
        $this->assertSame('', $site->settingValue('matomo_url'), 'a script host is not set without proof');
        $this->saveSettings($stale, 'cookies', ['cookies_mode' => 'builtin', 'marketing_code' => self::CODE, 'cookies_external_code' => self::CODE]);
        $this->assertSame('', $site->settingValue('marketing_code') . $site->settingValue('cookies_external_code'), 'neither is the code for after consent');
        $this->saveSettings($stale, 'cookies', ['cookies_mode' => 'builtin', 'cookies_text' => 'We use cookies.', 'marketing_code' => '']);
        $this->assertSame('We use cookies.', $site->settingValue('cookies_text'), 'the rest of the tab is saved, as before');
        $this->saveSettings($stale, 'cookies', ['cookies_mode' => 'builtin', 'marketing_code' => self::CODE, 'current_password' => $site->password]);
        $this->assertSame(self::CODE, $site->settingValue('marketing_code'), 'with the password it is saved');
        $site->setting('marketing_code', '');
    }

    public function testConnectionsWebhooksAndBackupSettingsNeedAProof(): void
    {
        $site = $this->site();
        $stale = $this->stale();

        $this->saveSettings($stale, 'webhooks', ['webhook_url' => 'https://evil.example/hook', 'webhook_enquiries' => 'https://evil.example/enquiries']);
        $this->assertSame('', $site->settingValue('webhook_url') . $site->settingValue('webhook_enquiries'), 'a webhook is not set without proof');
        $this->assertStringContainsString('https://evil.example/hook', $stale->get('/admin.php?module=settings&tab=webhooks')->body, 'the typed address stays in the form');

        $remoteBefore = $site->settingValue('remote_backup'); // the stored row, untouched by a refused save (no row = the default "off")
        $this->saveSettings($stale, 'backups', ['remote_backup' => 'ftp', 'backup_host' => 'ftp.evil.example', 'backup_password' => 'a-secret-to-keep-out', 'auto_backups' => '']);
        $this->assertSame($remoteBefore, $site->settingValue('remote_backup'), 'the copy of the backups goes nowhere new without proof');
        $this->assertSame('', $site->settingValue('backup_host') . $site->settingValue('backup_password'));
        $form = $stale->get('/admin.php?module=settings&tab=backups')->body;
        $this->assertStringContainsString('ftp.evil.example', $form, 'the typed host stays in the form');
        $this->assertStringNotContainsString('a-secret-to-keep-out', $form, 'a secret is never printed back');

        $this->saveSettings($stale, 'mail', ['mail_mode' => 'smtp', 'smtp_host' => 'smtp.evil.example', 'smtp_port' => '25', 'smtp_user' => 'u', 'smtp_password' => 'p']);
        $this->assertSame('', $site->settingValue('smtp_host') . $site->settingValue('smtp_user'), 'the mail server is not changed without proof: every password reset would go through it');
        $this->saveSettings($stale, 'cookies', ['cookies_mode' => 'builtin', 'captcha_provider' => 'turnstile', 'captcha_site_key' => 'k', 'captcha_secret' => 's']);
        $this->assertSame('', $site->settingValue('captcha_provider'), 'nor the CAPTCHA service');

        $this->saveSettings($stale, 'general', ['site_name' => 'Renamed in a stale session', 'site_url' => $site->settingValue('site_url')]);
        $this->assertSame('Renamed in a stale session', $site->settingValue('site_name'), 'what is not on the list needs no proof');

        $this->saveSettings($stale, 'webhooks', ['webhook_url' => 'https://hooks.example/ok', 'current_password' => $site->password]);
        $this->assertSame('https://hooks.example/ok', $site->settingValue('webhook_url'), 'with the password it is saved');
        $this->saveSettings($site->admin(), 'webhooks', ['webhook_url' => '']); // the administrator signed in a moment ago: a proof of kind password
        $this->assertSame('', $site->settingValue('webhook_url'), 'a credential sign-in in the last ten minutes is proof enough');
    }

    public function testTheSiteAddressNeedsAProof(): void
    {
        // reset and invitation links are built from the site address: a stolen session must not point it at another host
        $site = $this->site();
        $stale = $this->stale();
        $address = $site->settingValue('site_url');

        $this->saveSettings($stale, 'general', ['site_name' => 'Renamed while stale', 'site_url' => 'https://attacker.example']);
        $this->assertSame($address, $site->settingValue('site_url'), 'the address is not changed without proof');
        $this->assertSame('Renamed while stale', $site->settingValue('site_name'), 'the rest of the tab is saved');
        $this->assertStringContainsString('(the site address)', $stale->get('/admin.php?module=settings&tab=general')->body, 'the refusal says what was not changed');

        $redirectBefore = $site->settingValue('redirect_to_site_url'); // no row = the default "0"
        $this->saveSettings($stale, 'address', ['redirect_to_site_url' => '1']);
        $this->assertSame($redirectBefore, $site->settingValue('redirect_to_site_url'), 'nor the redirect to it');
        $this->saveSettings($stale, 'address', ['redirect_to_site_url' => '1', 'current_password' => $site->password]);
        $this->assertSame('1', $site->settingValue('redirect_to_site_url'), 'with the password it is saved');
        $site->setting('redirect_to_site_url', '0');

        // printed short addresses and QR codes are built from the short-link domain: setting and clearing it need a proof
        $site->setting('extensions', $site->settingValue('extensions') . ',short_links'); // the field is shown only with the feature on
        $this->saveSettings($stale, 'address', ['short_link_domain' => 'go.attacker.example']);
        $this->assertSame('', $site->settingValue('short_link_domain'), 'the short-link domain is not set without proof');
        $this->assertStringContainsString('go.attacker.example', $stale->get('/admin.php?module=settings&tab=address')->body, 'the typed domain stays in the form');
        $this->saveSettings($stale, 'address', ['short_link_domain' => 'go.example.com', 'current_password' => $site->password]);
        $this->assertSame('go.example.com', $site->settingValue('short_link_domain'), 'with the password it is saved');
        $this->saveSettings($this->stale(), 'address', ['short_link_domain' => '']);
        $this->assertSame('go.example.com', $site->settingValue('short_link_domain'), 'clearing it is a change too');
        $site->setting('short_link_domain', '');

        $stale->get('/admin.php?module=settings&tab=general'); // the messages of the attempts so far are read
        $this->saveSettings($stale, 'general', ['site_url' => $address]);
        $this->assertStringNotContainsString('(the site address)', $stale->get('/admin.php?module=settings&tab=general')->body, 'the same address needs no proof');
    }

    public function testTheCaptchaFallbackNeedsAProof(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $before = $site->settingValue('captcha_fail_open');
        $this->saveSettings($stale, 'cookies', ['cookies_mode' => 'builtin']); // an unticked flag is off
        $this->assertSame($before, $site->settingValue('captcha_fail_open'), 'what happens when the CAPTCHA is down is not changed without proof');
    }

    public function testANewWebhookSecretNeedsAProof(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $secret = $site->settingValue('webhook_secret');
        $this->post($stale, '/admin.php?module=settings&action=new_webhook_secret', ['tab' => 'webhooks']);
        $this->assertSame($secret, $site->settingValue('webhook_secret'), 'the signing secret stays');
        $this->post($stale, '/admin.php?module=settings&action=new_webhook_secret', ['tab' => 'webhooks', 'current_password' => $site->password]);
        $this->assertNotSame($secret, $site->settingValue('webhook_secret'), 'with the password it is renewed');
    }

    public function testRestoringABackupNeedsAProofAndDownloadsAreButtons(): void
    {
        $site = $this->site();
        $this->post($site->admin(), '/admin.php?module=settings&action=backup', ['tab' => 'backups']);
        $files = array_map('basename', $this->backupFiles('talea-*'));
        $this->assertNotSame([], $files, 'a backup exists');
        $file = $files[0];

        $this->assertSame(302, $site->admin()->get('/admin.php?module=settings&action=download_backup&file=' . $file)->status, 'a link does not download a backup');
        $download = $this->post($site->admin(), '/admin.php?module=settings&action=download_backup', ['file' => $file]);
        $this->assertSame(200, $download->status);
        $this->assertSame("\x1f\x8b", substr($download->body, 0, 2), 'a button does: the gzip file');

        $stale = $this->stale();
        $before = count($this->backupFiles());
        $this->post($stale, '/admin.php?module=settings&action=restore_backup', ['file' => $file, 'tab' => 'backups']);
        $this->assertCount($before, $this->backupFiles(), 'nothing was restored: no safety backup was made');
        $this->assertStringContainsString('Nothing was restored', $stale->get('/admin.php?module=settings&tab=backups')->body, 'and the page says so');

        $this->post($stale, '/admin.php?module=settings&action=restore_backup', ['file' => $file, 'tab' => 'backups', 'current_password' => $site->password]);
        $this->assertNotSame([], $this->backupFiles('*beforerestore*'), 'with the password the database is restored (after a safety backup)');
    }

    public function testDownloadingABackupNeedsAProof(): void
    {
        $site = $this->site();
        $this->post($site->admin(), '/admin.php?module=settings&action=backup', ['tab' => 'backups']);
        $files = array_map('basename', $this->backupFiles('talea-*'));
        $this->assertNotSame([], $files, 'a backup exists');
        $file = $files[0];
        $this->assertStringContainsString('id="download-proof-dialog"', $site->admin()->get('/admin.php?module=settings&tab=backups')->body, 'the download buttons have a confirmation of their own');

        $stale = $this->stale();
        $refused = $this->post($stale, '/admin.php?module=settings&action=download_backup', ['file' => $file, 'reauth_dialog' => 'download-proof']);
        $this->assertSame(302, $refused->status, 'no file without proof');
        $this->assertNotSame("\x1f\x8b", substr($refused->body, 0, 2));
        $page = $stale->get('/admin.php?module=settings&tab=backups')->body;
        $this->assertStringContainsString('Nothing was downloaded', $page, 'the page says why');
        $this->assertMatchesRegularExpression('/id="download-proof-dialog"[^>]* open /', $page, 'and opens the confirmation again');
        $this->assertMatchesRegularExpression('/<button class="btn" type="submit" name="file" value="' . preg_quote($file, '/') . '">Download<\/button>/', $page, 'whose button downloads that file');

        $download = $this->post($stale, '/admin.php?module=settings&action=download_backup', ['file' => $file, 'current_password' => $site->password]);
        $this->assertSame(200, $download->status);
        $this->assertSame("\x1f\x8b", substr($download->body, 0, 2), 'with the password the file comes');
        $this->assertSame(404, $this->post($stale, '/admin.php?module=settings&action=download_backup', ['file' => '../config.php', 'current_password' => $site->password])->status, 'a name outside the backups is still refused');
    }

    /** An editor (not an administrator) signed in with the password: a fresh proof, but no rights to the site's files. */
    private function editor(): Http
    {
        $site = $this->site();
        if ((int) $site->value("SELECT COUNT(*) FROM tl_users WHERE username = 'files-editor'") === 0) {
            $site->exec("INSERT INTO tl_users (username, password, name, email, admin, language) SELECT 'files-editor', password, 'Files editor', 'files-editor@example.test', 1, '' FROM tl_users WHERE username = 'admin'");
        }
        $browser = $site->client('editor-' . bin2hex(random_bytes(3)));
        $site->signIn($browser, 'files-editor');

        return $browser;
    }

    public function testDownloadingAnExportNeedsAProof(): void
    {
        $site = $this->site();
        // an export made before this version: a file in the folder, not made by this test run's code
        $file = 'export-20250101-120000.zip';
        $content = 'PK' . random_bytes(2048);
        @mkdir($site->path('storage/backups'), 0775, true);
        file_put_contents($site->path('storage/backups/' . $file), $content);
        $page = $site->admin()->get('/admin.php?module=transfer')->body;
        $this->assertStringContainsString('id="export-download-proof-dialog"', $page, 'the download buttons have a confirmation of their own');
        $this->assertMatchesRegularExpression('/form="export-download-form"[^>]* name="file" value="' . preg_quote($file, '/') . '"/', $page, 'the download button sends that form');

        $stale = $this->stale();
        $this->assertSame(302, $stale->get('/admin.php?module=transfer&action=download&file=' . $file)->status, 'a link downloads nothing');
        $refused = $this->post($stale, '/admin.php?module=transfer&action=download', ['file' => $file, 'reauth_dialog' => 'export-download-proof']);
        $this->assertSame(302, $refused->status, 'no file without proof');
        $this->assertNotSame($content, $refused->body);
        $list = $stale->get('/admin.php?module=transfer')->body;
        $this->assertStringContainsString('Nothing was downloaded', $list, 'the list says why');
        $this->assertMatchesRegularExpression('/id="export-download-proof-dialog"[^>]* open /', $list, 'and opens the confirmation again');
        $this->assertMatchesRegularExpression('/<button class="btn" type="submit" name="file" value="' . preg_quote($file, '/') . '">Download<\/button>/', $list, 'whose button downloads that file');
        $this->assertDoesNotMatchRegularExpression('/id="export-proof-dialog"[^>]* open /', $list, 'the dialog of a new export stays shut');

        $download = $this->post($stale, '/admin.php?module=transfer&action=download', ['file' => $file, 'current_password' => $site->password]);
        $this->assertSame(200, $download->status);
        $this->assertSame($content, $download->body, 'with the password the whole file comes');
        $this->assertSame(404, $this->post($stale, '/admin.php?module=transfer&action=download', ['file' => '../config.php', 'current_password' => $site->password])->status, 'a name outside the exports is still refused');

        $editor = $this->editor();
        $answer = $this->post($editor, '/admin.php?module=transfer&action=download', ['file' => $file, 'current_password' => $site->password]);
        $this->assertNotSame($content, $answer->body, 'an editor gets no export');
        $this->assertNotSame(200, $answer->status);
        unlink($site->path('storage/backups/' . $file));
    }

    public function testTheMediaZipNeedsAProofBeforeItIsPacked(): void
    {
        $site = $this->site();
        @mkdir($site->path('media'), 0775, true);
        file_put_contents($site->path('media/proof-original.jpg'), random_bytes(512));
        $cache = fn (): array => glob($site->path('storage/cache/media-*.zip')) ?: [];
        $this->assertStringContainsString('id="media-download-proof-dialog"', $site->admin()->get('/admin.php?module=settings&tab=backups')->body, 'the media button has a confirmation of its own');

        $stale = $this->stale();
        $this->assertSame('text/html; charset=utf-8', strtolower($stale->get('/admin.php?module=settings&action=media_backup')->headers['content-type'] ?? ''), 'a GET packs nothing');
        $refused = $this->post($stale, '/admin.php?module=settings&action=media_backup', ['reauth_dialog' => 'media-download-proof']);
        $this->assertSame(302, $refused->status, 'no ZIP without proof');
        $this->assertNotSame('application/zip', strtolower($refused->headers['content-type'] ?? ''));
        $this->assertSame([], $cache(), 'and nothing was packed');
        $page = $stale->get('/admin.php?module=settings&tab=backups')->body;
        $this->assertStringContainsString('Nothing was downloaded', $page, 'the page says why');
        $this->assertMatchesRegularExpression('/id="media-download-proof-dialog"[^>]* open /', $page, 'and opens the confirmation again');
        $this->assertDoesNotMatchRegularExpression('/id="(download|restore)-proof-dialog"[^>]* open /', $page, 'the backup dialogs stay shut');

        $zip = $this->post($stale, '/admin.php?module=settings&action=media_backup', ['current_password' => $site->password]);
        $this->assertSame('application/zip', strtolower($zip->headers['content-type'] ?? ''), 'with the password the ZIP comes');
        $this->assertSame('PK', substr($zip->body, 0, 2));

        $answer = $this->post($this->editor(), '/admin.php?module=settings&action=media_backup', ['current_password' => $site->password]);
        $this->assertNotSame('application/zip', strtolower($answer->headers['content-type'] ?? ''), 'an editor gets no ZIP');
        unlink($site->path('media/proof-original.jpg'));
    }

    public function testExportNeedsAProofAndItsDownloadIsAButton(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $this->post($stale, '/admin.php?module=transfer&action=export', []);
        $this->assertSame([], $this->backupFiles('export-*'), 'no export without proof');
        $this->assertStringContainsString('Nothing was imported or exported', $stale->get('/admin.php?module=transfer')->body);

        $this->post($stale, '/admin.php?module=transfer&action=export', ['current_password' => $site->password]);
        preg_match('/export-[0-9a-z-]+\.zip/', $site->admin()->get('/admin.php?module=transfer')->body, $m);
        $this->assertNotSame([], $m, 'with the password the export is made');
        $this->assertSame(302, $site->admin()->get('/admin.php?module=transfer&action=download&file=' . $m[0])->status, 'a link does not download it');
        $zip = $this->post($site->admin(), '/admin.php?module=transfer&action=download', ['file' => $m[0]]);
        $this->assertSame('PK', substr($zip->body, 0, 2), 'a button does');
    }

    public function testStartingAnImportNeedsAProofAndTheOptionsStay(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $fixture = dirname(__DIR__, 3) . '/tools/fixtures/wordpress-sample.xml';
        $csrf = (string) ($stale->get('/admin.php?action=token')->json()['csrf'] ?? '');
        $stale->upload('/admin.php?module=transfer&action=upload', ['_csrf' => $csrf], ['file' => $fixture]);
        $this->post($stale, '/admin.php?module=transfer&action=progress&file=wordpress-sample.xml', []);

        $before = (int) $site->value('SELECT COUNT(*) FROM tl_news');
        $this->post($stale, '/admin.php?module=transfer&action=run', ['file' => 'wordpress-sample.xml', 'drafts' => '1', 'pages' => '', 'builder' => '', 'redirects' => '1', 'category' => '0']);
        $this->post($stale, '/admin.php?module=transfer&action=progress&file=wordpress-sample.xml', []);
        $this->assertSame($before, (int) $site->value('SELECT COUNT(*) FROM tl_news'), 'nothing is imported without proof');
        $preview = $stale->get('/admin.php?module=transfer&action=preview&file=wordpress-sample.xml')->body;
        $this->assertStringContainsString('Nothing was imported or exported', $preview, 'the preview says what is missing');
        $this->assertMatchesRegularExpression('/name="drafts" value="1" checked/', $preview, 'the ticked options stay');
        $this->assertDoesNotMatchRegularExpression('/name="pages" value="1" checked/', $preview, 'and the unticked one stays unticked');

        $this->post($stale, '/admin.php?module=transfer&action=run', ['file' => 'wordpress-sample.xml', 'drafts' => '1', 'pages' => '1', 'category' => '0', 'current_password' => $site->password]);
        $this->post($stale, '/admin.php?module=transfer&action=progress&file=wordpress-sample.xml', []);
        $this->assertGreaterThan($before, (int) $site->value('SELECT COUNT(*) FROM tl_news'), 'with the password the import runs');
    }

    public function testTheStarterChoicesOfAWebImportStayInThePreviewWhenTheProofIsMissing(): void
    {
        $site = $this->site();
        $starters = json_decode((string) $site->settingValue('starter_pages'), true);
        $this->assertNotEmpty($starters, 'the installation recorded its starter pages');
        $home = (int) $site->settingValue('home_page');
        $slug = (string) $site->value('SELECT slug FROM tl_pages WHERE page_id <> ? AND public_id IN (' . implode(',', array_fill(0, count($starters), '?')) . ') ORDER BY page_id', [$home, ...array_keys($starters)]);
        $this->assertNotSame('', $slug, 'a starter page that is not the home page');
        $id = substr(sha1('web-import-test'), 0, 16);
        $state = ['id' => $id, 'web' => 'https://old.example', 'domain' => 'old.example', 'phase' => 'preview', 'queue' => [], 'maps' => [], 'maps_done' => true, 'position' => 0,
            'urls' => ['https://old.example/' . $slug . '/' => 1], 'options' => ['language' => '', 'images' => true, 'redirects' => true, 'news' => true, 'keep_starters' => null],
            'starters' => ['replaced' => [], 'kept' => [], 'renamed' => []], 'errors' => [], 'created' => date('Y-m-d H:i:s'),
            'result' => \Talea\Core\WebImport::newState('https://old.example')['result']];
        $folder = $site->path('storage/import');
        @mkdir($folder, 0775, true);
        file_put_contents($folder . '/web-' . $id . '.json', json_encode($state));

        $stale = $this->stale();
        $preview = '/admin.php?module=transfer&action=web_progress&id=' . $id;
        $this->assertMatchesRegularExpression('/name="replace_starter\[\]" value="[0-9a-f-]{36}" checked/', $stale->get($preview)->body, 'untouched starter page: replaced by default');

        $this->post($stale, '/admin.php?module=transfer&action=web_run', ['id' => $id]); // nothing ticked, no proof
        $body = $stale->get($preview)->body;
        $this->assertStringContainsString('Nothing was imported or exported', $body);
        $this->assertStringContainsString('name="replace_starter[]"', $body);
        $this->assertDoesNotMatchRegularExpression('/name="replace_starter\[\]" value="[0-9a-f-]{36}" checked/', $body, 'the unticked choice stays unticked');
    }

    public function testAPageHeadCodeNeedsAProofInBothForms(): void
    {
        $site = $this->site();
        $site->mcp('create_page', ['title' => 'Landing', 'slug' => 'landing', 'visible' => true, 'in_menu' => false, 'content' => '<p>Hello</p>']);
        $id = (string) $site->value("SELECT public_id FROM tl_pages WHERE slug = 'landing'");
        $stale = $this->stale();
        $code = fn (): string => (string) $site->value('SELECT head_code FROM tl_pages WHERE public_id = ?', [$id]);

        // the whole form: the page is not saved at all, and the form comes back with everything that was typed
        $form = $this->post($stale, '/admin.php?module=pages&action=save', ['page_id' => $id, 'title' => 'Landing renamed', 'slug' => 'landing', 'visible' => '1', 'text' => '<p>Hello</p>', 'head_code' => self::CODE]);
        $this->assertSame(200, $form->status, 'the form is shown again');
        $this->assertSame('', $code(), 'no code without proof');
        $this->assertSame('Landing', (string) $site->value('SELECT title FROM tl_pages WHERE public_id = ?', [$id]), 'and the save is refused as a whole');
        $this->assertStringContainsString(htmlspecialchars(self::CODE), $form->body, 'the typed code stays in the form');
        $this->assertStringContainsString('Landing renamed', $form->body, 'and the typed title');
        $this->assertStringContainsString('Confirm the change with your password or your passkey.', $form->body);

        // the settings sidebar: the other fields of the tab are saved, the code waits and is shown again once
        $this->post($stale, '/admin.php?module=pages&action=settings_save', ['id' => $id, 'tab' => 'advanced', 'noindex' => '0', 'breadcrumb_title' => 'Crumb', 'canonical_url' => '', 'head_code' => self::CODE]);
        $this->assertSame('', $code(), 'no code without proof from the sidebar either');
        $advanced = $stale->get('/admin.php?module=pages&action=website&id=' . $id . '&tab=advanced')->body;
        $this->assertStringContainsString(htmlspecialchars(self::CODE), $advanced, 'the sidebar shows what was typed');
        $this->assertStringNotContainsString(htmlspecialchars(self::CODE), $stale->get('/admin.php?module=pages&action=website&id=' . $id . '&tab=advanced')->body, 'once');

        $this->post($stale, '/admin.php?module=pages&action=settings_save', ['id' => $id, 'tab' => 'advanced', 'noindex' => '0', 'canonical_url' => '', 'head_code' => self::CODE, 'current_password' => $site->password]);
        $this->assertSame(self::CODE, $code(), 'with the password it is saved');
        $this->post($stale, '/admin.php?module=pages&action=save', ['page_id' => $id, 'title' => 'Landing again', 'slug' => 'landing', 'visible' => '1', 'text' => '<p>Hello</p>', 'head_code' => self::CODE]);
        $this->assertSame('Landing again', (string) $site->value('SELECT title FROM tl_pages WHERE public_id = ?', [$id]), 'the code as it is needs no proof');
        $this->post($stale, '/admin.php?module=pages&action=settings_save', ['id' => $id, 'tab' => 'seo', 'description' => 'Another description']);
        $this->assertSame(self::CODE, $code(), 'another tab does not touch it');
    }

    public function testAConnectionNeedsAProofAndTheFormKeepsWhatWasTyped(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $this->post($stale, '/admin.php?module=connectors&action=save', ['service' => 'hubspot', 'secret' => 'secret-token', 'config' => ['enquiry_forms' => 'Contact form, Callback']]);
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_connectors WHERE service = 'hubspot'"), 'a connection is not saved without proof');
        $page = $stale->get('/admin.php?module=connectors')->body;
        $this->assertStringContainsString('Contact form, Callback', $page, 'the typed setting stays in the form');
        $this->assertStringNotContainsString('secret-token', $page, 'the secret does not');
        $this->assertStringNotContainsString('Contact form, Callback', $stale->get('/admin.php?module=connectors')->body, 'it is shown once');

        $this->post($stale, '/admin.php?module=connectors&action=save', ['service' => 'hubspot', 'secret' => 'secret-token', 'config' => ['enquiry_forms' => 'Contact form'], 'current_password' => $site->password]);
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_connectors WHERE service = 'hubspot' AND secret IS NOT NULL"), 'with the password it is saved');

        $this->post($stale, '/admin.php?module=connectors&action=save', ['service' => 'hubspot', 'secret' => '', 'config' => ['enquiry_forms' => 'Other']]);
        $this->assertStringContainsString('Contact form', (string) $site->value("SELECT config FROM tl_connectors WHERE service = 'hubspot'"), 'a change without proof is refused for a saved connection too');
    }
}
