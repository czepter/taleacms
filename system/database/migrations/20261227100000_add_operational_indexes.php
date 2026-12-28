<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Composite and retention indexes on high-traffic operational tables (enquiries, change_log, subscribers, mail, webhook_deliveries,
 * events, ip_checks) so admin unread counts, monthly and statistics reports, guardrails, anti-spam lookups and retention cleanups
 * use index scans instead of full table scans.
 *
 * Notes:
 * - Do not drop the existing `ix_enquiries_deleted_at` index as redundant: SQLite uses it (implicitly ordered by rowid) to serve
 *   the enquiries inbox in ID order without a temporary B-tree.
 * - `ix_subscribers_created_at` indexes `created_at` alone rather than `(status, created_at)`: `status = 1` has very low selectivity
 *   and would steal the primary-key scan from chunked CSV exports and `MailingAudience`, while `(created_at)` keeps date-window
 *   counts and unconfirmed-signup purges fast.
 * - `ix_ip_checks_type_ip_checked_at` serves `Antispam::recall()` and `Antispam::forget()`, where `target` is an enquiry ID rather
 *   than 0 (while `Auth`, `PasswordReset` and `Mcp\Server` use the existing `(type, target, ip, checked_at)` index).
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
            ->addIndex(['created_at'], ['name' => 'ix_subscribers_created_at'])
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
