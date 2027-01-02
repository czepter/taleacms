<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * #358: reset and invitation links, live sessions and the second factor, what the sign-in log holds, and Claude's limit and undo
 * sessions per person. Starts anonymous; every test makes the accounts it needs.
 */
#[Group('site')]
final class SessionHygieneTest extends SiteTestCase
{
    private const string PASSWORD = 'Hygiene-pass-123';

    protected static function siteOptions(): array
    {
        return ['login' => false];
    }

    private function createUser(string $name, int $level = 2, string $email = ''): string
    {
        $site = $this->site();
        $this->adminSignedIn();
        $site->admin()->post('/admin.php?module=users&action=save', ['_csrf' => $site->csrf(), 'user_id' => 0, 'username' => $name, 'password' => self::PASSWORD,
            'admin' => (string) $level, 'email' => $email]);

        return (string) $site->value('SELECT public_id FROM tl_users WHERE username = ?', [$name]);
    }

    private function adminSignedIn(): void
    {
        if (!$this->signedIn($this->site()->admin())) {
            $this->site()->exec("DELETE FROM tl_ip_checks WHERE type = 'login'");
            $this->site()->signIn($this->site()->admin());
        }
    }

    private function signedIn(Http $client): bool
    {
        $body = $client->get('/admin.php')->body;

        return !str_contains($body, 'name="username"') && !str_contains($body, 'name="code"'); // the sign-in page, or the one that waits for the code
    }

    private function login(string $name, string $user, string $password = self::PASSWORD): Http
    {
        $client = $this->site()->client($name);
        $this->site()->exec("DELETE FROM tl_ip_checks WHERE type = 'login'");
        $this->site()->signIn($client, $user, $password);

        return $client;
    }

    private function rememberedSignIn(string $name, string $user): Http
    {
        $client = $this->site()->client($name);
        $this->site()->exec("DELETE FROM tl_ip_checks WHERE type = 'login'");
        $client->post('/admin.php', ['_csrf' => $client->get('/admin.php')->csrf(), 'username' => $user, 'password' => self::PASSWORD, 'remember' => '1']);

        return $client;
    }

    private function rememberTokens(string $user): int
    {
        return (int) $this->site()->value('SELECT COUNT(*) FROM tl_user_remember_tokens t JOIN tl_users u ON u.user_id = t.user_id WHERE u.username = ?', [$user]);
    }

    private function tokenOf(string $user): string
    {
        return (string) $this->site()->value('SELECT reset_token_hash FROM tl_users WHERE username = ?', [$user]);
    }

    public function testASignInEndsAPendingResetOrInvitationLink(): void
    {
        $site = $this->site();
        $this->createUser('linkuser');
        $site->exec("UPDATE tl_users SET reset_token_hash = ?, reset_sent_at = NOW() + INTERVAL 1 DAY WHERE username = 'linkuser'", [str_repeat('a', 64)]);
        $this->login('link-signin', 'linkuser');

        $this->assertSame(['', null], [$this->tokenOf('linkuser'), $site->value("SELECT reset_sent_at FROM tl_users WHERE username = 'linkuser'")], 'a completed sign-in ends the link that was waiting');
    }

    public function testAChangedEmailAddressEndsAPendingLink(): void
    {
        $site = $this->site();
        $id = $this->createUser('mailuser', 2, 'wrong@example.test');
        $site->exec("UPDATE tl_users SET reset_token_hash = ?, reset_sent_at = NOW() + INTERVAL 1 DAY WHERE username = 'mailuser'", [str_repeat('b', 64)]);

        // another person's e-mail changed by an administrator: the invitation went to the wrong address
        $site->admin()->post('/admin.php?module=users&action=save', ['_csrf' => $site->csrf(), 'user_id' => $id, 'username' => 'mailuser', 'admin' => '2', 'email' => 'right@example.test', 'current_password' => $site->password]);
        $this->assertSame('right@example.test', (string) $site->value("SELECT email FROM tl_users WHERE username = 'mailuser'"), 'the address was changed');
        $this->assertSame('', $this->tokenOf('mailuser'), 'an administrator changing the address ends the link sent to the old one');

        // the same person changing their own address in My account
        $site->exec("UPDATE tl_users SET reset_token_hash = ?, reset_sent_at = NOW() + INTERVAL 1 DAY WHERE username = 'mailuser'", [str_repeat('c', 64)]);
        $own = $this->login('mailuser-own', 'mailuser');
        $csrf = $own->get('/admin.php?action=account')->csrf();
        $own->post('/admin.php?action=account', ['_csrf' => $csrf, 'op' => 'profile', 'email' => 'newer@example.test', 'current_password' => self::PASSWORD]);
        $this->assertSame('newer@example.test', (string) $site->value("SELECT email FROM tl_users WHERE username = 'mailuser'"), 'the account changed its own address');
        $this->assertSame('', $this->tokenOf('mailuser'), 'and so ends the link too');
    }

