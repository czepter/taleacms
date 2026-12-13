<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Builder\Context;
use Talea\Builder\Element;

/** Formatted text from the editor: paragraphs, lists, subheadings, links, tables. */
final class Text extends Element
{
    public const string TYPE = 'text';
    public const string NAME = 'Text';
    public const string DESCRIPTION = 'Paragraphs, lists, links and tables from the editor.';
    public const string ICON = 'text';
    public const array HTML_TAGS = ['div'];
    /** The look of the links inside the text: as the site shows them, no underline until hover, or in the colour of the text around them. */
    public const array LINK_STYLES = ['default' => 'as the site shows links', 'subtle' => 'no underline, underlined on hover', 'text_colour' => 'in the text colour'];
    private const array LINK_CLASSES = ['subtle' => ' tl-text--links-subtle', 'text_colour' => ' tl-text--links-text'];

    public static function properties(): array
    {
        return [
            'html' => ['type' => 'html', 'label' => 'Text', 'default' => '<p>' . t('Write your text here. A few sentences telling visitors what they will find here are enough.') . '</p>'],
            'link_style' => ['type' => 'choice', 'label' => 'Links in the text', 'default' => 'default', 'options' => self::LINK_STYLES],
        ];
    }

    public static function baseCss(): string
    {
        return '.tl-text > :first-child { margin-block-start: 0; }
.tl-text > :last-child { margin-block-end: 0; }
.tl-text img { max-width: 100%; height: auto; }
.tl-text pre { max-width: 100%; overflow-x: auto; }
.tl-text :is(h2, h3)[id] { scroll-margin-top: 6rem; }
:where(.build) mark { background: none; color: var(--tl-color-secondary); }
:where(.tl-text--links-subtle a) { text-decoration: none; }
:where(.tl-text--links-subtle a:is(:hover, :focus-visible)) { text-decoration: underline; }
:where(.tl-text--links-text a) { color: inherit; }';
    }

    /** Tags a text without visible text may hold and still be blank; anything else (image, table, rule, embed …) is content. */
    private const string TEXT_TAGS = 'p|br|span|strong|b|em|i|u|s|mark|sub|sup|small|a|div|h[1-6]|ul|ol|li|blockquote|code|bdi';

    /** No visible text, only text tags and no jump target (an empty tag with an id). */
    public static function isBlank(array $p): bool
    {
        $html = (string) ($p['content']['html'] ?? '');
        if (!self::hasNoText($html)) {
            return false;
        }
        preg_match_all('/<\/?([a-z][a-z0-9]*)\b([^>]*)>/i', $html, $tags, PREG_SET_ORDER);
        foreach ($tags as [, $name, $attributes]) {
            if (!preg_match('/^(?:' . self::TEXT_TAGS . ')$/i', $name) || preg_match('/\sid\s*=/i', $attributes)) {
                return false;
            }
        }

        return true;
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        $html = $k->inLoop === 0 ? self::anchors($p['content']['html'], $k) : $p['content']['html'];

        return '<div' . self::withClass($a, 'tl-text' . (self::LINK_CLASSES[$p['content']['link_style'] ?? 'default'] ?? '')) . '>' . $html . '</div>';
    }

    /**
     * Subheadings h2 and h3 get an anchor from their text ("#what-you-need"), so that one can link to a specific part of the page.
     * A heading with its own id stays as it is; in collection list cards no anchors are added (they would repeat).
     */
    private static function anchors(string $html, Context $k): string
    {
        if (!preg_match('/<h[23]\b/i', $html)) {
            return $html;
        }

        return preg_replace_callback('#<(h[23])\b([^>]*)>(.*?)</\1>#is', function (array $m) use ($k): string {
            $text = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5));
            if ($text === '' || preg_match('/\sid\s*=/i', $m[2])) {
                return $m[0];
            }
            $id = $base = slugify($text, 60);
            if ($id === '') {
                return $m[0];
            }
            for ($i = 2; isset($k->anchors[$id]); $i++) {
                $id = $base . '-' . $i;
            }
            $k->anchors[$id] = true;

            return '<' . $m[1] . $m[2] . ' id="' . e($id) . '">' . $m[3] . '</' . $m[1] . '>';
        }, $html) ?? $html;
    }

    /** Adds the type's base class to the finished attributes (before the user's classes). */
    public static function withClass(string $a, string $className): string
    {
        return str_contains($a, ' class="') ? str_replace(' class="', ' class="' . $className . ' ', $a) : $a . ' class="' . $className . '"';
    }
}
