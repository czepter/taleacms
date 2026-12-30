<?php

declare(strict_types=1);

namespace Talea\Admin;

use Talea\Core\App;

/**
 * Change log: who did what in the admin and when, and – for Claude's changes – why (2.15: the reason a write tool was
 * given). Records older than half a year are deleted.
 */
final class ChangeLog
{
    /**
     * Machine action keys recorded in tl_change_log.action mapped to translatable English labels.
     * Covers explicit ChangeLog::write() calls, Kernel's automatic POST logging, and MCP write tools.
     *
     * @var array<string, string>
     */
    public const array ACTIONS = [
        // Core CRUD & lifecycle
        'save' => 'save',
        'create' => 'created',
        'change' => 'changed',
        'delete' => 'deletion',
        'deleted' => 'deleted',
        'delete_permanently' => 'deleted permanently',
        'deleted permanently' => 'deleted permanently',
        'restore' => 'restored from trash',
        'restored from trash' => 'restored from trash',
        'trash' => 'moved to trash',
        'moved to trash' => 'moved to trash',
        'duplicate' => 'copy',
        'publish' => 'publication',
        'bulk' => 'bulk action',
        'upload' => 'upload',
        'import' => 'import',
        'export' => 'export',
        'export CSV' => 'CSV export',
        'notice log CSV' => 'notice log CSV',
        'empty' => 'trash emptied',
        'cleanup' => 'cleanup',
        'clear' => 'cleared',
        'rename' => 'renamed',
        'replace' => 'replaced',
        'clone' => 'cloned',
        'archive' => 'archived',
        'remove' => 'removed',
        'open' => 'opened',
        'apply' => 'applied',
        'undo' => 'undone',
        'undo_session' => 'session undone',
        'undo_move' => 'move undone',
        'toggle' => 'toggled',
        'status' => 'status change',
        'settings' => 'settings changed',
        'settings_save' => 'settings changed',
        'update' => 'system update',
        // Sign-in, account & users
        'login' => 'sign-in',
        'failed_attempt' => 'failed attempt',
        'claude_token' => 'AI token created',
        'claude_sites' => 'AI sites changed',
        'claude_tool_set' => 'AI tool set changed',
        'email_change' => 'e-mail changed',
        'password_change' => 'password changed',
        'disconnect_app' => 'application disconnected',
        'disconnect' => 'disconnected',
        'two_step_on' => 'two-step sign-in on',
        'two_step_off' => 'two-step sign-in off',
        'passkey_added' => 'passkey added',
        'passkey_removed' => 'passkey removed',
        'passkey_only_on' => 'passkey-only sign-in on',
        'passkey_only_off' => 'passkey-only sign-in off',
        'backup_codes_new' => 'new backup codes',
        'passkey_renewed' => 'passkey registered again',
        'remembered_ended' => 'stay signed in ended elsewhere',
        'connect_app' => 'application connected',
        'password_reset' => 'password reset',
        'password_link' => 'password link sent',
        'auto_block' => 'blocked automatically',
        'auto_revoke' => 'connection revoked automatically',
        'reactivate' => 'account reactivated',
        'revoke_connection' => 'connection revoked',
        'invite' => 'invitation sent',
        // Backups, exports, reports & mail
        'backup' => 'backup',
        'backup_create' => 'backup created',
        'backup_restore' => 'backup restored',
        'backup_delete' => 'backup deleted',
        'restore_backup' => 'backup restored',
        'delete_backup' => 'backup deleted',
        'media_backup' => 'media backup',
        'export_create' => 'export created',
        'export_delete' => 'export deleted',
        'delete_export' => 'export deleted',
        'import of a Talea export' => 'Talea export imported',
        'report_send' => 'monthly report sent',
        'report_delete' => 'monthly report deleted',
        'test_mail' => 'test e-mail sent',
        'message_test' => 'test message sent',
        'test_webhook' => 'test webhook sent',
        'retry_webhook' => 'webhook retried',
        'new_webhook_secret' => 'new webhook secret',
        'new webhook secret' => 'new webhook secret',
        'new_key' => 'new key',
        'protect_config' => 'config.php permissions restricted',
        'delete_log' => 'error log cleared',
        'cookie_scan' => 'cookie scan',
        'accessibility_statement' => 'accessibility statement',
        'personal_data_erase' => 'personal data erased',
        'personal_data_export' => 'personal data exported',
        'purge_applications' => 'applications purged',
        'purge_files' => 'files purged',
        'anonymise' => 'anonymised',
        // Content, builder, look & media
        'folder' => 'folder',
        'folder_delete' => 'folder deleted',
        'folder_move' => 'folder moved',
        'delete_file' => 'file deleted',
        'automatic' => 'automatic menu',
        'save_variant' => 'variant saved',
        'template' => 'back to default design',
        'build_text' => 'back to text',
        'build published' => 'build published',
        'preview shared' => 'preview link shared',
        'comment resolved' => 'comment resolved',
        'section saved to library' => 'section saved to library',
        'apply template' => 'template applied',
        'apply_template' => 'template applied',
        'apply look' => 'look applied',
        'apply_look' => 'look applied',
        'publish look' => 'look published',
        'publish_look' => 'look published',
        'discard look draft' => 'look draft discarded',
        'discard_look' => 'look draft discarded',
        'restore_look' => 'look restored',
        'restore_version' => 'version restored',
        'look_parent' => 'look family changed',
        'leave look family' => 'left look family',
        'join look family' => 'joined look family',
        'edited directly on the site' => 'edited directly on the site',
        'focus keyword added' => 'focus keyword added',
        'seo_keyword_add' => 'focus keyword added',
        'seo_add_type' => 'structured data added',
        'structured data added' => 'structured data added',
        'search titles edited in the list' => 'search titles edited in the list',
        'seo_bulk_save' => 'search titles edited in the list',
        'layout done' => 'layout done',
        'layout_done' => 'layout done',
        'starter pages trashed' => 'starter pages moved to trash',
        'starter_trash' => 'starter pages moved to trash',
        'page password paused' => 'page password paused',
        'alt texts in bulk' => 'alt texts saved',
        'save_alts' => 'alt texts saved',
        'save_caption' => 'caption saved',
        'save_text' => 'text saved',
        'made smaller' => 'image resized',
        'shrink' => 'image resized',
        'approve' => 'file published',
        'expired' => 'hidden after expiry',
        'pin' => 'pinned',
        'unschedule' => 'schedule cleared',
        'preset' => 'collection created from preset',
        'save_item' => 'collection item saved',
        'delete_item' => 'collection item deleted',
        'delete_item_permanently' => 'collection item deleted permanently',
        'restore_item' => 'collection item restored',
        'restore_item_version' => 'collection item version restored',
        'duplicate_item' => 'collection item copied',
        'social draft' => 'social media draft',
        'social_save' => 'social media draft saved',
        'social_posted' => 'marked as posted',
        'form created' => 'form created',
        'form deleted' => 'form deleted',
        'form_link' => 'personal form link created',
        'form_link_edit' => 'personal form link changed',
        'form_link_revoke' => 'personal form link revoked',
        'link_save' => 'personal form link saved',
        'link_edit' => 'personal form link changed',
        'link_revoke' => 'personal form link revoked',
        'downloaded form file' => 'form attachment downloaded',
        'reply_save' => 'saved reply stored',
        'reply_delete' => 'saved reply deleted',
        'triage' => 'enquiries triaged',
        'ignore' => 'ignored',
        'ignore_all' => 'all ignored',
        'auto' => 'automatic redirect',
        'promote' => 'variant promoted',
        'keep_original' => 'original kept',
        // Bookings, reservations, events, hours, members, newsletters
        'accept' => 'accepted',
        'confirm' => 'confirmed',
        'decline' => 'declined',
        'cancel' => 'cancelled',
        'cancel_course' => 'course cancelled',
        'arrived' => 'marked as arrived',
        'no_show' => 'marked as no-show',
        'propose' => 'times proposed',
        'withdraw' => 'withdrawn',
        'service_create' => 'service created',
        'service_update' => 'service changed',
        'service_save' => 'service saved',
        'service_delete' => 'service deleted',
        'staff_create' => 'staff member created',
        'staff_update' => 'staff member changed',
        'staff_save' => 'staff member saved',
        'staff_delete' => 'staff member deleted',
        'area_create' => 'area created',
        'area_update' => 'area changed',
        'area_save' => 'area saved',
        'area_deactivate' => 'area deactivated',
        'area_delete' => 'area deleted',
        'hours' => 'opening hours changed',
        'hours_add' => 'opening hours exception added',
        'hours_apply' => 'opening hours exception applied',
        'hours_delete' => 'opening hours exception deleted',
        'hours_discard' => 'opening hours exception discarded',
        'hours_exception' => 'opening hours exception saved',
        'hours_exception_proposed' => 'opening hours exception proposed',
        'hours_exception_applied' => 'opening hours exception applied',
        'hours_exception_delete' => 'opening hours exception deleted',
        'hours_exception_discarded' => 'opening hours exception discarded',
        'off_create' => 'closure added',
        'off_add' => 'closure added',
        'off_save' => 'closure saved',
        'off_delete' => 'closure deleted',
        'off_remove' => 'closure removed',
        'event_next' => 'next event date created',
        'group_save' => 'member group saved',
        'group_delete' => 'member group deleted',
        'save_member' => 'member saved',
        'gating' => 'member access changed',
        'send' => 'sent',
        'pause' => 'paused',
        'paused by the brake' => 'paused automatically',
        'resume' => 'resumed',
        'stop' => 'stopped',
        'start' => 'started',
        'retry' => 'retried',
        'sync' => 'synchronised',
        'gbp_sync' => 'Google Business Profile synced',
        'answer_applied' => 'answer applied',
        'answer_discarded' => 'answer discarded',
        'review_answer' => 'review answered',
        // Sites, owners, fleet, AI & assistant
        'site_url' => 'site address changed',
        'domain' => 'domain changed',
        'domain_add' => 'domain added',
        'domain_check' => 'domain checked',
        'domain_primary' => 'primary domain changed',
        'domain_redirect' => 'domain redirect changed',
        'domain_remove' => 'domain removed',
        'domain_verify' => 'domain verified',
        'transfer' => 'site transfer started',
        'transfer_cancel' => 'site transfer cancelled',
        'transfer cancelled' => 'site transfer cancelled',
        'fleet_pair' => 'paired with fleet console',
        'fleet_unpair' => 'unpaired from fleet console',
        'fleet_kit' => 'fleet kit changed',
        'fleet_kit_received' => 'fleet kit received',
        'fleet_send' => 'fleet kit sent',
        'kit_publish' => 'fleet kit published',
        'pairing_key' => 'pairing key created',
        'sheet' => 'summary downloaded',
        'instructions' => 'AI instructions changed',
        'acknowledge_instructions' => 'AI instructions acknowledged',
        'onboarding' => 'onboarding saved',
        'wizard' => 'site wizard',
        'ask' => 'AI edit',
        'posts' => 'social media posts drafted',
        'feature' => 'feature changed',
        'features' => 'features changed',
        'uninstall' => 'uninstalled',
        // Claude (MCP) writes & sensitive reads
        'restore_build_version' => 'version restored',
        'restore_from_trash' => 'restored from trash',
        'discard_draft' => 'draft discarded',
        'create_collection' => 'collection created',
        'update_collection' => 'collection changed',
        'delete_collection' => 'collection deleted',
        'save_collection_item' => 'collection item saved',
        'save_collection_items' => 'collection items saved',
        'delete_collection_item' => 'collection item deleted',
        'save_popup' => 'pop-up saved',
        'delete_popup' => 'pop-up deleted',
        'build_from_html' => 'build changed',
        'save_build' => 'build changed',
        'edit_build' => 'build changed',
        'insert_section' => 'build changed',
        'save_section' => 'section saved to library',
        'delete_section' => 'section deleted',
        'save_component' => 'component saved',
        'delete_component' => 'component deleted',
        'create_form' => 'form created',
        'delete_form' => 'form deleted',
        'apply_part_template' => 'part template applied',
        'resolve_draft_comment' => 'comment resolved',
        'save_page_template' => 'page template saved',
        'delete_page_template' => 'page template deleted',
        'apply_site_template' => 'template applied',
        'restore_look_version' => 'look restored',
        'save_classes' => 'shared classes changed',
        'upload_file' => 'file uploaded',
        'upload_files' => 'files uploaded',
        'request_upload' => 'upload link created',
        'import_website' => 'website imported',
        'update_media' => 'media changed',
        'delete_media' => 'file deleted',
        'replace_media' => 'file replaced',
        'save_media_folder' => 'folder saved',
        'delete_media_folder' => 'folder deleted',
        'move_media_folder' => 'folder moved',
        'move_media' => 'file moved',
        'update_settings' => 'settings changed',
        'save_redirect' => 'redirects changed',
        'save_short_link' => 'short link saved',
        'delete_short_link' => 'short link deleted',
        'ignore_not_found' => '404 address ignored',
        'trash_page' => 'page moved to trash',
        'publish_build' => 'published',
        'update_design_system' => 'design system changed',
        'create_page' => 'page created',
        'update_page' => 'page changed',
        'create_news' => 'news item created',
        'update_news' => 'news item changed',
        'trash_news' => 'news item moved to trash',
        'create_category' => 'category created',
        'update_category' => 'category changed',
        'delete_category' => 'category deleted',
        'save_menu' => 'menu changed',
        'save_part_variant' => 'variant saved',
        'save_order' => 'order saved',
        'update_enquiry' => 'enquiry changed',
        'delete_enquiry' => 'enquiry deleted',
        'erase_personal_data' => 'personal data erased',
        'import_enquiries' => 'enquiries imported',
        'update_registration' => 'registration changed',
        'create_experiment' => 'experiment created',
        'update_experiment' => 'experiment changed',
        'promote_experiment_winner' => 'variant promoted',
        'delete_experiment' => 'experiment deleted',
        'undo_agent_session' => 'session undone',
        'layout_queue' => 'layout queue updated',
        'save_fact' => 'fact saved',
        'delete_fact' => 'fact deleted',
        'create_form_link' => 'personal form link created',
        'update_form_link' => 'personal form link changed',
        'review_form_answer' => 'form answer reviewed',
        'write_notebook' => 'notebook entry saved',
        'delete_notebook_entry' => 'notebook entry deleted',
        'save_member_group' => 'member group saved',
        'delete_member_group' => 'member group deleted',
        'set_content_groups' => 'member access changed',
        'update_social_draft' => 'social media draft saved',
        'apply_blueprint' => 'blueprint applied',
        'remove_blueprint' => 'blueprint removed',
        'save_hours_exception' => 'opening hours exception saved',
        'delete_hours_exception' => 'opening hours exception deleted',
        'save_booking_service' => 'service saved',
        'save_booking_staff' => 'staff member saved',
        'cancel_booking' => 'booking cancelled',
        'confirm_booking' => 'booking confirmed',
        'decline_booking' => 'booking declined',
        'propose_booking_times' => 'times proposed',
        'save_reservation_area' => 'area saved',
        'create_reservation' => 'reservation created',
        'confirm_reservation' => 'reservation confirmed',
        'cancel_reservation' => 'reservation cancelled',
        'create_site' => 'site created',
        'update_site' => 'site changed',
        'set_look_parent' => 'look family changed',
        'transfer_site' => 'site transfer started',
        'trash_site' => 'site moved to trash',
        'restore_site' => 'site restored',
        'add_site_domain' => 'domain added',
        'check_site_domain' => 'domain checked',
        'update_site_domain' => 'domain changed',
        'remove_site_domain' => 'domain removed',
        'update_request' => 'request changed',
        'get_due_agent_runs' => 'due AI runs checked',
        'report_agent_run' => 'AI run recorded',
        'draft_newsletter' => 'newsletter drafted',
        'send_test_newsletter' => 'test newsletter sent',
        'send_newsletter' => 'newsletter sent',
        'pause_newsletter' => 'newsletter paused',
        'delete_newsletter' => 'newsletter deleted',
        'stop_newsletter' => 'mailing stopped',
        'ext_client_galleries_create' => 'client gallery created',
        'ext_client_galleries_share' => 'client gallery shared',
        'ext_domain_watch_check_now' => 'domain check run',
        'list_bookings' => 'bookings read',
        'list_enquiries' => 'enquiries read',
        'list_registrations' => 'registrations read',
        'list_reservations' => 'reservations read',
    ];

