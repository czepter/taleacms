<?php

declare(strict_types=1);

namespace Talea\Tests\Site\MediaMenuMail;

use Talea\Tests\Site\Support\SiteTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Media, redirects, users and roles, custom fonts, statistics switch (was: section 28 of tools/test.sh). */
#[Group('site')]
final class MediaUsersTest extends SiteTestCase
{
    use Helpers;

    public function testSvgIsUploadedAndSanitised(): void
    {
        $svg = $this->site()->workDir('files') . '/logo.svg';
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 10" onload="alert(1)"><script>alert(2)</script><rect width="20" height="10" fill="red"/></svg>');
        $this->uploadMedia($this->makeJpeg('foto.jpg', 1600, 900, [200, 80, 40]));
        $this->uploadMedia($svg);

        $path = (string) $this->site()->value("SELECT image_path FROM tl_media WHERE image_path LIKE '%.svg' ORDER BY media_id DESC LIMIT 1");
        $this->assertNotSame('', $path, 'SVG is in the media library');
        $content = (string) file_get_contents($this->site()->path($path));
        $this->assertStringNotContainsString('onload', $content, 'SVG: the event handler is gone');
        $this->assertStringNotContainsString('<script', $content, 'SVG: the script is gone');
        $this->assertStringContainsString('<rect', $content, 'SVG: the picture stays');
    }

