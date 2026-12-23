<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * One e-mail address, one account: Users and My account refuse an address another account has. Accounts that already share one keep
 * working: each gets its own reset link, and the address alone signs none of them in. Every test makes accounts of its own.
 */
#[Group('site')]
final class SharedEmailTest extends SiteTestCase
{
    private const string PASSWORD = 'Shared-pass-12345';
    private const string TAKEN = 'Another account already uses this e-mail address.';
    private const string SENT = 'If such an account exists';

    private function createUser(string $name, string $email = ''): void
    {
        $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'username' => $name, 'password' => self::PASSWORD, 'admin' => '0', 'email' => $email]);
        $this->assertSame(1, $this->accounts($name), 'the account ' . $name . ' was created');
    }

    /** Accounts that already share an address: made in the database, the admin refuses to make them. */
    private function sharing(string $email, string ...$names): void
    {
        foreach ($names as $name) {
            $this->createUser($name);
            $this->site()->exec('UPDATE tl_users SET email = ? WHERE username = ?', [$email, $name]);
        }
    }

    private function accounts(string $name): int
    {
        return (int) $this->site()->value('SELECT COUNT(*) FROM tl_users WHERE username = ?', [$name]);
    }

    private function column(string $name, string $column): string
    {
        return (string) $this->site()->value('SELECT ' . $column . ' FROM tl_users WHERE username = ?', [$name]);
    }

    /** The administrator saves the account $name with $fields on top of what it has. @param array<string, mixed> $fields */
    private function saveUser(string $name, array $fields): Response
    {
        return $this->adminPost('/admin.php?module=users&action=save', $fields + ['user_id' => $this->column($name, 'public_id'), 'username' => $name,
            'name' => $this->column($name, 'name'), 'email' => $this->column($name, 'email'), 'admin' => $this->column($name, 'admin'), 'current_password' => $this->site()->password]);
    }

    private function signedInAs(string $name): Http
    {
        $client = $this->site()->client('own-' . $name);
        $this->site()->exec("DELETE FROM tl_ip_checks WHERE type = 'login'");
        $this->site()->signIn($client, $name, self::PASSWORD);

        return $client;
    }

    /** Saves the profile in My account and returns the screen that follows. @param array<string, mixed> $fields */
    private function saveProfile(Http $own, array $fields): Response
    {
        $csrf = $own->get('/admin.php?action=account')->csrf();
        $own->post('/admin.php?action=account', $fields + ['_csrf' => $csrf, 'op' => 'profile', 'current_password' => self::PASSWORD]);

        return $own->get('/admin.php?action=account');
    }

    private function requestReset(string $who): Response
    {
        $client = $this->site()->client('reset-' . md5($who));
        $this->site()->exec("DELETE FROM tl_ip_checks WHERE type = 'reset'");
        $csrf = $client->get('/admin.php?action=password')->csrf();

        return $client->post('/admin.php?action=password', ['_csrf' => $csrf, 'user_id' => $who]);
    }

    /** @return list<string> texts of the queued messages to the address */
    private function mails(string $email): array
    {
        return array_map(
            static fn (array $row): string => (string) json_decode((string) $row['body'], true)['text'],
            $this->site()->rows('SELECT body FROM tl_mail WHERE LOWER(recipient) = LOWER(?) ORDER BY mail_id', [$email])
        );
    }

    public function testUsersRefusesATakenAddressOnAnEdit(): void
    {
        $this->createUser('edit-owner', 'edit-owner@example.test');
        $this->createUser('edit-other', 'edit-other@example.test');

        $answer = $this->saveUser('edit-other', ['email' => 'EDIT-Owner@Example.test', 'name' => 'Changed']);

        $this->assertSame('edit-other@example.test', $this->column('edit-other', 'email'), 'the address of another account is refused');
        $this->assertSame('', $this->column('edit-other', 'name'), 'and nothing else is saved');
        $this->assertStringContainsString(self::TAKEN, $answer->body);
    }

    public function testUsersRefusesATakenAddressForANewAccountAndAnInvitation(): void
    {
        $this->createUser('new-owner', 'new-owner@example.test');
        foreach (['new-plain' => ['password' => self::PASSWORD], 'new-invited' => ['invite' => '1']] as $name => $how) {
            $answer = $this->adminPost('/admin.php?module=users&action=save', $how + ['user_id' => 0, 'username' => $name, 'admin' => '0', 'email' => 'New-Owner@example.test']);

            $this->assertSame(0, $this->accounts($name), $name . ': no account with a taken address');
            $this->assertStringContainsString(self::TAKEN, $answer->body, $name);
        }
        $this->assertSame([], $this->mails('new-owner@example.test'), 'and no invitation goes out');
    }

    public function testTheAddressOfABlockedAccountIsTaken(): void
    {
        $this->createUser('blocked-owner', 'blocked-owner@example.test');
        $this->site()->exec("UPDATE tl_users SET blocked = TRUE WHERE username = 'blocked-owner'");

        $answer = $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'username' => 'blocked-second', 'password' => self::PASSWORD, 'admin' => '0', 'email' => 'blocked-owner@example.test']);

        $this->assertSame(0, $this->accounts('blocked-second'));
        $this->assertStringContainsString(self::TAKEN, $answer->body);
    }

    public function testMyAccountRefusesATakenAddress(): void
    {
        $this->createUser('own-owner', 'own-owner@example.test');
        $this->createUser('own-second', 'own-second@example.test');
        $own = $this->signedInAs('own-second');

        $page = $this->saveProfile($own, ['email' => 'Own-OWNER@example.test', 'name' => 'Changed']);
        $this->assertSame('own-second@example.test', $this->column('own-second', 'email'), 'the address of another account is refused');
        $this->assertSame('', $this->column('own-second', 'name'), 'and nothing else is saved');
        $this->assertStringContainsString(self::TAKEN . ' Nothing was saved.', $page->body);

        $this->saveProfile($own, ['email' => 'own-free@example.test', 'name' => 'Changed']);
        $this->assertSame(['own-free@example.test', 'Changed'], [$this->column('own-second', 'email'), $this->column('own-second', 'name')], 'a free address is saved');
    }

    public function testSeveralAccountsMayHaveNoAddress(): void
    {
        $this->createUser('empty-one');
        $this->createUser('empty-two');
        $this->createUser('empty-three', 'empty-three@example.test');

        $this->saveUser('empty-three', ['email' => '']);
        $this->assertSame('', $this->column('empty-three', 'email'), 'Users saves an empty address');
        $this->saveProfile($this->signedInAs('empty-two'), ['email' => '', 'name' => 'Two']);
        $this->assertSame('Two', $this->column('empty-two', 'name'), 'My account saves it too');
    }

    public function testAnAlreadySharedAddressDoesNotStopOtherChanges(): void
    {
        $this->sharing('kept@example.test', 'kept-one', 'kept-two');

        $this->saveUser('kept-one', ['name' => 'By admin']);
        $this->assertSame('By admin', $this->column('kept-one', 'name'));
        $this->saveUser('kept-one', ['email' => 'Kept@Example.test', 'name' => 'New case']);
        $this->assertSame(['Kept@Example.test', 'New case'], [$this->column('kept-one', 'email'), $this->column('kept-one', 'name')], 'a change of letter case is the same address');

        $own = $this->signedInAs('kept-two');
        $this->saveProfile($own, ['email' => 'kept@example.test', 'name' => 'By myself']);
        $this->assertSame('By myself', $this->column('kept-two', 'name'));
        $this->saveProfile($own, ['email' => 'KEPT@example.test', 'name' => 'My case']);
        $this->assertSame(['KEPT@example.test', 'My case'], [$this->column('kept-two', 'email'), $this->column('kept-two', 'name')]);
    }

    public function testAResetByASharedAddressSendsEachAccountItsOwnLink(): void
    {
        $email = 'team@example.test';
        $this->sharing($email, 'team-one', 'team-two', 'team-blocked', 'team-operator');
        $this->sharing('elsewhere@example.test', 'team-elsewhere');
        $this->site()->exec("UPDATE tl_users SET blocked = TRUE WHERE username = 'team-blocked'");
        $admin = (int) $this->site()->value("SELECT user_id FROM tl_users WHERE username = 'admin'");
        $this->site()->exec("UPDATE tl_users SET operator_user_id = ? WHERE username = 'team-operator'", [$admin]);

        $this->requestReset($email);

        $mails = $this->mails($email);
        $this->assertCount(2, $mails, 'one mail for each account that may sign in');
        $tokens = [];
        foreach (['team-one', 'team-two'] as $i => $name) {
            $this->assertStringContainsString($name, $mails[$i], 'the mail names the account');
            $this->assertSame(1, preg_match('/token=([a-f0-9]{64})/', $mails[$i], $m));
            $tokens[] = $m[1];
            $form = $this->site()->client('token-' . $name)->get('/admin.php?action=password&token=' . $m[1]);
            $this->assertSame(200, $form->status);
            $this->assertStringContainsString('Account: ' . $name, $form->body, 'the link opens the form of its account');
            $this->assertSame($m[1], $form->field('token'), 'and the form sends its token back');
        }
        $this->assertNotSame($tokens[0], $tokens[1]);
        foreach (['team-blocked', 'team-operator', 'team-elsewhere'] as $name) {
            $this->assertSame('', $this->column($name, 'reset_token_hash'), $name . ' gets no link');
        }
        $this->assertSame([], $this->mails('elsewhere@example.test'));
    }

    public function testAResetByUserNameTouchesOnlyThatAccount(): void
    {
        $this->sharing('named@example.test', 'named-one', 'named-two');

        $this->requestReset('named-two');

        $this->assertCount(1, $this->mails('named@example.test'));
        $this->assertSame('', $this->column('named-one', 'reset_token_hash'));
        $this->assertNotSame('', $this->column('named-two', 'reset_token_hash'));
    }

    public function testAPendingInvitationOfOneSharingAccountStaysAndTheOtherGetsALink(): void
    {
        $this->sharing('invite@example.test', 'invite-one', 'invite-two');
        $this->site()->exec("UPDATE tl_users SET reset_token_hash = ?, reset_sent_at = NOW() + INTERVAL 71 HOUR WHERE username = 'invite-one'", [str_repeat('a', 64)]);

        $this->requestReset('invite@example.test');

        $this->assertSame(str_repeat('a', 64), $this->column('invite-one', 'reset_token_hash'), 'the invitation keeps its token');
        $this->assertNotSame('', $this->column('invite-two', 'reset_token_hash'), 'the other account gets a link');
        $this->assertCount(1, $this->mails('invite@example.test'));
    }

    public function testTheAllowanceCountsForEachSharingAccountByItself(): void
    {
        $this->sharing('quota@example.test', 'quota-one', 'quota-two');
        $hour = intdiv(time(), 3600);
        for ($i = 0; $i < 3; $i++) {
            $this->requestReset('quota-one');
        }
        $token = $this->column('quota-one', 'reset_token_hash');

        $this->requestReset('quota@example.test');
        if (intdiv(time(), 3600) !== $hour) {
            $this->markTestSkipped('the requests fell into two counting windows');
        }

        $this->assertSame($token, $this->column('quota-one', 'reset_token_hash'), 'the account past its allowance keeps its last link');
        $this->assertNotSame('', $this->column('quota-two', 'reset_token_hash'), 'and does not stop the other one');
        $this->assertCount(4, $this->mails('quota@example.test'));
    }

    public function testTheAnswerIsTheSameForAnUnknownASingleAndASharedAddress(): void
    {
        $this->sharing('same-shared@example.test', 'same-one', 'same-two');
        $this->createUser('same-single', 'same-single@example.test');
        $answers = [];
        foreach (['same-unknown@example.test', 'same-single@example.test', 'same-shared@example.test'] as $who) {
            $answer = $this->requestReset($who);
            $answers[] = [$answer->status, preg_replace('/(name="_csrf" value="|nonce="|\?v=)[^"]*/', '$1', $answer->body)];
        }

        $this->assertSame(200, $answers[0][0]);
        $this->assertStringContainsString(self::SENT, $answers[0][1]);
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame($answers[0], $answers[2]);
    }

    public function testASharedAddressSignsNobodyInAndTheUserNameDoes(): void
    {
        $this->sharing('login@example.test', 'login-one', 'login-two');

        $byAddress = $this->signedInAs('login@example.test');
        $this->assertStringContainsString('name="username"', $byAddress->get('/admin.php')->body, 'the address alone is not enough');
        $byName = $this->signedInAs('login-two');
        $this->assertStringNotContainsString('name="username"', $byName->get('/admin.php')->body);
    }
}
