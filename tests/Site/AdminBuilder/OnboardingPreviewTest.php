<?php

declare(strict_types=1);

namespace Talea\Tests\Site\AdminBuilder;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * End-to-end site and security tests for the split-screen onboarding and live preview (TALEA-205):
 * preview access control (anonymous/editor refused 403, noindex, no-store, never cached), unsaved session
 * overrides that follow every input (name, logo, topic, features, look, accent, button corners/style, font)
 * without writing to DB until finish, All 14 looks gallery, mobile toggle, and AI partial-success retry.
 */
#[Group('site')]
final class OnboardingPreviewTest extends SiteTestCase
{
    /** @param array<string, mixed> $fields */
    private function postAdmin(string $query, array $fields = []): Response
    {
        return $this->site()->admin()->post('/admin.php?' . $query, ['_csrf' => $this->site()->csrf()] + $fields);
    }

    private function createEditorClient(): Http
    {
        $site = $this->site();
        $site->exec("DELETE FROM tl_users WHERE username = 'ob_editor'");
        $site->exec(
            "INSERT INTO tl_users (public_id, username, password, name, email, admin, last_login_at, confirmed_at) VALUES ('11111111-1111-4111-8111-111111111111', 'ob_editor', ?, 'Editor', 'editor@example.test', 1, NOW(), NOW())",
            [password_hash('EditorPass123!', PASSWORD_DEFAULT)],
        );
        $editor = $site->client('ob_editor');
        $loginPage = $editor->get('/admin.php');
        preg_match('/name="_csrf" value="([^"]+)"/', $loginPage->body, $m);
        $editor->post('/admin.php', ['_csrf' => $m[1] ?? '', 'username' => 'ob_editor', 'password' => 'EditorPass123!']);

        return $editor;
    }

    public function testPreviewIsAdminOnlyNoindexNoCacheAndNeverLeaksToVisitorsOrEditors(): void
    {
        $site = $this->site();

        // Anonymous visitor requesting onboarding preview is refused with 403, noindex, no-store
        $anon = $site->client('anon')->get('/?onboarding_preview=1');
        $this->assertSame(403, $anon->status, 'anonymous visitor cannot open onboarding preview');
        $this->assertStringContainsString('no-store', (string) ($anon->headers['cache-control'] ?? ''));
        $this->assertStringContainsString('noindex', (string) ($anon->headers['x-robots-tag'] ?? ''));

        // Non-admin editor cannot open wizard or onboarding preview
        $editor = $this->createEditorClient();
        $editorPreview = $editor->get('/?onboarding_preview=1');
        $this->assertSame(403, $editorPreview->status, 'non-admin editor cannot open onboarding preview');
        $this->assertStringContainsString('no-store', (string) ($editorPreview->headers['cache-control'] ?? ''));
        $this->assertStringContainsString('noindex', (string) ($editorPreview->headers['x-robots-tag'] ?? ''));
        $this->assertSame(403, $editor->get('/admin.php?module=wizard')->status, 'non-admin editor cannot open wizard');

        // Admin receives 200 with noindex, private no-store, frame-ancestors 'self', and page cache stays empty
        $site->clearPageCache();
        $adminPreview = $site->admin()->get('/?onboarding_preview=1');
        $this->assertSame(200, $adminPreview->status, 'admin opens onboarding preview');
        $this->assertStringContainsString('no-store', (string) ($adminPreview->headers['cache-control'] ?? ''));
        $this->assertStringContainsString('noindex', (string) ($adminPreview->headers['x-robots-tag'] ?? ''));
        $this->assertStringContainsString("frame-ancestors 'self'", (string) ($adminPreview->headers['content-security-policy'] ?? ''));
        $this->assertStringContainsString('noindex', $adminPreview->body);
        $this->assertSame([], glob($site->path('storage/cache/pages/*.html')) ?: [], 'onboarding preview is never cached');
    }

