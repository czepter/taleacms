<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Builder\Check;
use Talea\Front\Forms;

/** A form whose notification reaches nobody, or not everyone named, is reported instead of being silently thinned out. */
#[CoversClass(Check::class)]
#[CoversClass(Forms::class)]
final class FormRecipientsTest extends TestCase
{
    /** @return array<string, mixed> a build with one form in a section */
    private static function build(string $recipient, string $bcc = ''): array
    {
        return ['v' => 1, 'children' => [['id' => 's', 'type' => 'section', 'children' => [['id' => 'f', 'type' => 'form', 'content' => ['recipient' => $recipient, 'bcc' => $bcc]]]]]];
    }

    public function testWhatIsNoAddressIsNamed(): void
    {
        $this->assertSame(['jana@example', 'office'], Forms::invalidRecipients('jana@example.com, jana@example; office'));
        $this->assertSame([], Forms::invalidRecipients(' a@example.com  b@example.com '));
        $this->assertSame([['a@example.com'], []], Forms::recipients('a@example.com, office', '', 'site@example.com'), 'what is skipped on sending stays skipped');
    }

    public function testAnInvalidAddressInEitherFieldIsReportedAtTheForm(): void
    {
        $findings = Check::formRecipients(self::build('jana@example.com', 'boss@'), 'site@example.com');
        $this->assertSame(['f'], array_column($findings, 'id'));
        $this->assertStringContainsString('boss@', $findings[0]['message']);

        // the only address is wrong: the site e-mail takes over, but the owner is told the one named gets nothing
        $findings = Check::formRecipients(self::build('jana@example,com'), 'site@example.com');
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('jana@example, com', $findings[0]['message']);
    }

    public function testAFormThatNotifiesNobodyIsReportedOnASiteWithoutAnEmail(): void
    {
        $this->assertCount(1, Check::formRecipients(self::build(''), ''));
        $this->assertSame([], Check::formRecipients(self::build(''), 'site@example.com'));
        $this->assertSame([], Check::formRecipients(self::build('', 'hidden@example.com'), ''), 'a hidden copy alone is still a recipient');
        $this->assertCount(2, Check::formRecipients(self::build('nobody'), ''), 'wrong address and nobody');
    }

    public function testThePrePublishCheckListsItFirstOnlyWhenTheSiteEmailIsGiven(): void
    {
        $build = self::build('nobody');
        $this->assertSame([], Check::builds($build, false));
        $this->assertStringContainsString('nobody', Check::builds($build, false, siteEmail: 'site@example.com')[0]['message']);
    }
}
