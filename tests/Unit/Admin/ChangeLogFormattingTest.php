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
}
