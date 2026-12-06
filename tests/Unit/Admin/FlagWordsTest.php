<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Admin\Modules\Settings;
use Talea\Admin\SettingValues;

/** A switch given as a word over MCP (or in an import) is read, never silently stored as "off". */
final class FlagWordsTest extends TestCase
{
    /** @return array<string, array{string, ?string}> */
    public static function words(): array
    {
        return [
            'yes' => ['yes', '1'], 'Yes padded' => [' Yes ', '1'], 'on' => ['on', '1'], 'true' => ['TRUE', '1'], 'one' => ['1', '1'],
            'no' => ['no', '0'], 'off' => ['Off', '0'], 'false' => ['false', '0'], 'zero' => ['0', '0'],
            'maybe' => ['maybe', null], 'empty' => ['', null], 'ja' => ['ja', null], 'two' => ['2', null],
        ];
    }

    #[DataProvider('words')]
    public function testASwitchReadsTheWordsAndRefusesTheRest(string $word, ?string $expected): void
    {
        $this->assertSame($expected, Settings::verifyValue('share_buttons', $word));
        $this->assertSame($expected, SettingValues::flag($word));
    }

    public function testTheAllowedWordsAreListed(): void
    {
        $this->assertSame('yes, no, on, off, true, false, 1, 0', SettingValues::FLAG_WORDS);
    }
}
