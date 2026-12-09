<?php

declare(strict_types=1);

namespace Talea\Core;

use Dom\Element;

/** The address of an old page's image: its widest copy (used by the import and by read_old_page). */
final class ImageSource
{
    /**
     * The address of an image's best copy, absolute: the widest entry of its srcset (a CMS often puts a small rendition in
     * `src` and the full one in `srcset`), else the lazy-loading or plain src; '' when there is none. A srcset entry on
     * another site is taken only when there is no src: the importer fetches the old site's own domain only.
     */
    public static function of(Element $img, string $base): string
    {
        $plain = '';
        foreach (['data-src', 'data-lazy-src', 'src'] as $attribute) {
            $value = trim((string) $img->getAttribute($attribute));
            if ($value !== '' && !str_starts_with($value, 'data:')) {
                $plain = WebImport::absolute($value, $base);
                break;
            }
        }
        $best = '';
        $rank = [-1.0, -1.0];
        foreach (['data-srcset', 'srcset'] as $attribute) {
            foreach (self::srcset((string) $img->getAttribute($attribute)) as [$address, $width, $density]) {
                // widths win over densities; an entry without descriptor is 1x
                if (!str_starts_with($address, 'data:') && [$width, $density] > $rank) {
                    $rank = [$width, $density];
                    $best = $address;
                }
            }
        }
        $best = $best === '' ? '' : WebImport::absolute($best, $base);
        if ($best === '' || ($plain !== '' && ImageDownloader::domainFromUrl($best) !== ImageDownloader::domainFromUrl($plain))) {
            return $plain;
        }

        return $best;
    }

    /**
     * The entries of a srcset as [address, width, density], read as the HTML standard does: an address is a run without
     * whitespace (it may hold commas: `w_100,h_100`), the descriptor follows up to the next comma.
     *
     * @return list<array{string, float, float}>
     */
    private static function srcset(string $value): array
    {
        $entries = [];
        $length = strlen($value);
        $i = 0;
        while ($i < $length) {
            while ($i < $length && (ctype_space($value[$i]) || $value[$i] === ',')) {
                $i++;
            }
            $start = $i;
            while ($i < $length && !ctype_space($value[$i])) {
                $i++;
            }
            $address = substr($value, $start, $i - $start);
            $descriptor = '';
            if (str_ends_with($address, ',')) {
                $address = rtrim($address, ',');
            } else {
                $end = strpos($value, ',', $i);
                $end = $end === false ? $length : $end;
                $descriptor = trim(substr($value, $i, $end - $i));
                $i = $end;
            }
            if ($address === '') {
                continue;
            }
            $number = (float) $descriptor;
            $entries[] = [$address, str_ends_with($descriptor, 'w') ? $number : 0.0, str_ends_with($descriptor, 'x') ? $number : 1.0];
        }

        return $entries;
    }
}
