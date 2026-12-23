<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** The address of a collection or of an item changes: old addresses redirect and everything naming the slug follows (Builder\CollectionAddresses). */
#[Group('site')]
final class CollectionAddressTest extends SiteTestCase
{
    /* ---------- helpers ---------- */

    /** @param list<array<string, mixed>> $fields */
    private function collection(string $slug, array $fields = [['key' => 'note', 'label' => 'Note', 'type' => 'text']], bool $pages = true): void
    {
        $this->site()->mcpText('create_collection', ['name' => ucfirst($slug), 'slug' => $slug, 'item_pages' => $pages, 'fields' => $fields]);
        $this->assertSame('1', (string) $this->site()->value('SELECT COUNT(*) FROM tl_collections WHERE slug = ?', [$slug]), "collection $slug");
    }

    /** @param array<string, mixed> $extra */
    private function item(string $collection, string $slug, array $extra = []): string
    {
        $this->site()->mcpText('save_collection_item', $extra + ['collection' => $collection, 'name' => ucfirst($slug), 'slug' => $slug, 'visible' => true]);

        return $this->itemId($collection, $slug, (string) ($extra['language'] ?? ''));
    }

    private function itemId(string $collection, string $slug, string $language = ''): string
    {
        $id = (string) $this->site()->value('SELECT i.public_id FROM tl_collection_items i JOIN tl_collections c ON c.collection_id = i.collection_id WHERE c.slug = ? AND i.slug = ? AND i.language = ?', [$collection, $slug, $language]);
        $this->assertNotSame('', $id, "item $collection/$slug");

        return $id;
    }

    private function collectionPid(string $slug): string
    {
        return (string) $this->site()->value('SELECT public_id FROM tl_collections WHERE slug = ?', [$slug]);
    }

    private function renameCollection(string $from, string $to): void
    {
        $this->site()->mcpText('update_collection', ['collection' => $from, 'slug' => $to]);
        $this->assertNotSame('', $this->collectionPid($to), "collection renamed $from -> $to");
    }

    private function renameItem(string $collection, string $id, string $slug): void
    {
        $this->site()->mcpText('save_collection_item', ['collection' => $collection, 'id' => $id, 'slug' => $slug]);
        $this->assertSame($slug, (string) $this->site()->value('SELECT slug FROM tl_collection_items WHERE public_id = ?', [$id]));
    }

    /** Where an address ends for a visitor, following redirects with a hop limit: [path, status, redirects followed]. */
    private function follow(string $path): array
    {
        $visitor = $this->site()->client('follow');
        for ($hops = 0; $hops <= 6; $hops++) {
            $response = $visitor->get($path);
            if (!in_array($response->status, [301, 302, 307, 308], true)) {
                return [$path, $response->status, $hops];
            }
            $path = (string) parse_url($response->redirect, PHP_URL_PATH);
        }
        $this->fail("redirect loop at $path");
    }

    private function assertMoved(string $from, string $to): void
    {
        $response = $this->site()->client('follow')->get($from);
        $this->assertSame(301, $response->status, "$from: status");
        $this->assertSame($to, (string) parse_url($response->redirect, PHP_URL_PATH), "$from: target");
        $this->assertSame([$to, 200, 1], $this->follow($from), "$from ends at $to in one step");
    }

    /** @param list<array<string, mixed>> $children */
    private function page(string $slug, array $children): void
    {
        $this->site()->mcpText('create_page', ['title' => ucfirst($slug), 'slug' => $slug, 'visible' => true]);
        $id = (string) $this->site()->value('SELECT public_id FROM tl_pages WHERE slug = ?', [$slug]);
        $text = $this->site()->mcpText('save_build', ['id' => $id, 'publish' => true, 'build' => ['v' => 1, 'children' => [['type' => 'section', 'children' => $children]]]]);
        $this->assertStringContainsString('published', $text);
    }

    private function column(string $sql, array $params = []): string
    {
        return (string) $this->site()->value($sql, $params);
    }

