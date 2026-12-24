<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Tests\Site\Support\BrowserForm;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * The confirmation of a protected change is asked in a dialog (views/admin/reauth_dialog, image/admin-forms.js) when the form is saved
 * (TALEA-148). The server still decides alone (Auth::requireFresh); these tests read what the pages print and send what a browser would
 * send, so a refused value never leads into a dead end and a form never claims a change nobody made. What the script does in the browser
 * is tested in Chrome (tools/test-reauth-dialog.mjs, BrowserWalkTest).
 */
#[Group('site')]
final class ReauthDialogTest extends SiteTestCase
{
    private const string MAIL = '/admin.php?module=settings&tab=mail';
    private const string SAVE = '/settings/save';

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

    /**
     * Sends the Mail tab as a browser would: the form as the page printed it, with what the person changed.
     *
     * @param array<string, string> $changes
     */
    private function saveMail(Http $as, array $changes, bool $javascript = true): Response
    {
        $page = $as->get(self::MAIL);
        $this->assertSame(200, $page->status);
        $fields = BrowserForm::fields($page->body, self::SAVE, $changes, $javascript);

        return $as->post(BrowserForm::action($page->body, self::SAVE), $fields);
    }

    /** The first <dialog class="reauth"> of a page as it was printed: [its opening tag, everything inside]. @return array{0: string, 1: string} */
    private function dialog(string $html, string $id): array
    {
        $this->assertSame(1, preg_match('/(<dialog class="confirmation reauth" id="' . preg_quote($id, '/') . '-dialog"[^>]*>)(.*?)<\/dialog>/s', $html, $m), "the page has the dialog $id");

        return [$m[1], $m[2]];
    }

