<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Build;
use Talea\Builder\Collections;
use Talea\Builder\Context;
use Talea\Builder\Renderer;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Front\Forms;
use Talea\Mcp\Tools;
use Talea\Tests\Support\DatabaseTestCase;

/** A value that came in through a public form stays what the author's markup made of it: text, also inside an attribute. */
#[Group('integration')]
final class PlaceholderAttributesTest extends DatabaseTestCase
{
    private const string TYPED = 'x" onmouseover="alert(1)';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite('placeholder_attributes_');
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

    public function testAVisitorsTextInAnAttributeOfATextElement(): void
    {
        $values = $this->submit(self::TYPED);
        $html = $this->render(['type' => 'text', 'content' => ['html' => '<p><a href="/contact" title="{{body}}">Contact</a> <img src="/media/a.jpg" alt="{{body}}"></p>']], $values);

        $this->assertSame(['href' => '/contact', 'title' => self::TYPED], $this->attributes($html, 'a'), $html);
        $this->assertSame(self::TYPED, $this->attributes($html, 'img')['alt'] ?? null, $html);
        $this->assertArrayNotHasKey('onmouseover', $this->attributes($html, 'img'), $html);
    }

    public function testTextSavedAsAFormattedValueStaysInsideTheAttribute(): void
    {
        foreach (['x" onmouseover="alert(1)', "x' onmouseover='alert(1)", '/a" onmouseover="alert(1)'] as $typed) {
            $values = $this->save($typed);
            $this->assertSame('<p>' . $typed . '</p>', $values['body'][0], 'a bare text is saved as a paragraph, its quotation marks as they are');
            $quote = str_contains($typed, "'") ? "'" : '"';
            $markup = '<a href="/contact" title=' . $quote . '{{body}}' . $quote . '>Contact</a> <img src="/media/a.jpg" alt=' . $quote . '{{body}}' . $quote . '>';
            foreach ([['type' => 'text', 'content' => ['html' => '<p>' . $markup . '</p>']], ['type' => 'custom_html', 'content' => ['code' => $markup]]] as $element) {
                $html = $this->render($element, $values);
                $this->assertSame(['href' => '/contact', 'title' => $typed], $this->attributes($html, 'a'), $html);
                $this->assertSame($typed, $this->attributes($html, 'img')['alt'] ?? null, $html);
                $this->assertArrayNotHasKey('onmouseover', $this->attributes($html, 'img'), $html);
            }
            $html = $this->render(['type' => 'custom_html', 'content' => ['code' => '<a href="{{body}}">Contact</a>']], $values);
            $this->assertArrayNotHasKey('onmouseover', $this->attributes($html, 'a'), $html);
        }
    }

    public function testAVisitorsTextInAHeading(): void
    {
        $html = $this->render(['type' => 'heading', 'content' => ['text' => '<a href="/contact" title="{{body}}">Contact</a>']], $this->submit(self::TYPED));

        $this->assertSame(['href' => '/contact', 'title' => self::TYPED], $this->attributes($html, 'a'), $html);
    }

    public function testAVisitorsTextInAnAttributeOfCustomHtml(): void
    {
        $html = $this->render(['type' => 'custom_html', 'content' => ['code' => '<a href="/contact" title="{{body}}">Contact</a>']], $this->submit(self::TYPED));

        $this->assertSame(['href' => '/contact', 'title' => self::TYPED], $this->attributes($html, 'a'), $html);
    }

    public function testEventHandlersAndFrameDocumentsNeverReachCustomHtml(): void
    {
        $values = $this->submit("');alert(1);//<script>alert(2)</script>");
        $element = ['type' => 'custom_html', 'content' => ['code' => '<button onclick="go(\'{{body}}\')" onmouseover="{{body}}">Go</button><iframe srcdoc="{{body}}" title="Map"></iframe>']];

        foreach ([true, false] as $saved) {
            $html = $this->render($element, $values, $saved);
            $this->assertStringContainsString('<button>Go</button>', $html);
            $this->assertStringNotContainsString('onclick', $html);
            $this->assertStringNotContainsString('onmouseover', $html);
            $this->assertStringNotContainsString('srcdoc', $html);
        }
    }

    public function testEventHandlersAndFrameDocumentsAreNotKeptInFormattedText(): void
    {
        $html = $this->render(['type' => 'text', 'content' => ['html' => '<p onclick="go(\'{{body}}\')">Go <a href="/x" onclick="{{body}}">x</a></p><iframe srcdoc="{{body}}"></iframe>']], $this->submit("');alert(1);//"));

        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('srcdoc', $html);
    }

