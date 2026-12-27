<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Front;

use PHPUnit\Framework\TestCase;
use Talea\Core\Routes;

final class RoutesTest extends TestCase
{
    public function testRoutes(): void
    {
        $this->assertSame(['news/category/akce', 'news/tag/x', 'search?q=a', 'news/category/akce', 'news-akce', 'news'], [Routes::publicPath('news/category/akce', null), Routes::publicPath('news/tag/x', null), Routes::publicPath('search?q=a', null),
            Routes::publicPath('news/category/akce', null), Routes::publicPath('news-akce', null), Routes::publicPath('news', null)], 'Routes: system addresses are the same in every language');
        $this->assertSame([['/news/tag/x', '/news/tag/x'], ['/news/x', '/news/x'], ['/news', '/news'], ['/about-us', '/about-us']], [Routes::internalPath('/news/tag/x', null), Routes::internalPath('/news/x', null), Routes::internalPath('/news', null), Routes::internalPath('/about-us', null)], 'Routes: request path to the internal and canonical form');
        $this->assertSame(['/o-nas?a=1', null, '/o-nas/?a=1', null, '/o-nas.html', '/o-nas.html', null, '/o-nas', '/o-nas/', null, null, null, null, null, null], [Routes::slashRedirect('/o-nas', '/o-nas/?a=1', 'none'), Routes::slashRedirect('/o-nas', '/o-nas', 'none'), Routes::slashRedirect('/o-nas', '/o-nas?a=1', 'slash'), Routes::slashRedirect('/o-nas', '/en/o-nas/', 'slash'),
            Routes::slashRedirect('/o-nas', '/o-nas', 'html'), Routes::slashRedirect('/o-nas', '/o-nas/', 'html'), Routes::slashRedirect('/o-nas.html', '/o-nas.html', 'html'), Routes::slashRedirect('/o-nas.html', '/o-nas.html', 'none'), Routes::slashRedirect('/o-nas.html', '/o-nas.html', 'slash'),
            Routes::slashRedirect('/', '/', 'slash'), Routes::slashRedirect('/rss.xml', '/rss.xml', 'slash'), Routes::slashRedirect('/api/x', '/api/x', 'slash'), Routes::slashRedirect('/mcp', '/mcp', 'slash'), Routes::slashRedirect('/form', '/form', 'slash'),
            Routes::slashRedirect('/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource', 'slash')], 'Routes: address shape by the url_slash setting');
        Routes::setNewsSlug('blog');
        $this->assertSame(['blog', 'blog/category/akce', 'blog/category/akce', 'blog/x.md', 'search', 'about-us'], [Routes::publicPath('news', null), Routes::publicPath('news/category/akce', null), Routes::publicPath('news/category/akce', null),
            Routes::publicPath('news/x.md', null), Routes::publicPath('search', null), Routes::publicPath('about-us', null)], 'Routes: the custom news address applies in every language');
        $this->assertSame([['/news/x', '/blog/x'], ['/news/category/x', '/blog/category/x'], ['/news/x', '/blog/x'], ['/news', '/blog'], ['/blogger', '/blogger']], [Routes::internalPath('/blog/x', null), Routes::internalPath('/blog/category/x', null), Routes::internalPath('/news/x', null), Routes::internalPath('/news', null), Routes::internalPath('/blogger', null)], 'Routes: the custom news address – request and redirect from the plain form');
        $this->assertSame([true, false, false], [Routes::isNewsSlug('blog', null), Routes::isNewsSlug('o-nas', null), Routes::isNewsSlug('', null)], 'Routes: a custom news address collides with a page');
        $this->assertSame(['This URL is used by the system, choose another one.', 'This URL is used by the system, choose another one.', 'This URL is used by the system, choose another one.', 'This URL is used by the system, choose another one.', null, null, null], [Routes::systemSlugError('mcp'), Routes::systemSlugError('en'), Routes::systemSlugError('Blog'), Routes::systemSlugError('a/b'), Routes::systemSlugError('blog'), Routes::systemSlugError('news'), Routes::systemSlugError('')], 'Routes: the news address must not be a system path or have a bad shape');
        Routes::setNewsSlug(null);
    }

