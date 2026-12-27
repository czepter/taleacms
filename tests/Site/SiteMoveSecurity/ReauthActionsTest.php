<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\BrowserForm;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The two buttons of the settings forms whose action asks for the proof, restoring a backup and renewing the webhook secret, confirm in a
 * dialog of their own form (TALEA-148): the settings form keeps its dialog for "Save settings", and neither dialog can send the other's
 * action. What the script does in the browser is tested in Chrome (tools/test-reauth-dialog.mjs, MODE=actions); these tests read the pages
 * and send what a browser would send. The server decides alone (Auth::requireFresh) – FreshProofCoverageTest guards that.
 */
#[Group('site')]
final class ReauthActionsTest extends SiteTestCase
{
    private const string BACKUPS = '/admin.php?module=settings&tab=backups';
    private const string WEBHOOKS = '/admin.php?module=settings&tab=webhooks';

    /** An administrator whose sign-in was restored from "stay signed in": signed in, with no proof recorded in the session. */
    private function stale(): Http
    {
        $site = $this->site();
        $browser = $site->client('stale-' . bin2hex(random_bytes(3)));
        $csrf = $browser->get('/admin.php')->csrf();
        $browser->post('/admin.php', ['_csrf' => $csrf, 'username' => 'admin', 'password' => $site->password, 'remember' => '1']);
        $browser->dropCookie('talea');
        $this->assertStringContainsString('"csrf"', $browser->get('/admin.php?action=token')->body, 'the sign-in is restored');

        return $browser;
    }

    private function backup(): string
    {
        $site = $this->site();
        $site->admin()->post('/admin.php?module=settings&action=backup', ['_csrf' => $site->csrf($site->admin(), self::BACKUPS), 'tab' => 'backups']);
        $files = array_map('basename', glob($site->path('storage/backups') . '/talea-*') ?: []);
        sort($files);
        $this->assertNotSame([], $files, 'a backup exists');

        return (string) end($files);
    }

    /** The dialog $id of a page: [its opening tag, everything inside]. @return array{0: string, 1: string} */
    private function dialog(string $html, string $id): array
    {
        $this->assertSame(1, preg_match('/(<dialog class="confirmation reauth" id="' . preg_quote($id, '/') . '-dialog"[^>]*>)(.*?)<\/dialog>/s', $html, $m), "the page has the dialog $id");

        return [$m[1], $m[2]];
    }

    /** The attributes of the button that confirms in the dialog (the first submit button inside it). */
    private function confirmButton(string $inside): string
    {
        $this->assertSame(1, preg_match('/<button class="btn" type="submit"([^>]*)>/', $inside, $m), 'the dialog has a button that confirms');

        return $m[1];
    }

    /* ---------- restoring a backup ---------- */

    public function testTheRestoreButtonsBelongToAFormOfTheirOwn(): void
    {
        $backup = $this->backup();
        $page = $this->stale()->get(self::BACKUPS)->body;

        $this->assertSame(1, preg_match('/<form [^>]*id="restore-form"[^>]*action="[^"]*restore_backup"/', $page) + preg_match('/<form [^>]*action="[^"]*restore_backup"[^>]*id="restore-form"/', $page), 'the restore has a form of its own');
        $this->assertMatchesRegularExpression('/<button[^>]*form="restore-form"[^>]*name="file" value="' . preg_quote($backup, '/') . '"[^>]*data-confirm=/', $page, 'the Restore button of a backup posts that form and keeps its question');
        $this->assertMatchesRegularExpression('/<button type="submit" form="restore-form" class="default-sending"[^>]* disabled/', $page, 'Enter in the password field can never pick the first backup');
        // the settings form has its own dialog and cannot send a restore
        $this->dialog($page, 'settings-proof');
        $this->dialog($page, 'restore-proof');
        $settings = BrowserForm::fields($page, '/settings/save');
        $this->assertArrayNotHasKey('file', $settings);
        $restore = BrowserForm::fields($page, 'restore_backup');
        $this->assertSame([], array_values(array_diff(array_keys($restore), ['_csrf', 'reauth_dialog', 'current_password', 'tab'])), 'the restore form carries no setting, so it cannot save one');
        $this->assertSame('restore-proof', $restore['reauth_dialog']);
    }

