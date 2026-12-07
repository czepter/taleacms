<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsB;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/** "Waiting for the customer" (#364): the fourth state, its tab and days, and everything that ends it. Still open work for every count. */
#[Group('site')]
final class EnquiryWaitingTest extends SiteTestCase
{
    use Helpers;

    private static int $enquiry = 0;

    private function stateOf(int $id): string
    {
        $site = $this->site();

        return $site->value('SELECT status FROM tl_enquiries WHERE enquiry_id = ?', [$id]) . '|' . ($site->value('SELECT waiting_since FROM tl_enquiries WHERE enquiry_id = ?', [$id]) === null ? '-' : 'since');
    }

    private function moveTo(int $id, int $status): void
    {
        $this->adminPost('/admin.php?module=enquiries&action=status', ['enquiry_id' => $this->site()->publicId('enquiries', $id), 'status' => $status], '/admin.php?module=enquiries');
    }

    public function testTheChoiceUnderTheReplyMakesItWaitAndTheTabShowsItWithDays(): void
    {
        self::$enquiry = $this->insertEnquiry('waiter@example.com', '[["Message","Can you do 40 windows by spring? We need a price."]]', 1);
        $id = self::$enquiry;
        $page = $this->assertPage('/admin.php?module=enquiries&action=detail&id=' . $this->site()->publicId('enquiries', $id), 200, ['After replying', 'Waiting for the customer’s answer', 'Still open']);
        $this->assertStringContainsString('name="status"', $page->body);

        $this->moveTo($id, 3);
        $this->assertSame('3|since', $this->stateOf($id));
        $this->site()->exec('UPDATE tl_enquiries SET waiting_since = ? WHERE enquiry_id = ?', [date('Y-m-d H:i:s', time() - 3 * 86400 - 43200), $id]);

        $list = $this->assertPage('/admin.php?module=enquiries&status=waiting', 200, ['waiter@example.com', '3 days', 'status=waiting']);
        $this->assertStringContainsString('Waiting for the customer', $list->body, 'its own tab');
        $this->assertStringContainsString('waiter@example.com', $this->assertPage('/admin.php?module=enquiries&status=open')->body, 'waiting is still open work');
        $this->assertStringNotContainsString('waiter@example.com', $this->assertPage('/admin.php?module=enquiries&status=resolved')->body);
        $detail = $this->assertPage('/admin.php?module=enquiries&action=detail&id=' . $this->site()->publicId('enquiries', $id), 200, 'Customer answered');
        $this->assertStringContainsString('3 days', $detail->body);

        $this->moveTo($id, 3);
        $this->assertSame('3|since', $this->stateOf($id), 'choosing it again keeps the day');
        $this->assertSame('1', (string) $this->site()->value('SELECT COUNT(*) FROM tl_enquiries WHERE enquiry_id = ? AND waiting_since < ?', [$id, date('Y-m-d H:i:s', time() - 2 * 86400)]), 'the day is kept');
    }

    #[Depends('testTheChoiceUnderTheReplyMakesItWaitAndTheTabShowsItWithDays')]
    public function testCustomerAnsweredResolvedAndNewEndTheWait(): void
    {
        $id = self::$enquiry;
        $this->moveTo($id, 1);
        $this->assertSame('1|-', $this->stateOf($id), 'Customer answered: back to read');
        $this->moveTo($id, 3);
        $this->moveTo($id, 2);
        $this->assertSame('2|-', $this->stateOf($id), 'resolved ends it');
        $this->moveTo($id, 3);
        $this->moveTo($id, 0);
        $this->assertSame('0|-', $this->stateOf($id), 'back to new ends it');
    }

