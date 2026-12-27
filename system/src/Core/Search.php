<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Builder\Build;
use Talea\Builder\SearchText;
use Talea\Core\Dialect\Dialect;

/**
 * The index of the site search: the column search_text of news, pages and collection items holds the text in lowercase without
 * diacritics, so a reader finds "café" after typing "cafe". NULL means "not indexed yet": saving a page or an item empties the column
 * (Db::update), publishing and the admin fill it at once, and complete() – from a search and from the background job "search_index" – fills
 * the rest in batches. One function (normalize) makes the text of the index and the words of a query, and condition() turns the words into SQL.
 */
final class Search
{
    /** Scripts written without spaces between words: no word index can split them, a query is looked for inside the text. */
    private const string NO_SPACES = '/[\x{0E00}-\x{0FFF}\x{1000}-\x{109F}\x{1780}-\x{17FF}\x{3040}-\x{30FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{AC00}-\x{D7AF}\x{F900}-\x{FAFF}\x{20000}-\x{2FA1F}]/u';

    /** Marks that are not letters of their own: accents written as separate characters, the dot of İ; Hebrew points; Arabic vowel marks and elongation. */
    private const string MARKS = '/[\x{0300}-\x{036F}\x{0591}-\x{05C7}\x{064B}-\x{065F}\x{0670}\x{0640}]/u';

    /** Arabic: one form of alef and ya, ta marbuta read as ha. */
    private const array ARABIC_FOLD = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه'];

    /** Most words of a query that count. */
    public const int MAX_WORDS = 8;


    /** Letters read as one for searching: Greek accents and the final sigma, ё. (Latin letters are folded by remove_diacritics().) */
    private const array LETTER_FOLD = ['ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ώ' => 'ω', 'ϊ' => 'ι', 'ϋ' => 'υ', 'ΐ' => 'ι', 'ΰ' => 'υ', 'ς' => 'σ', 'ё' => 'е'];

    /**
     * Lowercase and without diacritics, letter by letter (so a position in the folded text can be mapped back to the original: Core\SearchSnippet).
     * Latin letters are folded (ß = ss, ł = l, ę = e, ğ = g, ı = i, ș = s …: "strasse" finds Straße, "lodz" finds Łódź, "się" stays "sie");
     * Cyrillic, Greek (without accents), Hebrew, Arabic, Indic, Thai and CJK letters stay as they are. Arabic and Hebrew lose the vowel marks
     * and the elongation, Arabic has one form of alef and ya and reads ta marbuta as ha (مدرسة finds مدرسه) – the way people type a query.
     */
    public static function fold(string $text): string
    {
        // the marks go after remove_diacritics: the dot of İ is a mark that lowercasing makes
        return strtr((string) preg_replace(self::MARKS, '', remove_diacritics(mb_strtolower($text))), self::LETTER_FOLD + self::ARABIC_FOLD);
    }

    /** Only letters and digits, separated by a space: the one form of a text in the index and of a query. HTML tags and entities are read as text. */
    public static function normalize(string $text): string
    {
        $text = self::fold(html_entity_decode(strip_tags(str_replace(['<', '>'], [' <', '> '], $text)), ENT_QUOTES | ENT_HTML5));

        return trim((string) preg_replace('/[^\p{L}\p{N}\p{M}]+/u', ' ', $text));
    }

    /** The words of a query in the form of the index, at most MAX_WORDS. @return list<string> */
    public static function tokens(string $q): array
    {
        return array_slice(array_values(array_unique(array_filter(explode(' ', self::normalize($q)), fn (string $s): bool => $s !== ''))), 0, self::MAX_WORDS);
    }

    /** Whether a word is written in a script without spaces between words (CJK, Thai …). */
    public static function isSpaceless(string $token): bool
    {
        return preg_match(self::NO_SPACES, $token) === 1;
    }

    /** A word that a full-text index finds as a prefix: three or more characters (the index does not hold shorter words), written with spaces between words. */
    public static function isIndexed(string $token): bool
    {
        return mb_strlen($token) >= 3 && !self::isSpaceless($token);
    }

    /** The words of a query that the full-text index finds, normalised: every one is a prefix and all are required (Dialect::fulltextQuery()). @return list<string> */
    public static function words(string $q): array
    {
        return array_values(array_filter(self::tokens($q), self::isIndexed(...)));
    }

