<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Talea\Admin\Modules\Categories as AdminCategories;
use Talea\Admin\Modules\Collections as AdminCollections;
use Talea\Admin\Modules\News as AdminNews;
use Talea\Admin\Modules\Pages as AdminPages;
use Talea\Builder\Collections;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Core\SiteImport;
use Talea\Core\Uuid;
use Talea\Core\WpFile;
use Talea\Core\WpImport;
use Talea\Mcp\Tools;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Blank space of any kind (also a no-break, em, ideographic or zero-width space) around a value is removed. What is left empty
 * is not filled in: a required field refuses it, a name is not saved and an imported item stays hidden.
 */
#[Group('integration')]
final class BlankValuesTest extends DatabaseTestCase
{
    private const array BLANKS = [
        'spaces' => '   ', 'tabs and breaks' => "\t\r\n", 'no-break' => "\u{00A0}\u{00A0}", 'em' => "\u{2003}", 'ideographic' => "\u{3000}",
        'narrow no-break' => "\u{202F}", 'zero width' => "\u{200B}", 'mixed' => " \u{00A0}\n\u{200B}\u{3000} ",
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Language::set('en', 'admin-');
        $s = new Settings($this->db());
        $s->set('site_url', 'https://example.test');
        $s->set('site_language', 'en');
        $s->set('secret_key', str_repeat('t', 64));
        Extensions::save($s, ['enquiries', 'collections', 'news']);
    }

    public static function blanks(): array
    {
        return array_map(static fn (string $blank): array => [$blank], self::BLANKS);
    }

    #[DataProvider('blanks')]
    public function testEveryCollectionFieldTypeTreatsBlanksAsNotFilledIn(string $blank): void
    {
        $fields = $this->requiredFields();
        $errors = [];
        $clean = Collections::sanitizeData($fields, array_fill_keys(array_column($fields, 'key'), $blank), $errors, ['fields' => $fields]);

        $this->assertSame([], $errors);
        $this->assertSame(array_fill_keys(array_column($fields, 'key'), ''), $clean);
        $this->assertSame(array_column($fields, 'label'), Collections::missingRequired($fields, $clean));
    }

    public function testFormattedTextWithoutAnythingToSeeIsNotFilledIn(): void
    {
        $fields = [['key' => 'body', 'label' => 'Body', 'type' => 'html', 'required' => true]];
        foreach (['<p></p>', '<p> </p>', "<p>\u{00A0}</p>", '<p>&nbsp;&#8203;</p>', '<p><br></p>', '<p><strong>&emsp;</strong></p>'] as $html) {
            $errors = [];
            $this->assertSame(['Body'], Collections::missingRequired($fields, Collections::sanitizeData($fields, ['body' => $html], $errors)), $html);
        }
        foreach (['<p>a</p>', '<p><img src="/media/a.jpg" alt=""></p>', '<hr>'] as $html) {
            $errors = [];
            $this->assertSame([], Collections::missingRequired($fields, Collections::sanitizeData($fields, ['body' => $html], $errors)), $html);
        }
    }

    public function testBlanksAreRemovedAtTheEdgesOnly(): void
    {
        $fields = [['key' => 'name', 'label' => 'Name', 'type' => 'text'], ['key' => 'note', 'label' => 'Note', 'type' => 'lines'],
            ['key' => 'site', 'label' => 'Site', 'type' => 'link'], ['key' => 'color', 'label' => 'Color', 'type' => 'radio', 'options' => ["Red\u{00A0}"]]];
        $errors = [];
        $clean = Collections::sanitizeData($fields, [
            'name' => "\u{00A0}Anna\u{00A0}Berg\u{200B}", 'note' => "\u{3000}one\u{2003}\u{2003}two\u{202F}\n",
            'site' => "\u{00A0}mailto:info@example.de\u{200B}", 'color' => "\u{00A0}Red ",
        ], $errors, ['fields' => $fields]);

        $this->assertSame([], $errors);
        $this->assertSame(['name' => "Anna\u{00A0}Berg", 'note' => "one\u{2003}\u{2003}two", 'site' => 'mailto:info@example.de', 'color' => 'Red'], $clean);
    }

