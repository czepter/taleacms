<?php

declare(strict_types=1);

namespace Talea\Tests\Site\AdminBuilder;

use Talea\Tests\Site\Support\Response;
use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** The builder's protection against losing changes: shared class versions and the form token after a new sign-in. */
#[Group('site')]
final class BuilderConflictsTest extends SiteTestCase
{
    private function pagePublicId(): string
    {
        return $this->site()->publicId('pages', (int) $this->site()->value("SELECT page_id FROM tl_pages WHERE slug = 'about-us'"));
    }

    /** What the editor is opened with. @return array<string, mixed> */
    private function editorData(): array
    {
        $body = $this->assertPage('/admin.php?module=pages&action=builder&id=' . $this->pagePublicId(), 200)->body;
        $this->assertSame(1, preg_match('~<script type="application/json" id="builder-data">(.*?)</script>~s', $body, $m));

        return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, string> $fields */
    private function classAction(array $fields): Response
    {
        return $this->adminPost('/admin.php?module=pages&action=build_class&id=' . $this->pagePublicId(), $fields);
    }

    /** A save of the class as the editor sends it, from the version it started with. */
    private function save(string $css, string $version, array $more = []): Response
    {
        return $this->classAction(['name' => 'promo', 'style' => '{"base":{"padding_y":"l","background":"surface"}}', 'css' => $css, 'version' => $version] + $more);
    }

    private function version(): string
    {
        return (string) $this->editorData()['classes']['promo']['version'];
    }

    private function assertConflict(Response $response, string $message): array
    {
        $this->assertSame(409, $response->status, $message . ': ' . $response->body);
        $json = (array) $response->json();
        $this->assertSame([false, true], [$json['ok'], $json['conflict']], $message);
        $this->assertNotSame('', (string) $json['error'], $message);

        return $json;
    }

    public function testAClassChangedBySomebodyElseIsNotOverwritten(): void
    {
        // a class the site does not have yet: the editor says so, and it is saved
        $created = $this->save('color: red', 'new');
        $this->assertSame(200, $created->status, $created->body);
        $mine = (string) $created->json()['classes']['promo']['version'];
        $this->assertSame($mine, $this->version(), 'the version of the answer is the one the editor is opened with');

        $next = $this->save('color: green', $mine);
        $this->assertSame(200, $next->status, 'the next save starts from the version the previous one returned: ' . $next->body);
        $mine = (string) $next->json()['classes']['promo']['version'];

        $this->assertSame(200, $this->save('color: blue', '')->status, 'without a version there is no check');
        $theirs = $this->version();
        $this->assertNotSame($mine, $theirs);

        $conflict = $this->assertConflict($this->save('color: gray', $mine), 'a stale version');
        $this->assertSame($theirs, $conflict['version']);
        $this->assertStringContainsString('blue', $conflict['classes']['promo']['css'], 'the newer version comes with the answer');
        $this->assertStringContainsString('blue', $this->editorData()['classes']['promo']['css'], 'nothing was written');
        $this->assertConflict($this->save('color: gray', 'new'), 'a class somebody else created meanwhile');
        $this->assertConflict($this->classAction(['name' => 'promo', 'delete' => '1', 'version' => $mine]), 'deleting a changed class');
        $this->assertConflict($this->classAction(['name' => 'promo', 'new_name' => 'promo-wide', 'version' => $mine]), 'renaming a changed class');
        $this->assertSame(200, $this->save('color: gray', $mine, ['overwrite' => '1'])->status, 'overwrite');
        $this->assertSame(200, $this->save('color: navy', $this->version())->status, 'the current version');
    }

    public function testTheVersionSurvivesPublishingTheLook(): void
    {
        $before = $this->version();
        $this->adminPost('/admin.php?module=appearance&action=publish_look', [], '/admin.php?module=appearance');
        $this->assertSame($before, $this->version(), 'the same class, now stored in the table');
        $this->assertSame(200, $this->save('color: teal', $before)->status);
    }

    public function testRenameAndDeleteWithTheCurrentVersion(): void
    {
        $renamed = $this->classAction(['name' => 'promo', 'new_name' => 'promo-wide', 'version' => $this->version()]);
        $this->assertSame(200, $renamed->status, $renamed->body);
        $version = (string) $renamed->json()['classes']['promo-wide']['version'];

        // the old name is gone: a save that started from it is a conflict, not a new class
        $gone = $this->assertConflict($this->save('color: red', $version), 'a class removed meanwhile');
        $this->assertSame('new', $gone['version']);
        $this->assertSame(200, $this->classAction(['name' => 'promo-wide', 'delete' => '1', 'version' => $version])->status);
        $this->assertArrayNotHasKey('promo-wide', $this->editorData()['classes']);
    }

    public function testTheTokenEndpointNamesTheAccountAndAnOldTokenStaysRefused(): void
    {
        $old = $this->site()->csrf();
        $account = (string) $this->site()->value("SELECT public_id FROM tl_users WHERE username = 'admin'");
        $this->assertSame($account, $this->editorData()['account'], 'the editor knows the account it was opened with');
        $token = (array) $this->site()->admin()->get('/admin.php?action=token')->json();
        $this->assertSame([$old, $account], [$token['csrf'], $token['user']]);

        $this->adminPost('/admin.php?action=logout');
        $signedOut = $this->site()->admin()->get('/admin.php?action=token');
        $this->assertSame('signed-out', $signedOut->headers['x-talea-refused'] ?? null, 'the sign-in page says what it is');
        $this->site()->signIn($this->site()->admin());

        $draft = $this->site()->value('SELECT build_draft FROM tl_pages WHERE slug = ?', ['about-us']);
        $refused = $this->site()->admin()->post('/admin.php?module=pages&action=build_save&id=' . $this->pagePublicId(), ['_csrf' => $old, 'build' => '{"v":1,"children":[]}']);
        $this->assertSame(400, $refused->status, 'a token of the ended session stays refused');
        $this->assertSame('form-token', $refused->headers['x-talea-refused'] ?? null);
        $this->assertStringContainsString('The form has expired', $refused->body);
        $this->assertSame($draft, $this->site()->value('SELECT build_draft FROM tl_pages WHERE slug = ?', ['about-us']), 'and nothing was done');
    }

    public function testAnotherAccountSignedInToTheSameSessionGetsItsOwnToken(): void
    {
        $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'name' => 'Second', 'username' => 'second', 'password' => $this->site()->password, 'admin' => 1], '/admin.php?module=users&action=new');
        $browser = $this->site()->client('shared');
        $this->site()->signIn($browser);
        $token = $this->site()->csrf($browser);
        $save = fn (string $text) => $browser->post('/admin.php?module=pages&action=build_save&id=' . $this->pagePublicId(), ['_csrf' => $token,
            'build' => '{"v":1,"children":[{"id":"sek1","type":"section","children":[{"id":"nad1","type":"heading","content":{"text":"' . $text . '"}}]}]}']);
        $draft = fn (): string => (string) $this->site()->value('SELECT build_draft FROM tl_pages WHERE slug = ?', ['about-us']);
        // the sign-in ends while the session lives on, as after the idle limit or a changed password
        $expire = fn (string $user) => $this->site()->exec('UPDATE tl_users SET session_epoch = session_epoch + 1 WHERE username = ?', [$user]);

        $expire('admin');
        $this->site()->signIn($browser);
        $this->assertSame(200, $save('Same person')->status, 'the same person keeps the token: the open page goes on');

        $expire('admin');
        $this->site()->signIn($browser, 'second');
        $before = $draft();
        $refused = $save('Under another name');
        $this->assertSame(400, $refused->status, 'the token of the first account is not accepted under the second');
        $this->assertSame('form-token', $refused->headers['x-talea-refused'] ?? null);
        $this->assertSame($before, $draft(), 'and nothing was done');
        $this->assertNotSame($token, $this->site()->csrf($browser));
    }
}
