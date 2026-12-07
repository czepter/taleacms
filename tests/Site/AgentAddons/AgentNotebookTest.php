<?php

declare(strict_types=1);

namespace Talea\Tests\Site\AgentAddons;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** The agent notebook over MCP, in the admin and in the export (was: section 87, 2.15). The tests run in order and build on each other. */
#[Group('site')]
final class AgentNotebookTest extends SiteTestCase
{
    use AgentHelpers;

    private static int $before = 0;
    private static int $note = 0;
    private static int $pinned = 0;
    private static int $adminNote = 0;

    public function testClaudeWritesAndChangesNotes(): void
    {
        self::$before = (int) $this->pick($this->mcpData('site_info'), 'notebook_count');

        $written = $this->mcpData('write_notebook', ['topic' => 'style', 'title' => 'Never the word cheap', 'text' => 'We write “affordable” or “good value”, never “cheap” – the client’s decision of 3 Oct 2026.']);
        self::$note = (int) $this->pick($written, 'note', 'id');
        $this->assertSame('id|test|style|', ((self::$note > 0) ? 'id' : '') . '|' . $this->pick($written, 'note', 'author') . '|' . $this->pick($written, 'note', 'topic') . '|' . $this->pick($written, 'note', 'pinned'), 'notebook: Claude writes a note; the author is the name of its connection');

        $second = $this->mcpData('write_notebook', ['topic' => 'credits', 'title' => 'Photos from 2024', 'text' => 'The photos in the References section were taken by the in-house team, without a credit.']);
        self::$pinned = (int) $this->pick($second, 'note', 'id');
        $changed = $this->mcpData('write_notebook', ['id' => self::$pinned, 'pinned' => true]);
        $this->assertSame('Photos from 2024|1|credits', $this->pick($changed, 'note', 'title') . '|' . $this->pick($changed, 'note', 'pinned') . '|' . $this->pick($changed, 'note', 'topic'), 'notebook: a change by id keeps the other fields and pins the note');
    }

    public function testReadingSearchingAndFilteringNotes(): void
    {
        $all = $this->mcpData('read_notebook');
        $this->assertSame(self::$pinned . '|' . self::$note . '|' . (self::$before + 2), $this->pick($all, 'notes', 0, 'id') . '|' . $this->pick($all, 'notes', 1, 'id') . '|' . $this->pick($all, 'count'), 'notebook: pinned first, then the most recently changed');

        $found = $this->mcpData('read_notebook', ['search' => 'cheap']);
        $this->assertSame('1|' . self::$note, $this->pick($found, 'count') . '|' . $this->pick($found, 'notes', 0, 'id'), 'notebook: search in the title and text');

        $topic = $this->mcpData('read_notebook', ['topic' => 'credits']);
        $this->assertSame('1|credits', $this->pick($topic, 'count') . '|' . $this->pick($topic, 'notes', 0, 'topic'), 'notebook: filter by topic');
    }

    public function testInvalidNotesAreRefused(): void
    {
        $this->assertStringContainsString('must be one of', $this->mcpRawText('write_notebook', ['topic' => 'pricing', 'title' => 'x', 'text' => 'y']), 'notebook: an unknown topic is refused');
        $this->assertStringContainsString('needs a text', $this->mcpRawText('write_notebook', ['title' => 'Bez textu']), 'notebook: a note without a text is refused');
    }

    public function testSiteInfoAndServerInstructionsMentionTheNotebook(): void
    {
        $info = $this->mcpData('site_info');
        $this->assertSame((self::$before + 2) . '|Photos from 2024', $this->pick($info, 'notebook_count') . '|' . $this->pick($info, 'notebook_pinned', 0), 'notebook: site_info counts the notes and names the pinned ones');

        $initialize = json_encode($this->site()->mcpRaw('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('read_notebook before larger changes', (string) $initialize, 'notebook: the server instructions tell Claude to read the notebook and write decisions down');
    }

    public function testReadingNeedsTheNotebookSection(): void
    {
        $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'name' => 'No notes', 'username' => 'nonotes', 'password' => $this->site()->password, 'admin' => 1, 'manual' => 1, 'modules' => ['pages']]);
        $token = $this->tokenOf('nonotes', 'no notes', 'f');
        $this->assertStringContainsString('no access to the Notebook', $this->mcpRawText('read_notebook', [], $token), 'notebook: reading needs the Notebook section, like writing');
        $info = $this->mcpData('site_info', [], $token);
        $this->assertSame([(string) (self::$before + 2), '[]'], [$this->pick($info, 'notebook_count'), $this->pick($info, 'notebook_pinned')], 'notebook: site_info names no pinned titles to a user without the section');
    }

