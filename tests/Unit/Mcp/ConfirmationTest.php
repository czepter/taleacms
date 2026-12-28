<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;
use Talea\Mcp\Confirmation;

final class ConfirmationTest extends TestCase
{
    public function testWhenACallActs(): void
    {
        $this->assertTrue(Confirmation::needed('cancel_booking', ['confirm' => true]));
        $this->assertFalse(Confirmation::needed('cancel_booking', []));
        $this->assertFalse(Confirmation::needed('cancel_booking', ['confirm' => 'yes']), 'only a real true counts, as in the tool');
        $this->assertTrue(Confirmation::needed('update_registration', ['action' => 'confirm']));
        $this->assertFalse(Confirmation::needed('update_registration', ['action' => 'dance']));
        $this->assertTrue(Confirmation::needed('send_newsletter', ['audience' => 'all', 'recipients' => 12]), 'a newsletter that goes out names who gets it and how many');
        $this->assertTrue(Confirmation::needed('send_newsletter', ['audience' => 'de', 'recipients' => 0, 'at' => '2099-01-01 08:00']));
        $this->assertFalse(Confirmation::needed('send_newsletter', ['id' => 3]), 'without the audience and the number the tool refuses it and needs no code');
        $this->assertFalse(Confirmation::needed('send_newsletter', ['audience' => 'all', 'recipients' => '12']), 'the number must be a number');
        $this->assertFalse(Confirmation::needed('send_newsletter', ['id' => 3, 'unschedule' => true]), 'only taking the schedule back');
        $this->assertFalse(Confirmation::needed('send_newsletter', ['id' => 3, 'unschedule' => true, 'at' => null, 'reason' => 'typo']));
        $this->assertTrue(Confirmation::needed('send_newsletter', ['audience' => 'all', 'recipients' => 12, 'unschedule' => true]), 'mixed with sending: treated like sending');
        $this->assertTrue(Confirmation::needed('send_newsletter', ['id' => 3, 'unschedule' => true, 'at' => '']));
        $this->assertTrue(Confirmation::needed('create_form_link', ['send' => true]));
        $this->assertFalse(Confirmation::needed('create_form_link', []));
        $this->assertTrue(Confirmation::needed('create_reservation', ['confirm' => true, 'email' => 'guest@example.com']), 'a reservation that e-mails the guest');
        $this->assertFalse(Confirmation::needed('create_reservation', ['confirm' => true, 'name' => 'Walk-in']), 'no address, no mail');
        $this->assertFalse(Confirmation::needed('create_reservation', ['confirm' => true, 'email' => 'guest@example.com', 'notify_guest' => false]), 'the mail switched off');
        $this->assertFalse(Confirmation::needed('create_reservation', ['email' => 'guest@example.com']), 'without confirm the tool refuses it');
        $this->assertTrue(Confirmation::needed('confirm_reservation', ['confirm' => true]));
        $this->assertTrue(Confirmation::needed('cancel_reservation', ['confirm' => true]));
        $this->assertFalse(Confirmation::needed('cancel_reservation', []));
        $this->assertTrue(Confirmation::needed('delete_media', []));
        $this->assertFalse(Confirmation::needed('save_build', ['confirm' => true]));
    }

    public function testEveryConditionOfTheToolsIsKnownAndAnUnknownOneFailsClosed(): void
    {
        foreach (Confirmation::TOOLS as $tool => [$condition]) {
            $this->assertContains($condition, Confirmation::CONDITIONS, $tool . ' names a condition needed() has no rule for (a typo would leave it ungated)');
        }
        $this->assertTrue(Confirmation::holds('alway', []), 'a condition without a rule asks for the code');
        $this->assertFalse(Confirmation::needed('not_a_two_step_tool', ['confirm' => true]));
    }

    public function testCanonicalIgnoresOrderReasonAndCode(): void
    {
        $a = Confirmation::canonical(['b' => 1, 'a' => ['y' => 1, 'x' => 2], 'reason' => 'r', 'confirmation' => 'c', 'site' => 's']);
        $this->assertSame($a, Confirmation::canonical(['a' => ['x' => 2, 'y' => 1], 'b' => 1]));
        $this->assertNotSame(Confirmation::canonical(['l' => [1, 2]]), Confirmation::canonical(['l' => [2, 1]]), 'the order of a list matters');
    }

