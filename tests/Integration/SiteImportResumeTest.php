<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Talea\Core\Db;
use Talea\Core\Owners;
use Talea\Core\Settings;
use Talea\Core\SiteExport;
use Talea\Core\SiteImport;
use Talea\Core\Uuid;
use Talea\Core\WpFile;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * An import of a Talea archive that a database error stops half-way: the state on disk must describe exactly what was committed, so
 * that going on brings every row once. The errors are real ones, raised by a trigger in the database that is removed again.
 */
#[CoversClass(SiteImport::class)]
final class SiteImportResumeTest extends DatabaseTestCase
{
    private const int NEWS = 70;

    private static ?Db $target = null;
    private static int $admin = 0;

    /** @var list<string> */
    private static array $files = [];

    private string $file = '';

    protected function setUp(): void
    {
        if (self::$target === null) {
            try {
                $config = $this->dbConfig();
            } catch (\LogicException) {
                $config = null;
            }
            if ($config !== null) {
                $owner = Owners::add($this->db(), 'Resume', 'organisation', 'resume@example.test');
                Owners::provisionPending($this->db(), $config);
                self::$target = Db::fromConfig(['prefix' => $owner] + $config);
                self::$admin = self::$target->insert('users', ['username' => 'resume-admin', 'password' => 'x', 'name' => 'Importer', 'email' => 'resume@example.test', 'admin' => 2, 'language' => '', 'confirmed_at' => date('Y-m-d H:i:s')]);
            }
        }
        parent::setUp();
        $target = $this->target();
        $target->emptyTables((new \ReflectionClassConstant(SiteImport::class, 'EMPTIED'))->getValue());
    }

