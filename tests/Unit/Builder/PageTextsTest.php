<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Builder;

use PHPUnit\Framework\TestCase;
use Talea\Builder\Build;
use Talea\Builder\PageTexts;

/** The texts of a page as a form for a phone: what was not edited is never written; formatting, links and lists survive. */
final class PageTextsTest extends TestCase
{
    private const NBSP = "\u{00A0}";

    /** @return array<string, mixed> */
    private static function build(): array
    {
        [$build] = Build::sanitize(['children' => [
            ['id' => 'seca', 'type' => 'section', 'children' => [
                ['id' => 'heada', 'type' => 'heading', 'content' => ['text' => 'Our<br>work<mark>.</mark>']],
                ['id' => 'texta', 'type' => 'text', 'content' => ['html' => '<p>First &amp; best in&nbsp;Prague.</p><p>Line one<br>line two</p>']],
                ['id' => 'textb', 'type' => 'text', 'content' => ['html' => '<p>Call <a href="/contact">us</a> in&nbsp;Brno today</p><ul><li>one</li></ul>']],
                ['id' => 'textc', 'type' => 'text', 'content' => ['html' => '<p>Prices</p><table><tbody><tr><td>1</td></tr></tbody></table>']],
                ['id' => 'butt', 'type' => 'button', 'content' => ['text' => 'Write to us', 'link' => '/contact']],
                ['id' => 'imga', 'type' => 'image', 'content' => ['src' => 'media/a.webp', 'caption' => '']],
            ]],
            ['id' => 'secb', 'type' => 'section', 'label' => 'Questions', 'children' => [
                ['id' => 'faqa', 'type' => 'faq', 'content' => ['items' => [['question' => 'How much?', 'answer' => '<p>A little.</p>'], ['question' => 'When?', 'answer' => '<p>Soon.</p>']]]],
                ['id' => 'cnta', 'type' => 'counter', 'content' => ['number' => '{{count:reference}}', 'suffix' => '', 'caption' => 'projects']],
                ['id' => 'lista', 'type' => 'list', 'content' => ['items' => "One\nTwo"]],
                ['id' => 'colla', 'type' => 'collection_list', 'content' => ['collection' => 'reference'], 'children' => [['id' => 'vcoll', 'type' => 'heading', 'content' => ['text' => '{{title}} of ours']]]],
                ['id' => 'forma', 'type' => 'form'],
            ]],
            ['id' => 'secc', 'type' => 'section', 'children' => [['id' => 'diva', 'type' => 'divider']]],
        ]]);

        return $build;
    }

    /** @return array<string, array<string, mixed>> the fields of the form by key */
    private static function fields(array $build): array
    {
        return array_column(array_merge([], ...array_column(PageTexts::sections($build), 'fields')), null, 'key');
    }

    /** @param array<string, string> $typed key => what the person typed */
    private static function save(array $build, array $typed): array
    {
        $fields = self::fields($build);
        $values = [];
        foreach ($typed as $key => $text) {
            $values[$key] = PageTexts::toStored($fields[$key]['type'], $fields[$key]['kind'], $text, PageTexts::stored($build, $key));
        }
        [$new] = Build::sanitize(PageTexts::withValues($build, $values), true, $build);

        return $new;
    }

    public function testSectionsListTheTextsInPageOrder(): void
    {
        $build = self::build();
        $this->assertSame(['Our work.', 'Questions'], array_column(PageTexts::sections($build), 'name'), 'by their heading or their name, without sections that have no text');
        $fields = self::fields($build);
        $this->assertSame(['heada.text', 'texta.html', 'textb.html', 'textc.html', 'butt.text', 'faqa.items.0.question', 'faqa.items.0.answer', 'faqa.items.1.question', 'faqa.items.1.answer',
            'cnta.prefix', 'cnta.suffix', 'cnta.caption', 'lista.items'], array_keys($fields), 'no token, no empty caption, nothing of a collection list or a form');
        $this->assertSame(['heada.text' => 'rich', 'texta.html' => 'plain', 'textb.html' => 'rich', 'textc.html' => 'locked'] + array_fill_keys(array_keys($fields), 'plain'), array_column($fields, 'kind', 'key'),
            'formatting goes to the editor, a table is left to the builder');
        $this->assertSame('First & best in' . self::NBSP . "Prague.\n\nLine one\nline two", $fields['texta.html']['value'], 'paragraphs and line breaks as typed text');
    }

