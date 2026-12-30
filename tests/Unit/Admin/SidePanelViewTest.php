<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Core\Language;
use Talea\Core\View;

/**
 * Verifies the shared right-hand side panel template (views/admin/side_panel.php)
 * used by Pages and Enquiries (TALEA-205): accessible dialog landmarks, closed/open
 * rendering, progressive close link, footer visibility and German translations.
 */
final class SidePanelViewTest extends TestCase
{
    private View $view;

    protected function setUp(): void
    {
        $this->view = new View([TALEA_SYSTEM . '/views']);
        Language::set('en', 'admin-');
        Language::setAdminRegister('informal');
    }

    protected function tearDown(): void
    {
        Language::set('en');
        Language::setAdminRegister('');
    }

    public function testClosedPanelRendersHiddenAccessibleDialogShell(): void
    {
        $html = $this->view->render('admin/side_panel', [
            'id' => 'test-panel',
        ]);

        $this->assertStringContainsString('id="test-panel"', $html);
        $this->assertStringContainsString('role="dialog"', $html);
        $this->assertStringContainsString('aria-labelledby="test-panel-title"', $html);
        $this->assertStringContainsString('data-side-panel hidden', $html);
        $this->assertStringContainsString('data-side-panel-scrim="test-panel" hidden', $html);
        $this->assertStringContainsString('role="status" aria-live="polite" aria-atomic="true" data-side-panel-live', $html);
        $this->assertStringContainsString('data-side-panel-offline hidden', $html);
        $this->assertStringContainsString('role="alert" data-side-panel-alert hidden', $html);
        $this->assertStringContainsString('data-side-panel-foot hidden', $html);
        $this->assertStringContainsString('<button class="side-panel-close" type="button" data-side-panel-close', $html);
    }

    public function testOpenPanelRendersTitleSubtitleSlotsAndFallbackCloseLink(): void
    {
        $html = $this->view->render('admin/side_panel', [
            'id' => 'pages-panel',
            'open' => true,
            'heading' => 'Services',
            'sub' => 'Published',
            'subClass' => 'is-ok',
            'body' => '<p>Fields go here</p>',
            'footStart' => '<a href="/admin/pages/builder/abc">Open in editor</a>',
            'footEnd' => '<button type="submit" class="btn" data-requires-online>Save</button>',
            'closeUrl' => '/admin/pages',
            'attrs' => ['data-pages-panel' => '1'],
        ]);

        $this->assertStringContainsString('data-side-panel data-open="true" data-pages-panel="1"', $html);
        $this->assertStringNotContainsString('data-side-panel hidden', $html);
        $this->assertStringContainsString('id="pages-panel-title" class="side-panel-title" tabindex="-1" data-side-panel-title>Services</h2>', $html);
        $this->assertStringContainsString('class="side-panel-sub is-ok" data-side-panel-sub>Published</p>', $html);
        $this->assertStringContainsString('<a class="side-panel-close" href="/admin/pages" data-side-panel-close', $html);
        $this->assertStringContainsString('<p>Fields go here</p>', $html);
        $this->assertStringContainsString('<footer class="side-panel-foot" data-side-panel-foot>', $html);
    }

    public function testOfflineNoticeTranslatesInFormalAndInformalGerman(): void
    {
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');
        $formal = $this->view->render('admin/side_panel', ['id' => 'p1']);
        $this->assertStringContainsString('Sie sind offline. Speichern ist gesperrt, bis die Verbindung wieder besteht.', $formal);

        Language::setAdminRegister('informal');
        Language::set('de', 'admin-');
        $informal = $this->view->render('admin/side_panel', ['id' => 'p2']);
        $this->assertStringContainsString('Du bist offline. Speichern ist gesperrt, bis die Verbindung wieder besteht.', $informal);
    }

    public function testConfirmationDialogKeepsSideMarginsOnNarrowViewports(): void
    {
        $css = (string) file_get_contents(TALEA_ROOT . '/image/editor.css');
        $this->assertMatchesRegularExpression('/^\.confirmation\s*\{([^}]*)\}/m', $css);
        preg_match('/^\.confirmation\s*\{([^}]*)\}/m', $css, $m);
        $rule = $m[1] ?? '';

        $this->assertStringContainsString('box-sizing: border-box', $rule, 'confirmation dialog must include padding and border in its width');
        $this->assertMatchesRegularExpression('/(?:max-width|width)\s*:\s*min\(420px,\s*calc\(100vw\s*-\s*32px\)\)/', $rule, 'confirmation dialog must leave 16px margins on narrow viewports');
    }
}
