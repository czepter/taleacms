<?php

declare(strict_types=1);

namespace Talea\Tests\Site\LinksConnectors;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;

/**
 * The short-link domain (setting short_link_domain): on that host short links are followed in one hop with absolute addresses,
 * everything else goes to the site address. The second host of the same install is go.test, sent as the Host header.
 */
#[Group('site')]
final class ShortLinksDomainTest extends \Talea\Tests\Site\Support\SiteTestCase
{
    use FakeServices;

    private const string HOST = 'go.test';

    protected function setUp(): void
    {
        parent::setUp();
        $site = $this->site();
        $site->exec('DELETE FROM tl_short_links');
        // the test installer switches on a fixed list of features
        $site->setting('extensions', implode(',', array_unique([...\Talea\Core\Extensions::fromValue($site->settingValue('extensions')), 'short_links'])));
        $site->setting('short_link_domain', self::HOST);
        $site->setting('redirect_to_site_url', '0');
        $site->setting('url_slash', 'none');
        $site->setting('maintenance', '0');
        $site->clearPageCache();
    }

    private function link(string $path, string $type, int|string|null $target, string $source = '', ?string $expires = null): void
    {
        $this->site()->exec(
            'INSERT INTO tl_short_links (public_id, path, target_type, target_id, target_url, utm_source, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [\Talea\Core\Uuid::v4(), $path, $type, is_int($target) ? $target : null, is_string($target) ? $target : null, $source, $expires, date('Y-m-d H:i:s')],
        );
    }

    private function pageId(string $slug): int
    {
        if ($this->site()->value('SELECT page_id FROM tl_pages WHERE slug = ?', [$slug]) === null) {
            $this->assertStringContainsString('"id"', $this->site()->mcpText('create_page', ['title' => ucfirst($slug), 'slug' => $slug, 'visible' => true]));
        }

        return (int) $this->site()->value('SELECT page_id FROM tl_pages WHERE slug = ?', [$slug]);
    }

    private function on(string $path, string $host = self::HOST): Response
    {
        return $this->site()->client('visitor')->get($path, ['Host: ' . $host]);
    }

    private function hits(string $path): int
    {
        return (int) $this->site()->value('SELECT hits FROM tl_short_links WHERE path = ?', [$path]);
    }

    private function assertForwarded(Response $r, string $to, string $message = ''): void
    {
        $this->assertSame([302, $to], [$r->status, $r->headers['location'] ?? ''], $message);
        $this->assertStringContainsString('no-store', $r->headers['cache-control'] ?? '', $message);
        $this->assertSame('noindex', $r->headers['x-robots-tag'] ?? '', $message);
        $this->assertSame('', $r->body, $message);
    }

    public function testShortLinksAreFollowedInOneHopToTheSiteAddress(): void
    {
        $site = $this->site();
        $this->link('flyer', 'page', $this->pageId('aboutus'), 'flyer');
        $this->link('s/k7f2qm', 'url', 'https://example.org/x');
        $this->link('card', 'url', '', 'card');
        $to = $site->base . '/aboutus?utm_source=flyer';

        foreach (['0', '1'] as $redirect) {
            foreach (['none', 'slash'] as $slash) {
                $site->setting('redirect_to_site_url', $redirect);
                $site->setting('url_slash', $slash);
                $location = $slash === 'slash' ? $site->base . '/aboutus/?utm_source=flyer' : $to;
                foreach (['/flyer', '/FLYER', '/flyer/', '/flyer?x=1'] as $path) {
                    $this->assertForwarded($this->on($path), $location, "$path, redirect_to_site_url $redirect, url_slash $slash");
                }
                foreach (['/s/k7f2qm', '/S/K7F2QM', '/s/k7f2qm/'] as $path) {
                    $this->assertForwarded($this->on($path), 'https://example.org/x', "$path, redirect_to_site_url $redirect, url_slash $slash");
                }
                $this->assertForwarded($this->on('/card'), $site->base . '/?utm_source=card', 'the home page with campaign fields');
            }
        }
        $this->assertForwarded($this->on('/flyer', 'GO.TEST.:80'), $site->base . '/aboutus/?utm_source=flyer', 'any case, a trailing dot and the default port are the same host');

        $site->setting('redirect_to_site_url', '0');
        $site->setting('url_slash', 'none');
        $main = $site->client('visitor')->get('/flyer');
        $this->assertSame([302, '/aboutus?utm_source=flyer'], [$main->status, $main->headers['location']], 'on the site address the answer is what it was');

        $before = $this->hits('flyer');
        $this->assertNotNull($site->value('SELECT last_hit_at FROM tl_short_links WHERE path = ?', ['flyer']));
        $this->on('/flyer');
        $this->assertSame($before + 1, $this->hits('flyer'));
        $head = $site->client('visitor')->head('/flyer', ['Host: ' . self::HOST]);
        $this->assertSame([302, $to], [$head->status, $head->headers['location']]);
        $this->assertSame($before + 1, $this->hits('flyer'), 'HEAD does not count');
    }