    public function testATextWithAttributesTheSmallEditorDropsIsLeftToTheBuilder(): void
    {
        foreach (['<h2 id="prices">Prices</h2>', '<p class="lead">Hello <strong>you</strong></p>', '<ol start="3"><li>three</li></ol>', '<p lang="en">Hi <em>there</em></p>',
            '<p><a href="/x" title="a > b" id="y">x</a></p>', '<p><a href="/x" rel="me">x</a></p>'] as $stored) {
            $this->assertSame('locked', PageTexts::toForm('html', $stored)[0], $stored);
        }
        $link = '<p>See <a href="https://example.com/" title="a > b" target="_blank" rel="noopener nofollow">this</a></p>';
        $this->assertSame(['rich', $link], PageTexts::toForm('html', $link), 'a link keeps its own attributes');
    }

    public function testEveryTextWrittenBackAsShownGivesTheSameBuild(): void
    {
        $build = self::build();
        $values = [];
        foreach (self::fields($build) as $key => $f) {
            if ($f['kind'] !== 'locked') {
                $stored = PageTexts::stored($build, $key);
                $this->assertSame($stored, PageTexts::toStored($f['type'], $f['kind'], $f['value'], $stored), 'there and back: ' . $key);
                $values[$key] = $stored;
            }
        }
        $this->assertSame(Build::toJson($build), Build::toJson(Build::sanitize(PageTexts::withValues($build, $values), true, $build)[0]), 'the build is byte for byte the same');
    }

    public function testOnlyWhatWasTypedChanges(): void
    {
        $build = self::build();
        $new = self::save($build, ['texta.html' => 'First & best in' . self::NBSP . "Prague.\r\n\r\nA < B\r\nnew line\r\n\r\n\r\nThird", 'faqa.items.1.question' => 'When exactly?', 'lista.items' => "One\r\nTwo\r\nThree"]);
        $this->assertSame("<p>First &amp; best in&nbsp;Prague.</p>\n<p>A &lt; B<br>new line</p>\n<p>Third</p>", PageTexts::stored($new, 'texta.html'), 'typed lines and paragraphs; < is a character');
        $this->assertSame(['How much?', 'When exactly?'], array_column($new['children'][1]['children'][0]['content']['items'], 'question'), 'one item of a list changes, the others stay');
        $this->assertSame("One\nTwo\nThree", PageTexts::stored($new, 'lista.items'));

        $expected = $build;
        $expected['children'][0]['children'][4]['content']['text'] = 'Write';
        $this->assertSame($expected, self::save($build, ['butt.text' => 'Write']), 'nothing else of the build changes: links, styles, ids');
    }

    public function testAnEmptiedTextIsEmptyNotTheSampleText(): void
    {
        $build = self::build();
        foreach (['heada.text', 'texta.html', 'butt.text', 'faqa.items.0.question', 'lista.items'] as $key) {
            $this->assertSame('', PageTexts::stored(self::save($build, [$key => '']), $key), $key);
        }
    }

    public function testFormattingAndLinksFromTheEditorSurvive(): void
    {
        $build = self::build();
        $new = self::save($build, ['textb.html' => '<p><strong>Call</strong> <a href="/contact" target="_blank">us</a> in Brno</p><ul><li>one</li><li>two</li></ul>']);
        $this->assertSame("<p><strong>Call</strong> <a href=\"/contact\" target=\"_blank\" rel=\"noopener\">us</a> in&nbsp;Brno</p>\n<ul><li>one</li><li>two</li></ul>", PageTexts::stored($new, 'textb.html'), 'bold, links and lists stay, and the no-break space comes back');
        $this->assertSame('Our<br>work<mark>.</mark><br>Now', PageTexts::toStored('inline_text', 'rich', 'Our<p>work<mark>.</mark></p><p>Now</p>', ''), 'Enter in the editor of a heading is a line break');
    }

    public function testNoBreakSpacesReturnAfterTheEditor(): void
    {
        $results = array_map(fn (array $t): string => PageTexts::toStored('html', 'rich', $t[0], $t[1]), [
            ['<p>Jsme tu v <strong>Praze</strong> a Brně</p>', '<p>Jsme v&nbsp;<strong>Praze</strong> a&nbsp;Brně</p>'], // check-english: allow
            ['<p>About 10 <a href="/v Praze" title="v Praze">kg</a> <em>v</em> Praze</p>', '<p>10&nbsp;<a href="/v Praze" title="v Praze">kg</a> <em>v</em>&nbsp;Praze</p>'],
            ['<p>New: <strong>Smith &amp; Co</strong> for $1 now</p>', '<p><strong>Smith&nbsp;&amp;&nbsp;Co</strong> for&nbsp;$1 now</p>'],
        ]);
        $this->assertSame(['<p>Jsme tu v&nbsp;<strong>Praze</strong> a&nbsp;Brně</p>', '<p>About 10&nbsp;<a href="/v Praze" title="v Praze">kg</a> <em>v</em>&nbsp;Praze</p>', // check-english: allow
            '<p>New: <strong>Smith&nbsp;&amp;&nbsp;Co</strong> for&nbsp;$1 now</p>'], $results, 'also next to bold or a link, never inside a tag');
        $this->assertSame('<p>ends v </p><p>Praze, live Praze</p>', PageTexts::toStored('html', 'rich', '<p>ends v </p><p>Praze, live Praze</p>', '<p>v&nbsp;Praze</p>'), 'not across paragraphs or between other words');
        $this->assertSame('a<br>b', PageTexts::toStored('html', 'plain', "a\nb", 'a'), 'a text without a paragraph stays without one');
    }

