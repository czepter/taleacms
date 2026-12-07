<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\App;
use Talea\Core\Request;
use Talea\Core\SearchStats;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Which requests the search statistics count (Core\SearchStats::record): a browser that submits the search form sends Sec-Fetch-Dest: document and
 * Sec-Fetch-Site: same-origin (or none, or cross-site for a link) and is counted; a prefetch or a prerender is not; one visitor stores a limited number of terms a day.
 */
#[CoversClass(SearchStats::class)]
final class SearchStatsRecordTest extends DatabaseTestCase
{
    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 test';
        $_SERVER['REMOTE_ADDR'] = '2001:db8::' . dechex(random_int(1, 0xFFFFFFF)); // a visitor of its own: the daily tally is kept in files
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        parent::tearDown();
    }

    private function app(): App
    {
        $app = new App($this->dbConfig(), Request::fromGlobals());
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());

        return $app;
    }

    private function counted(string $term): int
    {
        return (int) $this->db()->value('SELECT COALESCE(SUM(searches), 0) FROM {stats_searches} WHERE term = ?', [$term]);
    }

    /** @param array<string, string> $headers server variables of the request */
    private function search(string $term, array $headers = []): void
    {
        $_SERVER = array_merge($this->server, $_SERVER, $headers);
        SearchStats::record($this->app(), $term, 1);
    }

    public function testASearchFromTheFormOfABrowserIsCounted(): void
    {
        $this->search('plain request');
        $this->assertSame(1, $this->counted('plain request'), 'a client without the fetch headers');
        $this->search('own form', ['HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_SEC_FETCH_MODE' => 'navigate']);
        $this->assertSame(1, $this->counted('own form'), 'what every browser sends when the search form of the site is submitted');
        $this->search('typed address', ['HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_SEC_FETCH_SITE' => 'none']);
        $this->assertSame(1, $this->counted('typed address'), 'a bookmark or a typed address');
        $this->search('from a link', ['HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);
        $this->assertSame(1, $this->counted('from a link'), 'a link from another site');
    }

    public function testAnAdvanceRequestIsNotCounted(): void
    {
        $this->search('prefetched', ['HTTP_SEC_PURPOSE' => 'prefetch', 'HTTP_SEC_FETCH_DEST' => 'document', 'HTTP_SEC_FETCH_SITE' => 'same-origin']);
        $this->search('prerendered', ['HTTP_SEC_PURPOSE' => 'prefetch;prerender']);
        $this->search('old header', ['HTTP_PURPOSE' => 'prefetch']);
        $this->search('previewed', ['HTTP_X_PURPOSE' => 'preview']);
        $this->assertSame(0, $this->counted('prefetched') + $this->counted('prerendered') + $this->counted('old header') + $this->counted('previewed'));
    }

    public function testOneVisitorStoresAtMostTheDailyCapOfSearches(): void
    {
        for ($i = 1; $i <= SearchStats::DAILY_CAP + 5; $i++) {
            $this->search('junk term ' . $i);
        }
        $this->assertSame(SearchStats::DAILY_CAP, (int) $this->db()->value("SELECT COUNT(*) FROM {stats_searches} WHERE term LIKE 'junk term %'"), 'the searches over the cap are not stored');
        $_SERVER['REMOTE_ADDR'] = '2001:db8::' . dechex(random_int(1, 0xFFFFFFF)); // another visitor
        $this->search('another visitor');
        $this->assertSame(1, $this->counted('another visitor'), 'the cap belongs to the visitor, not to the site');
    }
}
