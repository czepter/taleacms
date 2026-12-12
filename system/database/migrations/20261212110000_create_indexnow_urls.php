<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * What the search engines were told (Core\IndexNow): one row per public address that was reported or recorded as known. The job compares the
 * sitemap with this table and sends the difference. Like `suppressions` and `newsletter_starts` it is sent state: no part of a backup, an export
 * or a clone, and a restore never touches it.
 */
final class CreateIndexnowUrls extends AbstractMigration
{
    public function change(): void
    {
        $this->table('indexnow_urls', ['id' => false, 'primary_key' => ['address_hash']])
            ->addColumn('address_hash', 'char', ['limit' => 64, 'null' => false, 'comment' => 'sha256 of the absolute address'])
            ->addColumn('address', 'text', ['null' => false, 'comment' => 'the absolute address as the sitemap lists it'])
            ->addColumn('changed', 'string', ['limit' => 19, 'default' => '', 'null' => false, 'comment' => 'the change date that was reported (Y-m-d H:i:s), empty = none'])
            ->addColumn('sent_at', 'datetime', ['null' => true, 'comment' => 'when it was sent; NULL = recorded as known, never sent'])
            ->create();
    }
}
