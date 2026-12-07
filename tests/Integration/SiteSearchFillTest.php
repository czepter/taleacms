<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Db;
use Talea\Core\Search;
use Talea\Front\SiteSearch;
use Talea\Tests\Support\DatabaseTestCase;

/** A search fills a small slice of the missing index, under a lock; the background job does the rest. */
#[CoversClass(SiteSearch::class)]
final class SiteSearchFillTest extends DatabaseTestCase
{
    private function missing(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->db()->insert('pages', ['slug' => 'fill-' . $i, 'title' => 'Fill ' . $i, 'text' => '<p>x</p>', 'visible' => 1]);
        }
        $this->db()->run('UPDATE {pages} SET search_text = NULL');
    }

    public function testASearchFillsOnlyASmallSliceAndLeavesTheRestToTheJob(): void
    {
        $this->missing(25);
        $before = Search::pending($this->db())['pages'];
        (new SiteSearch($this->db(), false))->run('fill', '');
        $this->assertSame($before - SiteSearch::FILL, Search::pending($this->db())['pages'], 'ten rows, not fifty');
    }

    public function testASearchWhileAnotherOneFillsTheIndexDoesNotFillIt(): void
    {
        $this->missing(15);
        $before = Search::pending($this->db())['pages'];
        $other = Db::fromConfig($this->dbConfig()); // another search at the same moment
        $this->assertTrue($other->lock(SiteSearch::FILL_LOCK . $this->db()->prefix, 0));
        try {
            (new SiteSearch($this->db(), false))->run('fill', '');
        } finally {
            $other->unlock(SiteSearch::FILL_LOCK . $this->db()->prefix);
        }
        $this->assertSame($before, Search::pending($this->db())['pages'], 'it does not index the rows the other one is indexing');
        (new SiteSearch($this->db(), false))->run('fill', '');
        $this->assertSame($before - SiteSearch::FILL, Search::pending($this->db())['pages'], 'and the lock is free again afterwards');
    }
}
