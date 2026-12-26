<?php

declare(strict_types=1);

namespace Talea\Tests\Site\CollectionsA;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * Signed preview links of collection items that are not on the site (Core\Preview target item:<public id>:<language>, admin
 * Collections → item → Preview link, MCP preview_link with item): that one item with the published template, nothing else hidden.
 */
#[Group('site')]
final class ItemPreviewLinkTest extends SiteTestCase
{
    use CollectionsHelpers;

    /** @var array<string, string> slug => public id of the items made by the first test */
    private static array $items = [];

    public function testTheFixture(): void
    {
        $this->site()->setting('additional_languages', 'de');
        $this->mcpText('create_collection', ['name' => 'Team', 'slug' => 'team', 'item_pages' => true, 'redirect_hidden_to' => '/contact',
            'fields' => [['key' => 'note', 'label' => 'Note', 'type' => 'text']]]);
        $this->mcpText('create_collection', ['name' => 'Projects', 'slug' => 'projects', 'item_pages' => true,
            'fields' => [['key' => 'note', 'label' => 'Note', 'type' => 'text']]]);
        $this->mcpText('create_collection', ['name' => 'Logos', 'slug' => 'logos', 'item_pages' => false,
            'fields' => [['key' => 'note', 'label' => 'Note', 'type' => 'text']]]);
        $this->item('team', 'shown', 'Shown person', true);
        $this->item('team', 'secret', 'Secret person', false);
        $this->item('team', 'other', 'Other hidden person', false);
        $this->item('team', 'secret', 'Geheime Person', false, 'de');
        $this->item('team', 'members', 'Members only person', false);
        $this->item('projects', 'draft', 'Draft project', false);
        $this->item('projects', 'gone', 'Gone project', false);
        $this->item('logos', 'logo', 'Hidden logo', false);
        $this->site()->exec('INSERT INTO tl_member_groups (name, created_at) VALUES (?, ?)', ['Clients', date('Y-m-d H:i:s')]);
        $this->site()->exec("INSERT INTO tl_content_groups (content_type, content_id, group_id) SELECT 'item', i.item_id, g.group_id FROM tl_collection_items i, tl_member_groups g WHERE i.slug = 'members' AND g.name = 'Clients'");

        $this->assertCount(8, self::$items);
    }

    public function testTheMcpLinkShowsTheHiddenItemAsPublished(): void
    {
        $link = $this->mcpLink('secret');
        $this->assertStringContainsString('/team/secret?preview_key=', $link);
        $this->assertStringNotContainsString('build=draft', $link, 'the item link shows the published template');

        $page = $this->open($link);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Secret person', $page->body);
        $this->assertStringNotContainsString('Other hidden person', $page->body);
        $this->assertPrivate($page);
    }

    public function testTheMcpResultNamesTheItem(): void
    {
        $data = $this->mcpData('preview_link', ['item' => self::$items['team/secret'], 'minutes' => 30]);
        $this->assertSame(self::$items['team/secret'], $data['item'] ?? null);
        $this->assertSame('team', $data['collection'] ?? null);
        $this->assertFalse($data['visible'] ?? true);
        $this->assertNotEmpty($data['valid_until'] ?? '');
    }

    public function testANewItemThatWasNeverVisible(): void
    {
        $page = $this->open($this->mcpLink('draft', 'projects'));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Draft project', $page->body);
    }

    public function testThePreviewIsNeitherCachedNorIndexed(): void
    {
        $link = $this->mcpLink('secret');
        $first = $this->open($link);
        $second = $this->open($link);
        $this->assertArrayNotHasKey('x-cache', $second->headers, 'not served from the page cache');
        $this->assertStringContainsString('<meta name="robots" content="noindex', $first->body);
        $this->assertSame('noindex', $first->headers['x-robots-tag'] ?? null);
        $this->assertNotSame(200, $this->visitor()->get('/team/secret')->status, 'the address without the key was not stored');
        foreach (glob($this->site()->path('storage/cache/pages') . '/*.html') ?: [] as $file) {
            $this->assertStringNotContainsString('Secret person', (string) file_get_contents($file), 'nothing of the preview went into the page cache');
        }
    }