    /**
     * Whether a query can be searched: at least one word of three characters, or one letter of a script written without spaces (a single Chinese
     * character is a word). The words are counted after the query is normalised: "a!!" and "a b" would match almost every text.
     */
    public static function isQuery(string $q): bool
    {
        foreach (self::tokens($q) as $token) {
            if (mb_strlen($token) >= 3 || self::isSpaceless($token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The SQL that holds when a text contains all the words of the query: full-text for the words an index holds, a prefix of a word
     * for the short ones, the text itself for a script without spaces. The column is not qualified (the text of the index is the only
     * search_text in the query). Empty when the query has no words.
     *
     * @return array{0: string, 1: list<string>} condition (without parentheses) and its parameters
     */
    public static function condition(Dialect $dialect, string $q, string $column = 'search_text'): array
    {
        $tokens = self::tokens($q);
        $words = array_values(array_filter($tokens, self::isIndexed(...)));
        [$parts, $params] = [[], []];
        if ($words !== []) {
            $parts[] = $dialect->fulltextMatch([$column]);
            $params[] = $dialect->fulltextQuery($words);
        }
        foreach (array_diff($tokens, $words) as $token) {
            $like = addcslashes($token, '%_\\');
            if (self::isSpaceless($token)) {
                $parts[] = $column . ' LIKE ?';
                $params[] = '%' . $like . '%';
            } else {
                $parts[] = '(' . $column . ' LIKE ? OR ' . $column . ' LIKE ?)';
                array_push($params, $like . '%', '% ' . $like . '%');
            }
        }

        return [implode(' AND ', $parts), $params];
    }

    /** Recomputes the index of one article; called after every save (admin, Claude). */
    public static function index(Db $db, int $idc): void
    {
        $c = $db->one('SELECT title, intro, text, keywords FROM {news} WHERE news_id = ?', [$idc]);
        if ($c !== null) {
            $db->update('news', ['search_text' => self::normalize($c['title'] . ' ' . $c['keywords'] . ' ' . $c['intro'] . ' ' . $c['text'])], ['news_id' => $idc]);
        }
    }

    /**
     * Recomputes the index of one page: its title and the text of its published build (SearchText: what a visitor reads, and the text of
     * components, tabs, Custom HTML and image descriptions), or its text when it has no build. A build with conditions also gets its
     * stored text again, without what the conditions hide (a page published before Build::asText left that out).
     */
    public static function indexPage(Db $db, int $id): void
    {
        $page = $db->one('SELECT title, text, build FROM {pages} WHERE page_id = ?', [$id]);
        if ($page === null) {
            return;
        }
        $build = Build::fromJson($page['build']);
        $text = (string) $page['text'];
        $data = [];
        if ($build !== null) {
            if (str_contains((string) $page['build'], '"conditions"') && ($own = Build::asText($build)) !== $text) {
                $data['text'] = $text = $own;
            }
            $text = SearchText::of($db, $build);
        }
        $db->update('pages', $data + ['search_text' => self::normalize($page['title'] . ' ' . $text)], ['page_id' => $id]);
    }

    /** Recomputes the index of one collection item: its name and the text, lines and formatted-text fields of its data (image paths and addresses would only add noise). */
    public static function indexItem(Db $db, int $id): void
    {
        $item = $db->one('SELECT p.name, p.data, k.fields FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE p.item_id = ?', [$id]);
        if ($item !== null) {
            $db->update('collection_items', ['search_text' => self::normalize($item['name'] . ' ' . self::itemText((string) $item['data'], (string) $item['fields']))], ['item_id' => $id]);
        }
    }

    /** The text of an item as the search reads it (the same for the index and the snippet): its text, lines and html fields. */
    public static function itemText(string $dataJson, string $fieldsJson): string
    {
        $data = json_decode($dataJson, true);
        $keys = array_column(array_filter(json_decode($fieldsJson, true) ?: [], fn (array $f): bool => in_array($f['type'] ?? '', ['text', 'lines', 'html'], true)), 'key');

        return implode(' ', array_filter(array_intersect_key(is_array($data) ? $data : [], array_flip($keys)), 'is_string'));
    }

    /** What the search index still lacks: the number of rows with NULL in search_text per kind. @return array{news: int, pages: int, items: int} */
    public static function pending(Db $db): array
    {
        $row = $db->one('SELECT (SELECT COUNT(*) FROM {news} WHERE search_text IS NULL) AS news, (SELECT COUNT(*) FROM {pages} WHERE search_text IS NULL) AS pages, (SELECT COUNT(*) FROM {collection_items} WHERE search_text IS NULL) AS items');

        return ['news' => (int) ($row['news'] ?? 0), 'pages' => (int) ($row['pages'] ?? 0), 'items' => (int) ($row['items'] ?? 0)];
    }

    /**
     * Fills in the index where it is missing (a site from before the index, a page saved by a path that does not index, a wider folding);
     * in batches so a request or a job does not hold up. Returns the number of rows indexed.
     */
    public static function complete(Db $db, int $batch = 100): int
    {
        $batch = max(1, $batch);
        $done = 0;
        foreach ([['news', 'news_id', self::index(...)], ['pages', 'page_id', self::indexPage(...)], ['collection_items', 'item_id', self::indexItem(...)]] as [$table, $key, $index]) {
            if ($done >= $batch) {
                break;
            }
            foreach (array_column($db->all("SELECT {$key} FROM {{$table}} WHERE search_text IS NULL ORDER BY {$key} LIMIT " . ($batch - $done)), $key) as $id) {
                $index($db, (int) $id);
                $done++;
            }
        }

        return $done;
    }
}
