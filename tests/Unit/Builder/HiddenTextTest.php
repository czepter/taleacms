<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;

/** Build::asText leaves out what a display condition hides from the visitor (search, .md, llms.txt and the API read it). */
final class HiddenTextTest extends TestCase
{
    /** @param array<string, mixed> $conditions */
    private static function section(string $text, array $conditions): array
    {
        return ['type' => 'section', 'tag' => 'section', 'content' => [], 'conditions' => $conditions, 'children' => [
            ['type' => 'text', 'content' => ['html' => '<p>' . $text . '</p>']],
        ]];
    }

    public function testElementsHiddenByAConditionAreNotText(): void
    {
        $build = ['v' => 1, 'children' => [
            ['type' => 'text', 'content' => ['html' => '<p>Open to everyone</p>']],
            self::section('Members only', ['signed_in' => 'yes']),
            self::section('Campaign offer', ['url_parameter' => ['name' => 'promo']]),
            self::section('Summer sale', ['from' => '2030-06-01', 'to' => '2030-08-31']),
            self::section('Until the end of the year', ['to' => '2030-12-31']),
        ]];
        $text = Build::asText($build);
        $this->assertStringContainsString('Open to everyone', $text);
        foreach (['Members only', 'Campaign offer', 'Summer sale', 'Until the end of the year'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text, $hidden . ' is shown only under a condition');
        }
    }

    public function testSignedOutLanguageAndFilledStaySearchable(): void
    {
        $build = ['v' => 1, 'children' => [
            self::section('Sign in to see your offers', ['signed_in' => 'no']),
            self::section('Willkommen', ['languages' => ['de']]),
            self::section('Only when filled', ['filled' => ['price']]),
            // one hiding condition is enough, also next to a harmless one
            self::section('Hidden next to a language', ['languages' => ['de'], 'signed_in' => 'yes']),
        ]];
        $text = Build::asText($build);
        $this->assertStringContainsString('Sign in to see your offers', $text);
        $this->assertStringContainsString('Willkommen', $text);
        $this->assertStringContainsString('Only when filled', $text);
        $this->assertStringNotContainsString('Hidden next to a language', $text);
    }

    public function testChildrenOfAHiddenElementAreHiddenToo(): void
    {
        $build = ['v' => 1, 'children' => [['type' => 'section', 'tag' => 'section', 'content' => [], 'conditions' => ['signed_in' => 'yes'], 'children' => [
            ['type' => 'container', 'content' => [], 'children' => [['type' => 'heading', 'tag' => 'h2', 'content' => ['text' => 'Deep members heading']]]],
        ]]]];
        $this->assertSame('', Build::asText($build));
    }

    public function testHidesTheTextRule(): void
    {
        $this->assertTrue(Build::hidesText(['url_parameter' => ['name' => 'a']]));
        $this->assertTrue(Build::hidesText(['signed_in' => 'yes']));
        $this->assertTrue(Build::hidesText(['from' => '2030-01-01']));
        $this->assertFalse(Build::hidesText(['signed_in' => 'no']));
        $this->assertFalse(Build::hidesText(['languages' => ['de'], 'filled' => ['x']]));
        $this->assertFalse(Build::hidesText([]));
    }
}
