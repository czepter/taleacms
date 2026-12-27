<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Core\SiteExport;
use Talea\Core\Uuid;
use Talea\Tests\Site\Support\SiteTestCase;
use Talea\Tests\Support\TestDatabase;

/** An import stopped by a database error says why and offers "Continue", which finishes it – unless the content changed meanwhile. */
#[Group('site')]
final class ImportResumeTest extends SiteTestCase
{
    protected static function siteOptions(): array
    {
        return ['web' => 'export', 'extensions' => ['news']];
    }

    /** A trigger on tl_news that stops the import there. */
    private function breakNews(): void
    {
        $pdo = $this->site()->pdo;
        if (TestDatabase::isSqlite()) {
            // no function of that name: every insert fails, with an error that is not "a refused row"
            $pdo->exec('CREATE TRIGGER test_break BEFORE INSERT ON tl_news BEGIN SELECT broken_for_the_test(); END');
        } elseif (TestDatabase::isPostgres()) {
            $pdo->exec("CREATE FUNCTION test_break() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION 'broken for the test' USING ERRCODE = '40001'; END \$\$ LANGUAGE plpgsql");
            $pdo->exec("CREATE TRIGGER test_break BEFORE INSERT ON tl_news FOR EACH ROW WHEN (NEW.title = 'Story 3') EXECUTE FUNCTION test_break()");
        } else {
            $pdo->exec("CREATE TRIGGER test_break BEFORE INSERT ON tl_news FOR EACH ROW BEGIN IF NEW.title = 'Story 3' THEN SIGNAL SQLSTATE '40001' SET MESSAGE_TEXT = 'broken for the test'; END IF; END");
        }
    }

    private function repair(): void
    {
        $pdo = $this->site()->pdo;
        if (TestDatabase::isPostgres()) {
            $pdo->exec('DROP TRIGGER IF EXISTS test_break ON tl_news');
            $pdo->exec('DROP FUNCTION IF EXISTS test_break()');
        } else {
            $pdo->exec('DROP TRIGGER IF EXISTS test_break');
        }
    }

    /** The progress page after the background job has ended one way or the other; each request carries the import forward. */
    private function poll(string $file): string
    {
        $body = '';
        for ($i = 0; $i < 40; $i++) {
            $body = $this->site()->admin()->get('/admin.php?module=transfer&action=talea&file=' . rawurlencode($file))->body;
            if (str_contains($body, 'The site has been imported') || str_contains($body, 'The import has stopped')) {
                break;
            }
            usleep(100_000);
        }

        return $body;
    }

    public function testAStoppedImportCanBeContinued(): void
    {
        $site = $this->site();
        $category = Uuid::v4();
        $news = [];
        for ($i = 1; $i <= 5; $i++) {
            $news[] = ['public_id' => Uuid::v4(), 'title' => "Story $i", 'slug' => "story-$i", 'intro' => '', 'category_id' => $category, 'text' => '<p>x</p>', 'visible' => true, 'published_at' => '2026-10-01 10:00:00'];
        }
        $path = $site->workDir('resume') . '/resume.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('content.json', (string) json_encode(['format' => 'talea-export', 'format_version' => SiteExport::FORMAT_VERSION, 'talea' => '0', 'settings' => ['site_name' => 'Resumed'],
            'categories' => [['public_id' => $category, 'name' => 'Stories', 'slug' => 'stories']],
            'pages' => [['public_id' => Uuid::v4(), 'title' => 'About', 'slug' => 'about', 'text' => '<p>x</p>', 'visible' => true]], 'news' => $news]));
        $zip->close();

        $upload = $site->admin()->upload('/admin.php?module=transfer&action=upload', ['_csrf' => $site->csrf()], ['file' => $path]);
        $file = substr($upload->redirect, (int) strrpos($upload->redirect, 'file=') + 5);
        $this->breakNews();
        try {
            $this->adminPost('/admin.php?module=transfer&action=talea_run', ['file' => $file, 'confirmation' => 1]);
            $stopped = $this->poll($file);
        } finally {
            $this->repair();
        }
        $this->assertStringContainsString('The import has stopped', $stopped);
        $this->assertStringContainsString('broken', $stopped, 'the reason');
        $this->assertStringContainsString('talea_run', $stopped);
        $this->assertStringContainsString('value="Continue"', $stopped);
        $this->assertSame(1, (int) $site->value('SELECT COUNT(*) FROM tl_pages'));

        // the stopped site can be worked in: the next number is free although the import wrote its rows with their own
        $this->adminPost('/admin.php?module=categories&action=save', ['name' => 'By hand', 'slug' => 'by-hand', 'description' => '', 'weight' => 100], formPage: '/admin.php?module=categories');
        $this->assertSame(1, (int) $site->value("SELECT COUNT(*) FROM tl_categories WHERE slug = 'by-hand'"), 'a category is saved while the import is stopped');
        $site->exec("DELETE FROM tl_categories WHERE slug = 'by-hand'");

        $site->exec("INSERT INTO tl_pages (public_id, title, slug, description, text, visible, updated_at) VALUES (?, 'Added', 'added', '', '', TRUE, NOW())", [Uuid::v4()]);
        $refused = $this->adminPost('/admin.php?module=transfer&action=talea_run', ['file' => $file]);
        $this->assertStringContainsString('has changed since the import stopped', $site->admin()->get(str_replace($site->base, '', $refused->redirect))->body);
        $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_news'), 'nothing went on');
        $site->exec("DELETE FROM tl_pages WHERE slug = 'added'");

        $this->adminPost('/admin.php?module=transfer&action=talea_run', ['file' => $file]);
        $this->assertStringContainsString('The site has been imported', $this->poll($file));
        $this->assertSame(5, (int) $site->value('SELECT COUNT(*) FROM tl_news'));
        $this->assertSame(1, (int) $site->value('SELECT COUNT(*) FROM tl_pages'));
    }
}
