<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Import;

use PHPUnit\Framework\TestCase;

final class WebsiteImportTest extends TestCase
{
    /** 2.6: import from a website */
    public function testImportFromAWebsite(): void
    {
        $this->assertSame([[['https://a.cz/', 'https://a.cz/o-nas'], []], [[], ['https://a.cz/page-sitemap.xml']], [[], []], [[], []]], [
            \Talea\Core\WebImport::sitemap('<?xml version="1.0"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><url><loc>https://a.cz/</loc></url><url><loc> https://a.cz/o-nas </loc></url></urlset>'),
            \Talea\Core\WebImport::sitemap('<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://a.cz/page-sitemap.xml</loc></sitemap></sitemapindex>'),
            \Talea\Core\WebImport::sitemap('<html>not a sitemap'), \Talea\Core\WebImport::sitemap('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><urlset><url><loc>&e;</loc></url></urlset>'),
        ], '2.6 WebImport::sitemap: pages and nested sitemaps'); // an external entity is never loaded
        $this->assertSame(['https://a.cz/o-nas/?id=5', '', 'https://a.cz/dir/b/c', 'https://cdn.a.cz/x.jpg', ['https://a.cz/x']], [
            \Talea\Core\WebImport::normalize('HTTPS://A.cz/o-nas/index.html?utm_source=x&id=5#top'), \Talea\Core\WebImport::normalize('ftp://a.cz/x'),
            \Talea\Core\WebImport::absolute('b/c', 'https://a.cz/dir/page'), \Talea\Core\WebImport::absolute('//cdn.a.cz/x.jpg', 'https://a.cz/'),
            \Talea\Core\WebImport::links('<a href="/x">1</a><a href="mailto:a@a.cz">2</a><a href="javascript:alert(1)">3</a><a href="#top">4</a>', 'https://a.cz/'),
        ], '2.6 WebImport: addresses – normalized, absolute, links without mail and scripts');
        $emoji = 'https://A.cz/party-' . "\u{1F389}" . '/?utm_source=x';
        $this->assertSame(['https://a.cz/party-%F0%9F%8E%89/', 'https://a.cz/party-%F0%9F%8E%89/', 'party-' . "\u{1F389}"], [
            \Talea\Core\WebImport::normalize($emoji), \Talea\Core\WebImport::normalize('https://a.cz/party-%F0%9F%8E%89/'), \Talea\Core\WebImport::path(\Talea\Core\WebImport::normalize($emoji)),
        ], 'WebImport: an emoji address is percent-encoded before parse_url(), one address however it is written, and its path (for the redirect) comes back whole');
        $webPage = \Talea\Core\WebImport::extract('<html><head><title>About us | Acme</title><meta name="description" content="Who we are"></head><body>'
            . '<header><nav><a href="/">Home</a></nav></header><main><h1>About us</h1><p>We build oak furniture since 1990, for homes and offices across the region. ' . str_repeat('More text. ', 10) . '</p>'
            . '<img data-src="/img/team.jpg" src="data:image/gif;base64,x" alt="Our team"><p><a href="https://www.a.cz/contact/">Contact</a> <a href="https://other.cz/">Partner</a></p>'
            . '<div class="cookie-banner">We use cookies</div><script>alert(1)</script><form><input name="q"></form></main><footer>© Acme</footer></body></html>', 'https://www.a.cz/about-us/');
        $this->assertSame(['About us', 'Who we are', true, false, false, false, false, false, false, true, true, true, false], [
            $webPage['title'], $webPage['description'], str_contains($webPage['content'], 'oak furniture'), str_contains($webPage['content'], 'Home'), str_contains($webPage['content'], '©'),
            str_contains($webPage['content'], 'cookies'), str_contains($webPage['content'], 'alert'), str_contains($webPage['content'], '<form'), str_contains($webPage['content'], '<h1'),
            str_contains($webPage['content'], 'src="https://www.a.cz/img/team.jpg"'), str_contains($webPage['content'], 'href="/contact"'), str_contains($webPage['content'], 'href="https://other.cz/"'), $webPage['article'],
        ], '2.6 WebImport::extract: the main content without the header, footer, cookie bar, script and form');
        $seoPage = \Talea\Core\WebImport::extract('<html><head><title>About us | Acme</title><meta property="og:image" content="/og.png"></head><body><main><h1>About us</h1><p>' . str_repeat('Long enough text. ', 8) . '</p></main></body></html>', 'https://www.a.cz/about-us/');
        $this->assertSame(['form'], array_column($webPage['widgets'], 'kind'), '#339 WebImport::extract: the form is a widget (a marker in the content), not lost');
        $this->assertStringContainsString('<talea-widget title="0"></talea-widget>', $webPage['content']);
        $this->assertSame(['About us | Acme', 'https://www.a.cz/og.png'], [$seoPage['seo_title'], $seoPage['share_image']], '#339 WebImport::extract: the full <title> and the share image');
        $this->assertSame(['https://a.cz/files/price-list.pdf', 'https://www.a.cz/a.docx'], \Talea\Core\WebImportFiles::documentLinks(
            '<a href="/files/price-list.pdf">a</a><a href="https://www.a.cz/a.docx">b</a><a href="https://cdn.other.example/b.pdf">c</a><a href="/page.html">d</a><a href="mailto:x@a.cz">e</a><a href="/files/pic.zip">f</a>', 'https://a.cz'), '#339 documents the old site itself links to');
        $webArticle = \Talea\Core\WebImport::extract('<html><head><title>New workshop</title><meta property="article:published_time" content="2025-03-04T10:00:00+01:00"></head><body><article><p>' . str_repeat('We opened a new workshop. ', 6) . '</p></article></body></html>', 'https://a.cz/2025/03/new-workshop');
        $this->assertSame(['New workshop', '2025-03-04', true], [$webArticle['title'], substr($webArticle['date'], 0, 10), $webArticle['article']], '2.6 WebImport::extract: an article with its date, the title from <title> without the site name');
        $this->assertSame([true, false, false], [(new \Talea\Core\ImageDownloader('https://a.cz', true))->isAllowedUrl('https://cdn.wix.example/x.jpg'),
            (new \Talea\Core\ImageDownloader('https://a.cz'))->isAllowedUrl('https://cdn.wix.example/x.jpg'), (new \Talea\Core\ImageDownloader('https://a.cz', true))->isAllowedUrl('https://user:pw@cdn.example/x.jpg')], '2.6 ImageDownloader: images from any public host only when the import allows it');
    }