    public function testSetNewsSlugValidatesAndCoercesInvalidValues(): void
    {
        try {
            $reserved = new \ReflectionProperty(\Talea\Front\Kernel::class, 'reservedSlugs');
            $reserved->setValue(null, null);

            // Empty string is valid and must not compile the full route table
            Routes::setNewsSlug('');
            $this->assertSame('', Routes::newsSlug(null));
            $this->assertNull($reserved->getValue(), 'empty news_slug does not build Kernel::reservedSlugs()');

            // System or malformed slugs cannot hijack /mcp or /api
            foreach (['/mcp', 'mcp', 'api', 'en', 'Blog', 'a/b'] as $bad) {
                Routes::setNewsSlug($bad);
                $this->assertSame('', Routes::newsSlug(null), 'invalid news_slug rejected: ' . $bad);
                $this->assertSame(['/mcp', '/mcp'], Routes::internalPath('/mcp', null));
            }

            Routes::setNewsSlug('journal');
            $this->assertSame('journal', Routes::newsSlug(null));
        } finally {
            Routes::setNewsSlug(null);
        }
    }

    public function testNormalizeLink(): void
    {
        $origin = 'https://example.com';
        $n = fn (string $href, string $mode, string $base = '', array $languages = []): string => Routes::normalizeLink($href, $mode, $origin, $base, $languages);

        // every form comes out in the form of the setting; the query and the fragment stay behind the path
        $this->assertSame(['/seite/', '/seite/', '/seite/?a=1#x', '/seite/#x'], [$n('/seite', 'slash'), $n('/seite.html', 'slash'), $n('/seite?a=1#x', 'slash'), $n('/seite/#x', 'slash')]);
        $this->assertSame(['/seite', '/seite', '/seite?a=1&amp;b=2', '/a/b'], [$n('/seite/', 'none'), $n('/seite.html', 'none'), $n('/seite/?a=1&amp;b=2', 'none'), $n('/a/b/', 'none')]);
        $this->assertSame(['/seite.html', '/seite.html', '/a/b.html#top'], [$n('/seite', 'html'), $n('/seite/', 'html'), $n('/a/b/#top', 'html')]);
        // an address on the site's own origin keeps its origin; another host is external
        $this->assertSame(['https://example.com/seite/', 'HTTPS://EXAMPLE.COM/seite/', 'https://example.org/seite', 'https://example.com.evil.test/seite', 'https://example.com'], [$n('https://example.com/seite', 'slash'), $n('HTTPS://EXAMPLE.COM/seite', 'slash'), $n('https://example.org/seite', 'slash'), $n('https://example.com.evil.test/seite', 'slash'), $n('https://example.com', 'slash')]);
        // what is not a page stays: files, media, anchors, mail, the home page, protocol-relative and relative addresses, system and admin addresses
        foreach (['/', '/#top', '/?a=1', '#top', 'mailto:a@b.cz', 'tel:+4912', '/media/photo', '/media/photo.jpg', '/files/menu.pdf', '/news/x.md', '/rss.xml', '//cdn.example.org/x', 'seite', '?page=2', '/api/x', '/mcp', '/form', '/_view', '/admin/news', '/image/logo.svg', '/storage/x', '/seite//', ''] as $keep) {
            $this->assertSame($keep, $n($keep, 'slash'), $keep);
            $this->assertSame($keep, $n($keep, 'none'), $keep);
        }
        // a language version: its home page is /de/ in every form, the pages below it follow the setting
        $this->assertSame(['/de/', '/de', '/de/kontakt/', '/de/kontakt', '/fr/kontakt', '/en/'], [$n('/de/', 'slash', '', ['de']), $n('/de', 'none', '', ['de']), $n('/de/kontakt', 'slash', '', ['de']), $n('/de/kontakt/', 'none', '', ['de']), $n('/fr/kontakt/', 'none', '', ['de']), $n('/en/', 'none', '', ['de', 'en'])]);
        $this->assertSame('/de/_course/x', $n('/de/_course/x', 'slash', '', ['de']));
        // a site in a folder: only links into the folder are the site's
        $this->assertSame(['/site/seite/', '/other/seite', '/site/', '/site/de/kontakt/'], [$n('/site/seite', 'slash', '/site'), $n('/other/seite', 'slash', '/site'), $n('/site/', 'slash', '/site'), $n('/site/de/kontakt', 'slash', '/site', ['de'])]);
        // idempotent
        foreach (['none', 'slash', 'html'] as $mode) {
            $once = $n('/a/b/?x=1#y', $mode);
            $this->assertSame($once, $n($once, $mode));
        }
    }
}
