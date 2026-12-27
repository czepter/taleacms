<?php

declare(strict_types=1);

namespace Talea\Tests\Site\SiteMoveSecurity;

use PHPUnit\Framework\Attributes\Group;
use Talea\Admin\Modules\Roles;
use Talea\Tests\Site\Support\BrowserForm;
use Talea\Tests\Site\Support\Http;
use Talea\Tests\Site\Support\SiteTestCase;

/**
 * A refused confirmation is shown once, by the page that answers it, and by no later page (TALEA-160): a form that is opened afresh never
 * carries an old refusal, and a right password that meets a field error shows the field error, not the old "password is not correct".
 */
#[Group('site')]
final class ReauthRefusalTest extends SiteTestCase
{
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

    private function open(string $html, string $id): bool
    {
        $this->assertSame(1, preg_match('/<dialog class="confirmation reauth" id="' . preg_quote($id, '/') . '-dialog"([^>]*)>/', $html, $m), "the page has the dialog $id");

        return str_contains($m[1], ' open');
    }

    /* ---------- a form opened afresh shows no old refusal ---------- */

    public function testANewUserFormOpenedAfreshShowsNoOldRefusal(): void
    {
        $stale = $this->stale();
        $page = $stale->get('/admin.php?module=users&action=new');
        $fields = BrowserForm::fields($page->body, '/users/save', ['name' => 'Fresh editor', 'username' => 'fresh-editor', 'email' => 'fresh-editor@example.test', 'password' => 'a-long-enough-password', 'admin' => '1', 'current_password' => 'not-the-password']);
        $answer = $stale->post(BrowserForm::action($page->body, '/users/save'), $fields);
        $this->assertTrue($this->open($answer->body, 'user-confirm'), 'the answer to the refusal has the dialog open');
        $this->assertStringContainsString('The password is not correct.', $answer->body);

        $fresh = $stale->get('/admin.php?module=users&action=new')->body;
        $this->assertFalse($this->open($fresh, 'user-confirm'), 'a form opened afresh has its dialog shut');
        $this->assertStringNotContainsString('The password is not correct.', $fresh);
        $this->assertStringNotContainsString('Confirm the change with your password', $fresh);
    }

    public function testANewRoleFormOpenedAfreshShowsNoOldRefusal(): void
    {
        $stale = $this->stale();
        $page = $stale->get('/admin.php?module=roles&action=new');
        $answer = $stale->post(BrowserForm::action($page->body, '/roles/save'), ['_csrf' => $page->csrf(), 'role_id' => '0', 'name' => 'Everything', 'modules' => array_keys(Roles::configurable()), 'reauth_dialog' => 'role-confirm', 'current_password' => 'not-the-password']);
        $this->assertTrue($this->open($answer->body, 'role-confirm'), 'the answer to the refusal has the dialog open');

        $fresh = $stale->get('/admin.php?module=roles&action=new')->body;
        $this->assertFalse($this->open($fresh, 'role-confirm'), 'a form opened afresh has its dialog shut');
        $this->assertStringNotContainsString('The password is not correct.', $fresh);
    }

    public function testARefusalIsShownByTheNextPageOnlyAndByNoLaterOne(): void
    {
        $stale = $this->stale();
        $page = $stale->get('/admin.php?module=settings&tab=mail');
        $stale->post(BrowserForm::action($page->body, '/settings/save'), BrowserForm::fields($page->body, '/settings/save', ['mail_mode' => 'smtp', 'smtp_host' => 'smtp.once.example', 'current_password' => 'not-the-password']));
        $stale->get('/admin.php'); // the person goes somewhere else first (a page without that dialog) ...
        $later = $stale->get('/admin.php?module=settings&tab=mail')->body; // ... and comes back
        $this->assertFalse($this->open($later, 'settings-proof'), 'the old refusal is gone');
        $this->assertStringNotContainsString('The password is not correct.', $later);
    }

