<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The one way a page goes to the trash (the page list, a bulk action, MCP trash_page): hidden and dated. A page that is
 * already in the trash keeps its date, so the 30 days it can be restored never start again.
 */
final class PageTrash
{
    /** true when the page was moved now; false when it was already in the trash (or does not exist). */
    public static function move(Db $db, int $id): bool
    {
        return $db->run('UPDATE {pages} SET deleted_at = NOW(), visible = FALSE WHERE page_id = ? AND deleted_at IS NULL', [$id])->rowCount() > 0;
    }
}
