<?php

declare(strict_types=1);

namespace Talea\Builder;

/**
 * The texts of a build as a plain form: Pages → Change the texts, for a phone, where the builder has no room.
 *
 * sections() lists the texts of the content elements in page order. A text is shown as "plain" (no formatting: a line break
 * is a line break, a blank line a new paragraph), "rich" (bold, links, lists…: the small editor of image/editor.js) or
 * "locked" (a table, an image…: only mentioned, it is changed on a computer). toStored() turns what was typed back into the
 * stored form and withValues() writes it into the build; the caller (Admin\PageTextsActions) saves through Build::sanitize().
 */
final class PageTexts
{
    /** Element type => its text properties in the order of the form; an array = a list of items with their text properties. */
    private const array TEXTS = [
        'heading' => ['text'], 'text' => ['html'], 'button' => ['text'], 'list' => ['items'], 'testimonial' => ['text', 'author', 'position'],
        'faq' => ['items' => ['question', 'answer']], 'tabs' => ['tabs' => ['name', 'content']],
        'pricing_table' => ['plans' => ['name', 'price', 'period', 'description', 'features', 'button_text', 'badge']],
        'timeline' => ['milestones' => ['date', 'name', 'content']], 'hotspots' => ['points' => ['name', 'description']], 'progress_bars' => ['items' => ['name']],
        'image' => ['caption'], 'gallery' => ['caption'], 'before_after' => ['before_label', 'after_label'],
        'counter' => ['number', 'prefix', 'suffix', 'caption'], 'rating' => ['text'], 'countdown' => ['end_text'],
        'news_list' => ['heading'], 'newsletter_signup' => ['button_text', 'consent'], 'search' => ['placeholder', 'button_text'],
        'member_menu' => ['sign_in_text', 'sign_out_text'], 'enquiry_button' => ['text'], 'form_embed' => ['button_text'],
        'booking' => ['button_text', 'thank_you', 'consent'],
        'reservation' => ['button_text', 'request_button_text'],
    ];

    /** Texts whose empty value is not offered: most pictures have no caption, the others have nothing or a default of their own. */
    private const array OPTIONAL = ['image.caption', 'gallery.caption', 'news_list.heading', 'form_embed.button_text'];

    /** Elements that are their only text: the name of the element is the whole label. */
    private const array SELF_NAMED = ['heading', 'text', 'button'];

    /** Elements that show content from elsewhere: nothing inside them is a text of this page. */
    private const array SKIP = ['collection_list', 'component'];

    /**
     * Formatting the small editor keeps; a text with anything else is changed in the builder. The same list limits what may be
     * pasted there (image/editor.js, BEYOND_TEXT).
     */
    private const array RICH_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup', 'mark', 'a', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'blockquote'];

    /** A value that is one token only ({{count:reference}}) is filled in by the site. */
    private const string TOKEN_ONLY = '/^\s*\{\{[^{}]*\}\}\s*$/D';

    /** The number of texts in one form: PHP silently drops fields over max_input_vars (1000 by default). */
    public static function limit(): int
    {
        return max(50, min(800, (int) ini_get('max_input_vars') - 50));
    }

    /**
     * The texts in page order, by the top-level sections; a section without texts is left out.
     *
     * @param array<string, mixed> $build
     * @return list<array{number: int, name: string, fields: list<array{key: string, element: string, label: string, item: int, type: string, kind: string, value: string, max: int, optional: bool}>}>
     */
    public static function sections(array $build): array
    {
        $sections = [];
        foreach (array_values($build['children'] ?? []) as $i => $section) {
            $fields = [];
            $name = '';
            self::walk([$section], $fields, $name);
            if ($fields !== []) {
                $sections[] = ['number' => $i + 1, 'name' => $name !== '' ? $name : trim((string) ($section['label'] ?? '')), 'fields' => $fields];
            }
        }

        return $sections;
    }

