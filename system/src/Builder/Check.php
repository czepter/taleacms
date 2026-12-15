<?php

declare(strict_types=1);

namespace Talea\Builder;

/**
 * Pre-publish check of a build for Claude (MCP) – the same rules as in the builder (image/builder/panels.js, check()):
 * buttons without a link, images without a file or description and, for pages, the heading outline. Text contrast is
 * missing here: it needs the rendered page, and the builder checks it in the browser.
 */
final class Check
{
    public const int MAX = 12;

    /**
     * @param array<string, mixed> $build sanitized build
     * @param bool $headings check the heading outline (a page should have one h1 and not skip levels)
     * @param int $max at most this many findings (the site audit wants them all)
     * @param array<int, array<string, mixed>> $components published builds of the components by id (Components::builds), for their headings
     * @param bool $item the build is shown for an item: the template of a collection's items or a component (its {{fields}} have values)
     * @param list<string>|null $itemKeys the keys that item has (Collections::knownKeys() for a collection, itemKeys() for a component): a "filled" display condition naming another key is reported; null = not known
     * @param string|null $siteEmail the site's e-mail: forms whose notification does not arrive are reported first (formRecipients); null = not checked
     * @return list<array{id: ?string, message: string}>
     */
    public static function builds(array $build, bool $headings, int $max = self::MAX, array $components = [], bool $item = false, ?array $itemKeys = null, ?string $siteEmail = null): array
    {
        $findings = $siteEmail === null ? [] : self::formRecipients($build, $siteEmail);
        $tags = static fn (mixed $x): bool => is_string($x) && str_contains($x, '{{');
        $walk = static function (array $children, bool $item, ?array $keys) use (&$walk, &$findings, $tags): void {
            foreach ($children as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $o = is_array($p['content'] ?? null) ? $p['content'] : [];
                $id = isset($p['id']) ? (string) $p['id'] : null;
                $type = $p['type'] ?? '';
                if ($type === 'collection_list' && ($o['filter_field'] ?? '') !== '' && $tags($o['filter_value'] ?? null) && !$item) {
                    // a {{field}} as the filter value reads the item the page shows (related content): without an item the filter is ignored
                    $findings[] = ['id' => $id, 'message' => t('The list is filtered by a value from an item, but there is no item here (only an item page, another list or a component has one) – nothing fills the filter and every item shows.')];
                }
                if (is_array($p['conditions']['filled'] ?? null) && $p['conditions']['filled'] !== []) {
                    // "filled" reads the item around the element (Renderer::anyFilled): without one nothing is ever filled and the element never shows
                    if (!$item) {
                        $findings[] = ['id' => $id, 'message' => t('The display condition “filled” needs an item (a collection item template, a Collection list or a component) – there is none here, so this element never appears.')];
                    } elseif ($keys !== null && ($unknown = array_values(array_filter($p['conditions']['filled'], static fn (mixed $f): bool => !self::knownKey((string) $f, $keys)))) !== []) {
                        $findings[] = ['id' => $id, 'message' => t('The display condition “filled” names %s, which this item does not have – check the spelling.', implode(', ', array_map(static fn (mixed $f): string => '“' . $f . '”', $unknown)))];
                    }
                }
                if ($type === 'button' && in_array($o['link'] ?? '', ['', '#'], true)) {
                    $findings[] = ['id' => $id, 'message' => t('The button “%s” leads nowhere – add a link.', self::text($o['text'] ?? ''))];
                }
                if ($type === 'image' && ($o['src'] ?? '') === '') {
                    $findings[] = ['id' => $id, 'message' => t('No image selected – it will not appear on the site.')];
                } elseif ($type === 'image' && !empty($o['decorative'])) {
                    // a decorative image needs no description, but a link needs a name and the image is hidden from screen readers
                    if (($o['link'] ?? '') !== '') {
                        $findings[] = ['id' => $id, 'message' => t('A decorative image cannot be a link: a link needs a name. Describe the image or take the link away.')];
                    }
                } elseif ($type === 'image' && ($o['alt'] ?? '') === '' && !$tags($o['src'])) {
                    $findings[] = ['id' => $id, 'message' => t('The image has no description for blind visitors (alt).')];
                }
                if ($type === 'gallery' && empty($o['decorative'])) {
                    $photos = array_filter(is_array($o['photos'] ?? null) ? $o['photos'] : [], static fn (mixed $f): bool => is_array($f) && ($f['src'] ?? '') !== '');
                    if (($o['label'] ?? '') === '' && ($photos !== [] || ($o['folder'] ?? '') !== '')) {
                        $findings[] = ['id' => $id, 'message' => t('The gallery has no name for screen readers.')];
                    }
                    if (array_filter($photos, static fn (array $f): bool => ($f['alt'] ?? '') === '' && !$tags($f['src'])) !== []) {
                        $findings[] = ['id' => $id, 'message' => t('The gallery has photos without a description for blind visitors (alt).')];
                    }
                }
                if ($type === 'structured_data') {
                    // typed schema.org data (HF-11): a node without its required properties earns no rich result
                    [$node] = StructuredData::sanitize($o['data'] ?? null);
                    if ($node === null) {
                        $findings[] = ['id' => $id, 'message' => t('The structured data has no valid type – choose one or remove the element.')];
                    } elseif (($missing = StructuredData::missing($node)['required']) !== []) {
                        $findings[] = ['id' => $id, 'message' => t('The structured data “%s” is missing required properties: %s.', $node['type'], implode(', ', $missing))];
                    }
                }
                if ($type === 'form') {
                    // a file field promises 10 MB; a server that takes less loses the visitor's whole request (Core\FormUploads)
                    if (\Talea\Core\FormUploads::hasFileField($o) && ($problem = \Talea\Core\FormUploads::problem()) !== null) {
                        $findings[] = ['id' => $id, 'message' => $problem];
                    }
                    // a rule kept with broken: true (FormLogic::sanitize) does nothing on the site until it is fixed
                    $broken = array_filter(is_array($o['logic']['rules'] ?? null) ? $o['logic']['rules'] : [], static fn (mixed $r): bool => is_array($r) && !empty($r['broken']));
                    if ($broken !== []) {
                        $names = array_map(static fn (mixed $r, int|string $n): string => trim((string) ($r['label'] ?? '')) !== '' ? '“' . mb_substr(trim((string) $r['label']), 0, 40) . '”' : '#' . ((int) $n + 1), $broken, array_keys($broken));
                        $findings[] = ['id' => $id, 'message' => t('The form “%s” has rules that do nothing until you fix them in the form logic: %s.', self::text($o['name'] ?? ''), implode(', ', $names))];
                    }
                }
                if (is_array($p['children'] ?? null)) {
                    // inside a list the item is the list's own (another collection: its keys are not known here)
                    $inList = $type === 'collection_list';
                    $walk($p['children'], $item || $inList, $inList ? null : $keys);
                }
            }
        };
        $walk(is_array($build['children'] ?? null) ? $build['children'] : [], $item, $item ? $itemKeys : null);
        if ($headings) {
            $outline = self::outline($build, $components);
            $h1 = array_values(array_filter($outline, static fn (array $n): bool => $n[1] === 1));
            if ($h1 === []) {
                $findings[] = ['id' => $outline[0][0] ?? null, 'message' => t('The page has no main heading (h1) – search engines and screen readers use it to tell what the page is about.')];
            }
            if (count($h1) > 1) {
                $findings[] = ['id' => $h1[1][0], 'message' => t('The page has more than one main heading (h1) – keep just one.')];
            }
            foreach ($outline as $i => $n) {
                if ($i > 0 && $n[1] > $outline[$i - 1][1] + 1) {
                    $findings[] = ['id' => $n[0], 'message' => t('The heading “%s” skips a level (h%d → h%d).', mb_substr($n[2], 0, 40), $outline[$i - 1][1], $n[1])];
                }
            }
        }

        return array_slice($findings, 0, $max);
    }

