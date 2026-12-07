<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Dialect\MySql;
use Talea\Core\Dialect\Postgres;
use Talea\Core\Dialect\Sqlite;
use Talea\Core\Search;
use Talea\Core\SearchSnippet;

final class SearchTest extends TestCase
{
    /** search */
    public function testNormalizeAndWords(): void
    {
        $this->assertSame('nabrezi vltavy promena', Search::normalize('<p>Nábřeží&nbsp;<b>Vltavy</b></p><h2>Proměna!</h2>'), 'Search::normalize'); // check-english: allow
        $this->assertSame(['nabrezi'], Search::words('co je na Nábřeží'), 'Search::words: short words drop out'); // check-english: allow
        $this->assertSame(['tajne', 'verejne', 'fraze', 'x', 'y'], Search::tokens('+tajne -verejne "fraze" (x) ~y*'), 'Search::tokens: operators are not words');
        $this->assertSame(['tajne', 'verejne', 'fraze'], Search::words('+tajne -verejne "fraze" (x) ~y*'), 'Search::words: fulltext operators do not take effect');
        $this->assertSame(8, count(Search::words('aaa bbb ccc ddd eee fff ggg hhh iii jjj')), 'Search::words: at most 8 words');
        $this->assertSame(['aaa'], Search::tokens('aaa AAA aaa'), 'a word counts once');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function foldings(): array
    {
        return [
            'sharp s' => ['Straße', 'strasse'],
            'Polish l and z' => ['Łódź', 'lodz'],
            'Polish word stays whole' => ['Czy się uda? Mąż, gęś', 'czy sie uda maz ges'],
            'Turkish' => ['Işığı ŞĞ İstanbul', 'isigi sg istanbul'],
            'Romanian' => ['ăâîșț ŞŢ ĂȘȚ', 'aaist st ast'],
            'Latvian and Lithuanian' => ['Rīga Žemaitija Šiauliai ė į ų ū', 'riga zemaitija siauliai e i u u'],
            'accents as separate marks' => ["Cafe\u{0301} Zu\u{0308}rich", 'cafe zurich'],
            'Cyrillic stays' => ['Привет, Мир! Ёлка', 'привет мир елка'],
            'Greek stays, accents and the final sigma go' => ['Αθήνα ΟΔΟΣ όδός', 'αθηνα οδοσ οδοσ'],
            'Chinese' => ['你好，世界', '你好 世界'],
            'Japanese' => ['東京タワー', '東京タワー'],
            'Korean' => ['안녕하세요', '안녕하세요'],
            'digits' => ['Route 66, 3D', 'route 66 3d'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foldings')]
    public function testFolding(string $text, string $expected): void
    {
        $this->assertSame($expected, Search::normalize($text));
    }

    public function testAQueryFindsWhatTheIndexHolds(): void
    {
        $this->assertSame(Search::normalize('Straße'), Search::normalize('STRASSE'));
        $this->assertSame(Search::normalize('Łódź'), Search::normalize('lodz'));
        $this->assertSame(Search::normalize('Işık'), Search::normalize('isik'));
        $this->assertSame(Search::normalize('Zürich'), Search::normalize("zu\u{0308}rich"));
    }

    public function testQueriesOfAScriptWithoutSpacesNeedOneLetter(): void
    {
        $this->assertFalse(Search::isQuery(''));
        $this->assertFalse(Search::isQuery('ab'));
        $this->assertTrue(Search::isQuery('abc'));
        $this->assertTrue(Search::isQuery('好'), 'a single Chinese character is a word');
        $this->assertTrue(Search::isQuery('の'));
        $this->assertSame([], Search::words('好'), 'the full-text index cannot split it');
        $this->assertSame(['好'], Search::tokens('好'));
    }

    public function testTheLengthRuleCountsTheWordsNotTheCharactersTyped(): void
    {
        $this->assertFalse(Search::isQuery('a!!'), 'one letter and punctuation is no query');
        $this->assertFalse(Search::isQuery('a b'), 'two one-letter words would match almost every text');
        $this->assertFalse(Search::isQuery('  a  '));
        $this->assertFalse(Search::isQuery('!?'));
        $this->assertTrue(Search::isQuery('a bcd'), 'one word of three letters is enough');
        $this->assertTrue(Search::isQuery('abc'));
        $this->assertTrue(Search::isQuery('c++ code'));
        $this->assertTrue(Search::isQuery('好!'), 'a single Chinese character is still a word');
        $this->assertTrue(Search::isQuery('a 好'));
    }

    public function testTheConditionPerEngine(): void
    {
        [$sql, $params] = Search::condition(new MySql(), 'Nábřeží se', 'search_text'); // check-english: allow
        $this->assertSame('MATCH(`search_text`) AGAINST (? IN BOOLEAN MODE) AND (search_text LIKE ? OR search_text LIKE ?)', $sql);
        $this->assertSame(['+nabrezi*', 'se%', '% se%'], $params);
        [$sql, $params] = Search::condition(new Postgres(), 'cafe');
        $this->assertStringContainsString("@@ to_tsquery('simple', ?)", $sql);
        $this->assertSame(['cafe:*'], $params);
        [$sql, $params] = Search::condition(new Sqlite(), '好 100');
        $this->assertSame('(talea_match(?, "search_text") = 1) AND search_text LIKE ?', $sql);
        $this->assertSame(['100', '%好%'], $params);
        $this->assertSame(['', []], Search::condition(new MySql(), '!!'), 'no words, no condition');
    }

    public function testSnippetMarksTheWordsAndEscapesEverythingElse(): void
    {
        $text = SearchSnippet::plain('<p>Wir wohnen in der Hauptstraße 5 &amp; <script>alert(1)</script> arbeiten dort.</p>');
        $html = SearchSnippet::html($text, Search::tokens('hauptstrasse'));
        $this->assertStringContainsString('<mark>Hauptstraße</mark>', $html, 'a folded query marks the original letters');
        $this->assertStringContainsString('&amp;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;', SearchSnippet::html('a <b>bold</b> claim', Search::tokens('claim')), 'what is left of a tag is text');
        $this->assertSame('<mark>Łódź</mark> is a city', SearchSnippet::html('Łódź is a city', Search::tokens('lodz')));
    }

    public function testSnippetStartsBeforeTheFirstMatchAndKeepsItsLength(): void
    {
        $text = str_repeat('word ', 60) . 'needle ' . str_repeat('more ', 80);
        $html = SearchSnippet::html($text, Search::tokens('needle'));
        $this->assertStringStartsWith('…', $html);
        $this->assertStringEndsWith('…', $html);
        $this->assertStringContainsString('<mark>needle</mark>', $html);
        $this->assertLessThanOrEqual(SearchSnippet::LENGTH + 2 + 13, mb_strlen($html));
    }

    public function testSnippetWithoutAMatchIsTheStartOfTheText(): void
    {
        $this->assertSame('Only the start', SearchSnippet::html('Only the start', Search::tokens('component')));
    }

    public function testSnippetMarksAWordOnlyWhereAWordBeginsAndAChineseLetterAnywhere(): void
    {
        $this->assertSame('a <mark>ta</mark>ble at <mark>ta</mark>ble', SearchSnippet::html('a table at table', ['ta']), 'the prefix of a word');
        $this->assertSame('seta', SearchSnippet::html('seta', ['ta']), 'inside a word nothing is marked');
        $this->assertSame('你<mark>好</mark>世界', SearchSnippet::html('你好世界', ['好']));
    }
}