    #[DataProvider('blanks')]
    public function testMcpSavesNoBlankTitleOrName(string $blank): void
    {
        $db = $this->db();
        $tools = $this->tools();
        $this->category();
        $page = $tools->call('create_page', ['title' => 'Kept page'])['id'];
        $news = $tools->call('create_news', ['title' => 'Kept news', 'category' => 'releases'])['id'];
        $db->insert('collections', ['name' => 'Team', 'slug' => 'team', 'preset' => '', 'detail' => 0, 'fields' => '[]', 'updated_at' => date('Y-m-d H:i:s')]);
        $count = fn (): array => array_map(fn (string $table): int => (int) $db->value('SELECT COUNT(*) FROM {' . $table . '}'), ['pages', 'news', 'categories', 'collection_items', 'forms', 'collections']);
        $before = $count();

        foreach ([
            ['create_page', ['title' => $blank]],
            ['create_news', ['title' => $blank, 'category' => 'releases']],
            ['update_page', ['id' => $page, 'title' => $blank]],
            ['update_news', ['id' => $news, 'title' => $blank]],
            ['create_category', ['name' => $blank]],
            ['save_collection_item', ['collection' => 'team', 'name' => $blank]],
            ['create_form', ['name' => $blank]],
            ['create_collection', ['name' => $blank]],
        ] as [$tool, $arguments]) {
            try {
                $tools->call($tool, $arguments);
                $this->fail($tool . ' saved ' . json_encode($blank));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame($before, $count());
        $this->assertSame('Kept page', $db->value('SELECT title FROM {pages}'));
        $this->assertSame('Kept news', $db->value('SELECT title FROM {news}'));
    }

    public function testMcpStoresTitlesAndDescriptionsTrimmed(): void
    {
        $db = $this->db();
        $tools = $this->tools();
        $this->category();
        $edge = static fn (string $text): string => " \u{00A0}" . $text . "\u{3000}\n";

        $tools->call('create_page', ['title' => $edge('Page'), 'description' => $edge('About'), 'seo_title' => $edge('Found')]);
        $tools->call('create_news', ['title' => $edge('News'), 'category' => 'releases', 'seo_title' => $edge('Found'), 'seo_description' => $edge('About')]);
        $tools->call('create_category', ['name' => $edge('Events')]);

        $this->assertSame(['title' => 'Page', 'description' => 'About', 'seo_title' => 'Found'], $db->one('SELECT title, description, seo_title FROM {pages}'));
        $this->assertSame(['title' => 'News', 'seo_title' => 'Found', 'seo_description' => 'About'], $db->one('SELECT title, seo_title, seo_description FROM {news}'));
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {categories} WHERE name = 'Events'"));
    }

    public function testImportedEnquiryOfBlanksOnlyIsRefused(): void
    {
        $entries = array_map(static fn (string $blank): array => ['date' => date('Y-m-d H:i', time() - 3600), 'fields' => [['label' => 'Message', 'value' => $blank]]], array_values(self::BLANKS));

        $result = $this->tools()->call('import_enquiries', ['source' => 'old-site', 'entries' => $entries]);

        $this->assertSame(0, $result['imported']);
        $this->assertCount(count($entries), $result['errors']);
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {enquiries}'));
    }

    #[DataProvider('blanks')]
    public function testAdminSavesNoBlankTitleOrName(string $blank): void
    {
        $db = $this->db();
        $category = $db->publicId('categories', $this->category());
        $collection = $db->insert('collections', ['name' => 'Team', 'slug' => 'team', 'preset' => '', 'detail' => 0, 'fields' => '[]', 'updated_at' => date('Y-m-d H:i:s')]);
        $count = fn (): array => array_map(fn (string $table): int => (int) $db->value('SELECT COUNT(*) FROM {' . $table . '}'), ['pages', 'news', 'categories', 'collection_items']);
        $before = $count();

        $this->admin(AdminPages::class, 'actionSave', ['page_id' => '', 'title' => $blank, 'slug' => 'blank', 'visible' => '1']);
        $this->admin(AdminNews::class, 'actionSave', ['news_id' => '', 'title' => $blank, 'slug' => 'blank', 'category_id' => $category, 'status' => 'draft']);
        $this->admin(AdminCategories::class, 'actionSave', ['category_id' => '', 'name' => $blank, 'slug' => 'blank']);
        $this->admin(AdminCollections::class, 'actionSaveItem', ['collection_id' => $db->publicId('collections', $collection), 'item_id' => '', 'name' => $blank]);

        $this->assertSame($before, $count());
    }

    public function testImportedItemsWithAnEmptyRequiredFieldStayHidden(): void
    {
        $db = $this->db();
        $fields = $this->requiredFields();
        $collectionPid = Uuid::v4();
        $collectionId = $db->insert('collections', ['public_id' => $collectionPid, 'name' => 'Imported', 'slug' => 'imported', 'preset' => '', 'detail' => 0,
            'fields' => json_encode($fields), 'updated_at' => date('Y-m-d H:i:s')]);
        $import = new SiteImport($db, new Settings($db), 0);
        (new \ReflectionProperty($import, 'ids'))->setValue($import, ['collections' => [$collectionPid => $collectionId]]);
        $cases = self::BLANKS + ['empty' => '', 'missing' => null];

        $n = 900;
        foreach ($cases as $case => $blank) {
            $this->assertTrue((new \ReflectionMethod($import, 'insert'))->invoke($import, 'collection_items', [
                'public_id' => Uuid::v4(), 'collection_id' => $collectionPid, 'name' => $case, 'slug' => 'item-' . $n, 'visible' => 1, 'publish_at' => '2099-01-01 00:00:00',
                'data' => $blank === null ? [] : array_fill_keys(array_column($fields, 'key'), $blank),
            ], $n++), $case . ': the item is kept');
        }
        $state = SiteImport::newState('blank.json');
        (new \ReflectionMethod($import, 'keepNotes'))->invokeArgs($import, [&$state]);

        foreach (array_keys($cases) as $case) {
            $row = $db->one('SELECT visible, publish_at FROM {collection_items} WHERE name = ?', [$case]);
            $this->assertSame([0, null], [(int) $row['visible'], $row['publish_at']], $case);
            $notes = implode("\n", array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $case . '”')));
            $this->assertStringContainsString('imported as hidden', $notes, $case);
            $this->assertStringContainsString('Field text', $notes, $case);
        }
    }

