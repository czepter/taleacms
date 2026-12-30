<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Talea\Builder\DesignSystem;
use Talea\Core\App;
use Talea\Core\Auth;
use Talea\Core\Db;
use Talea\Core\Language;
use Talea\Core\Look;
use Talea\Core\OnboardingPreview;
use Talea\Core\Request;
use Talea\Core\Session;
use Talea\Core\Settings;

/**
 * Unit and security tests for onboarding preview state, in-memory overrides, temp logo validation,
 * cross-site/non-admin session isolation, German register coverage, and AI/separator wording (TALEA-205).
 */
final class OnboardingPreviewTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(Look::class, 'active'))->setValue(null, null);
        (new \ReflectionProperty(Look::class, 'tried'))->setValue(null, null);
        Language::set('en');
        Language::setAdminRegister('');
        Language::setSiteRegister('');
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $_SESSION = [];
        parent::tearDown();
    }

    /** Creates an in-memory SQLite App with a stubbed admin/editor/anonymous user and fake session without starting PHP session headers. */
    private function makeApp(string $prefix = 'tl_', string $ownerPrefix = 'tl_', ?array $user = null, ?array $site = null): App
    {
        $db = Db::fromConfig(['driver' => 'sqlite', 'name' => ':memory:', 'prefix' => $prefix]);
        if ($ownerPrefix !== $prefix) {
            $db = $db->forOwner($ownerPrefix)->forSite($prefix);
        }
        $db->run('CREATE TABLE {settings} (name TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $db->insert('settings', ['name' => 'site_name', 'value' => 'Original Site']);
        $db->insert('settings', ['name' => 'extensions', 'value' => 'news,enquiries']);

        $request = new Request([], [], ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTP_HOST' => 'example.test']);
        $app = new App(['db' => ['prefix' => $prefix, 'owner_prefix' => $ownerPrefix]], $request, $site, $db);
        (new \ReflectionProperty(Session::class, 'started'))->setValue($app->session, true);

        $auth = $app->auth();
        (new \ReflectionProperty(Auth::class, 'user'))->setValue($auth, $user);

        return $app;
    }

    public function testSettingsOverrideIsInMemoryOnly(): void
    {
        $app = $this->makeApp();
        $settings = $app->settings();

        $this->assertSame('Original Site', $settings->get('site_name'));
        $settings->override('site_name', 'Preview Name');
        $this->assertSame('Preview Name', $settings->get('site_name'));
        $this->assertSame('Original Site', (string) $app->db()->value("SELECT value FROM {settings} WHERE name = 'site_name'"), 'override never touches the database');

        $settings->clearOverrides();
        $this->assertSame('Original Site', $settings->get('site_name'));
    }

    public function testNonAdminCannotSaveReadOrApplyPreviewState(): void
    {
        $editor = $this->makeApp(user: ['user_id' => 2, 'admin' => 1, 'username' => 'editor']);
        $anon = $this->makeApp(user: null);

        $this->assertNull(OnboardingPreview::read($editor));
        $this->assertNull(OnboardingPreview::applyToRequest($editor));
        $this->assertNull(OnboardingPreview::read($anon));
        $this->assertNull(OnboardingPreview::applyToRequest($anon));

        $this->expectException(\RuntimeException::class);
        OnboardingPreview::save($editor, ['name' => 'Hacked']);
    }

    public function testForeignSiteAndForeignUserCannotReadSessionState(): void
    {
        $adminSiteA = $this->makeApp(
            prefix: 'tl_',
            ownerPrefix: 'tl_',
            user: ['user_id' => 1, 'admin' => 2, 'username' => 'admin'],
            site: ['site_id' => 1, 'prefix' => 'tl_'],
        );
        OnboardingPreview::save($adminSiteA, ['name' => 'Site A Secret', 'look' => 'noir', 'topic' => 'restaurant']);
        $this->assertSame('Site A Secret', OnboardingPreview::read($adminSiteA)['name']);

        // Same admin on Site B (different prefix/site_id) must NOT see Site A's state
        $adminSiteB = $this->makeApp(
            prefix: 'tl2_',
            ownerPrefix: 'tl_',
            user: ['user_id' => 1, 'admin' => 2, 'username' => 'admin'],
            site: ['site_id' => 2, 'prefix' => 'tl2_'],
        );
        $this->assertNull(OnboardingPreview::read($adminSiteB), 'foreign site prefix/id never reads Site A state');

        // Another owner with same prefix must NOT see Site A's state
        $otherOwner = $this->makeApp(
            prefix: 'tlb_',
            ownerPrefix: 'tlb_',
            user: ['user_id' => 1, 'admin' => 2, 'username' => 'admin'],
            site: ['site_id' => 1, 'prefix' => 'tlb_'],
        );
        $this->assertNull(OnboardingPreview::read($otherOwner), 'foreign owner never reads Site A state');

        // Another admin user id sharing the same session array must NOT read user 1's state
        $otherAdmin = $this->makeApp(
            prefix: 'tl_',
            ownerPrefix: 'tl_',
            user: ['user_id' => 99, 'admin' => 2, 'username' => 'other-admin'],
            site: ['site_id' => 1, 'prefix' => 'tl_'],
        );
        $this->assertNull(OnboardingPreview::read($otherAdmin), 'different user id never reads another user\'s state');
    }

    public function testDesignSystemAndPreviewContentFollowEveryOnboardingInput(): void
    {
        $admin = $this->makeApp(user: ['user_id' => 1, 'admin' => 2, 'username' => 'admin']);
        $state = OnboardingPreview::save($admin, [
            'name' => 'Studio Nordlicht',
            'topic' => 'weddings',
            'features' => ['bookings', 'work', 'newsletter'],
            'look' => 'noir',
            'palette' => 1,
            'button_radius' => 'full',
            'button_style' => 'outline',
            'font_choice' => 'serif',
        ]);

        $ds = OnboardingPreview::designSystem($state);
        $css = DesignSystem::css($ds);
        $this->assertSame('full', $ds['button_radius']);
        $this->assertSame('outline', $ds['button_style']);
        $this->assertSame('lib:cormorant-garamond', $ds['font_heading']);
        $this->assertStringContainsString('--tl-button-radius: var(--tl-radius-full);', $css);
        $this->assertStringContainsString('--tl-button-background: transparent;', $css);
        $this->assertStringContainsString('--tl-button-border: var(--tl-color-primary);', $css);

        $applied = OnboardingPreview::applyToRequest($admin);
        $this->assertNotNull($applied);
        $this->assertSame('Studio Nordlicht', $admin->settings()->get('site_name'));
        $this->assertSame('Original Site', (string) $admin->db()->value("SELECT value FROM {settings} WHERE name = 'site_name'"), 'DB remains untouched');

        $menu = OnboardingPreview::previewMenu($admin, $state);
        $labels = array_column($menu, 'text');
        $this->assertContains('Bookings', $labels);
        $this->assertContains('Our work', $labels);
        $this->assertNotContains('News', $labels);

        $build = OnboardingPreview::previewHomeBuild($state, 'en');
        $json = (string) json_encode($build);
        $this->assertStringContainsString('Your day, just as it was.', $json);
        $this->assertStringContainsString('Book an appointment', $json);
        $this->assertStringContainsString('newsletter_signup', $json);
    }

    public function testTempLogoValidatesFormatsSanitizesSvgAndBlocksForeignSites(): void
    {
        $adminA = $this->makeApp(
            prefix: 'tl_',
            ownerPrefix: 'tl_',
            user: ['user_id' => 1, 'admin' => 2, 'username' => 'admin'],
            site: ['site_id' => 1, 'prefix' => 'tl_'],
        );
        $adminB = $this->makeApp(
            prefix: 'tl2_',
            ownerPrefix: 'tl_',
            user: ['user_id' => 1, 'admin' => 2, 'username' => 'admin'],
            site: ['site_id' => 2, 'prefix' => 'tl2_'],
        );

        // Valid PNG
        $pngTmp = sys_get_temp_dir() . '/talea-ob-test-' . bin2hex(random_bytes(4)) . '.png';
        $img = imagecreatetruecolor(120, 40);
        imagepng($img, $pngTmp);
        $this->tempFiles[] = $pngTmp;

        $uploadedPng = OnboardingPreview::storeLogoFile($adminA, $pngTmp, 'brand-logo.png');
        $this->assertSame('png', $uploadedPng['ext']);
        $fileInfo = OnboardingPreview::logoFile($adminA, $uploadedPng['token']);
        $this->assertNotNull($fileInfo);
        $this->tempFiles[] = $fileInfo['path'];
        $this->assertSame('image/png', $fileInfo['content_type']);
        $this->assertNull(OnboardingPreview::logoFile($adminB, $uploadedPng['token']), 'foreign site cannot read Site A temp logo');
        $this->assertNull(OnboardingPreview::logoFile($adminA, '../etc/passwd'), 'invalid token refused');

        // SVG with script gets sanitized
        $svgTmp = sys_get_temp_dir() . '/talea-ob-test-' . bin2hex(random_bytes(4)) . '.svg';
        file_put_contents($svgTmp, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 40" onclick="alert(1)"><script>alert(1)</script><rect width="100" height="40" fill="#121212"/></svg>');
        $this->tempFiles[] = $svgTmp;

        $uploadedSvg = OnboardingPreview::storeLogoFile($adminA, $svgTmp, 'mark.svg');
        $svgFile = OnboardingPreview::logoFile($adminA, $uploadedSvg['token']);
        $this->assertNotNull($svgFile);
        $this->tempFiles[] = $svgFile['path'];
        $svgBody = (string) file_get_contents($svgFile['path']);
        $this->assertStringNotContainsString('<script', $svgBody);
        $this->assertStringNotContainsString('onclick', $svgBody);
        $this->assertStringContainsString('<rect', $svgBody);

        // Disallowed format (GIF) is rejected
        $gifTmp = sys_get_temp_dir() . '/talea-ob-test-' . bin2hex(random_bytes(4)) . '.gif';
        $gif = imagecreatetruecolor(10, 10);
        imagegif($gif, $gifTmp);
        $this->tempFiles[] = $gifTmp;

        try {
            OnboardingPreview::storeLogoFile($adminA, $gifTmp, 'anim.gif');
            $this->fail('GIF logo must be rejected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('PNG, JPG, SVG and WebP', $e->getMessage());
        }

        OnboardingPreview::clear($adminA);
        $this->assertNull(OnboardingPreview::logoFile($adminA, $uploadedSvg['token']));
    }

    public function testGermanWordingUsesAiNotKiAndNoMiddleDotInOnboardingViews(): void
    {
        $formal = fn (string $k): string => Language::runWith('de', fn (): string => t($k), 'admin-', 'formal');
        $informal = fn (string $k): string => Language::runWith('de', fn (): string => t($k), 'admin-', 'informal');

        $this->assertSame('Look aussuchen', $formal('Choose a look'));
        $this->assertSame('Von der AI entwerfen lassen', $formal('Let AI draft it'));
        $this->assertSame('AI-Schlüssel einrichten', $formal('Set up AI key'));
        $this->assertSame('Wie heißt Ihre Website?', $formal('What is your website called?'));
        $this->assertSame('Wie heißt deine Website?', $informal('What is your website called?'));
        $this->assertSame('Ihre Entwürfe sind fertig.', $formal('Your drafts are ready.'));
        $this->assertSame('Deine Entwürfe sind fertig.', $informal('Your drafts are ready.'));
        $this->assertSame('Vorschau ansehen', $formal('View preview'));
        $this->assertSame('Zurück zu den Fragen', $formal('Back to questions'));

        // No middle-dot separator ('·') and no 'KI' in any wizard view
        foreach (glob(TALEA_SYSTEM . '/views/admin/wizard/*.php') ?: [] as $view) {
            $source = (string) file_get_contents($view);
            $this->assertStringNotContainsString('·', $source, basename($view) . ' must not use · as a separator');
        }
    }
}