    public function testTheAdminListsSearchesAndFiltersNotes(): void
    {
        $list = $this->assertPage('/admin.php?module=notebook', 200, 'Photos from 2024', message: 'notebook: the admin list by topic with the pinned note first');
        preg_match_all('/Photos from 2024|Never the word cheap/', $list->body, $matches);
        $this->assertSame('Photos from 2024|1', $matches[0][0] . '|' . $this->lines('>Never the word cheap</a>', $list->body), 'notebook: the pinned note is above the newer one in the admin');

        $search = $this->assertPage('/admin.php?module=notebook&search=cheap', 200, 'Never the word cheap', message: 'notebook: search in the admin');
        $this->assertStringNotContainsString('Photos from 2024', $search->body, 'notebook: the search does not list the other note');

        $this->assertPage('/admin.php?module=notebook&topic=credits', 200, 'Photos from 2024', message: 'notebook: the admin filter by topic');
    }

    public function testNotesFromTheAdminCarryTheUsersNameAndCanBePinnedAndEdited(): void
    {
        $this->adminPost('/admin.php?module=notebook&action=save', ['id' => 0, 'topic' => 'decisions', 'title' => 'Client is sensitive about the About us page', 'text' => 'The About us texts are approved by the director personally.']);
        self::$adminNote = (int) $this->sq("SELECT id FROM tl_notebook WHERE title LIKE 'Client is sensitive%'");
        $this->assertGreaterThan(0, self::$adminNote);
        $this->assertSame('decisions|Tester|0', $this->sq("SELECT CONCAT(topic, '|', author, '|', pinned) FROM tl_notebook WHERE id = ?", [self::$adminNote]), 'notebook: a note from the admin carries the user\'s name as its author');

        $this->adminPost('/admin.php?module=notebook&action=pin', ['id' => self::$adminNote]);
        $this->assertSame('1', $this->sq('SELECT pinned FROM tl_notebook WHERE id = ?', [self::$adminNote]), 'notebook: one click pins the note');

        $this->adminPost('/admin.php?module=notebook&action=save', ['id' => self::$adminNote, 'topic' => 'decisions', 'title' => 'Client is sensitive about the About us page', 'text' => 'The About us texts are approved by the director personally – even small changes.', 'pinned' => 1]);
        $this->assertPage('/admin.php?module=notebook&action=edit&id=' . self::$adminNote, 200, 'even small changes', message: 'notebook: the edit form shows the changed text');
    }

    public function testTheSiteExportCarriesTheNotes(): void
    {
        $this->adminPost('/admin.php?module=transfer&action=export', [], '/admin.php?module=transfer');
        $page = $this->site()->admin()->get('/admin.php?module=transfer');
        $this->assertSame(1, preg_match('/export-[0-9a-z-]+\.[a-z]*/', $page->body, $m), 'the export appears in the list');
        $file = $m[0];
        $download = $this->site()->admin()->postAdmin('/admin.php?module=transfer&action=download', ['file' => $file]);

        $json = $download->body;
        if (str_ends_with($file, '.zip')) {
            $archive = $this->site()->workDir('export') . '/' . $file;
            file_put_contents($archive, $download->body);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($archive), 'the export opens as a zip');
            $json = (string) $zip->getFromName('content.json');
            $zip->close();
        }

