<?php

declare(strict_types=1);

namespace Talea\Tests\Site\AgentAddons;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Undoing a whole Claude session (was: section 91, 2.17). The tests run in order. */
#[Group('site')]
final class UndoClaudeSessionTest extends SiteTestCase
{
    use AgentHelpers;

    private static int $old = 0;
    private static int $new = 0;
    private static int $conflict = 0;
    private static int $session = 0;

    private function newSession(): void
    {
        $this->site()->exec("UPDATE tl_agent_sessions SET last_at = '2000-01-01 00:00:00'");
    }

    public function testASessionListsItsChangesAndToolsAndUndoNeedsConfirmation(): void
    {
        $this->newSession();
        self::$old = $this->firstId($this->mcpText('create_page', ['title' => 'Undo original', 'visible' => false]));
        $this->newSession();
        $this->site()->mcp('update_page', ['id' => $this->site()->publicId('pages', self::$old), 'title' => 'Changed by Claude']);
        $this->site()->mcp('save_build', ['id' => $this->site()->publicId('pages', self::$old), 'build' => ['v' => 1, 'children' => [['type' => 'heading', 'content' => ['text' => 'Draft by Claude']]]]]);
        self::$new = $this->firstId($this->mcpText('create_page', ['title' => 'Undo new page', 'visible' => false]));
        self::$conflict = $this->firstId($this->mcpText('create_page', ['title' => 'Undo conflict', 'visible' => false]));
        $this->site()->exec("UPDATE tl_pages SET title = 'Edited by a person' WHERE page_id = ?", [self::$conflict]);
        self::$session = (int) $this->sq('SELECT MAX(id) FROM tl_agent_sessions');

        $sessions = $this->mcpText('list_agent_sessions', ['limit' => 3]);
        $this->assertStringContainsString('"id":' . self::$session . ',', $sessions, 'undo: the session is listed');
        $this->assertStringContainsString('save_build', $sessions, 'undo: the session lists its changes and tools');

        $this->assertStringContainsString('confirm=true', $this->mcpRawText('undo_agent_session', ['id' => self::$session]), 'undo: needs an explicit confirmation');
    }

    public function testUndoRestoresWhatClaudeChangedAndKeepsWhatAPersonEdited(): void
    {
        $text = $this->site()->mcpConfirmedText('undo_agent_session', ['id' => self::$session, 'confirm' => true]);

        $this->assertSame(
            'Undo original|1|0|Edited by a person|1',
            $this->sq("SELECT CONCAT(title, '|', build_draft IS NULL) FROM tl_pages WHERE page_id = ?", [self::$old]) . '|' . $this->sq('SELECT COUNT(*) FROM tl_pages WHERE page_id = ?', [self::$new]) . '|' . $this->sq('SELECT title FROM tl_pages WHERE page_id = ?', [self::$conflict]) . '|' . $this->lines('"conflicts":[{"table":"pages"', $text),
            'undo: the original page has its title and no build again, the new page is gone, the page a person edited since stays and is reported',
        );
    }

    public function testAnUndoneSessionTakesTheRowsItLeftOnceMoreAndTheChangeLogSaysHowMany(): void
    {
        $this->assertSame('1', $this->sq('SELECT undone_at IS NOT NULL FROM tl_agent_sessions WHERE id = ?', [self::$session]), 'undo: the session is marked undone');
        $this->assertStringContainsString('"rows_left":1', $this->mcpText('list_agent_sessions', ['limit' => 3]), 'undo: the session says one row is left');
        $this->assertPage('/admin.php?module=changelog&action=sessions', 200, ['/admin/changelog/undo', '1 rows left'], message: 'undo: the change log lists the session with the button and the rows left');

        $text = $this->site()->mcpConfirmedText('undo_agent_session', ['id' => self::$session, 'confirm' => true, 'force' => true]);

        $this->assertStringContainsString('"conflicts":[]', $text, 'undo: force takes the changed page');
        $this->assertSame('0', $this->sq('SELECT COUNT(*) FROM tl_pages WHERE page_id = ?', [self::$conflict]));
        $this->assertStringContainsString('already undone', (string) json_encode($this->site()->mcpConfirmed('undo_agent_session', ['id' => self::$session, 'confirm' => true])), 'undo: with nothing left it cannot be undone twice');
    }