    public function testWithoutAValidKeyTheItemStaysHidden(): void
    {
        $key = $this->keyOf($this->mcpLink('secret'));
        $this->assertHidden('/team/secret', 'no key');
        $this->assertHidden('/team/secret?preview_key=' . substr($key, 0, -1) . (str_ends_with($key, 'a') ? 'b' : 'a'), 'a forged signature');
        $this->assertHidden('/team/secret?preview_key=' . ((int) strtok($key, '.') + 60) . substr($key, (int) strpos($key, '.')), 'a changed expiry');
        $this->assertHidden('/team/secret?preview_key=' . $this->expiredKey(self::$items['team/secret']), 'an expired key');
        $this->assertHidden('/team/secret?preview_key=' . $this->keyOf($this->mcpLink('other')), 'the key of another item');
        $this->assertHidden('/team/other?preview_key=' . $key, 'the key on another item');
        $this->assertHidden('/team/secret?preview_key=' . $this->keyOf($this->mcpLink('secret', 'team', 'de')), 'the key of the German version');
        $this->assertHidden('/de/team/secret?preview_key=' . $key, 'the key on the German version');
        $page = (string) $this->sq("SELECT public_id FROM tl_pages WHERE slug = 'contact'");
        $this->assertHidden('/team/secret?preview_key=' . $this->keyOf((string) $this->mcpData('preview_link', ['id' => $page])['preview']), 'the key of a page');
        $this->assertHidden('/team/secret?preview_key=' . $this->keyOf((string) $this->mcpData('preview_link', ['collection' => 'team'])['preview']), 'the key of the template');
        $this->assertHidden('/team/secret?build=draft&preview_key=' . $this->keyOf((string) $this->mcpData('preview_link', ['collection' => 'team'])['preview']), 'the template key with build=draft');
    }

    public function testTheGermanVersionHasItsOwnLink(): void
    {
        $page = $this->open($this->mcpLink('secret', 'team', 'de'));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Geheime Person', $page->body);
        $this->assertStringContainsString('/de/team/secret?preview_key=', $this->mcpLink('secret', 'team', 'de'));
    }

