<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Talea\Admin\Modules\Collections as AdminCollections;
use Talea\Builder\Build;
use Talea\Builder\Collections;
use Talea\Builder\Components;
use Talea\Builder\Context;
use Talea\Builder\Renderer;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Extensions;
use Talea\Core\Facts;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Settings;
use Talea\Core\SiteImport;
use Talea\Core\Uuid;
use Talea\Core\WpFile;
use Talea\Core\WpImport;
use Talea\Front\Cache;
use Talea\Mcp\Tools as McpTools;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * mailto: links with a business fact ({{fact.…}}): a lone fact token stays as written until Facts::fill() resolves it, and
 * the resolved value goes through the same strict address check as a fixed one. Every way such a link travels is listed here.
 */
#[Group('integration')]
final class MailtoFactTokenTest extends DatabaseTestCase
{
    private const string TOKEN = 'mailto:{{fact.company_email}}';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite('mailto_fact_token_');
        Cache::clear();
        Language::set('en', 'admin-');
        $s = new Settings($this->db());
        $s->set('site_url', 'https://example.test');
        $s->set('site_language', 'en');
        $s->set('secret_key', str_repeat('c', 64));
        $s->set('company_email', 'max.muster+tag@example.de');
        Extensions::save($s, ['collections']);
        $this->forgetFacts();
    }

    protected function tearDown(): void
    {
        Cache::clear();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        $this->forgetFacts();
        parent::tearDown();
    }

    /** A stored value of a link field or component property: [input, stored] */
    public static function storedValues(): array
    {
        return [
            'fixed address' => ['mailto:anna@example.test', 'mailto:anna@example.test'],
            'fact token' => [self::TOKEN, self::TOKEN],
            'fact token with spaces in the braces' => ['mailto:{{ fact.team_mail }}', 'mailto:{{ fact.team_mail }}'],
            'fixed address with a query' => ['mailto:anna@example.test?subject=Hi&body=Yo', ''],
            'fact token with a query' => [self::TOKEN . '?subject=Hi', ''],
            'text before the token' => ['mailto:x{{fact.company_email}}', ''],
            'text after the token' => [self::TOKEN . '@evil.test', ''],
            'two tokens' => [self::TOKEN . '{{fact.company_email}}', ''],
            'second recipient' => [self::TOKEN . ',eve@evil.test', ''],
            'header line' => [self::TOKEN . "\r\nBcc: eve@evil.test", ''],
            'collection tag as a stored value' => ['mailto:{{email}}', ''],
            'invalid address' => ['mailto:alice&bob@example.test', ''],
        ];
    }

    #[DataProvider('storedValues')]
    public function testStoredLinkValue(string $input, string $stored): void
    {
        $field = [['key' => 'contact', 'label' => 'Contact', 'type' => 'link']];
        $this->assertSame($stored, Collections::sanitizeData($field, ['contact' => $input])['contact'], 'component property');
        $errors = [];
        $this->assertSame($stored, Collections::sanitizeData($field, ['contact' => $input], $errors, ['fields' => $field])['contact'], 'collection field');
    }

    public function testPublicFormDoesNotTakeAFactToken(): void
    {
        $field = [['key' => 'contact', 'label' => 'Contact', 'type' => 'link']];
        $errors = [];
        $this->assertSame('', Collections::sanitizeData($field, ['contact' => self::TOKEN], $errors, ['fields' => $field], false)['contact']);
        $this->assertArrayHasKey('contact', $errors);
    }

    /** A link template filled with item values: [template, result] */
    public static function templates(): array
    {
        return [
            'fact token' => [self::TOKEN, self::TOKEN],
            'fact token with a template query' => [self::TOKEN . '?subject={{name}}', self::TOKEN . '?subject=A%20%26%20B'],
            'field holding the whole link' => ['{{contact}}', self::TOKEN],
            'field holding a token' => ['mailto:{{token}}', self::TOKEN],
            'field holding an address' => ['mailto:{{email}}?subject=Hi', 'mailto:anna@example.test?subject=Hi'],
            'field holding an invalid address' => ['mailto:{{bad}}', ''],
            'field holding token plus text' => ['mailto:{{mixed}}', ''],
            'text before the token' => ['mailto:x{{fact.company_email}}', ''],
            'text after the token' => [self::TOKEN . '@evil.test', ''],
            'address and token' => ['mailto:{{email}}{{fact.company_email}}', ''],
        ];
    }

    #[DataProvider('templates')]
    public function testTemplateFill(string $template, string $result): void
    {
        $values = [
            'name' => ['A & B', 'text'],
            'contact' => [self::TOKEN, 'link'],
            'token' => ['{{fact.company_email}}', 'text'],
            'email' => ['anna@example.test', 'text'],
            'bad' => ['alice&bob@example.test', 'text'],
            'mixed' => ['x{{fact.company_email}}', 'text'],
        ];
        $this->assertSame($result, Collections::fill($template, 'link', $values));
    }

    public function testRenderedComponentResolvesFactInButtonAndHtmlLink(): void
    {
        $properties = Components::sanitizeProperties([
            ['key' => 'contact', 'label' => 'Contact link', 'type' => 'link', 'default' => self::TOKEN],
            ['key' => 'address', 'label' => 'Address', 'type' => 'text', 'default' => '{{fact.company_email}}'],
        ]);
        $this->assertSame(self::TOKEN, $properties[0]['default']);
        $component = $this->component($properties, [
            ['id' => 'b1', 'type' => 'button', 'content' => ['text' => 'Property', 'link' => '{{contact}}']],
            ['id' => 'b2', 'type' => 'button', 'content' => ['text' => 'Fact', 'link' => self::TOKEN . '?subject=Hi']],
            ['id' => 'b3', 'type' => 'button', 'content' => ['text' => 'Text property', 'link' => 'mailto:{{address}}']],
            ['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p><a href="' . self::TOKEN . '">Html</a> <a href="{{contact}}">Html property</a></p>']],
        ]);

        foreach (['default' => [], 'given' => ['contact' => self::TOKEN]] as $case => $given) {
            $html = $this->renderUse($component, $given);
            $this->assertSame(4, substr_count($html, 'href="mailto:max.muster%2Btag@example.de"'), $case . ': ' . $html);
            $this->assertStringContainsString('href="mailto:max.muster%2Btag@example.de?subject=Hi"', $html, $case);
            $this->assertStringNotContainsString('{{', $html, $case);
        }
    }

    public function testRenderedLinkWithAnInvalidOrUnknownFactLeadsNowhere(): void
    {
        $component = $this->component([], [
            ['id' => 'b1', 'type' => 'button', 'content' => ['text' => 'Fact', 'link' => self::TOKEN]],
            ['id' => 'b2', 'type' => 'button', 'content' => ['text' => 'Unknown', 'link' => 'mailto:{{fact.nobody}}']],
        ]);
        foreach (['alice&bob@example.test', 'a@example.test?bcc=eve@evil.test', '{{fact.company_email}}'] as $invalid) {
            (new Settings($this->db()))->set('company_email', $invalid);
            $this->forgetFacts();
            $html = $this->renderUse($component, []);
            $this->assertStringNotContainsString('mailto:', $html, $invalid);
            $this->assertSame(2, substr_count($html, 'href="#"'), $invalid . ': ' . $html);
        }
    }

    public function testRenderedCollectionTemplateResolvesFact(): void
    {
        $build = Build::sanitize(['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'children' => [
            ['id' => 'b1', 'type' => 'button', 'content' => ['text' => 'Field', 'link' => '{{contact}}']],
            ['id' => 'b2', 'type' => 'button', 'content' => ['text' => 'Template', 'link' => self::TOKEN]],
            ['id' => 'c1', 'type' => 'custom_html', 'content' => ['code' => '<a href="' . self::TOKEN . '">Code</a>']],
        ]]]])[0];
        $context = new Context($this->makeApp(), false);
        $context->item = ['contact' => [self::TOKEN, 'link']];
        $html = Renderer::html($build, $context);

        $this->assertSame(3, substr_count($html, 'href="mailto:max.muster%2Btag@example.de"'), $html);
    }

    public function testAdminMcpAndImportsKeepTheToken(): void
    {
        $db = $this->db();
        $field = [['key' => 'contact', 'label' => 'Contact', 'type' => 'link']];
        $collectionPid = Uuid::v4();
        $collectionId = $db->insert('collections', ['public_id' => $collectionPid, 'name' => 'Teams', 'slug' => 'teams', 'preset' => '', 'detail' => 1,
            'fields' => json_encode($field), 'updated_at' => date('Y-m-d H:i:s')]);
        $user = $this->createUser();
        $stored = fn (string $name): ?string => json_decode((string) $db->value('SELECT data FROM {collection_items} WHERE collection_id = ? AND name = ?', [$collectionId, $name]), true)['contact'] ?? null;

        // admin
        $previous = $_POST;
        try {
            $_POST = ['collection_id' => $collectionPid, 'item_id' => '', 'name' => 'Admin', 'data' => ['contact' => self::TOKEN], 'visible' => '1', 'sort_order' => '0', 'after_save' => 'stay'];
            $app = $this->makeApp($_POST, $user);
            (new \ReflectionMethod(AdminCollections::class, 'actionSaveItem'))->invoke(new AdminCollections(new \Talea\Admin\Kernel($app)));
        } finally {
            $_POST = $previous;
        }
        $this->assertSame(self::TOKEN, $stored('Admin'), 'admin');

        // MCP
        $app = $this->makeApp([], $user);
        $app->auth()->useConnection('Test', 'full', 'all');
        $tools = new McpTools($app);
        $saved = $tools->call('save_collection_item', ['collection' => 'teams', 'name' => 'Mcp', 'values' => ['contact' => self::TOKEN]]);
        $this->assertSame([], $saved['invalid_fields']);
        $this->assertSame(self::TOKEN, $stored('Mcp'), 'MCP item');
        $component = $tools->call('save_component', ['name' => 'Contact', 'properties' => [['key' => 'contact', 'label' => 'Contact', 'type' => 'link', 'default' => self::TOKEN]]]);
        $this->assertSame(self::TOKEN, $component['properties'][0]['default'], 'MCP component');

        // archive import
        $import = new SiteImport($db, new Settings($db), 0);
        (new \ReflectionProperty($import, 'ids'))->setValue($import, ['collections' => [$collectionPid => $collectionId]]);
        (new \ReflectionMethod($import, 'insert'))->invoke($import, 'collection_items', ['public_id' => Uuid::v4(), 'collection_id' => $collectionPid,
            'name' => 'Archive', 'slug' => 'archive', 'data' => ['contact' => self::TOKEN], 'visible' => 1], 950);
        $this->assertSame(self::TOKEN, $stored('Archive'), 'archive import');

        // WordPress import
        $db->insert('import_map', ['source' => 'https://old.example', 'type' => 'collection', 'source_id' => 'team', 'local_id' => $collectionId]);
        $file = sys_get_temp_dir() . '/talea-wp-token-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($file, '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>WP</title><link>https://old.example</link>'
            . '<item><title>Wordpress</title><link>https://old.example/teams/wordpress/</link><wp:post_id>601</wp:post_id><wp:post_type>team</wp:post_type><wp:status>publish</wp:status>'
            . '<wp:postmeta><wp:meta_key>contact</wp:meta_key><wp:meta_value><![CDATA[' . self::TOKEN . ']]></wp:meta_value></wp:postmeta></item></channel></rss>');
        try {
            $state = WpImport::newState(basename($file));
            WpImport::analyze($state, 30, $file);
            $wp = new WpImport($db, new Settings($db), '', 0);
            $xml = new WpFile($file);
            (new \ReflectionProperty($wp, 'header'))->setValue($wp, $xml->header());
            (new \ReflectionProperty($wp, 'source'))->setValue($wp, 'https://old.example');
            foreach ($xml->items(0) as $item) {
                (new \ReflectionMethod($wp, 'collectionItem'))->invokeArgs($wp, [$item, &$state]);
            }
        } finally {
            @unlink($file);
        }
        $this->assertSame(self::TOKEN, $stored('Wordpress'), 'WordPress import');
    }

    private function forgetFacts(): void
    {
        (new \ReflectionProperty(Facts::class, 'cache'))->setValue(null, []);
    }

    /** @param list<array<string, mixed>> $properties @param list<array<string, mixed>> $children */
    private function component(array $properties, array $children): string
    {
        $build = Build::sanitize(['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'children' => $children]]])[0];
        $id = Components::create($this->db(), ['name' => 'Contact', 'properties' => json_encode($properties), 'build' => Build::toJson($build), 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->db()->publicId('components', $id);
    }

    /** @param array<string, string> $values */
    private function renderUse(string $component, array $values): string
    {
        [$build, $errors] = Build::sanitize(['v' => 1, 'children' => [['id' => 'u1', 'type' => 'component', 'content' => ['component' => $this->db()->internalId('components', $component), 'values' => $values]]]]);

        return Renderer::html($build, new Context($this->makeApp(), false));
    }

    /** @param array<string, mixed> $post @param array<string, mixed> $user */
    private function makeApp(array $post = [], array $user = []): App
    {
        $_SESSION = ['_csrf' => 'test-csrf'];
        $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request([], $post, [
            'REQUEST_METHOD' => $post !== [] ? 'POST' : 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test', 'REMOTE_ADDR' => '203.0.113.40', 'SCRIPT_NAME' => '/index.php',
        ]), null, $this->db());
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        if ($user !== []) {
            (new \ReflectionProperty(Auth::class, 'user'))->setValue($app->auth(), $user);
        }
        $app->request->setOrigin('https://example.test');

        return $app;
    }

    /** @return array<string, mixed> */
    private function createUser(): array
    {
        $id = $this->db()->insert('users', ['username' => 'admin_' . bin2hex(random_bytes(3)), 'email' => 'admin-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT), 'name' => 'Admin', 'admin' => 2]);

        return (array) $this->db()->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }
}
