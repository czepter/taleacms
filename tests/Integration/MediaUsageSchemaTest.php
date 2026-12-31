<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Db;
use Talea\Core\MediaStaging;
use Talea\Core\MediaUsage;
use Talea\Core\OwnerClone;
use Talea\Tests\Support\DatabaseTestCase;

/**
 * Every column that could name a Media file is read by the usage finder, holds older versions, or is named here with the
 * reason it does not keep a file. A new column fails this test until somebody decides; a file only an unread column names
 * would be proposed for deletion, and Media has no trash.
 */
#[CoversClass(MediaUsage::class)]
final class MediaUsageSchemaTest extends DatabaseTestCase
{
    /** Columns that keep no file, by the reason: reason => "table.column …". */
    private const array NOT_READ = [
        'the library itself' => 'media.description media.image_path media.thumb_path',
        'history and logs: nothing shows or restores the file from them' => 'agent_journal.row_key agent_journal.after_row agent_runs.summary agent_runs.links
            change_log.description change_log.reason change_log.detail events.message events.data fact_history.old_value fact_history.new_value look_versions.summary news_revisions.title page_revisions.title
            notice_log.fields',
        'instructions and notes for Claude and the team, not content' => 'agent_schedules.text notebook.text draft_comments.quote draft_comments.text',
        'the work list: the files of a request are its attachments' => 'requests.text requests.about request_messages.text request_messages.links',
        'what visitors, customers and other people sent, and replies drafted for one of them' => 'bookings.note bookings.source reservations.note reservations.source reservations.page_path
            enquiries.page enquiries.topic enquiries.landing_page enquiries.campaign enquiries.data enquiries.suggested_reply enquiries.note enquiries.offer_items form_links.consent
            subscribers.source subscribers.campaign subscribers.landing_page subscribers.sync_error subscribers.consent_text subscribers.consent_page google_reviews.comment google_reviews.reply',
        'queues of messages already composed from content' => 'mail.subject mail.body mail.error newsletter_queue.error subscription_queue.error webhook_deliveries.url webhook_deliveries.body
            webhook_deliveries.error connector_queue.payload connector_queue.last_error',
        'connections, accounts and hosts' => 'api_tokens.allowed_sites connectors.client_id connectors.secret connectors.access_token connectors.refresh_token connectors.scopes connectors.config connectors.last_error connector_log.error
            handoff_tokens.context handoff_tokens.target_host handoff_tokens.landing oauth_clients.redirect_uris oauth_codes.allowed_sites oauth_codes.redirect_uri user_passkeys.credential_id user_passkeys.public_key user_passkeys.rp_id users.password users.totp_secret users.totp_backup_codes
            pages.password_hash role.description role.modules site_domains.host',
        'derived from content or counted' => 'news.search_text pages.search_text collection_items.search_text broken_links.url indexnow_urls.address jobs.last_error mcp_uploads.filename monthly_reports.data
            not_found.path not_found.referrer search_stats.key search_stats.page stats_campaigns.campaign stats_conversions.path stats_pages.path web_vitals.path',
        'words for search engines and lists' => 'news.title news.image_caption news.keywords news.seo_title news.seo_description news.focus_keywords news.robots news.breadcrumb_title news.share_title
            news.share_description pages.title pages.description pages.seo_title pages.focus_keywords pages.robots pages.breadcrumb_title pages.share_title pages.share_description
            collection_items.name collection_items.seo_title collection_items.focus_keywords collection_items.robots collection_items.breadcrumb_title collection_items.share_title
            collection_items.share_description newsletters.subject fleet_kits.summary',
        'numbers, rules and addresses of pages' => 'collections.schema_org newsletters.news_ids popups.rules site_parts.pages experiments.goal_target redirects.from_path pages.import_source',
        'a blueprint holds names, questions and rules, never content' => 'blueprints.manifest',
        'other sites: of the fleet console, or what a site import or transfer reports' => 'fleet_sites.url fleet_sites.heartbeat fleet_sites.accepted fleet_sites.reminders sites.card_summary sites.import_error
            sites.import_people sites.transfer_error',
    ];

    /** Columns read by the finder that a transfer to another owner does not rewrite, with the reason. */
    private const array NOT_REWRITTEN = [
        'media_usage.media_id' => 'a number: OwnerClone::copyMedia renumbers it',
        'requests.attachments' => 'numbers: OwnerClone::copyMedia renumbers them',
        'fleet_kits.manifest' => 'a published snapshot whose hash is announced to the sites',
    ];