    public function testTheItemKeyOpensNoDraftOfTheTemplate(): void
    {
        $build = ['v' => 1, 'children' => [['id' => 'draftonly', 'type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'Template draft marker']]]];
        $this->mcpText('save_build', ['collection' => 'team', 'build' => $build]);
        $link = $this->mcpLink('secret');
        $this->assertStringNotContainsString('Template draft marker', $this->open($link)->body);
        $this->assertStringNotContainsString('Template draft marker', $this->open($link . '&build=draft')->body, 'build=draft added by hand');
        $this->mcpText('discard_draft', ['collection' => 'team']);
    }

    public function testAMembersOnlyItemKeepsItsGate(): void
    {
        $page = $this->open($this->mcpLink('members'));
        $this->assertSame(403, $page->status);
        $this->assertStringNotContainsString('Members only person</h1>', $page->body);
        $this->assertStringContainsString('Members only', $page->body);
    }

    public function testTheHiddenRedirectStaysForEveryoneElse(): void
    {
        $plain = $this->visitor()->get('/team/secret');
        $this->assertSame(301, $plain->status);
        $this->assertStringEndsWith('/contact', (string) $plain->redirect);
        $this->assertSame(200, $this->open($this->mcpLink('secret'))->status, 'the valid link is not redirected');
        $this->assertSame(301, $this->visitor()->get('/team/secret?preview_key=' . $this->expiredKey(self::$items['team/secret']))->status, 'an invalid link is');
    }

    public function testAVisibleItemShowsItsPublicPage(): void
    {
        $link = $this->mcpLink('secret');
        $this->site()->exec("UPDATE tl_collection_items SET visible = TRUE WHERE slug = 'secret' AND language = ''");
        $page = $this->open($link);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Secret person', $page->body);
        $this->site()->exec("UPDATE tl_collection_items SET visible = FALSE WHERE slug = 'secret' AND language = ''");
    }

    public function testADeletedItemIsNotFound(): void
    {
        $link = $this->mcpLink('gone', 'projects');
        $this->site()->exec("UPDATE tl_collection_items SET deleted_at = NOW() WHERE slug = 'gone'");
        $this->assertSame(404, $this->open($link)->status);
        $this->assertStringContainsString('trash', $this->mcpText('preview_link', ['item' => self::$items['projects/gone']]));
    }

    public function testListsSearchAndSitemapStillHideIt(): void
    {
        $this->open($this->mcpLink('secret'));
        $this->assertStringNotContainsString('/team/secret', $this->visitor()->get('/sitemap.xml')->body);
        $this->assertStringNotContainsString('Secret person', $this->visitor()->get('/search?q=Secret')->body);
        $this->assertStringNotContainsString('Secret person', $this->visitor()->get('/llms.txt')->body);
    }

    public function testACollectionWithoutItemPagesHasNoLink(): void
    {
        $text = $this->mcpText('preview_link', ['item' => self::$items['logos/logo']]);
        $this->assertStringContainsString('has no item pages', $text);
        $this->assertStringNotContainsString('preview_key', $text);
    }

    public function testMcpNeedsTheCollectionsRight(): void
    {
        $site = $this->site();
        $site->exec('INSERT INTO tl_users (username, password, name, admin, last_login_at, confirmed_at) VALUES (?, ?, ?, ?, NOW(), NOW())', ['page-editor', password_hash($site->password, PASSWORD_DEFAULT), 'page-editor', 1]);
        $site->exec("INSERT INTO tl_user_permissions (user_id, module) SELECT user_id, 'pages' FROM tl_users WHERE username = 'page-editor'");
        $token = 'talea_' . str_repeat('c', 48);
        $site->exec('INSERT INTO tl_api_tokens (user_id, name, token_hash, created_at) SELECT user_id, ?, ?, NOW() FROM tl_users WHERE username = ?', ['pages only', hash('sha256', $token), 'page-editor']);

        $text = $site->mcpText('preview_link', ['item' => self::$items['team/secret']], $token);
        $this->assertStringContainsString('Only editors and administrators of collections', $text);
        $this->assertStringNotContainsString('preview_key', $text);
    }

    public function testTheAdminButtonShowsOnlyForSavedHiddenItems(): void
    {
        $this->assertPage($this->itemScreen('secret'), 200, ['popovertarget="item-preview"', 'collections/preview_item', 'changes that are not saved yet are not in it']);
        $this->assertPageLacks($this->itemScreen('shown'), 'popovertarget="item-preview"', message: 'a visible item');
        $this->assertPageLacks('/admin.php?module=collections&action=item&id=' . $this->collectionId('team'), 'popovertarget="item-preview"', message: 'a new item');
        $this->assertPageLacks($this->itemScreen('logo', 'logos'), 'popovertarget="item-preview"', message: 'a collection without item pages');
    }

    public function testTheAdminCreatesALink(): void
    {
        $response = $this->adminPost('/admin.php?module=collections&action=preview_item', ['collection_id' => $this->collectionId('team'), 'item_id' => self::$items['team/secret'], 'days' => '3'], $this->itemScreen('secret'));
        $this->assertStringContainsString('The preview link: ', $this->site()->admin()->get($this->itemScreen('secret'))->body . (string) $response->redirect . $response->body);

        $admin = $this->site()->admin();
        $json = $admin->post('/admin.php?module=collections&action=preview_item', ['_csrf' => $admin->get($this->itemScreen('secret'))->csrf(), 'collection_id' => $this->collectionId('team'), 'item_id' => self::$items['team/secret'], 'days' => '3'], ['Accept: application/json'])->json();
        $this->assertTrue($json['ok'] ?? false);
        $this->assertEqualsWithDelta(time() + 3 * 86400, (int) $json['valid_until'], 120, 'three days');
        $this->assertSame(200, $this->open((string) $json['link'])->status);
        $this->assertGreaterThanOrEqual(2, (int) $this->sq("SELECT COUNT(*) FROM tl_change_log WHERE module = 'collections' AND action = 'preview shared' AND description = 'Secret person (3 d)'"), 'the change log names the shared preview');
    }

    public function testTheAdminActionChecksTheRequest(): void
    {
        $admin = $this->site()->admin();
        $fields = ['collection_id' => $this->collectionId('team'), 'item_id' => self::$items['team/secret']];
        $refused = $admin->post('/admin.php?module=collections&action=preview_item', $fields + ['_csrf' => 'wrong'], ['Accept: application/json']);
        $this->assertStringNotContainsString('preview_key', $refused->body, 'no link without the anti-forgery token');

        $noPages = $admin->post('/admin.php?module=collections&action=preview_item', ['_csrf' => $admin->get($this->itemScreen('secret'))->csrf(), 'collection_id' => $this->collectionId('logos'), 'item_id' => self::$items['logos/logo']], ['Accept: application/json']);
        $this->assertSame(422, $noPages->status);
        $this->assertStringNotContainsString('preview_key', $noPages->body);

        $site = $this->site();
        $client = $site->client('page-editor');
        $site->signIn($client, 'page-editor');
        $other = $client->post('/admin.php?module=collections&action=preview_item', $fields + ['_csrf' => $site->csrf($client)], ['Accept: application/json']);
        $this->assertStringNotContainsString('preview_key', $other->body, 'no link without the Collections section');
    }

    // ---- helpers

    private function item(string $collection, string $slug, string $name, bool $visible, string $language = ''): void
    {
        $this->mcpText('save_collection_item', ['collection' => $collection, 'name' => $name, 'slug' => $slug, 'visible' => $visible, 'language' => $language, 'values' => ['note' => $name . ' note']]);
        self::$items[$collection . '/' . $slug . ($language !== '' ? '/' . $language : '')] = (string) $this->sq('SELECT i.public_id FROM tl_collection_items i JOIN tl_collections k ON k.collection_id = i.collection_id WHERE k.slug = ? AND i.slug = ? AND i.language = ?', [$collection, $slug, $language]);
    }

    private function mcpLink(string $slug, string $collection = 'team', string $language = ''): string
    {
        $id = self::$items[$collection . '/' . $slug . ($language !== '' ? '/' . $language : '')];

        return (string) ($this->mcpData('preview_link', ['item' => $id])['preview'] ?? '');
    }

    private function keyOf(string $link): string
    {
        return (string) preg_replace('/^.*preview_key=([^&]+).*$/', '$1', $link);
    }

    private function origin(string $url): string
    {
        return (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $url);
    }

    /** A visitor opens an absolute link of the site. */
    private function open(string $link): Response
    {
        return $this->visitor()->get(substr($link, strlen($this->origin($link))));
    }

    /** A key that was signed correctly for the item but expired a minute ago. */
    private function expiredKey(string $publicId): string
    {
        return trim($this->site()->php('$app = new Talea\Core\App(require "config.php"); $to = time() - 60; echo $to . "." . hash_hmac("sha256", "preview|item:' . $publicId . ':|" . $to, (new Talea\Core\Antispam($app->db(), $app->settings()))->key());'));
    }

    private function assertHidden(string $path, string $message): void
    {
        $response = $this->visitor()->get($path);
        $this->assertContains($response->status, [301, 404], $message);
        $this->assertStringNotContainsString('Secret person', $response->body, $message);
        $this->assertStringNotContainsString('Geheime Person', $response->body, $message);
    }

    private function assertPrivate(Response $page): void
    {
        $this->assertStringContainsString('no-store', strtolower($page->headers['cache-control'] ?? ''));
        $this->assertStringContainsString('private', strtolower($page->headers['cache-control'] ?? ''));
        $this->assertSame('noindex', $page->headers['x-robots-tag'] ?? null);
    }

    private function collectionId(string $slug): string
    {
        return (string) $this->sq('SELECT public_id FROM tl_collections WHERE slug = ?', [$slug]);
    }

    private function itemScreen(string $slug, string $collection = 'team'): string
    {
        return '/admin.php?module=collections&action=item&id=' . $this->collectionId($collection) . '&item=' . self::$items[$collection . '/' . $slug];
    }
}
