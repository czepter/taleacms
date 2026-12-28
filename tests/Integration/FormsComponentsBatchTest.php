<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Admin\Kernel as AdminKernel;
use Talea\Admin\Modules\Components as ComponentsModule;
use Talea\Admin\Modules\Forms as FormsModule;
use Talea\Builder\Build;
use Talea\Builder\Elements\Form;
use Talea\Builder\FormRecords;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Request;
use Talea\Front\Forms as SiteForms;
use Talea\Mcp\Tools as McpTools;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Batched placement and component-usage scans (FormRecords::allPlacements, adoptAll drafts handoff,
 * Forms::actionDetail single-record lookup, Forms::fillableCollections, MCP list_forms, and Components::allUsages).
 */
#[CoversClass(FormRecords::class)]
#[CoversClass(FormsModule::class)]
#[CoversClass(ComponentsModule::class)]
final class FormsComponentsBatchTest extends DatabaseTestCase
{
    /** @var array<string, mixed>|null */
    private ?array $adminRow = null;

    private function adminRow(): array
    {
        if ($this->adminRow !== null) {
            return $this->adminRow;
        }
        $db = $this->db();
        $id = $db->insert('users', [
            'username' => 'batch_admin',
            'password' => password_hash('secret', PASSWORD_DEFAULT),
            'name' => 'Batch Admin',
            'admin' => 2,
        ]);

        return $this->adminRow = (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    /** @param array<string, string> $get */
    private function app(array $get = []): App
    {
        $_SESSION = ['_csrf' => 'test-csrf-token'];
        $req = new Request($get, [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin.php', 'SCRIPT_NAME' => '/admin.php', 'HTTP_HOST' => 'localhost']);
        $app = new App(['db' => $this->dbConfig()], $req);
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        (new \ReflectionProperty(App::class, 'db'))->setValue($app, $this->db());
        $auth = $app->auth();
        (new \ReflectionProperty(Auth::class, 'user'))->setValue($auth, $this->adminRow());

        return $app;
    }

    protected function tearDown(): void
    {
        $this->adminRow = null;
        FormRecords::forget();
        (new \ReflectionProperty(\Talea\Core\Db::class, 'publicIds'))->setValue($this->db(), []);
        parent::tearDown();
    }

    public function testAllPlacementsMatchesSingleFormPlacementsAcrossAllSources(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');
        $forms = [];
        foreach (['Contact', 'Quote', 'Newsletter', 'Unused'] as $name) {
            $build = FormRecords::starterBuild('enquiry');
            $build['children'][0]['content']['name'] = $name;
            $fid = $db->insert('forms', ['name' => $name, 'build' => Build::toJson($build), 'created_at' => $now, 'updated_at' => $now]);
            $forms[$name] = $db->publicId('forms', $fid);
        }

        $embed = static fn (string $id, string $formPublicId, array $widths = []): array => [
            'id' => $id,
            'type' => 'form_embed',
            'tag' => 'div',
            'content' => ['form' => $formPublicId, 'thank_you_page' => '', 'button_text' => '', 'widths' => $widths],
        ];

        // Page with nested live embed + same id in draft (live wins) + draft-only embed for another form
        $db->insert('pages', [
            'title' => 'Landing',
            'slug' => 'landing',
            'description' => '',
            'text' => '',
            'build' => Build::toJson(['v' => 1, 'children' => [
                ['id' => 'sec1', 'type' => 'section', 'children' => [
                    ['id' => 'con1', 'type' => 'container', 'children' => [$embed('fe1', $forms['Contact'], ['kab12' => 3])]],
                ]],
            ]]),
            'build_draft' => Build::toJson(['v' => 1, 'children' => [
                $embed('fe1', $forms['Contact'], ['kab12' => 4]),
                $embed('fe2', $forms['Quote']),
            ]]),
        ]);
        // Trashed page must be ignored
        $db->insert('pages', [
            'title' => 'Deleted',
            'slug' => 'deleted',
            'description' => '',
            'text' => '',
            'deleted_at' => $now,
            'build' => Build::toJson(['v' => 1, 'children' => [$embed('fe9', $forms['Unused'])]]),
        ]);
        // Site part
        $db->insert('site_parts', [
            'type' => 'footer',
            'language' => '',
            'variant' => '',
            'name' => '',
            'build' => Build::toJson(['v' => 1, 'children' => [$embed('ft1', $forms['Contact'])]]),
        ]);
        // Pop-up
        $db->insert('popups', [
            'name' => 'Exit',
            'slug' => 'exit',
            'type' => 'modal',
            'trigger_type' => 'exit',
            'rules' => '{}',
            'build' => Build::toJson(['v' => 1, 'children' => [$embed('pu1', $forms['Quote'])]]),
            'updated_at' => $now,
        ]);
        // Collection + translated collection template
        $colId = $db->insert('collections', [
            'name' => 'Courses',
            'slug' => 'courses',
            'fields' => '[]',
            'build' => Build::toJson(['v' => 1, 'children' => [$embed('cl1', $forms['Newsletter'])]]),
            'updated_at' => $now,
        ]);
        $db->insert('collection_templates', [
            'collection_id' => $colId,
            'language' => 'de',
            'build_draft' => Build::toJson(['v' => 1, 'children' => [$embed('cl2', $forms['Newsletter'])]]),
        ]);
        // Component
        $db->insert('components', [
            'name' => 'CTA Box',
            'properties' => '[]',
            'build' => Build::toJson(['v' => 1, 'children' => [$embed('cm1', $forms['Contact'])]]),
            'updated_at' => $now,
        ]);

        $app = $this->app();
        $db->queryCount = 0;
        $all = FormRecords::allPlacements($app);
        $this->assertSame(6, $db->queryCount, 'allPlacements scans the 6 build tables once regardless of form count');

        foreach ($forms as $name => $publicId) {
            $expected = FormRecords::placements($app, $publicId);
            $this->assertSame($expected, $all[$publicId] ?? [], "allPlacements matches placements() for form $name");
        }
        $this->assertSame([], $all[$forms['Unused']] ?? [], 'unused form (only on trashed page) has no placements');
        $this->assertSame('live', $all[$forms['Contact']][0]['state'], 'published placement wins over draft with same element id');
        $this->assertSame(['kab12' => 3], $all[$forms['Contact']][0]['widths'], 'live widths are kept');
        $this->assertSame('draft', $all[$forms['Quote']][0]['state'], 'draft-only placement reports draft state');
    }

    public function testAdoptAllReturnsRemainingDraftInlineForms(): void
    {
        $db = $this->db();
        $inlineForm = static fn (string $id, string $name): array => [
            'id' => $id,
            'type' => Form::TYPE,
            'tag' => 'form',
            'content' => ['name' => $name, 'fields' => [['label' => 'Email', 'type' => 'email', 'required' => true]]],
        ];

        // Page 1: published inline form only -> adopted completely, nothing left in drafts
        $db->insert('pages', [
            'title' => 'Published Only',
            'slug' => 'published-only',
            'description' => '',
            'text' => '',
            'build' => Build::toJson(['v' => 1, 'children' => [$inlineForm('f101', 'Published Form')]]),
        ]);
        // Page 2: published inline form + same id & a new draft-only inline form in draft
        $db->insert('pages', [
            'title' => 'Mixed Draft',
            'slug' => 'mixed-draft',
            'description' => '',
            'text' => '',
            'build' => Build::toJson(['v' => 1, 'children' => [$inlineForm('f201', 'Live Form')]]),
            'build_draft' => Build::toJson(['v' => 1, 'children' => [$inlineForm('f201', 'Live Form Edited'), $inlineForm('f202', 'New Draft Form')]]),
        ]);
        // Page 3: draft-only inline form
        $db->insert('pages', [
            'title' => 'Draft Only',
            'slug' => 'draft-only',
            'description' => '',
            'text' => '',
            'build_draft' => Build::toJson(['v' => 1, 'children' => [$inlineForm('f301', 'Draft Only Form')]]),
        ]);

        $drafts = [];
        $changed = FormRecords::adoptAll($this->app(), $drafts);

        $this->assertSame(2, $changed, 'two pages with published inline forms were adopted');
        $remainingIds = [];
        foreach ($drafts as $place) {
            foreach (SiteForms::elements($db, Build::fromJson($place['build_draft']), Form::TYPE, false) as $el) {
                $remainingIds[] = $el['id'];
            }
        }
        $this->assertSame(['f301', 'f202'], $remainingIds, 'adoptAll returns only builds still carrying un-adopted draft forms (ordered by page title)');
    }

    public function testComponentsAllUsagesMatchesSingleUsagesIncludingIdPrefixAndTextFalseMatch(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');

        // Insert 10 components so we always have two IDs where one is a string prefix of the other (e.g. 1 and 10)
        $compIds = [];
        for ($i = 1; $i <= 10; $i++) {
            $compIds[$i] = $db->insert('components', [
                'name' => "Comp $i",
                'properties' => '[]',
                'build' => Build::toJson(['v' => 1, 'children' => [['id' => 'h' . $i, 'type' => 'heading', 'content' => ['text' => "Heading $i"]]]]),
                'updated_at' => $now,
            ]);
        }
        $idSmall = $compIds[1];
        $idPrefixCollision = null;
        foreach ($compIds as $cid) {
            if ($cid !== $idSmall && str_starts_with((string) $cid, (string) $idSmall)) {
                $idPrefixCollision = $cid;
                break;
            }
        }
        // Guarantee a prefix-colliding ID even if auto-increment started > 1
        if ($idPrefixCollision === null) {
            $target = (int) ((string) $idSmall . '0');
            $db->insert('components', [
                'component_id' => $target,
                'name' => 'Comp Prefix',
                'properties' => '[]',
                'build' => Build::toJson(['v' => 1, 'children' => []]),
                'updated_at' => $now,
            ]);
            $compIds[] = $target;
            $idPrefixCollision = $target;
        }
        $idOther = $compIds[2];
        $idUnused = $compIds[3];

        $use = static fn (string $elId, int $cid): array => ['id' => $elId, 'type' => 'component', 'content' => ['component' => (string) $cid, 'values' => []]];

        // Page referencing ONLY $idPrefixCollision (e.g. 10) plus a text element literally containing "component":"1"
        $db->insert('pages', [
            'title' => 'Prefix Trap',
            'slug' => 'prefix-trap',
            'description' => '',
            'text' => '',
            'build' => Build::toJson(['v' => 1, 'children' => [
                ['id' => 's1', 'type' => 'section', 'children' => [$use('u10', $idPrefixCollision)]],
                ['id' => 't1', 'type' => 'text', 'content' => ['html' => '<p>Example JSON: {"type":"component","content":{"component":"' . $idSmall . '"}}</p>']],
            ]]),
        ]);
        // Page using $idSmall twice in build AND once in draft -> must appear ONCE
        $db->insert('pages', [
            'title' => 'Home',
            'slug' => 'home',
            'description' => '',
            'text' => '',
            'build' => Build::toJson(['v' => 1, 'children' => [$use('u1a', $idSmall), $use('u1b', $idSmall)]]),
            'build_draft' => Build::toJson(['v' => 1, 'children' => [$use('u1c', $idSmall), $use('u2a', $idOther)]]),
        ]);
        // Trashed page using $idSmall
        $db->insert('pages', [
            'title' => 'Old Page',
            'slug' => 'old-page',
            'description' => '',
            'text' => '',
            'deleted_at' => $now,
            'build' => Build::toJson(['v' => 1, 'children' => [$use('ut1', $idSmall)]]),
        ]);
        // Site part using $idSmall
        $db->insert('site_parts', [
            'type' => 'header',
            'language' => 'de',
            'variant' => 'landing',
            'name' => 'Landing',
            'build' => Build::toJson(['v' => 1, 'children' => [$use('sp1', $idSmall)]]),
        ]);
        // Collection using $idOther
        $db->insert('collections', [
            'name' => 'Services',
            'slug' => 'services',
            'fields' => '[]',
            'build' => Build::toJson(['v' => 1, 'children' => [$use('co1', $idOther)]]),
            'updated_at' => $now,
        ]);
        // Component self-reference (must NOT count) + reference to $idOther (MUST count)
        $db->update('components', [
            'build' => Build::toJson(['v' => 1, 'children' => [$use('self1', $idSmall), $use('nested1', $idOther)]]),
        ], ['component_id' => $idSmall]);

        $module = new ComponentsModule(new AdminKernel($this->app(['module' => 'components'])));
        $allUsagesMethod = new \ReflectionMethod($module, 'allUsages');
        $singleUsagesMethod = new \ReflectionMethod($module, 'usages');

        $db->queryCount = 0;
        $batched = $allUsagesMethod->invoke($module);
        $this->assertSame(4, $db->queryCount, 'allUsages runs exactly 4 queries across pages, site_parts, collections, components');

        foreach ($compIds as $cid) {
            $single = $singleUsagesMethod->invoke($module, $cid);
            $this->assertSame($single, $batched[$cid] ?? [], "batched allUsages matches single usages() for component $cid");
        }

        $this->assertNotContains('page “Prefix Trap”', $batched[$idSmall] ?? [], 'component id 1 does not match component id 10 or JSON inside text');
        $this->assertSame(['page “Prefix Trap”'], $batched[$idPrefixCollision] ?? [], 'component id 10 matches only Prefix Trap');
        $this->assertSame(1, count(array_filter($batched[$idSmall] ?? [], static fn (string $l): bool => $l === 'page “Home”')), 'duplicate uses on one page count once');
        $this->assertNotContains('component “Comp 1”', $batched[$idSmall] ?? [], 'self-reference does not count');
        $this->assertContains('component “Comp 1”', $batched[$idOther] ?? [], 'reference from another component counts');
        $this->assertSame([], $batched[$idUnused] ?? [], 'unused component has empty list');
    }

    public function testBoundedQueryCountsForFormsMcpAndComponents(): void
    {
        $db = $this->db();
        $now = date('Y-m-d H:i:s');

        $formIds = [];
        $formPublicIds = [];
        for ($i = 1; $i <= 12; $i++) {
            $build = FormRecords::starterBuild('enquiry');
            $build['children'][0]['content']['name'] = "Form $i";
            $json = Build::toJson($build);
            $fid = $db->insert('forms', ['name' => "Form $i", 'build' => $json, 'created_at' => $now, 'updated_at' => $now]);
            $formIds[] = $fid;
            $formPublicIds[] = $db->publicId('forms', $fid);
        }

        $compIds = [];
        for ($i = 1; $i <= 20; $i++) {
            $compIds[] = $db->insert('components', [
                'name' => "Block $i",
                'properties' => '[{"key":"title","label":"Title","type":"text","default":""}]',
                'build' => Build::toJson(['v' => 1, 'children' => [['id' => 'b' . $i, 'type' => 'heading', 'content' => ['text' => "Block $i"]]]]),
                'build_draft' => $i % 4 === 0 ? Build::toJson(['v' => 1, 'children' => []]) : null,
                'updated_at' => $now,
            ]);
        }

        $firstPageId = 0;
        for ($i = 1; $i <= 15; $i++) {
            $children = [];
            if ($i <= 12) {
                $children[] = ['id' => 'fe' . $i, 'type' => 'form_embed', 'content' => ['form' => $formPublicIds[$i - 1], 'thank_you_page' => '', 'button_text' => '', 'widths' => []]];
            }
            $children[] = ['id' => 'cu' . $i, 'type' => 'component', 'content' => ['component' => (string) $compIds[$i - 1], 'values' => []]];
            $pid = $db->insert('pages', ['title' => "Page $i", 'slug' => "page-$i", 'description' => '', 'text' => '', 'build' => Build::toJson(['v' => 1, 'children' => $children])]);
            if ($i === 1) {
                $firstPageId = $pid;
            }
        }

        for ($i = 1; $i <= 6; $i++) {
            $db->insert('collections', [
                'name' => "Collection $i",
                'slug' => "collection-$i",
                'fields' => json_encode([['key' => 'title', 'label' => 'Title', 'type' => 'text']]),
                'updated_at' => $now,
            ]);
        }

        $db->insert('enquiries', [
            'created_at' => $now,
            'form' => 'Form 1',
            'form_id' => $formIds[0],
            'source' => 'page:' . $firstPageId,
            'element' => 'fe1',
            'email' => 'alice@example.test',
            'data' => '[["Your name","Alice"]]',
            'status' => 0,
        ]);

        // 1. Forms::forms() must be O(1) queries, not 6*(F+2)
        $formsModule = new FormsModule(new AdminKernel($this->app(['module' => 'forms'])));
        $formsMethod = new \ReflectionMethod($formsModule, 'forms');
        FormRecords::forget();
        $db->queryCount = 0;
        $listedForms = $formsMethod->invoke($formsModule);
        $this->assertCount(12, $listedForms);
        $this->assertLessThanOrEqual(18, $db->queryCount, 'Forms::forms() runs bounded queries regardless of form count');

        // 2. Forms::actionDetail() by ?id= must load only that form + its placements
        $detailModule = new FormsModule(new AdminKernel($this->app(['module' => 'forms', 'action' => 'detail', 'id' => $formPublicIds[0]])));
        FormRecords::forget();
        $db->queryCount = 0;
        $detailResponse = $detailModule->handle('detail');
        $this->assertSame(200, $detailResponse->status);
        $this->assertStringContainsString('Alice', $detailResponse->body);
        $this->assertLessThanOrEqual(30, $db->queryCount, 'Forms::actionDetail(?id=) does not scan all forms');

        // 3. Forms::actionDetail() legacy ?source=...&element=... fallback still resolves the record
        $legacySource = 'page:' . $db->publicId('pages', $firstPageId);
        $legacyModule = new FormsModule(new AdminKernel($this->app(['module' => 'forms', 'action' => 'detail', 'source' => $legacySource, 'element' => 'fe1'])));
        $legacyResponse = $legacyModule->handle('detail');
        $this->assertSame(200, $legacyResponse->status);
        $this->assertStringContainsString('Alice', $legacyResponse->body);

        // 4. Forms::fillableCollections() must not re-query each collection by id
        $fillableMethod = new \ReflectionMethod($formsModule, 'fillableCollections');
        $db->queryCount = 0;
        $fillable = $fillableMethod->invoke($formsModule);
        $this->assertCount(6, $fillable);
        $this->assertLessThanOrEqual(2, $db->queryCount, 'fillableCollections() reads Collections::all() without per-collection byId() queries');

        // 5. MCP list_forms must be O(1) queries (2 + 6 = 8), not 2 + 6*F
        $tools = new McpTools($this->app());
        $listFormsMethod = new \ReflectionMethod($tools, 'toolListForms');
        FormRecords::forget();
        $db->queryCount = 0;
        $mcpForms = $listFormsMethod->invoke($tools, 'list_forms', []);
        $this->assertCount(12, $mcpForms);
        $this->assertSame(['Page 1'], $mcpForms[0]['placed_on']);
        $this->assertSame(1, $mcpForms[0]['answers']);
        $this->assertSame(8, $db->queryCount, 'MCP list_forms executes 8 queries total for 12 forms');

        // 6. Components::actionList() must be O(1) queries (1 metadata + 4 usage scans + chrome), not 1 + 4*C
        $compModule = new ComponentsModule(new AdminKernel($this->app(['module' => 'components'])));
        $db->queryCount = 0;
        $compResponse = $compModule->handle('list');
        $this->assertSame(200, $compResponse->status);
        $this->assertStringContainsString('Block 1', $compResponse->body);
        $this->assertStringContainsString('1×', $compResponse->body);
        $this->assertLessThanOrEqual(15, $db->queryCount, 'Components::actionList() runs bounded queries regardless of component count');
    }
}
