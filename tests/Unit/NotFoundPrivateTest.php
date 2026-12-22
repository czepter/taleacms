<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Core\NotFound;

final class NotFoundPrivateTest extends TestCase
{
    #[DataProvider('privatePaths')]
    public function testAnAddressWithACustomersKeyIsPrivate(string $path): void
    {
        $this->assertTrue(NotFound::isPrivate($path), $path);
    }

    /** @return list<array{string}> */
    public static function privatePaths(): array
    {
        return array_map(fn (string $path): array => [$path], [
            '_booking/cancel/x', '_reservation/cancel/x', '_course/x/1', '_f/abc', 'download/x', 'mcp/upload/x', 'screen/x', 'member/verify',
            '/_f/abc', 'de/_booking/cancel/x', 'pt-br/_f/abc', '_F/ABC', 'DE/Member/Verify',
        ]);
    }

    public function testOtherAddressesAreNot(): void
    {
        foreach (['booking', '_bookings-page', '_bookings/x', 'contact', 'news/_f', 'news/_f/x', 'member', 'members/list', 'mcp', ''] as $path) {
            $this->assertFalse(NotFound::isPrivate($path), $path);
        }
    }

    public function testAnOwnPrivateReferrerIsNotKept(): void
    {
        $this->assertSame('', NotFound::referrer('https://site.test/_f/0123456789abcdef', 'site.test'));
    }
}
