<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/** A text page opened in the builder: the builder never shows or publishes older text over newer one, and no text is lost. */
#[Group('site')]
final class BuilderPageTextTest extends SiteTestCase
{
    private function page(string $slug, string $text = 'ONE'): string
    {
        $this->site()->mcp('create_page', ['title' => ucfirst($slug), 'slug' => $slug, 'visible' => true, 'content' => '<p>' . $text . '</p>']);

        return $this->site()->publicId('pages', $this->id($slug));
    }

    private function id(string $slug): int
    {
        return (int) $this->site()->value('SELECT page_id FROM tl_pages WHERE slug = ?', [$slug]);
    }

    /** @return array<string, mixed> the data the editor gets */
    private function open(string $id): array
    {
        $response = $this->site()->admin()->get('/admin.php?module=pages&action=builder&id=' . $id);
        $this->assertSame(200, $response->status);
        $this->assertSame(1, preg_match('~<script type="application/json" id="builder-data">(.*?)</script>~s', $response->body, $m));

        return json_decode($m[1], true);
    }

    private function act(string $action, string $id, array $fields = []): Response
    {
        return $this->adminPost('/admin.php?module=pages&action=' . $action . '&id=' . $id, $fields);
    }

    private function newText(string $id, string $text): void
    {
        $this->site()->mcp('update_page', ['id' => $id, 'content' => '<p>' . $text . '</p>']);
    }

    private function draft(string $slug): string
    {
        return (string) $this->site()->value('SELECT build_draft FROM tl_pages WHERE slug = ?', [$slug]);
    }

    private function published(string $slug): string
    {
        return $this->site()->client('v' . $slug . mt_rand())->get('/' . $slug . '?v=' . mt_rand())->body;
    }

    private function versions(string $slug, string $like): int
    {
        return (int) $this->site()->value('SELECT COUNT(*) FROM tl_page_revisions WHERE page_id = ? AND text LIKE ?', [$this->id($slug), '%' . $like . '%']);
    }

    /** A person saves the draft the editor holds, unchanged. */
    private function savePerson(string $id): void
    {
        $this->assertSame(200, $this->act('build_save', $id, ['build' => json_encode($this->open($id)['build'])])->status);
    }

    public function testReopeningFollowsTextEditedOnTheSite(): void
    {
        $id = $this->page('reopen');
        $this->open($id);
        $this->adminPost('/admin.php?module=pages&action=save_text&id=' . $id, ['title' => 'Reopen', 'text' => '<p>TWO</p>', 'back' => '/reopen']);
        $this->assertStringContainsString('TWO', (string) json_encode($this->open($id)['build']));
        $this->assertStringContainsString('TWO', $this->draft('reopen'));
    }

    public function testPublishingASavedDraftKeepsTheReplacedTextOnce(): void
    {
        $id = $this->page('saved');
        $this->savePerson($id);
        $this->newText($id, 'TWO');
        $this->assertStringContainsString('ONE', (string) json_encode($this->open($id)['build']), 'a saved draft stays');
        $this->assertSame(200, $this->act('build_publish', $id)->status);
        $this->assertStringContainsString('<p>ONE</p>', $this->published('saved'));
        $this->assertSame(1, $this->versions('saved', 'TWO'));
        $count = $this->versions('saved', '');
        $this->assertSame(200, $this->act('build_publish', $id)->status);
        $this->assertSame($count, $this->versions('saved', ''), 'republishing adds no text version');
    }

    public function testMcpPublishUsesTheNewerText(): void
    {
        $id = $this->page('mcppublish');
        $this->open($id);
        $this->newText($id, 'TWO');
        $this->site()->mcp('publish_build', ['id' => $id]);
        $this->assertStringContainsString('<p>TWO</p>', $this->published('mcppublish'));
        $this->assertStringNotContainsString('<p>ONE</p>', $this->published('mcppublish'));
        $this->assertSame(1, $this->versions('mcppublish', 'TWO'), 'the replaced text is kept');
    }

    public function testMcpGetBuildUsesTheNewerText(): void
    {
        $id = $this->page('mcpget');
        $this->open($id);
        $this->newText($id, 'TWO');
        $this->assertStringContainsString('TWO', $this->site()->mcpText('get_build', ['id' => $id]));
        $this->assertStringContainsString('TWO', $this->draft('mcpget'));
    }

    public function testMcpPublishesADraftAPersonSaved(): void
    {
        $id = $this->page('mcpsaved');
        $this->savePerson($id);
        $this->newText($id, 'TWO');
        $this->site()->mcp('publish_build', ['id' => $id]);
        $this->assertStringContainsString('<p>ONE</p>', $this->published('mcpsaved'));
        $this->assertSame(1, $this->versions('mcpsaved', 'TWO'));
    }

