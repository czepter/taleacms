<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

/**
 * A protected change is confirmed in the dialog of its form (views/admin/reauth_dialog), never in a fixed password field of its own (TALEA-148).
 * The field itself (views/admin/fresh_proof) stays only where the person confirms something about their own account or a connection they
 * make themselves: the dialog, My account and the consent screen of a Claude connection.
 */
final class ReauthViewsTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../system/views/admin';

    /** The pages whose protected form asks in a dialog. */
    private const array DIALOG_PAGES = [
        'connectors/list.php', 'transfer/list.php', 'transfer/preview.php', 'transfer/source-preview.php', 'transfer/talea.php', 'transfer/web.php',
        'owners/import.php', 'sites/form.php', 'sites/files.php', 'roles/form.php', 'users/form.php', 'pages/form.php',
        'settings/list.php', 'settings/general.php', 'settings/analytics.php', 'settings/backups_restore.php', 'settings/webhooks_secret.php',
    ];

    public function testTheFixedPasswordFieldIsOnlyWhereThePersonConfirmsTheirOwnAccount(): void
    {
        $users = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::VIEWS, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), "'admin/fresh_proof'")) {
                $users[] = substr($file->getPathname(), strlen(self::VIEWS) + 1);
            }
        }
        sort($users);
        $this->assertSame(['account.php', 'oauth.php', 'reauth_dialog.php'], $users);
    }

    public function testEveryProtectedFormAsksInADialogOfItsOwn(): void
    {
        foreach (self::DIALOG_PAGES as $page) {
            $source = (string) file_get_contents(self::VIEWS . '/' . $page);
            $this->assertStringContainsString("'admin/reauth_dialog'", $source, $page . ' asks in a dialog');
            $this->assertStringNotContainsString('name="current_password"', $source, $page . ' has no password field of its own');
            preg_match_all("/'admin\\/reauth_dialog', \\[[^\\n]*?'id' => ([^,]+),/", $source, $ids);
            $this->assertSame(count($ids[1]), count(array_unique($ids[1])), $page . ': every dialog has an id of its own');
        }
    }

    /** Restoring a backup and renewing the webhook secret ask for the proof: their buttons send a form of their own, never the settings form. */
    public function testTheButtonsThatNeedTheProofSendTheFormOfTheirOwnDialog(): void
    {
        $backups = (string) file_get_contents(self::VIEWS . '/settings/backups.php');
        $this->assertMatchesRegularExpression('/<button[^\n]*form="restore-form"[^\n]*restore_backup/', $backups);
        $webhooks = (string) file_get_contents(self::VIEWS . '/settings/webhooks.php');
        $this->assertMatchesRegularExpression('/<button[^\n]*form="webhook-secret-form"[^\n]*new_webhook_secret/', $webhooks);
        foreach (['settings/list.php', 'settings/general.php', 'settings/analytics.php'] as $page) {
            $this->assertStringContainsString("'submitter' => ':not([formaction])'", (string) file_get_contents(self::VIEWS . '/' . $page), $page . ': the settings dialog asks for Save only, never for another action of the form');
        }
    }

    public function testTheDialogTextsAreTheOnesOfTheTicket(): void
    {
        foreach (['settings/list.php', 'settings/general.php', 'settings/analytics.php'] as $page) {
            $source = (string) file_get_contents(self::VIEWS . '/' . $page);
            $this->assertStringContainsString("t('Confirm the change')", $source, $page);
            $this->assertStringContainsString("t('These settings are especially protected.')", $source, $page);
        }
    }
}