    public function testALanguageVersionKeepsItsPrefix(): void
    {
        $site = $this->site();
        $site->setting('additional_languages', 'de');
        $site->exec("INSERT INTO tl_pages (public_id, slug, title, text, visible, language, updated_at) VALUES (?, 'ueber', 'Ueber uns', '', TRUE, 'de', NOW())", [\Talea\Core\Uuid::v4()]);
        $this->link('karte', 'page', (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'ueber'"));
        $this->assertForwarded($this->on('/karte'), $site->base . '/de/ueber');
    }

    public function testAnExpiredLinkLeadsHome(): void
    {
        $site = $this->site();
        $this->link('old', 'url', 'https://example.org/x', 'flyer', date('Y-m-d H:i:s', time() - 3600));
        $this->assertForwarded($this->on('/old'), $site->base . '/');
        $this->assertSame(1, $this->hits('old'), 'the hit is counted');
    }

    public function testEverythingElseGoesToTheSameAddressOnTheSite(): void
    {
        $site = $this->site();
        $this->link('flyer', 'page', $this->pageId('aboutus'));
        foreach (['/', '/nothing-here', '/de/flyer', '/news', '/news/?page=2', '/robots.txt', '/aboutus', '/media/nothing.jpg', '/?build=draft&preview_key=x', '//evil.example/x'] as $path) {
            $this->assertForwarded($this->on($path), $site->base . $path, $path);
        }
        $this->assertSame(0, $this->hits('flyer'));
        $head = $site->client('visitor')->head('/news', ['Host: ' . self::HOST]);
        $this->assertSame([302, $site->base . '/news'], [$head->status, $head->headers['location']]);

        // a request target in the absolute form never chooses the destination host
        $socket = fsockopen('127.0.0.1', $site->port, $errno, $error, 10);
        $this->assertNotFalse($socket);
        fwrite($socket, "GET http://evil.example/x HTTP/1.1\r\nHost: " . self::HOST . "\r\nConnection: close\r\n\r\n");
        $answer = (string) stream_get_contents($socket);
        fclose($socket);
        $this->assertDoesNotMatchRegularExpression('#^location:\s*https?://evil\.example#mi', $answer);
    }

    public function testOtherMethodsRunNothing(): void
    {
        $site = $this->site();
        $this->link('flyer', 'page', $this->pageId('aboutus'));
        $subscribers = (int) $site->value('SELECT COUNT(*) FROM tl_subscribers');
        $visitor = $site->client('visitor');
        foreach (['/flyer', '/', '/form', '/subscribe', '/consent'] as $path) {
            $r = $visitor->post($path, ['email' => 'someone@example.com'], ['Host: ' . self::HOST]);
            $this->assertSame([404, "Not found\n"], [$r->status, $r->body], $path);
        }
        $this->assertSame(404, $visitor->put('/flyer', 'x', ['Host: ' . self::HOST])->status);
        $this->assertSame($subscribers, (int) $site->value('SELECT COUNT(*) FROM tl_subscribers'));
        $this->assertSame(0, $this->hits('flyer'));
    }

    public function testServicesAndTheAdministrationAnswerAsOnAnyHost(): void
    {
        $site = $this->site();
        $site->setting('redirect_to_site_url', '1');
        $health = $this->on('/health');
        $this->assertSame([200, "ok\n"], [$health->status, $health->body]);
        foreach (['/.well-known/oauth-protected-resource', '/tasks', '/admin.php'] as $path) {
            $this->assertNotContains($this->on($path)->status, [301, 302], $path);
        }
        $call = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'site_info', 'arguments' => new \stdClass()]]);
        $mcp = $site->client('mcp')->post('/mcp', $call, ['Host: ' . self::HOST, 'Authorization: Bearer ' . $site->mcpToken, 'Content-Type: application/json']);
        $this->assertSame(200, $mcp->status);
        $this->assertArrayHasKey('result', (array) $mcp->json());
    }

    public function testMaintenanceAndTheFeatureSwitch(): void
    {
        $site = $this->site();
        $this->link('flyer', 'page', $this->pageId('aboutus'));
        $site->setting('maintenance', '1');
        foreach (['/flyer', '/nothing-here'] as $path) {
            $this->assertSame(503, $this->on($path)->status, "maintenance: $path");
        }
        $this->assertSame(0, $this->hits('flyer'), 'nothing is followed during maintenance');
        $site->setting('maintenance', '0');

        $site->setting('extensions', implode(',', array_diff(\Talea\Core\Extensions::fromValue($site->settingValue('extensions')), ['short_links'])));
        $this->assertForwarded($this->on('/flyer'), $site->base . '/flyer', 'feature off: the short host follows nothing');
        $this->assertSame(0, $this->hits('flyer'));
        $this->assertSame(200, $this->on('/health')->status);
    }

    public function testTheHostHeaderOnlyChoosesTheMode(): void
    {
        $site = $this->site();
        $this->link('flyer', 'page', $this->pageId('aboutus'));
        $visitor = $site->client('visitor');
        $forged = $visitor->get('/flyer', ['Host: ' . self::HOST, 'X-Forwarded-Host: evil.example']);
        $this->assertSame($site->base . '/aboutus', $forged->headers['location']);
        $main = $visitor->get('/flyer', ['X-Forwarded-Host: ' . self::HOST]);
        $this->assertSame('/aboutus', $main->headers['location'], 'a forwarded host does not switch the mode');
        $this->assertSame(200, $visitor->get('/', ['X-Forwarded-Host: ' . self::HOST])->status);
    }

    public function testAStoredValueThatIsNotValidChangesNothing(): void
    {
        $site = $this->site();
        $this->link('flyer', 'page', $this->pageId('aboutus'));
        // the site's own hostname on another port, stored behind the app's back
        foreach (['127.0.0.1:1' => '127.0.0.1:1', '' => self::HOST] as $stored => $host) {
            $site->setting('short_link_domain', (string) $stored);
            $site->clearPageCache();
            $this->assertSame(200, $this->on('/', $host)->status, "stored '$stored'");
            $this->assertSame('/aboutus', $this->on('/flyer', $host)->headers['location'] ?? '', "stored '$stored'");
            $this->assertSame($site->base . '/flyer', $site->mcpResult('list_short_links')['short_links'][0]['url']);
        }
        $this->assertStringNotContainsString('is not in use', $site->admin()->get('/admin.php?module=settings&tab=address')->body);
        $site->setting('short_link_domain', '127.0.0.1');
        $form = $site->admin()->get('/admin.php?module=settings&tab=address')->body;
        $this->assertStringContainsString('The stored short-link domain 127.0.0.1 is not in use: The short-link domain must differ from the site address.', $form);
    }

    public function testPrintedAddressesUseTheDomain(): void
    {
        $site = $this->site();
        $this->link('flyer', 'page', $this->pageId('aboutus'));
        $listed = $site->mcpResult('list_short_links')['short_links'][0];
        $this->assertSame('http://' . self::HOST . '/flyer', $listed['url']);
        $list = $site->admin()->get('/admin.php?module=short_links')->body;
        $this->assertStringContainsString('>' . self::HOST . '/flyer</a>', $list);
        $this->assertStringContainsString('data-address="' . self::HOST . '/flyer"', $list, 'what keeps the column wide enough for the address (image/admin.css)');
        $this->assertStringContainsString('http://' . self::HOST . '/flyer</code>', $list, 'what the copy button hands over');
        $this->assertStringContainsString(self::HOST . '/flyer</code>', $site->admin()->get('/admin.php?module=short_links&edit=' . $listed['id'])->body);
        $this->assertStringContainsString('http://' . self::HOST . '/flyer', $site->admin()->get('/admin.php?module=short_links&action=qr&id=' . $listed['id'])->body);
    }

    public function testTheListNamesTheDomainInForce(): void
    {
        $site = $this->site();
        $line = 'Short addresses use ' . self::HOST . '. Printed addresses and QR codes carry this domain.';
        $list = fn (): string => $site->admin()->get('/admin.php?module=short_links')->body;
        $this->assertStringContainsString($line, $list(), 'shown above the empty list');
        $this->link('flyer', 'page', $this->pageId('aboutus'));
        $page = $list();
        $this->assertStringContainsString($line, $page);
        $this->assertMatchesRegularExpression('~<a href="[^"]*(module=settings&amp;|/settings\?)tab=address">Change the domain</a></p>~', $page);
        $filtered = $site->admin()->get('/admin.php?module=short_links&target=page:' . $site->value('SELECT public_id FROM tl_pages WHERE slug = ?', ['aboutus']))->body;
        $this->assertStringContainsString($line, $filtered, 'also above the links of one content');
        $this->assertStringNotContainsString($line, $site->admin()->get('/admin.php?module=short_links&new=1')->body, 'not on the form');

        $site->exec('INSERT INTO tl_users (username, password, name, admin, last_login_at, confirmed_at) VALUES (?, ?, ?, 1, NOW(), NOW())', ['linkeditor', password_hash($site->password, PASSWORD_DEFAULT), 'Link editor']);
        $site->exec("INSERT INTO tl_user_permissions (user_id, module) SELECT user_id, 'short_links' FROM tl_users WHERE username = 'linkeditor'");
        $editor = $site->client('linkeditor');
        $site->signIn($editor, 'linkeditor');
        $theirs = $editor->get('/admin.php?module=short_links')->body;
        $this->assertStringContainsString($line, $theirs);
        $this->assertStringNotContainsString('Change the domain', $theirs, 'the link is for those who may change settings');

        // no domain, and a stored one that is not in force (the site's own hostname)
        foreach (['', '127.0.0.1'] as $stored) {
            $site->setting('short_link_domain', $stored);
            $this->assertStringNotContainsString('Short addresses use', $list(), "stored '$stored'");
        }
    }

    public function testTheSettingInTheAdministration(): void
    {
        $site = $this->site();
        $site->setting('short_link_domain', '');
        $save = fn (array $fields) => $this->adminPost('/admin.php?module=settings&action=save', ['tab' => 'address'] + $fields, '/admin.php?module=settings&tab=address');
        $form = fn (): string => $site->admin()->get('/admin.php?module=settings&tab=address')->body;
        $this->assertStringContainsString('name="short_link_domain"', $form());

        $save(['short_link_domain' => 'Go.Example.com.:80']);
        $this->assertSame('go.example.com', $site->settingValue('short_link_domain'), 'lower case, no trailing dot, no default port');

        foreach (['https://go.example.com/x' => 'Enter a host name such as go.example.com', 'go example.com' => 'Enter a host name such as go.example.com',
            '[::1]' => 'Enter a host name such as go.example.com', '127.0.0.1:1' => 'The short-link domain must differ from the site address.'] as $value => $reason) {
            $save(['short_link_domain' => $value, 'maintenance_text' => 'Back soon after ' . $value]);
            $this->assertSame('go.example.com', $site->settingValue('short_link_domain'), "$value: the old value stays");
            $this->assertSame('Back soon after ' . $value, $site->settingValue('maintenance_text'), "$value: the other fields are saved");
            $page = $form();
            $this->assertStringContainsString($reason, $page, $value);
            $this->assertStringContainsString('value="' . e($value) . '"', $page, "$value: the typed text stays");
            $this->assertMatchesRegularExpression('~name="short_link_domain"[^>]*aria-invalid="true"~', $page, $value);
        }

        $save(['short_link_domain' => '']);
        $this->assertSame('', $site->settingValue('short_link_domain'), 'empty = off');

        $site->setting('extensions', implode(',', array_diff(\Talea\Core\Extensions::fromValue($site->settingValue('extensions')), ['short_links'])));
        $site->setting('short_link_domain', 'kept.example.com');
        $this->assertStringNotContainsString('name="short_link_domain"', $form());
        $save(['indexing' => '1']);
        $this->assertSame('kept.example.com', $site->settingValue('short_link_domain'), 'the hidden field keeps its value');
    }

    public function testSavingTheTabKeepsAStoredDomainThatIsNoLongerInForce(): void
    {
        $site = $this->site();
        $site->setting('short_link_domain', '127.0.0.1'); // the site's own hostname: stored, but not in force
        $save = fn (array $fields) => $this->adminPost('/admin.php?module=settings&action=save', ['tab' => 'address'] + $fields, '/admin.php?module=settings&tab=address');
        $form = fn (): string => $site->admin()->get('/admin.php?module=settings&tab=address')->body;

        $save(['short_link_domain' => '127.0.0.1', 'maintenance_text' => 'Back soon']);
        $this->assertSame(['127.0.0.1', 'Back soon'], [$site->settingValue('short_link_domain'), $site->settingValue('maintenance_text')]);
        $page = $form();
        $this->assertStringNotContainsString('the short-link domain was not changed', $page);
        $this->assertDoesNotMatchRegularExpression('~name="short_link_domain"[^>]*aria-invalid="true"~', $page);
        $this->assertStringContainsString('The stored short-link domain 127.0.0.1 is not in use', $page, 'the notice stays');

        $save(['short_link_domain' => '127.0.0.1:1']); // another value that is not allowed
        $this->assertSame('127.0.0.1', $site->settingValue('short_link_domain'));
        $this->assertStringContainsString('the short-link domain was not changed', $form());
    }

    public function testOnlyAnAdministratorSetsIt(): void
    {
        $site = $this->site();
        $site->setting('short_link_domain', '');
        $site->exec('INSERT INTO tl_users (username, password, name, admin, last_login_at, confirmed_at) VALUES (?, ?, ?, 1, NOW(), NOW())', ['editor', password_hash($site->password, PASSWORD_DEFAULT), 'Editor']);
        $editor = $site->client('editor');
        $site->signIn($editor, 'editor');
        $editor->post('/admin.php?module=settings&action=save', ['_csrf' => $site->csrf($editor), 'tab' => 'address', 'short_link_domain' => 'go.example.com']);
        $this->assertSame('', $site->settingValue('short_link_domain'));

        $token = 'talea_' . bin2hex(random_bytes(24));
        $site->exec("INSERT INTO tl_api_tokens (user_id, name, token_hash, created_at) SELECT user_id, 'editor', ?, NOW() FROM tl_users WHERE username = 'editor'", [hash('sha256', $token)]);
        $site->mcp('update_settings', ['settings' => ['short_link_domain' => 'go.example.com']], $token);
        $this->assertSame('', $site->settingValue('short_link_domain'));
    }

    public function testTheSettingOverMcp(): void
    {
        $site = $this->site();
        $site->setting('short_link_domain', '');
        $result = $site->mcpResult('update_settings', ['settings' => ['short_link_domain' => 'Go.Example.com']]);
        $this->assertSame(['go.example.com', 'go.example.com', 'go.example.com'], [$result['saved']['short_link_domain'] ?? null, $result['settings']['short_link_domain'] ?? null, $site->settingValue('short_link_domain')]);

        foreach (['https://go.example.com' => 'no http://', '127.0.0.1' => 'must differ from the site address'] as $value => $reason) {
            $result = $site->mcpResult('update_settings', ['settings' => ['short_link_domain' => $value]]);
            $this->assertStringContainsString($reason, (string) ($result['errors']['short_link_domain'] ?? ''), $value);
            $this->assertSame('go.example.com', $site->settingValue('short_link_domain'));
        }

        $drafts = 'talea_' . bin2hex(random_bytes(24));
        $site->exec("INSERT INTO tl_api_tokens (user_id, name, access, token_hash, created_at) SELECT user_id, 'drafts', 'drafts', ?, NOW() FROM tl_users WHERE username = 'admin'", [hash('sha256', $drafts)]);
        $site->mcp('update_settings', ['settings' => ['short_link_domain' => 'phishing.example']], $drafts);
        $this->assertSame('go.example.com', $site->settingValue('short_link_domain'), 'a drafts-only connection cannot set it');

        $site->mcpResult('update_settings', ['settings' => ['short_link_domain' => '']]);
        $this->assertSame('', $site->settingValue('short_link_domain'));
    }
}
