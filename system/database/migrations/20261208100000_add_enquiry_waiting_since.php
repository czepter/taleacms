<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * "Waiting for the customer" (Core\EnquiryStatus): the fourth state of an enquiry is status 3 – the stored numbers of the others stay –
 * and this column says since when it waits, so the list can show the days.
 */
final class AddEnquiryWaitingSince extends AbstractMigration
{
    public function change(): void
    {
        $this->table('enquiries')
            ->addColumn('waiting_since', 'datetime', ['null' => true, 'comment' => 'since when the enquiry waits for the customer (status 3); NULL otherwise'])
            ->update();
    }
}
