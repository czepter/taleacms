<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Addresses that must stay forgotten, kept as one-way fingerprints (Core\Suppression): erased on request, unsubscribed, bounced. The
 * table never holds an address, is not part of a backup, an export or a clone, and a restore never touches it – it is what lets a
 * restore of an older backup erase the same people again.
 */
final class CreateSuppressions extends AbstractMigration
{
    public function change(): void
    {
        $this->table('suppressions', ['id' => false, 'primary_key' => ['fingerprint', 'reason']])
            ->addColumn('fingerprint', 'char', ['limit' => 64, 'null' => false, 'comment' => 'keyed hash of the normalised address (Core\\Suppression::fingerprint): never the address'])
            ->addColumn('reason', 'string', ['limit' => 12, 'null' => false, 'comment' => 'erased | unsubscribed | bounced'])
            ->addColumn('created_at', 'datetime', ['null' => false, 'comment' => 'when it happened: a restore erases only what was kept before this moment'])
            ->create();
    }
}