    /**
     * Display conditions on the value of a choice field ("equals", "not_equals") that cannot do what they say: no item around the
     * element, a field that is no choice field of the item, a value that is not one of its options. Nothing is dropped from the build:
     * the element never appears for the first two (Renderer::meetsConditions), and an unknown option never matches ("equals" hides the
     * element, "not_equals" shows it where it was meant to hide). Paths are those of Build::sanitize (children[0].children[2]).
     *
     * @param array<string, mixed> $build sanitized build
     * @param list<array<string, mixed>>|null $fields the fields of the item around the build (collection fields or component properties): null = there is no item, [] = an item without choice fields (a news item wrapper)
     * @param callable(): array<string, list<array<string, mixed>>> $collections slug => fields of every collection; called at most once, and only when the build has such a condition
     * @return list<array{id: ?string, path: string, message: string}>
     */
    public static function choiceConditions(array $build, ?array $fields, callable $collections): array
    {
        $findings = [];
        $all = null;
        $quote = static fn (array $names): string => implode(', ', array_map(static fn (mixed $n): string => '“' . $n . '”', $names));
        // whether an element (and, with $deep, anything below it) has a condition on a field's value
        $has = static function (array $elements, bool $deep) use (&$has): bool {
            foreach ($elements as $p) {
                if (is_array($p) && (!empty($p['conditions']['equals']) || !empty($p['conditions']['not_equals']) || $deep && is_array($p['children'] ?? null) && $has($p['children'], true))) {
                    return true;
                }
            }

            return false;
        };
        $walk = static function (array $children, string $path, ?array $fields) use (&$walk, &$findings, &$all, $collections, $quote, $has): void {
            foreach (array_values($children) as $i => $p) {
                if (!is_array($p)) {
                    continue;
                }
                $at = $path . '[' . $i . ']';
                $id = isset($p['id']) ? (string) $p['id'] : null;
                if ($has([$p], false)) {
                    $missing = [];
                    foreach (['equals', 'not_equals'] as $operator) {
                        foreach (is_array($p['conditions'][$operator] ?? null) ? $p['conditions'][$operator] : [] as $key => $values) {
                            $field = null;
                            foreach ($fields ?? [] as $f) {
                                if (is_array($f) && ($f['key'] ?? null) === $key) {
                                    $field = $f;
                                    break;
                                }
                            }
                            if ($fields !== null && ($field === null || ($field['type'] ?? '') !== 'radio')) {
                                $missing[$key] = true;
                            } elseif ($field !== null && ($unknown = array_values(array_diff((array) $values, (array) ($field['options'] ?? [])))) !== []) {
                                $findings[] = ['id' => $id, 'path' => $at . '.conditions', 'message' => t('The display condition looks for %s in the field “%s”, which is not one of its options. Options: %s.', $quote($unknown), self::fieldName((string) $key, (string) ($field['label'] ?? '')), $quote((array) ($field['options'] ?? [])))];
                            }
                        }
                    }
                    if ($fields === null) {
                        $findings[] = ['id' => $id, 'path' => $at . '.conditions', 'message' => t('The display condition on a field’s value needs an item (a collection item template, a Collection list or a component) – there is none here, so this element never appears.')];
                    } elseif ($missing !== []) {
                        $findings[] = ['id' => $id, 'path' => $at . '.conditions', 'message' => t('The display condition on a field’s value names %s, which is not a choice field of this item – this element never appears.', $quote(array_keys($missing)))];
                    }
                }
                if (is_array($p['children'] ?? null) && $has($p['children'], true)) {
                    $inside = $fields;
                    if (($p['type'] ?? '') === 'collection_list') {
                        // inside a list the item is one of its collection's (the list's own condition above reads the item around it)
                        $slug = (string) ($p['content']['collection'] ?? '');
                        $all ??= $collections();
                        if ($slug === '' || !isset($all[$slug])) {
                            continue;
                        }
                        $inside = $all[$slug];
                    }
                    $walk($p['children'], $at . '.children', $inside);
                }
            }
        };
        $walk(is_array($build['children'] ?? null) ? $build['children'] : [], 'children', $fields);

        return $findings;
    }

