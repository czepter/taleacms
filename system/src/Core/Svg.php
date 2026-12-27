<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Uploaded SVG (logos, icons): it is cleaned down to a list of allowed tags and attributes. Scripts, event handlers,
 * foreignObject, links outside the file and embedded HTML disappear – only the drawing remains. The server also sends it
 * with a strict CSP (media/.htaccess).
 */
final class Svg
{
    private const array HTML_TAGS = ['svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'defs', 'lineargradient',
        'radialgradient', 'stop', 'clippath', 'mask', 'title', 'desc', 'use', 'symbol', 'pattern'];

    private const array ATTRIBUTES = ['id', 'class', 'viewbox', 'width', 'height', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'd', 'points',
        'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray',
        'stroke-dashoffset', 'stroke-opacity', 'opacity', 'transform', 'offset', 'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform', 'spreadmethod',
        'fx', 'fy', 'clip-path', 'mask', 'font-family', 'font-size', 'font-weight', 'text-anchor', 'dominant-baseline', 'letter-spacing', 'preserveaspectratio',
        'xmlns', 'version', 'href', 'xlink:href', 'style', 'role', 'aria-label', 'aria-hidden', 'focusable', 'patternunits', 'vector-effect', 'color'];

    /** The most an SVG may have; a larger file is not an SVG for the site (and is not even read from an import archive). */
    public const int MAX_BYTES = 2_000_000;

    /** The cleaned SVG, or null when the file is not an SVG. */
    public static function sanitize(string $svg): ?string
    {
        if (strlen($svg) > self::MAX_BYTES || !str_contains($svg, '<svg')) {
            return null;
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // without DTD and external entities (XXE) and without network access
        $ok = $dom->loadXML(preg_replace('/<!DOCTYPE[^>]*>/i', '', $svg) ?? '', LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_use_internal_errors($previous);
        if (!$ok || $dom->documentElement === null || strtolower($dom->documentElement->localName) !== 'svg') {
            return null;
        }
        self::node($dom->documentElement);
        $output = $dom->saveXML($dom->documentElement);

        return $output === false ? null : $output;
    }

    /** @return array{0: int, 1: int} width and height from width/height or viewBox (0 = unknown) */
    public static function dimensions(string $svg): array
    {
        if (preg_match('/<svg[^>]*\bviewBox="[-\d.]+[ ,]+[-\d.]+[ ,]+([\d.]+)[ ,]+([\d.]+)"/i', $svg, $m)) {
            return [(int) round((float) $m[1]), (int) round((float) $m[2])];
        }
        if (preg_match('/<svg[^>]*\bwidth="([\d.]+)(px)?"[^>]*\bheight="([\d.]+)(px)?"/i', $svg, $m)) {
            return [(int) $m[1], (int) $m[3]];
        }

        return [0, 0];
    }

    private static function node(\DOMElement $el): void
    {
        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                if (!in_array(strtolower($child->localName), self::HTML_TAGS, true)) {
                    $el->removeChild($child);
                    continue;
                }
                self::node($child);
            } elseif ($child instanceof \DOMProcessingInstruction || $child instanceof \DOMCdataSection || $child instanceof \DOMComment) {
                // a comment too: "<!--><img onerror=…>-->" is a comment in XML but markup once the SVG is inlined into HTML
                $el->removeChild($child);
            }
        }
        foreach (iterator_to_array($el->attributes) as $attributes) {
            $name = strtolower($attributes->nodeName);
            $value = $attributes->nodeValue ?? '';
            $bad = !in_array($name, self::ATTRIBUTES, true)
                || (in_array($name, ['href', 'xlink:href'], true) && !str_starts_with($value, '#'))
                || preg_match('/javascript:|expression\(|@import|url\((?!\s*[\'"]?#)/i', $value);
            if ($bad) {
                $el->removeAttributeNode($attributes);
            }
        }
    }
}