    public function testSplitScreenLivePreviewFollowsEveryInputAndSavesOnlyAtTheEnd(): void
    {
        $site = $this->site();
        $originalName = $site->settingValue('site_name');
        $originalLookDraft = $site->settingValue('look_draft');
        $mediaBefore = (int) $site->value('SELECT COUNT(*) FROM tl_media');

        // Step 1 renders split-screen with Name (required), Logo, Topic, and mobile preview toggle
        $step1 = $this->assertPage('/admin.php?module=wizard', 200, [
            'What is your website called?',
            'name="name"',
            'Upload logo',
            'PNG, JPG, SVG or WebP',
            'What is it about?',
            'View preview',
            'onboarding_preview=1',
            'Step 1 of 3',
        ]);
        $this->assertStringNotContainsString('·', $step1->body, 'no middle dot separator on onboarding screen');

        // Empty name is rejected on step 1
        $emptyName = $this->postAdmin('module=wizard&action=step', ['step' => '1', 'go' => 'next', 'name' => '   ', 'topic' => 'restaurant']);
        $this->assertStringContainsString('Enter a name for your website.', $emptyName->body);

        // Live preview state update stores only in session – DB stays untouched
        $stateRes = $this->postAdmin('module=wizard&action=preview_state&format=json', [
            'step' => '1',
            'name' => 'Bistro Live Preview',
            'topic' => 'restaurant',
        ]);
        $this->assertSame(200, $stateRes->status);
        $this->assertTrue($stateRes->json()['ok']);
        $this->assertSame($originalName, $site->settingValue('site_name'), 'DB site_name untouched before finish');

        // Live preview reflects unsaved name and topic immediately; public home page still shows original name
        $preview1 = $site->admin()->get('/?onboarding_preview=1');
        $this->assertStringContainsString('Bistro Live Preview', $preview1->body);
        $this->assertStringContainsString('Freshly cooked, every day.', $preview1->body);
        $this->assertStringNotContainsString('Bistro Live Preview', $site->client('visitor')->get('/')->body, 'visitors see nothing of unsaved onboarding');

        // Step 2: Features update navigation and sections live
        $this->postAdmin('module=wizard&action=preview_state&format=json', [
            'step' => '2',
            'features' => ['bookings', 'newsletter', 'work'],
        ]);
        $preview2 = $site->admin()->get('/?onboarding_preview=1');
        $this->assertStringContainsString('Book an appointment', $preview2->body);
        $this->assertStringContainsString('Our work', $preview2->body);
        $this->assertStringContainsString('tl-newsletter', $preview2->body);

        // Step 3: Look, accent colour, button corners, button style, font, All 14 looks gallery
        $step3 = $this->assertPage('/admin.php?module=wizard&step=3', 200, [
            'How should it look?',
            'Accent colour',
            'Button corners',
            'Button style',
            'Font',
            'View all 14 looks',
            'All 14 looks',
            'atelier',
            'noir',
            'monograph',
        ]);
        $this->assertSame(14, substr_count($step3->body, 'data-ob-gallery-pick='), 'all 14 looks rendered in the gallery dialog');

        // Unsaved look + button tokens + font update preview CSS immediately without touching look_draft
        $lookRes = $this->postAdmin('module=wizard&action=preview_state&format=json', [
            'step' => '3',
            'look' => 'noir',
            'palette' => '1',
            'button_radius' => 'full',
            'button_style' => 'outline',
            'font_choice' => 'serif',
        ]);
        $this->assertSame(200, $lookRes->status);
        $css = (string) ($lookRes->json()['css'] ?? '');
        $this->assertStringContainsString('--tl-button-radius: var(--tl-radius-full);', $css);
        $this->assertStringContainsString('--tl-button-background: transparent;', $css);
        $this->assertStringContainsString('Cormorant Garamond', $css);
        $this->assertSame($originalLookDraft, $site->settingValue('look_draft'), 'look_draft untouched before finish');

        $preview3 = $site->admin()->get('/?onboarding_preview=1');
        $this->assertStringContainsString('--tl-button-radius: var(--tl-radius-full);', $preview3->body);
        $this->assertStringContainsString('--tl-button-background: transparent;', $preview3->body);

        // Unknown/foreign temp logo token is refused with 404 (and anonymous receives sign-in refusal, never the logo)
        $this->assertSame(404, $site->admin()->get('/admin.php?module=wizard&action=logo&token=' . str_repeat('a', 32))->status);
        $anonLogo = $site->client('anon2')->get('/admin.php?module=wizard&action=logo&token=' . str_repeat('a', 32));
        $this->assertSame('signed-out', (string) ($anonLogo->headers['x-talea-refused'] ?? ''), 'anonymous visitor is refused access to temporary logo');

        // Finish onboarding: persists name, extensions, draft look with button tokens, hidden draft pages; never publishes
        $pagesBefore = (int) $site->value('SELECT COUNT(*) FROM tl_pages');
        $done = $this->postAdmin('module=wizard&action=use', [
            'name' => 'Bistro Live Preview',
            'look' => 'noir',
            'palette' => '1',
            'button_radius' => 'full',
            'button_style' => 'outline',
            'font_choice' => 'serif',
            'features_present' => '1',
            'features' => ['bookings', 'newsletter', 'work'],
        ]);
        $this->assertSame(200, $done->status);
        $this->assertStringContainsString('Your drafts are ready.', $done->body);
        $this->assertStringContainsString('Nothing is published yet.', $done->body);

        $this->assertSame('Bistro Live Preview', $site->settingValue('site_name'), 'site_name saved on finish');
        $lookDraft = json_decode($site->settingValue('look_draft'), true);
        $this->assertIsArray($lookDraft);
        $this->assertSame('full', $lookDraft['design_system']['button_radius'] ?? null);
        $this->assertSame('outline', $lookDraft['design_system']['button_style'] ?? null);
        $this->assertSame('lib:cormorant-garamond', $lookDraft['design_system']['font_heading'] ?? null);
        $this->assertGreaterThan($pagesBefore, (int) $site->value('SELECT COUNT(*) FROM tl_pages'), 'starter draft pages created');
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_pages WHERE title IN ('Our work', 'Bookings') AND (visible = TRUE OR build IS NOT NULL)"), 'new pages are hidden drafts, never published');
        $this->assertSame($mediaBefore, (int) $site->value('SELECT COUNT(*) FROM tl_media'), 'no stray media created without logo');

        // Restore original site name and discard draft look so sibling tests stay clean
        $site->setting('site_name', $originalName);
        $site->setting('look_draft', $originalLookDraft);
    }