    public function testANewTitleAloneRefreshesTheUntouchedDraft(): void
    {
        $id = $this->page('title');
        $this->open($id);
        $this->site()->mcp('update_page', ['id' => $id, 'title' => 'Renamed']);
        $this->site()->mcp('publish_build', ['id' => $id]);
        $this->assertStringContainsString('Renamed</h1>', $this->published('title'));
    }

    public function testAnEmptiedTextIsFollowedToo(): void
    {
        $id = $this->page('emptied');
        $this->open($id);
        $this->newText($id, '');
        $this->assertStringNotContainsString('ONE', (string) json_encode($this->open($id)['build']));
    }

    public function testAfterAReturnToTextTheNewDraftFollows(): void
    {
        foreach (['back' => false, 'backsaved' => true] as $slug => $saveAgain) {
            $id = $this->page($slug);
            $this->savePerson($id);
            $this->act('build_publish', $id);
            $this->act('build_text', $id, ['page_id' => $id]);
            $this->open($id);
            if ($saveAgain) {
                $this->savePerson($id);
            }
            $this->newText($id, 'TWO');
            $draft = (string) json_encode($this->open($id)['build']);
            $this->assertSame(!$saveAgain, str_contains($draft, 'TWO'), $slug);
        }
    }

    public function testReturnToTextKeepsAnUnpublishedDraft(): void
    {
        $id = $this->page('unpublished');
        $this->savePerson($id);
        $this->act('build_publish', $id);
        $build = $this->open($id)['build'];
        $this->act('build_save', $id, ['build' => str_replace('ONE', 'PENDINGEDIT', (string) json_encode($build))]);
        $this->act('build_text', $id, ['page_id' => $id]);
        $this->assertSame(1, (int) $this->site()->value('SELECT COUNT(*) FROM tl_build_revisions WHERE page_id = ? AND build LIKE ?', [$this->id('unpublished'), '%PENDINGEDIT%']));
    }

    public function testATabOpenedBeforeTheTextChangedCannotPublish(): void
    {
        $id = $this->page('tab');
        $version = $this->open($id)['version'];
        $this->newText($id, 'TWO');
        $this->assertSame(409, $this->act('build_publish', $id, ['version' => $version])->status);
        $this->assertStringContainsString('<p>TWO</p>', $this->published('tab'));
    }

    /** The version is that of the stored draft wherever it is computed: opening, saving, publishing and the answer to a conflict. */
    public function testAPageThatWasOnlyOpenedIsSavedAndPublishedWithItsVersion(): void
    {
        $id = $this->page('version');
        $opened = $this->open($id);
        $this->assertSame($opened['version'], $this->open($id)['version'], 'opening again changes nothing');
        $saved = $this->act('build_save', $id, ['build' => (string) json_encode($opened['build']), 'version' => $opened['version']]);
        $this->assertSame(200, $saved->status, $saved->body);
        $published = $this->act('build_publish', $id, ['version' => json_decode($saved->body, true)['version']]);
        $this->assertSame(200, $published->status, $published->body);

        $untouched = $this->page('versionuntouched');
        $published = $this->act('build_publish', $untouched, ['version' => $this->open($untouched)['version']]);
        $this->assertSame(200, $published->status, $published->body);
    }

    public function testAConflictAnswerHoldsTheNewerTextWithoutTheMarker(): void
    {
        $id = $this->page('answer');
        $opened = $this->open($id);
        $this->newText($id, 'TWO');
        $conflict = $this->act('build_save', $id, ['build' => (string) json_encode($opened['build']), 'version' => $opened['version']]);
        $this->assertSame(409, $conflict->status);
        $this->assertStringContainsString('TWO', $conflict->body);
        $this->assertStringNotContainsString('from_text', $conflict->body);
        $answer = json_decode($conflict->body, true);
        $this->assertSame($this->open($id)['version'], $answer['version']);
        $newer = $this->act('build_save', $id, ['build' => (string) json_encode($answer['build']), 'version' => $answer['version']]);
        $this->assertSame(200, $newer->status, $newer->body);
        $this->assertSame(200, $this->act('build_publish', $id, ['version' => json_decode($newer->body, true)['version']])->status);
        $this->assertStringContainsString('TWO', $this->published('answer'));
    }

