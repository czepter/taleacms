<?php

declare(strict_types=1);

namespace Talea\Tests\Site\PagesNews;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The site search over a whole site: one ranked list of pages, collection items and news, from the stored search text, with the matched words
 * marked, a true total, folding of letters, text a page hides left out, and only what a visitor may find. Runs on MySQL, PostgreSQL and SQLite.
 */
#[Group('site')]
final class SiteSearchTest extends SiteTestCase
{
    private static int $builderPage = 0;

    /** @return list<string> the titles of the results on one page of /search */
    private function titles(string $query, int $page = 1): array
    {
        $body = $this->site()->client('search-visitor')->get('/search?q=' . rawurlencode($query) . ($page > 1 ? '&page=' . $page : ''))->body;
        preg_match('#<ol class="search-results">(.*?)</ol>#s', $body, $list);
        preg_match_all('#<li><a href="[^"]*">(.*?)</a>#', $list[1] ?? '', $m);

        return array_map(fn (string $t): string => html_entity_decode($t, ENT_QUOTES | ENT_HTML5), $m[1]);
    }

    private function body(string $query): string
    {
        return $this->site()->client('search-visitor')->get('/search?q=' . rawurlencode($query))->body;
    }

    public function testTheContentIsCreated(): void
    {
        $site = $this->site();
        $site->mcp('create_page', ['title' => 'Hauptstra' . "\u{df}" . 'e guide', 'slug' => 'main-street', 'content' => '<p>Our shop is in ' . "\u{141}\u{f3}d\u{17a}" . '. Czy si' . "\u{119}" . ' uda nas znale' . "\u{17a}" . 'c? Timetable of the tram.</p>', 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Mandarin', 'slug' => 'mandarin', 'content' => '<p>' . "\u{4f60}\u{597d}\u{4e16}\u{754c}" . ' welcome</p>', 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Zebra facts', 'slug' => 'zebra-facts', 'content' => '<p>Stripes.</p>', 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Animals overview', 'slug' => 'animals', 'content' => '<p>We love zebra, zebra, zebra pictures and zebra.</p>', 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Draft zebra', 'slug' => 'draft-zebra', 'content' => '<p>zebra</p>', 'visible' => false]);
        $site->mcp('create_page', ['title' => 'Unlisted zebra', 'slug' => 'unlisted-zebra', 'content' => '<p>zebra</p>', 'visible' => true, 'noindex' => true]);
        $site->mcp('create_page', ['title' => 'Locked zebra', 'slug' => 'locked-zebra', 'content' => '<p>zebra</p>', 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Trashed zebra', 'slug' => 'trashed-zebra', 'content' => '<p>zebra</p>', 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Gated zebra', 'slug' => 'gated-zebra', 'content' => '<p>zebra</p>', 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Builder page', 'slug' => 'builder-page', 'content' => '<p>placeholder</p>', 'visible' => true]);
        $site->mcp('create_page', ['title' => 'Zebra in German', 'slug' => 'zebra-de', 'content' => '<p>zebra</p>', 'visible' => true]);
        $site->exec('UPDATE tl_pages SET password_hash = ? WHERE slug = ?', [password_hash('secret-zebra', PASSWORD_DEFAULT), 'locked-zebra']);
        $site->exec("UPDATE tl_pages SET language = 'de' WHERE slug = 'zebra-de'");
        $site->mcp('trash_page', ['id' => $site->publicId('pages', (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'trashed-zebra'"))]);
        $site->exec('INSERT INTO tl_member_groups (name, created_at) VALUES (?, ?)', ['Clients', date('Y-m-d H:i:s')]);
        $site->exec("INSERT INTO tl_content_groups (content_type, content_id, group_id) SELECT 'page', p.page_id, g.group_id FROM tl_pages p, tl_member_groups g WHERE p.slug = 'gated-zebra' AND g.name = 'Clients'");

        $category = (string) $site->value('SELECT name FROM tl_categories ORDER BY category_id LIMIT 1');
        $site->mcpResult('create_news', ['title' => 'Zebra news', 'category' => $category, 'content' => '<p>The zebra herd moved.</p>']);
        $site->exec("UPDATE tl_news SET visible = 1, published_at = NOW() - INTERVAL 1 DAY WHERE title = 'Zebra news'");

        $site->exec('INSERT INTO tl_collections (name, slug, fields, detail) VALUES (?, ?, ?, 1)', ['Keepers', 'keepers', json_encode([['key' => 'bio', 'label' => 'Bio', 'type' => 'lines'], ['key' => 'photo', 'label' => 'Photo', 'type' => 'image']])]);
        $site->mcp('save_collection_item', ['collection' => 'keepers', 'name' => 'Zebra keeper', 'values' => ['bio' => 'Looks after the zebra stables.', 'photo' => '/media/zebra-photo.jpg'], 'visible' => true]);
        $this->assertSame('1', (string) $site->value("SELECT COUNT(*) FROM tl_collection_items WHERE name = 'Zebra keeper'"));
        $this->assertSame('2', (string) $site->value('SELECT COUNT(*) FROM tl_news'), 'the news item and the one of the starter');
        $site->clearPageCache();
    }

    #[Depends('testTheContentIsCreated')]
    public function testOneRankedListOfPagesItemsAndNews(): void
    {
        $titles = $this->titles('zebra');
        $this->assertSame('Animals overview', $titles[3] ?? null, 'a word in the title weighs more than five in the text');
        $this->assertEqualsCanonicalizing(['Zebra facts', 'Zebra keeper', 'Zebra news'], array_slice($titles, 0, 3), 'pages, items and news in one list');
        $this->assertCount(4, $titles, 'only what a visitor may find: not the draft, the unlisted, the locked, the trashed, the gated or the German one');
        $body = $this->body('zebra');
        $this->assertStringContainsString('Found: 4', $body);
        $this->assertStringContainsString('<mark>zebra</mark>', $body, 'the matched word is marked in the snippet');
        $this->assertSame(['Zebra keeper'], $this->titles('stables'), 'the text of an item field is searched');
        $this->assertStringNotContainsString('zebra-photo', $this->body('photo'), 'an image path is not text');
    }

    #[Depends('testTheContentIsCreated')]
    public function testFoldingFindsPolishAndSharpS(): void
    {
        $this->assertSame(['Hauptstra' . "\u{df}" . 'e guide'], $this->titles('hauptstrasse'), 'ß is ss');
        $this->assertSame(['Hauptstra' . "\u{df}" . 'e guide'], $this->titles('lodz'), 'Łódź is lodz');
        $this->assertSame(['Hauptstra' . "\u{df}" . 'e guide'], $this->titles('sie uda'), 'się is sie, not si');
        $this->assertStringContainsString('<mark>' . "\u{141}\u{f3}d\u{17a}" . '</mark>', $this->body('LODZ'), 'the original letters are marked');
        $this->assertSame(['Mandarin'], $this->titles("\u{597d}"), 'a single Chinese character is a query');
        $this->assertStringContainsString('<mark>' . "\u{597d}" . '</mark>', $this->body("\u{597d}"));
        $this->assertStringContainsString('Enter at least 3 characters.', $this->body('ab'));
    }

    #[Depends('testTheContentIsCreated')]
    public function testClaudeSearchesTheSiteLikeAVisitor(): void
    {
        $site = $this->site();
        $found = $site->mcpResult('search_site', ['query' => 'zebra']);
        $this->assertSame(4, $found['total']);
        $this->assertSame('Animals overview', $found['results'][3]['title'] ?? null, 'the same ranking as the public search');
        $this->assertSame('page', $found['results'][3]['kind']);
        $this->assertStringEndsWith('/animals', $found['results'][3]['url']);
        $this->assertStringContainsString('zebra', $found['results'][3]['excerpt']);
        $this->assertStringNotContainsString('<mark>', $found['results'][3]['excerpt'], 'the excerpt is plain text');
        $this->assertContains('results', $found['untrusted'] ?? [], 'text from the site is marked as untrusted');
        $this->assertCount(2, $site->mcpResult('search_site', ['query' => 'zebra', 'limit' => 2])['results']);
        $this->assertSame('Hauptstra' . "\u{df}" . 'e guide', $site->mcpResult('search_site', ['query' => 'LODZ'])['results'][0]['title'], 'folded like the site search');
        $this->assertStringContainsString('at least 3 characters', $site->mcpText('search_site', ['query' => 'ab']), 'a query that is too short is refused with the reason');
        $titles = array_column($site->mcpResult('list_pages', ['search' => 'zebra']), 'title');
        $this->assertContains('Draft zebra', $titles, 'list_pages with search also lists what visitors cannot find');
        $this->assertContains('Unlisted zebra', $titles);
        $this->assertNotContains('Trashed zebra', $titles);
        $this->assertNotContains('Zebra keeper', $titles, 'pages only');
        $this->assertNotContains('Mandarin', $titles);
        $this->assertGreaterThan(count($titles), count($site->mcpResult('list_pages')), 'without search every page');
    }

    #[Depends('testTheContentIsCreated')]
    public function testWhatAPageHidesIsNotSearchable(): void
    {
        $site = $this->site();
        self::$builderPage = (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'builder-page'");
        $site->exec("INSERT INTO tl_components (name, properties, build) VALUES ('Shipping note', '[]', ?)", [json_encode(['v' => 1, 'children' => [['id' => 'k1', 'type' => 'text', 'tag' => 'div', 'content' => ['html' => '<p>Components carry parcels</p>']]]])]);
        $component = (int) $site->value("SELECT component_id FROM tl_components WHERE name = 'Shipping note'");
        $build = ['v' => 1, 'children' => [
            ['id' => 'a1', 'type' => 'section', 'tag' => 'section', 'content' => [], 'children' => [['id' => 'a2', 'type' => 'text', 'tag' => 'div', 'content' => ['html' => '<p>Public mussels</p>']]]],
            ['id' => 'b1', 'type' => 'section', 'tag' => 'section', 'content' => [], 'conditions' => ['signed_in' => 'yes'], 'children' => [['id' => 'b2', 'type' => 'text', 'tag' => 'div', 'content' => ['html' => '<p>Secret oysters</p>']]]],
            ['id' => 'b3', 'type' => 'section', 'tag' => 'section', 'content' => [], 'conditions' => ['signed_in' => 'no'], 'children' => [['id' => 'b4', 'type' => 'text', 'tag' => 'div', 'content' => ['html' => '<p>Visitors lobsters</p>']]]],
            ['id' => 'c1', 'type' => 'tabs', 'tag' => 'div', 'content' => ['tabs' => [['name' => 'Shipping', 'content' => '<p>Tabby cats travel free</p>']]]],
            ['id' => 'd1', 'type' => 'custom_html', 'tag' => 'div', 'content' => ['code' => '<div>Pelicans open at nine</div><script>var hidden = 1;</script>']],
            ['id' => 'e1', 'type' => 'component', 'tag' => 'div', 'content' => ['component' => (string) $component, 'values' => []]],
        ]];
        // a page published before the hidden text was left out: its stored text still holds the hidden section, its index is not there yet
        $site->exec('UPDATE tl_pages SET build = ?, text = ?, search_text = NULL WHERE page_id = ?', [json_encode($build), '<p>Public mussels</p><p>Secret oysters</p>', self::$builderPage]);

        $this->assertSame(['Builder page'], $this->titles('mussels'), 'the page is indexed when the search needs it');
        $this->assertSame([], $this->titles('oysters'), 'a section for signed-in people is not found');
        $this->assertSame(['Builder page'], $this->titles('lobsters'), 'a section for visitors who are not signed in is');
        $this->assertSame(['Builder page'], $this->titles('cats'), 'tabs are searched');
        $this->assertSame(['Builder page'], $this->titles('pelicans'), 'the text of a Custom HTML element is searched');
        $this->assertSame([], $this->titles('hidden'), 'not its script');
        $this->assertSame(['Builder page'], $this->titles('parcels'), 'the text of a component is searched');
        $this->assertStringNotContainsString('oysters', (string) $site->value('SELECT text FROM tl_pages WHERE page_id = ?', [self::$builderPage]), 'the stored text of the page is corrected');
        $this->assertStringContainsString('lobsters', (string) $site->value('SELECT text FROM tl_pages WHERE page_id = ?', [self::$builderPage]));
    }

    #[Depends('testTheContentIsCreated')]
    public function testNewsHiddenFromSearchEnginesIsNotInTheSearchEither(): void
    {
        $site = $this->site();
        $this->assertContains('Zebra news', $this->titles('zebra'));
        $site->exec("UPDATE tl_news SET noindex = 1 WHERE title = 'Zebra news'");
        $this->assertNotContains('Zebra news', $this->titles('zebra'), 'news with noindex is hidden like a page with noindex');
        $this->assertNotContains('Zebra news', array_column($site->mcpResult('search_site', ['query' => 'zebra'])['results'], 'title'), 'and from Claude\'s search_site');
        $site->exec("UPDATE tl_news SET noindex = 0 WHERE title = 'Zebra news'");
        $this->assertContains('Zebra news', $this->titles('zebra'));
    }

    #[Depends('testWhatAPageHidesIsNotSearchable')]
    public function testADeletedComponentIsNotSearchableOnThePagesThatUsedIt(): void
    {
        $site = $this->site();
        $this->assertSame(['Builder page'], $this->titles('parcels'));
        $component = $site->publicId('components', (int) $site->value("SELECT component_id FROM tl_components WHERE name = 'Shipping note'"));
        $site->mcpConfirmedResult('delete_component', ['id' => $component]);
        $this->assertSame([], $this->titles('parcels'), 'the text of a deleted component is not found any more');
        $this->assertSame(['Builder page'], $this->titles('mussels'), 'the rest of the page is');
    }

    #[Depends('testTheContentIsCreated')]
    public function testASavedPageIsIndexedAgain(): void
    {
        $site = $this->site();
        $site->mcp('update_page', ['id' => $site->publicId('pages', (int) $site->value("SELECT page_id FROM tl_pages WHERE slug = 'animals'")), 'content' => '<p>Now about giraffes.</p>']);
        $this->assertSame(['Animals overview'], $this->titles('giraffes'));
        $this->assertNotContains('Animals overview', $this->titles('zebra'), 'the old text is gone from the index');
    }

    #[Depends('testASavedPageIsIndexedAgain')]
    public function testTheTotalIsTrueAndTheListIsPaged(): void
    {
        $site = $this->site();
        for ($i = 1; $i <= 105; $i++) {
            $site->exec('INSERT INTO tl_pages (title, slug, text, visible, search_text) VALUES (?, ?, ?, 1, ?)', ['Quokka ' . $i, 'quokka-' . $i, '', 'quokka ' . $i]);
        }
        $body = $this->body('quokka');
        $this->assertStringContainsString('Showing the best 100 of 105', $body, 'the best ones are ranked, the total is the real one');
        $this->assertCount(9, $this->titles('quokka'), 'nine a page, the setting of the news lists');
        $this->assertCount(1, $this->titles('quokka', 12), 'the last page of the 100 ranked ones');
        $this->assertSame(404, $this->site()->client('search-visitor')->get('/search?q=quokka&page=13')->status, 'past the end');
    }

    #[Depends('testTheContentIsCreated')]
    public function testTheBackgroundJobFillsWhatIsMissing(): void
    {
        $site = $this->site();
        $site->exec("UPDATE tl_pages SET search_text = NULL WHERE slug LIKE 'quokka-%'");
        $this->assertGreaterThan(100, (int) $site->value('SELECT COUNT(*) FROM tl_pages WHERE search_text IS NULL'));
        $status = $site->admin()->get('/admin.php?module=status')->body;
        $this->assertStringContainsString('Site search index', $status, 'System status shows what is not indexed yet');
        $this->assertMatchesRegularExpression('/\d+ page\(s\), 0 collection item\(s\) and 0 news item\(s\) are not in the search yet/', $status);
        for ($i = 0; $i < 5; $i++) {
            $site->exec("UPDATE tl_jobs SET last_run = '2000-01-01 00:00:00' WHERE name = 'search_index'");
            $site->runTasks();
        }
        $this->assertSame('0', (string) $site->value('SELECT COUNT(*) FROM tl_pages WHERE search_text IS NULL'), 'a slice a run until nothing is left');
        $this->assertStringContainsString('every page, collection item and news item is in the search', $site->admin()->get('/admin.php?module=status')->body);
    }
}
