<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Collections;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Front\Forms;
use Talea\Tests\Support\DatabaseTestCase;

/** A collection value that came in through a public form is checked like any other when it fills a hand-written link. */
#[Group('integration')]
final class PlaceholderUrlsFromFormTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite('placeholder_urls_');
        Cache::clear();
        Language::set('en', 'admin-');
        $s = new Settings($this->db());
        $s->set('site_url', 'https://example.test');
        $s->set('site_language', 'en');
        $s->set('secret_key', str_repeat('t', 64));
        Extensions::save($s, ['enquiries', 'collections']);
    }

    protected function tearDown(): void
    {
        Cache::clear();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        parent::tearDown();
    }

    public function testAVisitorsTextInAHandWrittenLink(): void
    {
        $db = $this->db();
        $collectionId = $db->insert('collections', ['name' => 'Partners', 'slug' => 'partners', 'preset' => '', 'detail' => 0, 'updated_at' => date('Y-m-d H:i:s'),
            'fields' => json_encode([['key' => 'website', 'label' => 'Website', 'type' => 'text']])]);
        $pageId = $db->insert('pages', ['slug' => 'suggest', 'title' => 'Suggest', 'text' => '', 'visible' => 1, 'updated_at' => date('Y-m-d H:i:s'),
            'build' => json_encode(['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'children' => [['id' => 'f1', 'type' => 'form', 'content' => [
                'name' => 'Suggest', 'recipient' => '', 'destination' => 'collection', 'collection' => $db->publicId('collections', $collectionId), 'item_name' => '{Name}',
                'mapping' => [['target' => 'website', 'template' => '{Website}']],
                'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true], ['key' => 'homepage', 'label' => 'Website', 'type' => 'text', 'required' => false]],
            ]]]]]])]);
        $source = 'page:' . $db->publicId('pages', $pageId);
        $time = (string) (time() - 10);
        $post = ['source' => $source, 'element' => 'f1', 'back' => '/suggest', 'as_time' => $time, 'website' => '', 'homepage' => 'javascript:alert(1)', 'name' => 'Partner',
            'as_signature' => hash_hmac('sha256', 'form|' . $source . '|f1|' . $time, (new Antispam($db, new Settings($db)))->key())];
        $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request([], $post, [
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test', 'REMOTE_ADDR' => '203.0.113.90', 'SCRIPT_NAME' => '/index.php',
        ]), null, $db);
        $app->request->setOrigin('https://example.test');
        $this->assertStringContainsString('result=ok', (string) ((new Forms($app))->process()->headers['Location'] ?? ''));

        $collection = Collections::byId($db, $collectionId);
        $item = $db->one('SELECT * FROM {collection_items} WHERE collection_id = ?', [$collectionId]);
        $item['data'] = json_decode((string) $item['data'], true);
        $this->assertSame('javascript:alert(1)', $item['data']['website'], 'stored as the text it is');
        $values = Collections::values($collection, $item, static fn (string $path): string => '/' . $path);
        foreach (['html', 'inline_text', 'code'] as $target) {
            $this->assertSame('<p>Site</p>', Collections::fill('<p><a href="{{website}}">Site</a></p>', $target, $values), $target);
        }
    }
}
