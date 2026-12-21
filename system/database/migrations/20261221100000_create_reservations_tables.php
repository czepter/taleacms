<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;
use Talea\Core\MigrationSupport;

/** Table reservations for restaurants and bars: areas with seats at the same time, their hours and days off, and the reservations. */
final class CreateReservationsTables extends AbstractMigration
{
    public function change(): void
    {
        $prefix = (string) $this->getAdapter()->getOption('table_prefix'); // foreign key names are unique per database

        $this->table('reservation_areas', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['signed' => false, 'identity' => true, 'null' => false])
            ->addColumn('public_id', ...MigrationSupport::publicId($this->getAdapter()))
            ->addColumn('name', 'string', ['limit' => 150, 'null' => false])
            ->addColumn('active', 'boolean', ['null' => false, 'default' => 1])
            ->addColumn('capacity', 'integer', ['signed' => false, 'null' => false, 'default' => 20, 'comment' => 'seats at the same time'])
            ->addColumn('max_per_slot', 'integer', ['signed' => false, 'null' => true, 'comment' => 'most reservations that start at the same time; null = no limit'])
            ->addColumn('slot_step_min', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 15])
            ->addColumn('duration_min', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 90])
            ->addColumn('min_party', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 1])
            ->addColumn('max_party', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 12])
            ->addColumn('confirm_from_party', 'smallinteger', ['signed' => false, 'null' => true, 'comment' => 'from this party size a guest reservation is only a request (pending); null = never'])
            ->addColumn('lead_min', 'integer', ['signed' => false, 'null' => false, 'default' => 60])
            ->addColumn('horizon_days', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 60])
            ->addColumn('cancel_hours', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 1])
            ->addColumn('phone_required', 'boolean', ['null' => false, 'default' => 0])
            ->addColumn('sort_order', 'integer', ['signed' => true, 'null' => false, 'default' => 0])
            ->addIndex(['public_id'], ['name' => 'uq_reservation_areas_public_id', 'unique' => true])
            ->create();

        $this->table('reservation_hours', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['signed' => false, 'identity' => true, 'null' => false])
            ->addColumn('area_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('weekday', 'tinyinteger', ['signed' => false, 'null' => false, 'comment' => '1 = Monday … 7 = Sunday'])
            ->addColumn('time_from', 'char', ['limit' => 5, 'null' => false, 'comment' => 'HH:MM'])
            ->addColumn('time_to', 'char', ['limit' => 5, 'null' => false, 'comment' => 'HH:MM, 24:00 allowed'])
            ->addIndex(['area_id', 'weekday'], ['name' => 'ix_reservation_hours_area_id_weekday'])
            ->addForeignKey('area_id', 'reservation_areas', 'id', ['constraint' => $prefix . 'fk_reservation_hours_area_id', 'delete' => 'CASCADE'])
            ->create();

        $this->table('reservation_off', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['signed' => false, 'identity' => true, 'null' => false])
            ->addColumn('public_id', ...MigrationSupport::publicId($this->getAdapter()))
            ->addColumn('area_id', 'integer', ['signed' => false, 'null' => true, 'comment' => 'null = all areas'])
            ->addColumn('off_from', 'datetime', ['null' => false])
            ->addColumn('off_to', 'datetime', ['null' => false])
            ->addColumn('note', 'string', ['limit' => 150, 'null' => false, 'default' => ''])
            ->addIndex(['public_id'], ['name' => 'uq_reservation_off_public_id', 'unique' => true])
            ->addIndex(['off_to'], ['name' => 'ix_reservation_off_off_to'])
            ->addIndex(['area_id'], ['name' => 'ix_reservation_off_area_id'])
            ->addForeignKey('area_id', 'reservation_areas', 'id', ['constraint' => $prefix . 'fk_reservation_off_area_id', 'delete' => 'CASCADE'])
            ->create();

        $this->table('reservations', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['signed' => false, 'identity' => true, 'null' => false])
            ->addColumn('public_id', ...MigrationSupport::publicId($this->getAdapter()))
            ->addColumn('area_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('starts_at', 'datetime', ['null' => false, 'comment' => 'site time zone'])
            ->addColumn('ends_at', 'datetime', ['null' => false, 'comment' => 'start + the area duration'])
            ->addColumn('party_size', 'smallinteger', ['signed' => false, 'null' => false])
            ->addColumn('name', 'string', ['limit' => 150, 'null' => false, 'default' => ''])
            ->addColumn('email', 'string', ['limit' => 190, 'null' => false, 'default' => ''])
            ->addColumn('phone', 'string', ['limit' => 40, 'null' => false, 'default' => ''])
            ->addColumn('note', 'string', ['limit' => 1000, 'null' => false, 'default' => ''])
            ->addColumn('status', 'string', ['limit' => 10, 'null' => false, 'default' => 'confirmed', 'comment' => 'pending | confirmed | declined | expired | cancelled | no_show | done'])
            ->addColumn('token_hash', 'char', ['limit' => 64, 'null' => false, 'comment' => 'sha256 of the guest\'s token (the cancel link)'])
            ->addColumn('hold_until', 'datetime', ['null' => true, 'comment' => 'pending: the seats are held until then'])
            ->addColumn('cancelled_at', 'datetime', ['null' => true])
            ->addColumn('cancelled_by', 'string', ['limit' => 10, 'null' => false, 'default' => '', 'comment' => 'customer | admin | claude'])
            ->addColumn('source', 'string', ['limit' => 255, 'null' => false, 'default' => ''])
            ->addColumn('language', 'string', ['limit' => 35, 'null' => false, 'default' => ''])
            ->addColumn('created_at', 'datetime', ['null' => false])
            ->addColumn('anonymised_at', 'datetime', ['null' => true])
            ->addIndex(['public_id'], ['name' => 'uq_reservations_public_id', 'unique' => true])
            ->addIndex(['token_hash'], ['name' => 'uq_reservations_token_hash', 'unique' => true])
            ->addIndex(['area_id', 'starts_at'], ['name' => 'ix_reservations_area_id_starts_at'])
            ->addIndex(['email'], ['name' => 'ix_reservations_email'])
            ->addForeignKey('area_id', 'reservation_areas', 'id', ['constraint' => $prefix . 'fk_reservations_area_id', 'delete' => 'RESTRICT'])
            ->create();
    }
}