    public function testACodeFitsOnlyItsCall(): void
    {
        $now = 1_800_000_000;
        $args = ['id' => 'abc', 'confirm' => true];
        $code = Confirmation::code('k', 'cancel_booking', 1, 'token:5', $args, $now + 600);
        $this->assertTrue(Confirmation::valid('k', $code, 'cancel_booking', 1, 'token:5', $args, $now));
        $this->assertTrue(Confirmation::valid('k', $code, 'cancel_booking', 1, 'token:5', ['confirm' => true, 'id' => 'abc', 'reason' => 'x'], $now), 'order and reason do not matter');
        $this->assertFalse(Confirmation::valid('k', $code, 'decline_booking', 1, 'token:5', $args, $now), 'another tool');
        $this->assertFalse(Confirmation::valid('k', $code, 'cancel_booking', 2, 'token:5', $args, $now), 'another user');
        $this->assertFalse(Confirmation::valid('k', $code, 'cancel_booking', 1, 'token:6', $args, $now), 'another connection');
        $this->assertFalse(Confirmation::valid('k', $code, 'cancel_booking', 1, 'token:5', ['id' => 'abd', 'confirm' => true], $now), 'changed arguments');
        $this->assertFalse(Confirmation::valid('other', $code, 'cancel_booking', 1, 'token:5', $args, $now), 'another site key');
        $this->assertFalse(Confirmation::valid('k', $code, 'cancel_booking', 1, 'token:5', $args, $now + 601), 'expired');
        $future = Confirmation::code('k', 'cancel_booking', 1, 'token:5', $args, $now + 5000);
        $this->assertFalse(Confirmation::valid('k', $future, 'cancel_booking', 1, 'token:5', $args, $now), 'a forged expiry far ahead');
        $this->assertFalse(Confirmation::valid('k', 'nonsense', 'cancel_booking', 1, 'token:5', $args, $now));
        $this->assertFalse(Confirmation::valid('k', substr($code, 0, -1) . ($code[-1] === 'a' ? 'b' : 'a'), 'cancel_booking', 1, 'token:5', $args, $now), 'tampered');
    }

    public function testTheAnswerNamesTheCodeAndWhatItDoes(): void
    {
        $answer = Confirmation::answer('delete_media', '1-aaaaaaaa-' . str_repeat('b', 32), true);
        $this->assertTrue($answer['confirmation_required']);
        $this->assertFalse($answer['done']);
        $this->assertArrayHasKey('confirmation_refused', $answer);
        $this->assertStringContainsString('erases something for good', $answer['next']);
        $this->assertArrayNotHasKey('confirmation_refused', Confirmation::answer('cancel_booking', 'c', false));
        $this->assertSame(7, Confirmation::withheld('cancel_booking', 7)['scheduled_run']);
    }

    public function testEveryToolIsATwoStepToolOfTheDestructiveRunner(): void
    {
        $definitions = array_column(\Talea\Mcp\Tools::definitions(), null, 'name');
        foreach (array_keys(Confirmation::TOOLS) as $tool) {
            $this->assertArrayHasKey($tool, \Talea\Mcp\Catalog::TOOLS);
            $this->assertSame('run_destructive_tool', \Talea\Mcp\Discovery::runner($tool), $tool);
            $this->assertArrayHasKey(Confirmation::PARAMETER, $definitions[$tool]['inputSchema']['properties'], $tool . ' takes the code');
        }
        $this->assertArrayNotHasKey(Confirmation::PARAMETER, $definitions['save_build']['inputSchema']['properties']);
        $runner = array_column(\Talea\Mcp\Discovery::definitions(), null, 'name')['run_destructive_tool'];
        $this->assertArrayHasKey(Confirmation::PARAMETER, $runner['inputSchema']['properties']);
    }

    /** #334: what e-mails people or erases for good takes two steps (Mcp\Confirmation), or says here why it does not */
    public function testToolsThatEmailPeopleOrEraseForGoodNeedTwoSteps(): void
    {
        $expected = ['cancel_booking', 'cancel_course', 'cancel_reservation', 'confirm_booking', 'confirm_reservation', 'create_form_link', 'create_reservation', 'decline_booking', 'delete_collection', 'delete_enquiry', 'delete_media',
            'erase_personal_data', 'propose_booking_times', 'send_newsletter', 'undo_agent_session', 'update_registration'];
        $actual = array_keys(Confirmation::TOOLS);
        sort($actual);
        $this->assertSame($expected, $actual);

        $notConfirmed = ['send_test_newsletter' => 'goes to the connected user only', 'update_request' => 'e-mails the colleague who wrote the request – inside the team'];
        foreach (\Talea\Mcp\Catalog::SENDS as $tool) {
            $this->assertTrue(isset(Confirmation::TOOLS[$tool]) || isset($notConfirmed[$tool]), $tool . ' sends: two steps, or a reason why not');
        }
    }
}
