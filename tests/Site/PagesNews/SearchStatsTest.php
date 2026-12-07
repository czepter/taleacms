<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * What visitors search for: the terms only, counted like the other statistics (no cookies, no signed-in people, no crawlers, no addresses),
 * shown in Statistics and get_stats, kept 400 days.
 */
#[Group('site')]
final class SearchStatsTest extends SiteTestCase
{
    private function search(string $query, string $name = 'stats-visitor', string $userAgent = 'Mozilla/5.0 test', string $extra = ''): void
    {
        $this->site()->client($name)->get('/search?q=' . rawurlencode($query) . $extra, [], $userAgent);
    }

    /** @return array<string, string> term => "searches/empty" */
    private function counted(): array
    {
        $rows = [];
        foreach ($this->site()->rows('SELECT term, searches, empty_searches FROM tl_stats_searches ORDER BY term') as $r) {
            $rows[(string) $r['term']] = $r['searches'] . '/' . $r['empty_searches'];
        }
        ksort($rows);

        return $rows;
    }

    public function testTermsAreCountedWithTheirEmptyResults(): void
    {
        $site = $this->site();
        $site->mcp('create_page', ['title' => 'Quokka facts', 'slug' => 'quokka-facts', 'content' => '<p>Small marsupials.</p>', 'visible' => true]);
        $this->search('Quokka');
        $this->search('quokka', 'second');
        $this->search('Unicorn Straße');
        $this->assertSame(['quokka' => '2/0', 'unicorn strasse' => '1/1'], $this->counted(), 'the term as the index folds it, and how often it found nothing');
        $this->search('quokka', 'third', 'Mozilla/5.0 test', '&page=2');
        $this->assertSame('2/0', $this->counted()['quokka'], 'the next page of a search is the same search');
    }

    public function testWhatIsNotCounted(): void
    {
        $site = $this->site();
        $before = $this->counted();
        $this->search('crawled term', 'bot', 'Googlebot/2.1 (+http://www.google.com/bot.html)');
        $this->search('ordinary term', 'ordinary', 'Mozilla/5.0 test');
        $site->client('prefetch')->get('/search?q=' . rawurlencode('advance term'), ['Sec-Purpose: prefetch']);
        $this->search('someone@example.com', 'mail');
        $this->search('https://example.org/page', 'url');
        $this->search('call 0151 2345 6789', 'phone');
        $this->search('ab', 'short');
        $site->admin()->get('/search?q=' . rawurlencode('signed in term'));
        $after = $this->counted();
        $expected = $before + ['ordinary term' => '1/1'];
        ksort($expected);
        $this->assertSame($expected, $after, 'crawlers, advance requests, addresses, numbers, too short queries and signed-in people are not counted; an ordinary browser is');
    }

    public function testASearchFromTheSearchFormOfARealBrowserIsCounted(): void
    {
        $site = $this->site();
        $site->client('browser')->get('/search?q=' . rawurlencode('browser form'), ['Sec-Fetch-Dest: document', 'Sec-Fetch-Mode: navigate', 'Sec-Fetch-Site: same-origin']);
        $site->client('bookmark')->get('/search?q=' . rawurlencode('browser bookmark'), ['Sec-Fetch-Dest: document', 'Sec-Fetch-Site: none']);
        $site->client('prefetching')->get('/search?q=' . rawurlencode('browser prefetch'), ['Sec-Fetch-Dest: document', 'Sec-Fetch-Site: same-origin', 'Sec-Purpose: prefetch']);
        $counted = $this->counted();
        $this->assertSame('1/1', $counted['browser form'] ?? null, 'what every browser sends when the search form is submitted');
        $this->assertSame('1/1', $counted['browser bookmark'] ?? null);
        $this->assertArrayNotHasKey('browser prefetch', $counted, 'a prefetch is not a person searching');
    }

    public function testNoStatisticsNoCounting(): void
    {
        $site = $this->site();
        $site->setting('extensions', '-');
        $before = $this->counted();
        $this->search('while statistics are off');
        $this->assertSame($before, $this->counted());
        $site->setting('extensions', '');
    }

    public function testStatisticsAndClaudeShowTheTerms(): void
    {
        $site = $this->site();
        $body = $site->admin()->get('/admin.php?module=stats')->body;
        $this->assertStringContainsString('Searched on the site', $body);
        $this->assertStringContainsString('unicorn strasse', $body, 'a term that found nothing');
        $this->assertStringContainsString('Searched on the site without a result', $body);
        $report = $site->mcpResult('get_stats', ['days' => 7]);
        $this->assertSame('quokka', $report['site_searches']['terms'][0]['term'] ?? null, 'the most searched term first');
        $this->assertSame(2, $report['site_searches']['terms'][0]['searches'] ?? null);
        $this->assertContains('unicorn strasse', array_column($report['site_searches']['empty'], 'term'));
        $this->assertNotContains('quokka', array_column($report['site_searches']['empty'], 'term'), 'a term that found something is not in the list of those that did not');
        $this->assertContains('site_searches', $report['untrusted'] ?? [], 'what visitors typed is marked as untrusted text');
    }

    public function testTheDailyJobRemovesWhatIsOlderThan400Days(): void
    {
        $site = $this->site();
        $site->exec('INSERT INTO tl_stats_searches (day, term, searches, empty_searches) VALUES (?, ?, 3, 1)', [date('Y-m-d', strtotime('-401 days')), 'ancient']);
        $site->exec('INSERT INTO tl_stats_searches (day, term, searches, empty_searches) VALUES (?, ?, 3, 1)', [date('Y-m-d', strtotime('-399 days')), 'recent']);
        $site->exec("UPDATE tl_jobs SET last_run = '2000-01-01 00:00:00' WHERE name = 'cleanup'");
        $site->runTasks();
        $this->assertSame('recent', (string) $site->value("SELECT term FROM tl_stats_searches WHERE term IN ('ancient', 'recent')"), 'the older rows are deleted, nothing else');
    }
}