    public function testWordPressItemsWithAnEmptyRequiredFieldStayHidden(): void
    {
        $db = $this->db();
        $collectionId = $db->insert('collections', ['name' => 'Offices', 'slug' => 'offices', 'preset' => '', 'detail' => 1, 'updated_at' => date('Y-m-d H:i:s'),
            'fields' => json_encode([['key' => 'phone', 'label' => 'Phone', 'type' => 'text', 'required' => true], ['key' => 'note', 'label' => 'Note', 'type' => 'text']])]);
        $db->insert('import_map', ['source' => 'https://old.example', 'type' => 'collection', 'source_id' => 'office', 'local_id' => $collectionId]);
        $cases = ['spaces' => '   ', 'breaks' => "\t\n", 'no-break' => "\u{00A0}", 'ideographic' => "\u{3000}", 'zero width' => "\u{200B}", 'missing' => null, 'filled' => ' 123 '];
        $items = '';
        $id = 700;
        foreach ($cases as $case => $value) {
            $items .= '<item><title>' . $case . '</title><link>https://old.example/offices/' . $id . '/</link><wp:post_id>' . $id++ . '</wp:post_id><wp:post_type>office</wp:post_type><wp:status>publish</wp:status>'
                . '<wp:postmeta><wp:meta_key>note</wp:meta_key><wp:meta_value><![CDATA[kept]]></wp:meta_value></wp:postmeta>'
                . ($value === null ? '' : '<wp:postmeta><wp:meta_key>phone</wp:meta_key><wp:meta_value><![CDATA[' . $value . ']]></wp:meta_value></wp:postmeta>')
                . '</item>';
        }
        $file = sys_get_temp_dir() . '/talea-wp-blank-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($file, '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">'
            . '<channel><title>WP</title><link>https://old.example</link>' . $items . '</channel></rss>');
        try {
            $state = WpImport::newState(basename($file));
            WpImport::analyze($state, 30, $file);
            $import = new WpImport($db, new Settings($db), '', 0);
            $wp = new WpFile($file);
            (new \ReflectionProperty($import, 'header'))->setValue($import, $wp->header());
            (new \ReflectionProperty($import, 'source'))->setValue($import, 'https://old.example');
            foreach ($wp->items(0) as $p) {
                (new \ReflectionMethod($import, 'collectionItem'))->invokeArgs($import, [$p, &$state]);
            }
        } finally {
            @unlink($file);
        }