    /**
     * Sends a public form that adds to a collection with a formatted text field; the values of the new item's placeholders.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function submit(string $typed): array
    {
        static $visitor = 100;
        $db = $this->db();
        $slug = 'suggest-' . ++$visitor;
        $collectionId = $db->insert('collections', ['name' => $slug, 'slug' => $slug, 'preset' => '', 'detail' => 0, 'updated_at' => date('Y-m-d H:i:s'),
            'fields' => json_encode([['key' => 'body', 'label' => 'Body', 'type' => 'html']])]);
        $pageId = $db->insert('pages', ['slug' => $slug, 'title' => 'Suggest', 'text' => '', 'visible' => 1, 'updated_at' => date('Y-m-d H:i:s'),
            'build' => json_encode(['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'children' => [['id' => 'f1', 'type' => 'form', 'content' => [
                'name' => 'Suggest', 'recipient' => '', 'destination' => 'collection', 'collection' => $db->publicId('collections', $collectionId), 'item_name' => '{Name}',
                'mapping' => [['target' => 'body', 'template' => '{Message}']],
                'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true], ['key' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true]],
            ]]]]]])]);
        $source = 'page:' . $db->publicId('pages', $pageId);
        $time = (string) (time() - 10);
        $app = $this->app(['source' => $source, 'element' => 'f1', 'back' => '/' . $slug, 'as_time' => $time, 'website' => '', 'name' => 'Partner', 'message' => $typed,
            'as_signature' => hash_hmac('sha256', 'form|' . $source . '|f1|' . $time, (new Antispam($db, new Settings($db)))->key())], $visitor);
        $this->assertStringContainsString('result=ok', (string) ((new Forms($app))->process()->headers['Location'] ?? ''));

        return $this->values($collectionId);
    }

    /**
     * Saves an item with a formatted text field over MCP; the values of its placeholders.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function save(string $typed): array
    {
        static $saved = 0;
        $db = $this->db();
        $slug = 'notes-' . ++$saved;
        $collectionId = $db->insert('collections', ['name' => $slug, 'slug' => $slug, 'preset' => '', 'detail' => 0, 'updated_at' => date('Y-m-d H:i:s'),
            'fields' => json_encode([['key' => 'body', 'label' => 'Body', 'type' => 'html']])]);
        $app = $this->app();
        $user = $db->insert('users', ['username' => $slug, 'email' => $slug . '@example.test', 'password' => password_hash('secret', PASSWORD_DEFAULT), 'name' => 'Admin', 'admin' => 2]);
        (new \ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$user]));
        $app->auth()->useConnection('Test', 'full', 'all');
        (new Tools($app))->call('save_collection_item', ['collection' => $slug, 'name' => 'Note', 'values' => ['body' => $typed]]);

        return $this->values($collectionId);
    }

    /** @return array<string, array{0: string, 1: string}> the placeholder values of the collection's only item */
    private function values(int $collectionId): array
    {
        $collection = Collections::byId($this->db(), $collectionId);
        $item = $this->db()->one('SELECT * FROM {collection_items} WHERE collection_id = ?', [$collectionId]);
        $item['data'] = json_decode((string) $item['data'], true);

        return Collections::values($collection, $item, static fn (string $path): string => '/' . $path);
    }

    /**
     * One element shown for an item.
     *
     * @param array<string, mixed> $element
     * @param array<string, array{0: string, 1: string}> $values
     * @param bool $saved false = the build as it would be stored without its save-time cleaning
     */
    private function render(array $element, array $values, bool $saved = true): string
    {
        $build = ['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'tag' => 'section', 'children' => [['id' => 'e1', 'tag' => 'div'] + $element]]]];
        $context = new Context($this->app(), false);
        $context->item = $values;

        return Renderer::html($saved ? Build::sanitize($build)[0] : $build, $context);
    }

    /** @return array<string, string> the attributes of the only such tag */
    private function attributes(string $html, string $tag): array
    {
        $found = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR, 'UTF-8')->querySelectorAll($tag);
        $this->assertCount(1, $found, $html);
        $attributes = [];
        foreach ($found[0]->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }

    /** @param array<string, string> $post */
    private function app(array $post = [], int $visitor = 100): App
    {
        $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request([], $post, [
            'REQUEST_METHOD' => $post !== [] ? 'POST' : 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test', 'REMOTE_ADDR' => '203.0.113.' . $visitor, 'SCRIPT_NAME' => '/index.php',
        ]), null, $this->db());
        $app->request->setOrigin('https://example.test');

        return $app;
    }
}