    #[Depends('testCustomerAnsweredResolvedAndNewEndTheWait')]
    public function testSpamAnonymiseAndANewEnquiryFromTheSameAddressEndTheWait(): void
    {
        $site = $this->site();
        $spam = $this->insertEnquiry('spam-wait@example.com', '[["Message","x"]]', 3);
        $site->exec('UPDATE tl_enquiries SET waiting_since = NOW() WHERE enquiry_id = ?', [$spam]);
        $this->adminPost('/admin.php?module=enquiries&action=bulk', ['bulk' => 'spam', 'selected' => [$site->publicId('enquiries', $spam)]], '/admin.php?module=enquiries');
        $this->assertSame('1|-', $this->stateOf($spam), 'spam ends it');

        $anonymised = $this->insertEnquiry('anon-wait@example.com', '[["Message","private words"]]', 3);
        $site->exec('UPDATE tl_enquiries SET waiting_since = NOW() WHERE enquiry_id = ?', [$anonymised]);
        $this->adminPost('/admin.php?module=enquiries&action=anonymise', ['enquiry_id' => $site->publicId('enquiries', $anonymised)], '/admin.php?module=enquiries');
        $this->assertSame('1|-', $this->stateOf($anonymised), 'anonymising ends it');

        $waiting = $this->insertEnquiry('again@example.com', '[["Message","first"]]', 3);
        $other = $this->insertEnquiry('someone-else@example.com', '[["Message","other"]]', 3);
        $site->exec('UPDATE tl_enquiries SET waiting_since = NOW() WHERE enquiry_id IN (?, ?)', [$waiting, $other]);
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'form'");
        $site->clearPageCache();
        $visitor = $site->client();
        $page = $visitor->get('/contact');
        $names = \Talea\Tests\Site\Support\FormNames::of($page->body);
        sleep(1);
        $sent = $visitor->post('/form', ['source' => $page->field('source'), 'element' => $page->field('element'), 'back' => '/contact', 'as_time' => $page->field('as_time'), 'as_signature' => $page->field('as_signature')]
            + \Talea\Tests\Site\Support\FormNames::map(['p0' => 'Again', 'p1' => 'again@example.com', 'p3' => 'Here is the answer you asked for.', 'p4' => '1'], $names));
        $this->assertStringContainsString('result=ok', $sent->redirect);
        $this->assertSame('1|-', $this->stateOf($waiting), 'a new enquiry from the address ends it');
        $this->assertSame('3|since', $this->stateOf($other), 'another address keeps waiting');
    }

    /** A visitor's own submission to the contact form from $email; returns the redirect address. */
    private function submitFrom(string $email, string $message): string
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_ip_checks WHERE type = 'form'");
        $site->clearPageCache();
        $visitor = $site->client();
        $page = $visitor->get('/contact');
        $names = \Talea\Tests\Site\Support\FormNames::of($page->body);
        sleep(1);

        return $visitor->post('/form', ['source' => $page->field('source'), 'element' => $page->field('element'), 'back' => '/contact', 'as_time' => $page->field('as_time'), 'as_signature' => $page->field('as_signature')]
            + \Talea\Tests\Site\Support\FormNames::map(['p0' => 'Someone', 'p1' => $email, 'p3' => $message, 'p4' => '1'], $names))->redirect;
    }

    #[Depends('testSpamAnonymiseAndANewEnquiryFromTheSameAddressEndTheWait')]
    public function testSpamInTheCustomersNameDoesNotEndTheWaitButARealAnswerInAnotherCaseDoes(): void
    {
        $site = $this->site();
        foreach (['ai_key' => 'test-key-for-the-fake-provider', 'ai_provider' => 'anthropic', 'ai_model' => 'fake-model', 'spam_assistant' => '1'] as $key => $value) {
            $site->setting($key, $value);
        }
        try {
            $waiting = $this->insertEnquiry('victim@example.com', '[["Message","first"]]', 3);
            $site->exec('UPDATE tl_enquiries SET waiting_since = NOW() WHERE enquiry_id = ?', [$waiting]);
            $this->assertStringContainsString('result=ok', $this->submitFrom('victim@example.com', 'We can get you to the first page of Google.'));
            $this->assertSame('3|since', $this->stateOf($waiting), 'spam that uses the customer\'s address is not their answer');

            $this->assertStringContainsString('result=ok', $this->submitFrom('Victim@Example.com', 'Here is the answer you asked for.'));
            $this->assertSame('1|-', $this->stateOf($waiting), 'a real enquiry from the address ends the wait, whatever the case of the letters');
        } finally {
            $site->setting('spam_assistant', '0');
            $site->exec("DELETE FROM tl_settings WHERE name IN ('ai_key', 'ai_model', 'ai_provider')");
        }
    }

    #[Depends('testSpamInTheCustomersNameDoesNotEndTheWaitButARealAnswerInAnotherCaseDoes')]
    public function testMcpFiltersAndSetsWaitingAndEveryCountKeepsItOpen(): void
    {
        $site = $this->site();
        $id = $this->insertEnquiry('mcp-wait@example.com', '[["Message","for mcp"]]', 1);
        $public = $site->publicId('enquiries', $id);
        $this->assertSame(['status'], $site->mcpResult('update_enquiry', ['id' => $public, 'status' => 'waiting'])['changed']);
        $this->assertSame('3|since', $this->stateOf($id));
        $waiting = $this->mcpText('list_enquiries', ['status' => 'waiting']);
        $this->assertStringContainsString('mcp-wait@example.com', $waiting);
        $this->assertStringContainsString('"waiting_days":0', $waiting);
        $this->assertStringContainsString('"status":"waiting"', $waiting);
        $this->assertStringContainsString('mcp-wait@example.com', $this->mcpText('list_enquiries', ['status' => 'open']), 'open includes waiting');
        $this->assertStringNotContainsString('mcp-wait@example.com', $this->mcpText('list_enquiries', ['status' => 'resolved']));
        $this->assertStringContainsString('status must be', $this->mcpText('update_enquiry', ['id' => $public, 'status' => 'later']));
    }
}
