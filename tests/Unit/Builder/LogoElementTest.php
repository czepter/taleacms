<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\Context;
use Talea\Builder\Elements\Logo;
use Talea\Core\App;
use Talea\Core\Request;
use Talea\Tests\Support\FakeSettings;

final class LogoElementTest extends TestCase
{
    private function makeContext(array $settingsValues): Context
    {
        $appRef = new \ReflectionClass(App::class);
        $app = $appRef->newInstanceWithoutConstructor();
        $appRef->getProperty('config')->setValue($app, []);
        $appRef->getProperty('settings')->setValue($app, FakeSettings::site($settingsValues));
        $appRef->getProperty('request')->setValue($app, new Request([], [], [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'HTTP_HOST' => 'example.test',
            'SCRIPT_NAME' => '/index.php',
        ]));

        return new Context($app);
    }

    public function testLogoRendersWithLogoSetForShowNameOffOnAndMissing(): void
    {
        $k = $this->makeContext(['site_name' => 'Atelier Nord', 'logo' => 'media/logo.png']);

        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            // show_name = false
            $off = Logo::render(['id' => 'l1', 'type' => 'logo', 'tag' => 'a', 'content' => ['show_name' => false], 'style' => [], 'classes' => [], 'children' => []], '', '', $k);
            $this->assertStringContainsString('<img src="', $off);
            $this->assertStringContainsString('alt="Atelier Nord"', $off);
            $this->assertStringNotContainsString('<span>Atelier Nord</span>', $off);

            // show_name = true
            $on = Logo::render(['id' => 'l2', 'type' => 'logo', 'tag' => 'a', 'content' => ['show_name' => true], 'style' => [], 'classes' => [], 'children' => []], '', '', $k);
            $this->assertStringContainsString('<img src="', $on);
            $this->assertStringContainsString('alt=""', $on);
            $this->assertStringContainsString('<span>Atelier Nord</span>', $on);

            // show_name omitted completely
            $missing = Logo::render(['id' => 'l3', 'type' => 'logo', 'tag' => 'a', 'content' => [], 'style' => [], 'classes' => [], 'children' => []], '', '', $k);
            $this->assertStringContainsString('<img src="', $missing);
            $this->assertStringContainsString('alt="Atelier Nord"', $missing);
            $this->assertStringNotContainsString('<span>Atelier Nord</span>', $missing);
        } finally {
            restore_error_handler();
        }
    }

    public function testAllBuilderElementsOnlyReadDeclaredContentProperties(): void
    {
        $allowedRuntimeInjected = [
            'form' => ['widths'], // injected by FormRecords::resolve() from FormEmbed::properties()['widths']
        ];

        $mismatches = [];
        foreach (Build::ELEMENTS as $class) {
            $props = array_keys($class::properties());
            $ref = new \ReflectionClass($class);
            $src = (string) file_get_contents((string) $ref->getFileName());
            $withoutProps = (string) preg_replace('/public static function properties\(\): array\s*\{.*?\n    \}/s', '', $src);

            $reads = [];
            if (preg_match_all('/\[\'content\'\]\s*\[\s*[\'"]([a-z0-9_]+)[\'"]\s*\]/', $withoutProps, $m)) {
                $reads = array_merge($reads, $m[1]);
            }
            if (preg_match_all('/(\$[a-zA-Z_][a-zA-Z0-9_]*)\s*=\s*\$[a-zA-Z_][a-zA-Z0-9_]*\[\'content\'\](?:\s*\?\?\s*\[\])?\s*;/', $withoutProps, $am)) {
                foreach (array_unique($am[1]) as $var) {
                    $q = preg_quote($var, '/');
                    if (preg_match_all('/' . $q . '\s*\[\s*[\'"]([a-z0-9_]+)[\'"]\s*\]/', $withoutProps, $vm)) {
                        $reads = array_merge($reads, $vm[1]);
                    }
                }
            }

            $allowed = array_merge($props, $allowedRuntimeInjected[$class::TYPE] ?? []);
            $missing = array_values(array_diff(array_unique($reads), $allowed));
            if ($missing !== []) {
                $mismatches[$class::TYPE] = $missing;
            }
        }

        $this->assertSame([], $mismatches, 'Every Builder element must only read keys declared in properties()');
    }
}
