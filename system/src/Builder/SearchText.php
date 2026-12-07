<?php

declare(strict_types=1);

namespace Talea\Builder;

use Talea\Core\Db;

/**
 * The text of a page for the site search index: what Build::asText prints (the content of the page as a visitor reads it) and what it
 * leaves out of the .md version and llms.txt but a search should find – the descriptions of images, the text of a Custom HTML element
 * and the content of the components the page uses, with the values of this use filled in. Elements that a display condition hides
 * (Build::hidesText) are left out here too. Core\Search::normalize() turns the result into the stored index.
 */
final class SearchText
{
    /** @param array<string, mixed> $build */
    public static function of(Db $db, array $build, int $depth = 0): string
    {
        $parts = [Build::asText($build)];
        $walk = function (array $children) use (&$walk, &$parts, $db, $depth): void {
            foreach ($children as $p) {
                if (is_array($p['conditions'] ?? null) && Build::hidesText($p['conditions'])) {
                    continue;
                }
                $o = is_array($p['content'] ?? null) ? $p['content'] : [];
                switch ($p['type'] ?? '') {
                    case 'image':
                        $parts[] = empty($o['decorative']) ? (string) ($o['alt'] ?? '') : '';
                        break;
                    case 'before_after':
                        $parts[] = ($o['before_alt'] ?? '') . ' ' . ($o['after_alt'] ?? '');
                        break;
                    case 'custom_html':
                        // the visible text of the code, not the script or the style
                        $parts[] = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1\s*>#is', ' ', (string) ($o['code'] ?? '')));
                        break;
                    case 'component':
                        $parts[] = self::component($db, (int) ($o['component'] ?? 0), is_array($o['values'] ?? null) ? $o['values'] : [], $depth);
                        break;
                    default:
                        break;
                }
                if (is_array($p['children'] ?? null) && ($p['type'] ?? '') !== 'collection_list') {
                    $walk($p['children']);
                }
            }
        };
        $walk($build['children'] ?? []);

        return trim(implode("\n", array_filter($parts, fn (string $s): bool => trim($s) !== '')));
    }

    /**
     * The published build of a component with {{property}} replaced by the values of this use (the value of a property of formatted
     * text keeps its tags; the search strips them). A component inside itself, or deeper than Components::MAX_NESTING, adds nothing.
     *
     * @param array<string, mixed> $given
     */
    private static function component(Db $db, int $id, array $given, int $depth): string
    {
        $component = $id > 0 && $depth < Components::MAX_NESTING ? Components::byId($db, $id) : null;
        $build = $component === null ? null : Build::fromJson($component['build'] ?? $component['build_draft'] ?? null); // the one Elements\Component shows
        if ($build === null) {
            return '';
        }
        $values = Components::values($component, $given);
        $text = self::of($db, $build, $depth + 1);

        return (string) preg_replace_callback('/\{\{\s*([a-z][a-z0-9_]{0,30})\s*\}\}/', fn (array $m): string => (string) ($values[$m[1]][0] ?? ''), $text);
    }
}
