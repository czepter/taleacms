<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsB;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/** Saved replies (#364): one list per language version, 30 at most, written by administrators and editors, filled in for an enquiry, read by Claude. */
#[Group('site')]
final class SavedRepliesTest extends SiteTestCase
{
    use Helpers;

    private function save(string $name, string $body, string $language = '', string $reply = ''): void
    {
        $this->adminPost('/admin.php?module=enquiries&action=reply_save', ['language' => $language, 'reply' => $reply, 'name' => $name, 'body' => $body], '/admin.php?module=enquiries&action=replies');
    }

    public function testAnAdministratorWritesAReplyAndTheListShowsIt(): void
    {
        $site = $this->site();
        $site->setting('company_name', 'Window Works Ltd');
        $this->save('Quote asked', "Hello {name},\n\nthank you for asking about {topic}. – {company}");
        $this->assertSame('1', (string) $site->value('SELECT COUNT(*) FROM tl_saved_replies'));
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $site->value('SELECT public_id FROM tl_saved_replies'));
        $page = $this->assertPage('/admin.php?module=enquiries&action=replies', 200, ['Quote asked', '{company}', 'Saved replies']);
        $this->assertStringContainsString('1 of 30', $page->body);

        $public = (string) $site->value('SELECT public_id FROM tl_saved_replies');
        $this->save('Quote asked (new)', 'Changed {name}', '', $public);
        $this->assertSame('Quote asked (new)', (string) $site->value('SELECT name FROM tl_saved_replies'));
        $this->save('', 'no name');
        $this->assertSame('1', (string) $site->value('SELECT COUNT(*) FROM tl_saved_replies'), 'a reply needs a name and a text');
        $this->save('Quote asked', "Hello {name},\n\nthank you for asking about {topic}. – {company}", '', $public);
    }

    #[Depends('testAnAdministratorWritesAReplyAndTheListShowsIt')]
    public function testUsingAReplyFillsNameTopicAndCompanyIntoTheDraft(): void
    {
        $site = $this->site();
        $site->exec("INSERT INTO tl_enquiries (created_at, form, source, page, topic, email, data, status) VALUES (NOW(), 'Contact', 'page:1', '/contact', 'Oak windows', 'anna@example.org', ?, 0)",
            [json_encode([['Your name', 'Anna Weber', 'name' => 'who'], ['Message', 'How much for 12 windows? We would like a quote this month.']])]);
        $id = (int) $site->pdo->lastInsertId();
        $enquiry = $site->publicId('enquiries', $id);
        $this->assertPage('/admin.php?module=enquiries', 200, '/admin/enquiries/replies', message: 'the list links to the saved replies');
        $detail = $this->assertPage('/admin.php?module=enquiries&action=detail&id=' . $enquiry, 200, ['Saved reply', 'Quote asked', 'Fill the drafted reply']);
        $this->assertStringNotContainsString('data-confirm="Replace', $detail->body, 'no draft to replace yet');

        $this->adminPost('/admin.php?module=enquiries&action=reply_use', ['id' => $enquiry, 'reply' => (string) $site->value('SELECT public_id FROM tl_saved_replies')], '/admin.php?module=enquiries&action=detail&id=' . $enquiry);
        $this->assertSame("Hello Anna Weber,\n\nthank you for asking about Oak windows. – Window Works Ltd", (string) $site->value('SELECT suggested_reply FROM tl_enquiries WHERE enquiry_id = ?', [$id]));
        $this->assertStringContainsString('Replace the drafted reply with the saved reply?', $this->assertPage('/admin.php?module=enquiries&action=detail&id=' . $enquiry)->body, 'a draft that is there is not replaced without asking');
    }

    #[Depends('testUsingAReplyFillsNameTopicAndCompanyIntoTheDraft')]
    public function testThereAreAtMostThirtyPerLanguageAndAnotherLanguageHasItsOwnList(): void
    {
        $site = $this->site();
        for ($i = 2; $i <= 33; $i++) {
            $this->save('Reply ' . $i, 'Text ' . $i);
        }
        $this->assertSame('30', (string) $site->value("SELECT COUNT(*) FROM tl_saved_replies WHERE language = ''"), 'the default language stops at 30');
        $site->setting('additional_languages', 'de');
        $this->save('Angebot', 'Guten Tag {name}', 'de');
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_saved_replies WHERE language = 'de'"), 'another language has its own list');
        $this->save('Nope', 'x', 'fr');
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_saved_replies WHERE language = 'fr'"), 'a language the site does not have takes none');
    }

    #[Depends('testThereAreAtMostThirtyPerLanguageAndAnotherLanguageHasItsOwnList')]
    public function testClaudeReadsThemAndHasNoWayToChangeThem(): void
    {
        $site = $this->site();
        $all = $site->mcpResult('list_saved_replies', []);
        $this->assertCount(31, $all['replies']);
        $this->assertSame(['{name}', '{topic}', '{company}'], $all['placeholders']);
        $this->assertSame('Angebot', $site->mcpResult('list_saved_replies', ['language' => 'de'])['replies'][0]['name']);
        $this->assertSame('Quote asked', $all['replies'][0]['name']);

        $tools = json_encode($site->mcpResult('find_tools', ['query' => 'saved replies']) ?? []);
        $this->assertStringNotContainsString('save_saved_reply', (string) $tools);
        $catalog = (string) file_get_contents(TALEA_ROOT . '/tools/contracts/mcp-tools.json');
        $this->assertSame(0, preg_match('/"(save|update|delete)_(saved_)?repl/', $catalog), 'no tool writes them');
        $this->assertStringContainsString('"list_saved_replies"', $catalog);
    }

    #[Depends('testClaudeReadsThemAndHasNoWayToChangeThem')]
    public function testDeletingAReplyThatIsNotThereSaysSoInsteadOfClaimingItWasDeleted(): void
    {
        $site = $this->site();
        $this->adminPost('/admin.php?module=enquiries&action=reply_delete', ['reply' => '00000000-0000-4000-8000-000000000000'], '/admin.php?module=enquiries&action=replies');
        $page = $site->admin()->get('/admin.php?module=enquiries&action=replies')->body;
        $this->assertStringContainsString('The saved reply does not exist.', $page);
        $this->assertStringNotContainsString('The saved reply was deleted.', $page);

        $public = (string) $site->value("SELECT public_id FROM tl_saved_replies WHERE language = 'de' LIMIT 1");
        $this->adminPost('/admin.php?module=enquiries&action=reply_delete', ['reply' => $public, 'language' => 'de'], '/admin.php?module=enquiries&action=replies');
        $this->assertStringContainsString('The saved reply was deleted.', $site->admin()->get('/admin.php?module=enquiries&action=replies&language=de')->body);
        $this->assertSame('0', (string) $site->value("SELECT COUNT(*) FROM tl_saved_replies WHERE language = 'de'"));
    }
}
