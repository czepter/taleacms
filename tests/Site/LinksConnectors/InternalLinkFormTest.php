<?php

declare(strict_types=1);

namespace Talea\Tests\Site\LinksConnectors;

use PHPUnit\Framework\Attributes\Group;

/** The url_slash setting reaches every internal link the site serves, wherever it was written, and a redirect needs one step. */
#[Group('site')]
final class InternalLinkFormTest extends \Talea\Tests\Site\Support\SiteTestCase
{
    /** @param list<array<string, mixed>>|null $elements published through the builder's own validator (MCP save_build) */
    private function page(string $slug, string $text, ?array $elements = null): void
    {
        $site = $this->site();
        $site->exec('INSERT INTO tl_pages (slug, title, text, visible) VALUES (?, ?, ?, 1)', [$slug, ucfirst($slug), $text]);
        if ($elements !== null) {
            $id = $site->publicId('pages', (int) $site->value('SELECT page_id FROM tl_pages WHERE slug = ?', [$slug]));
            $site->mcpResult('save_build', ['id' => $id, 'publish' => true, 'build' => ['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'children' => $elements]]]]);
        }
    }

    /** @return list<string> the href values of the page's anchors in the body */
    private function hrefs(string $path): array
    {
        $this->site()->clearPageCache();
        $response = $this->site()->client('visitor')->get($path);
        $this->assertSame(200, $response->status, $path);
        preg_match_all('#<a\b[^>]*?\shref="([^"]*)"#', $response->body, $m);

        return $m[1];
    }

    public function testEveryInternalLinkFollowsTheSetting(): void
    {
        $site = $this->site();
        $this->page('target', 'Target.');
        $this->page('hub', '<p><a href="/target">a</a> <a href="/target.html#x">b</a> <a href="/target/?a=1&amp;b=2">c</a> <a href="' . $site->base . '/target">own</a> <a href="/media/doc.pdf">file</a> <a href="https://elsewhere.example/target">ext</a> <a href="mailto:a@b.cz">mail</a> <a href="#top">top</a></p>');
        $this->page('hub-build', '', [
            ['id' => 'btn1', 'type' => 'button', 'content' => ['text' => 'Go', 'link' => '/target']],
            ['id' => 'btn2', 'type' => 'button', 'content' => ['text' => 'Go', 'link' => '/target/#cast']],
        ]);
        $ending = ['slash' => '/', 'none' => '', 'html' => '.html'];
        $plain = ['slash' => '/target/', 'none' => '/target', 'html' => '/target.html'];
        foreach (['slash' => ['/target/', '/target/#x', '/target/?a=1&amp;b=2', '/target/#cast'], 'none' => ['/target', '/target#x', '/target?a=1&amp;b=2', '/target#cast'], 'html' => ['/target.html', '/target.html#x', '/target.html?a=1&amp;b=2', '/target.html#cast']] as $mode => $expected) {
            $site->setting('url_slash', $mode);
            $links = $this->hrefs('/hub' . $ending[$mode]);
            $built = $this->hrefs('/hub-build' . $ending[$mode]);
            foreach ([$expected[0], $expected[3]] as $href) {
                $this->assertContains($href, $built, $mode . ': a builder element: ' . $href . ' in ' . implode(' | ', $built));
            }
            foreach (array_slice($expected, 0, 3) as $href) {
                $this->assertContains($href, $links, $mode . ': rich text: ' . $href . ' in ' . implode(' | ', $links));
            }
            $this->assertContains($site->base . $plain[$mode], $links, $mode . ': an address on the site\'s own origin keeps its origin');
            $this->assertSame([], array_values(array_diff(array_filter($links, fn (string $h): bool => preg_match('#^/target[/.?\#]?#', $h) === 1), $expected)), $mode . ': no link keeps another form');
            $this->assertContains('/media/doc.pdf', $links, 'a file stays');
            $this->assertContains('https://elsewhere.example/target', $links, 'an external address stays');
            $this->assertContains('mailto:a@b.cz', $links, 'mail stays');
            $this->assertContains('#top', $links, 'an anchor stays');
        }
    }

    public function testARedirectNeedsOneStep(): void
    {
        $site = $this->site();
        $this->page('landing', 'Landing.');
        foreach ([['old-a', 'landing'], ['old-b', '/landing/'], ['old-c', 'landing.html?x=1'], ['old-d', $site->base . '/landing/']] as [$from, $to]) {
            $site->exec('INSERT INTO tl_redirects (public_id, from_path, to_path, match_type, type, active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [bin2hex(random_bytes(16)), $from, $to, 'exact', 301, 1, date('Y-m-d H:i:s')]);
        }
        $visitor = $site->client('visitor');
        foreach (['none' => ['/landing', '/landing', '/landing?x=1', '/landing'], 'slash' => ['/landing/', '/landing/', '/landing/?x=1', '/landing/'], 'html' => ['/landing.html', '/landing.html', '/landing.html?x=1', '/landing.html']] as $mode => $expected) {
            $site->setting('url_slash', $mode);
            $site->clearPageCache();
            foreach (['old-a', 'old-b', 'old-c', 'old-d'] as $i => $from) {
                $first = $visitor->get('/' . $from);
                $this->assertSame([301, $site->base . $expected[$i]], [$first->status, $first->redirect], $mode . ' ' . $from);
                $this->assertSame(200, $visitor->get(substr($first->redirect, strlen($site->base)))->status, $mode . ' ' . $from . ': the landing answers without another redirect');
            }
        }
    }
}