        foreach ($cases as $case => $value) {
            $this->assertSame($case === 'filled' ? 1 : 0, (int) $db->value('SELECT visible FROM {collection_items} WHERE name = ?', [$case]), $case);
            $notes = implode("\n", array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $case . '”')));
            $this->assertSame($case !== 'filled', str_contains($notes, 'imported as hidden') && str_contains($notes, 'Phone'), $case);
        }
    }

    public function testSiteImportKeepsUntitledPagesHiddenWithNotice(): void
    {
        $db = $this->db();
        $import = new SiteImport($db, new Settings($db), 0);
        $insert = new \ReflectionMethod($import, 'insert');
        $cases = self::BLANKS + ['empty' => '', 'missing' => null, 'no_slug_a' => '', 'no_slug_b' => "\u{00A0}", 'valid' => 'Real Page', 'valid_nbsp' => "Studio\u{00A0}Nord"];
        $n = 1;
        $slugs = [];
        foreach ($cases as $case => $title) {
            $explicitSlug = str_starts_with($case, 'no_slug_') ? '' : 'page-case-' . $n;
            $pid = Uuid::v4();
            $row = ['public_id' => $pid, 'slug' => $explicitSlug, 'visible' => 1, 'publish_at' => '2099-01-01 00:00:00', 'text' => '<p>' . $case . '</p>']
                + ($title === null ? [] : ['title' => $title]);
            $this->assertTrue($insert->invoke($import, 'pages', $row, $n++), $case . ': page row is kept');
            $slugs[$case] = (string) $db->value('SELECT slug FROM {pages} WHERE public_id = ?', [$pid]);
        }
        $state = SiteImport::newState('untitled-pages.json');
        (new \ReflectionMethod($import, 'keepNotes'))->invokeArgs($import, [&$state]);

        $this->assertNotSame($slugs['no_slug_a'], $slugs['no_slug_b']);
        foreach ($cases as $case => $title) {
            $isValid = str_starts_with($case, 'valid');
            $stored = (array) $db->one('SELECT title, visible, publish_at FROM {pages} WHERE slug = ?', [$slugs[$case]]);
            $this->assertSame($isValid ? $title : '(untitled)', $stored['title'], $case);
            $this->assertSame($isValid ? 1 : 0, (int) $stored['visible'], $case);
            $this->assertSame($isValid ? '2099-01-01 00:00:00' : null, $stored['publish_at'], $case);
            $matched = array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $slugs[$case] . '”') && str_contains($note, 'imported as hidden'));
            $this->assertSame($isValid ? 0 : 1, count($matched), $case);
        }
    }

    public function testSiteImportKeepsUntitledNewsHiddenWithNotice(): void
    {
        $db = $this->db();
        $catPid = Uuid::v4();
        $catId = $db->insert('categories', ['public_id' => $catPid, 'name' => 'General', 'slug' => 'general', 'description' => '', 'language' => '']);
        $import = new SiteImport($db, new Settings($db), 0);
        (new \ReflectionProperty($import, 'ids'))->setValue($import, ['categories' => [$catPid => $catId]]);
        $insert = new \ReflectionMethod($import, 'insert');
        $cases = self::BLANKS + ['empty' => '', 'missing' => null, 'no_slug_a' => '', 'no_slug_b' => "\u{2003}", 'valid' => 'Real News', 'valid_nbsp' => "Studio\u{00A0}Nord"];
        $n = 1;
        $slugs = [];
        foreach ($cases as $case => $title) {
            $explicitSlug = str_starts_with($case, 'no_slug_') ? '' : 'news-case-' . $n;
            $pid = Uuid::v4();
            $row = ['public_id' => $pid, 'slug' => $explicitSlug, 'category_id' => $catPid, 'visible' => 1, 'text' => '<p>' . $case . '</p>']
                + ($title === null ? [] : ['title' => $title]);
            $this->assertTrue($insert->invoke($import, 'news', $row, $n++), $case . ': news row is kept');
            $slugs[$case] = (string) $db->value('SELECT slug FROM {news} WHERE public_id = ?', [$pid]);
        }
        $state = SiteImport::newState('untitled-news.json');
        (new \ReflectionMethod($import, 'keepNotes'))->invokeArgs($import, [&$state]);

        $this->assertNotSame($slugs['no_slug_a'], $slugs['no_slug_b']);
        foreach ($cases as $case => $title) {
            $isValid = str_starts_with($case, 'valid');
            $stored = (array) $db->one('SELECT title, visible FROM {news} WHERE slug = ?', [$slugs[$case]]);
            $this->assertSame($isValid ? $title : '(untitled)', $stored['title'], $case);
            $this->assertSame($isValid ? 1 : 0, (int) $stored['visible'], $case);
            $matched = array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $slugs[$case] . '”') && str_contains($note, 'imported as hidden'));
            $this->assertSame($isValid ? 0 : 1, count($matched), $case);
        }
    }

    public function testSiteImportKeepsUnnamedCategoriesWithNotice(): void
    {
        $db = $this->db();
        $import = new SiteImport($db, new Settings($db), 0);
        $insert = new \ReflectionMethod($import, 'insert');
        $cases = self::BLANKS + ['empty' => '', 'missing' => null, 'no_slug_a' => '', 'no_slug_b' => "\u{3000}", 'valid' => 'Releases', 'valid_nbsp' => "Q1\u{00A0}News"];
        $n = 1;
        $slugs = [];
        foreach ($cases as $case => $name) {
            $explicitSlug = str_starts_with($case, 'no_slug_') ? '' : 'cat-case-' . $n;
            $pid = Uuid::v4();
            $row = ['public_id' => $pid, 'slug' => $explicitSlug, 'description' => $case] + ($name === null ? [] : ['name' => $name]);
            $this->assertTrue($insert->invoke($import, 'categories', $row, $n++), $case . ': category row is kept');
            $slugs[$case] = (string) $db->value('SELECT slug FROM {categories} WHERE public_id = ?', [$pid]);
        }
        $state = SiteImport::newState('unnamed-categories.json');
        (new \ReflectionMethod($import, 'keepNotes'))->invokeArgs($import, [&$state]);

        $this->assertNotSame($slugs['no_slug_a'], $slugs['no_slug_b']);
        foreach ($cases as $case => $name) {
            $isValid = str_starts_with($case, 'valid');
            $storedName = (string) $db->value('SELECT name FROM {categories} WHERE slug = ?', [$slugs[$case]]);
            $this->assertSame($isValid ? $name : '(untitled)', $storedName, $case);
            $matched = array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $slugs[$case] . '”') && str_contains($note, 'name empty'));
            $this->assertSame($isValid ? 0 : 1, count($matched), $case);
        }
    }

    public function testSiteImportKeepsUnnamedCollectionsWithNotice(): void
    {
        $db = $this->db();
        $import = new SiteImport($db, new Settings($db), 0);
        $insert = new \ReflectionMethod($import, 'insert');
        $cases = self::BLANKS + ['empty' => '', 'missing' => null, 'no_slug_a' => '', 'no_slug_b' => "\u{200B}", 'valid' => 'Projects', 'valid_nbsp' => "Case\u{00A0}Studies"];
        $n = 1;
        $slugs = [];
        foreach ($cases as $case => $name) {
            $explicitSlug = str_starts_with($case, 'no_slug_') ? '' : 'col-case-' . $n;
            $pid = Uuid::v4();
            $row = ['public_id' => $pid, 'slug' => $explicitSlug, 'detail' => 1, 'fields' => []] + ($name === null ? [] : ['name' => $name]);
            $this->assertTrue($insert->invoke($import, 'collections', $row, $n++), $case . ': collection row is kept');
            $slugs[$case] = (string) $db->value('SELECT slug FROM {collections} WHERE public_id = ?', [$pid]);
        }
        $state = SiteImport::newState('unnamed-collections.json');
        (new \ReflectionMethod($import, 'keepNotes'))->invokeArgs($import, [&$state]);

        $this->assertNotSame($slugs['no_slug_a'], $slugs['no_slug_b']);
        foreach ($cases as $case => $name) {
            $isValid = str_starts_with($case, 'valid');
            $storedName = (string) $db->value('SELECT name FROM {collections} WHERE slug = ?', [$slugs[$case]]);
            $this->assertSame($isValid ? $name : '(untitled)', $storedName, $case);
            $matched = array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $slugs[$case] . '”') && str_contains($note, 'name empty'));
            $this->assertSame($isValid ? 0 : 1, count($matched), $case);
        }
    }

    public function testSiteImportKeepsUnnamedCollectionItemsHiddenWithNotice(): void
    {
        $db = $this->db();
        $colPid = Uuid::v4();
        $colId = $db->insert('collections', ['public_id' => $colPid, 'name' => 'Directory', 'slug' => 'directory', 'preset' => '', 'detail' => 1,
            'fields' => json_encode([['key' => 'role', 'label' => 'Role', 'type' => 'text']]), 'updated_at' => date('Y-m-d H:i:s')]);
        $import = new SiteImport($db, new Settings($db), 0);
        (new \ReflectionProperty($import, 'ids'))->setValue($import, ['collections' => [$colPid => $colId]]);
        $insert = new \ReflectionMethod($import, 'insert');
        $cases = self::BLANKS + ['empty' => '', 'missing' => null, 'no_slug_a' => '', 'no_slug_b' => "\u{202F}", 'valid' => 'Alice', 'valid_nbsp' => "Anna\u{00A0}Berg"];
        $n = 1;
        $slugs = [];
        foreach ($cases as $case => $name) {
            $explicitSlug = str_starts_with($case, 'no_slug_') ? '' : 'item-case-' . $n;
            $pid = Uuid::v4();
            $row = ['public_id' => $pid, 'collection_id' => $colPid, 'slug' => $explicitSlug, 'visible' => 1, 'publish_at' => '2099-01-01 00:00:00',
                'data' => ['role' => 'Member']] + ($name === null ? [] : ['name' => $name]);
            $this->assertTrue($insert->invoke($import, 'collection_items', $row, $n++), $case . ': collection item row is kept');
            $slugs[$case] = (string) $db->value('SELECT slug FROM {collection_items} WHERE public_id = ?', [$pid]);
        }
        $state = SiteImport::newState('unnamed-items.json');
        (new \ReflectionMethod($import, 'keepNotes'))->invokeArgs($import, [&$state]);

        $this->assertNotSame($slugs['no_slug_a'], $slugs['no_slug_b']);
        foreach ($cases as $case => $name) {
            $isValid = str_starts_with($case, 'valid');
            $stored = (array) $db->one('SELECT name, visible, publish_at FROM {collection_items} WHERE collection_id = ? AND slug = ?', [$colId, $slugs[$case]]);
            $this->assertSame($isValid ? $name : '(untitled)', $stored['name'], $case);
            $this->assertSame($isValid ? 1 : 0, (int) $stored['visible'], $case);
            $this->assertSame($isValid ? '2099-01-01 00:00:00' : null, $stored['publish_at'], $case);
            $matched = array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $slugs[$case] . '”') && str_contains($note, 'imported as hidden'));
            $this->assertSame($isValid ? 0 : 1, count($matched), $case);
        }
    }

    public function testWordPressImportKeepsUntitledPagesHiddenWithNotice(): void
    {
        $db = $this->db();
        $cases = self::BLANKS + ['empty' => '', 'entity_blank' => '&nbsp;&#8203;', 'valid' => 'About Studio', 'valid_nbsp' => "Studio\u{00A0}Nord"];
        $items = '';
        $id = 800;
        $slugByCase = [];
        foreach ($cases as $case => $title) {
            $slug = 'wp-page-' . $id;
            $slugByCase[$case] = $slug;
            $items .= '<item><title><![CDATA[' . $title . ']]></title><link>https://old.example/' . $slug . '/</link><wp:post_id>' . $id++ . '</wp:post_id>'
                . '<wp:post_name>' . $slug . '</wp:post_name><wp:post_type>page</wp:post_type><wp:status>publish</wp:status>'
                . '<content:encoded><![CDATA[<p>Body ' . $case . '</p>]]></content:encoded></item>';
        }
        $state = $this->runWordPressImport($items);

        foreach ($cases as $case => $title) {
            $isValid = str_starts_with($case, 'valid');
            $slug = $slugByCase[$case];
            $stored = (array) $db->one('SELECT title, visible FROM {pages} WHERE slug = ?', [$slug]);
            $this->assertSame($isValid ? $title : '(untitled)', $stored['title'], $case);
            $this->assertSame($isValid ? 1 : 0, (int) $stored['visible'], $case);
            $matched = array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $slug . '”') && str_contains($note, 'imported as hidden'));
            $this->assertSame($isValid ? 0 : 1, count($matched), $case);
        }
    }

    public function testWordPressImportKeepsUntitledPostsHiddenWithNotice(): void
    {
        $db = $this->db();
        $cases = self::BLANKS + ['empty' => '', 'entity_blank' => '&nbsp;&#8203;', 'valid' => 'Launch Day', 'valid_nbsp' => "Studio\u{00A0}Nord"];
        $items = '';
        $id = 850;
        $slugByCase = [];
        foreach ($cases as $case => $title) {
            $slug = 'wp-post-' . $id;
            $slugByCase[$case] = $slug;
            $items .= '<item><title><![CDATA[' . $title . ']]></title><link>https://old.example/blog/' . $slug . '/</link><wp:post_id>' . $id++ . '</wp:post_id>'
                . '<wp:post_name>' . $slug . '</wp:post_name><wp:post_type>post</wp:post_type><wp:status>publish</wp:status>'
                . '<content:encoded><![CDATA[<p>Post ' . $case . '</p>]]></content:encoded></item>';
        }
        $state = $this->runWordPressImport($items);

        foreach ($cases as $case => $title) {
            $isValid = str_starts_with($case, 'valid');
            $slug = $slugByCase[$case];
            $stored = (array) $db->one('SELECT title, visible FROM {news} WHERE slug = ?', [$slug]);
            $this->assertSame($isValid ? $title : '(untitled)', $stored['title'], $case);
            $this->assertSame($isValid ? 1 : 0, (int) $stored['visible'], $case);
            $matched = array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $slug . '”') && str_contains($note, 'imported as hidden'));
            $this->assertSame($isValid ? 0 : 1, count($matched), $case);
        }
    }

    public function testWordPressImportKeepsUnnamedCollectionItemsHiddenWithNotice(): void
    {
        $db = $this->db();
        $cases = self::BLANKS + [
            'empty' => '',
            'entity_blank' => '&nbsp;&#8203;',
            'future_blank' => " \u{00A0} ",
            'no_slug_a' => '',
            'no_slug_b' => "\u{00A0}",
            'valid' => 'Solar Roof',
            'valid_nbsp' => "Studio\u{00A0}Nord",
        ];
        $items = '';
        $id = 900;
        $postIdByCase = [];
        foreach ($cases as $case => $title) {
            $postId = $id++;
            $postIdByCase[$case] = (string) $postId;
            $explicitSlug = str_starts_with($case, 'no_slug_') ? '' : 'wp-project-' . $postId;
            $status = $case === 'future_blank' ? 'future' : 'publish';
            $items .= '<item><title><![CDATA[' . $title . ']]></title><link>https://old.example/projects/' . ($explicitSlug !== '' ? $explicitSlug : $postId) . '/</link>'
                . '<wp:post_id>' . $postId . '</wp:post_id><wp:post_date>2099-05-01 10:00:00</wp:post_date>'
                . '<wp:post_name>' . $explicitSlug . '</wp:post_name><wp:post_type>project</wp:post_type><wp:status>' . $status . '</wp:status>'
                . '<wp:postmeta><wp:meta_key>client</wp:meta_key><wp:meta_value><![CDATA[ACME ' . $case . ']]></wp:meta_value></wp:postmeta>'
                . '<content:encoded><![CDATA[<p>Project ' . $case . '</p>]]></content:encoded></item>';
        }
        $state = $this->runWordPressImport($items);

        $slugByCase = [];
        foreach ($postIdByCase as $case => $postId) {
            $localId = (int) $db->value("SELECT local_id FROM {import_map} WHERE type = 'item' AND source_id = ?", [$postId]);
            $this->assertGreaterThan(0, $localId, $case . ': collection item row is kept');
            $slugByCase[$case] = (string) $db->value('SELECT slug FROM {collection_items} WHERE item_id = ?', [$localId]);
        }
        $this->assertNotSame($slugByCase['no_slug_a'], $slugByCase['no_slug_b']);

        foreach ($cases as $case => $title) {
            $isValid = str_starts_with($case, 'valid');
            $slug = $slugByCase[$case];
            $stored = (array) $db->one('SELECT name, visible, publish_at, data FROM {collection_items} WHERE slug = ?', [$slug]);
            $this->assertSame($isValid ? $title : '(untitled)', $stored['name'], $case);
            $this->assertSame($isValid ? 1 : 0, (int) $stored['visible'], $case);
            $this->assertNull($stored['publish_at'], $case);
            $this->assertSame('ACME ' . $case, (json_decode((string) $stored['data'], true) ?: [])['client'] ?? null, $case);
            $matched = array_filter($state['errors'], static fn (string $note): bool => str_contains($note, '“' . $slug . '”') && str_contains($note, 'name empty') && str_contains($note, 'imported as hidden'));
            $this->assertSame($isValid ? 0 : 1, count($matched), $case);
        }
    }

    /** @return array<string, mixed> */
    private function runWordPressImport(string $itemsXml): array
    {
        $file = sys_get_temp_dir() . '/talea-wp-blank-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($file, '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">'
            . '<channel><title>WP</title><link>https://old.example</link>' . $itemsXml . '</channel></rss>');
        $authorId = $this->db()->insert('users', ['username' => 'wp_imp_' . bin2hex(random_bytes(3)), 'email' => 'wp-' . bin2hex(random_bytes(3)) . '@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT), 'name' => 'Importer', 'admin' => 2]);
        try {
            $state = WpImport::newState(basename($file));
            WpImport::analyze($state, 30, $file);
            $import = new WpImport($this->db(), new Settings($this->db()), '', $authorId);
            $wp = new WpFile($file);
            (new \ReflectionProperty($import, 'header'))->setValue($import, $wp->header());
            (new \ReflectionProperty($import, 'source'))->setValue($import, WpImport::source('https://old.example'));
            foreach ($wp->items(0) as $p) {
                $method = match ($p['type']) {
                    'page' => 'page',
                    'post' => 'article',
                    default => 'collectionItem',
                };
                (new \ReflectionMethod($import, $method))->invokeArgs($import, [$p, &$state]);
            }

            return $state;
        } finally {
            @unlink($file);
        }
    }

    /** One required field of every collection field type. @return list<array<string, mixed>> */
    private function requiredFields(): array
    {
        return array_map(static fn (string $type): array => ['key' => 'f_' . $type, 'label' => 'Field ' . $type, 'type' => $type, 'required' => true]
            + ($type === 'radio' ? ['options' => ['Red']] : []) + ($type === 'item' ? ['collection' => 'other'] : []), array_keys(Collections::FIELD_TYPES));
    }

    private function category(): int
    {
        return $this->db()->insert('categories', ['name' => 'Releases', 'slug' => 'releases', 'description' => '', 'language' => '']);
    }

    private function app(array $post = []): App
    {
        static $user = null;
        $db = $this->db();
        if ($user === null || $db->one('SELECT * FROM {users} WHERE user_id = ?', [$user]) === null) {
            $user = $db->insert('users', ['username' => 'admin_' . bin2hex(random_bytes(3)), 'email' => 'admin-' . bin2hex(random_bytes(4)) . '@example.test',
                'password' => password_hash('secret', PASSWORD_DEFAULT), 'name' => 'Admin', 'admin' => 2]);
        }
        $_SESSION = ['_csrf' => 'test-csrf'];
        $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request([], $post, [
            'REQUEST_METHOD' => $post !== [] ? 'POST' : 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test', 'REMOTE_ADDR' => '203.0.113.40', 'SCRIPT_NAME' => '/index.php',
        ]), null, $db);
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        (new \ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$user]));
        $app->request->setOrigin('https://example.test');

        return $app;
    }

    private function tools(): Tools
    {
        $app = $this->app();
        $app->auth()->useConnection('Test', 'full', 'all');

        return new Tools($app);
    }

    /** Runs an admin action with a posted form. @param class-string $module */
    private function admin(string $module, string $action, array $post): void
    {
        $previous = $_POST;
        try {
            $_POST = $post;
            (new \ReflectionMethod($module, $action))->invoke(new $module(new \Talea\Admin\Kernel($this->app($post))));
        } finally {
            $_POST = $previous;
        }
    }
}
