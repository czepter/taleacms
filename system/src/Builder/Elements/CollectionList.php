<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Core\Language;
use Talea\Builder\Collections;
use Talea\Builder\Context;
use Talea\Builder\Element;

/**
 * Collection list: the inside of the element is the pattern of one item and repeats for each collection item (references, team, products…).
 * In texts, images and links inside, {{field}} is replaced by the item's value: {{nazev}}, {{url}}, {{datum}} and custom fields.
 */
final class CollectionList extends Element
{
    public const string TYPE = 'collection_list';
    public const string NAME = 'Collection list';
    public const string DESCRIPTION = 'Cards from a collection (testimonials, team, products…) – the inside is the template for one item, {{fields}} fill in automatically.';
    public const string ICON = 'collection';
    public const string GROUP = 'Dynamic';
    public const bool CONTAINER = true;
    public const array HTML_TAGS = ['div', 'ul'];

    public static function properties(): array
    {
        return [
            'collection' => ['type' => 'text', 'label' => 'Collections', 'default' => '', 'max' => 110],
            'count' => ['type' => 'number', 'label' => 'Maximum items', 'default' => 12, 'min' => 1, 'max' => 100],
            'sort' => ['type' => 'choice', 'label' => 'Order', 'default' => 'order', 'options' => ['order' => 'by order in the administration', 'name' => 'by name', 'newest' => 'newest first',
                'field' => 'by field – ascending', 'field_descending' => 'by field – descending']],
            'sort_field' => ['type' => 'text', 'label' => 'Sort field (key, e.g. price)', 'default' => '', 'max' => 31],
            'filter_field' => ['type' => 'text', 'label' => 'Filter by field (key, optional)', 'default' => '', 'max' => 31],
            'filter_value' => ['type' => 'text', 'label' => 'Only items with the value (on an item page also {{field}} – related content)', 'default' => '', 'max' => 200],
            'exclude_current' => ['type' => 'boolean', 'label' => 'Leave out the item being shown (related content on an item page)', 'default' => false],
            'period' => ['type' => 'choice', 'label' => 'By date', 'default' => '', 'options' => Collections::PERIODS],
            'period_start_field' => ['type' => 'text', 'label' => 'Start date field (key, e.g. start)', 'default' => '', 'max' => 31],
            'period_end_field' => ['type' => 'text', 'label' => 'End date field (key, optional)', 'default' => '', 'max' => 31],
            'filters' => ['type' => 'boolean', 'label' => 'Filter buttons for visitors (by the field above)', 'default' => false],
            'pagination' => ['type' => 'boolean', 'label' => 'Paginate (by “Maximum items”)', 'default' => false],
            'empty_text' => ['type' => 'text', 'label' => 'Text when the collection has no items', 'default' => '', 'max' => 300],
        ];
    }

    public static function baseCss(): string
    {
        return '.tl-collection-filters, .tl-collection-pages { display: flex; flex-wrap: wrap; gap: var(--tl-space-xs); margin: 0 0 var(--tl-space-m); padding: 0; list-style: none; }
.tl-collection-pages { justify-content: center; margin: var(--tl-space-l) 0 0; }
.tl-collection-filters a, .tl-collection-pages a { display: block; padding: 0.4em 0.9em; border: 1px solid var(--tl-color-line); border-radius: var(--tl-radius-full); color: inherit; text-decoration: none; }
.tl-collection-filters a:hover, .tl-collection-pages a:hover { border-color: var(--tl-color-primary); }
.tl-collection-filters a[aria-current], .tl-collection-pages a[aria-current] { background: var(--tl-color-primary); border-color: var(--tl-color-primary); color: var(--tl-color-on-primary); }';
    }

    public static function defaultStyle(): array
    {
        return ['base' => ['display' => 'grid', 'columns' => 'auto:18rem', 'gap' => 'l']];
    }

    public static function defaultChildren(): array
    {
        // the class card from the section library (the editor creates it on insert if the site does not have it yet)
        return [['classes' => ['card']] + \Talea\Builder\Build::fresh('container', [], [
            ['tag' => 'h2', 'style' => ['base' => ['font_size' => '1']]] + \Talea\Builder\Build::fresh('heading', ['text' => '{{name}}']),
            \Talea\Builder\Build::fresh('button', ['text' => t('More information'), 'link' => '{{url}}', 'variant' => 'link']),
        ])];
    }

