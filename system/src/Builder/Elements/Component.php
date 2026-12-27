<?php

declare(strict_types=1);

namespace Talea\Builder\Elements;

use Talea\Builder\Collections;
use Talea\Builder\Components;
use Talea\Builder\Context;
use Talea\Builder\Element;

/**
 * Use of a component: inserts its published build and fills in its own values of its {{properties}}.
 * On the site it has no tag of its own (it outputs the component content directly) unless the use has its own style, class or anchor;
 * in the editor an element wraps it so that it can be selected as a whole.
 */
final class Component extends Element
{
    public const string TYPE = 'component';
    public const string NAME = 'Component';
    public const string DESCRIPTION = 'A reusable block – editing the component updates it everywhere it is used.';
    public const string ICON = 'component';
    public const string GROUP = 'Advanced';
    public const array HTML_TAGS = ['div'];

    public static function properties(): array
    {
        return [
            'component' => ['type' => 'text', 'label' => 'Component', 'default' => '', 'max' => 90],
            'values' => ['type' => 'values', 'label' => 'Properties', 'default' => []],
        ];
    }

    /** Content of the component with the values of this use (called by Build when rendering). */
    public static function inner(array $p, Context $k, callable $render): string
    {
        $id = (int) $p['content']['component'];
        // "Edit here" (Admin\Modules\Components): the chosen use shows the component's draft with editor markers – only once, ids stay unique
        $focused = $k->focus !== null && $k->focus[0] === $id && $k->focus[1] === (string) ($p['id'] ?? '');
        if (!array_key_exists($id, $k->components)) {
            $needsDraft = $k->allDrafts || ($k->focus !== null && $k->focus[0] === $id);
            $k->components[$id] = $id > 0 ? Components::byId($k->app->db(), $id, $needsDraft) : null;
        }
        $component = $k->components[$id];
        if ($focused) {
            $k->focus = null;
        }
        // the whole-site preview shows every draft, so a component's too (a component never published has only its draft anyway)
        $useDraft = $focused || $k->allDrafts;
        $buildKey = $id . ':' . ($useDraft ? '1' : '0');
        if (!array_key_exists($buildKey, $k->componentBuilds)) {
            $json = $component === null ? null : ($useDraft ? ($component['build_draft'] ?? $component['build'] ?? null) : ($component['build'] ?? $component['build_draft'] ?? null));
            $k->componentBuilds[$buildKey] = \Talea\Builder\Build::fromJson($json);
        }
        $build = $k->componentBuilds[$buildKey];
        if ($build === null) {
            return $k->editor ? '<p>' . e(t('Choose a component in the Content panel.')) . '</p>' : '';
        }
        if (in_array($id, $k->nesting, true) || count($k->nesting) >= Components::MAX_NESTING) {
            return ''; // a component inside itself would render forever
        }
        // inside, only the published version is used (the draft only in the focused use and the whole-site preview), without editor markers (the component is selected as a whole), except the focused use;
        // a component can be on a page several times, hence the style through a class as in a collection list
        [$item, $editor, $loop] = [$k->item, $k->editor, $k->inLoop];
        $k->nesting[] = $id;
        $given = is_array($p['content']['values'] ?? null) ? $p['content']['values'] : [];
        // a choice property fed by {{field}} of a choice field takes the stored option, not the translated text;
        // inside, the text shows as the placeholder shows it outside (Components::values keeps the option under _choice_<key>)
        $shown = [];
        foreach ($component['properties'] as $def) {
            $written = $p['values_written'][$def['key']] ?? null;
            if ($def['type'] === 'radio' && $item !== null && is_string($written) && str_contains($written, '{{')) {
                $option = Collections::fillChoice($written, (array) ($def['options'] ?? []), $item);
                if (in_array($option, (array) ($def['options'] ?? []), true)) {
                    $given[$def['key']] = $option;
                    $shown[$def['key']] = trim(Collections::fill($written, 'text', $item)); // what the placeholder shows outside
                }
            }
        }
        $k->item = Components::values($component, $given);
        foreach ($shown as $key => $text) {
            $k->item[$key] = [$text, 'text'];
        }
        $k->editor = $focused;
        $k->inLoop++;
        try {
            // the canvas dims everything around the focused use (image/builder/overlay.js)
            return $focused ? '<div data-tl-focus style="display:contents">' . $render($build) . '</div>' : $render($build);
        } finally {
            array_pop($k->nesting);
            [$k->item, $k->editor, $k->inLoop] = [$item, $editor, $loop];
        }
    }

    public static function render(array $p, string $a, string $children, Context $k): string
    {
        // a wrapper only where the use has its own style, class or anchor (otherwise it would add a needless level to grids and flex)
        $hasWrapper = str_contains($a, ' id="') || str_contains($a, ' class="');
        if ($hasWrapper) {
            return '<div' . $a . '>' . $children . '</div>';
        }

        return $k->editor ? '<div' . $a . ' style="display:contents">' . $children . '</div>' : $children;
    }
}
