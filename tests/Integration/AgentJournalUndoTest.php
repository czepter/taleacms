<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Talea\Admin\Modules\News;
use Talea\Core\AgentJournal;
use Talea\Core\App;
use Talea\Core\Db;
use Talea\Core\Request;
use Talea\Tests\Support\DatabaseTestCase;

/** Undo of a Claude session: rows other content depends on stay, and an undone session takes the rows it left once more. */
#[CoversClass(AgentJournal::class)]
final class AgentJournalUndoTest extends DatabaseTestCase
{
    private static int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db()->pdo()->rollBack(); // undo has a transaction of its own; every test makes rows of its own
    }

    private static function unique(string $base): string
    {
        return $base . '-' . ++self::$n;
    }

    /** Runs the writes as one Claude session and returns its id. */
    private function claude(\Closure $writes): int
    {
        $db = $this->db();
        $db->journal = AgentJournal::start($db, 'Claude', 'probe', true);
        try {
            $writes($db);
        } finally {
            $db->journal = null;
        }

        return (int) $db->value('SELECT MAX(id) FROM {agent_sessions}');
    }

    /** @return array<string, mixed> */
    private function undo(int $session, bool $force = false): array
    {
        $app = new App(['db' => $this->dbConfig()], Request::fromGlobals());
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());

        return AgentJournal::undo($app, $session, $force);
    }

    /** @return array<string, mixed> */
    private function row(int $session): array
    {
        return array_values(array_filter(AgentJournal::sessions($this->db(), 200), fn (array $s): bool => (int) $s['id'] === $session))[0];
    }

    private static function insert(Db $db, string $table, array $values): int
    {
        $now = date('Y-m-d H:i:s');
        $name = self::unique($table);

        return $db->insert($table, $values + match ($table) {
            'collections' => ['name' => $name, 'slug' => $name, 'fields' => '[]', 'updated_at' => $now],
            'collection_items' => ['name' => $name, 'slug' => $name, 'data' => '{}', 'created_at' => $now, 'updated_at' => $now],
            'collection_templates' => ['language' => 'de', 'build' => '{}'],
            'categories' => ['name' => $name, 'slug' => $name, 'description' => ''],
            'news' => ['title' => $name, 'slug' => $name, 'intro' => '', 'text' => '', 'published_at' => $now],
            'tags' => ['name' => $name, 'slug' => $name],
            'pages' => ['title' => $name, 'slug' => $name, 'description' => '', 'text' => ''],
            'experiments' => ['name' => $name, 'kind' => 'element', 'goal_type' => 'form', 'created_at' => $now],
            'social_drafts' => ['network' => 'x', 'text' => 'x', 'created_at' => $now],
            'media_folders' => ['name' => $name],
            'media' => ['image_path' => 'media/' . $name . '.jpg', 'created_at' => $now],
            'requests' => ['author_id' => 1, 'title' => $name, 'text' => '', 'status' => 'new', 'attachments' => '[]', 'created_at' => $now, 'updated_at' => $now],
            'request_messages' => ['sender' => 'person', 'text' => 'x', 'created_at' => $now],
        });
    }

    private function exists(string $table, int $id): bool
    {
        $key = Db::PRIMARY_KEYS[$table] ?? 'id';

        return $this->db()->value('SELECT 1 FROM {' . $table . '} WHERE ' . $key . ' = ?', [$id]) !== null;
    }

    private static function newsOfAPerson(Db $db): int
    {
        return self::insert($db, 'news', ['category_id' => self::insert($db, 'categories', [])]);
    }

    /** @return array<string, array{0: string, 1: \Closure(Db, int): void, 2?: \Closure(Db): array<string, int>}> parent table, child added by a person */
    public static function relations(): array
    {
        return [
            'collection item' => ['collections', fn (Db $db, int $id) => self::insert($db, 'collection_items', ['collection_id' => $id])],
            'trashed collection item' => ['collections', fn (Db $db, int $id) => self::insert($db, 'collection_items', ['collection_id' => $id, 'deleted_at' => date('Y-m-d H:i:s')])],
            'collection template' => ['collections', fn (Db $db, int $id) => self::insert($db, 'collection_templates', ['collection_id' => $id])],
            'news of a category' => ['categories', fn (Db $db, int $id) => self::insert($db, 'news', ['category_id' => $id])],
            'tag on news' => ['tags', fn (Db $db, int $id) => $db->insert('news_tags', ['news_id' => self::newsOfAPerson($db), 'tag_id' => $id])],
            'subpage' => ['pages', fn (Db $db, int $id) => self::insert($db, 'pages', ['parent_id' => $id])],
            'experiment' => ['pages', fn (Db $db, int $id) => self::insert($db, 'experiments', ['page_id' => $id])],
            'social draft' => ['news', fn (Db $db, int $id) => self::insert($db, 'social_drafts', ['news_id' => $id])],
            'subfolder' => ['media_folders', fn (Db $db, int $id) => self::insert($db, 'media_folders', ['parent_id' => $id])],
            'file in a folder' => ['media_folders', fn (Db $db, int $id) => self::insert($db, 'media', ['folder_id' => $id])],
            'request message' => ['requests', fn (Db $db, int $id) => self::insert($db, 'request_messages', ['request_id' => $id])],
        ];
    }

    #[DataProvider('relations')]
    public function testARowOtherContentDependsOnStays(string $table, \Closure $child): void
    {
        $category = self::insert($this->db(), 'categories', []); // of a person, for the news case
        foreach ([false, true] as $force) {
            $id = 0;
            $session = $this->claude(function (Db $db) use ($table, $category, &$id): void {
                $id = self::insert($db, $table, $table === 'news' ? ['category_id' => $category] : []);
            });
            $child($this->db(), $id);

            $result = $this->undo($session, $force);

            $this->assertTrue($this->exists($table, $id), 'the row stays');
            $this->assertSame([['table' => $table, 'key' => $this->db()->publicId($table, $id), 'reason' => AgentJournal::IN_USE]], $result['conflicts']);
            $this->assertSame(0, $result['removed']);
        }
    }

    public function testTheCollectionKeepsAPersonsItemAndLosesTheSessionsOwn(): void
    {
        [$collection, $own] = [0, 0];
        $session = $this->claude(function (Db $db) use (&$collection, &$own): void {
            $collection = self::insert($db, 'collections', []);
            $own = self::insert($db, 'collection_items', ['collection_id' => $collection]);
        });
        $persons = self::insert($this->db(), 'collection_items', ['collection_id' => $collection]);

        $result = $this->undo($session);

        $this->assertSame([true, true, false, 1, 1], [$this->exists('collections', $collection), $this->exists('collection_items', $persons), $this->exists('collection_items', $own), $result['removed'], count($result['conflicts'])]);
        $this->assertSame([2, 1], [(int) $this->row($session)['rows_changed'], (int) $this->row($session)['rows_left']]);
        $this->assertSame('probe', $this->row($session)['tools'], 'the snapshots of the undo are not a tool of the session');
    }

    public function testACollectionWithOnlyTheSessionsOwnItemsGoes(): void
    {
        $collection = 0;
        $session = $this->claude(function (Db $db) use (&$collection): void {
            $collection = self::insert($db, 'collections', []);
            self::insert($db, 'collection_items', ['collection_id' => $collection]);
        });

        $result = $this->undo($session);

        $this->assertSame([false, 2, []], [$this->exists('collections', $collection), $result['removed'], $result['conflicts']]);
        $this->assertSame(0, (int) $this->row($session)['rows_left']);
        $this->expectException(\DomainException::class);
        $this->undo($session, true);
    }

    public function testAChildMovedUnderTheNewParentGoesBackFirst(): void
    {
        $child = self::insert($this->db(), 'pages', []);
        $parent = 0;
        $session = $this->claude(function (Db $db) use ($child, &$parent): void {
            $db->update('pages', ['title' => 'Renamed'], ['page_id' => $child]); // touched before the parent exists
            $parent = self::insert($db, 'pages', []);
            $db->update('pages', ['parent_id' => $parent], ['page_id' => $child]);
        });

        $result = $this->undo($session);

        $this->assertSame([[], false, null], [$result['conflicts'], $this->exists('pages', $parent), $this->db()->value('SELECT parent_id FROM {pages} WHERE page_id = ?', [$child])]);
    }

    public function testATagTheSessionPutOnAPersonsNewsGoes(): void
    {
        $news = self::newsOfAPerson($this->db());
        $name = self::unique('tag');
        $session = $this->claude(fn (Db $db) => News::tags($db, $news, $name));

        $result = $this->undo($session);

        $this->assertSame([[], 0], [$result['conflicts'], (int) $this->db()->value('SELECT COUNT(*) FROM {tags} WHERE name = ?', [$name])]);
    }

    public function testASecondUndoTakesWhatIsNoLongerInUse(): void
    {
        $collection = 0;
        $session = $this->claude(function (Db $db) use (&$collection): void {
            $collection = self::insert($db, 'collections', []);
        });
        $item = self::insert($this->db(), 'collection_items', ['collection_id' => $collection]);
        $this->undo($session);
        $again = $this->undo($session); // still in use: allowed, and left once more
        $this->assertSame([AgentJournal::IN_USE], array_column($again['conflicts'], 'reason'));

        $this->db()->delete('collection_items', ['item_id' => $item]);
        $result = $this->undo($session);

        $this->assertSame([false, 1, []], [$this->exists('collections', $collection), $result['removed'], $result['conflicts']]);
        $this->assertSame(0, (int) $this->row($session)['rows_left']);
        $this->expectException(\DomainException::class);
        $this->undo($session);
    }

    public function testASecondUndoWithForceTakesAChangedRowAndTouchesNothingElse(): void
    {
        [$changed, $restored] = [self::insert($this->db(), 'pages', ['title' => 'First']), self::insert($this->db(), 'pages', ['title' => 'Second'])];
        $session = $this->claude(function (Db $db) use ($changed, $restored): void {
            $db->update('pages', ['title' => 'Claude 1'], ['page_id' => $changed]);
            $db->update('pages', ['title' => 'Claude 2'], ['page_id' => $restored]);
        });
        $this->db()->update('pages', ['title' => 'Person'], ['page_id' => $changed]);
        $this->assertSame([AgentJournal::CHANGED], array_column($this->undo($session)['conflicts'], 'reason'));
        $this->db()->update('pages', ['title' => 'Edited after the undo'], ['page_id' => $restored]);
        $this->db()->run('UPDATE {pages} SET search_text = ? WHERE page_id = ?', ['filled by the index job', $changed]);

        $result = $this->undo($session, true);

        $this->assertSame([[], 1], [$result['conflicts'], $result['restored']]);
        $title = fn (int $id): string => (string) $this->db()->value('SELECT title FROM {pages} WHERE page_id = ?', [$id]);
        $this->assertSame(['First', 'Edited after the undo'], [$title($changed), $title($restored)]);
    }

    public function testARowChangedAfterTheUndoIsClosedForGood(): void
    {
        $page = self::insert($this->db(), 'pages', ['title' => 'First']);
        $session = $this->claude(fn (Db $db) => $db->update('pages', ['title' => 'Claude'], ['page_id' => $page]));
        $this->db()->update('pages', ['title' => 'Person'], ['page_id' => $page]);
        $this->undo($session);
        $this->db()->update('pages', ['title' => 'Person again'], ['page_id' => $page]);

        $result = $this->undo($session, true);

        $this->assertSame([['table' => 'pages', 'key' => $this->db()->publicId('pages', $page), 'reason' => AgentJournal::CHANGED_SINCE_UNDO]], $result['conflicts']);
        $this->assertSame('Person again', $this->db()->value('SELECT title FROM {pages} WHERE page_id = ?', [$page]));
        $this->assertSame(0, (int) $this->row($session)['rows_left']);
        $this->expectException(\DomainException::class);
        $this->undo($session, true);
    }

    public function testADeletedRowIsStillNamedByItsPublicId(): void
    {
        $page = self::insert($this->db(), 'pages', ['title' => 'First']);
        $public = $this->db()->publicId('pages', $page);
        $session = $this->claude(fn (Db $db) => $db->update('pages', ['title' => 'Claude'], ['page_id' => $page]));
        $this->db()->delete('pages', ['page_id' => $page]);

        $this->assertSame([$public], array_column($this->undo($session)['conflicts'], 'key'));
        $this->assertSame(1, $this->undo($session, true)['restored'], 'the snapshot of a missing row');
        $this->assertTrue($this->exists('pages', $page));
    }

    public function testASessionUndoneByAnOlderVersionStaysClosed(): void
    {
        $page = self::insert($this->db(), 'pages', ['title' => 'First']);
        $session = $this->claude(fn (Db $db) => $db->update('pages', ['title' => 'Claude'], ['page_id' => $page]));
        $this->db()->update('agent_sessions', ['undone_at' => date('Y-m-d H:i:s')], ['id' => $session]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('This session was already undone.');
        $this->undo($session, true);
    }
}