    /**
     * Translates a stored tl_change_log.action key into the active admin language.
     * Handles both static keys and dynamic patterns recorded by bulk actions, settings tabs and assistant tasks.
     */
    public static function actionLabel(string $action): string
    {
        if (isset(self::ACTIONS[$action])) {
            return t(self::ACTIONS[$action]);
        }
        if (str_starts_with($action, 'bulk ')) {
            $sub = substr($action, 5);
            if (str_starts_with($sub, 'language ')) {
                $lang = substr($sub, 9);

                return t('bulk action: language (%s)', $lang === 'default' ? t('default') : $lang);
            }
            $bulkMap = [
                'shown' => 'bulk action: shown',
                'hidden' => 'bulk action: hidden',
                'moved to trash' => 'bulk action: moved to trash',
                'published' => 'bulk action: published',
                'back to draft' => 'bulk action: back to draft',
                'category' => 'bulk action: category',
            ];
            if (isset($bulkMap[$sub])) {
                return t($bulkMap[$sub]);
            }
        }
        if (preg_match('/^settings edited \(([^)]+)\)$/', $action, $m) === 1) {
            $tab = Modules\Settings::TABS[$m[1]] ?? $m[1];

            return t('settings edited (%s)', t($tab));
        }
        if (str_starts_with($action, 'lift ')) {
            $reason = substr($action, 5);

            return t('suppression lifted (%s)', t($reason));
        }
        if (str_starts_with($action, 'preklad-')) {
            return t('translation (%s)', substr($action, 8));
        }

        return t($action);
    }

