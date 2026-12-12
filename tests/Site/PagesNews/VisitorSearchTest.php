<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;

/** What visitors and search engines get: language pairs, AI crawlers, the toolbar colour of the dark mode. */
#[Group('site')]
final class VisitorSearchTest extends SiteTestCase
{
    private function fresh(string $path): string
    {
        $this->site()->clearPageCache();

        return $this->site()->client('visitor')->get($path)->body;
    }

    private static function hreflang(string $body): array
    {
        preg_match_all('#<link rel="alternate" hreflang="([^"]+)" href="[^"]*?(/[^"/]*(?:/[^"/]*)*)"#', $body, $m);

        return $m[1];
    }

    public function testTranslationsSearchEnginesMayNotIndexAreNotPaired(): void
    {
        $site = $this->site();
        $site->setting('additional_languages', 'cs');
        $site->setting('home_page', '0');
        $about = $site->mcpResult('create_page', ['title' => 'About us here', 'slug' => 'about-test', 'content' => '<p>A</p>', 'visible' => true]);
        $this->assertIsArray($about);
        $site->mcp('create_page', ['title' => 'O nas', 'slug' => 'o-nas', 'language' => 'cs', 'translation_of' => $about['id'], 'content' => '<p>B</p>', 'visible' => true]);
        $body = $this->fresh('/about-test');
        $this->assertSame(['en', 'x-default', 'cs'], self::hreflang($body));
        $this->assertStringNotContainsString('name="tl-versions"', $body);

        foreach (["noindex = TRUE", "noindex = FALSE, password_hash = 'x'"] as $hidden) {
            $site->exec("UPDATE tl_pages SET {$hidden} WHERE slug = 'o-nas'");
            $body = $this->fresh('/about-test');
            $this->assertNotContains('cs', self::hreflang($body), $hidden);
            $this->assertStringContainsString('/cs/o-nas', $body, 'the switcher still leads there');
            $this->assertStringContainsString('name="tl-versions"', $body, 'and a first visit is still sent there');
            $this->assertStringContainsString('image/language.js', $body);
            $this->assertSame([], self::hreflang($this->fresh('/cs/o-nas')), 'a page that is not in the set names no pair');
        }
    }

    #[Depends('testTranslationsSearchEnginesMayNotIndexAreNotPaired')]
    public function testTheNewsListsOfTheVersionsAreAPair(): void
    {
        $site = $this->site();
        $body = $this->fresh('/news');
        $this->assertStringNotContainsString('hreflang="cs"', implode('', array_filter(explode("\n", $body), fn (string $l): bool => str_contains($l, 'rel="alternate"'))), 'no Czech news yet');
        $this->assertStringNotContainsString('image/language.js', $body, 'nowhere to send a visitor, no script');

        $site->mcp('create_category', ['name' => 'Novinky']);
        $site->mcp('create_news', ['title' => 'Prvni', 'category' => 'Novinky', 'content' => '<p>x</p>', 'publish' => true]);
        $site->exec("UPDATE tl_news SET language = 'cs' WHERE slug = 'prvni'");
        $body = $this->fresh('/news');
        $this->assertContains('cs', self::hreflang($body));
        $this->assertMatchesRegularExpression('#hreflang="cs" href="[^"]*/cs/news"#', $body);
        $this->assertMatchesRegularExpression('#href="[^"]*/cs/news" hreflang="cs"#', $body, 'the switcher leads to the other list, not to the home page');
        $this->assertContains('en', self::hreflang($this->fresh('/cs/news')));
        $this->assertSame([], self::hreflang($this->fresh('/news?page=2')), 'a further page has no counterpart');
    }

    #[Depends('testTheNewsListsOfTheVersionsAreAPair')]
    public function testAiCrawlersAndTheToolbarColour(): void
    {
        $site = $this->site();
        $site->setting('indexing', '1');
        $site->setting('ai_crawlers', 'search_only');
        $robots = $this->fresh('/robots.txt');
        $this->assertStringContainsString("User-agent: GPTBot\n", $robots);
        $this->assertStringNotContainsString('OAI-SearchBot', $robots);
        $site->setting('ai_crawlers', 'block');
        $this->assertStringContainsString('OAI-SearchBot', $this->fresh('/robots.txt'));
        $this->assertStringContainsString('search_only', (string) json_encode($site->mcpResult('update_settings', ['settings' => ['ai_crawlers' => 'search_only']])));
        $this->assertSame('search_only', $site->settingValue('ai_crawlers'));

        $site->setting('dark_mode', 'off');
        $this->assertSame(1, substr_count($this->fresh('/'), 'name="theme-color"'));
        $site->setting('dark_mode', 'auto');
        $site->setting('theme_switcher', '0');
        $body = $this->fresh('/');
        $this->assertSame(1, preg_match('#content="(\#[0-9a-f]{6})" media="\(prefers-color-scheme: dark\)"#', $body, $m));
        $dark = $m[1];
        $this->assertSame(1, preg_match('~content="(?!' . $dark . ')#[0-9a-f]{6}" media="\(prefers-color-scheme: light\)"~', $body), 'the light scheme keeps the light background');
        $site->setting('theme_switcher', '1');
        $body = $this->fresh('/');
        $this->assertSame(2, substr_count($body, 'name="theme-color"'), 'once each, before the head script');
        $this->assertStringContainsString('data-theme-colors="', $body);
        $this->assertLessThan(strpos($body, "localStorage.getItem('tl-theme')"), strpos($body, 'name="theme-color"'));
        $site->setting('dark_mode', 'dark');
        $site->setting('theme_switcher', '0');
        $this->assertStringContainsString('name="theme-color" content="' . $dark . '">', $this->fresh('/'));
        $this->assertStringContainsString('"theme_color": "' . $dark . '"', $this->fresh('/manifest.webmanifest'));
    }
}
