<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Search;
use Talea\Core\SearchStats;
use Talea\Tests\Support\DatabaseTestCase;

/** The stored search text is filled in slices, written again when the content changes, and the search statistics are kept 400 days. */
#[CoversClass(Search::class)]
#[CoversClass(SearchStats::class)]
final class SearchIndexTest extends DatabaseTestCase
{
    private function page(string $slug, string $title, string $text): int
    {
        return $this->db()->insert('pages', ['slug' => $slug, 'title' => $title, 'text' => $text, 'visible' => 1]);
    }

    public function testAPageWithoutSearchTextIsPendingUntilTheFillReachesIt(): void
    {
        $this->db()->run('UPDATE {pages} SET search_text = NULL');
        $before = Search::pending($this->db())['pages'];
        $id = $this->page('lodz-guide', 'Łódź guide', '<p>A walk along Piotrkowska.</p>');
        $this->db()->run('UPDATE {pages} SET search_text = NULL WHERE page_id = ?', [$id]);
        $this->assertSame($before + 1, Search::pending($this->db())['pages']);
        Search::complete($this->db(), 1000);
        $this->assertSame(0, Search::pending($this->db())['pages']);
        $this->assertSame('lodz guide a walk along piotrkowska', trim((string) $this->db()->value('SELECT search_text FROM {pages} WHERE page_id = ?', [$id])), 'the title and the text, folded');
    }

    public function testASliceIsNotMoreThanTheBatch(): void
    {
        foreach (['one', 'two', 'three'] as $slug) {
            $this->page($slug, $slug, '<p>x</p>');
        }
        $this->db()->run('UPDATE {pages} SET search_text = NULL');
        $total = Search::pending($this->db())['pages'];
        $this->assertSame(2, Search::complete($this->db(), 2));
        $this->assertSame($total - 2, Search::pending($this->db())['pages']);
    }

    public function testChangingTheContentThroughTheDatabaseLayerClearsTheIndexOfThatPage(): void
    {
        $id = $this->page('plain', 'Plain', '<p>old words</p>');
        Search::indexPage($this->db(), $id);
        $this->assertNotNull($this->db()->value('SELECT search_text FROM {pages} WHERE page_id = ?', [$id]));
        $this->db()->update('pages', ['text' => '<p>new words</p>'], ['page_id' => $id]);
        $this->assertNull($this->db()->value('SELECT search_text FROM {pages} WHERE page_id = ?', [$id]), 'it is filled again by the next fill');
        $this->db()->update('pages', ['sort_order' => 5], ['page_id' => $id]);
        Search::indexPage($this->db(), $id);
        $this->db()->update('pages', ['sort_order' => 6], ['page_id' => $id]);
        $this->assertNotNull($this->db()->value('SELECT search_text FROM {pages} WHERE page_id = ?', [$id]), 'a change that is not text keeps it');
    }

    public function testSearchStatsListTheMostSearchedAndThoseWithoutResult(): void
    {
        $db = $this->db();
        $today = date('Y-m-d');
        $db->upsert('stats_searches', ['day' => $today, 'term' => 'tram', 'searches' => 3, 'empty_searches' => 0], ['day', 'term'], ['searches' => '{old.searches} + 3']);
        $db->upsert('stats_searches', ['day' => date('Y-m-d', strtotime('-1 day')), 'term' => 'tram', 'searches' => 2, 'empty_searches' => 0], ['day', 'term'], ['searches' => '{old.searches} + 2']);
        $db->upsert('stats_searches', ['day' => $today, 'term' => 'unicorn', 'searches' => 4, 'empty_searches' => 4], ['day', 'term'], ['searches' => '{old.searches} + 4']);
        $db->upsert('stats_searches', ['day' => date('Y-m-d', strtotime('-40 days')), 'term' => 'old', 'searches' => 9, 'empty_searches' => 9], ['day', 'term'], ['searches' => '{old.searches} + 9']);
        $top = SearchStats::top($db, date('Y-m-d', strtotime('-30 days')));
        $this->assertSame([['term' => 'tram', 'searches' => 5], ['term' => 'unicorn', 'searches' => 4]], $top['terms'], 'summed over the days, the older day is outside the period');
        $this->assertSame([['term' => 'unicorn', 'searches' => 4]], $top['empty']);
        SearchStats::prune($db);
        $this->assertSame(4, (int) $db->value('SELECT COUNT(*) FROM {stats_searches}'), 'recent rows stay');
        $db->run('UPDATE {stats_searches} SET day = ? WHERE term = ? AND day < ?', [date('Y-m-d', strtotime('-401 days')), 'tram', date('Y-m-d')]);
        SearchStats::prune($db);
        $this->assertSame(3, (int) $db->value('SELECT COUNT(*) FROM {stats_searches}'), 'the row older than 400 days is gone');
    }

    public function testTheTermIsFoldedAndAddressesAreNotKept(): void
    {
        $this->assertSame('strasse lodz', SearchStats::term('  Straße ŁÓDŹ '));
        $this->assertNull(SearchStats::term('me@example.com'));
        $this->assertNull(SearchStats::term('https://example.org'));
        $this->assertNull(SearchStats::term('0151 2345 6789'));
        $this->assertNull(SearchStats::term('+49 151 2345 6789'));
        $this->assertNull(SearchStats::term('1234567'));
        $this->assertNull(SearchStats::term('tel 0151/2345678'));
        $this->assertNull(SearchStats::term('(0151) 23 45 67 89'));
        $this->assertNull(SearchStats::term('   '));
        $this->assertSame(100, mb_strlen((string) SearchStats::term(str_repeat('abc ', 60))));
        $this->assertSame('2024 2025', SearchStats::term('2024-2025'), 'a range of years is an ordinary search');
        $this->assertSame('opening hours 9 00 18 00', SearchStats::term('opening hours 9.00-18.00'));
        $this->assertSame('12 345 67', SearchStats::term('12.345.67'));
        $this->assertSame('model 1234 5678', SearchStats::term('model 1234/5678'), 'two groups of four digits are not a phone number');
    }
}
