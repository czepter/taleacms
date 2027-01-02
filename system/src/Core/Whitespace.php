<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The one place that says what blank space is: what is cut from the edges of a typed value, and when nothing is left of it.
 * Besides the ASCII blanks also the no-break, em, ideographic and other spaces and the zero-width space. Characters inside a
 * value are never touched, and the zero-width joiners (U+200C, U+200D) are not blank: emoji and several scripts need them.
 * Passwords are not trimmed with this.
 */
final class Whitespace
{
    private const string BLANKS = " \t\n\r\0\x0B\x0C\u{0085}\u{00A0}\u{1680}\u{180E}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}"
        . "\u{2008}\u{2009}\u{200A}\u{200B}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}";

    public static function trim(string $value): string
    {
        // bytes that are not UTF-8 are left for the caller to refuse, not replaced on the way
        return mb_check_encoding($value, 'UTF-8') ? mb_trim($value, self::BLANKS, 'UTF-8') : trim($value);
    }

    public static function isBlank(string $value): bool
    {
        return self::trim($value) === '';
    }

    /** Formatted text with nothing to see: no picture, frame, table or line, and no character besides blanks. */
    public static function isBlankHtml(string $html): bool
    {
        return preg_match('/<(img|iframe|video|audio|hr|table|svg|picture|embed|object)\b/i', $html) !== 1
            && self::isBlank(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
