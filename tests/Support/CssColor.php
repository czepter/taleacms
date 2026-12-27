<?php

declare(strict_types=1);

namespace Talea\Tests\Support;

use Talea\Builder\DesignSystem;

/**
 * The colours a site's CSS gives, computed the way the browser does: design-system tokens, var() and color-mix(in oklch, …)
 * resolved to sRGB, then the WCAG contrast. For tests that hold a pair of colours to a contrast for every look, in light and dark.
 */
final class CssColor
{
    /**
     * The colour tokens of a design system in light or dark mode, as DesignSystem::css() writes them.
     *
     * @param array<string, mixed> $ds a sanitized design system
     * @return array<string, string> token name without --tl-color- => CSS value
     */
    public static function tokens(array $ds, bool $dark): array
    {
        $c = $dark ? $ds['colors_dark'] + $ds['colors'] : $ds['colors'];

        return [
            'primary' => $c['primary'], 'secondary' => $c['secondary'], 'text' => $c['text'], 'background' => $c['background'], 'surface' => $c['surface'],
            'on-primary' => DesignSystem::contrastColor($c['primary']), 'white' => '#ffffff', 'black' => '#000000',
            'muted' => 'color-mix(in oklch, var(--tl-color-text) 64%, var(--tl-color-background))',
            'line' => 'color-mix(in oklch, var(--tl-color-text) 14%, var(--tl-color-background))',
            'primary-soft' => 'color-mix(in oklch, var(--tl-color-primary) 12%, var(--tl-color-background))',
        ];
    }

    /**
     * Every design system a site can start with: the defaults, the presets, each look with its palettes.
     *
     * @return array<string, array<string, mixed>> name => sanitized design system
     */
    public static function designSystems(): array
    {
        $all = ['default' => DesignSystem::sanitize(DesignSystem::DEFAULTS)];
        foreach (array_keys(DesignSystem::PRESETS) as $key) {
            $all['preset ' . $key] = DesignSystem::preset($key);
        }
        foreach (glob(TALEA_ROOT . '/system/looks/*.json') ?: [] as $file) {
            $look = json_decode((string) file_get_contents($file), true);
            $all['look ' . $look['key']] = DesignSystem::sanitize($look['design_system'] + DesignSystem::DEFAULTS);
            foreach ($look['palettes'] ?? [] as $n => $palette) {
                if (is_array($palette['colors'] ?? null)) {
                    $all['look ' . $look['key'] . ' palette ' . $n] = DesignSystem::sanitize(array_intersect_key($palette, ['colors' => 1, 'colors_dark' => 1]) + $look['design_system'] + DesignSystem::DEFAULTS);
                }
            }
        }

        return $all;
    }