    /**
     * Formats stored machine tokens and structured English detail strings in tl_change_log.description
     * for the active admin language without modifying stored data. Free-form user titles pass through unchanged.
     */
    public static function detailLabel(string $module, string $action, string $description): string
    {
        if ($description === '') {
            return '';
        }
        if ($module === 'settings' && isset(Modules\Settings::TABS[$description])) {
            return t(Modules\Settings::TABS[$description]);
        }
        if (str_starts_with($description, 'invitation, account: ')) {
            return t('invitation, account: %s', substr($description, strlen('invitation, account: ')));
        }
        if (str_starts_with($description, 'link sent, account: ')) {
            return t('link sent, account: %s', substr($description, strlen('link sent, account: ')));
        }
        if ($module === 'signed_in' || $action === 'two_step_on') {
            $authMap = [
                'password' => 'password',
                'passkey' => 'passkey',
                'two-step' => 'two-step sign-in',
                'second step: wrong code' => 'second step: wrong code',
                'handoff' => 'site switch',
                'central' => 'central sign-in',
            ];
            if (isset($authMap[$description])) {
                return t($authMap[$description]);
            }
        }
        if ($action === 'fleet_kit' && ($description === 'on' || $description === 'off')) {
            return t($description);
        }
        if ($action === 'accessibility_statement') {
            if (str_starts_with($description, 'created: ')) {
                return t('created: %s', substr($description, strlen('created: ')));
            }
            if (str_starts_with($description, 'updated: ')) {
                return t('updated: %s', substr($description, strlen('updated: ')));
            }
        }
        if ($action === 'password_change' && preg_match('/^(\d+) connection tokens revoked$/', $description, $m) === 1) {
            return t('%d connection tokens revoked', (int) $m[1]);
        }
        if ($action === 'claude_sites' && preg_match('/^(\d+) site\(s\)$/', $description, $m) === 1) {
            return t('%d site(s)', (int) $m[1]);
        }
        if (($action === 'auto_block' || $action === 'auto_revoke') && preg_match('/^(.+) – not used for (\d+) days \(last activity ([^)]+)\)$/', $description, $m) === 1) {
            return t('%s – not used for %d days (last activity %s)', $m[1], (int) $m[2], $m[3]);
        }
        if ($action === 'expired' && preg_match('/^(.+) – true until (.+)$/', $description, $m) === 1) {
            return t('%s – true until %s', $m[1], $m[2]);
        }

        return $description;
    }