    /** @return list<string> "from>to" of every redirect whose source or target mentions the needle */
    private function redirects(string $needle): array
    {
        $rows = $this->site()->rows('SELECT from_path, to_path FROM tl_redirects WHERE from_path LIKE ? OR to_path LIKE ? ORDER BY from_path', ["%$needle%", "%$needle%"]);

        return array_map(fn (array $r): string => $r['from_path'] . '>' . $r['to_path'], $rows);
    }

    private static function uuid(): string
    {
        return \Talea\Core\Uuid::v4();
    }

    /* ---------- items ---------- */

    public function testARenamedItemRedirectsAndItsLinksAreHealed(): void
    {
        $this->collection('team');
        $anna = $this->item('team', 'anna');
        $ben = $this->item('team', 'ben');
        $cleo = $this->item('team', 'cleo');
        $this->page('team-links', [['type' => 'button', 'content' => ['text' => 'A', 'link' => '/team/anna']], ['type' => 'button', 'content' => ['text' => 'B', 'link' => '/team/ben']]]);

        $this->adminPost('/admin.php?module=collections&action=save_item', ['collection_id' => $this->collectionPid('team'), 'item_id' => $anna, 'name' => 'Anna', 'slug' => 'anne', 'data' => ['note' => 'x'], 'visible' => 1]);
        $this->assertMoved('/team/anna', '/team/anne');

        $this->renameItem('team', $ben, 'benjamin');
        $this->assertMoved('/team/ben', '/team/benjamin');

        $this->site()->mcpText('save_collection_items', ['collection' => 'team', 'items' => [['id' => $cleo, 'slug' => 'clara']]]);
        $this->assertMoved('/team/cleo', '/team/clara');

        $build = $this->column("SELECT build FROM tl_pages WHERE slug = 'team-links'");
        $this->assertStringContainsString('"/team/anne"', $build);
        $this->assertStringContainsString('"/team/benjamin"', $build);
    }

    public function testRenamingACollectionRedirectsItsItemsAndHealsLinks(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $this->collection('works');
        $this->item('works', 'roof');
        $this->item('works', 'roof', ['language' => 'de', 'name' => 'Dach']);
        $door = $this->item('works', 'door-old');
        $this->renameItem('works', $door, 'door'); // an exact redirect into the collection that must not become a chain
        $this->page('works-list', [['type' => 'collection_list', 'content' => ['collection' => 'works'], 'children' => [['type' => 'heading', 'content' => ['text' => 'Card {{name}}']]]]]);
        $this->page('works-links', [['type' => 'button', 'content' => ['text' => 'works/roof', 'link' => '/works/roof#top']], ['type' => 'text', 'content' => ['html' => '<p>/works/roof <a href="/de/works/roof">Dach</a></p>']]]);

        $this->renameCollection('works', 'projects');

        $this->assertMoved('/works/roof', '/projects/roof');
        $this->assertMoved('/de/works/roof', '/de/projects/roof');
        $this->assertMoved('/works/door-old', '/projects/door');
        $this->assertPage('/works-list', 200, ['Card Roof', 'Card Door'], $this->site()->client());
        $build = $this->column("SELECT build FROM tl_pages WHERE slug = 'works-links'");
        $this->assertStringContainsString('"/projects/roof#top"', $build);
        $this->assertStringContainsString('/de/projects/roof', $build);
        $this->assertStringContainsString('"works/roof"', $build, 'a text that reads like the address stays');
        $this->assertStringContainsString('<p>/works/roof ', $build);

        // and in the admin form
        $this->adminPost('/admin.php?module=collections&action=save', ['collection_id' => $this->collectionPid('projects'), 'name' => 'Works', 'slug' => 'jobs', 'detail' => 1, 'admin_menu' => 1, 'fields' => [['key' => 'note', 'label' => 'Note', 'type' => 'text']]]);
        $this->assertMoved('/projects/roof', '/jobs/roof');
        $this->assertMoved('/de/works/roof', '/de/jobs/roof');
        $this->assertMoved('/works/door-old', '/jobs/door');
        $this->assertPage('/works-list', 200, 'Card Roof', $this->site()->client());
        $this->assertStringContainsString('"/jobs/roof#top"', $this->column("SELECT build FROM tl_pages WHERE slug = 'works-links'"));
    }

