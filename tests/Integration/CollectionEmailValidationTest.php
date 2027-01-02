<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use Talea\Admin\Modules\Collections as AdminCollections;
use Talea\Builder\Build;
use Talea\Builder\Collections;
use Talea\Builder\Context;
use Talea\Builder\Elements\CompanyDetails;
use Talea\Builder\Elements\StoreLocator;
use Talea\Builder\Renderer;
use Talea\Core\Antispam;
use Talea\Core\App;
use Talea\Core\Booking;
use Talea\Core\CollectionSubmission;
use Talea\Core\Extensions;
use Talea\Core\Facts;
use Talea\Core\FormLinks;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Response;
use Talea\Core\Settings;
use Talea\Core\SiteImport;
use Talea\Core\Uuid;
use Talea\Core\WpFile;
use Talea\Core\WpImport;
use Talea\Front\Cache;
use Talea\Front\Company;
use Talea\Front\Forms as FrontForms;
use Talea\Mcp\Tools as McpTools;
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
        $_SESSION = ['_csrf' => 'test-csrf']; // no PHP session in the test process: an earlier test's one stays untouched
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);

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
            if (trim($invalid) !== $invalid) {
                continue; // spaces around an input are removed, so these are valid ones (below)
            }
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

        foreach ([' max@example.de', 'max@example.de ', "max@example.de\n"] as $edge) {
            $seq++;
            $res = $submit('Edge Branch ' . $seq, $edge, $seq);
            $this->assertStringContainsString('result=ok', (string) ($res->headers['Location'] ?? ''), 'collection form trims ' . json_encode($edge));
            $data = json_decode((string) $db->value('SELECT data FROM {collection_items} WHERE collection_id = ? AND name = ?', [$collectionId, 'Edge Branch ' . $seq]), true);
            $this->assertSame('max@example.de', $data['email'] ?? null);
        }
    }

    public function testCollectionFormRejectsTextareaAndCompositeEmailEdgeCharactersAndTryFormReportsRefused(): void
    {
        $db = $this->db();
        $collectionId = $this->createBranchesCollection('branches-composite');
        $collectionPid = $db->publicId('collections', $collectionId);

        // Case A: Textarea mapped to email field; Case B: Composite {Part1}{Part2} mapped to email field
        $textareaForm = [
            'name' => 'Textarea branch',
            'recipient' => '',
            'destination' => 'collection',
            'collection' => $collectionPid,
            'item_name' => '{Branch name}',
            'mapping' => [
                ['target' => 'email', 'template' => '{Email}'],
            ],
            'fields' => [
                ['key' => 'kname', 'label' => 'Branch name', 'type' => 'text', 'required' => true],
                ['key' => 'kmail', 'label' => 'Email', 'type' => 'textarea', 'required' => false],
            ],
        ];
        $compositeForm = [
            'name' => 'Composite branch',
            'recipient' => '',
            'destination' => 'collection',
            'collection' => $collectionPid,
            'item_name' => '{Branch name}',
            'mapping' => [
                ['target' => 'email', 'template' => '{Part1}{Part2}'],
            ],
            'fields' => [
                ['key' => 'kname', 'label' => 'Branch name', 'type' => 'text', 'required' => true],
                ['key' => 'kone', 'label' => 'Part1', 'type' => 'text', 'required' => false],
                ['key' => 'ktwo', 'label' => 'Part2', 'type' => 'text', 'required' => false],
            ],
        ];

        $build = [
            'v' => 1,
            'children' => [[
                'id' => 'sec1',
                'type' => 'section',
                'children' => [
                    ['id' => 'ftxt1', 'type' => 'form', 'content' => $textareaForm],
                    ['id' => 'fcmp1', 'type' => 'form', 'content' => $compositeForm],
                ],
            ]],
        ];
        $pageId = $db->insert('pages', [
            'slug' => 'composite-branch',
            'title' => 'Composite branch',
            'text' => '',
            'visible' => 1,
            'build' => json_encode($build, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $source = 'page:' . $db->publicId('pages', $pageId);

        $antispam = new Antispam($db, new Settings($db));
        $signedTime = (string) (time() - 10);
        $sigTxt = hash_hmac('sha256', 'form|' . $source . '|ftxt1|' . $signedTime, $antispam->key());
        $sigCmp = hash_hmac('sha256', 'form|' . $source . '|fcmp1|' . $signedTime, $antispam->key());

        $edgeBad = ['max @example.de', ',max@example.de,', "max@exam\nple.de", 'alice&bob@example.test'];
        $seq = 120;
        foreach ($edgeBad as $bad) {
            $seq++;
            $res = (new FrontForms($this->makeApp([
                'source' => $source,
                'element' => 'ftxt1',
                'back' => '/composite-branch',
                'as_time' => $signedTime,
                'as_signature' => $sigTxt,
                'website' => '',
                'kname' => 'Bad Txt ' . $seq,
                'kmail' => $bad,
            ], ['REMOTE_ADDR' => '203.0.113.' . $seq])))->process();
            $this->assertStringContainsString('result=field&field=1', (string) ($res->headers['Location'] ?? ''), 'textarea rejects ' . json_encode($bad));

            $previewTxt = CollectionSubmission::preview($db, $textareaForm, ['kname' => 'Bad Txt', 'kmail' => $bad]);
            $this->assertNotNull($previewTxt);
            $this->assertContains('email', $previewTxt['refused'], 'try_form preview refuses textarea email ' . json_encode($bad));
        }

        $compositeBad = [
            ['max @', 'example.de'],
            [',max@', 'example.de,'],
            ['alice&', 'bob@example.test'],
            ['max@exa mple.', 'de'],
        ];
        foreach ($compositeBad as [$p1, $p2]) {
            $seq++;
            $res = (new FrontForms($this->makeApp([
                'source' => $source,
                'element' => 'fcmp1',
                'back' => '/composite-branch',
                'as_time' => $signedTime,
                'as_signature' => $sigCmp,
                'website' => '',
                'kname' => 'Bad Cmp ' . $seq,
                'kone' => $p1,
                'ktwo' => $p2,
            ], ['REMOTE_ADDR' => '203.0.113.' . $seq])))->process();
            $this->assertStringContainsString('result=field&field=1', (string) ($res->headers['Location'] ?? ''), 'composite rejects ' . json_encode($p1 . $p2));

            $previewCmp = CollectionSubmission::preview($db, $compositeForm, ['kname' => 'Bad Cmp', 'kone' => $p1, 'ktwo' => $p2]);
            $this->assertNotNull($previewCmp);
            $this->assertContains('email', $previewCmp['refused'], 'try_form preview refuses composite email ' . json_encode($p1 . $p2));
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {collection_items} WHERE collection_id = ?', [$collectionId]));

        // Valid composite & valid textarea succeed and try_form reports empty refused list
        $previewOk = CollectionSubmission::preview($db, $compositeForm, ['kname' => 'Good Cmp', 'kone' => 'max.muster+tag', 'ktwo' => '@example.de']);
        $this->assertNotNull($previewOk);
        $this->assertSame([], $previewOk['refused']);
        $this->assertSame('max.muster+tag@example.de', $previewOk['values']['email'] ?? null);

        $seq++;
        $resOk = (new FrontForms($this->makeApp([
            'source' => $source,
            'element' => 'fcmp1',
            'back' => '/composite-branch',
            'as_time' => $signedTime,
            'as_signature' => $sigCmp,
            'website' => '',
            'kname' => 'Good Cmp',
            'kone' => 'max.muster+tag',
            'ktwo' => '@example.de',
        ], ['REMOTE_ADDR' => '203.0.113.' . $seq])))->process();
        $this->assertStringContainsString('result=ok', (string) ($resOk->headers['Location'] ?? ''));

        // Personal form link fixed value also rejects invalid email on collection email field
        $formId = $db->insert('forms', [
            'name' => 'Branch Form',
            'build' => json_encode($build, JSON_UNESCAPED_UNICODE),
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $formRow = $db->one('SELECT * FROM {forms} WHERE form_id = ?', [$formId]);
        $this->assertIsArray($formRow);
        try {
            FormLinks::create($this->makeApp(), $formRow, 0, false, 'Branch Contact', '', [], ['email' => 'alice&bob@example.test']);
            $this->fail('FormLinks::create must reject invalid fixed email value');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('fixed:', $e->getMessage());
        }
    }

    public function testRendererTextAndCustomHtmlMailtoAndCompanyEmailOutputs(): void
    {
        $app = $this->makeApp();
        $s = $app->settings();

        // Full builder render: Text + Custom HTML with mailto:{{email}}?subject={{note}}&body={{role}}
        $templateBuild = Build::sanitize([
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'children' => [
                    ['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p><a href="mailto:{{email}}?subject={{note}}&amp;body={{role}}">Text mail</a></p>']],
                    ['id' => 'c1', 'type' => 'custom_html', 'content' => ['code' => '<a href="mailto:{{email}}?subject={{note}}&body={{role}}">Code mail</a>']],
                ],
            ]],
        ])[0];

        $ctxValid = new Context($app, false);
        $ctxValid->item = [
            'email' => ['max.muster+tag@example.de', 'text'],
            'note' => ['Angebot & Frage?', 'text'],
            'role' => ['Leitung&bcc=copy@example.org', 'text'],
        ];
        $htmlValid = Renderer::html($templateBuild, $ctxValid);
        $expectedHref = 'href="mailto:max.muster%2Btag@example.de?subject=Angebot%20%26%20Frage%3F&amp;body=Leitung%26bcc%3Dcopy%40example.org"';
        $this->assertSame(2, substr_count($htmlValid, $expectedHref), 'Text and Custom HTML both encode mailto address and query values: ' . $htmlValid);

        $ctxInvalid = new Context($app, false);
        $ctxInvalid->item = [
            'email' => ['info?subject=Test&cc=copy%40example.org&x=@example.com', 'text'],
            'note' => ['Note', 'text'],
            'role' => ['Role', 'text'],
        ];
        $htmlInvalid = Renderer::html($templateBuild, $ctxInvalid);
        $this->assertStringNotContainsString('href="mailto:', $htmlInvalid, 'Text and Custom HTML omit invalid mailto links: ' . $htmlInvalid);

        // Company JSON-LD, CompanyDetails element, and Facts::fill with invalid vs valid company_email
        $s->set('company_email', 'alice&bob@example.test');
        $badSchema = Company::schema($s, 'https://example.test/', static fn (string $u): string => $u);
        $this->assertArrayNotHasKey('email', $badSchema, 'Company JSON-LD omits invalid legacy company_email');

        $badDetail = CompanyDetails::render(['tag' => 'p', 'content' => ['detail' => 'email']], '', '', new Context($app, false));
        $this->assertStringNotContainsString('href="mailto:', $badDetail, 'CompanyDetails omits mailto link for invalid company_email');
        $this->assertStringContainsString('alice&amp;bob@example.test', $badDetail);

        $clearFactsCache = static function (): void {
            (new \ReflectionProperty(Facts::class, 'cache'))->setValue(null, []);
        };
        $clearFactsCache();
        $badFactHtml = Facts::fill('<a href="mailto:{{fact.company_email}}">Mail</a>', $app);
        $this->assertStringNotContainsString('href="mailto:', $badFactHtml, 'Facts::fill rejects invalid company_email in mailto href');

        $s->set('company_email', 'max.muster+tag@example.de');
        $clearFactsCache();
        $appFresh = $this->makeApp();
        $okSchema = Company::schema($appFresh->settings(), 'https://example.test/', static fn (string $u): string => $u);
        $this->assertSame('max.muster+tag@example.de', $okSchema['email'] ?? null);

        $okDetail = CompanyDetails::render(['tag' => 'p', 'content' => ['detail' => 'email']], '', '', new Context($appFresh, false));
        $this->assertStringContainsString('href="mailto:max.muster%2Btag@example.de"', $okDetail);

        $okFactHtml = Facts::fill('<a href="mailto:{{fact.company_email}}?subject=Anfrage">Mail</a>', $appFresh);
        $this->assertStringContainsString('href="mailto:max.muster%2Btag@example.de?subject=Anfrage"', $okFactHtml);
        $clearFactsCache();
    }

    public function testMcpSaveCollectionItemAndTryFormRejectInvalidEmails(): void
    {
        $db = $this->db();
        $collectionId = $this->createBranchesCollection('branches-mcp');
        $collectionPid = $db->publicId('collections', $collectionId);

        $userId = $db->insert('users', [
            'username' => 'mcpadmin',
            'email' => 'mcpadmin@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'admin' => 2,
            'name' => 'MCP Admin',
        ]);
        $user = $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]);
        $this->assertIsArray($user);

        $app = $this->makeApp();
        $app->auth()->signInAs($user);
        $app->auth()->useConnection('Test', 'full', 'all');
        $tools = new McpTools($app);

        // save_collection_item with invalid email reports invalid_fields: ['email'] and does not store the invalid address
        $savedBad = $tools->call('save_collection_item', [
            'collection' => 'branches-mcp',
            'name' => 'Bad MCP Branch',
            'values' => ['address' => 'Main 1', 'email' => 'alice&bob@example.test'],
        ]);
        $this->assertIsArray($savedBad);
        $this->assertSame(['email'], $savedBad['invalid_fields'] ?? null, 'MCP save_collection_item reports invalid email in invalid_fields');
        $storedBad = json_decode((string) $db->value('SELECT data FROM {collection_items} WHERE item_id = ?', [(int) $savedBad['id']]), true);
        $this->assertSame('', $storedBad['email'] ?? null, 'MCP save_collection_item clears invalid email');

        // save_collection_item with valid email stores it cleanly with invalid_fields: []
        $savedOk = $tools->call('save_collection_item', [
            'collection' => 'branches-mcp',
            'name' => 'Good MCP Branch',
            'values' => ['address' => 'Main 2', 'email' => 'max.muster+tag@example.de'],
        ]);
        $this->assertIsArray($savedOk);
        $this->assertSame([], $savedOk['invalid_fields'] ?? null);
        $storedOk = json_decode((string) $db->value('SELECT data FROM {collection_items} WHERE item_id = ?', [(int) $savedOk['id']]), true);
        $this->assertSame('max.muster+tag@example.de', $storedOk['email'] ?? null);

        // try_form reports invalid email in item.refused
        $formBuild = [
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'children' => [[
                    'id' => 'f1',
                    'type' => 'form',
                    'content' => [
                        'name' => 'Branch Submit',
                        'destination' => 'collection',
                        'collection' => $collectionPid,
                        'item_name' => '{Branch name}',
                        'mapping' => [['target' => 'email', 'template' => '{Email}']],
                        'fields' => [
                            ['key' => 'kname', 'label' => 'Branch name', 'type' => 'text', 'required' => true],
                            ['key' => 'kmail', 'label' => 'Email', 'type' => 'text', 'required' => false],
                        ],
                    ],
                ]],
            ]],
        ];
        $pageId = $db->insert('pages', [
            'slug' => 'mcp-try-form',
            'title' => 'Try Form',
            'text' => '',
            'visible' => 1,
            'build' => json_encode($formBuild, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $tryBad = $tools->call('try_form', [
            'id' => $pageId,
            'element' => 'f1',
            'answers' => ['kname' => 'Test', 'kmail' => 'alice&bob@example.test'],
        ]);
        $this->assertIsArray($tryBad);
        $this->assertSame(['email'], $tryBad['item']['refused'] ?? null, 'MCP try_form reports invalid email in item.refused');

        $tryOk = $tools->call('try_form', [
            'id' => $pageId,
            'element' => 'f1',
            'answers' => ['kname' => 'Test', 'kmail' => 'info@müller.de'],
        ]);
        $this->assertIsArray($tryOk);
        $this->assertSame([], $tryOk['item']['refused'] ?? null);
    }

    public function testLinkFieldAndFormTypeEmailParityBetweenLiveFormAndTryForm(): void
    {
        $db = $this->db();
        $collectionId = $db->insert('collections', [
            'name' => 'Directory',
            'slug' => 'directory-parity',
            'preset' => '',
            'detail' => 0,
            'fields' => json_encode([
                ['key' => 'website', 'label' => 'Website', 'type' => 'link'],
                ['key' => 'note', 'label' => 'Note', 'type' => 'text'],
            ]),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $collectionPid = $db->publicId('collections', $collectionId);

        // Form maps a text field to a collection link field, and a type=email field to a non-email text field ('note')
        $formContent = [
            'name' => 'Directory Submit',
            'recipient' => '',
            'destination' => 'collection',
            'collection' => $collectionPid,
            'item_name' => '{Name}',
            'mapping' => [
                ['target' => 'website', 'template' => '{Link}'],
                ['target' => 'note', 'template' => '{Contact}'],
            ],
            'fields' => [
                ['key' => 'kname', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['key' => 'klink', 'label' => 'Link', 'type' => 'text', 'required' => false],
                ['key' => 'kcont', 'label' => 'Contact', 'type' => 'email', 'required' => false],
            ],
        ];
        $build = [
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'children' => [['id' => 'fpar1', 'type' => 'form', 'content' => $formContent]],
            ]],
        ];
        $pageId = $db->insert('pages', [
            'slug' => 'directory-parity',
            'title' => 'Directory Parity',
            'text' => '',
            'visible' => 1,
            'build' => json_encode($build, JSON_UNESCAPED_UNICODE),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $source = 'page:' . $db->publicId('pages', $pageId);
        $antispam = new Antispam($db, new Settings($db));
        $signedTime = (string) (time() - 10);
        $sig = hash_hmac('sha256', 'form|' . $source . '|fpar1|' . $signedTime, $antispam->key());

        $seq = 160;
        // 1) link field with mailto: + whitespace inside is rejected in BOTH live form and try_form
        foreach (['mailto: max@example.de', 'mailto:max @example.de', "mailto:max@exam\nple.de"] as $badLink) {
            $seq++;
            $res = (new FrontForms($this->makeApp([
                'source' => $source, 'element' => 'fpar1', 'back' => '/directory-parity',
                'as_time' => $signedTime, 'as_signature' => $sig, 'website' => '',
                'kname' => 'Link ' . $seq, 'klink' => $badLink, 'kcont' => '',
            ], ['REMOTE_ADDR' => '203.0.113.' . $seq])))->process();
            $this->assertStringContainsString('result=field&field=1', (string) ($res->headers['Location'] ?? ''), 'live form rejects link mailto with whitespace inside: ' . json_encode($badLink));

            $preview = CollectionSubmission::preview($db, $formContent, ['kname' => 'Link', 'klink' => $badLink, 'kcont' => '']);
            $this->assertNotNull($preview);
            $this->assertContains('website', $preview['refused'], 'try_form refuses link mailto with whitespace inside: ' . json_encode($badLink));
        }

        // 2) type=email mapped to non-email collection field ('note') is rejected in BOTH live form and try_form
        foreach (['alice&bob@example.test', 'max @example.de'] as $badMail) {
            $seq++;
            $res = (new FrontForms($this->makeApp([
                'source' => $source, 'element' => 'fpar1', 'back' => '/directory-parity',
                'as_time' => $signedTime, 'as_signature' => $sig, 'website' => '',
                'kname' => 'Mail ' . $seq, 'klink' => '', 'kcont' => $badMail,
            ], ['REMOTE_ADDR' => '203.0.113.' . $seq])))->process();
            $this->assertStringContainsString('result=field&field=2', (string) ($res->headers['Location'] ?? ''), 'live form rejects invalid type=email on non-email target: ' . json_encode($badMail));

            $preview = CollectionSubmission::preview($db, $formContent, ['kname' => 'Mail', 'klink' => '', 'kcont' => $badMail]);
            $this->assertNotNull($preview);
            $this->assertContains('note', $preview['refused'], 'try_form refuses invalid type=email on non-email target: ' . json_encode($badMail));
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {collection_items} WHERE collection_id = ?', [$collectionId]));

        // Valid values pass in both live form and try_form
        $previewOk = CollectionSubmission::preview($db, $formContent, ['kname' => 'Valid', 'klink' => 'mailto:max.muster+tag@example.de', 'kcont' => 'info@müller.de']);
        $this->assertNotNull($previewOk);
        $this->assertSame([], $previewOk['refused']);
        $seq++;
        $resOk = (new FrontForms($this->makeApp([
            'source' => $source, 'element' => 'fpar1', 'back' => '/directory-parity',
            'as_time' => $signedTime, 'as_signature' => $sig, 'website' => '',
            'kname' => 'Valid', 'klink' => 'mailto:max.muster+tag@example.de', 'kcont' => 'info@müller.de',
        ], ['REMOTE_ADDR' => '203.0.113.' . $seq])))->process();
        $this->assertStringContainsString('result=ok', (string) ($resOk->headers['Location'] ?? ''));
    }

    public function testRequiredFieldMappedToEmailOrLinkRefusesWhitespaceOnly(): void
    {
        $db = $this->db();
        $collectionId = $db->insert('collections', [
            'name' => 'Blank', 'slug' => 'blank-required', 'preset' => '', 'detail' => 0,
            'fields' => json_encode([['key' => 'email', 'label' => 'Email', 'type' => 'text'], ['key' => 'website', 'label' => 'Website', 'type' => 'link']]),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $content = [
            'name' => 'Blank Submit', 'recipient' => '', 'destination' => 'collection', 'collection' => $db->publicId('collections', $collectionId),
            'item_name' => '{Name}',
            'mapping' => [['target' => 'email', 'template' => '{Local}{Domain}'], ['target' => 'website', 'template' => '{Link}']],
            'fields' => [
                ['key' => 'kname', 'label' => 'Name', 'type' => 'text', 'required' => true],
                ['key' => 'klocal', 'label' => 'Local', 'type' => 'textarea', 'required' => true],
                ['key' => 'kdomain', 'label' => 'Domain', 'type' => 'text', 'required' => false],
                ['key' => 'klink', 'label' => 'Link', 'type' => 'text', 'required' => true],
            ],
        ];
        $pageId = $db->insert('pages', [
            'slug' => 'blank-required', 'title' => 'Blank', 'text' => '', 'visible' => 1, 'updated_at' => date('Y-m-d H:i:s'),
            'build' => json_encode(['v' => 1, 'children' => [['id' => 's1', 'type' => 'section', 'children' => [['id' => 'fblank', 'type' => 'form', 'content' => $content]]]]]),
        ]);
        $source = 'page:' . $db->publicId('pages', $pageId);
        $signedTime = (string) (time() - 10);
        $signature = hash_hmac('sha256', 'form|' . $source . '|fblank|' . $signedTime, (new Antispam($db, new Settings($db)))->key());
        $send = fn (array $answers, int $visitor): string => (string) ((new FrontForms($this->makeApp([
            'source' => $source, 'element' => 'fblank', 'back' => '/blank-required', 'as_time' => $signedTime, 'as_signature' => $signature, 'website' => '',
        ] + $answers, ['REMOTE_ADDR' => '203.0.113.' . $visitor])))->process()->headers['Location'] ?? '');

        $filled = ['kname' => 'Valid', 'klocal' => 'anna@example.test', 'kdomain' => '', 'klink' => 'https://example.test/'];
        foreach ([1 => 'klocal', 3 => 'klink'] as $index => $key) {
            foreach (['   ', "\t", "\r\n"] as $n => $blank) {
                $this->assertStringContainsString('result=field&field=' . $index, $send([$key => $blank] + $filled, 210 + $index * 10 + $n), $key . ' ' . json_encode($blank));
            }
        }
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {collection_items} WHERE collection_id = ?', [$collectionId]));
        $this->assertStringContainsString('result=ok', $send($filled, 250));
    }

    public function testAdminSaveAndBookingStaffTrimValidEmailsAndKeepNonEmailFields(): void
    {
        $db = $this->db();
        $collectionId = $db->insert('collections', [
            'name' => 'Contacts',
            'slug' => 'contacts-admin',
            'preset' => '',
            'detail' => 0,
            'fields' => json_encode([
                ['key' => 'email', 'label' => 'Email', 'type' => 'text'],
                ['key' => 'email_subject', 'label' => 'E-Mail-Betreff', 'type' => 'text'],
                ['key' => 'mail_note', 'label' => 'Mail-Notiz', 'type' => 'text'],
                ['key' => 'online_mailing', 'label' => 'Online Mailing', 'type' => 'text'],
            ]),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $collectionPid = $db->publicId('collections', $collectionId);

        $userId = $db->insert('users', [
            'username' => 'coladmin',
            'email' => 'coladmin@example.test',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'admin' => 2,
            'name' => 'Col Admin',
        ]);
        $user = $db->one('SELECT * FROM {users} WHERE user_id = ?', [$userId]);
        $this->assertIsArray($user);

        $prevPost = $_POST;
        try {
            $_POST = [
                'collection_id' => $collectionPid,
                'item_id' => '',
                'name' => 'Branch One',
                'data' => [
                    'email' => ' max.muster+tag@example.de ',
                    'email_subject' => 'Anfrage zum Termin',
                    'mail_note' => 'Rückruf erwünscht',
                    'online_mailing' => 'Ja',
                ],
                'visible' => '1',
                'sort_order' => '0',
                'after_save' => 'stay',
            ];
            $app = $this->makeApp($_POST);
            $app->auth()->signInAs($user);
            $mod = new AdminCollections(new \Talea\Admin\Kernel($app));
            (new \ReflectionMethod($mod, 'actionSaveItem'))->invoke($mod);
        } finally {
            $_POST = $prevPost;
        }

        $saved = $db->one('SELECT data FROM {collection_items} WHERE collection_id = ? AND name = ?', [$collectionId, 'Branch One']);
        $this->assertIsArray($saved);
        $data = json_decode((string) $saved['data'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('max.muster+tag@example.de', $data['email'] ?? null);
        $this->assertSame('Anfrage zum Termin', $data['email_subject'] ?? null);
        $this->assertSame('Rückruf erwünscht', $data['mail_note'] ?? null);
        $this->assertSame('Ja', $data['online_mailing'] ?? null);

        // Booking::saveStaff uses Mail::isValidAddress() after trimming
        $appBooking = $this->makeApp();
        $badStaff = Booking::saveStaff($appBooking, ['name' => 'Alex', 'email' => 'alice&bob@example.test']);
        $this->assertIsString($badStaff, 'Booking::saveStaff rejects invalid email');

        $goodStaff = Booking::saveStaff($appBooking, ['name' => 'Alex', 'email' => ' max.muster+tag@example.de ']);
        $this->assertIsArray($goodStaff, 'Booking::saveStaff accepts trimmed valid email');
        $this->assertSame('max.muster+tag@example.de', $goodStaff['email'] ?? null);
    }

    public function testImportKeepsItemsWithInitiallyEmptyRequiredFieldsAsHidden(): void
    {
        $db = $this->db();

        // 1) SiteImport: item whose required field was already empty in the archive is kept, hidden and reported
        $colPid = Uuid::v4();
        $colId = $db->insert('collections', [
            'public_id' => $colPid,
            'name' => 'Legacy Branches',
            'slug' => 'legacy-branches',
            'preset' => '',
            'detail' => 0,
            'fields' => json_encode([
                ['key' => 'email', 'label' => 'Email', 'type' => 'text', 'required' => true],
                ['key' => 'price', 'label' => 'Price', 'type' => 'number', 'required' => true],
                ['key' => 'email_subject', 'label' => 'E-Mail-Betreff', 'type' => 'text'],
            ]),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $import = new SiteImport($db, new Settings($db), 0);
        (new \ReflectionProperty($import, 'ids'))->setValue($import, ['collections' => [$colPid => $colId]]);
        $insert = new \ReflectionMethod($import, 'insert');
        $keepNotes = new \ReflectionMethod($import, 'keepNotes');
        $state = SiteImport::newState('legacy.json');

        $okEmpty = $insert->invoke($import, 'collection_items', [
            'public_id' => Uuid::v4(),
            'collection_id' => $colPid,
            'name' => 'Empty Required Branch',
            'slug' => 'empty-required-branch',
            'data' => [
                'email' => '',
                'price' => '',
                'email_subject' => 'Legacy Betreff',
            ],
            'visible' => 1,
        ], 911);
        $keepNotes->invokeArgs($import, [&$state]);

        $this->assertTrue($okEmpty, 'SiteImport keeps existing item when required field was already empty');
        $emptyRow = $db->one('SELECT visible, data FROM {collection_items} WHERE collection_id = ? AND slug = ?', [$colId, 'empty-required-branch']);
        $this->assertIsArray($emptyRow);
        $this->assertSame(0, (int) $emptyRow['visible']);
        $this->assertSame('Legacy Betreff', json_decode((string) $emptyRow['data'], true)['email_subject'] ?? null);
        $this->assertSame(['Collection item “Empty Required Branch”: required field(s) empty (Email, Price) – imported as hidden.'], $state['errors']);

        // 2) WpImport: item whose required field was already empty in the WP XML is kept, hidden and reported
        $wpColId = $db->insert('collections', [
            'name' => 'Legacy Offices',
            'slug' => 'legacy-offices',
            'preset' => '',
            'detail' => 1,
            'fields' => json_encode([
                ['key' => 'email', 'label' => 'Email', 'type' => 'text', 'required' => true],
                ['key' => 'email_subject', 'label' => 'E-Mail-Betreff', 'type' => 'text'],
            ]),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $db->insert('import_map', ['source' => 'https://old.example', 'type' => 'collection', 'source_id' => 'legacy_office', 'local_id' => $wpColId]);

        $tmpXml = sys_get_temp_dir() . '/talea-wp-empty-req-' . bin2hex(random_bytes(4)) . '.xml';
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">'
            . '<channel><title>WP</title><link>https://old.example</link>'
            . '<item><title>Office Empty</title><link>https://old.example/legacy-offices/office-empty/</link><wp:post_id>601</wp:post_id><wp:post_type>legacy_office</wp:post_type><wp:status>publish</wp:status>'
            . '<wp:postmeta><wp:meta_key>email_subject</wp:meta_key><wp:meta_value><![CDATA[Ohne Mail]]></wp:meta_value></wp:postmeta>'
            . '</item>'
            . '</channel></rss>';
        file_put_contents($tmpXml, $xml);
        try {
            $wpState = WpImport::newState(basename($tmpXml));
            WpImport::analyze($wpState, 30, $tmpXml);
            $wpImport = new WpImport($db, new Settings($db), '', 0);
            $wpFile = new WpFile($tmpXml);
            (new \ReflectionProperty($wpImport, 'header'))->setValue($wpImport, $wpFile->header());
            (new \ReflectionProperty($wpImport, 'source'))->setValue($wpImport, 'https://old.example');
            $wpItem = new \ReflectionMethod($wpImport, 'collectionItem');
            foreach ($wpFile->items(0) as $p) {
                $wpItem->invokeArgs($wpImport, [$p, &$wpState]);
            }

            $officeEmptyRow = $db->one('SELECT visible, data FROM {collection_items} WHERE collection_id = ? AND name = ?', [$wpColId, 'Office Empty']);
            $this->assertIsArray($officeEmptyRow, 'WpImport keeps item when required field was already empty');
            $this->assertSame(0, (int) $officeEmptyRow['visible']);
            $this->assertSame('Ohne Mail', json_decode((string) $officeEmptyRow['data'], true)['email_subject'] ?? null);
            $this->assertSame(['Item “Office Empty”: required field(s) empty (Email) – imported as hidden.'], $wpState['errors']);
        } finally {
            @unlink($tmpXml);
        }
    }

    public function testSiteImportAndWpImportPreserveNonEmailFieldsTrimEmailsAndHideInvalidRequiredItems(): void
    {
        $db = $this->db();

        // 1) SiteImport: invalid required email -> imported hidden + reported; invalid optional email -> imported visible + reported; valid with whitespace -> trimmed; non-email fields -> kept
        $colPid = Uuid::v4();
        $colId = $db->insert('collections', [
            'public_id' => $colPid,
            'name' => 'Import Branches',
            'slug' => 'import-branches',
            'preset' => '',
            'detail' => 0,
            'fields' => json_encode([
                ['key' => 'email', 'label' => 'Email', 'type' => 'text', 'required' => true],
                ['key' => 'secondary_email', 'label' => 'Secondary email', 'type' => 'text'],
                ['key' => 'email_subject', 'label' => 'E-Mail-Betreff', 'type' => 'text'],
                ['key' => 'mail_note', 'label' => 'Mail note', 'type' => 'text'],
                ['key' => 'online_mailing', 'label' => 'Online mailing', 'type' => 'text'],
            ]),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $import = new SiteImport($db, new Settings($db), 0);
        (new \ReflectionProperty($import, 'ids'))->setValue($import, ['collections' => [$colPid => $colId]]);
        $insert = new \ReflectionMethod($import, 'insert');
        $keepNotes = new \ReflectionMethod($import, 'keepNotes');
        $state = SiteImport::newState('test.json');

        $okTrimmed = $insert->invoke($import, 'collection_items', [
            'public_id' => Uuid::v4(),
            'collection_id' => $colPid,
            'name' => 'Trimmed Branch',
            'slug' => 'trimmed-branch',
            'data' => [
                'email' => " info@example.de\n",
                'secondary_email' => ' max.muster+tag@example.de ',
                'email_subject' => 'Standardbetreff',
                'mail_note' => 'Freitext',
                'online_mailing' => 'Ja',
            ],
            'visible' => 1,
        ], 901);
        $this->assertTrue($okTrimmed);

        $badRequired = $insert->invoke($import, 'collection_items', [
            'public_id' => Uuid::v4(),
            'collection_id' => $colPid,
            'name' => 'Invalid Required Branch',
            'slug' => 'invalid-required-branch',
            'data' => [
                'email' => 'alice&bob@example.test',
                'email_subject' => 'Betreff bleibt erhalten',
            ],
            'visible' => 1,
        ], 903);
        $this->assertTrue($badRequired, 'SiteImport keeps item when required email field is invalid instead of dropping the whole row');

        $badOptional = $insert->invoke($import, 'collection_items', [
            'public_id' => Uuid::v4(),
            'collection_id' => $colPid,
            'name' => 'Invalid Optional Branch',
            'slug' => 'invalid-optional-branch',
            'data' => [
                'email' => 'valid@example.de',
                'secondary_email' => 'alice&bob@example.test',
            ],
            'visible' => 1,
        ], 904);
        $this->assertTrue($badOptional);
        $keepNotes->invokeArgs($import, [&$state]);

        $trimmedRow = json_decode((string) $db->value('SELECT data FROM {collection_items} WHERE collection_id = ? AND slug = ?', [$colId, 'trimmed-branch']), true);
        $this->assertSame('info@example.de', $trimmedRow['email'] ?? null);
        $this->assertSame('max.muster+tag@example.de', $trimmedRow['secondary_email'] ?? null);
        $this->assertSame('Standardbetreff', $trimmedRow['email_subject'] ?? null);
        $this->assertSame('Freitext', $trimmedRow['mail_note'] ?? null);
        $this->assertSame('Ja', $trimmedRow['online_mailing'] ?? null);

        $badReqRow = $db->one('SELECT visible, data FROM {collection_items} WHERE collection_id = ? AND slug = ?', [$colId, 'invalid-required-branch']);
        $this->assertIsArray($badReqRow, 'Item with invalid required email is preserved on SiteImport');
        $this->assertSame(0, (int) $badReqRow['visible'], 'Item with cleared required email is imported hidden');
        $badReqData = json_decode((string) $badReqRow['data'], true);
        $this->assertSame('', $badReqData['email'] ?? null);
        $this->assertSame('Betreff bleibt erhalten', $badReqData['email_subject'] ?? null);

        $badOptRow = $db->one('SELECT visible, data FROM {collection_items} WHERE collection_id = ? AND slug = ?', [$colId, 'invalid-optional-branch']);
        $this->assertIsArray($badOptRow);
        $this->assertSame(1, (int) $badOptRow['visible'], 'Item with cleared optional email keeps its visibility');
        $this->assertCount(2, $state['errors'], 'Cleared required and optional emails are both reported in SiteImport errors');
        $this->assertStringContainsString('Invalid Required Branch', $state['errors'][0]);
        $this->assertStringContainsString('Email', $state['errors'][0]);
        $this->assertStringContainsString('Invalid Optional Branch', $state['errors'][1]);
        $this->assertStringContainsString('Secondary email', $state['errors'][1]);

        // 2) WpImport: trims CDATA edge whitespace, preserves non-email meta fields, imports invalid required email hidden + renders notices in progress view
        $wpColId = $db->insert('collections', [
            'name' => 'Offices',
            'slug' => 'offices',
            'preset' => '',
            'detail' => 1,
            'fields' => json_encode([
                ['key' => 'email', 'label' => 'Email', 'type' => 'text', 'required' => true],
                ['key' => 'email_subject', 'label' => 'E-Mail-Betreff', 'type' => 'text'],
                ['key' => 'mail_note', 'label' => 'Mail note', 'type' => 'text'],
                ['key' => 'online_mailing', 'label' => 'Online mailing', 'type' => 'text'],
            ]),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        $db->insert('import_map', ['source' => 'https://old.example', 'type' => 'collection', 'source_id' => 'office', 'local_id' => $wpColId]);

        $tmpXml = sys_get_temp_dir() . '/talea-wp-email-' . bin2hex(random_bytes(4)) . '.xml';
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/">'
            . '<channel><title>WP</title><link>https://old.example</link>'
            . '<item><title>Office A</title><link>https://old.example/offices/office-a/</link><wp:post_id>501</wp:post_id><wp:post_type>office</wp:post_type><wp:status>publish</wp:status>'
            . '<wp:postmeta><wp:meta_key>email</wp:meta_key><wp:meta_value><![CDATA[ info@example.de' . "\n" . ']]></wp:meta_value></wp:postmeta>'
            . '<wp:postmeta><wp:meta_key>email_subject</wp:meta_key><wp:meta_value><![CDATA[Anfrage Betreff]]></wp:meta_value></wp:postmeta>'
            . '<wp:postmeta><wp:meta_key>mail_note</wp:meta_key><wp:meta_value><![CDATA[Nur werktags]]></wp:meta_value></wp:postmeta>'
            . '<wp:postmeta><wp:meta_key>online_mailing</wp:meta_key><wp:meta_value><![CDATA[Aktiv]]></wp:meta_value></wp:postmeta>'
            . '</item>'
            . '<item><title>Office B</title><link>https://old.example/offices/office-b/</link><wp:post_id>503</wp:post_id><wp:post_type>office</wp:post_type><wp:status>publish</wp:status>'
            . '<wp:postmeta><wp:meta_key>email</wp:meta_key><wp:meta_value><![CDATA[alice&bob@example.test]]></wp:meta_value></wp:postmeta>'
            . '<wp:postmeta><wp:meta_key>email_subject</wp:meta_key><wp:meta_value><![CDATA[Betreff B]]></wp:meta_value></wp:postmeta>'
            . '</item>'
            . '</channel></rss>';
        file_put_contents($tmpXml, $xml);
        try {
            $wpState = WpImport::newState(basename($tmpXml));
            WpImport::analyze($wpState, 30, $tmpXml);
            $wpImport = new WpImport($db, new Settings($db), '', 0);
            $wpFile = new WpFile($tmpXml);
            (new \ReflectionProperty($wpImport, 'header'))->setValue($wpImport, $wpFile->header());
            (new \ReflectionProperty($wpImport, 'source'))->setValue($wpImport, 'https://old.example');
            $wpItem = new \ReflectionMethod($wpImport, 'collectionItem');
            foreach ($wpFile->items(0) as $p) {
                $wpItem->invokeArgs($wpImport, [$p, &$wpState]);
            }

            $officeARow = $db->one('SELECT visible, data FROM {collection_items} WHERE collection_id = ? AND name = ?', [$wpColId, 'Office A']);
            $this->assertIsArray($officeARow);
            $this->assertSame(1, (int) $officeARow['visible']);
            $officeA = json_decode((string) $officeARow['data'], true);
            $this->assertSame('info@example.de', $officeA['email'] ?? null);
            $this->assertSame('Anfrage Betreff', $officeA['email_subject'] ?? null);
            $this->assertSame('Nur werktags', $officeA['mail_note'] ?? null);
            $this->assertSame('Aktiv', $officeA['online_mailing'] ?? null);

            $officeBRow = $db->one('SELECT visible, data FROM {collection_items} WHERE collection_id = ? AND name = ?', [$wpColId, 'Office B']);
            $this->assertIsArray($officeBRow, 'WpImport keeps item when required email field is invalid');
            $this->assertSame(0, (int) $officeBRow['visible'], 'WpImport imports item with cleared required email as hidden');
            $officeB = json_decode((string) $officeBRow['data'], true);
            $this->assertSame('', $officeB['email'] ?? null);
            $this->assertSame('Betreff B', $officeB['email_subject'] ?? null);
            $this->assertCount(1, $wpState['errors'] ?? [], 'WpImport reports only the cleared invalid email');
            $this->assertStringContainsString('Office B', $wpState['errors'][0]);
            $this->assertStringContainsString('Email', $wpState['errors'][0]);

            // WordPress import progress view renders $state['errors'] notices when done
            $wpState['phase'] = 'done';
            $appView = $this->makeApp();
            $transferModule = new \Talea\Admin\Modules\Transfer(new \Talea\Admin\Kernel($appView));
            $progressHtml = $appView->view->render('admin/transfer/progress', [
                'module' => $transferModule,
                'app' => $appView,
                'csrf' => '',
                'state' => $wpState,
                'error' => '',
                'canDownload' => false,
                'domain' => 'old.example',
            ]);
            $this->assertStringContainsString('Office B', $progressHtml, 'WordPress import progress view renders $state[errors] notices');
            $this->assertStringContainsString('Email', $progressHtml);
        } finally {
            @unlink($tmpXml);
        }
    }
}
