<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * "Waiting for you" (3.2): everything on the site that waits for a person – drafts and proposals from Claude and from
 * colleagues, and on a fleet console the certificates and domains that end soon. Home shows it (Admin\Kernel::desktop, views/admin/dashboard.php) and
 * Claude reads the same list with the MCP tool list_pending_review. Only the kinds the person may open are listed, and
 * only kinds with something in them.
 */
final class PendingReview
{
    /** kind => [label, the admin section that opens it (Module::IDENT)] – in the order the dashboard shows them */
    public const array KINDS = [
        'booking_requests' => ['Booking requests waiting for your answer', 'bookings'],
        'requests_done' => ['Requests the AI finished – review the drafts', 'requests'],
        'page_drafts' => ['Pages with unpublished changes', 'pages'],
        'draft_comments' => ['Unresolved comments on drafts', 'pages'],
        'news_drafts' => ['News drafts to publish', 'news'],
        'hidden_items' => ['Hidden collection items changed in the last 30 days', 'collections'],
        'waiting_files' => ['Files from the AI waiting for approval', 'media'],
        'proposed_hours' => ['Proposed exceptions to the opening hours', 'business'],
        'notebook_proposals' => ['Notebook notes the AI proposed', 'notebook'],
        'part_drafts' => ['Site parts with unpublished changes', 'parts'],
        'look_draft' => ['Unpublished changes of the look', 'appearance'],
        'fleet_expiry' => ['Certificates and domains of the fleet that expire soon', 'fleet'],
    ];

    /** How many example titles one kind carries. */
    public const int EXAMPLES = 5;

    /** Hidden collection items count as waiting this many days after their last change. */
    public const int ITEM_DAYS = 30;

    /** A request Claude finished waits for the requester's review this many days. */
    public const int REQUEST_DAYS = 14;

    /**
     * What waits for the signed-in person.
     *
     * @param array<string, string> $modules the sections the person may open (Admin\Kernel::modules(): ident => class)
     * @return list<array{kind: string, label: string, count: int, url: string, examples: list<string>}> url is relative to the site (admin.php?…)
     */
    public static function all(App $app, array $modules): array
    {
        $out = [];
        foreach (self::KINDS as $kind => [$label, $module]) {
            if (!isset($modules[$module])) {
                continue;
            }
            try {
                $found = self::find($app, $kind);
            } catch (\Throwable) {
                $found = null; // a table from a newer migration that has not run yet must not break the dashboard
            }
            if ($found !== null && $found[0] > 0) {
                $out[] = ['kind' => $kind, 'label' => $label, 'count' => $found[0], 'url' => $found[1], 'examples' => array_slice($found[2], 0, self::EXAMPLES)];
            }
        }

        return $out;
    }