    public function testTheRefusalIsStillShownByThePageThatFollowsIt(): void
    {
        $stale = $this->stale();
        $page = $stale->get('/admin.php?module=settings&tab=mail');
        $stale->post(BrowserForm::action($page->body, '/settings/save'), BrowserForm::fields($page->body, '/settings/save', ['mail_mode' => 'smtp', 'smtp_host' => 'smtp.next.example', 'current_password' => 'not-the-password']));
        $this->assertTrue($this->open($stale->get('/admin.php?module=settings&tab=mail')->body, 'settings-proof'), 'the page that follows the refusal opens the dialog with the reason');
        $this->assertFalse($this->open($stale->get('/admin.php?module=settings&tab=mail')->body, 'settings-proof'), 'and the one after it does not');
    }

    public function testABackgroundRequestDoesNotUseUpTheRefusalBeforeThePageShowsIt(): void
    {
        $stale = $this->stale();
        $page = $stale->get('/admin.php?module=settings&tab=mail');
        $stale->post(BrowserForm::action($page->body, '/settings/save'), BrowserForm::fields($page->body, '/settings/save', ['mail_mode' => 'smtp', 'smtp_host' => 'smtp.tab.example', 'current_password' => 'not-the-password']));
        // another tab asks for the token and the counts in the background (a script's fetch: Sec-Fetch-Dest "empty") ...
        foreach (['/admin.php?action=token', '/admin.php?action=waiting', '/admin.php?action=token'] as $path) {
            $stale->get($path, ['Sec-Fetch-Dest: empty', 'Sec-Fetch-Mode: cors', 'Sec-Fetch-Site: same-origin']);
        }
        // ... and the page the person was sent to still shows the reason
        $shown = $stale->get('/admin.php?module=settings&tab=mail', ['Sec-Fetch-Dest: document', 'Sec-Fetch-Mode: navigate', 'Sec-Fetch-Site: same-origin'])->body;
        $this->assertTrue($this->open($shown, 'settings-proof'), 'the refusal survives background requests');
        // a real page view after it still ends it
        $this->assertFalse($this->open($stale->get('/admin.php?module=settings&tab=mail', ['Sec-Fetch-Dest: document'])->body, 'settings-proof'));
    }

    /* ---------- the right password meets a field error ---------- */

    public function testTheRightPasswordShowsTheFieldErrorAndNoPasswordError(): void
    {
        $site = $this->site();
        $stale = $this->stale();
        $page = $stale->get('/admin.php?module=users&action=new');
        $wrong = BrowserForm::fields($page->body, '/users/save', ['name' => 'Typed editor', 'username' => 'typed-editor', 'email' => 'typed-editor@example.test', 'password' => 'a-long-enough-password', 'admin' => '1', 'current_password' => 'not-the-password']);
        $answer = $stale->post(BrowserForm::action($page->body, '/users/save'), $wrong);
        $this->assertTrue($this->open($answer->body, 'user-confirm'));

        // the answer never prints the new person's password back: with the right password the form comes with that field empty
        $again = BrowserForm::fields($answer->body, '/users/save', ['current_password' => $site->password]);
        $this->assertSame('', $again['password'], 'the typed password is not printed back');
        $second = $stale->post(BrowserForm::action($answer->body, '/users/save'), $again);
        $this->assertStringContainsString('The password must be at least 10 characters long.', $second->body, 'the real error of the field is there');
        $this->assertFalse($this->open($second->body, 'user-confirm'), 'the dialog does not claim a wrong password');
        $this->assertStringNotContainsString('The password is not correct.', $second->body);
        $this->assertSame(0, (int) $site->value("SELECT COUNT(*) FROM tl_users WHERE username = 'typed-editor'"));
    }

    /* ---------- the title ---------- */

    public function testTheDialogsOfUsersAndRolesHaveTheTitleOfAnAction(): void
    {
        $stale = $this->stale();
        foreach (['/admin.php?module=users&action=new' => 'user-confirm', '/admin.php?module=roles&action=new' => 'role-confirm'] as $url => $id) {
            $html = $stale->get($url)->body;
            $this->assertSame(1, preg_match('/id="' . $id . '-title">([^<]*)</', $html, $m));
            $this->assertSame('Confirm the action', $m[1], $url);
        }
    }
}
