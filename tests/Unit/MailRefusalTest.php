<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Talea\Core\Mail;

/** Which reply of an SMTP server to RCPT TO says "this mailbox does not exist" (a hard bounce) and which says something else. */
#[CoversClass(Mail::class)]
final class MailRefusalTest extends TestCase
{
    /** @return array<string, array{int, string}> */
    public static function missing(): array
    {
        return [
            'bad destination mailbox' => [550, "550 5.1.1 The email account that you tried to reach does not exist"],
            'bad destination system address' => [550, '550 5.1.2 Bad destination system address'],
            'bad destination syntax' => [553, '553 5.1.3 Mailbox name not allowed'],
            'moved' => [551, '551 5.1.6 Mailbox has moved'],
            'address no longer exists' => [550, '550 5.1.10 RESOLVER.ADR.RecipientNotFound; Recipient not found by SMTP address lookup'],
            'plain 550 user unknown' => [550, '550 User unknown'],
            'plain 550 no such user' => [550, '550 <anna@example.com>: Recipient address rejected: no such user here'],
            'plain 553 mailbox unavailable' => [553, '553 Requested action not taken: mailbox unavailable'],
        ];
    }

    /** @return array<string, array{int, string}> */
    public static function other(): array
    {
        return [
            'temporary' => [450, '450 4.1.1 Mailbox temporarily unavailable'],
            'greylisted' => [451, '451 4.7.1 Greylisted, try again later'],
            'policy' => [550, '550 5.7.1 Message refused by local policy'],
            'relay denied' => [554, '554 5.7.1 Relay access denied'],
            'mailbox full' => [552, '552 5.2.2 Mailbox full'],
            'bad sender' => [550, '550 5.1.8 Bad sender address'],
            'sender syntax' => [501, '501 5.1.7 Bad sender mailbox address syntax'],
            'plain 550 without a reason' => [550, '550 Rejected'],
            'blocked sender' => [550, '550 Your IP is blocked by a spam list'],
            'accepted' => [250, '250 2.1.5 OK'],
        ];
    }

    #[DataProvider('missing')]
    public function testAMissingMailboxIsAHardBounce(int $code, string $reply): void
    {
        $this->assertTrue(Mail::mailboxMissing($code, $reply), $reply);
    }

    #[DataProvider('other')]
    public function testEverythingElseSaysNothingAboutTheAddress(int $code, string $reply): void
    {
        $this->assertFalse(Mail::mailboxMissing($code, $reply), $reply);
    }
}