    public function testBackOnFinalStepReturnsToPreviousStepWithoutSaving(): void
    {
        $site = $this->site();
        $originalName = $site->settingValue('site_name');
        $originalLookDraft = $site->settingValue('look_draft');
        $originalExtensions = $site->settingValue('extensions');
        $pagesBefore = (int) $site->value('SELECT COUNT(*) FROM tl_pages');

        // Walk steps 1 -> 2 -> 3 with unsaved values in the admin session
        $step1 = $this->postAdmin('module=wizard&action=step', [
            'step' => '1',
            'go' => 'next',
            'name' => 'Back Button Studio',
            'topic' => 'restaurant',
        ]);
        $this->assertSame(302, $step1->status);
        $this->assertStringContainsString('step=2', (string) ($step1->headers['location'] ?? ''));

        $step2 = $this->postAdmin('module=wizard&action=step', [
            'step' => '2',
            'go' => 'next',
            'features_present' => '1',
            'features' => ['bookings', 'newsletter'],
        ]);
        $this->assertSame(302, $step2->status);
        $this->assertStringContainsString('step=3', (string) ($step2->headers['location'] ?? ''));

        // On the final step, the form submits to action=use with go=back when "Back" is clicked
        $backFromFinal = $this->postAdmin('module=wizard&action=use', [
            'step' => '3',
            'go' => 'back',
            'look' => 'noir',
            'palette' => '1',
            'button_radius' => 'full',
            'button_style' => 'outline',
            'font_choice' => 'serif',
        ]);

        $this->assertSame(302, $backFromFinal->status, 'Back on final step redirects instead of finishing onboarding');
        $this->assertStringContainsString('step=2', (string) ($backFromFinal->headers['location'] ?? ''), 'Back on step 3 returns to step 2');
        $this->assertStringNotContainsString('Your drafts are ready.', $backFromFinal->body);

        // Nothing must have been persisted to the database
        $this->assertSame($originalName, $site->settingValue('site_name'), 'Back must not save site_name');
        $this->assertSame($originalLookDraft, $site->settingValue('look_draft'), 'Back must not create a look_draft');
        $this->assertSame($originalExtensions, $site->settingValue('extensions'), 'Back must not change extensions');
        $this->assertSame($pagesBefore, (int) $site->value('SELECT COUNT(*) FROM tl_pages'), 'Back must not create starter pages');

        // Returning to step 3 keeps the unsaved look selection in the session
        $step3Again = $site->admin()->get('/admin.php?module=wizard&step=3');
        $this->assertSame(200, $step3Again->status);
        $this->assertStringContainsString('name="look" value="noir"', $step3Again->body);
    }

