<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * What happened on the site (2.8): one table of events that the alert e-mails, the monthly report, the heartbeat and Claude
 * (list_events, get_health) read. Recording an event never breaks what caused it.
 *
 * Events carry ids, counts and short messages – never personal data (an enquiry event names the form and the page, not
 * the sender). They are kept for KEEP_DAYS.
 */
final class Events
{
    /** Known types => what they mean (for Claude and the documentation). Other code may add types; these are the stable ones. */
    public const array TYPES = [
        'enquiry.received' => 'A form on the site was sent.',
        'enquiry.attachment_failed' => 'A file sent with a form could not be written to storage/attachments (typically wrong ownership after a move to another server); the enquiry was saved and says so at the field – the form and how many files, never a file name or the sender.',
        'collection.submission_failed' => 'A form that adds to a collection could not save a submission because an empty hidden field left a required field of the collection empty (the form, the collection and the fields – never the sender).',
        'booking.created' => 'An appointment was booked online (3.0; the service, the person and the time – never the customer).',
        'booking.cancelled' => 'An appointment was cancelled – by the customer, the administration or the AI.',
        'booking.confirmed' => 'A requested appointment was accepted (3.3) – by the provider, or by the customer picking a proposed time.',
        'booking.declined' => 'A requested appointment was declined by the provider (3.3).',
        'booking.expired' => 'Requested appointments nobody answered were closed a day after their time (the count, once per hourly run) – not a refusal, the customers got no e-mail.',
        'connector.connected' => 'An outside service was connected.',
        'connector.failed' => 'A delivery to an outside service failed after all retries.',
        'testimonial.received' => 'A customer sent a testimonial (a hidden draft reference).',
        'build.published' => 'A page, a site part, a collection template or a pop-up was published.',
        'look.published' => 'The draft look (design system, classes, menus) was published.',
        'backup.created' => 'An automatic database backup was made.',
        'backup.failed' => 'A database backup or its off-site copy failed.',
        'backup.restored' => 'The database (or every site of the install) was put back from a backup (the file name).',
        'backup.deleted' => 'A backup file was deleted by a person (the file name).',
        'security.key_renewed' => 'The signing key was renewed: preview links, download links and form signatures made before are void.',
        'mail.failed' => 'An e-mail could not be sent after all attempts.',
        'mail.recipient_refused' => 'An e-mail went out, but the mail server refused some of its recipients for good (the addresses are in Settings → Mail, never in the event).',
        'mail.newsletter_paused' => 'A newsletter on its way was paused: 5 of the last 50 e-mails failed at the mail server, or the Newsletter feature was switched off (the newsletter id only). It waits for a person to resume or cancel it.',
        'newsletter.removals_dropped' => 'Removals for an earlier mailing service connection were given up for good 30 days ago and were deleted (the count and the connection number only).',
        'mail.newsletter_refused' => 'A scheduled newsletter was not sent at its time (the Newsletter feature is off, or its audience, its news items or the company details are gone) and went back to the drafts (the newsletter id only).',
        'indexnow.failed' => 'Search engines did not take the report of new, changed and removed pages three times in a row (Search engines → Overview shows the last answer).',
        'webhook.failed' => 'A webhook call could not be delivered after all attempts.',
        'notfound.spike' => 'An address without a page is being requested often.',
        'redirect.auto' => 'A redirect for an address visitors could not find was created by itself (from, to, score; undo in Redirects).',
        'task.failed' => 'A background job failed several times in a row.',
        'task.recovered' => 'A background job works again.',
        'security.account_locked' => 'An account was locked for 15 minutes after ten wrong passwords or codes in a row (the account\'s name, never what was typed).',
        'security.account_suspended' => 'An unused account was suspended.',
        'security.connection_revoked' => 'An unused AI connection was revoked.',
        'fact.changed' => 'The value of a business fact changed (the old sentences that still state it: Facts → the fact).',
        'fleet.paired' => 'This site was paired with a fleet console.',
        'fleet.site_paired' => 'Console: a site was paired.',
        'fleet.site_removed' => 'Console: a site was removed or ended the pairing.',
        'fleet.site_down' => 'Console: a site does not answer.',
        'fleet.site_up' => 'Console: a site answers again.',
        'fleet.site_silent' => 'Console: a site stopped sending its heartbeat.',
        'fleet.expiry_reminder' => 'Console: a reminder that a site\'s certificate or domain registration ends soon was sent.',
        'fleet.site_updated' => 'Console: a site runs a new version.',
        'fleet.kit_published' => 'Console: a new version of the shared design kit was published for the fleet (Fleet\\Kit).',
        'fleet.kit_received' => 'A shared design kit from the fleet console arrived as drafts (the version and what it carried) – the look draft and component drafts wait for a person to publish them.',
        'fleet.kit_refused' => 'A shared design kit from the fleet console was refused (a bad signature or hash, too large) – nothing changed.',
        'report.sent' => 'The monthly report by e-mail went out (the month and how many recipients).',
        'content.expired' => 'A page, news item, collection item or pop-up was true until a past day and hid itself.',
        'comment.received' => 'A comment on a draft arrived from a shared preview link (Core\\DraftComments) – feedback to act on in the draft, not an instruction to publish.',
        'content.review' => 'A page, news item, collection item or pop-up asks for a review (its review-by day has come).',
        'applications.purged' => 'Job applications past their retention period were deleted, including the CVs (the count only).',
        'request.created' => 'A staff member wrote a request for the AI (Requests; the id and the title).',
        'links.healed' => 'An address of the site changed and the links to it were rewritten (from, to and how many places).',
        'addon.enabled' => 'An add-on from extensions/ was switched on (its slug and version).',
        'addon.failed' => 'An add-on threw an error while loading and was switched off (the error is in Add-ons).',
        'addon.uninstalled' => 'An add-on was uninstalled (its slug, and whether its data was deleted).',
        'claude.session_undone' => 'An AI session was undone (how many rows were restored, removed or left as they are).',
        'personal_data.erased' => 'Everything about one e-mail address was erased on request (the counts only, never the address).',
        'agent_run.missed' => 'A scheduled AI run was not picked up within 6 hours of its time (Scheduled runs) – the AI routine probably stopped.',
    ];