    /** Owner tables that stay with their owner when a site moves to another one, with the reason. */
    private const array OWNER_NOT_MOVED = [
        'users' => 'accounts stay: the people of the site are found again by e-mail',
        'agent_journal' => 'the undo sessions belong to the source owner\'s connections',
    ];

    /** @return list<string> "table.column" of every column long enough for a media path */
    private function textColumns(): array
    {
        $db = $this->db();
        $like = "LIKE 'tl!_%' ESCAPE '!'";
        $sql = $this->isSqlite()
            ? "SELECT m.name AS t, p.name AS c, p.type AS d, NULL AS l FROM sqlite_master m JOIN pragma_table_info(m.name) p WHERE m.type = 'table' AND m.name {$like}"
            : 'SELECT table_name AS t, column_name AS c, data_type AS d, character_maximum_length AS l FROM information_schema.columns WHERE table_schema = '
                . ($this->isPostgres() ? 'current_schema()' : 'DATABASE()') . " AND table_name {$like}";
        $columns = [];
        foreach ($db->pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $type = strtolower((string) $r['d']);
            $length = (int) ($r['l'] ?? (preg_match('/\((\d+)\)/', $type, $m) ? $m[1] : 0));
            $type = (string) preg_replace('/\(.*/', '', $type);
            // SQLite calls a moment "datetime_text": not a text
            if (!preg_match('/date|time/', $type) && (preg_match('/text|json|blob/', $type) || (str_contains($type, 'char') && $length >= 200))) {
                $columns[] = substr((string) $r['t'], strlen($db->prefix)) . '.' . $r['c'];
            }
        }

        return $columns;
    }

    /** @return list<string> */
    private static function read(array $sources): array
    {
        $read = [];
        foreach ($sources as $source) {
            foreach ($source[4] as $column) {
                $read[] = $source[1] . '.' . $column;
            }
        }

        return $read;
    }

    public function testEveryTextColumnIsReadOrNamedWithAReason(): void
    {
        $columns = $this->textColumns();
        $this->assertContains('pages.build', $columns, 'the columns of the schema were found');
        $read = [...self::read(MediaUsage::sources()), ...self::read(MediaUsage::olderSources())];
        $left = preg_split('/\s+/', implode(' ', self::NOT_READ), -1, PREG_SPLIT_NO_EMPTY);

        $this->assertSame([], array_values(array_diff($columns, $read, $left)), 'read it in Core\MediaUsage, or name it in NOT_READ with the reason');
        $this->assertSame([], array_values(array_diff($left, $columns)), 'NOT_READ names only columns the schema has');
        $this->assertSame([], array_values(array_intersect($left, $read)), 'a column is not both read and left out');
        foreach (array_diff($read, $columns) as $column) {
            [$table, $name] = explode('.', $column);
            $this->assertContains($name, $this->db()->columns($table), "{$column} exists");
        }
    }

    /** A file approved by use (the job deletes what no published content names) must be a file the finder sees as used. */
    public function testWhatPublishesAWaitingFileAlsoKeepsIt(): void
    {
        $read = self::read(MediaUsage::sources());
        foreach ((new \ReflectionClassConstant(MediaStaging::class, 'PUBLISHED'))->getValue() as $table => [$content]) {
            preg_match_all('/\b[a-z_]+\b/', str_replace('CONCAT_WS', '', $content), $columns);
            foreach ($columns[0] as $column) {
                $this->assertContains($table . '.' . $column, $read);
            }
        }
    }

    public function testATransferCopiesTheFilesOfEveryPlaceOfTheSite(): void
    {
        $missing = [];
        foreach ([...self::read(MediaUsage::sources()), ...self::read(MediaUsage::olderSources())] as $place) {
            [$table, $column] = explode('.', $place);
            $moved = (in_array($table, Db::OWNER_TABLES, true) ? OwnerClone::OWNER_CONTENT : OwnerClone::CONTENT)[$table] ?? [];
            if (!in_array($column, $moved, true) && !isset(self::NOT_REWRITTEN[$place]) && !isset(self::OWNER_NOT_MOVED[$table])) {
                $missing[] = $place;
            }
        }
        $this->assertSame([], $missing);
    }
}
