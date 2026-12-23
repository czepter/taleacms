<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Builder\Publisher;

/**
 * Self-healing internal links (2.14): when an address of the site changes (a page, news item or category gets a new
 * slug, an address is redirected by hand or by the 404 repair), the links that pointed to the old address are rewritten
 * to the new one – in published builds and drafts of pages, collections, item templates, site parts, components and
 * pop-ups, in saved sections, in page and news texts, in collection items and in menus. Visitors and search engines
 * never meet the redirect, and the redirect table does not have to stay forever.
 *
 * Rewriting is limited to links that are certainly the site's own address: a path ("/old", "/en/old", "/old#part",
 * "/old?x=1", "/old/") or the site's own absolute URL from Settings. A link to another site with the same path, a longer
 * path ("/old-pricing") or a subpage ("/old/child" – it gets its own redirect and is healed by it) is left alone.
 * Revision history is not rewritten: it is what the content was. Every healing is written to the change log.
 */
final class LinkHealing
{
    /**
     * Where links can be: table => [key columns, [column => json|html]].
     *
     * @var array<string, array{list<string>, array<string, string>}>
     */
    private const array PLACES = [
        'pages' => [['page_id'], ['build' => 'json', 'build_draft' => 'json', 'text' => 'html']],
        'news' => [['news_id'], ['intro' => 'html', 'text' => 'html']],
        'collections' => [['collection_id'], ['build' => 'json', 'build_draft' => 'json']],
        'collection_templates' => [['collection_id', 'language'], ['build' => 'json', 'build_draft' => 'json']],
        'collection_items' => [['item_id'], ['data' => 'json']],
        'site_parts' => [['type', 'language', 'variant'], ['build' => 'json', 'build_draft' => 'json']],
        'components' => [['component_id'], ['build' => 'json', 'build_draft' => 'json']],
        'popups' => [['popup_id'], ['build' => 'json', 'build_draft' => 'json']],
        'sections' => [['section_id'], ['element' => 'json']],
        'menus' => [['location', 'language'], ['items' => 'json']],
    ];

    /**
     * Where builds are (healed or not), for a change of what an element names: table => [key columns, build columns, language column].
     *
     * @var array<string, array{list<string>, list<string>, ?string}>
     */
    private const array BUILDS = [
        'pages' => [['page_id'], ['build', 'build_draft'], 'language'],
        'collections' => [['collection_id'], ['build', 'build_draft'], null],
        'collection_templates' => [['collection_id', 'language'], ['build', 'build_draft'], 'language'],
        'site_parts' => [['type', 'language', 'variant'], ['build', 'build_draft'], 'language'],
        'components' => [['component_id'], ['build', 'build_draft'], null],
        'popups' => [['popup_id'], ['build', 'build_draft'], null],
        'forms' => [['form_id'], ['build', 'build_draft'], null],
        'sections' => [['section_id'], ['element'], null],
        'page_templates' => [['page_template_id'], ['build'], null],
    ];

