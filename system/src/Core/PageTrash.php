<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The one way a page goes to the trash (the page list, a bulk action, MCP trash_page): hidden and dated. A page that is
 * already in the trash keeps its date, so the 30 days it can be restored never start again. And the one way it comes back
 * (the page list, MCP restore_from_trash): hidden and without a schedule, so only a person publishes it.
 */
final class PageTrash
{
    /** true when the page was moved now; false when it was already in the trash (or does not exist). */
    public static function move(Db $db, int $id): bool
    {
        return $db->run('UPDATE {pages} SET deleted_at = NOW(), visible = FALSE WHERE page_id = ? AND deleted_at IS NULL', [$id])->rowCount() > 0;
    }

    /** true when the page was restored now; false when it is not in the trash (a live page stays as it is). */
    public static function restore(Db $db, int $id): bool
    {
        return $db->run('UPDATE {pages} SET deleted_at = NULL, publish_at = NULL, visible = FALSE WHERE page_id = ? AND deleted_at IS NOT NULL', [$id])->rowCount() > 0;
    }
}