    /** A field as the person knows it: "Label (key)", the key alone when both are the same or there is no label. */
    private static function fieldName(string $key, string $label): string
    {
        return $label === '' || $label === $key ? $key : $label . ' (' . $key . ')';
    }

    /** slug => fields of every collection (for choiceConditions). @return array<string, list<array<string, mixed>>> */
    public static function collectionFields(\Talea\Core\Db $db): array
    {
        return array_column(Collections::all($db), 'fields', 'slug');
    }

    /**
     * The wrapper of a news item (NewsWrapper): the page of a news item has its title as the only main heading. With the news
     * item's header the wrapper must not print another one, without it the wrapper has to print the title. The same in panels.js.
     *
     * @param array<string, mixed> $build sanitized build
     * @return list<array{id: ?string, message: string}>
     */
    public static function newsWrapper(array $build): array
    {
        [$headings, $titles, $component, $contentId] = [[], 0, false, null];
        foreach (NewsWrapper::elements($build['children'] ?? []) as $p) {
            $type = $p['type'] ?? '';
            $id = isset($p['id']) ? (string) $p['id'] : null;
            $content = implode("\n", array_filter(is_array($p['content'] ?? null) ? $p['content'] : [], is_string(...)));
            if ($type === Elements\PageContent::TYPE) {
                $contentId ??= $id;
            } elseif ($type === Elements\Component::TYPE) {
                // what the component does with the title is not known here – no false alarm
                $component = $component || str_contains((string) json_encode($p['content'] ?? []), '{{title}}');
            } elseif ($type === Elements\Heading::TYPE ? ($p['tag'] ?? '') === 'h1' : preg_match('/<h1\b/i', $content) === 1) {
                $headings[] = $id;
                $titles += str_contains($content, '{{title}}') ? 1 : 0;
            }
        }
        if (!NewsWrapper::withoutHeader($build)) {
            return $headings === [] ? [] : [['id' => $headings[0], 'message' => t('The news item prints its title as the main heading (h1), so the page has two. Turn on “Leave out the news item’s title” in the Page content element, or give this heading another level.')]];
        }
        if ($titles === 0 && !$component) {
            return [['id' => $contentId, 'message' => t('The news item’s own title is left out, but no main heading (h1) of the wrapper holds {{title}} – the page has no title. Add a Heading h1 with {{title}}.')]];
        }

        return count($headings) > 1 ? [['id' => $headings[1], 'message' => t('The page has more than one main heading (h1) – keep just one.')]] : [];
    }