    /** A link waiting for the account, as an administrator sends it (valid for days): its token. */
    private function pendingLink(string $user, string $seed): string
    {
        $token = str_repeat($seed, 64);
        $this->site()->exec('UPDATE tl_users SET reset_token_hash = ?, reset_sent_at = NOW() + INTERVAL 71 HOUR WHERE username = ?', [hash('sha256', $token), $user]);

        return $token;
    }

    private function linkOpens(string $token): bool
    {
        return $this->site()->client('link-' . substr($token, 0, 1))->get('/admin.php?action=password&token=' . $token)->status === 200;
    }

    public function testANewPasswordInMyAccountEndsAPendingLink(): void
    {
        $site = $this->site();
        $this->createUser('ownpassword', 2, 'own@example.test');
        $own = $this->login('ownpassword', 'ownpassword');
        $token = $this->pendingLink('ownpassword', '1');
        $this->assertTrue($this->linkOpens($token), 'the link is open');
        $change = static fn (string $current, string $new, string $again): mixed => $own->post('/admin.php?action=account', [
            '_csrf' => $own->get('/admin.php?action=account&tab=password')->csrf(), 'op' => 'password', 'current_password' => $current, 'new_password' => $new, 'new_password_again' => $again]);

        $change('wrong-password-1', 'Another-pass-456', 'Another-pass-456');
        $change(self::PASSWORD, 'short', 'short');
        $change(self::PASSWORD, 'Another-pass-456', 'Another-pass-789');
        $own->post('/admin.php?action=account', ['_csrf' => $own->get('/admin.php?action=account')->csrf(), 'op' => 'profile', 'name' => 'New name', 'email' => 'own@example.test']);
        $this->assertSame('New name', (string) $site->value("SELECT name FROM tl_users WHERE username = 'ownpassword'"), 'the details were saved');
        $this->assertTrue($this->linkOpens($token), 'refused changes and a save without a new password keep the link');

        $change(self::PASSWORD, 'Another-pass-456', 'Another-pass-456');
        // before any sign-in with the new password: a completed sign-in ends a link by itself
        $this->assertFalse($this->linkOpens($token), 'a new password ends the link');
        $this->assertTrue($this->signedIn($this->login('ownpassword-new', 'ownpassword', 'Another-pass-456')), 'the password was changed');
    }

    public function testAPasswordSetByAnAdministratorEndsAPendingLink(): void
    {
        $site = $this->site();
        $id = $this->createUser('setpassword', 2, 'set@example.test');
        $token = $this->pendingLink('setpassword', '2');
        $save = fn (array $fields): mixed => $site->admin()->post('/admin.php?module=users&action=save',
            $fields + ['_csrf' => $site->csrf(), 'user_id' => $id, 'username' => 'setpassword', 'admin' => '2', 'email' => 'set@example.test', 'current_password' => $site->password]);

        $save(['name' => 'Renamed']);
        $save(['name' => 'Renamed', 'password' => '   ']);
        $this->assertSame('Renamed', (string) $site->value("SELECT name FROM tl_users WHERE username = 'setpassword'"), 'the account was saved');
        $save(['password' => 'short']);
        $this->assertTrue($this->linkOpens($token), 'a save without a new password and a refused one keep the link');

        $save(['password' => 'Another-pass-456']);
        // before any sign-in with the new password: a completed sign-in ends a link by itself
        $this->assertFalse($this->linkOpens($token), 'a new password ends the link');
        $this->assertTrue($this->signedIn($this->login('setpassword-new', 'setpassword', 'Another-pass-456')), 'the password was changed');
    }