    public function testTheChangeLogGroupsTheConflictsOfAnUndoByReason(): void
    {
        $this->newSession();
        $changed = $this->firstId($this->mcpText('create_page', ['title' => 'Grouped changed', 'visible' => false]));
        $parent = $this->firstId($this->mcpText('create_page', ['title' => 'Grouped parent', 'visible' => false]));
        $this->site()->exec("UPDATE tl_pages SET title = 'Edited by a person' WHERE page_id = ?", [$changed]);
        $this->site()->exec('UPDATE tl_pages SET parent_id = ? WHERE page_id = ?', [$parent, self::$old]);
        $session = $this->sq('SELECT MAX(id) FROM tl_agent_sessions');
        $admin = $this->site()->admin();
        $csrf = $admin->get('/admin.php?module=changelog&action=sessions')->csrf();

        $admin->post('/admin.php?module=changelog&action=undo', ['_csrf' => $csrf, 'id' => $session]);
        $page = $admin->get('/admin.php?module=changelog&action=sessions');

        $this->assertStringContainsString('Also overwrite later changes” to put them back too', $page->body);
        $this->assertStringContainsString('other content depends on them', $page->body);
        $this->assertStringContainsString('2 rows left', $page->body);
        $this->site()->exec('UPDATE tl_pages SET parent_id = NULL WHERE page_id = ?', [self::$old]);
    }

    public function testAnAddressSomethingElseUsesNowIsReported(): void
    {
        $this->newSession();
        $page = $this->firstId($this->mcpText('create_page', ['title' => 'Address holder', 'slug' => 'undo-address', 'visible' => false]));
        $this->newSession();
        $this->site()->mcp('update_page', ['id' => $this->site()->publicId('pages', $page), 'slug' => 'undo-address-moved']);
        $session = (int) $this->sq('SELECT MAX(id) FROM tl_agent_sessions');
        $this->newSession();
        $this->mcpText('create_page', ['title' => 'Address taker', 'slug' => 'undo-address', 'visible' => false]);

        $text = $this->site()->mcpConfirmedText('undo_agent_session', ['id' => $session, 'confirm' => true, 'force' => true]);

        $this->assertStringContainsString('its address or name is used by another row', $text);
        $this->assertSame('undo-address-moved|Address taker', $this->sq('SELECT slug FROM tl_pages WHERE page_id = ?', [$page]) . '|' . $this->sq("SELECT title FROM tl_pages WHERE slug = 'undo-address'"));

        $admin = $this->site()->admin();
        $csrf = $admin->get('/admin.php?module=changelog&action=sessions')->csrf();
        $admin->post('/admin.php?module=changelog&action=undo', ['_csrf' => $csrf, 'id' => $session, 'force' => '1']);
        $body = $admin->get('/admin.php?module=changelog&action=sessions')->body;

        $this->assertStringContainsString('something else uses their address or name now. Change that address first, then undo again.', $body);
    }

    public function testDeletingACollectionSaysItsItemsAreGoneForGoodAndSoDoesTheUndo(): void
    {
        $this->newSession();
        $this->mcpText('create_collection', ['name' => 'Undo things', 'slug' => 'undo-things', 'fields' => [['key' => 'note', 'label' => 'Note', 'type' => 'text']]]);
        $this->newSession();
        $this->mcpText('save_collection_item', ['collection' => 'undo-things', 'name' => 'One']);
        $this->newSession();

        $deleted = $this->site()->mcpConfirmedText('delete_collection', ['collection' => 'undo-things']);

        $this->assertStringContainsString('"items_deleted":1', $deleted);
        $this->assertStringContainsString('cannot be brought back', $deleted);
        $text = $this->site()->mcpConfirmedText('undo_agent_session', ['id' => (int) $this->sq('SELECT MAX(id) FROM tl_agent_sessions'), 'confirm' => true]);
        $this->assertStringContainsString('1 items and 0 templates were deleted for good with the collection', $text);
        $this->assertSame('1|0', $this->sq("SELECT COUNT(*) FROM tl_collections WHERE slug = 'undo-things'") . '|' . $this->sq("SELECT COUNT(*) FROM tl_collection_items WHERE name = 'One'"));
    }
}