    /**
     * One kind: [count, admin URL, example titles].
     *
     * @return array{0: int, 1: string, 2: list<string>}|null
     */
    private static function find(App $app, string $kind): ?array
    {
        $db = $app->db();
        $fetchLimit = ' LIMIT ' . (self::EXAMPLES + 1);
        $titles = fn (array $rows, string $column): array => array_values(array_map(fn (array $r): string => (string) $r[$column], $rows));

        switch ($kind) {
            case 'booking_requests':
                if (!Booking::isOn($app->settings())) {
                    return null;
                }

                // the service and the time only, never the customer (Claude reads this list too)
                $rows = BookingRequests::waiting($db, self::EXAMPLES + 1);
                $count = count($rows) > self::EXAMPLES ? BookingRequests::waitingCount($db) : count($rows);

                return [$count, 'admin.php?module=bookings&status=pending&view=all',
                    array_map(fn (array $b): string => $b['service'] . ' · ' . format_date((string) $b['starts_at'], true), array_slice($rows, 0, self::EXAMPLES))];
            case 'requests_done':
                // marked done with a note from Claude: the requester reviews the drafts it links
                $where = "FROM {requests} r WHERE r.status = 'done' AND r.done_at >= NOW() - INTERVAL " . self::REQUEST_DAYS . ' DAY'
                    . " AND EXISTS (SELECT 1 FROM {request_messages} m WHERE m.request_id = r.id AND m.sender = 'claude')";
                $rows = $db->all('SELECT r.title ' . $where . ' ORDER BY r.done_at DESC' . $fetchLimit);
                $count = count($rows) > self::EXAMPLES ? (int) $db->value('SELECT COUNT(*) ' . $where) : count($rows);

                return [$count, 'admin.php?module=requests&status=done', $titles(array_slice($rows, 0, self::EXAMPLES), 'title')];
            case 'page_drafts':
                $where = 'FROM {pages} WHERE build_draft IS NOT NULL AND deleted_at IS NULL';
                $rows = $db->all('SELECT title ' . $where . ' ORDER BY updated_at DESC' . $fetchLimit);
                $count = count($rows) > self::EXAMPLES ? (int) $db->value('SELECT COUNT(*) ' . $where) : count($rows);

                return [$count, 'admin.php?module=pages', $titles(array_slice($rows, 0, self::EXAMPLES), 'title')];
            case 'draft_comments':
                $counts = DraftComments::unresolvedCounts($db);
                if ($counts === []) {
                    return null;
                }
                arsort($counts);
                $names = $db->pairs('SELECT page_id, title FROM {pages} WHERE deleted_at IS NULL AND page_id IN (' . implode(',', array_map(intval(...), array_keys($counts))) . ')');
                $counts = array_intersect_key($counts, $names);
                $examples = array_map(fn (int $id, int $n): string => $names[$id] . ' (' . $n . ')', array_keys($counts), $counts);

                return [array_sum($counts), 'admin.php?module=pages', $examples];
            case 'news_drafts':
                // drafts an editor can publish: recent ones, and those of news authors whatever their age (they wait for an editor)
                $auth = $app->auth();
                if (!$auth->isAdmin() && !$auth->isEditor()) {
                    return null; // an author's drafts wait for an editor, not for the author
                }
                $where = 'FROM {news} c WHERE c.visible = FALSE AND c.deleted_at IS NULL' . $auth->articleScope('c.')
                    . ' AND (COALESCE(c.edited_at, c.published_at) >= NOW() - INTERVAL ' . self::ITEM_DAYS . ' DAY OR ' . \Talea\Admin\Modules\News::AWAITING_PUBLICATION . ')';
                $rows = $db->all('SELECT c.title ' . $where . ' ORDER BY COALESCE(c.edited_at, c.published_at) DESC' . $fetchLimit);
                $count = count($rows) > self::EXAMPLES ? (int) $db->value('SELECT COUNT(*) ' . $where) : count($rows);

                return [$count, 'admin.php?module=news&status=drafts', $titles(array_slice($rows, 0, self::EXAMPLES), 'title')];
            case 'hidden_items':
                // hidden and not scheduled: a draft of an item (Claude's, a testimonial that arrived, a colleague's)
                $where = 'FROM {collection_items} p JOIN {collections} k ON k.collection_id = p.collection_id WHERE p.visible = FALSE AND p.deleted_at IS NULL AND p.publish_at IS NULL'
                    . ' AND COALESCE(p.updated_at, p.created_at) >= NOW() - INTERVAL ' . self::ITEM_DAYS . ' DAY';
                $rows = $db->all('SELECT p.name, k.name AS collection, k.public_id AS collection_public_id ' . $where . ' ORDER BY COALESCE(p.updated_at, p.created_at) DESC' . $fetchLimit);
                $collections = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['collection_public_id'], $rows)));
                if (count($rows) <= self::EXAMPLES) {
                    $count = count($rows);
                    $singleCollection = count($collections) === 1 ? $collections[0] : null;
                } elseif (count($collections) >= 2) {
                    $count = (int) $db->value('SELECT COUNT(*) ' . $where);
                    $singleCollection = null;
                } else {
                    $totals = $db->one('SELECT COUNT(*) AS n, COUNT(DISTINCT p.collection_id) AS cols ' . $where) ?? [];
                    $count = (int) ($totals['n'] ?? 0);
                    $singleCollection = (int) ($totals['cols'] ?? 0) === 1 ? $collections[0] : null;
                }

                return [$count, $singleCollection !== null ? 'admin.php?module=collections&action=items&id=' . $singleCollection : 'admin.php?module=collections',
                    array_map(fn (array $r): string => $r['name'] . ' (' . $r['collection'] . ')', array_slice($rows, 0, self::EXAMPLES))];
            case 'waiting_files':
                if (!$app->auth()->canPublish()) {
                    return null; // approving makes a file public: whoever may publish does it (Core\MediaStaging)
                }
                $rows = $db->all('SELECT name, image_path FROM {media} WHERE staged_at IS NOT NULL ORDER BY media_id DESC' . $fetchLimit);
                $count = count($rows) > self::EXAMPLES ? MediaStaging::count($db) : count($rows);

                return [$count, 'admin.php?module=media&waiting=1',
                    array_map(fn (array $r): string => $r['name'] !== '' ? (string) $r['name'] : basename((string) $r['image_path']), array_slice($rows, 0, self::EXAMPLES))];
            case 'proposed_hours':
                $proposed = Hours::proposed($db);

                return [count($proposed), 'admin.php?module=business#proposed-hours', array_map(Hours::describe(...), $proposed)];
            case 'notebook_proposals':
                $rows = $db->all('SELECT title FROM {notebook} WHERE proposal = TRUE ORDER BY updated_at DESC' . $fetchLimit);
                $count = count($rows) > self::EXAMPLES ? (int) $db->value('SELECT COUNT(*) FROM {notebook} WHERE proposal = TRUE') : count($rows);

                return [$count, 'admin.php?module=notebook', $titles(array_slice($rows, 0, self::EXAMPLES), 'title')];
            case 'part_drafts':
                $rows = $db->all('SELECT type, language, variant, name FROM {site_parts} WHERE build_draft IS NOT NULL ORDER BY updated_at DESC');

                return [count($rows), 'admin.php?module=parts', array_map(fn (array $r): string => t(\Talea\Builder\SiteParts::TYPES[$r['type']][0] ?? (string) $r['type'])
                    . ($r['variant'] !== '' ? ' – ' . ($r['name'] !== '' ? $r['name'] : $r['variant']) : '') . ($r['language'] !== '' ? ' (' . strtoupper((string) $r['language']) . ')' : ''), $rows)];
            case 'fleet_expiry':
                $soon = \Talea\Fleet\Expiry::soon(\Talea\Fleet\Console::overview($db, time()), time());

                return [count($soon), 'admin.php?module=fleet&action=calendar', $soon];
            case 'look_draft':
                $summary = Look::hasDraft($app->settings()) ? Look::summary($db, $app->settings()) : [];

                return [count($summary), 'admin.php?module=appearance', $summary];
        }

        return null;
    }
}