        $this->assertStringContainsString('"notebook":[', $json, 'notebook: the site export carries the notes');
        $this->assertStringContainsString('Client is sensitive about the About us page', $json, 'notebook: the exported notes include the admin note');
    }

    public function testNotesAreDeletedInTheAdminAndOverMcp(): void
    {
        $this->adminPost('/admin.php?module=notebook&action=delete', ['id' => self::$adminNote], '/admin.php?module=notebook');
        $deleted = $this->mcpData('delete_notebook_entry', ['id' => self::$note]);

        $this->assertSame(
            '0|' . (self::$before + 1) . '|,test',
            $this->sq('SELECT COUNT(*) FROM tl_notebook WHERE id IN (?, ?)', [self::$note, self::$adminNote]) . '|' . $this->pick($deleted, 'count') . '|' . $this->sq("SELECT GROUP_CONCAT(DISTINCT via ORDER BY via) FROM tl_change_log WHERE module = 'notebook' AND action = 'delete'"),
            'notebook: deleted in the admin and over MCP; the change log names both',
        );
        $this->assertStringContainsString('does not exist', $this->mcpRawText('delete_notebook_entry', ['id' => 999999]), 'notebook: deleting a note that does not exist is an error');
    }

    public function testADraftsOnlyConnectionProposes(): void
    {
        $drafts = $this->draftsToken();
        $full = $this->mcpData('write_notebook', ['topic' => 'decisions', 'title' => 'A decision of the owner', 'text' => 'Kept by a full connection.']);
        $own = (int) $this->pick($full, 'note', 'id');

        $written = $this->mcpData('write_notebook', ['topic' => 'todo', 'title' => 'Maybe rename the menu', 'text' => 'Idea from a drafts-only connection.', 'pinned' => true], $drafts);
        $proposal = (int) $this->pick($written, 'note', 'id');
        $this->assertSame('1|', $this->pick($written, 'note', 'proposal') . '|' . $this->pick($written, 'note', 'pinned'), 'a drafts-only connection proposes, and a proposal is never pinned');
        $this->assertStringContainsString('proposal', $this->pick($written, 'next'));

        $read = $this->mcpData('read_notebook');
        $notes = array_column($read['notes'], null, 'id');
        $this->assertTrue($notes[$proposal]['proposal']);
        $this->assertFalse($notes[$own]['proposal']);
        $this->assertStringContainsString('proposal: true', (string) $read['next']);
        $this->assertNotContains('Maybe rename the menu', (array) ($this->mcpData('site_info')['notebook_pinned'] ?? []));

        $this->assertStringContainsString('changes only the notes it proposed', $this->mcpRawText('write_notebook', ['id' => $own, 'text' => 'Overwritten'], $drafts), 'it cannot change a note of a person or a full connection');
        $this->assertStringNotContainsString('Overwritten', $this->sq('SELECT text FROM tl_notebook WHERE id = ?', [$own]));
        $again = $this->mcpData('write_notebook', ['id' => $proposal, 'text' => 'Changed idea.'], $drafts);
        $this->assertSame('1', $this->pick($again, 'note', 'proposal'), 'it may change its own proposal');

        $edited = $this->mcpData('write_notebook', ['id' => $proposal, 'pinned' => true]);
        $this->assertSame('1|', $this->pick($edited, 'note', 'proposal') . '|' . $this->pick($edited, 'note', 'pinned'), 'a full connection editing a proposal leaves it a proposal');

        $this->assertStringContainsString('notebook_proposals', (string) json_encode($this->mcpData('list_pending_review')), 'Waiting for you lists it');
        $this->assertStringContainsString('Proposed by', $this->site()->admin()->get('/admin.php?module=notebook&action=edit&id=' . $proposal)->body, 'the edit page says who proposed it');

        $this->adminPost('/admin.php?module=notebook&action=save', ['id' => $proposal, 'topic' => 'todo', 'title' => 'Maybe rename the menu', 'text' => 'Accepted by a person.'], '/admin.php?module=notebook&action=edit&id=' . $proposal);
        $this->assertSame('0', $this->sq('SELECT proposal FROM tl_notebook WHERE id = ?', [$proposal]), 'saving it in the administration makes it a note');
        $this->assertStringNotContainsString('Proposed by', $this->site()->admin()->get('/admin.php?module=notebook&action=edit&id=' . $proposal)->body);
    }
}
