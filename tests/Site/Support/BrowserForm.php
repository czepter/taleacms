<?php

declare(strict_types=1);

namespace Talea\Tests\Site\Support;

/**
 * What a browser posts for a form of a page: every enabled control with its value as the page printed it (checked boxes and radio
 * buttons, the selected option or the first one, text areas, hidden fields), no submit buttons. A test that must prove "a person who
 * only changed one field sends exactly this" reads the form from the page and overrides the fields the person touched, instead of
 * guessing which fields the form sends. The content of <noscript> counts only for a browser without JavaScript.
 */
final class BrowserForm
{
    /**
     * @param string               $html       a page
     * @param string               $action     a part of the form's action attribute that picks the form (the first form that contains it)
     * @param array<string, mixed> $overrides  fields the person changed
     * @param bool                 $javascript false = a browser without scripting (the content of <noscript> is part of the page)
     * @return array<string, string>
     */
    public static function fields(string $html, string $action, array $overrides = [], bool $javascript = true): array
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($document);
        $forms = $xpath->query('//form[contains(@action, ' . self::literal($action) . ')]');
        if ($forms === false || $forms->length === 0) {
            throw new \LogicException("No form with an action containing $action.");
        }
        $form = $forms->item(0);
        $fields = [];
        foreach ($xpath->query('.//input | .//select | .//textarea', $form) ?: [] as $control) {
            /** @var \DOMElement $control */
            if ($javascript && self::insideNoscript($control)) {
                continue;
            }
            $name = $control->getAttribute('name');
            if ($name === '' || $control->hasAttribute('disabled')) {
                continue;
            }
            $type = strtolower($control->getAttribute('type'));
            if ($control->tagName === 'input') {
                if (in_array($type, ['submit', 'button', 'image', 'reset', 'file'], true)) {
                    continue;
                }
                if (in_array($type, ['checkbox', 'radio'], true)) {
                    if ($control->hasAttribute('checked')) {
                        $fields[$name] = $control->hasAttribute('value') ? $control->getAttribute('value') : 'on';
                    }
                    continue;
                }
                $fields[$name] = $control->getAttribute('value');
            } elseif ($control->tagName === 'textarea') {
                $fields[$name] = $control->textContent;
            } else {
                $value = null;
                foreach ($xpath->query('.//option', $control) ?: [] as $option) {
                    /** @var \DOMElement $option */
                    $value ??= $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent;
                    if ($option->hasAttribute('selected')) {
                        $value = $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent;
                        break;
                    }
                }
                if ($value !== null) {
                    $fields[$name] = $value;
                }
            }
        }

        return array_map('strval', $overrides + $fields);
    }

    /** The action the form posts to (a part of it picks the form, as in fields()). */
    public static function action(string $html, string $action): string
    {
        $document = new \DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $forms = (new \DOMXPath($document))->query('//form[contains(@action, ' . self::literal($action) . ')]');

        return $forms !== false && $forms->length > 0 ? (string) $forms->item(0)?->getAttribute('action') : throw new \LogicException("No form with an action containing $action.");
    }

    private static function insideNoscript(\DOMNode $node): bool
    {
        for ($parent = $node->parentNode; $parent !== null; $parent = $parent->parentNode) {
            if ($parent->nodeName === 'noscript') {
                return true;
            }
        }

        return false;
    }

    private static function literal(string $text): string
    {
        return "'" . str_replace("'", '', $text) . "'";
    }
}