    public function testAWrongOrMissingPasswordOpensTheRestoreDialogAgainWithTheFile(): void
    {
        $site = $this->site();
        $backup = $this->backup();
        $stale = $this->stale();
        $page = $stale->get(self::BACKUPS)->body;
        $action = BrowserForm::action($page, 'restore_backup');
        $before = count(glob($site->path('storage/backups') . '/*') ?: []);

        // what the dialog sends with a wrong password and the Restore button of $backup
        $fields = BrowserForm::fields($page, 'restore_backup', ['file' => $backup, 'current_password' => 'not-the-password']);
        $stale->post($action, $fields);
        $this->assertCount($before, glob($site->path('storage/backups') . '/*') ?: [], 'nothing was restored: no safety backup was made');
        $again = $stale->get(self::BACKUPS)->body;
        [$tag, $inside] = $this->dialog($again, 'restore-proof');
        $this->assertStringContainsString(' open', $tag, 'the refusal brings the dialog back open');
        $this->assertStringContainsString('The password is not correct.', $inside, 'with the reason at the field');
        $this->assertStringContainsString('name="file" value="' . $backup . '"', $this->confirmButton($inside), 'the button that confirms carries the file that was refused');
        $this->assertStringContainsString($backup, $inside, 'and the dialog names it');
        [$settingsTag] = $this->dialog($again, 'settings-proof');
        $this->assertStringNotContainsString(' open', $settingsTag, 'the settings dialog saves settings: a refused restore does not open it');
        $this->assertStringContainsString('Nothing was restored', $again);

        // confirming again with the password restores exactly that file
        $fields = BrowserForm::fields($again, 'restore_backup', ['file' => $backup, 'current_password' => $site->password]);
        $stale->post($action, $fields);
        $this->assertNotSame([], glob($site->path('storage/backups') . '/*beforerestore*') ?: [], 'the database is restored after a safety backup');
    }

    public function testARefusedRestoreOfAFileThatIsNotListedOpensNoDialog(): void
    {
        $this->backup();
        $stale = $this->stale();
        $page = $stale->get(self::BACKUPS)->body;
        $stale->post(BrowserForm::action($page, 'restore_backup'), BrowserForm::fields($page, 'restore_backup', ['file' => 'talea-not-in-the-list.sql']));
        $again = $stale->get(self::BACKUPS)->body;
        [$tag] = $this->dialog($again, 'restore-proof');
        $this->assertStringNotContainsString(' open', $tag, 'what cannot be carried on safely is not offered again');
        $this->assertStringContainsString('Nothing was restored', $again, 'the message says so');
    }

    public function testWithoutJavaScriptTheRestoreCanBeConfirmed(): void
    {
        $site = $this->site();
        $backup = $this->backup();
        $stale = $this->stale();
        $page = $stale->get(self::BACKUPS)->body;
        [, $form] = [null, substr($page, (int) strpos($page, 'id="restore-form"'))];
        $this->assertSame(1, preg_match('/<noscript>(.*?)<\/noscript>/s', $form, $plain), 'the restore form has a fallback');
        $this->assertStringContainsString('name="current_password"', $plain[1]);
        $fields = BrowserForm::fields($page, 'restore_backup', ['file' => $backup, 'current_password' => $site->password], javascript: false);
        $stale->post(BrowserForm::action($page, 'restore_backup'), $fields);
        $this->assertNotSame([], glob($site->path('storage/backups') . '/*beforerestore*') ?: [], 'the password typed into the fallback field restores the backup');
    }

    /* ---------- the signing secret of the webhooks ---------- */

    public function testTheButtonOfANewSecretBelongsToAFormOfItsOwn(): void
    {
        $page = $this->stale()->get(self::WEBHOOKS)->body;

        $this->assertMatchesRegularExpression('/<form [^>]*action="[^"]*new_webhook_secret"/', $page, 'the new secret has a form of its own');
        $this->assertMatchesRegularExpression('/<button[^>]*form="webhook-secret-form"[^>]*data-confirm=/', $page, 'the button posts that form and keeps its question');
        $this->dialog($page, 'webhook-secret-proof');
        $fields = BrowserForm::fields($page, 'new_webhook_secret');
        $this->assertSame([], array_values(array_diff(array_keys($fields), ['_csrf', 'reauth_dialog', 'current_password', 'tab'])), 'it carries no setting');
    }

    public function testAWrongPasswordOpensTheSecretDialogAgainAndTheRightOneRenewsIt(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $secret = $site->settingValue('webhook_secret');
        $page = $stale->get(self::WEBHOOKS)->body;
        $action = BrowserForm::action($page, 'new_webhook_secret');

        $stale->post($action, BrowserForm::fields($page, 'new_webhook_secret', ['current_password' => 'not-the-password']));
        $this->assertSame($secret, $site->settingValue('webhook_secret'), 'the secret stays');
        $again = $stale->get(self::WEBHOOKS)->body;
        [$tag, $inside] = $this->dialog($again, 'webhook-secret-proof');
        $this->assertStringContainsString(' open', $tag);
        $this->assertStringContainsString('The password is not correct.', $inside);
        [$settingsTag] = $this->dialog($again, 'settings-proof');
        $this->assertStringNotContainsString(' open', $settingsTag, 'the dialog of the settings stays shut');

        $stale->post($action, BrowserForm::fields($again, 'new_webhook_secret', ['current_password' => $site->password]));
        $this->assertNotSame($secret, $site->settingValue('webhook_secret'), 'with the password it is renewed');
    }

    public function testWithoutJavaScriptTheNewSecretCanBeConfirmed(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $secret = $site->settingValue('webhook_secret');
        $page = $stale->get(self::WEBHOOKS)->body;
        $stale->post(BrowserForm::action($page, 'new_webhook_secret'), BrowserForm::fields($page, 'new_webhook_secret', ['current_password' => $site->password], javascript: false));
        $this->assertNotSame($secret, $site->settingValue('webhook_secret'));
    }
}
