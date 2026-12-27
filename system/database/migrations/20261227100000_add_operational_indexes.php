<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Composite and retention indexes on high-traffic operational tables (enquiries, change_log, subscribers, mail, webhook_deliveries,
 * events, ip_checks) so admin unread counts, monthly and statistics reports, guardrails, anti-spam lookups and 30/40-day retention
 * cleanups use index scans instead of full table scans.
 */
final class AddOperationalIndexes extends AbstractMigration
{
    public function change(): void
    {
        $this->table('enquiries')
            ->addIndex(['deleted_at', 'created_at'], ['name' => 'ix_enquiries_deleted_at_created_at'])
            ->addIndex(['status', 'deleted_at', 'category'], ['name' => 'ix_enquiries_status_deleted_at_category'])
            ->update();

        $this->table('change_log')
            ->addIndex(['module', 'action', 'created_at'], ['name' => 'ix_change_log_module_action_created_at'])
            ->update();

        $this->table('subscribers')
            ->addIndex(['status', 'created_at'], ['name' => 'ix_subscribers_status_created_at'])
            ->update();

        $this->table('mail')
            ->addIndex(['created_at'], ['name' => 'ix_mail_created_at'])
            ->update();

        $this->table('webhook_deliveries')
            ->addIndex(['created'], ['name' => 'ix_webhook_deliveries_created'])
            ->update();

        $this->table('events')
            ->addIndex(['type', 'created_at'], ['name' => 'ix_events_type_created_at'])
            ->update();

        $this->table('ip_checks')
            ->addIndex(['type', 'ip', 'checked_at'], ['name' => 'ix_ip_checks_type_ip_checked_at'])
            ->addIndex(['checked_at'], ['name' => 'ix_ip_checks_checked_at'])
            ->update();
    }
}