    /**
     * @param list<array<string, mixed>> $elements
     * @param list<array<string, mixed>> $fields
     */
    private static function walk(array $elements, array &$fields, string &$name): void
    {
        foreach ($elements as $p) {
            $type = (string) ($p['type'] ?? '');
            $className = Build::className($type);
            if ($className === null || in_array($type, self::SKIP, true)) {
                continue;
            }
            $properties = $className::properties();
            $content = is_array($p['content'] ?? null) ? $p['content'] : [];
            if ($type === 'heading' && $name === '' && !str_contains((string) ($content['text'] ?? ''), '{{')) {
                $name = trim((string) preg_replace('/\s+/u', ' ', self::decode((string) preg_replace('#<br ?/?>#i', ' ', (string) ($content['text'] ?? '')))));
            }
            foreach (self::TEXTS[$type] ?? [] as $property => $texts) {
                if (is_array($texts)) {
                    foreach (array_values(is_array($content[$property] ?? null) ? $content[$property] : []) as $n => $item) {
                        foreach ($texts as $key) {
                            self::add($fields, $p['id'] . '.' . $property . '.' . $n . '.' . $key, $className::NAME, $properties[$property]['fields'][$key], $item[$key] ?? '', $n + 1, false);
                        }
                    }
                } else {
                    $definition = $properties[$texts];
                    if (in_array($type, self::SELF_NAMED, true)) {
                        $definition['label'] = '';
                    }
                    self::add($fields, $p['id'] . '.' . $texts, $className::NAME, $definition, $content[$texts] ?? $definition['default'] ?? '', 0, in_array($type . '.' . $texts, self::OPTIONAL, true));
                }
            }
            self::walk(array_values(is_array($p['children'] ?? null) ? $p['children'] : []), $fields, $name);
        }
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $property the definition from Element::properties()
     */
    private static function add(array &$fields, string $key, string $element, array $property, mixed $stored, int $item, bool $optional): void
    {
        $stored = is_scalar($stored) ? (string) $stored : '';
        if (($optional && trim($stored) === '') || preg_match(self::TOKEN_ONLY, strip_tags($stored))) {
            return;
        }
        [$kind, $value] = self::toForm($property['type'], $stored);
        $fields[] = ['key' => $key, 'element' => $element, 'label' => (string) $property['label'], 'item' => $item, 'type' => $property['type'], 'kind' => $kind, 'value' => $value,
            'max' => (int) ($property['max'] ?? 5000), 'optional' => $optional];
    }

    /**
     * The builder's label of a property (translated) as a short label and a hint: "Period (e.g. / month)", "Features – one per
     * line…". A hint about the tokens of the builder is left out.
     *
     * @return array{0: string, 1: string}
     */
    public static function label(string $label): array
    {
        [$name, $hint] = (preg_split('/ – | (?=\()/u', $label, 2) ?: [$label]) + [1 => ''];
        $hint = str_contains($hint, '{{') ? '' : (string) preg_replace('/^\((.*)\)$/u', '$1', $hint);

        return [$name, mb_strtoupper(mb_substr($hint, 0, 1)) . mb_substr($hint, 1)];
    }

    /**
     * The stored value as the form shows it.
     *
     * @param string $type the content field type (Element): text | lines | inline_text | html
     * @return array{0: string, 1: string} [plain | rich | locked, the value (locked = the beginning of the text)]
     */
    public static function toForm(string $type, string $stored): array
    {
        if ($type === 'text') {
            return ['plain', (string) preg_replace('/[ \t]*[\r\n]+[ \t]*/', ' ', $stored)];
        }
        if ($type === 'lines') {
            return ['plain', self::newLines($stored)];
        }
        preg_match_all('#</?([a-z0-9]+)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>#i', $stored, $m);
        $tags = array_unique(array_map(strtolower(...), $m[1]));
        $attributes = trim(implode('', $m[2]), " /\t\n") !== '';
        if (!$attributes && array_diff($tags, $type === 'html' ? ['p', 'br'] : ['br']) === []) {
            $inline = fn (string $html): string => self::decode((string) preg_replace('#[ \t\r\n]*<br ?/?>[ \t\r\n]*#i', "\n", (string) preg_replace('/[ \t\r\n]+/', ' ', trim($html))));
            if (!in_array('p', $tags, true)) {
                return ['plain', $inline($stored)];
            }
            if (trim((string) preg_replace('#<p>.*?</p>#is', '', $stored)) === '' && preg_match_all('#<p>(.*?)</p>#is', $stored, $paragraphs)) {
                return ['plain', implode("\n\n", array_map($inline, $paragraphs[1]))];
            }
        }
        if (array_diff($tags, self::RICH_TAGS) === [] && self::editorKeeps($m[1], $m[2])) {
            return ['rich', $stored];
        }

        return ['locked', mb_substr(trim((string) preg_replace('/\s+/u', ' ', self::decode((string) preg_replace('/</', ' <', $stored)))), 0, 120)];
    }

    /**
     * Whether the small editor keeps every attribute: it drops all but those of a link (ALLOWED in image/editor.js), so an
     * edit would lose an anchor, a class or a list's start. Such a text is changed in the builder.
     *
     * @param list<string> $tags
     * @param list<string> $attributes what each tag carries, in the same order
     */
    private static function editorKeeps(array $tags, array $attributes): bool
    {
        foreach ($attributes as $i => $list) {
            preg_match_all('#([^\s=/"\'<>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?#', $list, $found, PREG_SET_ORDER);
            foreach ($found as $a) {
                $name = strtolower($a[1]);
                $value = strtolower(($a[2] ?? '') . ($a[3] ?? '') . ($a[4] ?? ''));
                $kept = strtolower($tags[$i]) === 'a' && match ($name) {
                    'href', 'title' => true,
                    'target' => $value === '_blank',
                    'rel' => array_diff(preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [], ['noopener', 'noreferrer', 'nofollow', 'ugc', 'sponsored']) === [],
                    default => false,
                };
                if (!$kept) {
                    return false;
                }
            }
        }

        return true;
    }

    /** What was typed as the stored value; $stored is the value of the build the text replaces. */
    public static function toStored(string $type, string $kind, string $typed, string $stored): string
    {
        $typed = trim(self::newLines($typed), " \t\n");
        if ($type === 'text') {
            return (string) preg_replace('/[ \t]*\n+[ \t]*/', ' ', $typed);
        }
        if ($type === 'lines') {
            return $typed;
        }
        if ($kind === 'rich') {
            $typed = self::keepNoBreaks($stored, $typed);

            // Enter in the editor of a one-paragraph text (a heading) makes a paragraph; the element knows only a line break
            return $type === 'html' ? $typed : trim((string) preg_replace(['#(\s*</?p>\s*)+#i', '#^(<br>)+|(<br>)+$#'], ['<br>', ''], $typed));
        }
        $lines = fn (string $text): string => implode('<br>', array_map(fn (string $line): string => trim($line, " \t"),
            explode("\n", str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8')))));
        if ($typed === '' || $type !== 'html') {
            return $typed === '' ? '' : $lines($typed);
        }
        $paragraphs = preg_split('/\n[ \t]*\n\s*/', $typed) ?: [$typed];
        if (count($paragraphs) === 1 && trim($stored) !== '' && !str_contains($stored, '<p>')) {
            return $lines($typed); // a text stored without a paragraph stays without one, its spacing would change
        }

        return implode("\n", array_map(fn (string $p): string => '<p>' . $lines($p) . '</p>', $paragraphs));
    }

    /**
     * Browsers turn the no-break spaces of a paragraph that is being typed into to plain ones (and add their own); those
     * between the same two words as before come back, also next to bold or a link: v&nbsp;<strong>Praze</strong>.
     */
    private static function keepNoBreaks(string $before, string $after): string
    {
        $nbsp = "\u{00A0}"; // \s matches it too, so a word ends there
        $tags = '((?:</?(?:strong|b|em|i|u|s|sub|sup|mark|a)\b[^>]*>)*)';
        $inTag = '<[^>]*>(*SKIP)(*FAIL)|'; // never inside a tag: an address or a title is not a text
        $after = str_replace('&nbsp;', $nbsp, $after);
        preg_match_all('~' . $inTag . '([^\s<>]+)' . $tags . $nbsp . '(?=' . $tags . '([^\s<>]+))~u', str_replace('&nbsp;', $nbsp, $before), $m, PREG_SET_ORDER);
        foreach ($m as [, $left, , , $right]) {
            $after = preg_replace('~' . $inTag . '(?<![^\s<>])(' . preg_quote($left, '~') . $tags . ') (?=' . $tags . preg_quote($right, '~') . '(?![^\s<>]))~u', '${1}' . $nbsp, $after) ?? $after;
        }

        return str_replace($nbsp, '&nbsp;', $after);
    }

    /** Whether all of the typed text is in the stored value: a too long text or one with < > is cut by the sanitizer. */
    public static function survived(string $kind, string $type, string $typed, string $stored): bool
    {
        $letters = fn (string $text): string => (string) preg_replace('/\s+/u', '', $text);

        return $letters($kind === 'rich' ? self::decode($typed) : $typed) === $letters(in_array($type, ['inline_text', 'html'], true) ? self::decode($stored) : $stored);
    }

    /** The mark of a value as the form showed it: a field with the same mark was not edited and is never written. */
    public static function mark(string $kind, string $value): string
    {
        return $kind . ':' . substr(md5(trim(self::newLines($value))), 0, 12);
    }

    /**
     * The edited fields: key => [kind, what was typed]. $seen are the marks the form was rendered with.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function edited(mixed $typed, mixed $seen): array
    {
        $edited = [];
        foreach (is_array($typed) && is_array($seen) ? $typed : [] as $key => $value) {
            $mark = $seen[$key] ?? null;
            if (is_string($value) && is_string($mark) && in_array($kind = explode(':', $mark)[0], ['plain', 'rich'], true) && self::mark($kind, $value) !== $mark) {
                $edited[(string) $key] = [$kind, $value];
            }
        }

        return $edited;
    }

    /**
     * The stored value under a key of sections().
     *
     * @param array<string, mixed> $build
     */
    public static function stored(array $build, string $key): string
    {
        [$id, $property, $n, $sub] = explode('.', $key) + [1 => '', null, null];
        $content = self::find($build['children'] ?? [], $id)['content'] ?? [];
        $value = $n === null ? $content[$property] ?? '' : $content[$property][(int) $n][$sub] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The build with new stored values under keys of sections(); everything else stays as it is. An empty value is an empty
     * text, never the element's sample text (which is why this does not go through Builder\Edits, where '' removes the key).
     *
     * @param array<string, mixed> $build
     * @param array<string, string> $values
     * @return array<string, mixed>
     */
    public static function withValues(array $build, array $values): array
    {
        $byId = [];
        foreach ($values as $key => $value) {
            [$id, $property, $n, $sub] = explode('.', (string) $key) + [1 => '', null, null];
            $byId[$id][] = [$property, $n, $sub, $value];
        }
        $write = function (array $elements) use (&$write, $byId): array {
            foreach ($elements as &$p) {
                foreach ($byId[$p['id'] ?? ''] ?? [] as [$property, $n, $sub, $value]) {
                    if ($n === null) {
                        $p['content'][$property] = $value;
                    } else {
                        $p['content'][$property][(int) $n][$sub] = $value;
                    }
                }
                if (!empty($p['children'])) {
                    $p['children'] = $write($p['children']);
                }
            }

            return $elements;
        };
        $build['children'] = $write($build['children'] ?? []);

        return $build;
    }

    /**
     * @param list<array<string, mixed>> $elements
     * @return array<string, mixed>|null
     */
    private static function find(array $elements, string $id): ?array
    {
        foreach ($elements as $p) {
            if (($p['id'] ?? null) === $id || ($p = self::find($p['children'] ?? [], $id)) !== null) {
                return $p;
            }
        }

        return null;
    }

    private static function newLines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    private static function decode(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
