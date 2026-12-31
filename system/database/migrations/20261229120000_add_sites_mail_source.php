<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Explicit mail transport adoption on site creation (TALEA-211): a new site no longer copies SMTP credentials or
 * sender settings from the source site by default. When an administrator explicitly chooses to copy SMTP settings
 * from an existing site of the same owner, its site_id is recorded here for provisioning and shown in the admin.
 * Owner table, written once. Existing sites keep NULL and are not changed.
 */
final class AddSitesMailSource extends AbstractMigration
{
    public function change(): void
    {
        $this->table('sites')
            ->addColumn('mail_source_site_id', 'integer', ['signed' => false, 'null' => true, 'comment' => 'the site whose SMTP transport settings were adopted; NULL = set up separately'])
            ->update();
    }
}