    /** The inside for each item (called by Build when rendering). */
    public static function repeat(array $p, Context $k, callable $inner): string
    {
        $o = $p['content'];
        $collection = $o['collection'] === '' ? null : Collections::bySlug($k->app->db(), (string) $o['collection']);
        if ($collection === null) {
            return $k->editor ? '<p>' . e(t('Choose a collection in the Content panel.')) . '</p>' : '';
        }
        $r = $k->app->request;
        $db = $k->app->db();
        // the visitor's filter and page are in the url under a key by the element id (there can be several lists on a page)
        $filterParam = 'f-' . $p['id'];
        $pageParam = 's-' . $p['id'];
        $filterField = preg_match(Collections::KEY_PATTERN, (string) $o['filter_field']) ? (string) $o['filter_field'] : '';
        $filterValues = $filterField !== '' && $o['filters'] ? Collections::fieldValues($db, (int) $collection['collection_id'], Language::siteColumn(), $filterField) : [];
        // a field linking to another collection (2.10) stores addresses – the buttons show the names of the linked items
        $linkField = array_values(array_filter($collection['fields'], fn (array $f): bool => $f['key'] === $filterField && $f['type'] === 'item'))[0] ?? null;
        $labels = $linkField !== null ? array_map(fn (array $l): string => $l[0], Collections::linked($db, (string) ($linkField['collection'] ?? ''))) : [];
        // a choice field stores English option keys: the buttons say them translated, the address keeps the stored option
        $choiceField = array_values(array_filter($collection['fields'], fn (array $f): bool => $f['key'] === $filterField && $f['type'] === 'radio'))[0] ?? null;
        foreach ($choiceField !== null ? $filterValues : [] as $option) {
            $labels[$option] = t($option);
        }
        $selected = in_array($r->get($filterParam), $filterValues, true) ? $r->get($filterParam) : '';
        // related content: the filter value from the displayed item ({{skupina}} on the item page); elsewhere nothing is filtered
        $custom = $k->item;
        $filterValue = (string) $o['filter_value'];
        if (str_contains($filterValue, '{{')) {
            $filterValue = $custom !== null ? Collections::fill($filterValue, 'text', $custom) : '';
        } elseif ($custom !== null && $choiceField !== null && str_contains((string) ($p['filter_written'] ?? ''), '{{')) {
            // already filled with the shown (translated) text by the renderer: the stored option, when the field has it
            $filterValue = Collections::fillChoice((string) $p['filter_written'], (array) ($choiceField['options'] ?? []), $custom);
        }
        $filter = $filterField === '' ? null : [$filterField, $selected !== '' ? $selected : $filterValue];
        $pageNumber = $o['pagination'] ? max(1, $r->getInt($pageParam, 1)) : 1;
        // the shown item is left out by the query, so that the pages and their number are counted without it
        $exceptId = !empty($o['exclude_current']) && ($custom['url'][0] ?? '') !== '' ? (int) ($custom['_item_id'][0] ?? 0) : 0;
        // by date (2.11): what is upcoming, current or past changes with time, not with an edit – such a page is not cached
        $period = ($o['period'] ?? '') !== '' ? [(string) $o['period'], (string) ($o['period_start_field'] ?? ''), (string) ($o['period_end_field'] ?? '')] : null;
        if ($period !== null) {
            $k->withoutCache = true;
        }
        // related content on an item page, or in the row of another list, whose item leaves the field empty: nothing to relate to
        // – not the whole collection (a component's empty property has no item behind it and stays unfiltered)
        $unfilled = $filterField !== '' && $selected === '' && str_contains((string) ($p['filter_written'] ?? $o['filter_value']), '{{') && $filterValue === '' && $custom !== null && ($k->inLoop === 0 || isset($custom['_item_id']));
        [$items, $total] = $unfilled ? [[], 0]
            : Collections::items($db, (int) $collection['collection_id'], Language::siteColumn(), (int) $o['count'], (string) $o['sort'], $filter, $pageNumber, (string) $o['sort_field'], $period, $exceptId, (bool) $o['pagination']);
        $k->surroundings[$p['id']] = ['before' => self::filters($filterValues, $selected, $filterParam, $k, $labels), 'after' => $o['pagination'] ? self::pagination($total, (int) $o['count'], $pageNumber, $pageParam, $selected !== '' ? [$filterParam => $selected] : [], $k) : ''];
        $courseCounts = null;
        if ($items !== [] && \Talea\Core\Calendar::fields($collection) !== null) {
            $slugs = [];
            foreach ($items as $item) {
                $course = \Talea\Core\Registrations::course($collection, $item);
                if ($course !== null && $course['capacity'] > 0 && ($item['slug'] ?? '') !== '') {
                    $slugs[] = (string) $item['slug'];
                }
            }
            if ($slugs !== []) {
                $courseCounts = \Talea\Core\Registrations::countsMany($db, (int) $collection['collection_id'], $slugs);
            }
        }
        // a document library (2.11) adds {{latest}} – the stable address of the current file – to every card
        $values = array_map(fn (array $item): array => Collections::values($collection, $item, $k->url(...), $db, $courseCounts) + \Talea\Core\Documents::values($k->app, $collection, $item, false), $items);
        if ($values === []) {
            if (!$k->editor) {
                return $o['empty_text'] !== '' ? '<p>' . e($o['empty_text']) . '</p>' : '';
            }
            $values = [Collections::sample($collection)]; // in the editor a sample with the field labels, so that there is something to design
        }
        [$previousItem, $depth] = [$k->item, $k->inLoop];
        $k->inLoop++;
        $html = '';
        foreach ($values as $h) {
            $k->item = $h;
            $html .= $inner();
        }
        [$k->item, $k->inLoop] = [$previousItem, $depth];

        return $html;
    }