    protected function tearDown(): void
    {
        if ($this->file !== '') {
            SiteImport::deleteState($this->file);
        }
        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$files as $file) {
            is_file($file) && @unlink($file);
        }
        self::$files = [];
        self::$target = null;
        parent::tearDownAfterClass();
    }

    private function target(): Db
    {
        return self::$target ?? throw new \LogicException('No target.');
    }

    /* ---------- the archive ---------- */

    /**
     * @param list<array<string, mixed>> $media rows of the media table
     * @param array<string, string> $files files of the archive: name => bytes
     * @return array<string, mixed> the state of the previewed import
     */
    private function preview(array $media = [], array $files = [], bool $site = false): array
    {
        $category = Uuid::v4();
        $news = [];
        for ($i = 1; $i <= self::NEWS; $i++) {
            $news[] = ['public_id' => Uuid::v4(), 'title' => "Story $i", 'slug' => "story-$i", 'intro' => '', 'category_id' => $category, 'visible' => true, 'published_at' => '2026-10-01 10:00:00',
                'text' => '<p>Story</p>' . ($i === 1 ? '<img src="/media/2026/12/resume-a.jpg" alt="">' : ''), 'author' => $i <= 10 ? 'Early Author' : ($i <= 50 ? 'Middle Author' : 'Late Author')];
        }
        $pages = [];
        foreach (['about', 'contact', 'team'] as $slug) {
            $pages[] = ['public_id' => Uuid::v4(), 'title' => $slug, 'slug' => $slug, 'text' => '<p>x</p>', 'visible' => true];
        }
        $facts = [];
        foreach (['one', 'two'] as $key) {
            $facts[] = ['public_id' => Uuid::v4(), 'fact_key' => "resume_$key", 'language' => '', 'label' => $key, 'type' => 'text', 'value' => $key, 'schema_prop' => '', 'source' => ''];
        }
        $content = ['format' => 'talea-export', 'format_version' => SiteExport::FORMAT_VERSION, 'talea' => TALEA_VERSION, 'created_at' => '2026-12-01T10:00:00+00:00', 'settings' => ['site_name' => 'Resumed'],
            'categories' => [['public_id' => $category, 'name' => 'Stories', 'slug' => 'stories']], 'pages' => $pages, 'news' => $news,
            'components' => [['public_id' => Uuid::v4(), 'name' => 'Hero', 'properties' => '{}']],
            'media_folders' => [['public_id' => Uuid::v4(), 'name' => 'Team']], 'media' => $media, 'facts' => $facts];

        $this->file = 'resume-' . bin2hex(random_bytes(4)) . '.zip';
        $path = WpFile::folder() . '/' . $this->file;
        self::$files[] = $path;
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('content.json', (string) json_encode($content));
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
            self::$files[] = TALEA_ROOT . '/' . $name;
        }
        $zip->close();

        $state = SiteImport::newState($this->file);
        if ($site) {
            $state['media_dir'] = 'media/' . Uuid::v4();
        }
        SiteImport::prepare($state, $site ? $this->target() : null);
        SiteImport::saveState($state);

        return $state;
    }

    /** @return array<string, mixed> */
    private static function photo(string $name, string $path): array
    {
        return ['public_id' => Uuid::v4(), 'name' => $name, 'image_path' => $path, 'created_at' => '2026-10-01 10:00:00'];
    }

    private static function jpeg(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(4, 3));

        return (string) ob_get_clean();
    }

    /* ---------- running it ---------- */

    /**
     * Batches until the import is done or fails, as SiteImport::work does: the state is saved after each call, also after a failed one.
     *
     * @param array<string, mixed> $state
     */
    private function drive(array &$state, string $mediaDir = ''): ?\Throwable
    {
        $import = new SiteImport($this->target(), new Settings($this->target()), $mediaDir === '' ? self::$admin : 0, $mediaDir);
        try {
            for ($i = 0; $i < 100 && in_array($state['phase'], ['preview', 'data', 'media'], true); $i++) {
                $state['phase'] === 'media' ? $import->importMedia($state) : $import->importData($state);
                $state['phase'] = $state['phase'] === 'preview' ? 'data' : $state['phase'];
                SiteImport::saveState($state);
            }

            return null;
        } catch (\Throwable $e) {
            SiteImport::saveState($state);

            return $e;
        } finally {
            if (($state['backup'] ?? '') !== '') {
                self::$files[] = \Talea\Core\Backup::FOLDER . '/' . $state['backup'];
            }
        }
    }

    /** The "Continue" button: the stopped import is started again and runs from the state on disk. */
    private function goOn(): array
    {
        $state = (array) SiteImport::loadState($this->file);
        $state['error'] = 'stopped';
        SiteImport::start($state, self::$admin);
        @unlink(WpFile::FOLDER . '/talea-running');
        $state = (array) SiteImport::loadState($this->file);
        $error = $this->drive($state);
        $this->assertNull($error, 'the continued import runs through: ' . $error?->getMessage());

        return $state;
    }

    /* ---------- breaking the database ---------- */

    /** A trigger that makes the matching statement fail with an error that is not "a refused row". @return \Closure(): void removes it */
    private function breakOn(string $table, string $event, string $condition): \Closure
    {
        $db = $this->target();
        $name = 'test_break';
        $real = $db->table($table);
        $pdo = $db->pdo();
        if ($this->isSqlite()) {
            // RAISE() would count as a refused row: a function that fails like a locked database does not
            assert($pdo instanceof \Pdo\Sqlite);
            $pdo->createFunction('test_break', static fn () => throw new \PDOException('broken for the test'), 0);
            $pdo->exec("CREATE TRIGGER $name BEFORE $event ON $real WHEN $condition BEGIN SELECT test_break(); END");
        } elseif ($this->isPostgres()) {
            $pdo->exec("CREATE FUNCTION test_break() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION 'broken for the test' USING ERRCODE = '40001'; END \$\$ LANGUAGE plpgsql");
            $pdo->exec("CREATE TRIGGER $name BEFORE $event ON $real FOR EACH ROW WHEN ($condition) EXECUTE FUNCTION test_break()");

            return static function () use ($pdo, $name, $real): void {
                $pdo->exec("DROP TRIGGER IF EXISTS $name ON $real");
                $pdo->exec('DROP FUNCTION IF EXISTS test_break()');
            };
        } else {
            $pdo->exec("CREATE TRIGGER $name BEFORE $event ON $real FOR EACH ROW BEGIN IF $condition THEN SIGNAL SQLSTATE '40001' SET MESSAGE_TEXT = 'broken for the test'; END IF; END");
        }

        return static fn () => $pdo->exec("DROP TRIGGER IF EXISTS $name");
    }

    /** @param array<string, mixed> $state */
    private function failWith(array &$state, string $table, string $event, string $condition, string $mediaDir = ''): void
    {
        $repair = $this->breakOn($table, $event, $condition);
        try {
            $error = $this->drive($state, $mediaDir);
        } finally {
            $repair();
        }
        $this->assertNotNull($error, 'the trigger stopped the import');
        $this->assertStringContainsString('broken for the test', $error->getMessage());
    }

    private function rowCount(string $table): int
    {
        return (int) $this->target()->value('SELECT COUNT(*) FROM {' . $table . '}');
    }

    /** @param array<string, mixed> $state */
    private function assertEveryNewsOnce(array $state): void
    {
        $this->assertSame('done', $state['phase']);
        $this->assertSame(['ok' => self::NEWS], $state['result']['news']);
        $this->assertSame(self::NEWS, $this->rowCount('news'));
        $this->assertSame(self::NEWS, (int) $this->target()->value('SELECT COUNT(DISTINCT title) FROM {news}'));
        foreach (['categories' => 1, 'pages' => 3, 'media_folders' => 1, 'facts' => 2, 'components' => 1] as $table => $n) {
            $this->assertSame(['ok' => $n], $state['result'][$table], $table);
            $this->assertSame($n, $this->rowCount($table), $table);
        }
        $names = array_column($state['people'], 'name');
        sort($names);
        $this->assertSame(['Early Author', 'Late Author', 'Middle Author'], $names, 'every author once');
    }

    /* ---------- the cases ---------- */

    public function testAnErrorInTheMiddleOfABatchLosesNoRow(): void
    {
        $state = $this->preview();
        $this->failWith($state, 'news', 'INSERT', "NEW.title = 'Story 40'");
        $this->assertSame('data', $state['phase']);
        $this->assertSame(0, $this->rowCount('news'), 'the batch was rolled back');
        $this->assertSame(0, (int) ($state['result']['news']['ok'] ?? 0), 'the state does not count rolled back rows');
        $this->assertSame(0, (int) $state['position'], 'the next run starts at the first news item');

        $this->assertEveryNewsOnce($this->goOn());
    }

    public function testRefusedMediaOfEarlierTablesAreKeptAndNotListedTwice(): void
    {
        $foreign = 'media/' . Uuid::v4() . '/theirs.jpg';
        $state = $this->preview([self::photo('Foreign', $foreign), self::photo('A', 'media/2026/12/resume-a.jpg')]);
        $this->failWith($state, 'facts', 'INSERT', "NEW.fact_key = 'resume_two'"); // facts come after media
        $this->assertSame([$foreign], $state['refused_media'] ?? []);

        $state = $this->goOn();
        $this->assertSame([$foreign], $state['refused_media']);
        $this->assertSame(['ok' => 1, 'skipped' => 1], ['ok' => $state['result']['media']['ok'], 'skipped' => $state['result']['media']['skipped']]);
        $this->assertEveryNewsOnce($state);
    }

    public function testRefusedMediaOfARolledBackBatchAreListedOnce(): void
    {
        $foreign = 'media/' . Uuid::v4() . '/theirs.jpg';
        $state = $this->preview([self::photo('Foreign', $foreign), self::photo('A', 'media/2026/12/resume-a.jpg'), self::photo('B', 'media/2026/12/resume-b.jpg')]);
        $this->failWith($state, 'media', 'INSERT', "NEW.name = 'B'");

        $state = $this->goOn();
        $this->assertSame([$foreign], $state['refused_media']);
        $this->assertSame(2, $this->rowCount('media'));
    }

    /** @return array<string, array{string, string, string}> */
    public static function afterTheLastRow(): array
    {
        return [
            'writing a setting' => ['settings', 'INSERT', "NEW.name = 'site_name'"],
            'recording which news use a file' => ['media_usage', 'INSERT', 'NEW.news_id > 0'],
            'building the search index' => ['news', 'UPDATE', 'NEW.search_text IS NOT NULL'],
        ];
    }

    #[DataProvider('afterTheLastRow')]
    public function testAnErrorAfterTheLastRowIsMadeUpFor(string $table, string $event, string $condition): void
    {
        $state = $this->preview([self::photo('A', 'media/2026/12/resume-a.jpg')]);
        $this->assertSame(0, $state['media_total']);
        $this->failWith($state, $table, $event, $condition);
        $this->assertSame('data', $state['phase'], 'not done');

        $state = $this->goOn();
        $this->assertEveryNewsOnce($state);
        $this->assertSame('Resumed', (new Settings($this->target()))->get('site_name'));
        $this->assertSame(1, $this->rowCount('media_usage'), 'the news item and its picture');
        $this->assertSame(0, (int) $this->target()->value('SELECT COUNT(*) FROM {news} WHERE search_text IS NULL'));
    }

    public function testAnErrorAfterTheLastFileIsMadeUpFor(): void
    {
        $files = ['media/2026/12/resume-a.jpg' => self::jpeg(), 'media/2026/12/resume-b.jpg' => self::jpeg(), 'media/2026/12/resume-bad.jpg' => 'not a picture'];
        $state = $this->preview([self::photo('A', 'media/2026/12/resume-a.jpg'), self::photo('B', 'media/2026/12/resume-b.jpg')], $files);
        $this->failWith($state, 'news', 'UPDATE', 'NEW.search_text IS NOT NULL');
        $this->assertSame('media', $state['phase'], 'not done');
        $this->assertSame(['saved' => 2, 'skipped' => 1], $state['media']);

        $state = $this->goOn();
        $this->assertEveryNewsOnce($state);
        $this->assertSame(['saved' => 2, 'skipped' => 1], $state['media']);
        $this->assertSame(0, (int) $this->target()->value('SELECT COUNT(*) FROM {news} WHERE search_text IS NULL'));
    }

    public function testASiteImportRemembersOnlyTheOwnerRowsThatExist(): void
    {
        $db = $this->target();
        $db->emptyTables(['media', 'media_folders', 'components', 'facts']);
        $db->insert('media', ['image_path' => 'media/2026/12/other-before.jpg', 'name' => 'Before', 'created_at' => '2026-10-01 10:00:00']);
        $files = [];
        $media = [];
        foreach (['1', '2', '3'] as $n) {
            $files["media/2026/12/resume-$n.jpg"] = self::jpeg();
            $media[] = self::photo("Photo $n", "media/2026/12/resume-$n.jpg");
        }
        $state = $this->preview($media, $files, true);
        $this->failWith($state, 'media', 'INSERT', "NEW.name = 'Photo 3'", (string) $state['media_dir']);
        $db->insert('media', ['image_path' => 'media/2026/12/other-meanwhile.jpg', 'name' => 'Meanwhile', 'created_at' => '2026-10-01 10:00:00']); // another site of the owner goes on working

        $list = WpFile::dir() . '/talea-' . substr(sha1($this->file), 0, 16) . '/owner-rows.txt';
        foreach (file($list, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$table, $id] = explode(' ', $line);
            $name = $db->value('SELECT ' . ($table === 'facts' ? 'label' : 'name') . ' FROM {' . $table . '} WHERE ' . Db::PRIMARY_KEYS[$table] . ' = ?', [(int) $id]);
            $this->assertNotNull($name, "$line is a row that exists");
            $this->assertNotContains($name, ['Before', 'Meanwhile'], "$line is a row of this import");
        }

        (new SiteImport($db, new Settings($db), 0, (string) $state['media_dir']))->undoOwnerRows($state);
        $this->assertSame(['Before', 'Meanwhile'], array_column($db->all('SELECT name FROM {media} ORDER BY media_id'), 'name'));
        $this->assertSame([0, 0], [$this->rowCount('media_folders'), $this->rowCount('components')]);
    }

    public function testContinuingIsRefusedWhenTheContentOrTheWorkingFilesChanged(): void
    {
        $db = $this->target();
        $state = $this->preview();
        $this->failWith($state, 'facts', 'INSERT', "NEW.fact_key = 'resume_two'");
        $this->assertNull(SiteImport::resumeRefusal($db, $state));

        $added = $db->insert('pages', ['title' => 'Added', 'slug' => 'added', 'description' => '', 'text' => '', 'visible' => 1, 'updated_at' => date('Y-m-d H:i:s')]);
        $this->assertNotNull(SiteImport::resumeRefusal($db, $state), 'a page was added');
        $db->delete('pages', ['page_id' => $added]);

        $db->run('DELETE FROM {components}'); // a restored backup need not differ in pages, news, items or files
        $this->assertNotNull(SiteImport::resumeRefusal($db, $state), 'imported rows are gone');

        SiteImport::cleanUp($this->file);
        $this->assertNotNull(SiteImport::resumeRefusal($db, $state), 'the working folder is gone');
    }
}
