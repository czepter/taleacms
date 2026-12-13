<?php

declare(strict_types=1);

namespace Talea\Builder;

/**
 * Builder element type. Each type = one class in Builder\Elements with a content schema (properties()), allowed HTML tags,
 * default style and rendering. The output is always one tag per element (the only exceptions are compound elements like FAQ or the news list).
 *
 * Content fields – types: text (a line), inline_text (short text with bold/italic/link), html (formatted text), lines (several lines),
 * link, image, choice, number, boolean, items (a list of objects with the fields „fields“), code, values.
 */
abstract class Element
{
    public const string TYPE = '';
    public const string NAME = '';
    public const string DESCRIPTION = '';
    public const string ICON = 'blok';
    public const string GROUP = 'Content';
    /** Can contain other elements. */
    public const bool CONTAINER = false;
    /** Allowed tags, the first is the default. */
    public const array HTML_TAGS = ['div'];
    /** Only an administrator can insert and change it (custom HTML). */
    public const bool ADMIN_ONLY = false;
    /** Extension key (Core\Extensions) without which the element cannot be inserted and is not rendered on the site; empty = always. */
    public const string EXTENSION = '';
    /** Only with several sites on (TALEA_MULTISITE): off, the type is not offered and prints nothing, as for a switched-off extension. */
    public const bool MULTISITE = false;
    /** Offered only in site parts (header, footer, wrappers) – logo, navigation, page content. */
    public const bool PARTS_ONLY = false;
    /** Offered in the builder's Add panel; false = only edited where it already is (the fields of a form: pages place a form instead). */
    public const bool OFFERED = true;

    /** @return array<string, array<string, mixed>> content fields: key => [type, label, default, options, fields, max] */
    public static function properties(): array
    {
        return [];
    }

    /** Element-specific clean-up of the already sanitized content (cross-field rules such as unique keys); the default changes nothing. */
    public static function sanitizeElement(array $content, string $place, array &$errors): array
    {
        return $content;
    }

    /** @return list<array<string, mixed>> default inner content of a newly inserted container (the editor gives it new ids) */
    public static function defaultChildren(): array
    {
        return [];
    }

    /** @return array<string, array<string, string>> default style of a newly inserted element */
    public static function defaultStyle(): array
    {
        return [];
    }

    /** Base CSS of the type (layer „stavitel“), output only on pages where the type is used. */
    public static function baseCss(): string
    {
        return '';
    }

    /**
     * What a right-to-left page (Arabic) adds after the base CSS: the few rules logical properties cannot say - a centring
     * translate, a clip or a transform origin, a position on a photo that must not mirror. Output only on such pages, so a
     * left-to-right page keeps its CSS as it was.
     */
    public static function rtlCss(): string
    {
        return '';
    }

    /**
     * Declarations a content property adds to this element's own style rule (layer „prvky“, after the style, so that the
     * element's style cannot undo them – e.g. the header that is transparent at the top must be fixed even when its style says sticky).
     * Empty = none; a non-empty result gives the element an id and a style rule even without a style of its own.
     *
     * @param array<string, mixed> $p sanitized element
     */
    public static function behaviourCss(array $p, Context $k): string
    {
        return '';
    }

    /**
     * The alt attribute of an image the element prints: the description, or - on a decorative image, which adds nothing to the content -
     * an empty alt and aria-hidden, so a screen reader skips it.
     */
    public static function altAttributes(string $alt, bool $decorative): string
    {
        return $decorative ? ' alt="" aria-hidden="true"' : ' alt="' . e($alt) . '"';
    }

    /**
     * Whether the element has nothing to show (its filled content is blank): the site prints nothing for it, the editor still does.
     *
     * @param array<string, mixed> $p sanitized element with its content filled
     */
    public static function isBlank(array $p): bool
    {
        return false;
    }

    /** Whether the HTML has no visible text: no text left after tags, entities, whitespace, non-breaking spaces and zero-width characters. */
    protected static function hasNoText(string $html): bool
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return preg_replace('/[\s\x{00A0}\x{200B}-\x{200D}\x{2060}\x{FEFF}]+/u', '', $text) === '';
    }

    /**
     * @param array<string, mixed> $p       sanitized element (type, tag, content, …)
     * @param string               $a       finished attributes (id, class, data-tl-id) starting with a space
     * @param string               $children    rendered nested elements
     */
    abstract public static function render(array $p, string $a, string $children, Context $k): string;
}