    public function testADraftSavedWithOlderContentStays(): void
    {
        $id = $this->page('older');
        $old = $this->open($id)['build'];
        $this->newText($id, 'TWO');
        $this->open($id);
        $this->assertSame(200, $this->act('build_save', $id, ['build' => (string) json_encode($old)])->status);
        $this->newText($id, 'THREE');
        $this->assertStringContainsString('ONE', (string) json_encode($this->open($id)['build']));
    }

    public function testATranslationCopyIsNotReplacedByItsOwnText(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $id = $this->page('copied');
        $this->open($id);
        $this->newText($id, 'TWO');
        $this->site()->mcp('create_page', ['title' => 'Kopie', 'slug' => 'kopie', 'language' => 'de', 'translation_of' => $id, 'copy_build' => true]);
        $copy = $this->site()->publicId('pages', $this->id('kopie'));
        $this->assertStringContainsString('TWO', $this->draft('kopie'), 'the copy starts from the present text of the original');
        $this->newText($copy, 'DEUTSCH');
        $this->assertStringContainsString('TWO', (string) json_encode($this->open($copy)['build']));
    }

    public function testTheMarkerDoesNotLeak(): void
    {
        $id = $this->page('leak');
        $this->assertStringNotContainsString('from_text', (string) json_encode($this->open($id)));
        $this->assertStringNotContainsString('from_text', $this->site()->mcpText('get_build', ['id' => $id]));
        $this->assertStringNotContainsString('from_text', $this->site()->admin()->get('/admin.php?module=pages&action=export&id=' . $id)->body);
        $this->site()->mcp('publish_build', ['id' => $id]);
        $this->assertStringNotContainsString('from_text', (string) $this->site()->value('SELECT build FROM tl_pages WHERE slug = ?', ['leak']));
    }

    public function testARegeneratedStatementKeepsTextAndBuild(): void
    {
        $generate = fn () => $this->adminPost('/admin.php?module=settings&action=accessibility_statement', ['tab' => 'cookies'], '/admin.php?module=settings&tab=cookies');
        $generate();
        $id = $this->id('accessibility-statement');
        $public = $this->site()->publicId('pages', $id);
        $this->site()->exec("UPDATE tl_pages SET text = '<p>OWNTEXT</p>', build = REPLACE(build, 'EN 301 549', 'OWNBUILD') WHERE page_id = ?", [$id]);
        $generate();
        $this->assertSame(1, $this->versions('accessibility-statement', 'OWNTEXT'));
        $this->assertSame(1, (int) $this->site()->value('SELECT COUNT(*) FROM tl_build_revisions WHERE page_id = ? AND build LIKE ?', [$id, '%OWNBUILD%']), $public);
    }

    public function testAHealedLinkKeepsTheTextAndTheDraftStillFollows(): void
    {
        $this->page('target');
        $id = $this->page('linking', '<a href="/target">ONE</a>');
        $this->open($id);
        $this->site()->mcp('update_page', ['id' => $this->site()->publicId('pages', $this->id('target')), 'slug' => 'moved']);
        $this->assertSame(1, $this->versions('linking', 'href="/target"'), 'the text before the healing is kept');
        $this->newText($id, 'TWO');
        $this->assertStringContainsString('TWO', (string) json_encode($this->open($id)['build']));
    }

    public function testAReadOnlyConnectionReadsTheNewerTextWithoutWriting(): void
    {
        $id = $this->page('readonly');
        $this->open($id);
        $this->newText($id, 'TWO');
        $before = $this->draft('readonly');
        $this->site()->exec("UPDATE tl_api_tokens SET access = 'read'");
        try {
            $this->assertStringContainsString('TWO', $this->site()->mcpText('get_build', ['id' => $id]));
            $this->assertSame($before, $this->draft('readonly'));
        } finally {
            $this->site()->exec("UPDATE tl_api_tokens SET access = 'full'");
        }
    }

    public function testAClaudeSessionThatPublishedCanBeUndone(): void
    {
        $id = $this->page('undo');
        $this->open($id);
        $this->newText($id, 'TWO');
        $this->site()->exec("UPDATE tl_agent_sessions SET last_at = '2000-01-01 00:00:00'");
        $this->site()->mcp('publish_build', ['id' => $id]);
        $session = (int) $this->site()->value('SELECT MAX(id) FROM tl_agent_sessions');
        $text = $this->site()->mcpConfirmedText('undo_agent_session', ['id' => $session, 'confirm' => true]);
        $this->assertStringContainsString('"conflicts":[]', $text);
        $this->assertStringContainsString('"untracked":[]', $text);
        $this->assertSame('<p>TWO</p>', (string) $this->site()->value('SELECT text FROM tl_pages WHERE slug = ?', ['undo']));
    }
}