    public function testAResetRequestDoesNotReplaceAnInvitation(): void
    {
        $site = $this->site();
        $this->createUser('inviteduser', 2, 'invited@example.test');
        $site->exec("UPDATE tl_users SET reset_token_hash = ?, reset_sent_at = NOW() + INTERVAL 71 HOUR WHERE username = 'inviteduser'", [str_repeat('d', 64)]);
        $before = $site->value("SELECT reset_sent_at FROM tl_users WHERE username = 'inviteduser'");
        $mails = (int) $site->value("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'invited@example.test'");

        $client = $site->client('reset-over-invitation');
        $answer = $client->post('/admin.php?action=password', ['_csrf' => $client->get('/admin.php?action=password')->csrf(), 'user_id' => 'inviteduser']);

        $this->assertTrue($answer->contains('If such an account exists'), 'the page answers as for any request');
        $this->assertSame([str_repeat('d', 64), $before], [$this->tokenOf('inviteduser'), $site->value("SELECT reset_sent_at FROM tl_users WHERE username = 'inviteduser'")], 'the invitation keeps its token and its time');
        $this->assertSame($mails, (int) $site->value("SELECT COUNT(*) FROM tl_mail WHERE recipient = 'invited@example.test'"), 'and no second mail goes out');

        // an ordinary reset link (valid for an hour) is still replaced by a new request
        $site->exec("UPDATE tl_users SET reset_token_hash = ?, reset_sent_at = NOW() WHERE username = 'inviteduser'", [str_repeat('e', 64)]);
        $client->post('/admin.php?action=password', ['_csrf' => $client->get('/admin.php?action=password')->csrf(), 'user_id' => 'inviteduser']);
        $this->assertNotSame(str_repeat('e', 64), $this->tokenOf('inviteduser'), 'a request replaces an earlier request');
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'reset'");
    }

    public function testChangingTheSignInAppEndsTheOtherLiveSessions(): void
    {
        $site = $this->site();
        $this->createUser('epochuser');
        $laptop = $this->login('epoch-laptop', 'epochuser');
        $phone = $this->login('epoch-phone', 'epochuser');
        $this->assertTrue($this->signedIn($phone), 'the phone is signed in');

        $setup = $laptop->get('/admin.php?action=account&tab=sign-in');
        $laptop->post('/admin.php?action=account', ['_csrf' => $setup->csrf(), 'op' => 'totp_start', 'current_password' => self::PASSWORD]);
        $setup = $laptop->get('/admin.php?action=account&tab=sign-in');
        $this->assertSame(1, preg_match('/<code class="totp-key">([A-Z2-7 ]+)<\/code>/', $setup->body, $key), 'the setup shows the key');
        $code = trim($site->php('echo Talea\Core\Totp::code("' . str_replace(' ', '', $key[1]) . '", intdiv(time(), 30));'));
        $laptop->post('/admin.php?action=account', ['_csrf' => $setup->csrf(), 'op' => 'totp_confirm', 'code' => $code]);
        $this->assertNotSame('', (string) $site->value("SELECT totp_secret FROM tl_users WHERE username = 'epochuser'"), 'two-factor sign-in is on');

        $this->assertTrue($this->signedIn($laptop), 'the browser that made the change stays signed in');
        $this->assertFalse($this->signedIn($phone), 'the other live session ends');

        // turning it off ends the sessions of the other browsers again
        $other = $this->login('epoch-other', 'epochuser'); // the password step now waits for the code: it is not signed in
        $this->assertFalse($this->signedIn($other), 'a password alone does not open an account with two-factor sign-in');
        $site->exec("UPDATE tl_users SET failed_logins = 0, locked_until = NULL WHERE username = 'epochuser'");
        $before = (int) $site->value("SELECT session_epoch FROM tl_users WHERE username = 'epochuser'");
        $laptop->post('/admin.php?action=account', ['_csrf' => $laptop->get('/admin.php?action=account&tab=sign-in')->csrf(), 'op' => 'totp_off', 'current_password' => self::PASSWORD]);
        $this->assertGreaterThan($before, (int) $site->value("SELECT session_epoch FROM tl_users WHERE username = 'epochuser'"), 'turning it off raises the epoch again');
        $this->assertTrue($this->signedIn($laptop), 'and the browser that did it stays signed in');
    }