    public function testAiPartialSuccessKeepsCreatedPagesAndRetriesOnlyMissingOnes(): void
    {
        $site = $this->site();
        $site->setting('ai_key', 'test-key-for-the-fake-provider');
        $site->setting('ai_provider', 'anthropic');
        $extBefore = $site->settingValue('extensions');
        if (!str_contains($extBefore, 'assistant')) {
            $site->setting('extensions', ($extBefore === '' ? 'news,enquiries,stats,redirects,claude' : $extBefore) . ',assistant');
        }
        $site->exec("DELETE FROM tl_change_log WHERE module = 'assistant'");
        $lastPage = (int) $site->value('SELECT MAX(page_id) FROM tl_pages');

        try {
            // Step 3 shows mode switch with AI key configured
            $step3 = $this->assertPage('/admin.php?module=wizard&step=3', 200, ['Choose a look', 'Let AI draft it']);
            $this->assertStringNotContainsString('Set up AI key', $step3->body);

            // Apply with 2 good pages and 1 failing page (FAILPAGE triggers 502 in tools/fake/ai.php)
            $answers = ['name' => 'Partial Studio', 'blueprint' => '', 'type' => 'studio', 'services' => 'Design', 'tone' => 'friendly', 'language' => 'en'];
            $partial = $this->postAdmin('module=wizard&action=apply', $answers + [
                'plan_blueprint' => '',
                'plan_look' => 'atelier',
                'pages' => [
                    ['use' => '1', 'title' => 'Studio Home', 'brief' => 'Welcome home.'],
                    ['use' => '1', 'title' => 'Broken Page', 'brief' => 'FAILPAGE trigger failure.'],
                    ['use' => '1', 'title' => 'Studio About', 'brief' => 'About the studio.'],
                ],
            ]);
            $this->assertSame(200, $partial->status);
            $this->assertStringContainsString('Some drafts could not be created.', $partial->body);
            $this->assertStringContainsString('Studio Home', $partial->body);
            $this->assertStringContainsString('Studio About', $partial->body);
            $this->assertStringContainsString('Create &quot;Broken Page&quot; again', $partial->body);
            $this->assertSame(2, (int) $site->value("SELECT COUNT(*) FROM tl_pages WHERE page_id > ? AND visible = FALSE AND build IS NULL AND build_draft IS NOT NULL", [$lastPage]), 'the 2 created pages stay as hidden drafts');

            // Retry ONLY the missing page (with a working brief)
            $createdIds = $site->rows('SELECT public_id FROM tl_pages WHERE page_id > ? ORDER BY page_id', [$lastPage]);
            $retry = $this->postAdmin('module=wizard&action=retry_pages', $answers + [
                'done_blueprint' => '',
                'done_look' => 'Atelier',
                'created_pages' => array_map(fn (array $r): array => ['id' => $r['public_id'], 'placeholders' => '1'], $createdIds),
                'pages' => [
                    ['title' => 'Broken Page', 'brief' => 'Recovered brief.'],
                ],
            ]);
            $this->assertSame(200, $retry->status);
            $this->assertStringContainsString('Your drafts are ready.', $retry->body);
            $this->assertStringContainsString('Studio Home', $retry->body);
            $this->assertStringContainsString('Studio About', $retry->body);
            $this->assertStringContainsString('Broken Page', $retry->body);
            $this->assertSame(3, (int) $site->value('SELECT COUNT(*) FROM tl_pages WHERE page_id > ?', [$lastPage]), 'exactly 3 pages total: existing 2 were NOT duplicated');
            $this->assertSame(0, (int) $site->value('SELECT COUNT(*) FROM tl_pages WHERE page_id > ? AND (visible = TRUE OR build IS NOT NULL)', [$lastPage]), 'none of the pages were published');

            // Without AI key: Step 3 shows only the link to AI settings (no AI mode switch)
            $site->exec("DELETE FROM tl_settings WHERE name = 'ai_key'");
            $step3NoKey = $this->assertPage('/admin.php?module=wizard&step=3', 200, ['Set up AI key', 'tab=ai#assistant']);
            $this->assertStringNotContainsString('Let AI draft it', $step3NoKey->body);
        } finally {
            $site->setting('extensions', $extBefore);
        }
    }
}
