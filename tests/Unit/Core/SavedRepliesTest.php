<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Talea\Core\SavedReplies;

final class SavedRepliesTest extends TestCase
{
    public function testPlaceholdersAreFilledAndAMissingNameLeavesNoStraySpace(): void
    {
        $text = 'Hello {name}, thanks for {topic}. – {company}';
        $this->assertSame('Hello Anna, thanks for Oak windows. – Window Works', SavedReplies::fill($text, ['name' => 'Anna', 'topic' => 'Oak windows', 'company' => 'Window Works']));
        $this->assertSame('Hello, thanks for Oak windows. – Window Works', SavedReplies::fill($text, ['name' => '', 'topic' => 'Oak windows', 'company' => 'Window Works']));
        $this->assertSame('{other} stays', SavedReplies::fill('{other} stays', ['name' => 'x', 'topic' => 'y', 'company' => 'z']));
    }
}