    public function testFileOverTheServerLimitGetsAClearMessage(): void
    {
        $bytes = static fn (string $v): int => (int) $v * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr(trim($v), -1))] ?? 1);
        $upload = $bytes((string) ini_get('upload_max_filesize'));
        $post = $bytes((string) ini_get('post_max_size'));
        if ($upload <= 0 || $upload + 4096 >= $post) {
            $this->markTestSkipped('upload_max_filesize is not below post_max_size (the old script skipped this check too).');
        }
        $file = $this->site()->workDir('files') . '/large.zip';
        file_put_contents($file, str_repeat("\0", $upload + 1024));
        $csrf = $this->site()->admin()->get('/admin.php?module=media')->csrf();

        $response = $this->site()->admin()->upload('/admin.php?module=media&action=upload&format=json', ['_csrf' => $csrf], ['files[]' => $file]);

        $this->assertMatchesRegularExpression('/[0-9,]+ MB at most/', $response->body, 'a file over the limit: the message names the limit in MB');
    }

    public function testReplaceKeepsTheAddressAndFocusIsSaved(): void
    {
        $ido = (int) $this->site()->value("SELECT media_id FROM tl_media WHERE image_path LIKE '%.jpg' ORDER BY media_id DESC LIMIT 1");
        $photo = (string) $this->site()->value('SELECT image_path FROM tl_media WHERE media_id = ?', [$ido]);
        $this->assertSame('', (string) $this->site()->value('SELECT name FROM tl_media WHERE media_id = ?', [$ido]), 'an uploaded image gets no alt text from its file name');

        $csrf = $this->site()->admin()->get('/admin.php?module=media')->csrf();
        $this->site()->admin()->upload('/admin.php?module=media&action=replace', ['_csrf' => $csrf, 'media_id' => $this->site()->publicId('media', $ido)], ['file' => $this->makeJpeg('nova.jpg', 800, 800, [20, 120, 200])]);
        $this->assertSame("$photo 800x800", $this->site()->value("SELECT CONCAT(image_path, ' ', image_width, 'x', image_height) FROM tl_media WHERE media_id = ?", [$ido]), 'replacing a file keeps the address and changes the size');

        // a damaged file: the old image, its variants and its row stay, the person is told why
        $files = fn (): array => array_map(fn (string $f): string => basename($f) . ' ' . sha1_file($f), glob($this->site()->path(substr($photo, 0, -4)) . '*') ?: []);
        $row = fn (): array => (array) $this->site()->rows('SELECT * FROM tl_media WHERE media_id = ?', [$ido]);
        [$filesBefore, $rowBefore] = [$files(), $row()];
        $broken = $this->site()->workDir('files') . '/broken.jpg';
        file_put_contents($broken, substr((string) file_get_contents($this->makeJpeg('cut.jpg', 100, 100, [1, 2, 3])), 0, 40));
        $refused = $this->site()->admin()->upload('/admin.php?module=media&action=replace', ['_csrf' => $csrf, 'media_id' => $this->site()->publicId('media', $ido)], ['file' => $broken]);
        $this->assertSame([$filesBefore, $rowBefore], [$files(), $row()], 'a failed replace changes neither the files nor the row');
        $this->assertMatchesRegularExpression('/damaged|Only JPG, PNG, WebP and GIF/', $this->site()->admin()->get($refused->redirect)->body, 'a failed replace says why');

        $this->adminPost('/admin.php?module=media&action=save', ['media_id' => $this->site()->publicId('media', $ido), 'name' => 'Foto', 'focus_x' => 20, 'focus_y' => 80], '/admin.php?module=media');
        $this->assertSame('20% 80%', $this->site()->value('SELECT focal_point FROM tl_media WHERE media_id = ?', [$ido]), 'the crop focus point');
    }

    public function testRedirectsAndChangelog(): void
    {
        $this->adminPost('/admin.php?module=redirects&action=save', ['from_path' => '/summer-event', 'to_path' => '/contacts', 'type' => 302], '/admin.php?module=redirects');
        $this->assertSame(302, $this->site()->client()->get('/summer-event')->status, 'a temporary redirect answers 302');
        $this->assertPage('/admin.php?module=redirects&search=summer-event', 200, 'summer-event', message: 'searching the redirects');
        $redirect = (string) $this->site()->value("SELECT public_id FROM tl_redirects WHERE from_path = 'summer-event'");
        $this->assertPage('/admin.php?module=redirects&edit=' . $redirect, 200, ['value="/summer-event"', 'value="/contacts"', 'value="302" selected', '<form id="redirect-delete"'], message: 'a redirect is edited on its own page');
        $refused = $this->adminPost('/admin.php?module=redirects&action=save', ['redirect_id' => $redirect, 'from_path' => '/summer-event', 'to_path' => 'not a path'], '/admin.php?module=redirects&edit=' . $redirect);
        $this->assertStringContainsString('edit=' . $redirect, $refused->redirect, 'a refused save goes back to the form');
        $this->assertSame('contacts', $this->site()->value("SELECT to_path FROM tl_redirects WHERE from_path = 'summer-event'"), 'a refused save changes nothing');
        $this->assertPage('/admin.php?module=changelog&area=pages', 200, 'Change log', message: 'changelog with a filter');
    }

    public function testInvitedUserAndCustomRole(): void
    {
        $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'username' => 'pozvany', 'email' => 'pozvany@example.cz', 'admin' => 2, 'invite' => 1], '/admin.php?module=users');
        $this->assertSame('1', (string) $this->site()->value("SELECT reset_token_hash <> '' AND reset_sent_at > NOW() FROM tl_users WHERE username = 'pozvany'"), 'an invited user has a link to set the password with a longer validity');

        $this->adminPost('/admin.php?module=roles&action=save', ['role_id' => 0, 'name' => 'Salesperson', 'level' => 0, 'modules' => ['enquiries', 'collections']], '/admin.php?module=roles');
        $idr = (int) $this->site()->value('SELECT MAX(role_id) FROM tl_role');
        $this->adminPost('/admin.php?module=users&action=save', ['user_id' => 0, 'username' => 'obchodnik', 'password' => $this->site()->password, 'admin' => "r$idr"], '/admin.php?module=users');
        $this->assertSame('collections,enquiries', $this->site()->value("SELECT GROUP_CONCAT(p.module ORDER BY p.module) FROM tl_users u JOIN tl_user_permissions p ON p.user_id = u.user_id WHERE u.username = 'obchodnik' AND u.role = ?", [$idr]), 'a custom role gives the user its sections');

        $this->adminPost('/admin.php?module=roles&action=save', ['role_id' => $idr, 'name' => 'Salesperson', 'level' => 1, 'modules' => ['enquiries']], '/admin.php?module=roles');
        $this->assertSame('1:enquiries', $this->site()->value("SELECT CONCAT(u.admin, ':', GROUP_CONCAT(p.module)) FROM tl_users u JOIN tl_user_permissions p ON p.user_id = u.user_id WHERE u.username = 'obchodnik' GROUP BY u.user_id"), 'a change of the role reaches its members');
        $this->assertPage('/admin.php?module=roles', 200, 'Salesperson', message: 'role overview');
        $this->assertPage('/admin.php?module=users', 200, 'Salesperson', message: 'users show the custom role');
    }

    public function testRequiredTwoFactorLetsOnlyMyAccountThrough(): void
    {
        $this->site()->setting('require_2fa', 'admins');
        $response = $this->site()->admin()->get('/admin.php?module=pages');
        $this->site()->setting('require_2fa', '');

        $this->assertSame(302, $response->status, 'required 2FA redirects');
        $this->assertStringContainsString('/admin/account', $response->redirect, 'required two-factor sign-in lets only My account through');
    }

    public function testTurningOnTwoFactorShowsQrCodeAndKey(): void
    {
        $details = $this->site()->admin()->get('/admin.php?action=account');
        $this->assertStringContainsString('name="op" value="profile"', $details->body, 'My account opens on its details');
        $this->assertStringNotContainsString('name="op" value="totp_start"', $details->body, 'each screen of My account shows only its own forms');
        $this->assertStringContainsString('class="menu-title"', $details->body, 'My account lists its screens in the sidebar');

        $started = $this->adminPost('/admin.php?action=account', ['op' => 'totp_start', 'current_password' => $this->site()->password], '/admin.php?action=account');
        $this->assertStringContainsString('class="totp-key"', $started->body, 'a form answers on its own screen, whatever the address said');
        $page = $this->site()->admin()->get('/admin.php?action=account&tab=sign-in');
        $this->assertMatchesRegularExpression('~account\?tab=sign-in" aria-current="page"~', $page->body, 'the sidebar marks the open screen');

        $this->assertStringContainsString('<svg class="qr"', $page->body, 'the QR code');
        $this->assertStringContainsString('class="totp-key"', $page->body, 'the key for manual entry');
    }

    public function testCustomFontFromMedia(): void
    {
        $design = json_decode((string) $this->site()->value("SELECT value FROM tl_settings WHERE name = 'design_system'"), true) ?: []; // the JSON is merged in PHP: JSON_SET/JSON_OBJECT are MySQL-only
        $design['custom_fonts'] = [['name' => 'Brand Sans', 'file' => 'media/2026/01/brand.woff2', 'bold' => '']];
        $design['font_heading'] = 'custom-1';
        $this->site()->exec("UPDATE tl_settings SET value = ? WHERE name = 'design_system'", [json_encode($design)]);
        $this->site()->clearPageCache();

        $page = $this->site()->client()->get('/contact');

        $this->assertStringContainsString('@font-face { font-family: "Brand Sans"; src: url("/media/2026/01/brand.woff2")', $page->body, 'custom font face');
        $this->assertStringContainsString('--tl-font-heading: "Brand Sans"', $page->body, 'custom font as the heading font');
    }

    public function testStatisticsSwitch(): void
    {
        $this->site()->client()->get('/contact');
        $this->assertSame('0', (string) $this->site()->value('SELECT COUNT(*) FROM tl_stats_pages'), 'a request that only renders the page counts nothing');
        $this->countView($this->site()->client(), '/contact');
        $this->assertSame('1', (string) $this->site()->value('SELECT COUNT(*) > 0 FROM tl_stats_pages'), 'statistics by page');
        $views = (string) $this->site()->value('SELECT SUM(views) FROM tl_stats_pages');
        $this->countView($this->site()->admin(), '/about-us');
        $this->assertSame($views, (string) $this->site()->value('SELECT SUM(views) FROM tl_stats_pages'), 'a signed-in user is not counted');

        // a phone number or e-mail anywhere on the page keeps web.js for the click counter while the statistics are on – off, the page does without it
        $this->statsFeature(false);
        $aboutUs = $this->site()->client()->get('/about-us')->body;
        $this->assertSame([false, false], [str_contains($aboutUs, 'image/web.js'), str_contains($aboutUs, 'image/forms.js')], 'web.js and forms.js only where they are needed (a page without a form)');
        $this->assertPage('/admin.php?module=settings&tab=analytics', 200, [], message: '3.2: Analytics tab with the feature off');
        $off = $this->site()->admin()->get('/admin.php?module=settings&tab=analytics');
        $this->assertMatchesRegularExpression('~Built-in statistics</span></td>\s*<td><span class="status status-off">Off~', $off->body, '3.2: with the Statistics feature off the Analytics overview says so and links to Features');

        $this->statsFeature(true);
        $on = $this->assertPage('/admin.php?module=settings&tab=analytics', 200, '/admin/extensions', message: '3.2: the Analytics tab links to Features');
        $this->assertStringNotContainsString('name="stats"', $on->body, '3.2: one switch for the statistics – no second checkbox');
    }

    /** Settings → Analytics: an overview, a page per service with only its fields, the "Connect a service" wizard. */
    public function testAnalyticsServicePagesAndWizard(): void
    {
        $overview = $this->assertPage('/admin.php?module=settings&tab=analytics', 200, ['Connect a service', 'service=umami&amp;connect=1', 'Measure advertising (remarketing)']);
        $this->assertStringNotContainsString('name="ga4_id"', $overview->body, 'the overview has no fields');
        $this->assertStringContainsString('aria-current="page">Analytics</a>', $overview->body, 'the menu: Analytics is the overview');

        $umami = $this->assertPage('/admin.php?module=settings&tab=analytics&service=umami', 200, ['name="umami_id"', 'name="hosting"', 'aria-current="page">Umami</a>']);
        $this->assertStringNotContainsString('name="ga4_id"', $umami->body, "a service's page shows only its own fields");
        $this->assertPage('/admin.php?module=settings&tab=analytics&service=connect', 200, ['aria-current="step"', 'service=meta-pixel&amp;connect=1'], message: 'the wizard: choose');
        $connect = $this->assertPage('/admin.php?module=settings&tab=analytics&service=meta-pixel&connect=1', 200, ['name="meta_pixel_id"', 'name="connect" value="1"'], message: 'the wizard: connect');
        $this->assertStringNotContainsString('name="google_ads_id"', $connect->body, 'the wizard connects one pixel');

        $done = $this->adminPost('/admin.php?module=settings&action=save', ['tab' => 'analytics', 'service' => 'meta-pixel', 'connect' => '1', 'meta_pixel_id' => '1234567890']);
        $this->assertStringContainsString('connected=1', $done->redirect, 'the wizard ends on its summary');
        $this->assertSame(['1234567890', ''], [$this->site()->settingValue('meta_pixel_id'), $this->site()->settingValue('ga4_id')], 'only the posted field is saved');
        $this->assertPage('/admin.php?module=settings&tab=analytics&service=meta-pixel&connected=1', 200, ['Meta Pixel is connected.', 'the bar and the cookie table name it']);

        $this->adminPost('/admin.php?module=settings&action=save', ['tab' => 'analytics', 'service' => 'umami', 'hosting' => 'cloud', 'umami_id' => '94db1cb1-74f4-4a40-ad6c-962362670409', 'umami_url' => 'https://umami.example.com/']);
        $this->assertSame(['94db1cb1-74f4-4a40-ad6c-962362670409', ''], [$this->site()->settingValue('umami_id'), $this->site()->settingValue('umami_url')], 'Umami Cloud: no address of an own installation');
        $this->adminPost('/admin.php?module=settings&action=save', ['tab' => 'analytics', 'service' => 'umami', 'disconnect' => '1', 'umami_id' => '94db1cb1-74f4-4a40-ad6c-962362670409']);
        $this->adminPost('/admin.php?module=settings&action=save', ['tab' => 'analytics', 'service' => 'pixels', 'meta_pixel_id' => '']);
        $this->assertSame(['', ''], [$this->site()->settingValue('umami_id'), $this->site()->settingValue('meta_pixel_id')], 'Disconnect empties the service; the pixels page saves its fields');
    }

    /** The Statistics feature is the only switch of the built-in statistics; cached pages go with it. */
    private function statsFeature(bool $on): void
    {
        $list = array_values(array_filter(explode(',', $this->site()->settingValue('extensions')), static fn (string $e): bool => $e !== '' && $e !== 'stats'));
        $on && $list[] = 'stats';
        $this->site()->setting('extensions', implode(',', $list));
        $this->site()->clearPageCache();
    }
}
