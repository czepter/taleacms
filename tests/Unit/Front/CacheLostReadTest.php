<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Front;

use PHPUnit\Framework\TestCase;
use Talea\Front\Cache;

/** Which errors keep a page with a hole out of the cache: a database error, however deep, and nothing else. */
final class CacheLostReadTest extends TestCase
{
    private \ReflectionProperty $incomplete;

    /** @var array<string, true> */
    private array $before;

    protected function setUp(): void
    {
        $this->incomplete = new \ReflectionProperty(Cache::class, 'incomplete');
        $this->before = $this->incomplete->getValue();
        $this->incomplete->setValue(null, []);
    }

    protected function tearDown(): void
    {
        $this->incomplete->setValue(null, $this->before);
    }

    public function testADatabaseErrorIsFoundAlsoAsTheCauseOfAnother(): void
    {
        $lost = new \PDOException('server has gone away');
        $this->assertTrue(Cache::lostRead($lost));
        $this->assertTrue(Cache::lostRead($lost), 'the same error again');
        $this->assertCount(1, $this->incomplete->getValue(), 'is noted, and logged, once');
        $this->assertTrue(Cache::lostRead(new \RuntimeException('list', 0, new \LogicException('query', 0, $lost))));
        $this->assertCount(2, $this->incomplete->getValue());
    }

    public function testAnyOtherErrorKeepsThePageCacheable(): void
    {
        $this->assertFalse(Cache::lostRead(new \TypeError('broken for good', 0, new \RuntimeException('x'))));
        $this->assertSame([], $this->incomplete->getValue());
    }
}
