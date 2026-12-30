<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Builder\Context;
use Talea\Builder\Elements\StoreLocator;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\CollectionSubmission;
use Talea\Core\Extensions;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Response;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Front\Forms as FrontForms;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Behavioral integration tests for collection email validation and mailto rendering:
 * StoreLocator::row(), Front\Forms with destination=collection, and CollectionSubmission::save().
 */
#[Group('integration')]
final class CollectionEmailValidationTest extends DatabaseTestCase
{
    private const string CACHE_SITE = 'collection_email_validation_';

    /** @var list<string> */
    private const array INVALID_EMAILS = [
        'alice&bob@example.test',
        'alice&amp;bob@example.test',
        'info?subject=Test&cc=copy%40example.org&x=@example.com',
        'user%20name@example.test',
        'user@ex&ample.test',
        'user@ex%20ample.test',
        'a?b@x.de',
        'a,b@x.de',
        ' max@example.de',
        'max@example.de ',
        "max@example.de\n",
    ];

    /** @var array<string, string> */
    private const array VALID_EMAILS = [
        'max.muster+tag@example.de' => 'max.muster%2Btag@example.de',
        "o'brien@example.test" => 'o%27brien@example.test',
        'info@müller.de' => 'info@m%C3%BCller.de',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite(self::CACHE_SITE);
        Cache::clear();
        Language::set('en', 'admin-');
        $s = new Settings($this->db());
        $s->set('site_name', 'Branches Test');
        $s->set('site_url', 'https://example.test');
        $s->set('site_language', 'en');
        $s->set('secret_key', str_repeat('c', 64));
        Extensions::save($s, ['enquiries', 'collections']);
    }

