<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Site\Support\SoftwareAuthenticator;

/**
 * "Stay signed in" goes along to another site of the owner (TALEA-141, docs/specs/multisite.md). Site 1 answers to 127.0.0.1, the
 * second site to second.test. A person is two browsers, one per host: the cookies are host-only. The person is the administrator "remy"
 * ("admin" is the one who manages the accounts). The first test sets the sites up, the others start from a clean account.
 */
#[Group('site')]
final class RememberAcrossSitesTest extends SiteTestCase
{
    use SoftwareAuthenticator;

    private const string SECRET = 'JBSWY3DPEHPK3PXP';

    private const array ENV = ['TALEA_MULTISITE' => '1', 'TALEA_BACKGROUND' => '0'];

    protected static function siteOptions(): array
    {
        return ['env' => self::ENV];
    }

    /** @return list<string> */
    private function host(bool $second): array
    {
        return $second ? ['Host: second.test:' . $this->site()->port] : [];
    }

    /** A new browser signed in as "remy" on site 1, or on the second site. */
    private function signedInBrowser(bool $remember, bool $second = false, string $user = 'remy'): Http
    {
        $client = $this->site()->client('browser');
        $csrf = $client->get('/admin.php', $this->host($second))->csrf();
        $r = $client->post('/admin.php', ['_csrf' => $csrf, 'username' => $user, 'password' => $this->site()->password] + ($remember ? ['remember' => '1'] : []), $this->host($second));
        $this->assertSame(302, $r->status, 'signed in');

        return $client;
    }

    /** A person who ticked "stay signed in" on site 1 and switched to the second site. @return array{Http, Http} */
    private function remembered(): array
    {
        $one = $this->signedInBrowser(true);
        $two = $this->site()->client('two');
        $this->switchSite($one, $two);

        return [$one, $two];
    }

    /** The account as it was created: its password, no second factor, not blocked, no remembered browser. */
    private function reset(): void
    {
        $site = $this->site();
        $site->exec("UPDATE tl_users SET password = ?, totp_secret = '', totp_backup_codes = NULL, totp_last_step = NULL, passkey_only = FALSE, blocked = FALSE, failed_logins = 0, locked_until = NULL WHERE username = 'remy'",
            [password_hash($site->password, PASSWORD_DEFAULT)]);
        $site->exec('DELETE FROM tl_user_passkeys');
        $site->exec('DELETE FROM tl_user_remember_tokens');
        $site->exec('DELETE FROM tl_ip_checks');
    }

    /** The row of this browser's "stay signed in" cookie, null without cookie or row. @return array<string, mixed>|null */
    private function token(Http $client): ?array
    {
        $cookie = $client->cookies()['tl_remember'] ?? '';

        return $cookie === '' ? null : $this->site()->rows('SELECT token_hash, fingerprint, expires_at FROM tl_user_remember_tokens WHERE token_hash = ?', [hash('sha256', $cookie)])[0] ?? null;
    }

    private function tokenCount(): int
    {
        return (int) $this->site()->value("SELECT COUNT(*) FROM tl_user_remember_tokens t JOIN tl_users u ON u.user_id = t.user_id WHERE u.username = 'remy'");
    }