    /** The password field is only ever in a dialog or in <noscript> (for a browser without scripts), and every id of the page is unique. */
    private function assertOnlyDialogs(string $html, string $what): void
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($document);
        $outside = $xpath->query('//input[@name="current_password" and not(ancestor::dialog) and not(ancestor::noscript)]');
        $this->assertSame(0, $outside === false ? -1 : $outside->length, "$what: no fixed password field outside a dialog");
        $ids = [];
        foreach ($xpath->query('//*[@id]') ?: [] as $element) {
            /** @var \DOMElement $element */
            $ids[] = $element->getAttribute('id');
        }
        $this->assertSame([], array_keys(array_filter(array_count_values($ids), static fn (int $n): bool => $n > 1)), "$what: every id of the page is unique");
    }

    /* ---------- error 2: a form that claims a change nobody made ---------- */

    /** A fresh installation, the Mail tab never saved, only the sender name changed. */
    public function testChangingOnlyTheSenderNameOfAFreshMailTabAsksForNoProof(): void
    {
        $site = $this->site();
        $this->assertSame('', $site->settingValue('smtp_provider'), 'the Mail tab was never saved');
        $stale = $this->stale();

        $this->saveMail($stale, ['mail_from_name' => 'Sender Name']);
        $body = $stale->get(self::MAIL)->body;

        $this->assertSame('Sender Name', $site->settingValue('mail_from_name'), 'the sender name is saved');
        $this->assertStringNotContainsString('were not changed', $body, 'no refusal for a connection nobody changed');
        $this->assertStringNotContainsString('connections to outside services', $body);
    }

    /** The other side: a real change of a protected field still needs the proof on a fresh installation, whichever way it is made. */
    public function testARealChangeStillNeedsTheProofOnAFreshInstallation(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $this->saveMail($stale, ['mail_mode' => 'smtp', 'smtp_host' => 'smtp.real-change.example']);
        $this->assertSame('', $site->settingValue('smtp_host'), 'the server is not saved without a proof');
        $this->assertStringContainsString('connections to outside services', $stale->get(self::MAIL)->body, 'and the page says what was not changed');

        // a mail service chosen is a change of where mail goes, and "no service" after one is too
        $this->saveMail($stale, ['smtp_provider' => 'brevo']);
        $this->assertNotSame('brevo', $site->settingValue('smtp_provider'), 'a mail service is not chosen without a proof');
        $site->setting('smtp_provider', 'brevo');
        $this->saveMail($stale, ['smtp_provider' => 'other']);
        $this->assertSame('brevo', $site->settingValue('smtp_provider'), 'and not left without a proof');
        $site->setting('smtp_provider', '');
    }

    /* ---------- error 1: no dead end after a wrong password ---------- */

    public function testAWrongPasswordOpensTheDialogAgainWithTheValuesKeptAndTheNextSaveAsksAgain(): void
    {
        $site = $this->site();
        $stale = $this->stale();

        // the person changed the server and the sender name, and typed a wrong password in the dialog
        $this->saveMail($stale, ['mail_mode' => 'smtp', 'smtp_host' => 'smtp.refused.example', 'mail_from_name' => 'Kept Sender', 'current_password' => 'not the password']);
        $this->assertSame('', $site->settingValue('smtp_host'), 'the server is not saved with a wrong password');
        $this->assertSame('Kept Sender', $site->settingValue('mail_from_name'), 'the other settings are');

        $page = $stale->get(self::MAIL);
        [$tag, $inside] = $this->dialog($page->body, 'settings-proof');
        $this->assertStringContainsString(' open', $tag, 'the dialog is open when the page comes back');
        $this->assertStringContainsString('The password is not correct.', $inside, 'with the reason at the field');
        $this->assertSame(1, preg_match('/id="settings-proof-password" name="current_password"/', $inside), 'and the password field in it');
        $this->assertSame(1, preg_match('/data-reauth-unsaved="([^"]*)"/', $tag, $unsaved), 'the dialog knows which values were refused');
        $this->assertContains('smtp_host', explode(' ', $unsaved[1]), 'the server address is one of them');
        $this->assertContains('mail_mode', explode(' ', $unsaved[1]));
        $this->assertSame('smtp.refused.example', $page->field('smtp_host'), 'the refused value stands in its field');
        $this->assertStringContainsString('Confirm the change', $inside);
        $this->assertStringContainsString('These settings are especially protected.', $inside);

        // the form as the page printed it – the refused value is already the page's default, which the script alone cannot tell from a saved one:
        // saving again with no password is refused again and the dialog is open again, with the other reason
        $fields = BrowserForm::fields($page->body, self::SAVE);
        $this->assertSame('smtp.refused.example', $fields['smtp_host']);
        $stale->post(BrowserForm::action($page->body, self::SAVE), $fields);
        $this->assertSame('', $site->settingValue('smtp_host'), 'still not saved');
        $again = $stale->get(self::MAIL);
        [$tag, $inside] = $this->dialog($again->body, 'settings-proof');
        $this->assertStringContainsString(' open', $tag, 'no dead end: the dialog is open again');
        $this->assertStringContainsString('Confirm the change with your password or your passkey.', $inside);
        $this->assertSame('smtp.refused.example', $again->field('smtp_host'), 'and the refused value is still in its field');

        // the right password, typed in the dialog that came back, saves it – and the dialog stays shut afterwards
        $stale->post(BrowserForm::action($again->body, self::SAVE), BrowserForm::fields($again->body, self::SAVE, ['current_password' => $site->password]));
        $this->assertSame('smtp.refused.example', $site->settingValue('smtp_host'), 'with the password it is saved');
        $after = $stale->get(self::MAIL)->body;
        [$tag] = $this->dialog($after, 'settings-proof');
        $this->assertStringNotContainsString(' open', $tag);
        $this->assertStringNotContainsString('data-reauth-unsaved', $tag, 'nothing is unsaved any more');
        $site->setting('mail_mode', 'mail');
        $site->setting('smtp_host', '');
    }

    /** A typed secret is never written back into the page: after a refusal the field is empty again. */
    public function testARefusedSecretIsNotPrintedBack(): void
    {
        $stale = $this->stale();
        $this->saveMail($stale, ['mail_mode' => 'smtp', 'smtp_user' => 'someone', 'smtp_password' => 'a-secret-to-keep-out']);
        $body = $stale->get(self::MAIL)->body;
        $this->assertStringNotContainsString('a-secret-to-keep-out', $body, 'the password is not printed back');
        $this->assertSame(1, preg_match('/data-reauth-unsaved="([^"]*)"/', $body, $unsaved));
        $this->assertContains('smtp_password', explode(' ', $unsaved[1]), 'but the next save still asks, as it was refused');
        $this->assertContains('smtp_user', explode(' ', $unsaved[1]));
    }

    /** A signed-in person with a recent proof is not asked: the dialog stays shut and nothing is refused. */
    public function testSomeoneWhoJustSignedInIsNotAsked(): void
    {
        $site = $this->site();
        $page = $site->admin()->get(self::MAIL);
        [$tag] = $this->dialog($page->body, 'settings-proof');
        $this->assertStringNotContainsString(' open', $tag);
        $this->assertMatchesRegularExpression('/data-fresh="\d+"/', $tag, 'the page says how long the sign-in still counts');
        $fields = BrowserForm::fields($page->body, self::SAVE, ['mail_mode' => 'smtp', 'smtp_host' => 'smtp.fresh.example']);
        $site->admin()->post(BrowserForm::action($page->body, self::SAVE), $fields);
        $this->assertSame('smtp.fresh.example', $site->settingValue('smtp_host'), 'saved without a question');
        $site->setting('mail_mode', 'mail');
        $site->setting('smtp_host', '');
    }

    /** Other buttons of a settings form (restoring a backup) do not open the dialog of the settings. */
    public function testAnotherActionOfTheFormDoesNotOpenTheSettingsDialog(): void
    {
        $stale = $this->stale();
        $page = $stale->get('/admin.php?module=settings&tab=backups');
        $stale->post('/admin.php?module=settings&action=restore_backup', BrowserForm::fields($page->body, self::SAVE, ['file' => 'talea-none.sql']));
        [$tag] = $this->dialog($stale->get('/admin.php?module=settings&tab=backups')->body, 'settings-proof');
        $this->assertStringNotContainsString(' open', $tag, 'the settings dialog saves settings, so a refused restore does not open it');
    }

    /* ---------- without JavaScript ---------- */

    public function testWithoutJavaScriptTheConfirmationStaysPossible(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $page = $stale->get(self::MAIL);

        // a browser without scripts never opens the dialog: the password field sits in <noscript>, after it, in the same form
        $this->assertSame(1, preg_match('/<noscript>(.*?)<\/noscript>/s', $page->body, $plain), 'the page has a fallback');
        $this->assertStringContainsString('name="current_password"', $plain[1], 'with the password field');
        $this->assertGreaterThan(strpos($page->body, 'id="settings-proof-dialog"'), strpos($page->body, '<noscript>'), 'after the dialog, so what is typed there is what the server reads');
        $without = BrowserForm::fields($page->body, self::SAVE, [], javascript: false);
        $with = BrowserForm::fields($page->body, self::SAVE, [], javascript: true);
        $this->assertSame('', $without['current_password']);
        $this->assertArrayHasKey('current_password', $with, 'a script-enabled browser sends the dialog\'s field');

        // one send with the changed server and the password typed into the fallback field
        $this->saveMail($stale, ['mail_mode' => 'smtp', 'smtp_host' => 'smtp.plain.example', 'current_password' => $site->password], javascript: false);
        $this->assertSame('smtp.plain.example', $site->settingValue('smtp_host'), 'it is saved without a script');

        // and a send without the password is refused, and the page that comes back has the dialog open (shown inline without a script)
        $this->saveMail($stale, ['smtp_host' => 'smtp.plain-two.example'], javascript: false);
        $this->assertSame('smtp.plain.example', $site->settingValue('smtp_host'));
        [$tag, $inside] = $this->dialog($stale->get(self::MAIL)->body, 'settings-proof');
        $this->assertStringContainsString(' open', $tag, 'the refusal brings the field back as an open dialog');
        $this->assertStringContainsString('name="current_password"', $inside);
        $site->setting('mail_mode', 'mail');
        $site->setting('smtp_host', '');
    }

    /* ---------- the pages that used to carry a fixed field ---------- */

    public function testNoPageKeepsAFixedPasswordFieldAndEveryDialogIsOnItsOwn(): void
    {
        $admin = $this->site()->admin();
        $pages = [
            'Settings → Mail' => self::MAIL,
            'Settings → General' => '/admin.php?module=settings&tab=general',
            'Settings → Analytics' => '/admin.php?module=settings&tab=analytics&service=custom-code',
            'Integrations' => '/admin.php?module=connectors',
            'Import and export' => '/admin.php?module=transfer',
            'New role' => '/admin.php?module=roles&action=new',
            'New user' => '/admin.php?module=users&action=new',
        ];
        foreach ($pages as $what => $path) {
            $page = $admin->get($path);
            $this->assertSame(200, $page->status, $what);
            $this->assertOnlyDialogs($page->body, $what);
            $this->assertStringContainsString('<noscript>', $page->body, "$what: a browser without scripts can still confirm");
            $this->assertStringNotContainsString('unless you signed in', $page->body, "$what: the sentence about the ten minutes is gone");
        }
    }

    /** A form with several services has one dialog for each, under its own ids, and a refusal opens only that one. */
    public function testEachConnectorFormHasADialogOfItsOwn(): void
    {
        $stale = $this->stale();
        $page = $stale->get('/admin.php?module=connectors');
        preg_match_all('/<dialog class="confirmation reauth" id="([^"]+)-dialog"/', $page->body, $found);
        $this->assertGreaterThan(1, count($found[1]), 'several connection forms');
        $this->assertSame(array_values(array_unique($found[1])), $found[1], 'every dialog has its own id');
        $one = BrowserForm::fields($page->body, 'connectors/save', ['service' => 'x']);
        $this->assertArrayHasKey('reauth_dialog', $one, 'the form says which dialog it belongs to');
    }

    public function testAProtectedFormSaysWhichDialogItBelongsTo(): void
    {
        $page = $this->site()->admin()->get(self::MAIL);
        $this->assertSame('settings-proof', BrowserForm::fields($page->body, self::SAVE)['reauth_dialog'], 'the hidden field names the dialog');
    }
}