    public function testAnAdministratorsTwoFactorResetEndsEverySessionOfThatAccount(): void
    {
        $site = $this->site();
        $id = $this->createUser('lostphone');
        $victim = $this->login('lostphone-session', 'lostphone');
        $this->assertTrue($this->signedIn($victim), 'the account is signed in somewhere');
        $site->exec("UPDATE tl_users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE username = 'lostphone'");

        $site->admin()->post('/admin.php?module=users&action=save', ['_csrf' => $site->csrf(), 'user_id' => $id, 'username' => 'lostphone', 'admin' => '2', 'totp_reset' => '1', 'current_password' => $site->password]);
        $this->assertSame('', (string) $site->value("SELECT totp_secret FROM tl_users WHERE username = 'lostphone'"), 'two-factor sign-in was reset');
        $this->assertFalse($this->signedIn($victim), 'the session of the account ends');
        $this->assertTrue($this->signedIn($site->admin()), 'the administrator who did it stays signed in');
    }

    public function testASignInRememberedBeforeTheChangeDoesNotComeBack(): void
    {
        $site = $this->site();
        $this->createUser('rememberer');
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'login'");
        $phone = $site->client('rememberer-phone');
        $phone->post('/admin.php', ['_csrf' => $phone->get('/admin.php')->csrf(), 'username' => 'rememberer', 'password' => self::PASSWORD, 'remember' => '1']);
        $this->assertTrue($this->signedIn($phone), 'the phone is signed in and remembered');
        $laptop = $this->login('rememberer-laptop', 'rememberer');
        $laptop->post('/admin.php?action=account', ['_csrf' => $laptop->get('/admin.php?action=account&tab=password')->csrf(), 'op' => 'remember_end']);

        $this->assertFalse($this->signedIn($phone), 'ending the other devices ends their live sessions and their remembered sign-in');
        $this->assertTrue($this->signedIn($laptop), 'this browser stays');
    }

    public function testBlockingAndUnblockingEndsEveryEarlierSignIn(): void
    {
        $site = $this->site();
        $id = $this->createUser('blockme');
        $live = $this->login('blockme-live', 'blockme');
        $phone = $this->rememberedSignIn('blockme-phone', 'blockme');
        $this->assertTrue($this->signedIn($live), 'the account is signed in');
        $this->assertSame(1, $this->rememberTokens('blockme'), 'and remembered in another browser');
        $save = ['_csrf' => $site->csrf(), 'user_id' => $id, 'username' => 'blockme', 'admin' => '2', 'current_password' => $site->password];

        $site->admin()->post('/admin.php?module=users&action=save', $save + ['blocked' => '1']);
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_users WHERE username = 'blockme' AND blocked = TRUE"), 'the account is blocked');
        $this->assertFalse($this->signedIn($live), 'a blocked account is signed out');
        // the remembered browser stays quiet while blocked: a request from it would drop its cookie by itself and prove nothing
        $this->assertSame(0, $this->rememberTokens('blockme'), 'blocking drops the remembered sign-in');

        $site->admin()->post('/admin.php?module=users&action=save', $save);
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_users WHERE username = 'blockme' AND blocked = FALSE"), 'the account is unblocked');
        $this->assertFalse($this->signedIn($live), 'the earlier session does not come back');
        $this->assertFalse($this->signedIn($phone), 'neither does the remembered sign-in');
        $this->assertTrue($this->signedIn($this->login('blockme-again', 'blockme')), 'the password signs in again');
    }