    /**
     * Forms whose notification would not reach the people it names: the parts of the recipients and the hidden copy that are no e-mail
     * address (Front\Forms skips them), and a form with no usable recipient on a site without its e-mail: what it sends is only stored.
     *
     * @param array<string, mixed> $build sanitized build
     * @return list<array{id: ?string, message: string}>
     */
    public static function formRecipients(array $build, string $siteEmail): array
    {
        $findings = [];
        $walk = static function (array $children) use (&$walk, &$findings, $siteEmail): void {
            foreach ($children as $p) {
                if (!is_array($p)) {
                    continue;
                }
                if (($p['type'] ?? '') === Elements\Form::TYPE) {
                    $o = is_array($p['content'] ?? null) ? $p['content'] : [];
                    $id = isset($p['id']) ? (string) $p['id'] : null;
                    [$visible, $hidden] = array_map(static fn (string $key): string => is_string($o[$key] ?? null) ? $o[$key] : '', ['recipient', 'bcc']);
                    $invalid = \Talea\Front\Forms::invalidRecipients($visible . ' ' . $hidden);
                    if ($invalid !== []) {
                        $findings[] = ['id' => $id, 'message' => t('The form sends no notification to %s – not a valid e-mail address. Correct Notification e-mails or Hidden copy (Bcc).', implode(', ', $invalid))];
                    }
                    if (\Talea\Front\Forms::recipients($visible, $hidden, $siteEmail)[0] === []) {
                        $findings[] = ['id' => $id, 'message' => t('Nobody gets an e-mail about what the form sends: it has no valid notification e-mail and the site has no e-mail. Fill in Notification e-mails, or the site e-mail in Settings → General.')];
                    }
                }
                if (is_array($p['children'] ?? null)) {
                    $walk($p['children']);
                }
            }
        };
        $walk(is_array($build['children'] ?? null) ? $build['children'] : []);

        return $findings;
    }