    protected function tearDown(): void
    {
        Language::set('en', 'admin-');
        Cache::clear();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, string> $extraServer
     */
    private function makeApp(array $post = [], array $extraServer = []): App
    {
        $server = $extraServer + [
            'REQUEST_METHOD' => $post !== [] ? 'POST' : 'GET',
            'REQUEST_URI' => '/',
            'HTTP_HOST' => 'example.test',
            'REMOTE_ADDR' => '203.0.113.40',
            'SCRIPT_NAME' => '/index.php',
        ];
        $app = new App(['db' => $this->dbConfig(), 'debug' => false], new Request([], $post, $server), null, $this->db());
        $app->request->setOrigin('https://example.test');

        return $app;
    }

    private function createBranchesCollection(string $slug = 'branches'): int
    {
        return $this->db()->insert('collections', [
            'name' => 'Branches',
            'slug' => $slug,
            'preset' => 'branches',
            'detail' => 0,
            'fields' => json_encode([
                ['key' => 'address', 'label' => 'Address', 'type' => 'text'],
                ['key' => 'phone', 'label' => 'Phone', 'type' => 'text'],
                ['key' => 'email', 'label' => 'Email', 'type' => 'text'],
                ['key' => 'note', 'label' => 'Note', 'type' => 'text'],
            ]),
            'schema_org' => json_encode(['type' => 'LocalBusiness', 'fields' => ['address' => 'address', 'telephone' => 'phone', 'email' => 'email']]),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public function testStoreLocatorRendersEncodedMailtoForValidAndEscapedTextForInvalidEmails(): void
    {
        $db = $this->db();
        $collectionId = $this->createBranchesCollection('branches-locator');

        $seq = 0;
        foreach (self::INVALID_EMAILS as $invalid) {
            $seq++;
            $db->insert('collection_items', [
                'collection_id' => $collectionId,
                'name' => 'Invalid Branch ' . $seq,
                'slug' => 'invalid-branch-' . $seq,
                'data' => json_encode(['address' => 'Main St ' . $seq, 'phone' => '', 'email' => $invalid], JSON_UNESCAPED_UNICODE),
                'visible' => 1,
                'language' => '',
                'created_at' => date('Y-m-d H:i:s'),
                'sort_order' => $seq,
            ]);
        }

        foreach (array_keys(self::VALID_EMAILS) as $valid) {
            $seq++;
            $db->insert('collection_items', [
                'collection_id' => $collectionId,
                'name' => 'Valid Branch ' . $seq,
                'slug' => 'valid-branch-' . $seq,
                'data' => json_encode(['address' => 'Valid St ' . $seq, 'phone' => '', 'email' => $valid], JSON_UNESCAPED_UNICODE),
                'visible' => 1,
                'language' => '',
                'created_at' => date('Y-m-d H:i:s'),
                'sort_order' => $seq,
            ]);
        }

        $app = $this->makeApp();
        $ctx = new Context($app, false);
        $html = StoreLocator::render([
            'id' => 'loc1',
            'tag' => 'div',
            'content' => [
                'collection' => 'branches-locator',
                'location_field' => 'location',
                'search_box' => false,
                'nearest' => false,
                'show_map' => false,
            ],
        ], '', '', $ctx);

        // Exactly the 3 valid addresses produce mailto: links, percent-encoded identically to Mail::mailtoAddress()
        $this->assertSame(count(self::VALID_EMAILS), substr_count($html, 'href="mailto:'), 'StoreLocator emits mailto links only for valid addresses');
        foreach (self::VALID_EMAILS as $valid => $encoded) {
            $this->assertStringContainsString('<a href="mailto:' . $encoded . '">' . e($valid) . '</a>', $html);
        }
        foreach (self::INVALID_EMAILS as $invalid) {
            $trimmed = trim($invalid);
            $this->assertStringContainsString(e($trimmed), $html, 'StoreLocator preserves invalid email as escaped plain text: ' . $trimmed);
            $this->assertStringNotContainsString('href="mailto:' . e($trimmed) . '"', $html);
        }
    }

    public function testCollectionFormRejectsInvalidEmailsEvenWhenFormAndCollectionFieldsAreText(): void
    {
        $db = $this->db();
        $collectionId = $this->createBranchesCollection('branches-submit');
        $collectionPid = $db->publicId('collections', $collectionId);

        // Form intentionally uses type="text" for Email while targeting a collection whose email field is also type="text"
        $build = [
            'v' => 1,
            'children' => [[
                'id' => 'sec1',
                'type' => 'section',
                'children' => [[
                    'id' => 'cfrm1',
                    'type' => 'form',
                    'content' => [
                        'name' => 'Suggest branch',
                        'recipient' => '',
                        'destination' => 'collection',
                        'collection' => $collectionPid,
                        'item_name' => '{Branch name}',
                        'mapping' => [
                            ['target' => 'address', 'template' => '{Address}'],
                            ['target' => 'email', 'template' => '{Email}'],
                        ],
                        'fields' => [
                            ['key' => 'kname', 'label' => 'Branch name', 'type' => 'text', 'required' => true],
                            ['key' => 'kmail', 'label' => 'Email', 'type' => 'text', 'required' => false],
                            ['key' => 'kaddr', 'label' => 'Address', 'type' => 'text', 'required' => false],
                        ],
                    ],
                ]],
            ]],
        ];
        $pageId = $db->insert('pages', [
            'slug' => 'suggest-branch',
            'title' => 'Suggest branch',
            'text' => '',
            'visible' => 1,
            'build' => json_encode($build, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $source = 'page:' . $db->publicId('pages', $pageId);

        $antispam = new Antispam($db, new Settings($db));
        $signedTime = (string) (time() - 10);
        $signature = hash_hmac('sha256', 'form|' . $source . '|cfrm1|' . $signedTime, $antispam->key());

        $submit = function (string $name, string $email, int $seq) use ($source, $signedTime, $signature): Response {
            $post = [
                'source' => $source,
                'element' => 'cfrm1',
                'back' => '/suggest-branch',
                'as_time' => $signedTime,
                'as_signature' => $signature,
                'website' => '',
                'kname' => $name,
                'kmail' => $email,
                'kaddr' => 'Street ' . $seq,
            ];
            $app = $this->makeApp($post, ['REMOTE_ADDR' => '203.0.113.' . (80 + $seq)]);

            return (new FrontForms($app))->process();
        };

        $seq = 0;
        foreach (self::INVALID_EMAILS as $invalid) {
            $seq++;
            $res = $submit('Bad Branch ' . $seq, $invalid, $seq);
            $location = (string) ($res->headers['Location'] ?? '');
            $label = json_encode($invalid, JSON_UNESCAPED_UNICODE);
            $this->assertSame(303, $res->status, 'collection form redirects for ' . $label);
            $this->assertStringContainsString('result=field&field=1', $location, 'collection form rejects invalid email ' . $label . ' (got ' . $location . ')');
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {collection_items} WHERE collection_id = ?', [$collectionId]), 'no collection item stored for invalid addresses');

        // Direct CollectionSubmission::save() also rejects invalid email values for email fields
        $directResult = CollectionSubmission::save(
            $this->makeApp(),
            $build['children'][0]['children'][0]['content'],
            [['Branch name', 'Direct Bad'], ['Email', 'alice&bob@example.test'], ['Address', 'Main 1']],
            [],
            '',
        );
        $this->assertSame('field:1', $directResult, 'CollectionSubmission::save() rejects invalid email on text collection field');
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {collection_items} WHERE collection_id = ?', [$collectionId]));

        // Valid addresses and optional empty email are accepted as hidden drafts
        foreach ([...array_keys(self::VALID_EMAILS), ''] as $valid) {
            $seq++;
            $branchName = 'Good Branch ' . $seq;
            $res = $submit($branchName, $valid, $seq);
            $location = (string) ($res->headers['Location'] ?? '');
            $label = json_encode($valid, JSON_UNESCAPED_UNICODE);
            $this->assertSame(303, $res->status);
            $this->assertStringContainsString('result=ok', $location, 'collection form accepts ' . $label . ' (got ' . $location . ')');
            $row = $db->one('SELECT visible, data FROM {collection_items} WHERE collection_id = ? AND name = ?', [$collectionId, $branchName]);
            $this->assertNotNull($row, 'collection item stored for ' . $label);
            $this->assertSame(0, (int) $row['visible'], 'stored collection item stays a hidden draft');
            $storedData = json_decode((string) $row['data'], true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($valid, (string) ($storedData['email'] ?? ''), 'stored email matches ' . $label);
        }
    }
}
