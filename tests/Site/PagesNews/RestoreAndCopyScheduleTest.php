<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A schedule belongs to the page or item it was set on: what comes back from the trash, or is copied, stays hidden until a person
 * publishes it – the scheduled-publishing job (Core\Notifications::process) never does it on its own.
 */
#[Group('site')]
final class RestoreAndCopyScheduleTest extends SiteTestCase
{
    private const string PAST = '2020-01-02 03:04:00';

    public function testAPageRestoredInTheAdministrationKeepsNoSchedule(): void
    {
        $id = $this->trashedScheduledPage('admin-restore');

        $this->adminPost('/admin.php?module=pages&action=restore', ['page_id' => $this->site()->publicId('pages', $id)]);
        $this->runTheSchedule();

        $this->assertSame('hidden, no schedule, not trashed', $this->state('pages', 'page_id', $id));
    }

    public function testAPageRestoredOverMcpKeepsNoSchedule(): void
    {
        $id = $this->trashedScheduledPage('mcp-restore');

        $this->site()->mcpResult('restore_from_trash', ['type' => 'page', 'id' => $this->site()->publicId('pages', $id)]);
        $this->runTheSchedule();

        $this->assertSame('hidden, no schedule, not trashed', $this->state('pages', 'page_id', $id));
    }

    public function testACollectionItemRestoredInTheAdministrationKeepsNoSchedule(): void
    {
        [$collection, $id] = $this->trashedScheduledItem('admin-items');

        $this->adminPost('/admin.php?module=collections&action=restore_item', ['collection_id' => $collection, 'item_id' => $this->site()->publicId('collection_items', $id)]);
        $this->runTheSchedule();

        $this->assertSame('hidden, no schedule, not trashed', $this->state('collection_items', 'item_id', $id));
    }

    public function testACollectionItemRestoredOverMcpKeepsNoSchedule(): void
    {
        [, $id] = $this->trashedScheduledItem('mcp-items');

        $this->site()->mcpResult('restore_from_trash', ['type' => 'collection_item', 'id' => $this->site()->publicId('collection_items', $id)]);
        $this->runTheSchedule();

        $this->assertSame('hidden, no schedule, not trashed', $this->state('collection_items', 'item_id', $id));
    }

    public function testACopyOfAScheduledPageIsNotScheduled(): void
    {
        $original = $this->scheduledPage('to-copy');

        $this->adminPost('/admin.php?module=pages&action=duplicate', ['page_id' => $this->site()->publicId('pages', $original)]);
        $copy = (int) $this->site()->value('SELECT page_id FROM tl_pages WHERE slug = ?', ['to-copy-copy']);
        $this->assertGreaterThan(0, $copy, 'the copy was made');
        $this->theScheduledTimePasses();
        $this->runTheSchedule();

        $this->assertSame('visible, no schedule, not trashed', $this->state('pages', 'page_id', $original), 'the original goes live');
        $this->assertSame('hidden, no schedule, not trashed', $this->state('pages', 'page_id', $copy), 'the copy does not');
    }

    public function testACopyOfAScheduledItemIsNotScheduled(): void
    {
        [$collection, $original] = $this->scheduledItem('copied-items');

        $this->adminPost('/admin.php?module=collections&action=duplicate_item', ['collection_id' => $collection, 'item_id' => $this->site()->publicId('collection_items', $original)]);
        $copy = (int) $this->site()->value('SELECT MAX(item_id) FROM tl_collection_items');
        $this->assertGreaterThan($original, $copy, 'the copy was made');
        $this->theScheduledTimePasses();
        $this->runTheSchedule();

        $this->assertSame('visible, no schedule, not trashed', $this->state('collection_items', 'item_id', $original));
        $this->assertSame('hidden, no schedule, not trashed', $this->state('collection_items', 'item_id', $copy));
    }

    public function testATranslationCopiedFromAScheduledPageIsNotScheduled(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $original = $this->scheduledPage('to-translate');

        $this->site()->mcpResult('create_page', ['title' => 'Kopie', 'slug' => 'kopie', 'language' => 'de',
            'translation_of' => $this->site()->publicId('pages', $original), 'copy_build' => true]);
        $copy = (int) $this->site()->value('SELECT page_id FROM tl_pages WHERE slug = ?', ['kopie']);
        $this->assertGreaterThan(0, $copy, 'the translation was made');
        $this->theScheduledTimePasses();
        $this->runTheSchedule();

        $this->assertSame('hidden, no schedule, not trashed', $this->state('pages', 'page_id', $copy));
    }