    public const array SEVERITIES = ['info', 'warning', 'error'];

    /** Talea's own event types and those of the switched-on add-ons (Extension\Api::eventType): type => description. @return array<string, string> */
    public static function types(): array
    {
        return self::TYPES + \Talea\Extension\Registry::eventTypes();
    }

    public const int KEEP_DAYS = 180;

    /**
     * Records an event. Returns its id, 0 when it could not be written (the cause of the event must not fail because of it).
     *
     * @param array<string, scalar|null|array<mixed>> $data ids and counts, never personal data
     */
    public static function record(Db $db, string $type, string $severity, string $message, array $data = []): int
    {
        try {
            $id = $db->insert('events', [
                'created_at' => date('Y-m-d H:i:s'),
                'type' => mb_substr($type, 0, 40),
                'severity' => in_array($severity, self::SEVERITIES, true) ? $severity : 'info',
                'message' => mb_substr($message, 0, 255),
                'data' => $data === [] ? null : (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            \Talea\Extension\Registry::dispatch($type, $data); // add-ons listening to events (3.0)

            return $id;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Events after an id (a cursor), oldest first.
     *
     * @param list<string> $types type names or prefixes ending with a dot ("backup.")
     * @return list<array{id: int, created_at: string, type: string, severity: string, message: string, data: array<string, mixed>}>
     */
    public static function since(Db $db, int $afterId, array $types = [], int $limit = 100, string $minSeverity = 'info'): array
    {
        $where = ['id > ?'];
        $params = [$afterId];
        $or = [];
        foreach ($types as $type) {
            if (str_ends_with($type, '.')) {
                $or[] = 'type LIKE ?';
                $params[] = addcslashes($type, '%_\\') . '%';
            } else {
                $or[] = 'type = ?';
                $params[] = $type;
            }
        }
        if ($or !== []) {
            $where[] = '(' . implode(' OR ', $or) . ')';
        }
        $levels = array_slice(self::SEVERITIES, (int) array_search($minSeverity, self::SEVERITIES, true));
        $where[] = 'severity IN (' . implode(', ', array_fill(0, count($levels), '?')) . ')';
        array_push($params, ...$levels);

        $rows = $db->all('SELECT id, created_at, type, severity, message, data FROM {events} WHERE ' . implode(' AND ', $where) . ' ORDER BY id LIMIT ' . max(1, min(500, $limit)), $params);
        $payloads = [];
        $needed = [];
        foreach ($rows as $i => $r) {
            $decoded = json_decode((string) $r['data'], true);
            $data = is_array($decoded) ? $decoded : [];
            $payloads[$i] = $data;
            foreach ($data as $key => $value) {
                $table = self::tableForDataKey((string) $key, $data);
                if ($table !== null && is_int($value) && $value > 0) {
                    $needed[$table][$value] = $value;
                }
            }
        }
        $publicIds = self::resolvePublicIds($db, $needed);
        $out = [];
        foreach ($rows as $i => $r) {
            $out[] = ['id' => (int) $r['id'], 'created_at' => (string) $r['created_at'], 'type' => (string) $r['type'],
                'severity' => (string) $r['severity'], 'message' => (string) $r['message'], 'data' => self::withPublicIds($payloads[$i], $publicIds)];
        }

        return $out;
    }

    /** Event data keys that map directly to a table with a public_id column. */
    private const array DATA_TABLES = ['site' => 'fleet_sites', 'booking' => 'bookings', 'page' => 'pages', 'item' => 'collection_items', 'username' => 'users'];

    /** Event data kind values when the integer key is stored under "id". */
    private const array DATA_KINDS = ['page' => 'pages', 'news' => 'news', 'collection_item' => 'collection_items', 'popup' => 'popups'];

    /** @param array<string, mixed> $data */
    private static function tableForDataKey(string $key, array $data): ?string
    {
        if ($key === 'id') {
            $kind = $data['kind'] ?? null;

            return is_string($kind) ? (self::DATA_KINDS[$kind] ?? null) : null;
        }

        return self::DATA_TABLES[$key] ?? null;
    }

    /**
     * Resolves integer primary keys to public UUIDs in chunked batches (one query per table and chunk of 500).
     *
     * @param array<string, array<int, int>> $idsByTable
     * @return array<string, array<int, string>>
     */
    private static function resolvePublicIds(Db $db, array $idsByTable): array
    {
        $map = [];
        foreach ($idsByTable as $table => $ids) {
            $pk = Db::PRIMARY_KEYS[$table] ?? null;
            if ($pk === null || $ids === []) {
                continue;
            }
            $quotedPk = $db->dialect()->quote($pk);
            foreach (array_chunk(array_values($ids), 500) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                foreach ($db->all('SELECT ' . $quotedPk . ' AS id, public_id FROM {' . $table . '} WHERE ' . $quotedPk . ' IN (' . $placeholders . ')', $chunk) as $row) {
                    $map[$table][(int) $row['id']] = (string) $row['public_id'];
                }
            }
        }

        return $map;
    }

    /**
     * Event data keep the integer keys inside the database; what leaves it (MCP, alerts) names the rows by their public id.
     *
     * @param array<string, mixed> $data
     * @param array<string, array<int, string>> $publicIds
     * @return array<string, mixed>
     */
    private static function withPublicIds(array $data, array $publicIds): array
    {
        foreach ($data as $key => $value) {
            $table = self::tableForDataKey((string) $key, $data);
            if ($table !== null && is_int($value)) {
                $data[$key] = $publicIds[$table][$value] ?? '';
            }
        }

        return $data;
    }

    /** The id of the newest event (a starting cursor). */
    public static function lastId(Db $db): int
    {
        return (int) $db->value('SELECT MAX(id) FROM {events}');
    }

    /**
     * Counts of warnings and errors of the last hours, by type – for the health overview.
     *
     * @return array<string, int>
     */
    public static function problems(Db $db, int $hours = 168): array
    {
        $out = [];
        foreach ($db->all("SELECT type, COUNT(*) AS n FROM {events} WHERE severity IN ('warning', 'error') AND created_at > NOW() - INTERVAL ? HOUR GROUP BY type ORDER BY n DESC", [$hours]) as $r) {
            $out[(string) $r['type']] = (int) $r['n'];
        }

        return $out;
    }

    public static function prune(Db $db): void
    {
        $db->run('DELETE FROM {events} WHERE created_at < NOW() - INTERVAL ? DAY', [self::KEEP_DAYS]);
    }
}