    public function testACutTextIsNoticed(): void
    {
        $this->assertSame([false, true, true], [PageTexts::survived('plain', 'text', 'under <5 kg', 'under '), PageTexts::survived('plain', 'inline_text', 'a < b', 'a &lt; b'), PageTexts::survived('rich', 'html', '<p>a&nbsp;b</p>', '<p>a b</p>')]);
    }

    public function testOnlyEditedFieldsCount(): void
    {
        $fields = self::fields(self::build());
        $seen = array_map(fn (array $f): string => PageTexts::mark($f['kind'], $f['value']), $fields);
        $typed = array_map(fn (array $f): string => str_replace("\n", "\r\n", $f['value']), $fields);
        $this->assertSame([], PageTexts::edited($typed, $seen), 'the form sent back unchanged edits nothing');
        $this->assertSame(['butt.text' => ['plain', 'Go']], PageTexts::edited(['butt.text' => 'Go', 'textc.html' => 'x', 'other.text' => 'y'] + $typed, $seen), 'only the edited field, never an unknown or a locked one');
        $this->assertSame([[], [], []], [PageTexts::edited('x', $seen), PageTexts::edited(['butt.text' => ['a']], $seen), PageTexts::edited($typed, null)], 'broken input edits nothing');
    }

    public function testAnOptionalTextLeavesTheFormOnlyWhenEmptied(): void
    {
        [$build] = Build::sanitize(['children' => [['id' => 'sec', 'type' => 'section', 'children' => [
            ['id' => 'quo', 'type' => 'testimonial', 'content' => ['text' => 'Good', 'author' => 'Jana', 'position' => 'Boss']],
            ['id' => 'img', 'type' => 'image', 'content' => ['src' => 'media/a.webp', 'caption' => 'Yard']],
        ]]]]);
        $this->assertSame(['img.caption'], array_keys(array_filter(self::fields($build), fn (array $f): bool => $f['optional'])));
        $emptied = self::save($build, array_fill_keys(array_keys(self::fields($build)), ''));
        $this->assertSame(['img.caption'], array_values(array_diff(array_keys(self::fields($build)), array_keys(self::fields($emptied)))), 'every other emptied text can be filled in again');
    }

    public function testLabelsOfTheBuilderBecomeShortOnesWithAHint(): void
    {
        $this->assertSame([['Label', ''], ['Period', 'E.g. / month'], ['Features', 'One per line; a line starting with "-" is not included'], ['Number', ''], ['', '']],
            array_map(PageTexts::label(...), ['Label', 'Period (e.g. / month)', 'Features – one per line; a line starting with "-" is not included', 'Number – or a token ({{fact.x}}, {{count:y}})', '']));
    }

    public function testTheListFollowsTheElementsAndTheEditor(): void
    {
        $wrong = [];
        foreach ((new \ReflectionClassConstant(PageTexts::class, 'TEXTS'))->getValue() as $type => $texts) {
            $properties = Build::className($type)::properties();
            foreach ($texts as $property => $text) {
                foreach (is_array($text) ? $text : [$text] as $key) {
                    $definition = is_array($text) ? $properties[$property]['fields'][$key] ?? null : $properties[$key] ?? null;
                    if (!in_array($definition['type'] ?? '', ['text', 'inline_text', 'html', 'lines'], true)) {
                        $wrong[] = $type . '.' . $key;
                    }
                }
            }
        }
        $this->assertSame([], $wrong, 'every listed text is a text property of its element');
        $tags = implode('|', (new \ReflectionClassConstant(PageTexts::class, 'RICH_TAGS'))->getValue());
        $this->assertStringContainsString('texts: /<(?!\/?(?:' . $tags . ')\b)/i', (string) file_get_contents(TALEA_ROOT . '/image/editor.js'), 'pasting lets in exactly the formatting the form opens again');
    }
}
