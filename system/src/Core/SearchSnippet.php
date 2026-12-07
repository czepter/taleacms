<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The few lines of a result that show where the query was found: a piece of the text around the first match, the matched words in <mark>.
 * Matching works on the folded text (Search::fold) letter by letter, so a position maps back to the original and "strasse" marks "Straße"
 * whatever the case or accents. The result is HTML made here – every piece of the text is escaped, the only tag is <mark>; nothing of the
 * content passes as markup.
 */
final class SearchSnippet
{
    /** Characters of text in a snippet and how many of them come before the first match. */
    public const int LENGTH = 180;

    public const int LEAD = 60;

    /** How much of a text is read for a snippet (the index does not read more either). */
    public const int READ = 20000;

    /** The text of HTML or plain content: tags and entities read as text, white space as one space. */
    public static function plain(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<', '>'], [' <', '> '], $html)), ENT_QUOTES | ENT_HTML5)));
    }

    /** The same piece as plain text, without the marks (for Claude: MCP search_site). */
    public static function excerpt(string $text, array $tokens): string
    {
        return html_entity_decode(strip_tags(self::html($text, $tokens)), ENT_QUOTES | ENT_HTML5);
    }

    /**
     * @param string $text the plain text (plain())
     * @param list<string> $tokens the folded words of the query (Search::tokens)
     * @return string safe HTML; the start of the text without marks when no word is found in it (the match was in text the snippet does not show)
     */
    public static function html(string $text, array $tokens): string
    {
        static $cache = [];
        $chars = preg_split('//u', mb_substr($text, 0, self::READ), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        [$folded, $map] = ['', []];
        foreach ($chars as $i => $char) {
            $part = $cache[$char] ??= preg_replace('/[^\p{L}\p{N}\p{M}]/u', ' ', Search::fold($char)) ?? ' ';
            $folded .= $part;
            for ($j = mb_strlen($part); $j > 0; $j--) {
                $map[] = $i;
            }
        }
        $marks = self::ranges($folded, $map, $tokens);
        $from = $marks === [] ? 0 : max(0, $marks[0][0] - self::LEAD);
        $to = min(count($chars), $from + self::LENGTH);
        $html = '';
        $at = $from;
        foreach ($marks as [$start, $end]) {
            if ($start >= $to) {
                break;
            }
            $end = min($end, $to);
            $html .= e(implode('', array_slice($chars, $at, $start - $at))) . '<mark>' . e(implode('', array_slice($chars, $start, $end - $start))) . '</mark>';
            $at = $end;
        }
        $html .= e(implode('', array_slice($chars, $at, $to - $at)));

        return ($from > 0 ? '…' : '') . $html . ($to < count($chars) ? '…' : '');
    }

    /**
     * The places of the words in the text, as [first character, after the last character] of the original, in order and without overlaps.
     * A word is found where a word of the text begins with it (the way the index matches), a word of a script without spaces anywhere.
     *
     * @param list<int> $map position in the folded text => position in the original
     * @param list<string> $tokens
     * @return list<array{0: int, 1: int}>
     */
    private static function ranges(string $folded, array $map, array $tokens): array
    {
        $found = [];
        foreach ($tokens as $token) {
            $pattern = (Search::isSpaceless($token) ? '' : '(?<![\p{L}\p{N}\p{M}])') . preg_quote($token, '/');
            if (preg_match_all('/' . $pattern . '/u', $folded, $m, PREG_OFFSET_CAPTURE) < 1) {
                continue;
            }
            foreach ($m[0] as [$hit, $byte]) {
                $first = mb_strlen(substr($folded, 0, $byte));
                $last = $first + mb_strlen($hit) - 1;
                if (isset($map[$first], $map[$last])) {
                    $found[] = [$map[$first], $map[$last] + 1];
                }
            }
        }
        sort($found);
        $merged = [];
        foreach ($found as [$start, $end]) {
            if ($merged !== [] && $start <= $merged[count($merged) - 1][1]) {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }

        return $merged;
    }
}
