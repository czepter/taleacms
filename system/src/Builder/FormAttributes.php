<?php

declare(strict_types=1);

namespace Talea\Builder;

/** Small pieces of markup that a form field puts into its input (Builder\Elements\Form), kept out of that file to stay under its size limit. */
final class FormAttributes
{
    /**
     * Autocomplete of a text field by its label (WCAG 1.3.5): name and company. The field type stays "text",
     * so that forms built earlier keep working.
     */
    public static function autocomplete(string $labelText): string
    {
        return match (true) {
            (bool) preg_match('/^(vaše |celé |your |full )?(jméno|name)\b/iu', trim($labelText)) => '" autocomplete="name', // check-english: allow
            (bool) preg_match('/^(firma|společnost|název firmy|company|organi[sz]ation)\b/iu', trim($labelText)) => '" autocomplete="organization', // check-english: allow
            default => '',
        };
    }

    /** A number for an attribute: 10 not 10.0. */
    public static function number(float $n): string
    {
        return $n == floor($n) && abs($n) < 1e12 ? (string) (int) $n : (string) $n;
    }

    /** The price of an option for the estimate script; nothing without one. */
    public static function priceData(float $price): string
    {
        return $price != 0.0 ? ' data-price="' . $price . '"' : '';
    }
}