    /** Filter buttons (links – they work without JavaScript and can be shared). */
    /** @param array<string, string> $labels value => what the button says (names of linked items) */
    private static function filters(array $values, string $selected, string $parameter, Context $k, array $labels = []): string
    {
        if ($values === []) {
            return '';
        }
        $link = fn (string $value, string $text): string => '<li><a href="' . e($k->path . ($value !== '' ? '?' . http_build_query([$parameter => $value]) : '')) . '"'
            . ($value === $selected ? ' aria-current="true"' : '') . '>' . e($text) . '</a></li>';

        return '<ul class="tl-collection-filters" aria-label="' . e(t('Filter')) . '">' . $link('', t('All')) . implode('', array_map(fn (string $h): string => $link($h, $labels[$h] ?? $h), $values)) . '</ul>';
    }

    /** @param array<string, string> $keep other url parameters (the selected filter) */
    private static function pagination(int $total, int $perPage, int $pageNumber, string $parameter, array $keep, Context $k): string
    {
        $pageCount = (int) ceil($total / max(1, $perPage));
        if ($pageCount < 2) {
            return '';
        }
        $html = '';
        for ($i = 1; $i <= $pageCount; $i++) {
            $query = http_build_query($keep + ($i > 1 ? [$parameter => $i] : []));
            $html .= '<li><a href="' . e($k->path . ($query !== '' ? '?' . $query : '')) . '"' . ($i === $pageNumber ? ' aria-current="page"' : '') . '>' . $i . '</a></li>';
        }

        return '<ul class="tl-collection-pages" aria-label="' . e(t('List pages')) . '">' . $html . '</ul>';
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        $surroundings = $k->surroundings[$p['id']] ?? ['before' => '', 'after' => ''];
        unset($k->surroundings[$p['id']]);
        $listing = $children === '' ? '' : '<' . $p['tag'] . $a . '>' . $children . '</' . $p['tag'] . '>';

        // filters and pagination are around the grid (not in it, otherwise they would look like another card)
        return $surroundings['before'] === '' && $surroundings['after'] === '' ? $listing
            : '<div class="tl-collection" data-collection="' . e((string) $p['id']) . '">' . $surroundings['before'] . $listing . $surroundings['after'] . '</div>'; // image/lists.js swaps it without a reload (2.10)
    }
}
