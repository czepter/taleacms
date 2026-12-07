<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * What else goes stale in the search index (Core\Search) when a row is written: the stored text of a page contains the text of the components it
 * uses, and the text of a collection item depends on the fields of its collection (which of them are text). Core\Db::update() and delete() ask
 * this class; it empties search_text of the pages and items concerned and the background job "search_index" (and the next search) fills it again.
 */
final class SearchStale
{
    /** table => [key column, the columns whose change makes other rows stale] */
    private const array WATCHED = ['components' => ['component_id', ['build', 'build_draft', 'properties']], 'collections' => ['collection_id', ['fields']]];

    /** Whether a write of these columns to this table can leave other rows stale. @param array<string, mixed> $data */
    public static function watches(string $table, array $data = []): bool
    {
        return isset(self::WATCHED[$table]) && ($data === [] || array_intersect(self::WATCHED[$table][1], array_keys($data)) !== []);
    }

    /**
     * The rows an update is about to change in a watched column, read before the write.
     *
     * @param array<string, scalar|null> $data the new values
     * @param list<scalar|null> $params the values of the condition
     * @return list<array<string, mixed>> key, site_id (components) and the old values of the watched columns, only of rows that differ
     */
    public static function before(Db $db, string $table, array $data, string $cond, array $params): array
    {
        [$key, $columns] = self::WATCHED[$table];
        $columns = array_values(array_intersect($columns, array_keys($data)));
        $select = implode(', ', [$key, ...($table === 'components' ? ['site_id'] : []), ...$columns]);
        $rows = array_filter($db->all("SELECT {$select} FROM {{$table}} WHERE {$cond}", $params), static function (array $row) use ($columns, $data): bool {
            foreach ($columns as $c) {
                if ((string) ($row[$c] ?? '') !== (string) ($data[$c] ?? '')) {
                    return true;
                }
            }

            return false;
        });

        return array_values($rows);
    }

    /** The rows a delete is about to remove: key and site_id of a component. @param list<scalar|null> $params @return list<array<string, mixed>> */
    public static function beforeDelete(Db $db, string $table, string $cond, array $params): array
    {
        [$key] = self::WATCHED[$table];

        return $db->all('SELECT ' . $key . ($table === 'components' ? ', site_id' : '') . " FROM {{$table}} WHERE {$cond}", $params);
    }

    /** After the write: empties the index of what depended on the rows. @param list<array<string, mixed>> $rows */
    public static function after(Db $db, string $table, array $rows): void
    {
        $journal = $db->journal;
        $db->journal = null; // an index that is filled again later is not a change an undo should bring back
        try {
            foreach ($rows as $row) {
                if ($table === 'collections') {
                    $db->run('UPDATE {collection_items} SET search_text = NULL WHERE collection_id = ?', [(int) $row['collection_id']]);
                } else {
                    self::component($db, (int) $row['component_id'], $row['site_id'] === null);
                }
            }
        } finally {
            $db->journal = $journal;
        }
    }

    /** Every page that shows the component, directly or inside another component (the nesting the renderer follows); a shared one also on the other sites of the owner. */
    private static function component(Db $db, int $id, bool $shared): void
    {
        $ids = [$id];
        $like = static function (array $ids, string ...$columns): array {
            $parts = [];
            $params = [];
            foreach ($ids as $i) {
                foreach ($columns as $c) {
                    // the editor stores the id as text ("component":"5"); a number written by hand or by an import is read the same way
                    $parts[] = "{$c} LIKE ? OR {$c} LIKE ? OR {$c} LIKE ?";
                    array_push($params, '%"component":"' . $i . '"%', '%"component":' . $i . ',%', '%"component":' . $i . '}%');
                }
            }

            return [implode(' OR ', $parts), $params];
        };
        for ($depth = 0; $depth < \Talea\Builder\Components::MAX_NESTING; $depth++) {
            [$where, $params] = $like($ids, 'build', 'build_draft');
            $users = array_map('intval', array_column($db->all("SELECT component_id FROM {components} WHERE {$where}", $params), 'component_id'));
            $more = array_values(array_diff($users, $ids));
            if ($more === []) {
                break;
            }
            $ids = [...$ids, ...$more];
        }
        [$where, $params] = $like($ids, 'build');
        $db->run("UPDATE {pages} SET search_text = NULL WHERE {$where}", $params);
        if ($shared) {
            foreach (Sites::otherReady($db) as $other) {
                $journal = $other['db']->journal;
                $other['db']->journal = null;
                $other['db']->run("UPDATE {pages} SET search_text = NULL WHERE {$where}", $params);
                $other['db']->journal = $journal;
            }
        }
    }
}
