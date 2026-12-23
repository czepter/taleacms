<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\PageTrash;
use Talea\Tests\Support\DatabaseTestCase;

/** One way into the page trash and one way out: a page already there keeps its date, a restored one is hidden and unscheduled. */
#[CoversClass(PageTrash::class)]
final class PageTrashTest extends DatabaseTestCase
{
    public function testAPageGoesToTheTrashHidden(): void
    {
        $id = $this->db()->insert('pages', ['slug' => 'a', 'title' => 'A', 'text' => '', 'visible' => 1]);

        $this->assertTrue(PageTrash::move($this->db(), $id));
        $this->assertNotNull($this->db()->value('SELECT deleted_at FROM {pages} WHERE page_id = ?', [$id]));
        $this->assertSame(0, (int) $this->db()->value('SELECT CASE WHEN visible = TRUE THEN 1 ELSE 0 END FROM {pages} WHERE page_id = ?', [$id]));
    }

    public function testAPageAlreadyInTheTrashKeepsItsDate(): void
    {
        $id = $this->db()->insert('pages', ['slug' => 'b', 'title' => 'B', 'text' => '', 'visible' => 0, 'deleted_at' => '2020-01-02 03:04:05']);

        $this->assertFalse(PageTrash::move($this->db(), $id), 'nothing moved');
        $this->assertSame('2020-01-02 03:04:05', substr((string) $this->db()->value('SELECT deleted_at FROM {pages} WHERE page_id = ?', [$id]), 0, 19));
    }

    public function testTrashingAPageASecondTimeMovesNothingAndKeepsTheFirstDate(): void
    {
        $id = $this->db()->insert('pages', ['slug' => 'c', 'title' => 'C', 'text' => '', 'visible' => 1]);
        $this->assertTrue(PageTrash::move($this->db(), $id));
        $this->db()->run('UPDATE {pages} SET deleted_at = ? WHERE page_id = ?', ['2020-01-02 03:04:05', $id]); // trashed long ago

        $this->assertFalse(PageTrash::move($this->db(), $id), 'the second call moves nothing');
        $this->assertSame('2020-01-02 03:04:05', substr((string) $this->db()->value('SELECT deleted_at FROM {pages} WHERE page_id = ?', [$id]), 0, 19), 'the 30 days do not start again');
    }

    public function testARestoredPageIsHiddenAndHasNoSchedule(): void
    {
        $id = $this->db()->insert('pages', ['slug' => 'd', 'title' => 'D', 'text' => '', 'visible' => 1, 'publish_at' => '2020-01-02 03:04:05', 'deleted_at' => '2020-01-02 03:04:05']);

        $this->assertTrue(PageTrash::restore($this->db(), $id));
        $row = $this->db()->one('SELECT deleted_at, publish_at, CASE WHEN visible = TRUE THEN 1 ELSE 0 END AS shown FROM {pages} WHERE page_id = ?', [$id]);
        $this->assertSame([null, null, 0], [$row['deleted_at'], $row['publish_at'], (int) $row['shown']]);
    }

    public function testRestoringAPageThatIsNotInTheTrashTouchesNothing(): void
    {
        $id = $this->db()->insert('pages', ['slug' => 'e', 'title' => 'E', 'text' => '', 'visible' => 1, 'publish_at' => '2030-01-02 03:04:05']);

        $this->assertFalse(PageTrash::restore($this->db(), $id));
        $row = $this->db()->one('SELECT publish_at, CASE WHEN visible = TRUE THEN 1 ELSE 0 END AS shown FROM {pages} WHERE page_id = ?', [$id]);
        $this->assertSame(['2030-01-02 03:04:05', 1], [substr((string) $row['publish_at'], 0, 19), (int) $row['shown']]);
    }
}