    /**
     * A restore or a deletion of a backup: the change log and the events (type backup.restored | backup.deleted). A restore replaces the
     * tables, so this is written AFTER it – into the restored change log, where the person can still find it.
     */
    public static function backup(App $app, string $module, string $action, string $file): void
    {
        self::write($app, $module, $action, basename($file));
        try {
            \Talea\Core\Events::record($app->db(), $action === 'backup_restore' ? 'backup.restored' : 'backup.deleted', 'info', $action === 'backup_restore' ? t('Backup %s was restored.', basename($file)) : t('Backup %s was deleted.', basename($file)), ['file' => basename($file)]);
        } catch (\Throwable) {
            // like the change log: recording must not break the action
        }
    }

    /** $detail: what does not fit the description (#149: the whole instructions for Claude before and after, as JSON). */
    public static function write(App $app, string $module, string $action, string $description = '', string $reason = '', string $detail = ''): void
    {
        try {
            $user = $app->auth()->user();
            $app->db()->insert('change_log', [
                'created_at' => date('Y-m-d H:i:s'), 'user_id' => $user['user_id'] ?? null, 'user_name' => (string) ($user['name'] ?? '') ?: (string) ($user['username'] ?? ''),
                'via' => mb_substr((string) ($app->auth()->connection()['name'] ?? ''), 0, 100), // a change made by Claude names its connection
                'module' => mb_substr($module, 0, 30), 'action' => mb_substr($action, 0, 40), 'description' => mb_substr($description, 0, 255),
            ] + ($reason !== '' ? ['reason' => mb_substr($reason, 0, 255)] : []) + ($detail !== '' ? ['detail' => $detail] : []));
            if (random_int(1, 100) === 1) {
                $app->db()->run('DELETE FROM {change_log} WHERE created_at < NOW() - INTERVAL 180 DAY');
            }
        } catch (\Throwable) {
            // the log must not break the action it records (e.g. before the migration runs, the table does not exist yet)
        }
    }
}
