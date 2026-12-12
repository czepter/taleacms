<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Core\Settings;

/**
 * Site identity ("Vzhled → Identita webu", Appearance → Site identity): the main color and fonts that flow into the page frame.
 *
 * The frame (image/template.css) uses the identity through the CSS custom properties --tl-accent, --tl-font-heading and
 * --tl-font-body, each with its own default value, e.g. --accent: var(--tl-accent, #326891).
 * Fonts are system fonts only (no downloads from third-party servers - speed and GDPR).
 */
final class SiteIdentity
{
    /** key => [name, description, CSS font-family] */
    public const array TITLE_FONTS = [
        'default' => ['Default font', 'the font of the default site design', ''],
        'elegant' => ['Elegant serif', 'Bodoni, Didot – elegance and fashion', '"Bodoni 72", Didot, "Bodoni MT", "Playfair Display", Georgia, serif'],
        'classic' => ['Classic serif', 'Georgia – serious and easy to read', 'Georgia, "Times New Roman", Times, serif'],
        'book' => ['Book', 'Charter, Cambria – calm and literary', 'Charter, "Bitstream Charter", "Sitka Text", Cambria, Georgia, serif'],
        'modern' => ['Modern sans-serif', 'the device\'s system font – clean and neutral', 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif'],
        'grotesque' => ['Bold grotesque', 'Helvetica, Arial – strong and confident', '"Helvetica Neue", Helvetica, "Arial Nova", Arial, sans-serif'],
        'rounded' => ['Rounded', 'friendly, for services and family businesses', 'ui-rounded, "SF Pro Rounded", "Hiragino Maru Gothic ProN", Quicksand, Nunito, system-ui, sans-serif'],
        'typewriter' => ['Typewriter', 'technology and development', 'ui-monospace, "SF Mono", Menlo, Consolas, "Courier New", monospace'],
    ];

    public const array TEXT_FONTS = [
        'default' => ['Default font', '', ''],
        'serif' => ['Serif', 'Georgia – comfortable for long reads', 'Georgia, "Times New Roman", Times, serif'],
        'book' => ['Book', 'Charter, Cambria', 'Charter, "Bitstream Charter", "Sitka Text", Cambria, Georgia, serif'],
        'modern' => ['Sans-serif', 'the device\'s system font', 'system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif'],
        'grotesque' => ['Grotesque', 'Helvetica, Arial', '"Helvetica Neue", Helvetica, "Arial Nova", Arial, sans-serif'],
    ];

    /**
     * Site icons, manifest and browser bar color for <head>. The site's colors and fonts are output by the design system
     * (Builder\DesignSystem). The PNG sizes (media/icon-<n>.png) are prepared by Appearance when the icon is saved.
     */
    public static function head(Settings $siteSettings, string $base): string
    {
        $html = self::icons($siteSettings, $base);
        $html .= '<link rel="manifest" href="' . e($base . '/manifest.webmanifest') . "\">\n";
        if (!self::hasThemeSwitcher($siteSettings)) { // with the switcher base.php prints it first, the head script needs it
            $html .= self::themeColor($siteSettings);
        }

        return $html;
    }

    /** Whether visitors choose between light and dark themselves (the switcher only exists on a site with a dark mode). */
    public static function hasThemeSwitcher(Settings $siteSettings): bool
    {
        return in_array($siteSettings->get('dark_mode'), ['auto', 'dark'], true) && $siteSettings->bool('theme_switcher');
    }

    /**
     * The colour of the browser's toolbar = the background of the page, in the dark mode too. Without a dark mode one tag with
     * the light background, always dark one tag with the dark one, by the device a tag for each scheme. With the switcher
     * there are always the two tags, light first, and data-theme-colors carries "light dark": the head script of base.php and
     * image/web.js write the colour of the visitor's choice into both, or give each its own again.
     */
    public static function themeColor(Settings $siteSettings): string
    {
        $mode = $siteSettings->get('dark_mode');
        [$light, $dark] = self::backgrounds($siteSettings);
        $tag = fn (string $color, string $more = ''): string => '<meta name="theme-color" content="' . e($color) . '"' . $more . ">\n";
        $switcher = self::hasThemeSwitcher($siteSettings);
        if ($mode !== 'auto' && !$switcher) {
            return $tag($mode === 'dark' ? $dark : $light);
        }
        $data = $switcher ? ' data-theme-colors="' . e($light . ' ' . $dark) . '"' : '';

        return $tag($mode === 'dark' ? $dark : $light, ' media="(prefers-color-scheme: light)"' . $data)
            . $tag($dark, ' media="(prefers-color-scheme: dark)"' . $data);
    }

    /** @return array{string, string} the background of the page in the light and in the dark colours */
    private static function backgrounds(Settings $siteSettings): array
    {
        $ds = \Talea\Builder\DesignSystem::load($siteSettings);

        return [$ds['colors']['background'], $ds['colors_dark']['background']];
    }

    /**
     * The site icon links. The admin passes $fallback so that a site without an icon of its own shows the Talea mark
     * on its tabs; the public site then shows the browser's default.
     */
    public static function icons(Settings $siteSettings, string $base, bool $fallback = false): string
    {
        $html = '';
        $icon = $siteSettings->get('favicon');
        if ($icon !== '') {
            $html .= '<link rel="icon" href="' . e((preg_match('#^(https?:)?/#', $icon) ? '' : $base . '/') . $icon) . "\">\n";
        }
        $png = TALEA_ROOT . '/' . \Talea\Core\MediaFolder::icon(180);
        if (is_file($png)) {
            $v = '?v=' . filemtime($png);
            $html .= '<link rel="icon" type="image/png" sizes="32x32" href="' . e($base . '/' . \Talea\Core\MediaFolder::icon(32) . $v) . "\">\n"
                . '<link rel="apple-touch-icon" href="' . e($base . '/' . \Talea\Core\MediaFolder::icon(180) . $v) . "\">\n";
        }
        if ($html === '' && $fallback) {
            $html = '<link rel="icon" type="image/svg+xml" href="' . e($base . '/image/talea-mark.svg') . "\">\n"
                . '<link rel="alternate icon" type="image/png" sizes="32x32" href="' . e($base . '/image/talea-mark-32.png') . "\">\n"
                . '<link rel="apple-touch-icon" href="' . e($base . '/image/talea-mark-180.png') . "\">\n";
        }

        return $html;
    }

    /**
     * Site manifest: name, colors and icons – a phone then pins the site to the home screen with its own icon and name. A
     * manifest has one colour for everybody, so only a site that is always dark gives the dark one.
     */
    public static function manifest(Settings $siteSettings, string $base): string
    {
        $background = self::backgrounds($siteSettings)[$siteSettings->get('dark_mode') === 'dark' ? 1 : 0];
        $name = $siteSettings->get('site_name') ?: 'Website';
        $icons = [];
        foreach ([192, 512] as $n) {
            if (is_file(TALEA_ROOT . '/' . \Talea\Core\MediaFolder::icon($n))) {
                $icons[] = ['src' => $base . '/' . \Talea\Core\MediaFolder::icon($n), 'sizes' => $n . 'x' . $n, 'type' => 'image/png', 'purpose' => 'any'];
            }
        }

        return (string) json_encode(array_filter([
            'name' => $name, 'short_name' => mb_strimwidth($name, 0, 12, ''), 'start_url' => $base . '/', 'scope' => $base . '/',
            'display' => 'browser', 'background_color' => $background, 'theme_color' => $background, 'icons' => $icons,
        ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
