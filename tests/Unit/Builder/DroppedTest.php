<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;

/** What the sanitizer leaves out or changes is reported with the element's id and path, also when it is not an error. */
final class DroppedTest extends TestCase
{
    /** @return array<string, string> path => message */
    private function dropped(array $children): array
    {
        $map = [];
        foreach (Build::sanitize(['v' => 1, 'children' => $children])[2] as $row) {
            $map[$row['element'] . ' ' . $row['path']] = $row['message'];
        }

        return $map;
    }

    public function testACleanBuildDropsNothing(): void
    {
        $this->assertSame([], Build::sanitize(['v' => 1, 'children' => [['id' => 'sec1', 'type' => 'section', 'content' => ['width' => 'narrow'], 'children' => [
            ['id' => 'hd1', 'type' => 'heading', 'content' => ['text' => 'Hello <strong>you</strong>']],
        ]]]])[2]);
    }

    public function testAMisspeltContentKeyIsNamed(): void
    {
        $dropped = $this->dropped([['id' => 'hd1', 'type' => 'heading', 'content' => ['text' => 'Hi', 'titel' => 'x']]]);

        $this->assertSame(['hd1 children[0].content.titel'], array_keys($dropped));
        $this->assertStringContainsString('no content field “titel”', $dropped['hd1 children[0].content.titel']);
        $this->assertStringContainsString('Fields: text.', $dropped['hd1 children[0].content.titel']);
    }

    public function testAReplacedChoiceValueIsReported(): void
    {
        $dropped = $this->dropped([['id' => 'sec1', 'type' => 'section', 'content' => ['width' => 'wide']]]);

        $this->assertSame('The value “wide” is not allowed here – replaced by “content”. Allowed: content, narrow, full.', $dropped['sec1 children[0].content.width']);
    }

    public function testACutTextIsReported(): void
    {
        $dropped = $this->dropped([['id' => 'hd1', 'type' => 'heading', 'content' => ['text' => str_repeat('a', 900)]]]);

        $this->assertSame('The text was cut to its limit.', $dropped['hd1 children[0].content.text']);
    }

    public function testTagsAnHtmlFieldLostAreNamed(): void
    {
        $dropped = $this->dropped([['id' => 'tx1', 'type' => 'text', 'content' => ['html' => '<p>Hi</p><script>alert(1)</script><iframe src="https://x.example"></iframe>']]]);

        $this->assertStringContainsString('were removed: ', $dropped['tx1 children[0].content.html']);
        $this->assertStringContainsString('iframe', $dropped['tx1 children[0].content.html']);
        $this->assertStringContainsString('script', $dropped['tx1 children[0].content.html']);
    }

    public function testATagThatWasOnlyRenamedIsNotReportedAsRemoved(): void
    {
        $html = '<h1>Title</h1><div>Text</div><h5>Small</h5><h6>Smaller</h6>';
        $this->assertSame([], $this->dropped([['id' => 'tx1', 'type' => 'text', 'content' => ['html' => $html]]]), 'h1 became h2, h5 and h6 became h4, a div became a paragraph: nothing was lost');

        $dropped = $this->dropped([['id' => 'tx1', 'type' => 'text', 'content' => ['html' => $html . '<iframe src="https://x.example"></iframe>']]]);
        $this->assertSame('Tags this field does not allow were removed: iframe.', $dropped['tx1 children[0].content.html']);
    }

    public function testNotesOfSeveralItemsKeepTheirOwnPath(): void
    {
        $dropped = $this->dropped([['id' => 'ac1', 'type' => 'faq', 'content' => ['items' => [
            ['question' => 'One', 'answer' => '<p>a</p><iframe src="https://x.example"></iframe>'],
            ['question' => 'Two', 'answer' => '<p>b</p><object data="x"></object>'],
        ]]]]);
        $paths = array_keys($dropped);
        sort($paths);
        $this->assertCount(2, $paths, 'one note per item, none overwrites another: ' . json_encode($paths));
    }

    public function testALessThanSignInATextIsNotATag(): void
    {
        $this->assertSame([], $this->dropped([['id' => 'tx1', 'type' => 'text', 'content' => ['html' => '<p>if a &lt; b then</p>']]]));
    }

    public function testErrorsCarryTheIdOfTheNestedElement(): void
    {
        $dropped = $this->dropped([['id' => 'sec1', 'type' => 'section', 'children' => [['id' => 'bt1', 'type' => 'button', 'content' => ['text' => 'Go', 'link' => 'javascript:alert(1)']]]]]);

        $this->assertSame(['bt1 children[0].children[0].content.link'], array_keys($dropped));
    }

    public function testAnUnknownElementHasNoId(): void
    {
        $rows = Build::sanitize(['v' => 1, 'children' => [['type' => 'nonsense']]])[2];

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['element']);
        $this->assertSame('children[0]', $rows[0]['path']);
    }
}
