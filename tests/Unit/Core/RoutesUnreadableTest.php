<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Talea\Core\Db;
use Talea\Core\Routes;

/** The custom news address: only a site before installation has none for sure; any other failed read is not remembered. */
final class RoutesUnreadableTest extends TestCase
{
    protected function setUp(): void
    {
        Routes::setNewsSlug(null);
    }

    protected function tearDown(): void
    {
        Routes::setNewsSlug(null);
    }

    public function testBeforeInstallationThereIsNoCustomAddress(): void
    {
        $db = new Db('sqlite::memory:', '', '');
        $this->assertSame('', Routes::newsSlug($db));
        $this->assertFalse(Routes::isNewsSlug('blog', $db));
    }

    public function testAFailedReadIsNotRememberedAndACollisionCheckGetsTheError(): void
    {
        $db = new Db('sqlite::memory:', '', '');
        $db->run("CREATE VIEW tl_settings AS SELECT 'news_slug' AS name, abs(-9223372036854775808) AS value"); // reading it overflows
        $this->assertSame('', Routes::newsSlug($db));
        try {
            Routes::isNewsSlug('blog', $db);
            $this->fail('the address would pass as free');
        } catch (\PDOException) {
        }
        $db->run('DROP VIEW tl_settings');
        $db->run('CREATE TABLE tl_settings (name TEXT, value TEXT)');
        $db->run("INSERT INTO tl_settings (name, value) VALUES ('news_slug', 'blog')");
        $this->assertSame('blog', Routes::newsSlug($db), 'read again');
        $this->assertTrue(Routes::isNewsSlug('blog', $db));
    }
}
