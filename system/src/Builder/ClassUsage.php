<?php

declare(strict_types=1);

namespace Talea\Builder;

use Talea\Core\Db;
use Talea\Core\Sites;

/** Where the stored builds name a shared class: renaming it there, and listing the places for the editor. */
final class ClassUsage
{
    private const array BOTH = ['build', 'build_draft'];

    /**
     * Every table that stores builds: table => [key (a column or the columns of a composite key), columns with the build JSON,
     * kind of place for the usage list (null = history, not listed), SQL of the place's name].
     */
    private const array SOURCES = [
        'pages' => ['page_id', self::BOTH, 'page', 't.title'],
        'site_parts' => [['type', 'language', 'variant'], self::BOTH, 'site part', "CASE WHEN t.name = '' THEN t.type ELSE t.name END"],
        'collections' => ['collection_id', self::BOTH, 'collection', 't.name'],
        'collection_templates' => [['collection_id', 'language'], self::BOTH, 'collection', "CONCAT((SELECT c.name FROM {collections} c WHERE c.collection_id = t.collection_id), ' (', t.language, ')')"],
        'popups' => ['popup_id', self::BOTH, 'pop-up', 't.name'],
        'forms' => ['form_id', self::BOTH, 'form', 't.name'],
        'page_templates' => ['page_template_id', ['build'], 'page template', 't.name'],
        'components' => ['component_id', self::BOTH, 'component', 't.name'],
        'sections' => ['section_id', ['element'], 'my section', 't.name'],
        // restoring a version or undoing a promotion brings the old build back, so it must not name a class that is gone
        'build_revisions' => ['revision_id', ['build'], null, null],
        'experiments' => ['experiment_id', ['previous_build'], null, null],
    ];

    /** Renames the class in every stored build of this site. */
    public static function rename(Db $db, string $old, string $new): void
    {
        foreach (self::SOURCES as $table => [$key, $columns]) {
            $keys = (array) $key; // a composite key: one row per type, language and variant – never write by the type alone
            $where = '(' . implode(' OR ', array_map(fn (string $c): string => $c . ' LIKE ?', $columns)) . ')';
            $where .= match ($table) {
                'components' => ' AND site_id = ' . Sites::currentId($db), // shared by the sites of an owner: only this site's own
                // ... and the versions of a shared component keep the name that component keeps
                'build_revisions' => " AND NOT EXISTS (SELECT 1 FROM {components} c WHERE c.site_id IS NULL AND CONCAT('component:', c.component_id) = t.part)",
                default => '',
            };
            foreach ($db->all('SELECT ' . implode(', ', array_merge($keys, $columns)) . ' FROM {' . $table . '} t WHERE ' . $where, array_fill(0, count($columns), '%"' . $old . '"%')) as $row) {
                $change = [];
                foreach ($columns as $column) {
                    $json = (string) $row[$column];
                    $renamed = self::renameInBuild($json, $old, $new);
                    if ($renamed !== $json) {
                        $change[$column] = $renamed;
                    }
                }
                if ($change !== []) {
                    $db->update($table, $change, array_intersect_key($row, array_flip($keys)));
                }
            }
        }
    }

    /**
     * The live places that use the class (published or draft). History – build versions and the build a promoted experiment
     * replaced – is renamed with the rest but not listed.
     *
     * @return list<string> the kind and name of each place
     */
    public static function find(Db $db, string $name): array
    {
        $pattern = '%"classes":[%"' . addcslashes($name, '%_\\') . '"%';
        $places = [];
        foreach (self::SOURCES as $table => [, $columns, $kind, $label]) {
            if ($kind === null) {
                continue;
            }
            $where = '(' . implode(' OR ', array_map(fn (string $c): string => 't.' . $c . ' LIKE ?', $columns)) . ')'
                . match ($table) {
                    'pages' => ' AND t.deleted_at IS NULL',
                    'components' => ' AND ' . Sites::visible($db),
                    default => '',
                };
            foreach ($db->all('SELECT ' . $label . ' AS place, ' . implode(', ', $columns) . ' FROM {' . $table . '} t WHERE ' . $where, array_fill(0, count($columns), $pattern)) as $row) {
                // LIKE only narrows the rows down: the name may stand in a text after some other element's classes
                foreach ($columns as $column) {
                    if (self::hasClass(json_decode((string) $row[$column], true), $name)) {
                        $places[] = t($kind) . ' ' . $row['place'];
                        break;
                    }
                }
            }
        }

        return array_values(array_unique($places));
    }

    /** The JSON with the class renamed in the "classes" arrays; the very same string when no element has it. */
    private static function renameInBuild(string $json, string $old, string $new): string
    {
        $data = json_decode($json, true);
        if (!self::hasClass($data, $old)) {
            return $json;
        }
        $walk = function (array $x) use (&$walk, $old, $new): array {
            if (isset($x['classes']) && is_array($x['classes'])) {
                $x['classes'] = array_map(fn (mixed $t): mixed => $t === $old ? $new : $t, $x['classes']);
            }
            foreach ($x as $k => $v) {
                if (is_array($v)) {
                    $x[$k] = $walk($v);
                }
            }

            return $x;
        };

        return (string) json_encode($walk($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Whether a "classes" array anywhere in the decoded build holds the name. */
    private static function hasClass(mixed $node, string $name): bool
    {
        if (!is_array($node)) {
            return false;
        }
        if (isset($node['classes']) && is_array($node['classes']) && in_array($name, $node['classes'], true)) {
            return true;
        }

        return array_any($node, fn (mixed $child): bool => self::hasClass($child, $name));
    }
}
