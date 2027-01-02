<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Talea\Admin\Kernel;
use Talea\Admin\Modules\Pages;
use Talea\Admin\PageGaps;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Language;
use Talea\Core\Request;
use Talea\Core\Response;
use Talea\Core\Settings;
use Talea\Front\Cache;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Integration tests for the redesigned Pages screen and right-hand panel (TALEA-205):
 * - Single write path via Pages::actionSettingsSave() + persist()
 * - Optimistic locking via expected_updated_at (HTTP 409 Conflict instead of silent overwrite)
 * - JSON responses (200, 403, 404, 409, 422)
 * - Read-only view for users without publish permission on published pages
 * - Gaps filter, empty state ("All pages are filled in"), and no middle-dot separators
 */
#[Group('integration')]
#[CoversClass(Pages::class)]
#[CoversClass(PageGaps::class)]
final class PagesPanelTest extends DatabaseTestCase
{
    private const string SITE = 'pages_panel_int_';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::useSite(self::SITE);
        Cache::clear();
        Language::set('en', 'admin-');
        Language::setAdminRegister('informal');
    }

    protected function tearDown(): void
    {
        Cache::clear();
        @rmdir(Cache::folder());
        Cache::useSite(null);
        Language::set('en');
        Language::setAdminRegister('');
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function createUser(string $username, int $role): array
    {
        $id = $this->db()->insert('users', [
            'username' => $username,
            'name' => ucfirst($username),
            'email' => $username . '@example.test',
            'password' => password_hash('secret123', PASSWORD_DEFAULT),
            'admin' => $role,
        ]);
        if ($role === Auth::AUTHOR) {
            $this->db()->insert('user_permissions', ['user_id' => $id, 'module' => 'pages']);
        }

        return (array) $this->db()->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $user
     * @param array<string, string> $serverExtra
     */
    private function dispatch(string $action, array $query, array $post, array $user, array $serverExtra = []): Response
    {
        $method = $post !== [] ? 'POST' : 'GET';
        $server = $serverExtra + [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => '/admin.php?' . http_build_query($query),
            'HTTP_HOST' => 'example.test',
            'SCRIPT_NAME' => '/admin.php',
        ];
        $app = new App(['db' => $this->dbConfig()], new Request($query, $post, $server));
        $app->request->setOrigin('https://example.test');
        (new \ReflectionProperty($app, 'db'))->setValue($app, $this->db());
        (new \ReflectionProperty($app->session, 'started'))->setValue($app->session, true);
        $_SESSION['_csrf'] = 'test-csrf-token';
        (new \ReflectionProperty($app->auth(), 'user'))->setValue($app->auth(), $user);

        return (new Pages(new Kernel($app)))->handle($action);
    }

    public function testSettingsSaveJsonUpdatesMetadataPreservesContentAndEnforces409Conflict(): void
    {
        $db = $this->db();
        $admin = $this->createUser('panel_admin', Auth::ADMIN);
        (new Settings($db))->set('site_name', 'Studio Nordlicht');

        $buildJson = (string) json_encode([
            'v' => 1,
            'children' => [[
                'id' => 'sec1',
                'type' => 'section',
                'children' => [['id' => 'h1', 'type' => 'heading', 'content' => ['text' => 'Services']]],
            ]],
        ]);
        $pageId = $db->insert('pages', [
            'title' => 'Services',
            'slug' => 'services',
            'language' => '',
            'description' => '',
            'focus_keywords' => '',
            'seo_title' => '',
            'text' => '<h1>Services</h1>',
            'build' => $buildJson,
            'visible' => 1,
            'in_menu' => 1,
            'updated_at' => '2026-12-30 10:00:00',
        ]);
        $publicId = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$pageId]);

        // 1. Panel GET returns structured metadata, gaps, and no build JSON
        $panelResp = $this->dispatch('panel', ['module' => 'pages', 'action' => 'panel', 'id' => $publicId], [], $admin, ['HTTP_ACCEPT' => 'application/json']);
        $this->assertSame(200, $panelResp->status);
        $panelData = json_decode($panelResp->body, true);
        $this->assertTrue($panelData['ok']);
        $this->assertSame('2026-12-30 10:00:00', $panelData['page']['updated_at']);
        $this->assertSame(['description', 'focus_keyword'], array_column($panelData['page']['gaps'], 'key'));
        $this->assertArrayNotHasKey('build', $panelData['page']);
        $this->assertArrayNotHasKey('build_draft', $panelData['page']);
        $this->assertArrayNotHasKey('text', $panelData['page']);

        // 2. Saving via settings_save with matching expected_updated_at succeeds (200 JSON)
        $saveResp = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            [
                '_csrf' => 'test-csrf-token',
                'id' => $publicId,
                'tab' => 'panel',
                'expected_updated_at' => '2026-12-30 10:00:00',
                'title' => 'Our Services',
                'description' => 'Authentic wedding photography in Jena.',
                'focus_keywords' => 'wedding photographer Jena',
                // Extra disallowed fields must be ignored by SETTINGS_TABS['panel']
                'slug' => 'hacked-slug',
                'visible' => '0',
                'build' => '{"v":1,"children":[]}',
            ],
            $admin,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(200, $saveResp->status);
        $saved = json_decode($saveResp->body, true);
        $this->assertTrue($saved['ok']);
        $this->assertSame([], $saved['page']['gaps']);
        $this->assertNotSame('2026-12-30 10:00:00', $saved['page']['updated_at']);

        // Verify persisted row kept slug, visibility, build and text untouched
        $row = (array) $db->one('SELECT * FROM {pages} WHERE page_id = ?', [$pageId]);
        $this->assertSame('Our Services', $row['title']);
        $this->assertSame('Authentic wedding photography in Jena.', $row['description']);
        $this->assertSame('wedding photographer Jena', $row['focus_keywords']);
        $this->assertSame('services', $row['slug']);
        $this->assertSame(1, (int) $row['visible']);
        $this->assertSame($buildJson, $row['build']);
        $this->assertSame('<h1>Services</h1>', $row['text']);

        // 3. Stale expected_updated_at returns 409 Conflict and does NOT overwrite the page
        $conflictResp = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            [
                '_csrf' => 'test-csrf-token',
                'id' => $publicId,
                'tab' => 'panel',
                'expected_updated_at' => '2026-12-30 10:00:00',
                'title' => 'Stale Overwrite Attempt',
                'description' => 'Old tab content',
                'focus_keywords' => 'stale',
            ],
            $admin,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(409, $conflictResp->status);
        $conflict = json_decode($conflictResp->body, true);
        $this->assertFalse($conflict['ok']);
        $this->assertTrue($conflict['conflict']);
        $this->assertSame($row['updated_at'], $conflict['updated_at']);
        $this->assertSame('Our Services', (string) $db->value('SELECT title FROM {pages} WHERE page_id = ?', [$pageId]));

        // 4. Same-second sequential save advances updated_at so stale timestamp still triggers 409
        $firstFresh = (string) $saved['page']['updated_at'];
        $secondSave = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            [
                '_csrf' => 'test-csrf-token',
                'id' => $publicId,
                'tab' => 'panel',
                'expected_updated_at' => $firstFresh,
                'title' => 'Updated Twice',
                'description' => 'Updated description.',
                'focus_keywords' => 'wedding photographer Jena',
            ],
            $admin,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(200, $secondSave->status);
        $secondUpdated = (string) json_decode($secondSave->body, true)['page']['updated_at'];
        $this->assertNotSame($firstFresh, $secondUpdated);

        $subSecondConflict = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            [
                '_csrf' => 'test-csrf-token',
                'id' => $publicId,
                'tab' => 'panel',
                'expected_updated_at' => $firstFresh,
                'title' => 'Lost Race',
                'description' => 'Should fail 409',
                'focus_keywords' => 'lost',
            ],
            $admin,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(409, $subSecondConflict->status);

        // 5. Validation error (empty title) returns 422 JSON and preserves DB
        $invalidResp = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            [
                '_csrf' => 'test-csrf-token',
                'id' => $publicId,
                'tab' => 'panel',
                'expected_updated_at' => $secondUpdated,
                'title' => '   ',
                'description' => 'Valid description',
                'focus_keywords' => 'keyword',
            ],
            $admin,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(422, $invalidResp->status);
        $invalid = json_decode($invalidResp->body, true);
        $this->assertFalse($invalid['ok']);
        $this->assertArrayHasKey('title', $invalid['errors']);
    }

    public function testReadOnlyAuthorCannotSavePublishedPageButCanSaveHiddenPage(): void
    {
        $db = $this->db();
        $author = $this->createUser('panel_author', Auth::AUTHOR);

        $pubId = $db->insert('pages', ['title' => 'Live Page', 'slug' => 'live-page', 'text' => '', 'visible' => 1, 'updated_at' => '2026-12-30 09:00:00']);
        $hidId = $db->insert('pages', ['title' => 'Draft Page', 'slug' => 'draft-page', 'text' => '', 'visible' => 0, 'updated_at' => null]);
        $pubPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$pubId]);
        $hidPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$hidId]);

        // Published page opens read-only in server-rendered panel: readonly inputs, only Close button, no Save button
        $viewResp = $this->dispatch('list', ['module' => 'pages', 'panel' => $pubPublic], [], $author);
        $this->assertSame(200, $viewResp->status);
        $this->assertStringContainsString('View only', $viewResp->body);
        $this->assertStringContainsString('readonly aria-readonly="true"', $viewResp->body);
        $this->assertStringNotContainsString('data-panel-save', $viewResp->body);
        $this->assertStringContainsString('data-side-panel-close', $viewResp->body);

        // Author POST to published page returns 403 JSON
        $refused = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            [
                '_csrf' => 'test-csrf-token',
                'id' => $pubPublic,
                'tab' => 'panel',
                'expected_updated_at' => '2026-12-30 09:00:00',
                'title' => 'Unauthorized',
                'description' => 'Nope',
                'focus_keywords' => 'nope',
            ],
            $author,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(403, $refused->status);
        $this->assertSame('Live Page', (string) $db->value('SELECT title FROM {pages} WHERE page_id = ?', [$pubId]));

        // Author POST to hidden page with NULL updated_at (expected_updated_at = '') succeeds
        $allowed = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            [
                '_csrf' => 'test-csrf-token',
                'id' => $hidPublic,
                'tab' => 'panel',
                'expected_updated_at' => '',
                'title' => 'Draft Page Updated',
                'description' => 'Hidden page description.',
                'focus_keywords' => 'draft keyword',
            ],
            $author,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(200, $allowed->status);
        $this->assertSame('Draft Page Updated', (string) $db->value('SELECT title FROM {pages} WHERE page_id = ?', [$hidId]));
    }

    public function testGapsTabListsOnlyPagesWithGapsShowsEmptyStateAndAvoidsMiddleDot(): void
    {
        $db = $this->db();
        $admin = $this->createUser('gaps_admin', Auth::ADMIN);

        $completeId = $db->insert('pages', [
            'title' => 'About',
            'slug' => 'about',
            'description' => 'Who we are.',
            'focus_keywords' => 'about studio',
            'text' => '<p>Real content</p>',
            'visible' => 1,
        ]);
        $gapId = $db->insert('pages', [
            'title' => 'Privacy',
            'slug' => 'privacy',
            'description' => 'Privacy details.',
            'focus_keywords' => 'privacy',
            'text' => '<p>Contact [Company name]</p>',
            'visible' => 0,
        ]);

        // With gaps tab lists Privacy (placeholders), omits About (complete)
        $gapsResp = $this->dispatch('list', ['module' => 'pages', 'status' => 'gaps'], [], $admin);
        $this->assertSame(200, $gapsResp->status);
        $this->assertStringContainsString('Privacy', $gapsResp->body);
        $this->assertStringContainsString('Placeholders in square brackets', $gapsResp->body);
        $this->assertStringNotContainsString('data-page-title="About"', $gapsResp->body);
        // No middle-dot separator inside the Pages screen content
        $screenPos = strpos($gapsResp->body, '<div class="pages-screen">');
        $footerPos = strpos($gapsResp->body, '<footer class="version">');
        $this->assertIsInt($screenPos);
        $this->assertIsInt($footerPos);
        $screenHtml = substr($gapsResp->body, $screenPos, $footerPos - $screenPos);
        $this->assertStringNotContainsString('·', $screenHtml);

        // Fix the placeholder so zero pages have gaps -> empty state on status=gaps
        $db->update('pages', ['text' => '<p>Contact Studio Nordlicht</p>'], ['page_id' => $gapId]);
        $this->assertGreaterThan(0, $completeId);

        $emptyResp = $this->dispatch('list', ['module' => 'pages', 'status' => 'gaps'], [], $admin);
        $this->assertSame(200, $emptyResp->status);
        $this->assertStringContainsString('All pages are filled in', $emptyResp->body);
        $this->assertStringContainsString('View all pages', $emptyResp->body);
    }

    public function testListDetectsPlaceholdersInBuilderDraftsAndMatchesPanel(): void
    {
        $db = $this->db();
        $admin = $this->createUser('draft_gaps_admin', Auth::ADMIN);

        // 1. Unpublished builder page with placeholder in build_draft and empty text (as created by onboarding / AI)
        $draftWithPlaceholder = (string) json_encode([
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'classes' => ['hero'],
                'children' => [[
                    'id' => 't1',
                    'type' => 'text',
                    'content' => ['html' => '<p>Visit us during [opening hours].</p>'],
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $draftGapId = $db->insert('pages', [
            'title' => 'Opening Hours',
            'slug' => 'opening-hours',
            'description' => 'When our studio is open.',
            'focus_keywords' => 'studio opening hours',
            'text' => '',
            'build' => null,
            'build_draft' => $draftWithPlaceholder,
            'visible' => 0,
        ]);
        $draftGapPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$draftGapId]);

        // 2. Unpublished builder page with JSON arrays (children, classes) but NO square-bracket placeholders
        $cleanDraft = (string) json_encode([
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'classes' => ['hero', 'wide'],
                'children' => [[
                    'id' => 't1',
                    'type' => 'text',
                    'content' => ['html' => '<p>Open Monday to Friday, 9:00 to 18:00.</p>'],
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cleanDraftId = $db->insert('pages', [
            'title' => 'Clean Draft',
            'slug' => 'clean-draft',
            'description' => 'Complete unpublished draft.',
            'focus_keywords' => 'clean draft',
            'text' => '',
            'build' => null,
            'build_draft' => $cleanDraft,
            'visible' => 0,
        ]);
        $cleanDraftPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$cleanDraftId]);

        // 3. Published builder page whose published build/text had a placeholder, removed in build_draft
        $publishedWithPlaceholder = (string) json_encode([
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'children' => [[
                    'id' => 't1',
                    'type' => 'text',
                    'content' => ['html' => '<p>Call [phone number].</p>'],
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resolvedInDraftId = $db->insert('pages', [
            'title' => 'Updated Contact',
            'slug' => 'updated-contact',
            'description' => 'How to reach us.',
            'focus_keywords' => 'contact studio',
            'text' => '<p>Call [phone number].</p>',
            'build' => $publishedWithPlaceholder,
            'build_draft' => $cleanDraft,
            'visible' => 1,
        ]);
        $resolvedInDraftPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$resolvedInDraftId]);

        // Panel reports placeholders ONLY for Opening Hours
        $panelGap = json_decode($this->dispatch('panel', ['module' => 'pages', 'action' => 'panel', 'id' => $draftGapPublic], [], $admin, ['HTTP_ACCEPT' => 'application/json'])->body, true);
        $panelClean = json_decode($this->dispatch('panel', ['module' => 'pages', 'action' => 'panel', 'id' => $cleanDraftPublic], [], $admin, ['HTTP_ACCEPT' => 'application/json'])->body, true);
        $panelResolved = json_decode($this->dispatch('panel', ['module' => 'pages', 'action' => 'panel', 'id' => $resolvedInDraftPublic], [], $admin, ['HTTP_ACCEPT' => 'application/json'])->body, true);
        $this->assertSame(['placeholders'], array_column($panelGap['page']['gaps'], 'key'));
        $this->assertSame([], $panelClean['page']['gaps']);
        $this->assertSame([], $panelResolved['page']['gaps']);

        // List "With gaps" must match the panel: include Opening Hours, omit Clean Draft and Updated Contact
        $gapsResp = $this->dispatch('list', ['module' => 'pages', 'status' => 'gaps'], [], $admin);
        $this->assertSame(200, $gapsResp->status);
        $this->assertStringContainsString('data-page-title="Opening Hours"', $gapsResp->body);
        $this->assertStringContainsString('Placeholders in square brackets', $gapsResp->body);
        $this->assertStringNotContainsString('data-page-title="Clean Draft"', $gapsResp->body);
        $this->assertStringNotContainsString('data-page-title="Updated Contact"', $gapsResp->body);

        // Full list row attributes also match the panel
        $allResp = $this->dispatch('list', ['module' => 'pages'], [], $admin);
        $this->assertSame(200, $allResp->status);
        $this->assertStringContainsString('data-page-title="Opening Hours" data-page-has-gaps="1"', $allResp->body);
        $this->assertStringContainsString('data-page-title="Clean Draft" data-page-has-gaps="0"', $allResp->body);
        $this->assertStringContainsString('data-page-title="Updated Contact" data-page-has-gaps="0"', $allResp->body);
    }

    public function testListIgnoresJsonBooleanAndNullArraysInBuilderDrafts(): void
    {
        $db = $this->db();
        $admin = $this->createUser('json_prim_admin', Auth::ADMIN);

        $draftWithJsonArrays = (string) json_encode([
            'v' => 1,
            'children' => [[
                'id' => 's1',
                'type' => 'section',
                'flags' => [true, false],
                'nullable' => [null],
                'children' => [[
                    'id' => 't1',
                    'type' => 'text',
                    'content' => ['html' => '<p>Complete page content without placeholders.</p>'],
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $pageId = $db->insert('pages', [
            'title' => 'Boolean Array Draft',
            'slug' => 'boolean-array-draft',
            'description' => 'Complete description.',
            'focus_keywords' => 'complete keyword',
            'text' => '',
            'build' => null,
            'build_draft' => $draftWithJsonArrays,
            'visible' => 0,
        ]);
        $publicId = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$pageId]);

        $panel = json_decode($this->dispatch('panel', ['module' => 'pages', 'action' => 'panel', 'id' => $publicId], [], $admin, ['HTTP_ACCEPT' => 'application/json'])->body, true);
        $this->assertSame([], $panel['page']['gaps']);

        $allResp = $this->dispatch('list', ['module' => 'pages'], [], $admin);
        $this->assertSame(200, $allResp->status);
        $this->assertStringContainsString('data-page-title="Boolean Array Draft" data-page-has-gaps="0"', $allResp->body);

        $gapsResp = $this->dispatch('list', ['module' => 'pages', 'status' => 'gaps'], [], $admin);
        $this->assertSame(200, $gapsResp->status);
        $this->assertStringNotContainsString('data-page-title="Boolean Array Draft"', $gapsResp->body);
    }

    public function testUnknownPageIdReturns404Json(): void
    {
        $admin = $this->createUser('notfound_admin', Auth::ADMIN);

        $panelResp = $this->dispatch('panel', ['module' => 'pages', 'action' => 'panel', 'id' => '00000000-0000-4000-8000-000000000000'], [], $admin, ['HTTP_ACCEPT' => 'application/json']);
        $this->assertSame(404, $panelResp->status);

        $saveResp = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            ['_csrf' => 'test-csrf-token', 'id' => '00000000-0000-4000-8000-000000000000', 'tab' => 'panel', 'title' => 'Nope'],
            $admin,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(404, $saveResp->status);
    }

    public function testPagePasswordRespectsTabFilterAndPublishPermission(): void
    {
        $db = $this->db();
        $author = $this->createUser('pw_author', Auth::AUTHOR);
        $editor = $this->createUser('pw_editor', Auth::EDITOR);

        $openId = $db->insert('pages', ['title' => 'Hidden Open', 'slug' => 'hidden-open', 'text' => '', 'visible' => 0]);
        $openPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$openId]);

        $lockedHash = password_hash('keep-me-123', PASSWORD_DEFAULT);
        $lockedId = $db->insert('pages', ['title' => 'Hidden Locked', 'slug' => 'hidden-locked', 'text' => '', 'visible' => 0, 'password_hash' => $lockedHash]);
        $lockedPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$lockedId]);

        $tabFields = [
            'seo' => ['seo_title' => 'SEO Title', 'description' => 'Desc', 'focus_keywords' => 'kw'],
            'page' => ['title' => 'Hidden Open', 'slug' => 'hidden-open', 'parent_id' => '', 'sort_order' => '100'],
            'publishing' => ['visible' => '0'],
            'sharing' => ['share_title' => 'Share'],
            'advanced' => ['breadcrumb_title' => 'Crumb'],
            'panel' => ['title' => 'Hidden Open', 'description' => 'Desc', 'focus_keywords' => 'kw'],
        ];

        // 1. Author without canPublish() cannot set, change, or remove the password via any settings tab
        foreach ($tabFields as $tab => $fields) {
            $this->dispatch(
                'settings_save',
                ['module' => 'pages', 'action' => 'settings_save'],
                ['_csrf' => 'test-csrf-token', 'id' => $openPublic, 'tab' => $tab, 'page_password' => 'injected-secret'] + $fields,
                $author,
                ['HTTP_ACCEPT' => 'application/json'],
            );
            $this->assertNull($db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId]), "author must not set password via tab '$tab'");

            $lockedFields = $tab === 'page' ? ['title' => 'Hidden Locked', 'slug' => 'hidden-locked', 'parent_id' => '', 'sort_order' => '100']
                : ($tab === 'panel' ? ['title' => 'Hidden Locked', 'description' => 'Desc', 'focus_keywords' => 'kw'] : $fields);
            $this->dispatch(
                'settings_save',
                ['module' => 'pages', 'action' => 'settings_save'],
                ['_csrf' => 'test-csrf-token', 'id' => $lockedPublic, 'tab' => $tab, 'page_password' => 'overwritten-secret'] + $lockedFields,
                $author,
                ['HTTP_ACCEPT' => 'application/json'],
            );
            $this->dispatch(
                'settings_save',
                ['module' => 'pages', 'action' => 'settings_save'],
                ['_csrf' => 'test-csrf-token', 'id' => $lockedPublic, 'tab' => $tab, 'remove_password' => '1'] + $lockedFields,
                $author,
                ['HTTP_ACCEPT' => 'application/json'],
            );
            $this->assertTrue(
                password_verify('keep-me-123', (string) $db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$lockedId])),
                "author must not change or remove password via tab '$tab'",
            );
        }

        // 2. Bulk SEO list save and keyword add also ignore posted page_password / remove_password
        $this->dispatch(
            'seo_bulk_save',
            ['module' => 'pages', 'action' => 'seo_bulk_save'],
            ['_csrf' => 'test-csrf-token', 'page_password' => 'bulk-injected', 'rows' => [$openPublic => ['seo_title' => 'Bulk Title']]],
            $author,
        );
        $this->assertNull($db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId]));

        $this->dispatch(
            'seo_keyword_add',
            ['module' => 'pages', 'action' => 'seo_keyword_add', 'id' => $openPublic],
            ['_csrf' => 'test-csrf-token', 'keyword' => 'new-keyword', 'page_password' => 'kw-injected'],
            $author,
        );
        $this->assertNull($db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId]));

        // 3. Even an editor with canPublish() does not touch the password when saving non-publishing tabs
        $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            ['_csrf' => 'test-csrf-token', 'id' => $openPublic, 'tab' => 'seo', 'seo_title' => 'Editor SEO', 'page_password' => 'wrong-tab-pass'],
            $editor,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertNull($db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId]));

        // 4. Allowed paths work as before: editor on Publishing tab (with ASCII trim only) and full form actionSave
        $pubSet = $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            ['_csrf' => 'test-csrf-token', 'id' => $openPublic, 'tab' => 'publishing', 'visible' => '1', 'page_password' => "  editor-pass\u{00A0}  "],
            $editor,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertSame(200, $pubSet->status);
        $this->assertTrue(password_verify("editor-pass\u{00A0}", (string) $db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId])));

        // Empty (ASCII-whitespace) password on Publishing tab leaves existing hash unchanged
        $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            ['_csrf' => 'test-csrf-token', 'id' => $openPublic, 'tab' => 'publishing', 'visible' => '1', 'page_password' => '   '],
            $editor,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertTrue(password_verify("editor-pass\u{00A0}", (string) $db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId])));

        // remove_password on Publishing tab clears the hash
        $this->dispatch(
            'settings_save',
            ['module' => 'pages', 'action' => 'settings_save'],
            ['_csrf' => 'test-csrf-token', 'id' => $openPublic, 'tab' => 'publishing', 'visible' => '1', 'remove_password' => '1'],
            $editor,
            ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertNull($db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId]));

        // Full page form (actionSave) sets and removes password with ASCII trim
        $savePost = ['_csrf' => 'test-csrf-token', 'page_id' => $openPublic, 'title' => 'Hidden Open', 'slug' => 'hidden-open', 'visible' => '1', 'text' => '<p>Body</p>', 'page_password' => '  form-secret  '];
        $this->dispatch('save', ['module' => 'pages', 'action' => 'save'], $savePost, $editor);
        $this->assertTrue(password_verify('form-secret', (string) $db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId])));

        $clearPost = ['_csrf' => 'test-csrf-token', 'page_id' => $openPublic, 'title' => 'Hidden Open', 'slug' => 'hidden-open', 'visible' => '1', 'text' => '<p>Body</p>', 'remove_password' => '1'];
        $this->dispatch('save', ['module' => 'pages', 'action' => 'save'], $clearPost, $editor);
        $this->assertNull($db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId]));
    }

    public function testHiddenPageAddressAndProtectionRequirePublishPermission(): void
    {
        $db = $this->db();
        if ($db->pdo()->inTransaction()) {
            $db->pdo()->rollBack(); // Members::setContentGroupIds() opens its own transaction
        }

        try {
            $settings = new Settings($db);
            $settings->set('extensions', 'members,languages');
            $settings->set('additional_languages', 'de');

            $author = $this->createUser('addr_author', Auth::AUTHOR);
            $editor = $this->createUser('addr_editor', Auth::EDITOR);
            $admin = $this->createUser('addr_admin', Auth::ADMIN);

            $groupId = $db->insert('member_groups', ['name' => 'Partners', 'created_at' => date('Y-m-d H:i:s')]);
            $groupPublic = (string) $db->value('SELECT public_id FROM {member_groups} WHERE group_id = ?', [$groupId]);

            $otherParentId = $db->insert('pages', ['title' => 'Company', 'slug' => 'company', 'text' => '', 'visible' => 1]);
            $otherParentPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$otherParentId]);

            // Hidden parent page gated by member group, with validity dates and a published child page
            $parentId = $db->insert('pages', [
                'title' => 'Services',
                'slug' => 'services',
                'text' => '<p>Draft intro</p>',
                'visible' => 0,
                'valid_until' => '2099-01-31',
                'review_by' => '2099-01-15',
            ]);
            $parentPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$parentId]);
            $db->insert('content_groups', ['content_type' => 'page', 'content_id' => $parentId, 'group_id' => $groupId]);

            $childId = $db->insert('pages', [
                'title' => 'Consulting',
                'slug' => 'services/consulting',
                'parent_id' => $parentId,
                'text' => '<p>Live subpage</p>',
                'visible' => 1,
            ]);

            // 1. Classic edit form does not show member-group protection controls to an author without canPublish()
            $editResp = $this->dispatch('edit', ['module' => 'pages', 'action' => 'edit', 'id' => $parentPublic], [], $author);
            $this->assertSame(200, $editResp->status);
            $this->assertStringNotContainsString('name="member_groups_present"', $editResp->body);

            // 2. Classic action=save without canPublish() saves allowed draft fields (title, text) but keeps address,
            //    published subpage URL, member groups, and validity dates untouched
            $this->dispatch(
                'save',
                ['module' => 'pages', 'action' => 'save'],
                [
                    '_csrf' => 'test-csrf-token',
                    'page_id' => $parentPublic,
                    'title' => 'Services Draft',
                    'slug' => 'renamed-services',
                    'parent_id' => $otherParentPublic,
                    'language' => 'de',
                    'text' => '<p>Updated draft text</p>',
                    'valid_until' => '2030-05-01',
                    'review_by' => '',
                    'member_groups_present' => '1',
                    'member_groups' => [],
                ],
                $author,
            );

            $savedParent = (array) $db->one('SELECT title, slug, parent_id, language, text, valid_until, review_by FROM {pages} WHERE page_id = ?', [$parentId]);
            $this->assertSame('Services Draft', $savedParent['title']);
            $this->assertSame('<p>Updated draft text</p>', $savedParent['text']);
            $this->assertSame('services', $savedParent['slug']);
            $this->assertNull($savedParent['parent_id']);
            $this->assertSame('', (string) $savedParent['language']);
            $this->assertSame('2099-01-31', $savedParent['valid_until']);
            $this->assertSame('2099-01-15', $savedParent['review_by']);
            $this->assertSame('services/consulting', (string) $db->value('SELECT slug FROM {pages} WHERE page_id = ?', [$childId]));
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {redirects}'));
            $this->assertSame([$groupId], \Talea\Core\Members::contentGroupIds($db, 'page', $parentId));

            // 3. Bulk language move without canPublish() cannot move the hidden page to another language address
            $this->dispatch(
                'bulk',
                ['module' => 'pages', 'action' => 'bulk'],
                ['_csrf' => 'test-csrf-token', 'bulk' => 'language', 'language' => 'de', 'selected' => [$parentPublic]],
                $author,
            );
            $this->assertSame('', (string) $db->value('SELECT language FROM {pages} WHERE page_id = ?', [$parentId]));

            // 4. New hidden translation by an author inherits the original's member groups even if member_groups_present=1 is posted,
            //    and an ordinary new hidden page by an author gets neither member groups nor validity dates
            $this->dispatch(
                'save',
                ['module' => 'pages', 'action' => 'save'],
                [
                    '_csrf' => 'test-csrf-token',
                    'page_id' => '',
                    'title' => 'Leistungen Entwurf',
                    'slug' => 'leistungen',
                    'language' => 'de',
                    'translation_of' => $parentPublic,
                    'text' => '<p>DE</p>',
                    'valid_until' => '2035-01-01',
                    'review_by' => '2035-01-02',
                    'member_groups_present' => '1',
                    'member_groups' => [],
                ],
                $author,
            );
            $deId = (int) $db->value("SELECT page_id FROM {pages} WHERE slug = 'leistungen' AND language = 'de'");
            $this->assertGreaterThan(0, $deId);
            $this->assertSame([$groupId], \Talea\Core\Members::contentGroupIds($db, 'page', $deId));
            $this->assertNull($db->value('SELECT valid_until FROM {pages} WHERE page_id = ?', [$deId]));
            $this->assertNull($db->value('SELECT review_by FROM {pages} WHERE page_id = ?', [$deId]));

            $this->dispatch(
                'save',
                ['module' => 'pages', 'action' => 'save'],
                [
                    '_csrf' => 'test-csrf-token',
                    'page_id' => '',
                    'title' => 'Plain Author Draft',
                    'slug' => 'plain-author-draft',
                    'text' => '<p>Plain</p>',
                    'member_groups_present' => '1',
                    'member_groups' => [$groupPublic],
                ],
                $author,
            );
            $plainId = (int) $db->value("SELECT page_id FROM {pages} WHERE slug = 'plain-author-draft'");
            $this->assertSame([], \Talea\Core\Members::contentGroupIds($db, 'page', $plainId));

            // 5. Drafts-scoped MCP update_page and level-0 MCP set_content_groups cannot change hidden page address or protection
            $mcpApp = new App(['db' => $this->dbConfig()], new Request([], [], ['HTTP_HOST' => 'example.test']));
            $mcpApp->request->setOrigin('https://example.test');
            (new \ReflectionProperty($mcpApp, 'db'))->setValue($mcpApp, $db);
            (new \ReflectionProperty($mcpApp->auth(), 'user'))->setValue($mcpApp->auth(), $admin);
            (new \ReflectionProperty($mcpApp->auth(), 'connection'))->setValue($mcpApp->auth(), ['name' => 'Claude drafts', 'access' => 'drafts']);
            $draftTools = new \Talea\Mcp\Tools($mcpApp);

            foreach (
                [
                    ['id' => $parentId, 'slug' => 'mcp-services'],
                    ['id' => $parentId, 'parent' => $otherParentId],
                    ['id' => $parentId, 'language' => 'de'],
                    ['id' => $parentId, 'valid_until' => '2031-01-01'],
                    ['id' => $parentId, 'review_by' => ''],
                ] as $forbiddenArgs
            ) {
                try {
                    $draftTools->call('update_page', $forbiddenArgs);
                    $this->fail('drafts MCP update_page must refuse address/validity change: ' . json_encode($forbiddenArgs));
                } catch (\DomainException) {
                    // expected refusal
                }
            }
            $this->assertSame('services', (string) $db->value('SELECT slug FROM {pages} WHERE page_id = ?', [$parentId]));
            $this->assertSame('services/consulting', (string) $db->value('SELECT slug FROM {pages} WHERE page_id = ?', [$childId]));
            $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {redirects}'));

            // Allowed drafts MCP update_page (content/SEO fields, even with unchanged slug) still works
            $updated = $draftTools->call('update_page', ['id' => $parentId, 'title' => 'Services Updated via Draft MCP', 'slug' => 'services', 'description' => 'Draft desc']);
            $this->assertSame('hidden', $updated['status']);
            $this->assertSame('Services Updated via Draft MCP', (string) $db->value('SELECT title FROM {pages} WHERE page_id = ?', [$parentId]));

            // Level-0 user with full MCP token cannot change member groups on a hidden page via set_content_groups
            $authorApp = new App(['db' => $this->dbConfig()], new Request([], [], ['HTTP_HOST' => 'example.test']));
            $authorApp->request->setOrigin('https://example.test');
            (new \ReflectionProperty($authorApp, 'db'))->setValue($authorApp, $db);
            (new \ReflectionProperty($authorApp->auth(), 'user'))->setValue($authorApp->auth(), $author);
            $authorTools = new \Talea\Mcp\Tools($authorApp);
            try {
                $authorTools->call('set_content_groups', ['type' => 'page', 'id' => $parentId, 'groups' => []]);
                $this->fail('MCP set_content_groups without canPublish() must refuse changing page member groups');
            } catch (\DomainException) {
                // expected refusal
            }
            $this->assertSame([$groupId], \Talea\Core\Members::contentGroupIds($db, 'page', $parentId));

            // 6. Editor with canPublish() can still move the page (updating child URL + redirect), change member groups, and set dates
            $this->dispatch(
                'save',
                ['module' => 'pages', 'action' => 'save'],
                [
                    '_csrf' => 'test-csrf-token',
                    'page_id' => $parentPublic,
                    'title' => 'Our Services',
                    'slug' => 'our-services',
                    'text' => '<p>Editor update</p>',
                    'valid_until' => '2099-06-30',
                    'review_by' => '2099-06-01',
                    'member_groups_present' => '1',
                    'member_groups' => [],
                ],
                $editor,
            );
            $this->assertSame('our-services', (string) $db->value('SELECT slug FROM {pages} WHERE page_id = ?', [$parentId]));
            $this->assertSame('our-services/consulting', (string) $db->value('SELECT slug FROM {pages} WHERE page_id = ?', [$childId]));
            $this->assertSame('our-services/consulting', (string) $db->value("SELECT to_path FROM {redirects} WHERE from_path = 'services/consulting'"));
            $this->assertSame([], \Talea\Core\Members::contentGroupIds($db, 'page', $parentId));
            $this->assertSame('2099-06-30', (string) $db->value('SELECT valid_until FROM {pages} WHERE page_id = ?', [$parentId]));
        } finally {
            $db->emptyTables(['redirects', 'content_groups', 'member_groups', 'page_revisions', 'pages', 'user_permissions', 'users', 'change_log', 'settings']);
        }
    }

    public function testClassicPageFormRequiresPublishPermissionForPassword(): void
    {
        $db = $this->db();
        $author = $this->createUser('form_pw_author', Auth::AUTHOR);
        $editor = $this->createUser('form_pw_editor', Auth::EDITOR);

        $openId = $db->insert('pages', ['title' => 'Draft Open', 'slug' => 'draft-open', 'text' => '<p>Open</p>', 'visible' => 0]);
        $openPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$openId]);

        $lockedHash = password_hash('kept-secret-123', PASSWORD_DEFAULT);
        $lockedId = $db->insert('pages', ['title' => 'Draft Locked', 'slug' => 'draft-locked', 'text' => '<p>Locked</p>', 'visible' => 0, 'password_hash' => $lockedHash]);
        $lockedPublic = (string) $db->value('SELECT public_id FROM {pages} WHERE page_id = ?', [$lockedId]);

        // 1. Classic new/edit page form omits page_password and remove_password inputs when user lacks canPublish(),
        //    but shows them to an editor with canPublish()
        $authorNew = $this->dispatch('new', ['module' => 'pages', 'action' => 'new'], [], $author);
        $this->assertSame(200, $authorNew->status);
        $this->assertStringNotContainsString('name="page_password"', $authorNew->body);

        $authorEdit = $this->dispatch('edit', ['module' => 'pages', 'action' => 'edit', 'id' => $lockedPublic], [], $author);
        $this->assertSame(200, $authorEdit->status);
        $this->assertStringNotContainsString('name="page_password"', $authorEdit->body);
        $this->assertStringNotContainsString('name="remove_password"', $authorEdit->body);

        $editorEdit = $this->dispatch('edit', ['module' => 'pages', 'action' => 'edit', 'id' => $lockedPublic], [], $editor);
        $this->assertSame(200, $editorEdit->status);
        $this->assertStringContainsString('name="page_password"', $editorEdit->body);
        $this->assertStringContainsString('name="remove_password"', $editorEdit->body);

        // 2. Classic action=save without canPublish() cannot set a password on a new or existing draft, nor change or remove an existing one
        $this->dispatch(
            'save',
            ['module' => 'pages', 'action' => 'save'],
            ['_csrf' => 'test-csrf-token', 'page_id' => '', 'title' => 'Author New Draft', 'slug' => 'author-new-draft', 'text' => '<p>New</p>', 'page_password' => 'author-secret-123'],
            $author,
        );
        $newId = (int) $db->value("SELECT page_id FROM {pages} WHERE slug = 'author-new-draft'");
        $this->assertGreaterThan(0, $newId);
        $this->assertNull($db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$newId]));

        $this->dispatch(
            'save',
            ['module' => 'pages', 'action' => 'save'],
            ['_csrf' => 'test-csrf-token', 'page_id' => $openPublic, 'title' => 'Draft Open Updated', 'slug' => 'draft-open', 'text' => '<p>Open 2</p>', 'page_password' => 'author-secret-123'],
            $author,
        );
        $this->assertSame('Draft Open Updated', (string) $db->value('SELECT title FROM {pages} WHERE page_id = ?', [$openId]));
        $this->assertNull($db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$openId]));

        $this->dispatch(
            'save',
            ['module' => 'pages', 'action' => 'save'],
            ['_csrf' => 'test-csrf-token', 'page_id' => $lockedPublic, 'title' => 'Draft Locked Updated', 'slug' => 'draft-locked', 'text' => '<p>Locked 2</p>', 'page_password' => 'overwritten-123'],
            $author,
        );
        $this->dispatch(
            'save',
            ['module' => 'pages', 'action' => 'save'],
            ['_csrf' => 'test-csrf-token', 'page_id' => $lockedPublic, 'title' => 'Draft Locked Updated 2', 'slug' => 'draft-locked', 'text' => '<p>Locked 3</p>', 'remove_password' => '1'],
            $author,
        );
        $this->assertSame('Draft Locked Updated 2', (string) $db->value('SELECT title FROM {pages} WHERE page_id = ?', [$lockedId]));
        $this->assertTrue(password_verify('kept-secret-123', (string) $db->value('SELECT password_hash FROM {pages} WHERE page_id = ?', [$lockedId])));
    }
}