    public function testReactivatingASuspendedAccountEndsItsEarlierSignIns(): void
    {
        $site = $this->site();
        $id = $this->createUser('suspended');
        $live = $this->login('suspended-live', 'suspended');
        $phone = $this->rememberedSignIn('suspended-phone', 'suspended');
        $this->assertTrue($this->signedIn($live), 'the account is signed in');
        // an account blocked without its sign-ins being ended, as before this rule existed
        $site->exec("UPDATE tl_users SET blocked = TRUE, auto_blocked_at = NOW() WHERE username = 'suspended'");

        $site->admin()->post('/admin.php?module=users&action=reactivate', ['_csrf' => $site->csrf(), 'user_id' => $id]);
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_users WHERE username = 'suspended' AND blocked = FALSE"), 'the account is reactivated');
        $this->assertSame(0, $this->rememberTokens('suspended'), 'the remembered sign-in is gone');
        $this->assertFalse($this->signedIn($live), 'the earlier session does not come back');
        $this->assertFalse($this->signedIn($phone), 'neither does the remembered sign-in');
        $this->assertTrue($this->signedIn($this->login('suspended-again', 'suspended')), 'the password signs in again');
    }

    public function testAFailedSignInLogsNoTypedValueAndAWrongCodeIsLogged(): void
    {
        $site = $this->site();
        $this->createUser('logged');
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'login'");
        $client = $site->client('logged-wrong');
        $csrf = $client->get('/admin.php')->csrf();
        $client->post('/admin.php', ['_csrf' => $csrf, 'username' => 'my-typed-secret-Passw0rd', 'password' => 'x']);
        $descriptions = implode('|', array_column($site->rows("SELECT description FROM tl_change_log WHERE module = 'signed_in' AND action = 'failed_attempt'"), 'description'));
        $this->assertNotSame('', $descriptions, 'the failed attempt is logged');
        $this->assertStringNotContainsString('my-typed-secret', $descriptions, 'what was typed into the name field never reaches the log');

        // a wrong second-step code is logged too, without its value
        $site->exec("UPDATE tl_users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE username = 'logged'");
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'login'");
        $second = $site->client('logged-second');
        $second->post('/admin.php', ['_csrf' => $second->get('/admin.php')->csrf(), 'username' => 'logged', 'password' => self::PASSWORD]);
        $second->post('/admin.php', ['_csrf' => $second->get('/admin.php')->csrf(), 'step' => 'code', 'code' => '424242']);
        $codeRows = implode('|', array_column($site->rows("SELECT description FROM tl_change_log WHERE module = 'signed_in' AND action = 'failed_attempt' AND description LIKE '%code%'"), 'description'));
        $this->assertNotSame('', $codeRows, 'a wrong code is in the log');
        $this->assertStringNotContainsString('424242', (string) $site->value("SELECT GROUP_CONCAT(description) FROM tl_change_log WHERE module = 'signed_in'"), 'the code itself is not');
    }

    public function testALockRaisesAnAlertForTheAdministrators(): void
    {
        $site = $this->site();
        $this->createUser('lockme');
        $client = $site->client('lockme-attacker');
        $csrf = $client->get('/admin.php')->csrf();
        for ($i = 0; $i < 10; $i++) {
            $site->exec("DELETE FROM tl_ip_checks WHERE type = 'login'");
            $client->post('/admin.php', ['_csrf' => $csrf, 'username' => 'lockme', 'password' => 'wrong-password-xyz']);
        }
        $this->assertSame('1', (string) $site->value("SELECT locked_until > NOW() FROM tl_users WHERE username = 'lockme'"), 'the account is locked');
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_events WHERE type = 'security.account_locked' AND severity = 'warning'"), 'the lock is one warning event');
        $this->assertStringNotContainsString('wrong-password-xyz', (string) $site->value("SELECT GROUP_CONCAT(message) FROM tl_events WHERE type = 'security.account_locked'"), 'without anything that was typed');
        $this->assertContains('security.account_locked', \Talea\Core\Alerts::WARNINGS, 'and the alert e-mail carries it');
    }

