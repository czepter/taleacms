<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Safe HTML from users without administrator permission (author and editor of news and pages, MCP with their token).
 * Unlike the conversion from WordPress (WpContent) it keeps the structure and the classes from the editor and removes only what can run code
 * or take over an account: scripts, frames, forms, event handlers, styles, the site's script hooks (data-…), Talea's own tl- classes and javascript:/data: URLs.
 * An administrator can insert custom HTML (the HTML element, layouts), so their text is not sanitized.
 */
final class Html
{
    private const string HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    /** Elements without an end tag. */
    private const array VOID = ['area', 'base', 'basefont', 'bgsound', 'br', 'col', 'embed', 'frame', 'hr', 'img', 'input', 'keygen', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    private const array DISCARD = ['script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select', 'textarea',
        'template', 'noscript', 'noembed', 'noframes', 'xmp', 'plaintext', 'svg', 'math', 'link', 'meta', 'base', 'head', 'title', 'dialog', 'portal'];

    /** Allowed attributes (besides aria-* and a numeric data-id on an image); the others – mainly on…, style, data-…, formaction, srcdoc – are removed. */
    private const array ATTRIBUTES = ['href', 'src', 'alt', 'title', 'class', 'id', 'width', 'height', 'colspan', 'rowspan', 'scope', 'target', 'rel', 'lang', 'dir',
        'loading', 'decoding', 'srcset', 'sizes', 'start', 'reversed', 'type', 'cite', 'datetime', 'controls', 'poster', 'preload', 'playsinline', 'muted', 'loop'];

    /** Attributes that carry a URL or address list. Shared across HTML/code filtering, fact filling, and collection template mailto checks. */
    public const array URL_ATTRIBUTES = ['href', 'src', 'srcset', 'imagesrcset', 'action', 'formaction', 'poster', 'cite', 'background', 'data', 'ping', 'xlink:href',
        'longdesc', 'lowsrc', 'dynsrc', 'codebase', 'usemap', 'manifest', 'icon'];

    /** Whether an HTML or SVG attribute name carries a URL (including namespaced *:href attributes). */
    public static function isUrlAttribute(string $name): bool
    {
        $lower = strtolower($name);

        return in_array($lower, self::URL_ATTRIBUTES, true) || str_ends_with($lower, ':href');
    }

    /**
     * Ids the site frame and its scripts look up: the skip link target, the menu, the cookie bar, the basket field, and the
     * globals of measurement and maps (an element id becomes window.<id>). Compared in lower case.
     */
    private const array RESERVED_IDS = ['main', 'navigation', 'cookies-bar', 'cookies-heading', 'cookies-reopen', 'poptavka', 'screen-hours',
        'l', 't', 'datalayer', 'gtag', 'grecaptcha', 'hcaptcha', 'turnstile', '_paq', 'fbq', 'pintrk', 'lintrk', 'plausible', 'umami'];

    /**
     * May content keep this id? Anchors (#price-list) keep working; an id the site frame uses (RESERVED_IDS), one in the
     * system's own namespace (tl-…, talea…) or one with other characters goes – it would take over the frame's hook.
     */
    public static function isSafeId(string $id): bool
    {
        return preg_match('/^[\p{L}\p{N}_.:-]{1,100}$/uD', $id) === 1 && preg_match('/^(tl[-_]|talea)/i', $id) !== 1 && !in_array(mb_strtolower($id), self::RESERVED_IDS, true);
    }

    /**
     * The class attribute of a user's text without Talea's reserved "tl-…" classes (#331, as the builder with Build::CLASS_PATTERN): the
     * site's scripts and styles hook on them, so a text must not borrow them. Any case; the other classes stay exactly as they were.
     * The editor (image/editor.js) writes no "tl-" class; the ones a news text gets (Front\NewsText: outline, sharing, players) are added
     * when it is shown, after this. '' = nothing left (the attribute goes).
     */
    public static function textClasses(string $value): string
    {
        $tokens = preg_split('/[\t\n\f\r ]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $kept = array_filter($tokens, fn (string $t): bool => stripos($t, 'tl-') !== 0);

        return count($kept) === count($tokens) ? $value : implode(' ', $kept);
    }

    /**
     * Stored HTML (a news intro, a description) as one line of plain text for a meta description, structured data, feeds or
     * llms.txt: block ends become spaces, entities characters (&nbsp; from WordPress or a site import), every run of whitespace
     * (U+00A0 too) one space; $width > 0 shortens it with an ellipsis. The result is text, not HTML: escape it on output.
     */
    public static function plain(string $html, int $width = 0): string
    {
        $text = strip_tags((string) preg_replace('#</(p|h[1-6]|li|dt|dd|blockquote|figcaption|div|td|th)>|<br\s*/?>#i', ' ', $html));
        $text = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return $width > 0 ? mb_strimwidth($text, 0, $width, '…') : $text;
    }

    public static function safe(string $html): string
    {
        if (trim($html) === '' || !preg_match('/<|&/', $html)) {
            return $html;
        }
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR, 'UTF-8');
        $body = $doc->body;
        if ($body === null) {
            return '';
        }
        self::node($body);

        return self::inner($body);
    }

    /**
     * The children of a node as HTML. Like Dom\HTMLDocument::saveHtml(), but an attribute value never keeps a raw < or >
     * (the current HTML serialization rules): sanitized HTML then contains a < only where a tag really starts, so nothing
     * downstream – a regular expression, strip_tags, another parser – can read attribute text as markup.
     */
    public static function inner(\Dom\Node $parent): string
    {
        $output = '';
        foreach ($parent->childNodes as $n) {
            $output .= self::outer($n);
        }

        return $output;
    }

    /** One node as HTML, with the same escaping of attribute values as inner(). */
    public static function outer(\Dom\Node $node): string
    {
        if (!$node instanceof \Dom\Element) {
            $doc = $node->ownerDocument;

            return $doc instanceof \Dom\HTMLDocument ? $doc->saveHtml($node) : '';
        }
        $html = $node->namespaceURI === self::HTML_NAMESPACE;
        $name = $html ? $node->localName : $node->tagName;
        $output = '<' . $name;
        foreach ($node->attributes as $a) {
            if (preg_match('/^[^\s"\'>\/=<\x00-\x1f\x7f]+$/', $a->name)) { // a name the parser would read differently is left out
                $output .= ' ' . $a->name . '="' . str_replace(['&', "\u{00A0}", '"', '<', '>'], ['&amp;', '&nbsp;', '&quot;', '&lt;', '&gt;'], $a->value) . '"';
            }
        }
        $output .= '>';
        if ($html && in_array($name, self::VOID, true)) {
            return $output;
        }
        // the inert content of a <template> as the parser keeps it (every sanitizer discards the element itself)
        $output .= $html && $name === 'template' ? $node->innerHTML : self::inner($node);

        return $output . '</' . $name . '>';
    }

    /** Elements that end a line of text: a space beside one of them is at the edge of a paragraph. */
    private const array BLOCKS = ['address', 'article', 'aside', 'blockquote', 'body', 'dd', 'details', 'div', 'dl', 'dt', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'summary', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul'];

    /**
     * Keeps the no-break spaces somebody put there on purpose (v&nbsp;Praze, 10&nbsp;kg) and clears the ones that only typing or a
     * layout habit leaves behind: next to another space, and at the edge of a paragraph or a line (a heading, a list item, a table
     * cell, after a <br>). In <pre> and <code> every one is a plain space. Works on the text nodes under $root, never on markup.
     */
    public static function tidyNoBreakSpaces(\Dom\Node $root): void
    {
        $nbsp = "\u{00A0}";
        $nodes = [];
        $collect = static function (\Dom\Node $node) use (&$collect, &$nodes): void {
            foreach ($node->childNodes as $child) {
                if ($child instanceof \Dom\Text) {
                    $nodes[] = $child;
                } elseif ($child instanceof \Dom\Element) {
                    $collect($child);
                }
            }
        };
        $collect($root);
        foreach ($nodes as $text) {
            $data = $text->data;
            if (!str_contains($data, $nbsp)) {
                continue;
            }
            for ($up = $text->parentNode; $up instanceof \Dom\Element; $up = $up->parentNode) {
                if (in_array($up->localName, ['pre', 'code'], true)) {
                    $text->data = str_replace($nbsp, ' ', $data);
                    continue 2;
                }
            }
            // a run of spaces that has a no-break space and a plain one is one plain space
            $data = (string) preg_replace_callback('/[ \t\r\n\x{00A0}]+/u', static fn (array $m): string => str_contains($m[0], "\u{00A0}") && preg_match('/[ \t\r\n]/', $m[0]) === 1 ? ' ' : $m[0], $data);
            foreach ([true, false] as $leading) {
                $edge = $leading ? str_starts_with($data, $nbsp) : str_ends_with($data, $nbsp);
                if ($edge && (($neighbour = self::neighbourCharacter($text, !$leading)) === null || preg_match('/^\s$/u', $neighbour) === 1)) {
                    $data = (string) preg_replace($leading ? '/^\x{00A0}+/u' : '/\x{00A0}+$/u', '', $data);
                }
            }
            $text->data = $data;
        }
    }

    /** The character next to a text node in the same line of text (forward or back): null at the edge of a block or a line break. */
    private static function neighbourCharacter(\Dom\Node $from, bool $forward): ?string
    {
        $node = $from;
        while (true) {
            $next = $forward ? $node->nextSibling : $node->previousSibling;
            if ($next === null) {
                $node = $node->parentNode;
                if (!$node instanceof \Dom\Element || in_array($node->localName, self::BLOCKS, true)) {
                    return null;
                }
                continue;
            }
            $node = $next;
            if ($next instanceof \Dom\Element) {
                if ($next->localName === 'br' || in_array($next->localName, self::BLOCKS, true)) {
                    return null;
                }
                $content = $next->textContent;
                if ($content === '' && in_array($next->localName, ['img', 'svg', 'picture', 'video', 'audio', 'iframe', 'input', 'canvas'], true)) {
                    return '|'; // something that is there, not a space
                }
            } elseif ($next instanceof \Dom\Text) {
                $content = $next->data;
            } else {
                continue;
            }
            if ($content !== '') {
                return $forward ? mb_substr($content, 0, 1) : mb_substr($content, -1);
            }
        }
    }

    /**
     * Parses an HTML fragment, lets $change edit it on the DOM and writes it back with inner(). Changes of sanitized HTML
     * (rewriting images, dropping attributes) go through here, never through regular expressions over the markup.
     *
     * @param callable(\Dom\HTMLElement, \Dom\HTMLDocument): void $change gets the <body> holding the fragment
     */
    public static function transform(string $html, callable $change): string
    {
        $doc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR, 'UTF-8');
        $body = $doc->body;
        if (!$body instanceof \Dom\HTMLElement) {
            return '';
        }
        $change($body, $doc);

        return self::inner($body);
    }

    /**
     * Rewrites the <img> elements of (sanitized) HTML on the DOM – the importers point images at Media this way.
     * $image gets the image's src and alt (entities decoded) and returns null to keep the image as it is, false to remove it,
     * or the new attributes (all others are dropped). When nothing changes, the HTML comes back untouched.
     *
     * @param callable(string, string): (array<string, string|int>|false|null) $image
     */
    public static function rewriteImages(string $html, callable $image): string
    {
        if (stripos($html, '<img') === false) {
            return $html;
        }
        $changed = false;
        $output = self::transform($html, function (\Dom\HTMLElement $body) use ($image, &$changed): void {
            foreach (iterator_to_array($body->querySelectorAll('img')) as $img) {
                $result = $image((string) $img->getAttribute('src'), (string) $img->getAttribute('alt'));
                if ($result === null) {
                    continue;
                }
                $changed = true;
                if ($result === false) {
                    $img->remove();
                    continue;
                }
                foreach (iterator_to_array($img->attributes) as $a) {
                    $img->removeAttribute($a->name);
                }
                foreach ($result as $name => $value) {
                    $img->setAttribute($name, (string) $value);
                }
            }
        });

        return $changed ? $output : $html;
    }

    /** Sanitizes only for users without administrator permission (and for an administrator's Claude connection without full access). */
    public static function forUser(string $html, Auth $auth): string
    {
        return $auth->canWriteCode() ? $html : self::safe($html);
    }

    private static function node(\Dom\Node $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $n) {
            if ($n instanceof \Dom\Comment) {
                $n->remove();
                continue;
            }
            if (!$n instanceof \Dom\Element) {
                continue;
            }
            if (in_array(strtolower($n->localName), self::DISCARD, true)) {
                $n->remove();
                continue;
            }
            foreach (iterator_to_array($n->attributes) as $a) {
                $name = strtolower($a->name);
                $ok = (in_array($name, self::ATTRIBUTES, true) || preg_match('/^aria-[a-z]{2,20}$/', $name)
                        || ($name === 'data-id' && strtolower($n->localName) === 'img' && (ctype_digit($a->value) || Uuid::valid($a->value)))) // the Media public id the editor puts on an image (older texts carry the number)
                    && (!in_array($name, ['href', 'src', 'poster', 'cite'], true) || WpContent::isSafeUrl($a->value))
                    && ($name !== 'srcset' || !preg_match('/(javascript|data|vbscript):/i', $a->value))
                    && ($name !== 'target' || $a->value === '_blank')
                    && ($name !== 'id' || self::isSafeId($a->value));
                if (!$ok) {
                    $n->removeAttribute($a->name);
                } elseif ($name === 'class' && ($classes = self::textClasses($a->value)) !== $a->value) {
                    $classes === '' ? $n->removeAttribute($a->name) : $n->setAttribute($a->name, $classes); // #331: Talea's tl- classes go
                }
            }
            if (strtolower($n->localName) === 'a' && $n->getAttribute('target') === '_blank') {
                $n->setAttribute('rel', 'noopener');
            }
            self::node($n);
        }
    }
}
