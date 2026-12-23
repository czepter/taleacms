<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Multisite;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * "Stay signed in" goes along to another site of the owner (TALEA-141, docs/specs/multisite.md). Site 1 answers to 127.0.0.1, the
 * second site to second.test. A person is two browsers, one per host: the cookies are host-only. The first test sets the sites up.
 */
#[Group('site')]
final class RememberAcrossSitesTest extends SiteTestCase
{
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

    /** A new browser on site 1, signed in there as the administrator. */
    private function signedInBrowser(bool $remember): Http
    {
        $client = $this->site()->client('one');
        $csrf = $client->get('/admin.php')->csrf();
        $r = $client->post('/admin.php', ['_csrf' => $csrf, 'username' => 'admin', 'password' => $this->site()->password] + ($remember ? ['remember' => '1'] : []));
        $this->assertSame(302, $r->status, 'signed in on site 1');

        return $client;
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

    /** Deletes the PHP session of this browser on the server, as a deploy does; its cookies stay. */
    private function loseSession(Http $client): void
    {
        $path = (string) ini_get('session.save_path');
        $path = substr($path, (int) strrpos($path, ';') + (str_contains($path, ';') ? 1 : 0));
        $file = ($path !== '' ? $path : sys_get_temp_dir()) . '/sess_' . ($client->cookies()['talea'] ?? '');
        $this->assertFileExists($file, 'the session of the browser is on disk');
        unlink($file);
    }

    private function assertSignedIn(Http $client, bool $second, string $message = ''): void
    {
        $this->assertStringContainsString('"csrf"', $client->get('/admin.php?action=token', $this->host($second))->body, $message);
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

        $one = $this->signedInBrowser(true);
        $two = $site->client('two');
        $this->switchSite($one, $two);
        $this->assertSignedIn($two, true, 'signed in on the second site');

        $this->loseSession($two);
        $this->assertSignedIn($two, true, 'and still signed in there when the session is gone');
    }
}
