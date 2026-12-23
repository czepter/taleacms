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

    /** @return array<string, mixed> the whole row, to compare byte for byte */
    private function full(string $table, int $id): array
    {
        return (array) $this->db()->one('SELECT * FROM {' . $table . '} WHERE ' . Db::PRIMARY_KEYS[$table] . ' = ?', [$id]);
    }

    private function column(string $table, int $id, string $column): mixed
    {
        return $this->full($table, $id)[$column] ?? null;
    }

    /** @return array{table: string, key: string, reason: string} */
    private static function left(string $table, string $key, string $reason): array
    {
        return ['table' => $table, 'key' => $key, 'reason' => $reason];
    }

    /** @return array<string, array{0: bool}> */
    public static function forced(): array
    {
        return ['without force' => [false], 'with force' => [true]];
    }

    #[DataProvider('forced')]
    public function testAPersonsCategoryAtTheAddressOfADeletedOneIsNotOverwritten(bool $force): void
    {
        $slug = self::unique('events');
        $old = self::insert($this->db(), 'categories', ['slug' => $slug]);
        $public = $this->db()->publicId('categories', $old);
        $page = self::insert($this->db(), 'pages', ['title' => 'First']);
        $session = $this->claude(function (Db $db) use ($old, $page): void {
            $db->delete('categories', ['category_id' => $old]);
            $db->update('pages', ['title' => 'Claude'], ['page_id' => $page]);
        });
        $persons = self::insert($this->db(), 'categories', ['slug' => $slug, 'name' => 'Person']);
        $before = $this->full('categories', $persons);

        $result = $this->undo($session, $force);

        $this->assertSame($before, $this->full('categories', $persons));
        $this->assertSame([self::left('categories', $public, AgentJournal::ADDRESS_TAKEN)], $result['conflicts']);
        $this->assertSame([1, 'First', false], [$result['restored'], $this->column('pages', $page, 'title'), $this->exists('categories', $old)]);
    }

    public function testASecondUndoPutsTheRowBackOnceTheAddressIsFree(): void
    {
        $slug = self::unique('events');
        $old = self::insert($this->db(), 'categories', ['slug' => $slug]);
        $session = $this->claude(fn (Db $db) => $db->delete('categories', ['category_id' => $old]));
        $persons = self::insert($this->db(), 'categories', ['slug' => $slug]);
        $this->undo($session);
        $this->db()->update('categories', ['slug' => $slug . '-person'], ['category_id' => $persons]);

        $result = $this->undo($session);

        $this->assertSame([[], 1, $slug], [$result['conflicts'], $result['restored'], $this->column('categories', $old, 'slug')]);
        $this->assertSame(0, (int) $this->row($session)['rows_left']);
    }

    #[DataProvider('forced')]
    public function testARenamedPageStaysWhenAPersonsPageTookItsOldAddress(bool $force): void
    {
        $slug = self::unique('about');
        $page = self::insert($this->db(), 'pages', ['slug' => $slug]);
        $other = self::insert($this->db(), 'pages', ['title' => 'First']);
        $session = $this->claude(function (Db $db) use ($page, $other, $slug): void {
            $db->update('pages', ['title' => 'Claude'], ['page_id' => $other]);
            $db->update('pages', ['slug' => $slug . '-new'], ['page_id' => $page]);
        });
        $persons = self::insert($this->db(), 'pages', ['slug' => $slug]);
        $before = [$this->full('pages', $page), $this->full('pages', $persons)];

        $result = $this->undo($session, $force);

        $this->assertSame($before, [$this->full('pages', $page), $this->full('pages', $persons)]);
        $this->assertSame([self::left('pages', $this->db()->publicId('pages', $page), AgentJournal::ADDRESS_TAKEN)], $result['conflicts']);
        $this->assertSame([1, 'First'], [$result['restored'], $this->column('pages', $other, 'title')]);
    }

    public function testAPersonsRedirectFromTheSameAddressIsNotOverwritten(): void
    {
        $path = self::unique('old');
        $redirect = fn (string $to): int => $this->db()->insert('redirects', ['from_path' => $path, 'to_path' => $to, 'created_at' => date('Y-m-d H:i:s')]);
        $old = $redirect('claude');
        $public = $this->db()->publicId('redirects', $old);
        $session = $this->claude(fn (Db $db) => $db->delete('redirects', ['redirect_id' => $old]));
        $persons = $redirect('person');
        $before = $this->full('redirects', $persons);

        $result = $this->undo($session, true);

        $this->assertSame($before, $this->full('redirects', $persons));
        $this->assertSame([[self::left('redirects', $public, AgentJournal::ADDRESS_TAKEN)], 0], [$result['conflicts'], $result['restored']]);
    }

    /** @return array<string, array{0: bool}> */
    public static function chainOrders(): array
    {
        return ['the freed address first' => [false], 'the taken address first' => [true]];
    }

    #[DataProvider('chainOrders')]
    public function testAChainOfAddressesInOneSessionGoesBackInEitherOrder(bool $blockedFirst): void
    {
        [$a, $b] = [self::unique('a'), self::unique('x')];
        $first = self::insert($this->db(), 'pages', ['slug' => $a]);
        $second = self::insert($this->db(), 'pages', ['slug' => $b]);
        $session = $this->claude(function (Db $db) use ($first, $second, $a, $blockedFirst): void {
            if ($blockedFirst) { // the second page is touched first, so the first one is written back before its address is free
                $db->update('pages', ['title' => 'Claude'], ['page_id' => $second]);
            }
            $db->update('pages', ['slug' => $a . '-moved'], ['page_id' => $first]);
            $db->update('pages', ['slug' => $a], ['page_id' => $second]);
        });

        $result = $this->undo($session);

        $this->assertSame([[], 2], [$result['conflicts'], $result['restored']]);
        $this->assertSame([$a, $b], [$this->column('pages', $first, 'slug'), $this->column('pages', $second, 'slug')]);
    }

    public function testASwapOfTwoAddressesStaysAndIsReported(): void
    {
        [$a, $b] = [self::unique('a'), self::unique('b')];
        $first = self::insert($this->db(), 'pages', ['slug' => $a]);
        $second = self::insert($this->db(), 'pages', ['slug' => $b]);
        $session = $this->claude(function (Db $db) use ($first, $second, $a, $b): void {
            $db->update('pages', ['slug' => $a . '-tmp'], ['page_id' => $first]);
            $db->update('pages', ['slug' => $a], ['page_id' => $second]);
            $db->update('pages', ['slug' => $b], ['page_id' => $first]);
        });
        $before = [$this->full('pages', $first), $this->full('pages', $second)];

        $result = $this->undo($session, true);

        $this->assertSame($before, [$this->full('pages', $first), $this->full('pages', $second)]);
        $this->assertSame([AgentJournal::ADDRESS_TAKEN, AgentJournal::ADDRESS_TAKEN], array_column($result['conflicts'], 'reason'));
        $this->assertSame(0, $result['restored']);
    }

    /** A collection's and an item's address are named elsewhere (builds, fields, settings), which undo takes back, so a swap goes back too. */
    #[DataProvider('swappable')]
    public function testASwapOfTwoCollectionOrItemAddressesIsUndone(string $table): void
    {
        [$a, $b] = [self::unique('a'), self::unique('b')];
        $parent = self::insert($this->db(), 'collections', []);
        $values = fn (string $slug): array => ['slug' => $slug] + ($table === 'collection_items' ? ['collection_id' => $parent] : []);
        $first = self::insert($this->db(), $table, $values($a));
        $second = self::insert($this->db(), $table, $values($b));
        $key = Db::PRIMARY_KEYS[$table];
        $session = $this->claude(function (Db $db) use ($table, $key, $first, $second, $a, $b): void {
            $db->update($table, ['slug' => $a . '-tmp'], [$key => $first]);
            $db->update($table, ['slug' => $a], [$key => $second]);
            $db->update($table, ['slug' => $b], [$key => $first]);
        });

        $result = $this->undo($session);

        $this->assertSame([[], 2], [$result['conflicts'], $result['restored']]);
        $this->assertSame([$a, $b], [$this->column($table, $first, 'slug'), $this->column($table, $second, 'slug')]);
    }

    /** @return array<string, array{0: string}> */
    public static function swappable(): array
    {
        return ['collections' => ['collections'], 'items of a collection' => ['collection_items']];
    }

    /** @return array<string, array{0: string}> */
    public static function orphans(): array
    {
        return ['news of a deleted category' => ['news'], 'item of a deleted collection' => ['collection_items']];
    }

    #[DataProvider('orphans')]
    public function testARowWhoseParentIsGoneStaysAndTheRestIsUndone(string $table): void
    {
        [$parentTable, $column] = $table === 'news' ? ['categories', 'category_id'] : ['collections', 'collection_id'];
        $parent = self::insert($this->db(), $parentTable, []);
        $id = self::insert($this->db(), $table, [$column => $parent]);
        $public = $this->db()->publicId($table, $id);
        $page = self::insert($this->db(), 'pages', ['title' => 'First']);
        $session = $this->claude(function (Db $db) use ($table, $id, $page): void {
            $db->update('pages', ['title' => 'Claude'], ['page_id' => $page]);
            $db->delete($table, [Db::PRIMARY_KEYS[$table] => $id]);
        });
        $this->db()->delete($parentTable, [Db::PRIMARY_KEYS[$parentTable] => $parent]);

        $result = $this->undo($session, true);

        $this->assertSame([self::left($table, $public, AgentJournal::REFUSED)], $result['conflicts']);
        $this->assertSame([1, 'First', false], [$result['restored'], $this->column('pages', $page, 'title'), $this->exists($table, $id)]);
    }

    public function testAnErrorThatRefusesNoRowStillUndoesNothing(): void
    {
        [$first, $second] = [self::insert($this->db(), 'pages', ['title' => 'First']), self::insert($this->db(), 'pages', ['title' => 'Second'])];
        $session = $this->claude(function (Db $db) use ($first, $second): void {
            $db->update('pages', ['title' => 'Claude 1'], ['page_id' => $first]);
            $db->update('pages', ['title' => 'Claude 2'], ['page_id' => $second]);
        });
        $entry = $this->db()->one('SELECT id, before_row FROM {agent_journal} WHERE session_id = ? ORDER BY id LIMIT 1', [$session]);
        $this->db()->update('agent_journal', ['before_row' => (string) json_encode((array) json_decode((string) $entry['before_row'], true) + ['nope' => 1])], ['id' => $entry['id']]);

        try {
            $this->undo($session, true);
            $this->fail('the error must come through');
        } catch (\PDOException) {
        }

        $this->assertSame(['Claude 1', 'Claude 2'], [$this->column('pages', $first, 'title'), $this->column('pages', $second, 'title')]);
        $this->assertNull($this->row($session)['undone_at']);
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