    /** @return array{string, string} the address of the first image: from ImageSource::of() and from extract() */
    private static function image(string $attributes, string $base = 'https://cms.example.de/page'): array
    {
        $html = '<img ' . $attributes . '>';
        $doc = \Dom\HTMLDocument::createFromString('<body>' . $html . '</body>', LIBXML_NOERROR);
        $page = \Talea\Core\WebImport::extract('<html><head><title>T</title></head><body><main><h1>T</h1><p>' . str_repeat('Long enough text. ', 8) . '</p>' . $html . '</main></body></html>', $base);
        preg_match('/src="([^"]*)"/', $page['content'], $found);

        return [\Talea\Core\ImageSource::of($doc->querySelector('img'), $base), $found[1] ?? ''];
    }

    public function testAnImageTakesTheWidestCopyOfItsSrcset(): void
    {
        $strapi = '<img src="https://cms.example.de/uploads/large_Photo_1255.webp" srcset="https://cms.example.de/uploads/xsmall_Photo.webp 150w, https://cms.example.de/uploads/small_Photo.webp 480w, '
            . 'https://cms.example.de/uploads/medium_Photo.webp 768w, https://cms.example.de/uploads/large_Photo.webp 1200w, https://cms.example.de/uploads/xlarge_Photo.webp 1920w, https://cms.example.de/uploads/Photo.webp 2400w">';
        $page = \Talea\Core\WebImport::extract('<html><head><title>T</title></head><body><main><h1>T</h1><p>' . str_repeat('Long enough text. ', 8) . '</p>' . $strapi . '</main></body></html>', 'https://cms.example.de/');
        $this->assertStringContainsString('src="https://cms.example.de/uploads/Photo.webp"', $page['content'], 'the Strapi example: the original, not the 1000 px rendition');
        $this->assertStringNotContainsString('srcset', $page['content']);

        $this->assertSame(['https://a.cz/big.jpg', 'https://a.cz/big.jpg'], self::image('src="/small.jpg" srcset="/small.jpg 300w, /big.jpg 1600w, /mid.jpg 800w"', 'https://a.cz/'), 'the order of the entries does not matter');
        $this->assertSame(['https://a.cz/x3.jpg', 'https://a.cz/x3.jpg'], self::image('src="/x1.jpg" srcset="/x1.jpg 1x, /x3.jpg 3x, /x2.jpg 2x"', 'https://a.cz/'), 'densities');
        $this->assertSame('https://a.cz/two.jpg', self::image('src="/x1.jpg" srcset="/x1.jpg, /two.jpg 2x"', 'https://a.cz/')[0], 'no descriptor counts as 1x');
        $this->assertSame('https://a.cz/w.jpg', self::image('srcset="/x.jpg 4x, /w.jpg 100w"', 'https://a.cz/')[0], 'a width list wins over densities');
        $this->assertSame('https://cdn.a.cz/w_2000,h_1000/p.jpg', self::image('src="https://cdn.a.cz/w_100,h_100/p.jpg" srcset="https://cdn.a.cz/w_100,h_100/p.jpg 100w, https://cdn.a.cz/w_2000,h_1000/p.jpg 2000w"', 'https://cdn.a.cz/')[0], 'commas inside an address');
        $this->assertSame('https://a.cz/b.jpg', self::image('srcset="/a.jpg 100w,/b.jpg 200w"', 'https://a.cz/')[0], 'no space after the comma');
    }

