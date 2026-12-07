<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A restore plays an older backup back, but it must not undo what protects the site and its people today (#360): revoked tokens, an old
 * password, removed passkeys, disconnected services, erased and unsubscribed people, and mail that already went out. Every test makes
 * a backup, changes the site, restores the backup through the administration and looks at what the database holds.
 */
#[Group('site')]
final class RestoreKeepsTodayTest extends SiteTestCase
{
    use SiteFixtures;

    private function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function backup(): string
    {
        $known = array_map('basename', glob($this->site()->path('storage/backups/*')) ?: []);
        $r = $this->adminPost('/admin.php?module=settings&action=backup', [], '/admin.php?module=settings&tab=backups');
        $this->assertSame(302, $r->status, 'the backup action answered: ' . substr(strip_tags($r->body), 0, 200));
        $new = array_values(array_diff(array_map('basename', glob($this->site()->path('storage/backups/*')) ?: []), $known));
        $this->assertCount(1, $new, 'the backup was created');
        $file = $new[0];
        // a backup is named after its second: two in one second must not be mixed up
        sleep(1);

        return $file;
    }

    private function restore(string $file): void
    {
        $response = $this->adminPost('/admin.php?module=settings&action=restore_backup', ['file' => $file], '/admin.php?module=settings&tab=backups');
        $this->assertSame(302, $response->status, substr(strip_tags($response->body), 0, 300));
        $this->assertSame('1', (string) $this->site()->value("SELECT COUNT(*) FROM tl_change_log WHERE action = 'backup_restore' AND description = ?", [$file]), 'the restore went through');
    }

    private function addUser(string $name, string $hash = 'hash-before', int $admin = 0): int
    {
        $site = $this->site();
        $site->exec('INSERT INTO tl_users (username, password, name, email, admin) VALUES (?, ?, ?, ?, ?)', [$name, $hash, ucfirst($name), $name . '@example.com', $admin]);

        return (int) $site->value('SELECT user_id FROM tl_users WHERE username = ?', [$name]);
    }

    private function num(string $sql, array $params = []): int
    {
        return (int) $this->site()->value($sql, $params);
    }

    public function testARestoreKeepsTodaysAccountsPasswordsPasskeysAndTokens(): void
    {
        $site = $this->site();
        $erin = $this->addUser('erin', 'hash-old', 0);
        $carol = $this->addUser('carol');
        $site->exec('INSERT INTO tl_user_permissions (user_id, module) VALUES (?, ?)', [$carol, 'pages']);
        $site->exec('INSERT INTO tl_api_tokens (user_id, name, token_hash, created_at) VALUES (?, ?, ?, NOW())', [$erin, 'revoked token', hash('sha256', 'revoked')]);
        $site->exec('INSERT INTO tl_user_passkeys (user_id, name, credential_hash, credential_id, public_key, alg, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())', [$erin, 'old phone', hash('sha256', 'pk'), 'pk', 'key', -7]);
        $site->exec('INSERT INTO tl_oauth_clients (client_id, name, redirect_uris, created_at) VALUES (?, ?, ?, NOW())', [str_repeat('a', 32), 'revoked client', '[]']);
        $backup = $this->backup();

        // today: a new password, another e-mail, more rights; the token, the passkey and the client were revoked, carol was removed, dave joined
        $site->exec('UPDATE tl_users SET password = ?, email = ?, admin = 1, session_epoch = 7 WHERE user_id = ?', ['hash-today', 'erin.today@example.com', $erin]);
        $site->exec("DELETE FROM tl_api_tokens WHERE name = 'revoked token'");
        $site->exec('DELETE FROM tl_user_passkeys');
        $site->exec('DELETE FROM tl_oauth_clients');
        $site->exec('DELETE FROM tl_users WHERE user_id = ?', [$carol]);
        $dave = $this->addUser('dave', 'hash-dave', 1);
        $site->exec('INSERT INTO tl_user_permissions (user_id, module) VALUES (?, ?)', [$dave, 'news']);
        $site->exec('INSERT INTO tl_api_tokens (user_id, name, token_hash, created_at) VALUES (?, ?, ?, NOW())', [$dave, 'today token', hash('sha256', 'today')]);

        $this->restore($backup);

        $this->assertSame(['hash-today', 'erin.today@example.com', '1', '7'], array_values(array_map('strval', $site->rows('SELECT password, email, admin, session_epoch FROM tl_users WHERE user_id = ?', [$erin])[0])), 'password, e-mail, role and session epoch are today\'s');
        $this->assertSame(0, $this->num('SELECT COUNT(*) FROM tl_user_passkeys'), 'a removed passkey stays removed');
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_api_tokens WHERE name = 'revoked token'"), 'a revoked Claude token stays revoked');
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_api_tokens WHERE name = 'today token'"), 'today\'s token works');
        $this->assertSame(0, $this->num('SELECT COUNT(*) FROM tl_oauth_clients'), 'a removed OAuth client stays removed');
        $this->assertSame(1, $this->num('SELECT COUNT(*) FROM tl_users WHERE username = ?', ['dave']), 'an account made since the backup stays');
        $this->assertSame(0, $this->num('SELECT CASE WHEN blocked THEN 1 ELSE 0 END FROM tl_users WHERE username = ?', ['dave']));
        $this->assertSame(['news'], array_column($site->rows('SELECT module FROM tl_user_permissions WHERE user_id = ?', [$dave]), 'module'), 'sections are today\'s');
        $this->assertSame(1, $this->num('SELECT COUNT(*) FROM tl_users WHERE username = ?', ['carol']), 'an account removed since the backup comes back …');
        $this->assertSame(1, $this->num('SELECT CASE WHEN blocked THEN 1 ELSE 0 END FROM tl_users WHERE username = ?', ['carol']), '… blocked');
        $this->assertSame(0, $this->num('SELECT COUNT(*) FROM tl_user_permissions WHERE user_id = (SELECT user_id FROM tl_users WHERE username = ?)', ['carol']), 'and without sections');
        $this->assertSame(200, $site->admin()->get('/admin.php')->status, 'the signed-in administrator is still signed in');
        $this->assertSame(0, $this->num("SELECT CASE WHEN blocked THEN 1 ELSE 0 END FROM tl_users WHERE username = 'admin'"));
        // the next account gets a number that is free (the sequences follow the rows)
        $site->exec('INSERT INTO tl_users (username, password, name, email) VALUES (?, ?, ?, ?)', ['frank', 'x', 'Frank', 'frank@example.com']);
        $this->assertSame(1, $this->num('SELECT COUNT(*) FROM tl_users WHERE username = ?', ['frank']));
    }

    public function testARestoreKeepsTodaysConnectionsAndTheSigningKeyButRestoresTheRestOfTheSettings(): void
    {
        $site = $this->site();
        $site->setting('ai_key', 'key-before');
        $site->setting('secret_key', 'signing-before');
        $site->signIn($site->admin());
        $site->setting('smtp_host', 'mail.before.example');
        $site->setting('site_name', 'Name before');
        $site->setting('webhook_url', 'https://hook.example/before');
        $backup = $this->backup();

        $site->setting('ai_key', ''); // the service was disconnected
        $site->setting('secret_key', 'signing-today');
        $site->setting('smtp_host', 'mail.today.example');
        $site->setting('site_name', 'Name today');
        $site->setting('webhook_url', '');
        $site->exec("DELETE FROM tl_settings WHERE name = 'suppression_key'");
        $site->signIn($site->admin()); // a new signing key ends every session

        $this->restore($backup);

        $this->assertSame('', $site->settingValue('ai_key'), 'a disconnected service stays disconnected');
        $this->assertSame('signing-today', $site->settingValue('secret_key'), 'the signing key is today\'s');
        $this->assertSame('mail.today.example', $site->settingValue('smtp_host'));
        $this->assertSame('', $site->settingValue('webhook_url'), 'a webhook that was switched off stays off');
        $this->assertSame('Name before', $site->settingValue('site_name'), 'the rest of the settings are the backup\'s');
    }

    public function testMailAndWebhooksThatWentOutDoNotComeBackAsUnsent(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_mail');
        $site->exec('DELETE FROM tl_webhook_deliveries');
        $site->exec("INSERT INTO tl_mail (recipient, subject, body, created_at, next_attempt_at) VALUES ('sent-later@example.com', 'Hello', '{}', NOW(), ?)", [date('Y-m-d H:i:s', time() + 86400)]); // due tomorrow: the scheduler leaves it alone
        $site->exec("INSERT INTO tl_webhook_deliveries (event, url, body, created, next_attempt) VALUES ('enquiry', 'https://hook.example/a', '{}', NOW(), ?)", [date('Y-m-d H:i:s', time() + 86400)]);
        $backup = $this->backup();

        $site->exec('UPDATE tl_mail SET sent_at = NOW(), body = NULL, next_attempt_at = NULL');
        $site->exec('UPDATE tl_webhook_deliveries SET delivered = NOW(), body = NULL, next_attempt = NULL');
        $site->exec("INSERT INTO tl_mail (recipient, subject, body, created_at, next_attempt_at) VALUES ('waiting@example.com', 'Waiting', '{}', NOW(), ?)", [date('Y-m-d H:i:s', time() + 86400)]);

        $this->restore($backup);

        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'sent-later@example.com' AND sent_at IS NULL"), 'a mail that was sent is not queued again');
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'sent-later@example.com'"), 'and is not doubled');
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'waiting@example.com' AND sent_at IS NULL"), 'what still waits today still waits');
        $this->assertSame(0, $this->num('SELECT COUNT(*) FROM tl_webhook_deliveries WHERE delivered IS NULL'), 'a delivered webhook is not queued again');
        $this->assertSame(1, $this->num('SELECT COUNT(*) FROM tl_webhook_deliveries'));
    }

    public function testANewsletterThatWasSentIsNotSentAgain(): void
    {
        $site = $this->site();
        $site->exec('DELETE FROM tl_newsletters');
        $site->exec('DELETE FROM tl_subscribers');
        $site->exec("INSERT INTO tl_subscribers (email, status, token, created_at, confirmed_at) VALUES ('reader@example.com', 1, ?, NOW(), NOW())", [bin2hex(random_bytes(16))]);
        $reader = (int) $site->value("SELECT subscriber_id FROM tl_subscribers WHERE email = 'reader@example.com'");
        $site->exec("INSERT INTO tl_newsletters (subject, intro, status, scheduled_at, created) VALUES ('Autumn', 'Hello', 'scheduled', ?, NOW())", [date('Y-m-d H:i:s', time() + 86400)]);
        $newsletter = (int) $site->value("SELECT id FROM tl_newsletters WHERE subject = 'Autumn'");
        $backup = $this->backup();

        $site->exec("UPDATE tl_newsletters SET status = 'sent', recipients = 1, sent_count = 1, started_at = NOW(), finished_at = NOW() WHERE id = ?", [$newsletter]);
        $site->exec('INSERT INTO tl_newsletter_queue (newsletter_id, subscriber_id, attempts, next_attempt, sent_at) VALUES (?, ?, 1, NULL, NOW())', [$newsletter, $reader]);

        $this->restore($backup);

        $this->assertSame(['sent', '1'], array_values(array_map('strval', $site->rows('SELECT status, sent_count FROM tl_newsletters WHERE id = ?', [$newsletter])[0])), 'the newsletter is sent, not scheduled again');
        $this->assertSame(1, $this->num('SELECT COUNT(*) FROM tl_newsletter_queue WHERE newsletter_id = ? AND sent_at IS NOT NULL', [$newsletter]), 'the recipient is marked as served');
    }

    public function testAnErasedPersonStaysErasedAfterARestoreButNewerDataIsNotTouched(): void
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_enquiries WHERE email IN ('gone@example.com', 'kept@example.com')");
        $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (NOW(), 'contact', 'gone@example.com', '[]')");
        $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (NOW(), 'contact', 'kept@example.com', '[]')");
        $site->exec("INSERT INTO tl_subscribers (email, status, token, created_at, confirmed_at) VALUES ('gone@example.com', 1, ?, NOW(), NOW())", [bin2hex(random_bytes(16))]);
        $site->exec("INSERT INTO tl_form_links (email, token_hash, created_at, expires_at) VALUES ('gone@example.com', ?, NOW(), ?)", [hash('sha256', 'x'), date('Y-m-d H:i:s', time() + 86400)]);
        $before = $this->backup();

        $response = $this->adminPost('/admin.php?module=enquiries&action=personal', ['email' => 'Gone@Example.com', 'bulk' => 'erase', 'confirmed_at' => '1'], '/admin.php?module=enquiries&action=personal');
        $this->assertSame(302, $response->status);
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_enquiries WHERE email = 'gone@example.com'"));
        $this->assertSame(1, $this->num('SELECT COUNT(*) FROM tl_suppressions'), 'the erasure is remembered');
        $this->assertSame([], array_filter($site->rows('SELECT * FROM tl_suppressions'), fn (array $row): bool => str_contains((string) json_encode($row), 'gone')), 'but never as an address');
        // the same person writes again after the erasure: new data, made by them, after the moment of the erasure
        $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (?, 'contact', 'gone@example.com', '[]')", [date('Y-m-d H:i:s', time() + 3600)]);
        $after = $this->backup();

        $this->restore($before);
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_enquiries WHERE email = 'gone@example.com'"), 'the restore brought the enquiry back and erased it again');
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_subscribers WHERE email = 'gone@example.com'"), 'also the subscription');
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_form_links WHERE email = 'gone@example.com'"), 'and the personal form link');
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_enquiries WHERE email = 'kept@example.com'"), 'everybody else is untouched');
        $this->assertSame(1, $this->num('SELECT COUNT(*) FROM tl_suppressions'), 'the record of the erasure is not touched by a restore');

        $this->restore($after);
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_enquiries WHERE email = 'gone@example.com'"), 'data the person sent after the erasure is theirs to keep and stays');
    }

    public function testSuppressionsAreNeverInABackupAndAFileThatNamesThemIsRefused(): void
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_suppressions WHERE reason = 'bounced'");
        $site->exec("INSERT INTO tl_suppressions (fingerprint, reason, created_at) VALUES (?, 'bounced', NOW())", [str_repeat('b', 64)]);
        $backup = $this->backup();
        $path = $site->path('storage/backups/' . $backup);
        $sql = (string) (str_ends_with($backup, '.gz') ? gzdecode((string) file_get_contents($path)) : file_get_contents($path));
        $this->assertStringNotContainsString('suppressions', $sql, 'the table is not in the file');
        $this->assertStringNotContainsString(str_repeat('b', 64), $sql, 'no fingerprint either');

        $crafted = $site->path('storage/backups/talea-crafted' . (str_ends_with($backup, '.gz') ? '.sql.gz' : '.sql'));
        $body = $sql . "DELETE FROM `tl_suppressions`;\n";
        file_put_contents($crafted, str_ends_with($backup, '.gz') ? gzencode($body) : $body);
        $site->setting('site_name', 'Before the crafted file');
        $this->adminPost('/admin.php?module=settings&action=restore_backup', ['file' => basename($crafted)], '/admin.php?module=settings&tab=backups');
        $this->assertSame('Before the crafted file', $site->settingValue('site_name'), 'a file that wants the table is refused before anything changes');
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_suppressions WHERE reason = 'bounced'"));
        @unlink($crafted);

        $this->restore($backup);
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_suppressions WHERE reason = 'bounced'"), 'a restore leaves the table as it is');
    }

    public function testSomeoneWhoUnsubscribedStaysUnsubscribed(): void
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_subscribers WHERE email = 'leaver@example.com'");
        $token = bin2hex(random_bytes(16));
        $site->exec("INSERT INTO tl_subscribers (email, status, token, created_at, confirmed_at) VALUES ('leaver@example.com', 1, ?, NOW(), NOW())", [$token]);
        $backup = $this->backup();

        $visitor = $site->client();
        $this->assertStringContainsString('Unsubscribe', $visitor->get('/subscribe?unsubscribe=' . $token)->body);
        $visitor->post('/subscribe?unsubscribe=' . $token, []);
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_subscribers WHERE email = 'leaver@example.com'"));
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_suppressions WHERE reason = 'unsubscribed'"), 'the unsubscription is remembered as a fingerprint');

        $this->restore($backup);
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_subscribers WHERE email = 'leaver@example.com'"), 'the restore does not put them back on the list');

        // a new, confirmed subscription is a new decision of the person: the record is lifted
        $again = bin2hex(random_bytes(16));
        $site->exec("INSERT INTO tl_subscribers (email, status, token, created_at) VALUES ('leaver@example.com', 0, ?, NOW())", [$again]);
        $visitor->post('/subscribe?confirm=' . $again, []);
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_suppressions WHERE reason = 'unsubscribed'"), 'a confirmed new subscription lifts the record');
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_subscribers WHERE email = 'leaver@example.com' AND status = 1"));
    }

    public function testTheRestoreButtonSaysWhatIsLostAndWhatIsKept(): void
    {
        $site = $this->site();
        $backup = $this->backup();
        $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (?, 'contact', 'later@example.com', '[]')", [date('Y-m-d H:i:s', time() + 60)]);
        $page = $this->site()->admin()->get('/admin.php?module=settings&tab=backups')->body;
        $this->assertSame(1, preg_match('/formaction="[^"]*restore_backup"[^>]*value="' . preg_quote($backup, '/') . '"[^>]*data-confirm="([^"]*)"/', $page, $m), 'the button of the backup has a confirmation text');
        $text = html_entity_decode($m[1]);
        $this->assertStringContainsString('Since this backup was made', $text, 'what is lost');
        $this->assertMatchesRegularExpression('/\d+ new enquir/', $text, 'with the number of enquiries');
        $this->assertStringContainsString('Kept as they are today', $text, 'what is kept');
        $this->assertStringContainsString('passwords', $text);
        $this->assertStringContainsString('erased or unsubscribed', $text);
    }

    public function testErasingPersonalDataSaysHowLongBackupsMayHoldIt(): void
    {
        $site = $this->site();
        $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (NOW(), 'contact', 'note@example.com', '[]')");
        $this->adminPost('/admin.php?module=enquiries&action=personal', ['email' => 'note@example.com', 'bulk' => 'erase', 'confirmed_at' => '1'], '/admin.php?module=enquiries&action=personal');
        $flash = $site->admin()->get('/admin.php?module=enquiries&action=personal')->body;
        $this->assertStringContainsString('30 days', $flash, 'the result names the age limit of backups');
        $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (NOW(), 'contact', 'note2@example.com', '[]')");
        $result = $site->mcpConfirmedResult('erase_personal_data', ['email' => 'note2@example.com', 'confirm' => true]);
        $this->assertSame(30, $result['backups_kept_days'] ?? null, 'Claude is told as well: ' . json_encode($result));
    }

    public function testTheErasureAnswerNamesTheLongestCopyThatMayHoldTheData(): void
    {
        $site = $this->site();
        try {
            $site->setting('remote_backup', 's3');
            $site->setting('backup_host', 's3.example.com');
            $site->setting('remote_backup_keep_days', '120');
            $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (NOW(), 'contact', 'long@example.com', '[]')");
            $this->adminPost('/admin.php?module=enquiries&action=personal', ['email' => 'long@example.com', 'bulk' => 'erase', 'confirmed_at' => '1'], '/admin.php?module=enquiries&action=personal');
            $this->assertStringContainsString('120 days', $site->admin()->get('/admin.php?module=enquiries&action=personal')->body, 'the off-site copies live longer than the backups on the server');

            $site->setting('remote_backup_keep_days', '0');
            $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (NOW(), 'contact', 'forever@example.com', '[]')");
            $this->adminPost('/admin.php?module=enquiries&action=personal', ['email' => 'forever@example.com', 'bulk' => 'erase', 'confirmed_at' => '1'], '/admin.php?module=enquiries&action=personal');
            $this->assertStringContainsString('indefinitely', $site->admin()->get('/admin.php?module=enquiries&action=personal')->body, 'copies that are never deleted: the answer says so');

            $site->exec("INSERT INTO tl_enquiries (created_at, form, email, data) VALUES (NOW(), 'contact', 'claude@example.com', '[]')");
            $result = $site->mcpConfirmedResult('erase_personal_data', ['email' => 'claude@example.com', 'confirm' => true]);
            $this->assertSame(0, $result['backups_kept_days'] ?? null, 'Claude gets 0 for "never deleted"');
            $this->assertStringContainsString('indefinitely', (string) ($result['note'] ?? ''));
        } finally {
            $site->setting('remote_backup', '');
            $site->setting('backup_host', '');
            $site->setting('remote_backup_keep_days', '90');
        }
    }

    public function testASubscriberRemovedInTheAdministrationStaysRemovedAfterARestore(): void
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_suppressions WHERE reason = 'unsubscribed'");
        $site->exec("DELETE FROM tl_subscribers WHERE email = 'removed@example.com'");
        $site->exec("INSERT INTO tl_subscribers (email, status, token, created_at, confirmed_at) VALUES ('removed@example.com', 1, ?, NOW(), NOW())", [bin2hex(random_bytes(16))]);
        $id = (int) $site->value("SELECT subscriber_id FROM tl_subscribers WHERE email = 'removed@example.com'");
        $backup = $this->backup();

        $response = $this->adminPost('/admin.php?module=subscribers&action=delete', ['subscriber_id' => $site->publicId('subscribers', $id)], '/admin.php?module=subscribers');
        $this->assertSame(302, $response->status);
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_subscribers WHERE email = 'removed@example.com'"));
        $this->assertSame(1, $this->num("SELECT COUNT(*) FROM tl_suppressions WHERE reason = 'unsubscribed'"), 'the removal is remembered as a fingerprint');

        $this->restore($backup);
        $this->assertSame(0, $this->num("SELECT COUNT(*) FROM tl_subscribers WHERE email = 'removed@example.com'"), 'the restore does not put them back on the list');
    }
}