    public function testRevokingConnectionsAlsoDropsUnusedAuthorizationCodes(): void
    {
        $site = $this->site();
        $this->createUser('oauthuser');
        $site->exec("INSERT INTO tl_oauth_clients (client_id, name, redirect_uris, created_at) VALUES (?, 'App', '[]', NOW())", [str_repeat('1', 32)]);
        $insert = static fn (string $code): string => "INSERT INTO tl_oauth_codes (code_hash, client_id, user_id, redirect_uri, code_challenge, access, expires_at) SELECT '" . hash('sha256', $code) . "', '" . str_repeat('1', 32) . "', user_id, 'https://example.test/cb', 'x', 'full', NOW() + INTERVAL 5 MINUTE FROM tl_users WHERE username = 'oauthuser'";
        $site->exec($insert('one'));
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_oauth_codes c JOIN tl_users u ON u.user_id = c.user_id WHERE u.username = 'oauthuser'"), 'a code is waiting');

        // the person disconnects the application in My account
        $own = $this->login('oauthuser-own', 'oauthuser');
        $own->post('/admin.php?action=account', ['_csrf' => $own->get('/admin.php?action=account&tab=password')->csrf(), 'disconnect_client' => str_repeat('1', 32)]);
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_oauth_codes c JOIN tl_users u ON u.user_id = c.user_id WHERE u.username = 'oauthuser'"), 'disconnecting an application drops its unused code');

        // a new password revokes every connection, the codes with them
        $site->exec($insert('two'));
        $own->post('/admin.php?action=account', ['_csrf' => $own->get('/admin.php?action=account&tab=password')->csrf(), 'op' => 'password', 'current_password' => self::PASSWORD,
            'new_password' => 'Another-pass-456', 'new_password_again' => 'Another-pass-456']);
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_oauth_codes c JOIN tl_users u ON u.user_id = c.user_id WHERE u.username = 'oauthuser'"), 'a new password drops the unused codes');
    }

    public function testClaudeChangeLimitAndUndoSessionsAreKeptPerPerson(): void
    {
        $site = $this->site();
        $this->createUser('claude-a');
        $this->createUser('claude-b');
        $tokens = [];
        foreach (['claude-a', 'claude-b'] as $user) {
            $tokens[$user] = 'talea_' . substr(hash('sha256', $user), 0, 48);
            $site->exec("INSERT INTO tl_api_tokens (user_id, name, token_hash, created_at) SELECT user_id, 'Claude', ?, NOW() FROM tl_users WHERE username = ?", [hash('sha256', $tokens[$user]), $user]);
        }
        $page = $site->publicId('pages', (int) $site->value('SELECT MIN(page_id) FROM tl_pages'));
        $site->setting('claude_change_limit', '2');
        $text = static fn (array $answer): string => (string) json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $site->mcp('update_page', ['id' => $page, 'description' => 'A1'], $tokens['claude-a']);
        $site->mcp('update_page', ['id' => $page, 'description' => 'A2'], $tokens['claude-a']);
        $this->assertStringContainsString('reached the limit of 2 changes an hour', $text($site->mcp('update_page', ['id' => $page, 'description' => 'A3'], $tokens['claude-a'])), 'the person who made two changes is stopped');
        $this->assertStringNotContainsString('reached the limit', $text($site->mcp('update_page', ['id' => $page, 'description' => 'B1'], $tokens['claude-b'])), 'a colleague with a connection of the same name is not');

        $sessions = $site->rows("SELECT s.user_id, u.username FROM tl_agent_sessions s JOIN tl_users u ON u.user_id = s.user_id WHERE s.connection = 'Claude' ORDER BY s.id");
        $this->assertSame(['claude-a', 'claude-b'], array_column($sessions, 'username'), 'each person has a session of their own, so nobody undoes the other\'s work');
        $listed = $site->mcp('list_agent_sessions', ['limit' => 5]);
        $this->assertStringContainsString('claude-b', $text($listed), 'the list names the person');
        $site->setting('claude_change_limit', '0');
    }

    public function testExportFilesGetUnguessableNames(): void
    {
        $site = $this->site();
        $this->adminSignedIn();
        $admin = $site->admin();
        $admin->post('/admin.php?module=transfer&action=export', ['_csrf' => $admin->get('/admin.php?module=transfer')->csrf()]);
        $this->assertSame(1, preg_match('/export-\d{8}-\d{6}-[0-9a-f]{16}\.zip/', $admin->get('/admin.php?module=transfer')->body, $m), 'a new export carries a random part in its name');
        $this->assertSame(200, $admin->postAdmin('/admin.php?module=transfer&action=download', ['file' => $m[0]])->status, 'and it can still be downloaded');
    }
}