    /** When the browser drops the cookie, from its cookie jar. */
    private function cookieExpiry(Http $client): int
    {
        $jar = (string) (new \ReflectionProperty($client, 'jar'))->getValue($client);
        foreach (file($jar, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $columns = explode("\t", $line);
            if (($columns[5] ?? '') === 'tl_remember') {
                return (int) $columns[4];
            }
        }
        $this->fail('no tl_remember cookie');
    }

    /** A wall-clock time of a site with this time zone as a timestamp (user_remember_tokens keeps local times). */
    private function timestamp(string $local, string $zone): int
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone($zone)))->getTimestamp();
    }

    /** Ages the token of this browser (on site 1, zone Europe/Prague) so that only $seconds of it remain; returns when it ends. */
    private function age(Http $client, int $seconds): int
    {
        $until = time() + $seconds;
        $this->site()->exec('UPDATE tl_user_remember_tokens SET expires_at = ? WHERE token_hash = ?',
            [(new \DateTimeImmutable('@' . $until))->setTimezone(new \DateTimeZone('Europe/Prague'))->format('Y-m-d H:i:s'), hash('sha256', $client->cookies()['tl_remember'])]);

        return $until;
    }

    /** The `remember` column of the handoff token in this answer. */
    private function carried(Response $handoff): ?string
    {
        $this->assertSame(1, preg_match('/handoff=([a-f0-9]{64})/', $handoff->headers['location'], $m));
        $row = $this->site()->rows('SELECT remember FROM tl_handoff_tokens WHERE token_hash = ?', [hash('sha256', $m[1])]);
        $this->assertCount(1, $row);

        return $row[0]['remember'];
    }

    /** Asks for the other site in $from (which is on the site !$toSecond) and returns the answer with the handoff address. */
    private function askForSite(Http $from, bool $toSecond, string $to = ''): Response
    {
        $host = $this->host(!$toSecond);
        $id = (string) $this->site()->value('SELECT public_id FROM tl_sites WHERE site_id = ?', [$toSecond ? 2 : 1]);
        $csrf = $from->get('/admin.php?module=sites', $host)->csrf();
        $r = $from->post('/admin.php?module=sites&action=handoff', ['_csrf' => $csrf, 'id' => $id, 'to' => $to], $host);
        $this->assertSame(303, $r->status, $r->body);

        return $r;
    }

    private function follow(Response $handoff, Http $into, bool $toSecond): void
    {
        $location = $handoff->headers['location'];
        $r = $into->get(substr($location, (int) strpos($location, '/admin?')), $this->host($toSecond));
        $this->assertSame(302, $r->status);
    }

    private function switchSite(Http $from, Http $into, bool $toSecond = true): void
    {
        $this->follow($this->askForSite($from, $toSecond), $into, $toSecond);
    }

    private function sessionFile(string $id): string
    {
        $path = (string) ini_get('session.save_path');
        $path = substr($path, (int) strrpos($path, ';') + (str_contains($path, ';') ? 1 : 0));

        return ($path !== '' ? $path : sys_get_temp_dir()) . '/sess_' . $id;
    }

    /** Deletes the PHP session of this browser on the server, as a deploy does; its cookies stay. $ended: it may be gone already. */
    private function loseSession(Http $client, bool $ended = false): void
    {
        $file = $this->sessionFile($client->cookies()['talea'] ?? '');
        if ($ended && !is_file($file)) {
            return;
        }
        $this->assertFileExists($file, 'the session of the browser is on disk');
        unlink($file);
    }

    private function assertSignedIn(Http $client, bool $second, string $message = ''): void
    {
        $this->assertStringContainsString('"csrf"', $client->get('/admin.php?action=token', $this->host($second))->body, $message);
    }

    private function assertSignInForm(Http $client, bool $second, string $message = ''): void
    {
        $this->assertStringContainsString('name="password"', $client->get('/admin.php', $this->host($second))->body, $message);
    }

    public function testStaySignedInGoesAlongToTheOtherSite(): void
    {
        $site = $this->site();
        $this->assertStringContainsString('exit:0', (string) shell_exec('cd ' . escapeshellarg($site->root) . ' && TALEA_MULTISITE=1 ' . escapeshellarg(PHP_BINARY) . ' bin/migrate 2>&1; echo "exit:$?"'));
        $site->signIn($site->admin()); // the first sign-in came before site 1 had a domain
        $post = fn (string $action, array $fields) => $site->admin()->post('/admin.php?module=sites&action=' . $action, ['_csrf' => $site->csrf($site->admin(), '/admin.php?module=sites')] + $fields);
        $post('create', ['name' => 'Second', 'from' => '']);
        $id = (string) $site->value('SELECT public_id FROM tl_sites WHERE site_id = 2');
        $post('domain_add', ['id' => $id, 'host' => 'second.test']);
        $this->assertStringContainsString('site tl2_: ready', $site->cli(['system/docker.php', 'cron'], self::ENV));
        $post('save', ['id' => $id, 'name' => 'Second', 'status' => 'live', 'redirect_to' => '']);
        $site->admin()->post('/admin.php?module=users&action=save', ['_csrf' => $site->csrf($site->admin()), 'user_id' => 0, 'name' => 'Remy', 'username' => 'remy', 'password' => $site->password, 'admin' => 2]);
        $this->assertSame(2, (int) $site->value("SELECT admin FROM tl_users WHERE username = 'remy'"));
        $site->setting('time_zone', 'Europe/Prague');

        [, $two] = $this->remembered();
        $this->assertSignedIn($two, true, 'signed in on the second site');

        $this->loseSession($two);
        $this->assertSignedIn($two, true, 'and still signed in there when the session is gone');
    }

    public function testTheOtherSiteRemembersNoLongerThanTheFirstWhateverItsTimeZone(): void
    {
        $site = $this->site();
        foreach (['America/Los_Angeles', 'Pacific/Auckland'] as $zone) {
            $this->reset();
            $site->exec("DELETE FROM tl2_settings WHERE name = 'time_zone'");
            $site->exec("INSERT INTO tl2_settings (name, value) VALUES ('time_zone', ?)", [$zone]);
            $one = $this->signedInBrowser(true);
            $until = $this->age($one, 5 * 86400);
            $two = $site->client('two');
            $this->switchSite($one, $two);

            $original = $this->token($one);
            $token = $this->token($two);
            $this->assertNotNull($token, $zone);
            $this->assertNotSame($one->cookies()['tl_remember'], $two->cookies()['tl_remember'], 'a token of its own');
            $this->assertSame($original['fingerprint'], $token['fingerprint']);
            $this->assertSame($until, $this->timestamp($token['expires_at'], $zone), "$zone: ends when the first one ends");
            $this->assertEqualsWithDelta($until, $this->cookieExpiry($two), 5, "$zone: and so does the cookie");
            $this->loseSession($two);
            $this->assertSignedIn($two, true, $zone);

            // and back from a site in another zone to a new browser of site 1
            $three = $site->client('three');
            $this->switchSite($two, $three, false);
            $this->assertSame($until, $this->timestamp($this->token($three)['expires_at'], 'Europe/Prague'), "$zone: no longer on the way back");
        }
        $site->exec("DELETE FROM tl2_settings WHERE name = 'time_zone'");
    }

    /** @return iterable<string, array{string}> */
    public static function noGrant(): iterable
    {
        foreach (['not ticked', 'expired', 'another account', 'password changed since'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('noGrant')]
    public function testNothingGoesAlongWithoutAValidTick(string $case): void
    {
        $site = $this->site();
        $this->reset();
        $one = $this->signedInBrowser($case !== 'not ticked');
        if ($case === 'expired') {
            $site->exec("UPDATE tl_user_remember_tokens SET expires_at = '2000-01-01 00:00:00'");
        } elseif ($case === 'another account') {
            $foreign = $this->signedInBrowser(true, user: 'admin')->cookies()['tl_remember'];
            $one->dropCookie('tl_remember');
            $one->setCookie('tl_remember', $foreign);
        } elseif ($case === 'password changed since') {
            $site->exec("UPDATE tl_user_remember_tokens SET fingerprint = 'aaaaaaaaaaaaaaaaaaaaaaaa'");
        }

        $handoff = $this->askForSite($one, true);
        $this->assertNull($this->carried($handoff));
        $two = $site->client('two');
        $this->follow($handoff, $two, true);
        $this->assertSignedIn($two, true, 'the switch itself works');
        $this->assertArrayNotHasKey('tl_remember', $two->cookies());
    }

    public function testTheAddressCarriesOnlyTheTokenAndTheLanding(): void
    {
        $this->reset();
        $one = $this->signedInBrowser(true);
        foreach (['' => ['handoff'], 'module=pages' => ['handoff', 'to']] as $to => $keys) {
            $handoff = $this->askForSite($one, true, $to);
            $this->assertNotNull($this->carried($handoff));
            parse_str((string) parse_url($handoff->headers['location'], PHP_URL_QUERY), $query);
            $this->assertSame($keys, array_keys($query));
        }
    }

    public function testSwitchingBackAndForthAddsNoTokens(): void
    {
        $this->reset();
        [$one, $two] = $this->remembered();
        $cookies = [$one->cookies()['tl_remember'], $two->cookies()['tl_remember']];
        for ($i = 0; $i < 2; $i++) {
            $this->switchSite($two, $one, false);
            $this->switchSite($one, $two);
        }
        $this->assertSame(2, $this->tokenCount(), 'one per site');
        $this->assertSame($cookies, [$one->cookies()['tl_remember'], $two->cookies()['tl_remember']]);
    }

    public function testTheOtherSiteKeepsATokenThatLastsLongerAndReplacesAShorterOne(): void
    {
        $this->reset();
        $one = $this->signedInBrowser(true);
        $two = $this->signedInBrowser(true, true);
        $own = $two->cookies()['tl_remember'];
        $this->age($one, 5 * 86400);
        $this->switchSite($one, $two);
        $this->assertSame([$own, 2], [$two->cookies()['tl_remember'], $this->tokenCount()], 'its own lasts longer and stays');

        $this->age($one, 20 * 86400);
        $this->age($two, 86400);
        $this->switchSite($one, $two);
        $this->assertNotSame($own, $two->cookies()['tl_remember'], 'the shorter one is replaced');
        $this->assertSame(2, $this->tokenCount(), 'and its row goes');
    }

    /** @return iterable<string, array{string}> */
    public static function endings(): iterable
    {
        foreach (['sign out on the second site', 'new password', 'end stay signed in elsewhere', 'app code turned on', 'app code turned off', 'passkey added', 'passkey removed', 'account blocked'] as $event) {
            yield $event => [$event];
        }
    }

    #[DataProvider('endings')]
    public function testTheTokenOfTheOtherSiteEndsLikeAnyOther(string $event): void
    {
        $this->reset();
        [$one, $two] = $this->remembered();
        $this->loseSession($two);
        $this->assertSignedIn($two, true, 'remembered before');
        $hash = hash('sha256', $two->cookies()['tl_remember']);

        $this->happens($event, $one, $two);

        $this->loseSession($two, true);
        $this->assertSignInForm($two, true, $event);
        $this->assertSame(0, (int) $this->site()->value('SELECT COUNT(*) FROM tl_user_remember_tokens WHERE token_hash = ?', [$hash]), 'its row is gone');
    }

    private function happens(string $event, Http $one, Http $two): void
    {
        $site = $this->site();
        $password = $site->password;
        $account = static fn (array $fields): Response => $one->post('/admin.php?action=account', ['_csrf' => $one->get('/admin.php?action=account&tab=sign-in')->csrf()] + $fields);
        $value = static fn (string $column): string => (string) $site->value("SELECT $column FROM tl_users WHERE username = 'remy'");
        switch ($event) {
            case 'sign out on the second site':
                $two->post('/admin.php?action=logout', ['_csrf' => $two->get('/admin.php', $this->host(true))->csrf()], $this->host(true));
                $this->assertArrayNotHasKey('tl_remember', $two->cookies());
                break;
            case 'new password':
                $before = $value('password');
                $account(['op' => 'password', 'current_password' => $password, 'new_password' => 'Another-long-password-1', 'new_password_again' => 'Another-long-password-1']);
                $this->assertNotSame($before, $value('password'));
                break;
            case 'end stay signed in elsewhere':
                $account(['op' => 'remember_end']);
                break;
            case 'app code turned on':
                $account(['op' => 'totp_start', 'current_password' => $password]);
                $this->assertSame(1, preg_match('/<code class="totp-key">([A-Z2-7 ]+)<\/code>/', $one->get('/admin.php?action=account&tab=sign-in')->body, $key));
                $code = trim($site->php('echo Talea\Core\Totp::code("' . str_replace(' ', '', $key[1]) . '", intdiv(time(), 30));'));
                $account(['op' => 'totp_confirm', 'code' => $code]);
                $this->assertNotSame('', $value('totp_secret'));
                break;
            case 'app code turned off':
                $site->exec("UPDATE tl_users SET totp_secret = ? WHERE username = 'remy'", [self::SECRET]);
                $account(['op' => 'totp_off', 'current_password' => $password]);
                $this->assertSame('', $value('totp_secret'));
                break;
            case 'passkey added':
                $options = $account(['op' => 'passkey_options', 'current_password' => $password]);
                $saved = $account(['op' => 'passkey_save', 'name' => 'Laptop', 'answer' => $this->registrationAnswer($options->json())['answer']]);
                $this->assertTrue($saved->json()['ok'] ?? false, $saved->body);
                break;
            case 'passkey removed':
                $this->registerKey('remy', '8f1c3a52-7b2e-4c1d-9a6f-0e5b4d3c2a10');
                $account(['op' => 'passkey_delete', 'current_password' => $password, 'passkey_id' => '8f1c3a52-7b2e-4c1d-9a6f-0e5b4d3c2a10']);
                $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_user_passkeys'));
                break;
            case 'account blocked':
                $admin = $site->admin();
                $admin->post('/admin.php?module=users&action=save', ['_csrf' => $site->csrf($admin), 'user_id' => (string) $site->value("SELECT public_id FROM tl_users WHERE username = 'remy'"),
                    'name' => 'Remy', 'username' => 'remy', 'admin' => 2, 'blocked' => '1']);
                $this->assertSame(1, (int) $value('blocked'));
                break;
        }
    }

    /** After a deploy a browser's first requests arrive together: every one of them finds its session gone. */
    public function testTwoRequestsAtOnceAfterTheSessionIsGoneBothSignIn(): void
    {
        $this->reset();
        [, $two] = $this->remembered();
        $cookies = $two->cookies();
        $this->loseSession($two);

        $multi = curl_multi_init();
        $handles = [];
        $sessions = [[], []];
        foreach ([0, 1] as $i) {
            $handles[$i] = curl_init($this->site()->base . '/admin.php?action=token');
            curl_setopt_array($handles[$i], [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => 'Mozilla/5.0 test',
                CURLOPT_HTTPHEADER => [...$this->host(true), 'Cookie: talea=' . $cookies['talea'] . '; tl_remember=' . $cookies['tl_remember']],
                CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$sessions, $i): int {
                    if (preg_match('/^set-cookie:\s*talea=([^;]+)/i', $line, $m) === 1) {
                        $sessions[$i][] = $m[1];
                    }

                    return strlen($line);
                }]);
            curl_multi_add_handle($multi, $handles[$i]);
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.1);
        } while ($running > 0);

        foreach ([0, 1] as $i) {
            $this->assertStringContainsString('"csrf"', (string) curl_multi_getcontent($handles[$i]), "request $i");
            // whichever session cookie the browser ends up with works, and so does the token after that session is lost again
            $session = 'talea=' . end($sessions[$i]);
            $with = fn (string $cookie): string => $this->site()->client('either')->get('/admin.php?action=token', [...$this->host(true), 'Cookie: ' . $cookie])->body;
            $this->assertStringContainsString('"csrf"', $with($session), "session $i");
            unlink($this->sessionFile(end($sessions[$i])));
            $this->assertStringContainsString('"csrf"', $with($session . '; tl_remember=' . $cookies['tl_remember']), "session $i, lost again");
        }
    }

    /** @return iterable<string, array{string}> */
    public static function changesOnTheWay(): iterable
    {
        yield 'new password' => ['new password'];
        yield 'end stay signed in elsewhere' => ['end stay signed in elsewhere'];
    }

    #[DataProvider('changesOnTheWay')]
    public function testAChangeBetweenAskingAndClaimingEndsTheRightToBeRemembered(string $event): void
    {
        $this->reset();
        $one = $this->signedInBrowser(true);
        $two = $this->site()->client('two');
        $handoff = $this->askForSite($one, true);
        $this->assertNotNull($this->carried($handoff));

        $this->happens($event, $one, $two);

        $this->follow($handoff, $two, true);
        $this->assertSignedIn($two, true, 'the handoff itself still signs in');
        $this->assertArrayNotHasKey('tl_remember', $two->cookies());
    }
}
