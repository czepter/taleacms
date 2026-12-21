<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Table reservations, the guest flow: the address and the switch of the operator mail per area, the page a reservation was made on
 * (the way back for "choose another time"), the marker of the mail about a request that ran out, and the previous guest link (a link
 * is renewed when the restaurant accepts a request, so the one in the first mail keeps working).
 */
final class AddReservationMailColumns extends AbstractMigration
{
    public function change(): void
    {
        $this->table('reservation_areas')
            ->addColumn('notify_email', 'string', ['limit' => 190, 'null' => true, 'comment' => 'the operator mail goes here; null = the site e-mail'])
            ->addColumn('notify', 'boolean', ['null' => false, 'default' => 1, 'comment' => 'mail the operator about every new reservation (an open request is always mailed)'])
            ->update();

        $this->table('reservations')
            ->addColumn('page_path', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => 'the page of the reservation form, e.g. /reservation; empty = the home page'])
            ->addColumn('expired_notified_at', 'datetime', ['null' => true, 'comment' => 'the guest was told that the request ran out'])
            ->addColumn('token_hash_old', 'char', ['limit' => 64, 'null' => true, 'comment' => 'sha256 of the guest link before it was renewed (accepting a request)'])
            ->addIndex(['token_hash_old'], ['name' => 'ix_reservations_token_hash_old'])
            ->update();
    }
}