    /**
     * The keys an item's {{tags}} and "filled" conditions can name: its field keys and, for a collection, the built-in values.
     * For a collection Collections::knownKeys() is the full list (it adds what Talea computes for events, notice boards and document libraries).
     *
     * @param list<mixed> $fields the collection's fields (arrays) or the component's properties
     * @return list<string>
     */
    public static function itemKeys(array $fields, bool $builtin): array
    {
        return [...($builtin ? ['name', 'url', 'date', 'seo'] : []), ...array_values(array_filter(array_map(static fn (mixed $f): string => is_array($f) ? (string) ($f['key'] ?? '') : '', $fields), static fn (string $k): bool => $k !== ''))];
    }

    /** A key of the item, or one the item derives from a field (Collections::values: {{photos_count}}, {{price_raw}}, {{start_iso}} …). */
    private static function knownKey(string $key, array $keys): bool
    {
        return in_array($key, $keys, true) || (preg_match('/^(.+)_(?:url|seo|iso|name|raw|line|count)$/', $key, $m) === 1 && in_array($m[1], $keys, true));
    }

    /**
     * Headings of a build in page order as [element id, level, text]. A component use adds the headings of its component under
     * its own id (a hero component usually carries the page's h1); a heading with the p tag (big number, label) is not in the outline,
     * nor is one that is blank (the site prints nothing for it): inside a component use the use's values are filled in first.
     *
     * @param array<int, array<string, mixed>> $components published builds of the components by id, with their "properties" (Components::builds)
     * @param list<int> $nesting components already being walked (a component inside itself)
     * @param array<string, array{0: string, 1: string}>|null $values the values of the component use being walked (Components::values)
     * @return list<array{0: ?string, 1: int, 2: string}>
     */
    public static function outline(array $build, array $components, ?string $use = null, array $nesting = [], ?array $values = null): array
    {
        $outline = [];
        $walk = static function (array $children) use (&$walk, &$outline, $components, $use, $nesting, $values): void {
            foreach ($children as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $id = $use ?? (isset($p['id']) ? (string) $p['id'] : null);
                $type = $p['type'] ?? '';
                if ($type === 'heading' && preg_match('/^h([1-6])$/', (string) ($p['tag'] ?? 'h2'), $m)) {
                    $text = (string) ($p['content']['text'] ?? '');
                    $text = $values === null ? $text : Collections::fill($text, 'inline_text', $values);
                    if (!Elements\Heading::isBlank(['content' => ['text' => $text]])) {
                        $outline[] = [$id, (int) $m[1], self::text($text)];
                    }
                }
                $c = $type === 'component' ? (int) ($p['content']['component'] ?? 0) : 0;
                if (isset($components[$c]) && !in_array($c, $nesting, true) && count($nesting) < Components::MAX_NESTING) {
                    // the use's own values may name the values of the component around it ({{title}}): fill them first, as rendering does
                    $given = is_array($p['content']['values'] ?? null) ? $p['content']['values'] : [];
                    if ($values !== null) {
                        $given = array_map(static fn (mixed $v): mixed => is_string($v) ? Collections::fill($v, 'html', $values) : $v, $given);
                    }
                    $inner = is_array($components[$c]['properties'] ?? null) ? Components::values($components[$c], $given) : null;
                    array_push($outline, ...self::outline($components[$c], $components, $id, [...$nesting, $c], $inner));
                }
                if (is_array($p['children'] ?? null)) {
                    $walk($p['children']);
                }
            }
        };
        $walk(is_array($build['children'] ?? null) ? $build['children'] : []);

        return $outline;
    }

    private static function text(mixed $html): string
    {
        return trim(html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5));
    }
}