    public function testEverythingThatNamesTheCollectionFollows(): void
    {
        $site = $this->site();
        $this->collection('shops');
        $this->item('shops', 'north');
        $this->collection('staff', [['key' => 'shop', 'label' => 'Shop', 'type' => 'item', 'collection' => 'shops']]);
        $node = ['id' => 'a', 'type' => 'collection_list', 'content' => ['collection' => 'shops'], 'children' => [['id' => 'b', 'type' => 'heading', 'content' => ['text' => 'shops']]]];
        $locator = ['id' => 'c', 'type' => 'store_locator', 'content' => ['collection' => 'shops']];
        $form = ['id' => 'f', 'type' => 'form', 'content' => ['destination' => 'collection', 'collection' => 'shops']];
        $build = json_encode(['v' => 1, 'children' => [$node, $locator, $form]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $now = date('Y-m-d H:i:s');
        $pid = $this->collectionPid('shops');
        $idk = (int) $this->column("SELECT collection_id FROM tl_collections WHERE slug = 'staff'");
        $own = (int) $this->column("SELECT collection_id FROM tl_collections WHERE slug = 'shops'");

        $site->exec("INSERT INTO tl_pages (public_id, title, slug, description, text, build, build_draft, visible) VALUES (?, 'P', 'shop-page', '', '', ?, ?, TRUE)", [self::uuid(), $build, $build]);
        $site->exec('UPDATE tl_collections SET build = ?, build_draft = ? WHERE collection_id = ?', [$build, $build, $own]);
        $site->exec("INSERT INTO tl_collection_templates (collection_id, language, build, build_draft) VALUES (?, 'de', ?, ?)", [$idk, $build, $build]);
        $site->exec("INSERT INTO tl_sections (public_id, name, element) VALUES (?, 'S', ?)", [self::uuid(), json_encode($node)]);
        $site->exec("INSERT INTO tl_page_templates (public_id, name, build, created_at) VALUES (?, 'T', ?, ?)", [self::uuid(), $build, $now]);
        $site->exec("INSERT INTO tl_components (public_id, name, properties, build, build_draft, site_id) VALUES (?, 'C', '[]', ?, ?, 1)", [self::uuid(), $build, $build]);
        $site->exec("INSERT INTO tl_site_parts (type, language, variant, name, build, build_draft) VALUES ('footer', '', 'addr', 'F', ?, ?)", [$build, $build]);
        $rules = json_encode(['where' => 'selected', 'collections' => ['staff', 'shops']]);
        $site->exec("INSERT INTO tl_popups (public_id, name, slug, rules, build, build_draft) VALUES (?, 'O', 'addr-popup', ?, ?, ?)", [self::uuid(), $rules, $build, $build]);
        $site->exec("INSERT INTO tl_build_revisions (part, created_at, build) VALUES ('part:footer:', ?, ?)", [$now, $build]);
        $site->setting('screen_collections', 'staff,shops');

        $this->renameCollection('shops', 'stores');

        $sql = [
            'page' => "SELECT build FROM tl_pages WHERE slug = 'shop-page'", 'page draft' => "SELECT build_draft FROM tl_pages WHERE slug = 'shop-page'",
            'item template' => "SELECT build FROM tl_collections WHERE slug = 'stores'", 'item template draft' => "SELECT build_draft FROM tl_collections WHERE slug = 'stores'",
            'template de' => "SELECT build FROM tl_collection_templates WHERE collection_id = $idk", 'template de draft' => "SELECT build_draft FROM tl_collection_templates WHERE collection_id = $idk",
            'section' => "SELECT element FROM tl_sections WHERE name = 'S'", 'page template' => "SELECT build FROM tl_page_templates WHERE name = 'T'",
            'component' => "SELECT build FROM tl_components WHERE name = 'C'", 'component draft' => "SELECT build_draft FROM tl_components WHERE name = 'C'",
            'site part' => "SELECT build FROM tl_site_parts WHERE variant = 'addr'", 'popup' => "SELECT build FROM tl_popups WHERE slug = 'addr-popup'",
        ];
        foreach ($sql as $where => $query) {
            $value = $this->column($query);
            $this->assertStringNotContainsString('"collection":"shops"', $value, $where);
            $this->assertStringContainsString('"collection":"stores"', $value, $where);
            $this->assertStringContainsString('"text":"shops"', $value, "$where: a text stays");
            if ($where !== 'section') {
                $this->assertStringContainsString('"collection":"' . $pid . '"', $value, "$where: the form keeps the collection by its public id");
            }
        }
        $this->assertSame('["staff","stores"]', json_encode(json_decode($this->column("SELECT rules FROM tl_popups WHERE slug = 'addr-popup'"), true)['collections']));
        $this->assertSame('stores', json_decode($this->column("SELECT fields FROM tl_collections WHERE slug = 'staff'"), true)[0]['collection']);
        $this->assertSame('staff,stores', $site->settingValue('screen_collections'));
        $this->assertSame($build, $this->column("SELECT build FROM tl_build_revisions WHERE part = 'part:footer:'"), 'history is what the content was');
        $site->exec("DELETE FROM tl_site_parts WHERE variant = 'addr'");
        $site->exec("DELETE FROM tl_popups WHERE slug = 'addr-popup'");
    }

    public function testValuesOfLinkedFieldsAndListFiltersFollowARenamedItem(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $this->collection('branches');
        $north = $this->item('branches', 'north');
        $this->item('branches', 'north', ['language' => 'de']);
        $this->collection('people', [['key' => 'branch', 'label' => 'Branch', 'type' => 'item', 'collection' => 'branches'], ['key' => 'motto', 'label' => 'Motto', 'type' => 'text']]);
        $this->item('people', 'paul', ['values' => ['branch' => 'north', 'motto' => 'north']]);
        $this->item('people', 'paula', ['language' => 'de', 'values' => ['branch' => 'north']]);
        $list = fn (string $id, string $field): array => ['id' => $id, 'type' => 'collection_list', 'content' => ['collection' => 'people', 'filter_field' => $field, 'filter_value' => 'north'], 'children' => [['type' => 'heading', 'content' => ['text' => '{{name}}']]]];
        $this->page('branch-page', [$list('l1', 'branch'), $list('l2', 'motto')]);

        $this->renameItem('branches', $north, 'harbour');

        $this->assertSame('harbour|north', json_decode($this->column("SELECT data FROM tl_collection_items WHERE slug = 'paul'"), true)['branch'] . '|' . json_decode($this->column("SELECT data FROM tl_collection_items WHERE slug = 'paul'"), true)['motto']);
        $this->assertSame('north', json_decode($this->column("SELECT data FROM tl_collection_items WHERE slug = 'paula'"), true)['branch'], 'the German branch still has the old address');
        $build = json_decode($this->column("SELECT build FROM tl_pages WHERE slug = 'branch-page'"), true)['children'][0]['children'];
        $this->assertSame(['harbour', 'north'], [$build[0]['content']['filter_value'], $build[1]['content']['filter_value']], 'a filter on a text field stays');
    }

    /* ---------- swaps, returns, hand-made and hidden ---------- */

    public function testSwappedCollectionsAndItemsEndAtTheirItemsWithoutALoop(): void
    {
        $this->collection('alpha');
        $this->collection('beta');
        $this->item('alpha', 'ax');
        $this->item('beta', 'by');
        $this->renameCollection('alpha', 'swap-tmp');
        $this->renameCollection('beta', 'alpha');
        $this->renameCollection('swap-tmp', 'beta');

        $this->assertSame(['/beta/ax', 200], array_slice($this->follow('/alpha/ax'), 0, 2));
        $this->assertSame(['/alpha/by', 200], array_slice($this->follow('/beta/by'), 0, 2));
        $this->assertSame(404, $this->follow('/alpha/nobody')[1]);
        $this->assertSame(404, $this->follow('/beta/nobody')[1]);
        $this->assertSame(404, $this->follow('/swap-tmp/nobody')[1]);

        $this->collection('pair');
        $one = $this->item('pair', 'one');
        $two = $this->item('pair', 'two');
        $this->renameItem('pair', $one, 'spare');
        $this->renameItem('pair', $two, 'one');
        $this->renameItem('pair', $one, 'two');
        $this->assertSame(['/pair/one', 200, 0], $this->follow('/pair/one'));
        $this->assertSame(['/pair/two', 200, 0], $this->follow('/pair/two'));
        $this->assertMoved('/pair/spare', '/pair/two');
        $this->site()->mcpText('save_collection_item', ['collection' => 'pair', 'id' => $one, 'visible' => false]);
        $this->site()->mcpText('save_collection_item', ['collection' => 'pair', 'id' => $two, 'visible' => false]);
        $this->assertSame(404, $this->follow('/pair/one')[1]);
        $this->assertSame(404, $this->follow('/pair/two')[1]);
    }

    public function testACollectionThereAndBackAgain(): void
    {
        $this->collection('here');
        $first = $this->item('here', 'first');
        $this->renameCollection('here', 'there');
        $this->renameItem('there', $first, 'second');
        $this->renameCollection('there', 'here');

        $this->assertSame(['/here/second', 200], array_slice($this->follow('/here/first'), 0, 2), 'the very first address');
        $this->assertSame(['/here/second', 200], array_slice($this->follow('/there/first'), 0, 2));
        $this->assertSame(['/here/second', 200], array_slice($this->follow('/there/second'), 0, 2));
        $this->assertSame(404, $this->follow('/here/nobody')[1]);
        $this->assertSame(404, $this->follow('/there/nobody')[1]);
    }

    public function testAHandMadeRedirectStays(): void
    {
        $site = $this->site();
        $this->collection('fixed');
        $item = $this->item('fixed', 'kept');
        $site->mcpText('save_redirect', ['from' => '/fixed/kept', 'to' => '/own-target']);
        $this->renameItem('fixed', $item, 'moved');
        $this->assertSame(['fixed/kept>own-target'], $this->redirects('fixed/kept'));

        $site->mcpText('save_redirect', ['from' => 'manual/', 'to' => 'elsewhere/', 'match' => 'starts']);
        $this->collection('manual');
        $this->item('manual', 'seen');
        $this->renameCollection('manual', 'auto');
        $this->assertSame(['manual/>elsewhere/', 'manual/seen>auto/seen'], $this->redirects('manual/'));
        $this->assertMoved('/manual/seen', '/auto/seen');
    }

    public function testNothingIsRevealedForWhatWasNotPublic(): void
    {
        $site = $this->site();
        $this->collection('quiet');
        $hidden = $this->item('quiet', 'hidden-one', ['visible' => false]);
        $this->renameItem('quiet', $hidden, 'secret-name');
        $this->assertSame([], $this->redirects('secret-name'));
        $this->assertSame([], $this->redirects('hidden-one'));

        $leaving = $this->item('quiet', 'leaving');
        $site->mcpText('save_collection_item', ['collection' => 'quiet', 'id' => $leaving, 'slug' => 'gone-now', 'visible' => false]);
        $this->assertSame([], $this->redirects('gone-now'), 'hidden in the same save');

        $this->renameCollection('quiet', 'silent'); // no visible item
        $this->assertSame([], $this->redirects('silent'));

        $this->collection('nopages', pages: false);
        $this->item('nopages', 'inside');
        $this->renameCollection('nopages', 'still-nopages');
        $this->assertSame([], $this->redirects('nopages'));
    }

    public function testARestoredVersionAndABulkLanguageChangeRedirect(): void
    {
        $site = $this->site();
        $this->collection('history');
        $item = $this->item('history', 'start');
        $this->renameItem('history', $item, 'next');
        $version = (int) $this->column('SELECT MAX(revision_id) FROM tl_build_revisions WHERE part = ?', ['item:' . $this->column('SELECT item_id FROM tl_collection_items WHERE public_id = ?', [$item])]);
        $site->mcpText('restore_item_version', ['collection' => 'history', 'id' => $item, 'version' => $version]);
        $this->assertSame('start', $this->column('SELECT slug FROM tl_collection_items WHERE public_id = ?', [$item]));
        $this->assertMoved('/history/next', '/history/start');

        $this->renameItem('history', $item, 'third');
        $version = (int) $this->column('SELECT MAX(revision_id) FROM tl_build_revisions WHERE part = ?', ['item:' . $this->column('SELECT item_id FROM tl_collection_items WHERE public_id = ?', [$item])]);
        $this->adminPost('/admin.php?module=collections&action=restore_item_version', ['collection_id' => $this->collectionPid('history'), 'item_id' => $item, 'revision_id' => $version]);
        $this->assertSame('start', $this->column('SELECT slug FROM tl_collection_items WHERE public_id = ?', [$item]));
        $this->assertMoved('/history/third', '/history/start');

        $site->setting('additional_languages', 'de');
        $this->adminPost('/admin.php?module=collections&action=bulk_items', ['collection_id' => $this->collectionPid('history'), 'selected' => [$item], 'bulk' => 'language', 'language' => 'de']);
        $this->assertMoved('/history/start', '/de/history/start');
    }

    /* ---------- undo of a Claude session ---------- */

    private function newSession(): void
    {
        $this->site()->exec("UPDATE tl_agent_sessions SET last_at = '2000-01-01 00:00:00'");
    }

    private function undo(): void
    {
        $session = (int) $this->column('SELECT MAX(id) FROM tl_agent_sessions');
        $text = $this->site()->mcpConfirmedText('undo_agent_session', ['id' => $session, 'confirm' => true]);
        $this->assertStringContainsString('"conflicts":[]', $text);
    }

    public function testUndoOfARenameBringsEverythingBack(): void
    {
        $site = $this->site();
        $this->collection('undone');
        $this->item('undone', 'piece');
        $this->collection('pointing', [['key' => 'other', 'label' => 'Other', 'type' => 'item', 'collection' => 'undone']]);
        $this->page('undo-page', [['type' => 'collection_list', 'content' => ['collection' => 'undone']], ['type' => 'button', 'content' => ['text' => 'go', 'link' => '/undone/piece']]]);
        $build = $this->column("SELECT build FROM tl_pages WHERE slug = 'undo-page'");
        $site->exec("INSERT INTO tl_page_templates (public_id, name, build, created_at) VALUES (?, 'Undo', ?, ?)", [self::uuid(), $build, date('Y-m-d H:i:s')]);
        $site->setting('screen_collections', 'undone');
        $redirects = $this->column('SELECT COUNT(*) FROM tl_redirects');
        $this->newSession();

        $this->renameCollection('undone', 'redone');
        $this->assertStringContainsString('redone', $this->column("SELECT build FROM tl_page_templates WHERE name = 'Undo'"));
        $this->undo();

        $this->assertSame('1', $this->column("SELECT COUNT(*) FROM tl_collections WHERE slug = 'undone'"));
        $this->assertSame($build, $this->column("SELECT build FROM tl_pages WHERE slug = 'undo-page'"));
        $this->assertSame($build, $this->column("SELECT build FROM tl_page_templates WHERE name = 'Undo'"));
        $this->assertSame('undone', $site->settingValue('screen_collections'));
        $this->assertSame('undone', json_decode($this->column("SELECT fields FROM tl_collections WHERE slug = 'pointing'"), true)[0]['collection']);
        $this->assertSame($redirects, $this->column('SELECT COUNT(*) FROM tl_redirects'));
        $this->assertSame(['/undone/piece', 200, 0], $this->follow('/undone/piece'));
    }

    public function testUndoOfASwapOfTwoCollections(): void
    {
        $this->collection('left');
        $this->collection('right');
        $this->item('left', 'l1');
        $this->item('right', 'r1');
        $this->page('swap-page', [['type' => 'collection_list', 'content' => ['collection' => 'left']], ['type' => 'collection_list', 'content' => ['collection' => 'right']]]);
        $build = $this->column("SELECT build FROM tl_pages WHERE slug = 'swap-page'");
        $left = $this->collectionPid('left');
        $right = $this->collectionPid('right');
        $this->newSession();

        $this->renameCollection('left', 'swap-park');
        $this->renameCollection('right', 'left');
        $this->renameCollection('swap-park', 'right');
        $this->undo();

        $this->assertSame([$left, $right], [$this->collectionPid('left'), $this->collectionPid('right')]);
        $this->assertSame($build, $this->column("SELECT build FROM tl_pages WHERE slug = 'swap-page'"));
        $this->assertSame(['/left/l1', 200, 0], $this->follow('/left/l1'));
        $this->assertSame(['/right/r1', 200, 0], $this->follow('/right/r1'));
    }
}
