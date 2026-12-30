<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\DesignSystem;
use Talea\Core\Db;
use Talea\Core\Look;
use Talea\Core\Settings;

final class DesignSystemTest extends TestCase
{
    protected function tearDown(): void
    {
        (new \ReflectionProperty(Look::class, 'active'))->setValue(null, null);
        (new \ReflectionProperty(Look::class, 'tried'))->setValue(null, null);
        parent::tearDown();
    }

    private function resetFontCaches(): void
    {
        (new \ReflectionProperty(DesignSystem::class, 'allLibraryFonts'))->setValue(null, null);
        (new \ReflectionProperty(DesignSystem::class, 'singleLibraryFont'))->setValue(null, []);
    }

    private function memorySettings(): Settings
    {
        $db = Db::fromConfig(['driver' => 'sqlite', 'name' => ':memory:']);
        $db->run('CREATE TABLE {settings} (name TEXT PRIMARY KEY, value TEXT NOT NULL)');

        return new Settings($db);
    }

    public function testContrastAndEnglishTokens(): void
    {
        $this->assertSame(21.0, round(DesignSystem::contrast('#ffffff', '#000000'), 1), 'DesignSystem::contrast: black on white');
        // 2.1: the design system tokens are English custom properties – color, font, width, text-width, radius, step, space, shadow, type
        $dsCss = DesignSystem::css(DesignSystem::DEFAULTS);
        preg_match_all('/^\t(--tl-[a-z0-9-]+):/m', substr($dsCss, 0, (int) strpos($dsCss, '@media')), $dsStored);
        $this->assertSame([[], true, true, true], [array_values(array_filter($dsStored[1], fn (string $name): bool => !preg_match('/^--tl-(color|font|radius|button|step|space|shadow|type)-|^--tl-(width|text-width|radius|accent)$/', $name))),
            str_contains($dsCss, '--tl-color-primary: #2b5be3;'), str_contains($dsCss, '@layer tokens {'), str_contains($dsCss, '--tl-type-lead: 400 var(--tl-step-1)/1.55 var(--tl-font-body);')], '2.1: the design system tokens are English');
    }

    public function testLayersAndSanitize(): void
    {
        $this->assertTrue(str_starts_with(DesignSystem::css(DesignSystem::DEFAULTS), DesignSystem::LAYERS), 'DesignSystem::css: layer order at the start');
        $this->assertSame(DesignSystem::DEFAULTS['colors']['primary'], DesignSystem::sanitize(['colors' => ['primary' => 'red;}']])['colors']['primary'], 'DesignSystem::sanitize: nonsense is replaced by the default');
    }

    public function testSystemFontResolvesWithoutScanningLibraryFonts(): void
    {
        $this->resetFontCaches();
        $all = new \ReflectionProperty(DesignSystem::class, 'allLibraryFonts');
        $single = new \ReflectionProperty(DesignSystem::class, 'singleLibraryFont');

        $ds = DesignSystem::sanitize(['font_heading' => 'modern', 'font_body' => 'modern']);
        $this->assertSame('modern', $ds['font_heading']);
        $this->assertSame('modern', $ds['font_body']);
        $this->assertSame('', DesignSystem::fontPreloads($ds));
        $css = DesignSystem::css($ds);
        $this->assertStringNotContainsString('@font-face', $css);
        $this->assertStringContainsString('--tl-font-body: system-ui', $css);

        $classic = DesignSystem::sanitize(['font_heading' => 'classic', 'font_body' => 'serif']);
        $this->assertSame('classic', $classic['font_heading']);
        $this->assertSame('serif', $classic['font_body']);
        $this->assertSame('modern', DesignSystem::sanitize(['font_heading' => 'default', 'font_body' => ''])['font_heading']);

        $this->assertNull($all->getValue(), 'system fonts never trigger the full 28-folder library scan');
        $this->assertSame([], $single->getValue(), 'system fonts never read any library font.json');
    }

    public function testSingleLibraryFontResolvesWithoutFullScanAndRejectsInvalidSlugs(): void
    {
        $this->resetFontCaches();
        $all = new \ReflectionProperty(DesignSystem::class, 'allLibraryFonts');
        $single = new \ReflectionProperty(DesignSystem::class, 'singleLibraryFont');

        $ds = DesignSystem::sanitize(['font_heading' => 'lib:inter', 'font_body' => 'lib:inter']);
        $this->assertSame('lib:inter', $ds['font_heading']);
        $this->assertSame('lib:inter', $ds['font_body']);
        $this->assertNull($all->getValue(), 'sanitize() with lib:<slug> does not scan the whole library');
        $this->assertSame(['inter'], array_keys($single->getValue()));

        $font = DesignSystem::libraryFont('lib:inter');
        $this->assertNotNull($font);
        $this->assertSame('Inter', $font['name']);
        $this->assertSame('inter', $font['slug']);
        $this->assertNull($all->getValue(), 'libraryFont() does not scan the whole library');

        $faces = DesignSystem::libraryFontFaces(['inter'], '/site');
        $this->assertSame($faces, DesignSystem::libraryFontFaces(['inter', 'inter'], '/site'), 'duplicate slugs emit each @font-face once');
        $this->assertSame(1, substr_count($faces, '/site/image/fonts/inter/inter.woff2'));
        $this->assertNull($all->getValue(), 'libraryFontFaces([$slug]) does not scan the whole library');

        $this->assertSame('lib:source-sans-3', DesignSystem::libraryKey('Source Sans 3'));
        $this->assertNull($all->getValue(), 'libraryKey() resolves standard family names without scanning the whole library');

        // Invalid and path-traversal slugs are rejected without scanning the full library
        $this->assertNull(DesignSystem::libraryFont('lib:INTER'), 'libraryFont() requires a strict lowercase slug');
        foreach (['lib:../etc/passwd', 'lib:../../config', 'lib:inter/../../x', 'lib:bad slug!', 'lib:nonexistent-font'] as $bad) {
            $this->assertNull(DesignSystem::libraryFont($bad), $bad);
            $this->assertNull(DesignSystem::libraryKey($bad), $bad);
        }
        $this->assertSame('', DesignSystem::libraryFontFaces(['../etc/passwd', 'nonexistent-font', '']));
        $sanitizedBad = DesignSystem::sanitize(['font_heading' => 'lib:../etc/passwd', 'font_body' => 'lib:nonexistent-font']);
        $this->assertSame('modern', $sanitizedBad['font_heading']);
        $this->assertSame('modern', $sanitizedBad['font_body']);
        $this->assertNull($all->getValue(), 'invalid/traversal slugs never trigger a full scan');

        // Verify parity with the full library scan
        $allFonts = DesignSystem::libraryFonts();
        $this->assertSame($allFonts['inter'], $font);
        $this->assertStringContainsString($faces, DesignSystem::libraryFontFaces(null, '/site'));
    }

