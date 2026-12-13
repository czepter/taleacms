<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/** A short link may end (Core\ShortLinks::isExpired): from expires_at on it leads to the home page. NULL = never, as before. */
final class AddShortLinkExpiry extends AbstractMigration
{
    public function change(): void
    {
        $this->table('short_links')
            ->addColumn('expires_at', 'datetime', ['null' => true, 'comment' => 'from this moment on the link leads to the home page; NULL = never'])
            ->update();
    }
}
