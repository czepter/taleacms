<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

/** TALEA-205: the admin and installer self-host Schibsted Grotesk (OFL 1.1), never load fonts from third parties. */
final class AdminFontTest extends TestCase
{
    public function testAdminFontCssAndAssetsAreSelfHostedSchibstedGrotesk(): void
    {
        $fontsCss = (string) file_get_contents(TALEA_ROOT . '/image/fonts.css');
        $this->assertStringContainsString('font-family: "Schibsted Grotesk";', $fontsCss);
        $this->assertStringNotContainsString('Bricolage', $fontsCss);
        $this->assertDoesNotMatchRegularExpression('~https?://|//|fonts\.googleapis|fonts\.gstatic~i', $fontsCss);

        preg_match_all('/url\("([^"]+)"\)/', $fontsCss, $matches);
        $files = $matches[1];
        $this->assertCount(4, $files, 'normal and italic in latin and latin-ext');
        foreach ($files as $relative) {
            $this->assertStringStartsWith('fonts/schibsted-grotesk-', $relative);
            $this->assertStringEndsWith('.woff2', $relative);
            $path = TALEA_ROOT . '/image/' . $relative;
            $this->assertFileExists($path);
            $bytes = (string) file_get_contents($path);
            $this->assertStringStartsWith('wOF2', $bytes, $relative . ' must be a valid WOFF2 file');
        }

        // Old admin font files are gone from image/fonts/ root
        $this->assertSame([], glob(TALEA_ROOT . '/image/fonts/bricolage-grotesque-*.woff2') ?: []);

        // SIL OFL 1.1 licence for Schibsted Grotesk sits beside the files
        $ofl = (string) file_get_contents(TALEA_ROOT . '/image/fonts/OFL.txt');
        $this->assertStringContainsString('Schibsted-Grotesk', $ofl);
        $this->assertStringContainsString('SIL OPEN FONT LICENSE Version 1.1', $ofl);
        $this->assertStringNotContainsString('Bricolage', $ofl);
    }

    public function testAdminAndInstallerStylesUseSchibstedGroteskAndPreloadIt(): void
    {
        $adminCss = (string) file_get_contents(TALEA_ROOT . '/image/admin.css');
        $this->assertStringContainsString('--font: "Schibsted Grotesk",', $adminCss);
        $this->assertStringNotContainsString('Bricolage', $adminCss);
        $this->assertDoesNotMatchRegularExpression('~fonts\.googleapis|fonts\.gstatic~i', $adminCss);

        $installCss = (string) file_get_contents(TALEA_ROOT . '/image/install.css');
        $this->assertStringContainsString('"Schibsted Grotesk",', $installCss);
        $this->assertStringNotContainsString('Bricolage', $installCss);
        $this->assertDoesNotMatchRegularExpression('~fonts\.googleapis|fonts\.gstatic~i', $installCss);

        $views = [
            'system/views/admin/layout.php',
            'system/views/admin/login.php',
            'system/views/admin/bare.php',
            'system/views/admin/password.php',
            'system/views/admin/handoff_post.php',
            'system/views/admin/pages/builder.php',
            'system/views/install/form.php',
            'system/views/install/done.php',
        ];
        foreach ($views as $view) {
            $source = (string) file_get_contents(TALEA_ROOT . '/' . $view);
            $this->assertStringContainsString('image/fonts/schibsted-grotesk-latin.woff2', $source, $view . ' preloads the latin admin font');
            $this->assertMatchesRegularExpression('/<link\s+rel="preload"\s+href="[^"]*schibsted-grotesk-latin\.woff2[^"]*"\s+as="font"\s+type="font\/woff2"\s+crossorigin>/', $source, $view . ' uses a valid font preload');
        }

        $adminEntry = (string) file_get_contents(TALEA_ROOT . '/admin.php');
        $this->assertStringContainsString("font-src 'self'", $adminEntry, 'admin CSP allows only self-hosted fonts');
    }
}
