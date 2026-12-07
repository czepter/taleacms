<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Db;
use Talea\Core\SavedReplies;
use Talea\Core\Settings;
use Talea\Tests\Support\DatabaseTestCase;

/** The limit of 30 saved replies per language version holds when two people save at the same moment (the count and the insert run under a lock). */
#[CoversClass(SavedReplies::class)]
final class SavedRepliesLimitTest extends DatabaseTestCase
{
    public function testAddingWaitsForTheLockOfItsLanguageAndWritesNothingWhileSomebodyElseHoldsIt(): void
    {
        $other = Db::fromConfig($this->dbConfig()); // another connection = another person saving at the same moment
        $this->assertTrue($other->lock(SavedReplies::lockName($this->db(), ''), 0));
        try {
            $s = new Settings($this->db());
            $this->assertSame('Another person is saving a reply right now – try again in a moment.', SavedReplies::save($this->db(), $s, '', '', 'Quote', 'Hello', 0));
            $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {saved_replies}'), 'nothing is counted or inserted without the lock');
        } finally {
            $other->unlock(SavedReplies::lockName($this->db(), ''));
        }
        $this->assertNull(SavedReplies::save($this->db(), new Settings($this->db()), '', '', 'Quote', 'Hello', 0), 'the lock is free again once the other person is done');
        $this->assertSame(1, (int) $this->db()->value('SELECT COUNT(*) FROM {saved_replies}'));
    }

    public function testTheLockIsReleasedAfterEverySaveAndTheLimitStillHolds(): void
    {
        $s = new Settings($this->db());
        for ($i = 1; $i <= SavedReplies::MAX; $i++) {
            $this->assertNull(SavedReplies::save($this->db(), $s, '', '', 'Reply ' . $i, 'Text', 0), "reply $i fits");
        }
        $this->assertNotNull(SavedReplies::save($this->db(), $s, '', '', 'One too many', 'Text', 0));
        $this->assertSame(SavedReplies::MAX, (int) $this->db()->value('SELECT COUNT(*) FROM {saved_replies}'));
        $other = Db::fromConfig($this->dbConfig());
        $this->assertTrue($other->lock(SavedReplies::lockName($this->db(), ''), 0), 'neither the full list nor the saves left the lock held');
        $other->unlock(SavedReplies::lockName($this->db(), ''));
    }
}
