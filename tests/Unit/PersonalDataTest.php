<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\PersonalData;

/** Which enquiries belong to an address (#332): the exact address as sender or as the whole value of a field. */
final class PersonalDataTest extends TestCase
{
    public function testOnlyTheExactAddressBelongs(): void
    {
        $email = 'jane@example.com';
        $enquiry = static fn (string $sender, array $data): array => ['email' => $sender, 'data' => $data];

        $this->assertTrue(PersonalData::belongsTo($enquiry(' Jane@Example.com ', []), $email), 'the sender, ignoring case and spaces');
        $this->assertTrue(PersonalData::belongsTo($enquiry('', [['Colleague', 'JANE@example.com']]), $email), 'a field with the address as its whole value');
        $this->assertTrue(PersonalData::belongsTo($enquiry('', [['Guests', ['bob@example.com', ' jane@example.com']]]), $email), 'a list inside a field');
        $this->assertFalse(PersonalData::belongsTo($enquiry('', [['Colleague', 'xjane@example.com']]), $email), 'a longer address that contains it');
        $this->assertFalse(PersonalData::belongsTo($enquiry('', [['Message', 'write to jane@example.com']]), $email), 'a note that mentions it');
        $this->assertFalse(PersonalData::belongsTo($enquiry('joe@example.com', [['Name', 'Joe']]), $email));
        $this->assertFalse(PersonalData::belongsTo(['email' => null, 'data' => [['Number', 42]]], $email), 'values that are not text');
    }

    public function testBackupsMayHoldTheDataAsLongAsTheLongestCopyLives(): void
    {
        $this->assertSame(30, PersonalData::keptDays(false, 90), 'no off-site copy: the age limit of the backups on the server');
        $this->assertSame(30, PersonalData::keptDays(false, 0), 'off-site retention does not matter while off-site copies are off');
        $this->assertSame(90, PersonalData::keptDays(true, 90), 'the default retention of the off-site copies');
        $this->assertSame(30, PersonalData::keptDays(true, 7), 'a short retention off site: the local limit is the longer one');
        $this->assertSame(0, PersonalData::keptDays(true, 0), '0 = the off-site copies are never deleted');
    }

    public function testTheResultSaysIndefinitelyForCopiesThatAreNeverDeleted(): void
    {
        $this->assertStringContainsString('up to 90 days', PersonalData::keptText(90));
        $this->assertStringContainsString('indefinitely', PersonalData::keptText(0));
        $this->assertStringNotContainsString('0 days', PersonalData::keptText(0));
    }
}
