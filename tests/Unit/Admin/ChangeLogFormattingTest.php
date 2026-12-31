<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Talea\Admin\ChangeLog;
use Talea\Core\Language;

final class ChangeLogFormattingTest extends TestCase
{
    protected function tearDown(): void
    {
        Language::set('en');
        Language::setSiteRegister('');
        Language::setAdminRegister('');
    }

    public function testKnownAndReportedActionsTranslateInGerman(): void
    {
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');

        foreach (['create', 'report_send', 'test_mail', 'cookie_scan', 'accessibility_statement', 'backup_restore', 'backup_delete'] as $key) {
            $label = ChangeLog::actionLabel($key);
            $this->assertNotSame($key, $label, "Action key '$key' must not appear raw in German changelog");
            $this->assertStringNotContainsString('_', $label, "Action label for '$key' must be human-readable");
        }
    }

    public function testEveryLiteralChangeLogActionHasReadableLabel(): void
    {
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(TALEA_SYSTEM . '/src'));
        $raw = [];
        foreach ($it as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            if (!preg_match_all('/ChangeLog::(?:write|backup)\s*\(([^;]+)\);/s', $src, $matches)) {
                continue;
            }
            foreach ($matches[1] as $args) {
                $flat = (string) preg_replace('/\s+/', ' ', $args);
                if (preg_match("/^[^,]+,\s*[^,]+,\s*'([^']+)'\s*(?:,|$)/", $flat, $am)) {
                    $key = $am[1];
                    $label = ChangeLog::actionLabel($key);
                    if ($label === $key && preg_match('/^[a-z0-9_ ]+$/', $key) === 1 && !in_array($key, ['import', 'backup', 'export', 'status', 'auto', 'domain', 'update', 'template'], true)) {
                        $raw[$key] = true;
                    }
                }
            }
        }

        $this->assertSame([], array_keys($raw), 'Every literal ChangeLog action must have a German translation');
    }

    public function testStoredEnglishDetailsAreFormattedInGermanWithoutMigration(): void
    {
        Language::setAdminRegister('formal');
        Language::set('de', 'admin-');

        $this->assertSame('Berichte', ChangeLog::detailLabel('settings', 'save', 'reports'));
        $this->assertSame('E-Mail', ChangeLog::detailLabel('settings', 'save', 'mail'));
        $this->assertSame('Einladung, Konto: redakteur', ChangeLog::detailLabel('signed_in', 'password_reset', 'invitation, account: redakteur'));
        $this->assertSame('Link gesendet, Konto: admin', ChangeLog::detailLabel('signed_in', 'password_reset', 'link sent, account: admin'));
        $this->assertSame('Passwort', ChangeLog::detailLabel('signed_in', 'failed_attempt', 'password'));
        $this->assertSame('Startseite', ChangeLog::detailLabel('pages', 'save', 'Startseite'), 'user titles pass through untouched');
    }

    /** TALEA-243: every MCP write tool (core + bundled extensions) and every ChangeLog::ACTIONS label must have a human-readable translation in all admin languages (en, de Sie, de du). */
    public function testEveryMcpWriteToolAndActionHasReadableTranslationInAllAdminLanguages(): void
    {
        $writeTools = [];
        foreach (\Talea\Mcp\Catalog::TOOLS as $tool => $meta) {
            if (\Talea\Mcp\Catalog::access($tool) !== 'read') {
                $writeTools[] = $tool;
            }
        }
        $writeTools[] = \Talea\Core\Guardrails::STOP_ACTION;

        // Also discover write MCP tools declared by bundled extensions (ext_<slug>_<name>)
        foreach (glob(TALEA_ROOT . '/extensions/*/Extension.php') ?: [] as $extFile) {
            $slug = basename(dirname($extFile));
            $src = (string) file_get_contents($extFile);
            if (preg_match_all("/->mcpTool\(\s*'([^']+)'\s*,.*?,\s*'(read|draft|write|destructive)'\s*,/s", $src, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    if ($m[2] !== 'read') {
                        $writeTools[] = 'ext_' . $slug . '_' . $m[1];
                    }
                }
            }
        }

        $missingFromActions = [];
        foreach (array_unique($writeTools) as $tool) {
            if (!isset(ChangeLog::ACTIONS[$tool])) {
                $missingFromActions[] = $tool;
            }
        }
        $this->assertSame([], $missingFromActions, 'Every MCP write tool logged by Mcp\\Server must be mapped in ChangeLog::ACTIONS');

        // Verify save_hours_exception specifically in EN and DE (formal + informal)
        $this->assertSame('opening hours exception saved', Language::runWith('en', static fn (): string => ChangeLog::actionLabel('save_hours_exception'), 'admin-'));
        $this->assertSame('Ausnahme bei Öffnungszeiten gespeichert', Language::runWith('de', static fn (): string => ChangeLog::actionLabel('save_hours_exception'), 'admin-', 'formal'));
        $this->assertSame('Ausnahme bei Öffnungszeiten gespeichert', Language::runWith('de', static fn (): string => ChangeLog::actionLabel('save_hours_exception'), 'admin-', 'informal'));

        // Verify every ChangeLog::ACTIONS entry is translated in admin-de.php and renders without raw underscores in every admin language/register
        $adminDe = require TALEA_SYSTEM . '/languages/admin-de.php';
        $missingDe = [];
        $rawLabels = [];
        foreach (ChangeLog::ACTIONS as $key => $english) {
            if (!isset($adminDe[$english])) {
                $missingDe[$key] = $english;
            }
            foreach ([['en', ''], ['de', 'formal'], ['de', 'informal']] as [$lang, $reg]) {
                $label = Language::runWith($lang, static fn (): string => ChangeLog::actionLabel($key), 'admin-', $reg);
                if ($label === '' || str_contains($label, '_')) {
                    $rawLabels[] = "$lang/$reg:$key => $label";
                }
            }
        }
        $this->assertSame([], $missingDe, 'Every ChangeLog::ACTIONS English label must have a German translation in admin-de.php');
        $this->assertSame([], $rawLabels, 'No ChangeLog::ACTIONS entry may render with raw underscores in any admin language');
    }
}
