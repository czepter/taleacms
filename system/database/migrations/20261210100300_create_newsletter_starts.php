<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Which newsletters have gone out, kept by their public id (Core\NewsletterStarts): a restore of an older backup brings back a newsletter
 * that was scheduled when the backup was made and has been sent (and perhaps deleted) since, and it must not be mailed again. Like
 * `suppressions` the table is no part of a backup, an export or a clone, and a restore never touches it.
 */
final class CreateNewsletterStarts extends AbstractMigration
{
    public function change(): void
    {
        $this->table('newsletter_starts', ['id' => false, 'primary_key' => ['newsletter']])
            ->addColumn('newsletter', 'char', ['limit' => 36, 'null' => false, 'comment' => 'public id of the newsletter that started sending'])
            ->addColumn('started_at', 'datetime', ['null' => false])
            ->create();
    }
}