    public function testLoadMemoizationReflectsSettingsChangesAndLookOverrides(): void
    {
        $settings = $this->memorySettings();
        $other = $this->memorySettings();

        // Empty setting -> defaults, and repeated load() hits the memo cleanly
        $this->assertSame(DesignSystem::DEFAULTS['colors']['primary'], DesignSystem::load($settings)['colors']['primary']);
        $this->assertSame(DesignSystem::DEFAULTS['colors']['primary'], DesignSystem::load($settings)['colors']['primary']);

        // Settings::set() immediately yields fresh values
        $settings->set('design_system', (string) json_encode(['colors' => ['primary' => '#112233']]));
        $this->assertSame('#112233', DesignSystem::load($settings)['colors']['primary']);

        // Different Settings instance (multisite / test isolation) is not cross-contaminated
        $other->set('design_system', (string) json_encode(['colors' => ['primary' => '#445566']]));
        $this->assertSame('#445566', DesignSystem::load($other)['colors']['primary']);
        $this->assertSame('#112233', DesignSystem::load($settings)['colors']['primary']);

        // Active Look draft bypasses memo without corrupting cached published state
        Look::setDesignSystem($settings, ['colors' => ['primary' => '#aa00bb']]);
        Look::activate($settings);
        $this->assertSame('#aa00bb', DesignSystem::load($settings)['colors']['primary']);
        (new \ReflectionProperty(Look::class, 'active'))->setValue(null, null);
        $this->assertSame('#112233', DesignSystem::load($settings)['colors']['primary']);

        // Look::tryOn() bypasses memo without corrupting cached published state
        Look::tryOn(['colors' => ['primary' => '#cc5500']], ['header' => 'simple', 'footer' => 'simple']);
        $this->assertSame('#cc5500', DesignSystem::load($settings)['colors']['primary']);
        (new \ReflectionProperty(Look::class, 'tried'))->setValue(null, null);
        $this->assertSame('#112233', DesignSystem::load($settings)['colors']['primary']);

        // Settings::reload() reflects out-of-band DB updates
        $settings->db()->run('UPDATE {settings} SET value = ? WHERE name = ?', [(string) json_encode(['colors' => ['primary' => '#778899']]), 'design_system']);
        $settings->reload();
        $this->assertSame('#778899', DesignSystem::load($settings)['colors']['primary']);
    }

    public function testOptionalButtonTokensDefaultToExistingLookAndOverrideCleanly(): void
    {
        $defaultDs = DesignSystem::sanitize([]);
        $this->assertSame('', $defaultDs['button_radius']);
        $this->assertSame('filled', $defaultDs['button_style']);
        $defaultCss = DesignSystem::css($defaultDs);
        $this->assertStringContainsString('--tl-button-radius: var(--tl-radius);', $defaultCss);
        $this->assertStringContainsString('--tl-button-background: var(--tl-color-primary);', $defaultCss);
        $this->assertStringContainsString('--tl-button-color: var(--tl-color-on-primary);', $defaultCss);
        $this->assertStringContainsString('--tl-button-border: transparent;', $defaultCss);

        $outlinePill = DesignSystem::sanitize(['button_radius' => 'full', 'button_style' => 'outline']);
        $this->assertSame('full', $outlinePill['button_radius']);
        $this->assertSame('outline', $outlinePill['button_style']);
        $outlineCss = DesignSystem::css($outlinePill);
        $this->assertStringContainsString('--tl-button-radius: var(--tl-radius-full);', $outlineCss);
        $this->assertStringContainsString('--tl-button-background: transparent;', $outlineCss);
        $this->assertStringContainsString('--tl-button-color: var(--tl-color-primary);', $outlineCss);
        $this->assertStringContainsString('--tl-button-border: var(--tl-color-primary);', $outlineCss);
        $this->assertStringContainsString('--tl-button-hover-background: var(--tl-color-primary);', $outlineCss);

        $invalid = DesignSystem::sanitize(['button_radius' => '999px;color:red', 'button_style' => 'ghost']);
        $this->assertSame('', $invalid['button_radius']);
        $this->assertSame('filled', $invalid['button_style']);
    }
}