    /**
     * A CSS colour value resolved to sRGB 0–255 with alpha: #hex, var(--tl-color-…[, fallback]), color-mix(in oklch, A [p%], B [q%]).
     *
     * @param array<string, string> $tokens
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public static function resolve(string $value, array $tokens): array
    {
        $value = trim($value);
        if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value, $m)) {
            $h = strlen($m[1]) === 3 ? preg_replace('/(.)/', '$1$1', $m[1]) : $m[1];

            return [(float) hexdec(substr($h, 0, 2)), (float) hexdec(substr($h, 2, 2)), (float) hexdec(substr($h, 4, 2)), 1.0];
        }
        if ($value === 'transparent') {
            return [0.0, 0.0, 0.0, 0.0];
        }
        if (preg_match('/^var\(--(?!tl-color-)([a-z-]+)\s*(?:,(.*))?\)$/s', $value, $m)) {
            // another custom property (--tl-field-line): its value when the tokens name it ("--" + name), otherwise the fallback
            return isset($tokens['--' . $m[1]]) ? self::resolve($tokens['--' . $m[1]], $tokens) : self::resolve($m[2] ?? 'transparent', $tokens);
        }
        if (preg_match('/^var\(--tl-color-([a-z-]+)\s*(?:,(.*))?\)$/s', $value, $m)) {
            if (isset($tokens[$m[1]])) {
                return self::resolve($tokens[$m[1]], $tokens);
            }
            if (isset($m[2])) {
                return self::resolve($m[2], $tokens);
            }
            throw new \InvalidArgumentException('Unknown token ' . $m[1]);
        }
        if (preg_match('/^color-mix\(in (oklch|oklab),(.*)\)$/s', $value, $m)) {
            [$a, $b] = self::splitTop($m[2]);
            [$colorA, $pa] = self::weighted($a);
            [$colorB, $pb] = self::weighted($b);
            $pa ??= $pb !== null ? 100 - $pb : 50;
            $pb ??= 100 - $pa;
            $sum = $pa + $pb;

            return self::mix(self::resolve($colorA, $tokens), self::resolve($colorB, $tokens), $pb / $sum, min(1.0, $sum / 100), $m[1] === 'oklab');
        }
        throw new \InvalidArgumentException('Cannot resolve ' . $value);
    }

    /** WCAG contrast of a colour over a backdrop (an alpha below 1 is composited over it). @param array{0: float, 1: float, 2: float, 3: float} $fg @param array{0: float, 1: float, 2: float, 3: float} $bg */
    public static function contrast(array $fg, array $bg): float
    {
        $fg = self::over($fg, $bg);
        $l1 = self::luminance($fg);
        $l2 = self::luminance($bg);

        return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $top @param array{0: float, 1: float, 2: float, 3: float} $bottom @return array{0: float, 1: float, 2: float, 3: float} */
    public static function over(array $top, array $bottom): array
    {
        return [$top[0] * $top[3] + $bottom[0] * (1 - $top[3]), $top[1] * $top[3] + $bottom[1] * (1 - $top[3]), $top[2] * $top[3] + $bottom[2] * (1 - $top[3]), 1.0];
    }

    /** The value of a property in the first rule with exactly this selector, '' when there is none. */
    public static function declaration(string $css, string $selector, string $property): string
    {
        if (!preg_match('/(?:^|[}\n])\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $rule)) {
            return '';
        }
        foreach (self::splitDeclarations($rule[1]) as $declaration) {
            [$name, $value] = array_map('trim', explode(':', $declaration, 2)) + [1 => ''];
            if ($name === $property) {
                return preg_replace('/\s*!important$/', '', $value) ?? $value;
            }
        }

        return '';
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $c */
    private static function luminance(array $c): float
    {
        [$r, $g, $b] = array_map(fn (float $v): float => self::linear($v / 255), array_slice($c, 0, 3));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private static function linear(float $v): float
    {
        return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }

    /** @return list<string> the declarations of a rule body, a ; inside brackets kept */
    private static function splitDeclarations(string $body): array
    {
        $parts = [];
        $depth = 0;
        $current = '';
        foreach (str_split($body) as $ch) {
            $depth += $ch === '(' ? 1 : ($ch === ')' ? -1 : 0);
            if ($ch === ';' && $depth === 0) {
                $parts[] = $current;
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $parts[] = $current;

        return array_values(array_filter(array_map('trim', $parts), fn (string $p): bool => $p !== ''));
    }

    /** @return array{0: string, 1: string} the two arguments of color-mix after the colour space */
    private static function splitTop(string $args): array
    {
        $depth = 0;
        for ($i = 0, $n = strlen($args); $i < $n; $i++) {
            $depth += $args[$i] === '(' ? 1 : ($args[$i] === ')' ? -1 : 0);
            if ($args[$i] === ',' && $depth === 0) {
                return [trim(substr($args, 0, $i)), trim(substr($args, $i + 1))];
            }
        }
        throw new \InvalidArgumentException('color-mix needs two colours: ' . $args);
    }

    /** @return array{0: string, 1: float|null} */
    private static function weighted(string $arg): array
    {
        return preg_match('/^(.*\S)\s+([\d.]+)%$/s', $arg, $m) ? [$m[1], (float) $m[2]] : [$arg, null];
    }

    /**
     * color-mix in OKLCh (CSS Color 5): premultiplied alpha, the shorter hue arc, a hue without chroma is missing and takes the other one's;
     * in OKLab the straight line between the two. The result is clipped into sRGB as the browser paints it.
     *
     * @param array{0: float, 1: float, 2: float, 3: float} $a @param array{0: float, 1: float, 2: float, 3: float} $b
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private static function mix(array $a, array $b, float $t, float $alphaScale, bool $lab = false): array
    {
        $alpha = $a[3] * (1 - $t) + $b[3] * $t;
        if ($lab) {
            [$pa, $pb] = [self::toOklab($a), self::toOklab($b)];
            $at = fn (int $i): float => $alpha > 0 ? ($pa[$i] * $a[3] * (1 - $t) + $pb[$i] * $b[3] * $t) / $alpha : 0.0;

            return [...self::fromOklab($at(0), $at(1), $at(2)), $alpha * $alphaScale];
        }
        [$la, $ca, $ha] = self::toOklch($a);
        [$lb, $cb, $hb] = self::toOklch($b);
        $ha ??= $hb ?? 0.0;
        $hb ??= $ha;
        $l = $alpha > 0 ? ($la * $a[3] * (1 - $t) + $lb * $b[3] * $t) / $alpha : 0.0;
        $c = $alpha > 0 ? ($ca * $a[3] * (1 - $t) + $cb * $b[3] * $t) / $alpha : 0.0;
        $d = $hb - $ha;
        if ($d > 180) {
            $hb -= 360;
        } elseif ($d < -180) {
            $hb += 360;
        }
        $h = deg2rad($ha + ($hb - $ha) * $t);
        $rgb = self::fromOklab($l, $c * cos($h), $c * sin($h));

        return [...$rgb, $alpha * $alphaScale];
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $c @return array{0: float, 1: float, 2: float|null} */
    private static function toOklch(array $c): array
    {
        [$L, $A, $B] = self::toOklab($c);
        $chroma = sqrt($A * $A + $B * $B);

        // a colour this close to grey has no hue (powerless, as the browser treats it): the mix takes the other colour's
        return [$L, $chroma, $chroma < 0.02 ? null : fmod(rad2deg(atan2($B, $A)) + 360, 360)];
    }

    /** @param array{0: float, 1: float, 2: float, 3: float} $c @return list<float> L, a, b */
    private static function toOklab(array $c): array
    {
        $rgb = array_map(fn (float $v): float => self::linear($v / 255), array_slice($c, 0, 3));
        $lms = array_map(fn (float $v): float => $v < 0 ? -((-$v) ** (1 / 3)) : $v ** (1 / 3), self::times(self::XYZ_LMS, self::times(self::RGB_XYZ, $rgb)));

        return self::times(self::LMS_LAB, $lms);
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function fromOklab(float $L, float $A, float $B): array
    {
        $lms = array_map(fn (float $v): float => $v ** 3, self::times(self::LAB_LMS, [$L, $A, $B]));
        $rgb = self::times(self::XYZ_RGB, self::times(self::LMS_XYZ, $lms));

        return array_map(function (float $v): float {
            $v = max(0.0, min(1.0, $v));

            return round(($v <= 0.0031308 ? 12.92 * $v : 1.055 * $v ** (1 / 2.4) - 0.055) * 255);
        }, $rgb);
    }

    /** @param list<list<float>> $m @param list<float> $v @return list<float> */
    private static function times(array $m, array $v): array
    {
        return array_map(fn (array $row): float => $row[0] * $v[0] + $row[1] * $v[1] + $row[2] * $v[2], $m);
    }

    // CSS Color 4: linear sRGB → XYZ (D65) → LMS → OKLab and back
    private const array RGB_XYZ = [[0.41239079926595934, 0.357584339383878, 0.1804807884018343], [0.21263900587151027, 0.715168678767756, 0.07219231536073371], [0.01933081871559182, 0.11919477979462598, 0.9505321522496607]];
    private const array XYZ_LMS = [[0.8190224379967030, 0.3619062600528904, -0.1288737815209879], [0.0329836539323885, 0.9292868615863434, 0.0361446663506424], [0.0481771893596242, 0.2642395317527308, 0.6335478284694309]];
    private const array LMS_LAB = [[0.2104542683093140, 0.7936177747023054, -0.0040720430116193], [1.9779985324311684, -2.4285922420485799, 0.4505937096174110], [0.0259040424655478, 0.7827717124575296, -0.8086757549230774]];
    private const array LAB_LMS = [[1.0, 0.3963377773761749, 0.2158037573099136], [1.0, -0.1055613458156586, -0.0638541728258133], [1.0, -0.0894841775298119, -1.2914855480194092]];
    private const array LMS_XYZ = [[1.2268798758459243, -0.5578149944602171, 0.2813910456659647], [-0.0405757452148008, 1.1122868032803170, -0.0717110580655164], [-0.0763729366746601, -0.4214933324022432, 1.5869240198367816]];
    private const array XYZ_RGB = [[3.2409699419045226, -1.537383177570094, -0.4986107602930034], [-0.9692436362808796, 1.8759675015077202, 0.04155505740717559], [0.05563007969699366, -0.20397695888897652, 1.0569715142428786]];
}