    public function testARestoreRequestForALivePageLeavesItVisible(): void
    {
        $id = (int) $this->site()->value('SELECT page_id FROM tl_pages WHERE slug = ?', ['about-us']);
        $public = $this->site()->publicId('pages', $id);

        $this->adminPost('/admin.php?module=pages&action=restore', ['page_id' => $public]);
        $this->site()->mcpResult('restore_from_trash', ['type' => 'page', 'id' => $public]);

        $this->assertSame('visible, no schedule, not trashed', $this->state('pages', 'page_id', $id));
    }

    public function testAPublishedNewsItemRestoredOverMcpIsADraft(): void
    {
        $id = (int) $this->site()->value('SELECT news_id FROM tl_news WHERE slug = ?', ['our-new-website-is-live']);
        $public = $this->site()->publicId('news', $id);

        $this->site()->mcpResult('trash_news', ['id' => $public]);
        $this->site()->mcpResult('restore_from_trash', ['type' => 'news', 'id' => $public]);

        $this->assertSame('hidden', (int) $this->site()->value('SELECT CASE WHEN visible = TRUE THEN 1 ELSE 0 END FROM tl_news WHERE news_id = ?', [$id]) === 1 ? 'visible' : 'hidden');
        $this->assertNull($this->site()->value('SELECT deleted_at FROM tl_news WHERE news_id = ?', [$id]));
    }

    // ---- helpers

    private function scheduledPage(string $slug): int
    {
        $this->site()->mcpResult('create_page', ['title' => $slug, 'slug' => $slug, 'publish_at' => date('Y-m-d H:i', time() + 86400)]);
        $id = (int) $this->site()->value('SELECT page_id FROM tl_pages WHERE slug = ?', [$slug]);
        $this->assertGreaterThan(0, $id, 'the page was created');
        $this->assertNotNull($this->site()->value('SELECT publish_at FROM tl_pages WHERE page_id = ?', [$id]), 'and is scheduled');

        return $id;
    }

    /** A page that went to the trash with a schedule whose time has passed while it lay there. */
    private function trashedScheduledPage(string $slug): int
    {
        $id = $this->scheduledPage($slug);
        $this->site()->mcpResult('trash_page', ['id' => $this->site()->publicId('pages', $id)]);
        $this->assertNotNull($this->site()->value('SELECT deleted_at FROM tl_pages WHERE page_id = ?', [$id]), 'the page is in the trash');
        $this->theScheduledTimePasses();

        return $id;
    }

    /** @return array{string, int} the collection's public id and the item's row number */
    private function scheduledItem(string $collection): array
    {
        $this->site()->mcpResult('create_collection', ['name' => $collection, 'fields' => [['label' => 'Description', 'type' => 'text']]]);
        $saved = $this->site()->mcpResult('save_collection_item', ['collection' => $collection, 'name' => 'Scheduled ' . $collection, 'publish_at' => date('Y-m-d H:i', time() + 86400)]);
        $id = $this->site()->rowId((string) ($saved['id'] ?? ''));
        $this->assertNotNull($this->site()->value('SELECT publish_at FROM tl_collection_items WHERE item_id = ?', [$id]), 'the item is scheduled');

        return [(string) $this->site()->value('SELECT public_id FROM tl_collections WHERE slug = ?', [$collection]), $id];
    }

    /** @return array{string, int} */
    private function trashedScheduledItem(string $collection): array
    {
        [$public, $id] = $this->scheduledItem($collection);
        $this->site()->mcpResult('delete_collection_item', ['collection' => $collection, 'id' => $this->site()->publicId('collection_items', $id)]);
        $this->assertNotNull($this->site()->value('SELECT deleted_at FROM tl_collection_items WHERE item_id = ?', [$id]), 'the item is in the trash');
        $this->theScheduledTimePasses();

        return [$public, $id];
    }

    private function theScheduledTimePasses(): void
    {
        $this->site()->exec('UPDATE tl_pages SET publish_at = ? WHERE publish_at IS NOT NULL', [self::PAST]);
        $this->site()->exec('UPDATE tl_collection_items SET publish_at = ? WHERE publish_at IS NOT NULL', [self::PAST]);
    }

    private function runTheSchedule(): void
    {
        $this->assertSame('ran', $this->site()->php('Talea\\Core\\Notifications::process(Talea\\Core\\App::boot()); echo "ran";'));
    }

    private function state(string $table, string $key, int $id): string
    {
        $row = $this->site()->rows("SELECT CASE WHEN visible = TRUE THEN 1 ELSE 0 END AS shown, publish_at, deleted_at FROM tl_$table WHERE $key = ?", [$id])[0];

        return ((int) $row['shown'] === 1 ? 'visible' : 'hidden') . ', ' . ($row['publish_at'] === null ? 'no schedule' : 'scheduled') . ', ' . ($row['deleted_at'] === null ? 'not trashed' : 'trashed');
    }
}
