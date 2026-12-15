<?php

declare(strict_types=1);

namespace Talea\Core;

/** Title templates of the "Search engines" section: "%title% %sep% %sitename%" becomes the text of <title>. */
final class SeoTitle
{
    public const array VARIABLES = ['title', 'sep', 'sitename', 'tagline', 'category', 'page', 'year', 'excerpt'];

    /** @param array<string, string> $vars */
    public static function render(string $template, array $vars, bool $capitalize = false): string
    {
        // capital letters apply to the title only: the site name and the tagline keep the case their owner wrote
        $text = (string) preg_replace_callback('/%([a-z]+)%/', static fn (array $m): string => in_array($m[1], self::VARIABLES, true)
            ? ($capitalize && $m[1] === 'title' ? mb_convert_case(trim((string) ($vars['title'] ?? '')), MB_CASE_TITLE) : trim((string) ($vars[$m[1]] ?? ''))) : '', $template);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $sep = trim((string) ($vars['sep'] ?? ''));
        if ($sep !== '') {
            // separators doubled because the text between them is empty, and those left at the start or end
            $q = preg_quote($sep, '/');
            $text = (string) preg_replace('/(?:' . $q . ' )+(?=' . $q . ')/u', '', $text);
            $text = trim((string) preg_replace(['/^(?:' . $q . ' ?)+/u', '/(?: ?' . $q . ')+$/u'], '', $text));
        }
        $text = mb_substr($text, 0, 200);

        return $text !== '' ? $text : (string) ($vars['title'] ?? '');
    }

    /**
     * The text of <title>. A page of kind 'other' (no template) shows its title with the site name added after " – " unless it is in
     * it; every other kind uses its template (setting seo_title_<kind>) – a row's own SEO title too: it takes the place of the title
     * in the template, as written (no variables, no capital letters added), and stays alone when it already names the site; with a
     * template that has no %title% (the home page's) it is followed by the separator and the site name. Never empty: the site name is the fallback.
     *
     * @param array<string, string> $vars extra template variables of the page (category, excerpt, page)
     */
    public static function compose(Settings $s, string $kind, string $title, bool $ownTitle, array $vars = []): string
    {
        $siteName = $s->get('site_name');
        if ($kind === 'other') {
            $text = $title === '' ? $siteName : (str_contains(mb_strtolower($title), mb_strtolower($siteName)) ? $title : $title . ' – ' . $siteName);
        } elseif ($ownTitle && $title !== '' && $siteName !== '' && str_contains(mb_strtolower($title), mb_strtolower($siteName))) {
            $text = $title;
        } elseif ($ownTitle && $title !== '' && !str_contains($s->get('seo_title_' . $kind), '%title%')) {
            // a template that has no place for the title (the home page's) cannot show an own one: it is followed by the site name and the separator
            $text = $siteName === '' ? $title : $title . ' ' . (trim($s->get('seo_separator')) ?: '–') . ' ' . $siteName;
        } else {
            $tagline = trim((string) preg_replace('/\s+/u', ' ', $s->get('site_description')));
            $text = self::render($s->get('seo_title_' . $kind), $vars + ['title' => $title, 'sep' => $s->get('seo_separator'), 'sitename' => $siteName, 'tagline' => $tagline, 'year' => date('Y')], !$ownTitle && $s->bool('seo_capitalize'));
        }

        return $text !== '' ? $text : $siteName;
    }

    /** How many characters the template of $kind adds around an own SEO title (the length meter counts the whole title; 0 when the title names the site itself). */
    public static function extra(Settings $s, string $kind): int
    {
        // a private-use character stands for the title: it is never in a site name
        return mb_strlen(self::compose($s, $kind, "\u{E000}", true)) - 1;
    }
}