    public function testAnImageKeepsItsSrcWhenTheBiggerCopyIsFarAway(): void
    {
        $this->assertSame('https://a.cz/small.jpg', self::image('src="/small.jpg" srcset="https://cdn.other.com/big.jpg 2000w"', 'https://a.cz/')[0], 'another site cannot be fetched: the src stays');
        $this->assertSame('https://a.cz/big.jpg', self::image('src="https://www.a.cz/small.jpg" srcset="/big.jpg 2000w"', 'https://a.cz/')[0], 'www. is the same site');
        $this->assertSame('https://cdn.other.com/big.jpg', self::image('srcset="https://cdn.other.com/big.jpg 2000w"', 'https://a.cz/')[0], 'without a src the srcset is all there is');
    }

    public function testALazyImageAndAPlainImage(): void
    {
        $this->assertSame(['https://a.cz/big.jpg', 'https://a.cz/big.jpg'], self::image('src="data:image/gif;base64,R0lG" data-srcset="/small.jpg 400w, /big.jpg 1400w"', 'https://a.cz/'), 'lazy: data-srcset only');
        $this->assertSame('https://a.cz/big.jpg', self::image('src="data:image/gif;base64,R0lG" srcset="/small.jpg 400w, /big.jpg 1400w"', 'https://a.cz/')[0], 'a placeholder src');
        $this->assertSame(['https://a.cz/real.jpg', 'https://a.cz/real.jpg'], self::image('data-src="/real.jpg" src="data:image/gif;base64,R0lG"', 'https://a.cz/'), 'data-src wins over the placeholder');
        $this->assertSame(['https://a.cz/dir/p.jpg', 'https://a.cz/dir/p.jpg'], self::image('src="p.jpg"', 'https://a.cz/dir/'), 'a plain image is made absolute');
        $this->assertSame(['', ''], self::image('src="data:image/gif;base64,R0lG" srcset="data:image/gif;base64,AAAA 100w"', 'https://a.cz/'), 'nothing usable: the image is dropped');
    }
}