    /**
     * Passes every element (a node with type and content) of the stored builds that mention $word through $change(node,
     * language of the build; '' where the table has none). Only rows with a changed element are written.
     *
     * @param \Closure(array<string, mixed>, string): array<string, mixed> $change
     */
    public static function inBuilds(Db $db, string $word, \Closure $change): void
    {
        $like = '%' . addcslashes($word, '%_\\') . '%';
        foreach (self::BUILDS as $table => [$keys, $columns, $languageColumn]) {
            $where = implode(' OR ', array_map(fn (string $c): string => $c . ' LIKE ?', $columns));
            $own = $table === 'components' ? ' AND site_id = ' . Sites::currentId($db) : '';
            $read = array_unique(array_merge($keys, $columns, $languageColumn === null ? [] : [$languageColumn]));
            foreach ($db->all('SELECT ' . implode(', ', $read) . ' FROM {' . $table . '} WHERE (' . $where . ')' . $own, array_fill(0, count($columns), $like)) as $row) {
                $language = $languageColumn === null ? '' : (string) $row[$languageColumn];
                $walk = function (mixed $value) use (&$walk, $change, $language): mixed {
                    if (!is_array($value)) {
                        return $value;
                    }
                    if (is_string($value['type'] ?? null) && is_array($value['content'] ?? null)) {
                        $value = $change($value, $language);
                    }

                    return array_map($walk, $value);
                };
                $update = [];
                foreach ($columns as $column) {
                    $data = json_decode((string) $row[$column], true);
                    if (is_array($data) && ($changed = $walk($data)) !== $data) {
                        $update[$column] = (string) json_encode($changed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                }
                if ($update !== []) {
                    $db->update($table, $update, array_intersect_key($row, array_flip($keys)));
                }
            }
        }
    }

    /**
     * Rewrites links from $old to $new everywhere; returns how many stored values changed. $new may be a path or an
     * absolute URL (a redirect to another site); an absolute target is written as it is.
     */
    public static function heal(Db $db, string $old, string $new): int
    {
        $old = trim($old, '/ ');
        $new = trim($new);
        if ($old === '' || $new === '' || trim($new, '/') === $old || str_contains($old, '?')) {
            return 0;
        }
        $origin = rtrim((string) ($db->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''), '/');
        // /en/old may be another page than /old: a link with a language prefix is healed only by a redirect that names
        // that version (en/old), never by the default version's one
        // only the last segment is searched for: JSON may hold the slashes of a path escaped
        $changed = self::replace($db, basename($old), fn (string $url): ?string => self::rewrite($url, $old, $new, $origin));
        if ($changed > 0) {
            Events::record($db, 'links.healed', 'info', t('Links to /%s now lead to %s (%d places).', $old, $new, $changed), ['from' => $old, 'to' => $new, 'count' => $changed]);
        }

        return $changed;
    }

    /**
     * Every link in every place through $rewrite (the new address, or null to leave it), in the values that mention $word;
     * returns how many stored rows changed.
     *
     * @param \Closure(string): ?string $rewrite
     */
    public static function replace(Db $db, string $word, \Closure $rewrite): int
    {
        $like = '%' . addcslashes($word, '%_\\') . '%';
        $changed = 0;
        foreach (self::PLACES as $table => [$keys, $columns]) {
            $where = implode(' OR ', array_map(fn (string $c): string => $c . ' LIKE ?', array_keys($columns)));
            // components are shared by the sites of an owner: only this site's own are rewritten (a shared one may link another site's addresses)
            $own = $table === 'components' ? ' AND site_id = ' . Sites::currentId($db) : '';
            $read = $table === 'pages' ? ['public_id', 'title'] : []; // for the text version and the untouched draft below
            $rows = $db->all('SELECT ' . implode(', ', array_merge($keys, $read, array_keys($columns))) . ' FROM {' . $table . '} WHERE (' . $where . ')' . $own, array_fill(0, count($columns), $like));
            foreach ($rows as $row) {
                $update = [];
                foreach ($columns as $column => $kind) {
                    $value = $row[$column];
                    if (!is_string($value) || $value === '') {
                        continue;
                    }
                    $healed = $kind === 'json' ? self::inJson($value, $word, $rewrite) : self::inHtml($value, $word, $rewrite);
                    if ($healed !== $value) {
                        $update[$column] = $healed;
                    }
                }
                if ($table === 'pages' && $update !== []) {
                    if (isset($update['text'])) {
                        Publisher::textVersion($db, (int) $row['page_id'], 0, (string) $row['title'], (string) $row['text']);
                    }
                    if (Publisher::untouched($row)) { // healing is no edit: the draft stays one that follows the text
                        $update['build_draft'] = Publisher::openedDraft($update + $row);
                    }
                }
                if ($update !== []) {
                    $db->update($table, $update, array_intersect_key($row, array_flip($keys)));
                    $changed++;
                }
            }
        }

        return $changed;
    }

    /**
     * One link: the new address when it is the old one of this site, otherwise null. Keeps the form of the link –
     * a trailing slash, a #part and a ?query stay, an absolute own URL stays absolute.
     */
    public static function rewrite(string $url, string $old, string $new, string $origin = ''): ?string
    {
        $host = '';
        if ($origin !== '' && (str_starts_with($url, $origin . '/') || $url === $origin)) {
            $host = $origin;
            $url = substr($url, strlen($origin));
        }
        $pattern = '#^/' . preg_quote($old, '#') . '(/?)([?\#].*)?$#s';
        if (!str_starts_with($url, '/') || preg_match($pattern, $url, $m) !== 1) {
            return null;
        }
        $rest = ($m[1] ?? '') . ($m[2] ?? '');
        if (preg_match('#^https?://#i', $new) === 1) {
            return rtrim($new, '/') . (($m[2] ?? '') !== '' ? $m[2] : '');
        }
        $target = trim($new, '/');

        return $host . '/' . $target . ($target === '' ? ltrim($rest, '/') : $rest);
    }

    /** Links in HTML: href attributes only (an image source is a file, not an address that moves). */
    public static function html(string $html, string $old, string $new, string $origin = ''): string
    {
        return self::inHtml($html, $old, fn (string $url): ?string => self::rewrite($url, $old, $new, $origin));
    }

    /** @param \Closure(string): ?string $rewrite */
    private static function inHtml(string $html, string $word, \Closure $rewrite): string
    {
        if (!str_contains($html, $word)) {
            return $html;
        }
        $changed = false;
        // on the parsed tree, never over the raw markup: "href='" inside a title or in the text is not an attribute
        $out = Html::transform($html, function (\Dom\HTMLElement $body) use ($rewrite, &$changed): void {
            foreach ($body->querySelectorAll('[href]') as $el) {
                $healed = $rewrite((string) $el->getAttribute('href'));
                if ($healed !== null) {
                    $el->setAttribute('href', $healed);
                    $changed = true;
                }
            }
        });

        return $changed ? $out : $html;
    }

    /**
     * Links in a stored JSON tree (a build, an element, item data, a menu): every string that is a link as a whole is
     * rewritten, every string with HTML has its href attributes rewritten. Keys do not matter, so new elements and
     * fields are covered without a list. Invalid JSON is left as it is.
     */
    public static function json(string $json, string $old, string $new, string $origin = ''): string
    {
        return self::inJson($json, $old, fn (string $url): ?string => self::rewrite($url, $old, $new, $origin));
    }

    /** @param \Closure(string): ?string $rewrite */
    private static function inJson(string $json, string $word, \Closure $rewrite): string
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return $json;
        }
        $changed = false;
        $walk = function (mixed $value) use (&$walk, &$changed, $word, $rewrite): mixed {
            if (is_array($value)) {
                return array_map($walk, $value);
            }
            if (!is_string($value) || !str_contains($value, $word)) {
                return $value;
            }
            $healed = str_contains($value, '<') ? self::inHtml($value, $word, $rewrite) : ($rewrite($value) ?? $value);
            $changed = $changed || $healed !== $value;

            return $healed;
        };
        $healed = $walk($data);

        // unchanged JSON is returned byte for byte, so a value that only differs in escaping is never written back
        return $changed ? (string) json_encode($healed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $json;
    }
}
