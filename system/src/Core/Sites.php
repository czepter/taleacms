<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The owner's sites (multisite, docs/specs/multisite.md): one row per site in the owner table {sites}, each with its table prefix.
 * Site 1 uses the owner prefix; a further site gets its own (prefixFor()). With TALEA_MULTISITE off there is only site 1.
 */
final class Sites
{
    use SiteHandoff;

    public const array STATUSES = ['live', 'paused', 'archived', 'trashed'];

    /**
     * A site's own tables a clone does not take along: content and structure are copied, never visitors' personal data or logs
     * (enquiries, requests, bookings, subscribers, members, consents), histories, counters, queues, sessions or the job state (stats_* too).
     */
    private const array NOT_CLONED = [
        'migrations', 'jobs', 'web_vitals', 'ip_checks', 'mail', 'webhook_deliveries', 'connector_queue', 'newsletter_queue', 'subscription_queue',
        'member_sessions', 'member_tokens', 'enquiries', 'requests', 'request_messages', 'bookings', 'booking_proposals', 'reservations', 'subscribers', 'members',
        'member_group_links', 'consents', 'change_log', 'events', 'not_found', 'search_stats', 'monthly_reports', 'form_links',
        'document_downloads', 'draft_comments', 'notice_log', 'connector_log', 'google_reviews', 'broken_links', 'import_map', 'agent_runs',
        'form_steps', 'fleet_pairing', 'connectors', 'agent_schedules', 'fleet_sites', 'suppressions', 'newsletter_starts', 'indexnow_urls', // external connections: a copy would act in the clone's name
    ];

    /**
     * What a transfer between owners (Core\SiteTransfer) does not copy: the queues, the sessions and links of visitors, the throttling counters and
     * the migration state. Everything else – visitors' data, the change log, the statistics, the connections – moves with the business.
     */
    public const array TRANSFER_SKIP = ['migrations', 'jobs', 'mail', 'webhook_deliveries', 'connector_queue', 'newsletter_queue', 'subscription_queue', 'member_sessions', 'member_tokens', 'ip_checks', 'suppressions', 'newsletter_starts', 'indexnow_urls'];

    /** A host name that is not verified after this many days is removed (the sites_cleanup job). */
    public const int UNVERIFIED_DAYS = 14;

    /** A trashed site is dropped for good after this many days. */
    public const int TRASH_DAYS = 30;

    /** The seconds a handoff link lives. */
    public const int HANDOFF_SECONDS = 60;

    /** Multisite is switched on by the environment (TALEA_MULTISITE); off, the install is one site and nothing here is consulted. */
    public static function enabled(): bool
    {
        return Config::flag('MULTISITE', false);
    }

    /**
     * The site that answers to this host (lower-case, no port), with the matched domain's flags and the host the site prefers.
     * null = no such domain. With several owners (TALEA_OWNERS) the domains of every set-up owner are read in one query – a host is
     * unique in the whole install – and the result names the owner's prefix; without, only this owner's.
     *
     * @return array{site_id: int, public_id: string, prefix: string, owner_prefix: string, owner_status: string, owner_public_id: string, status: string, transferring: bool, redirect_to_site_id: ?int, is_primary: bool, redirect_to_primary: bool, primary_host: ?string, ready: bool, verified: bool, kind: string, template: ?string}|null
     */
    public static function resolve(Db $db, string $host): ?array
    {
        $multiOwner = Owners::enabled();
        $allOwners = $multiOwner ? Owners::all($db) : [];
        $owners = $multiOwner ? array_map('strval', array_column(array_filter($allOwners, fn (array $o): bool => $o['ready_at'] !== null), 'prefix')) : [$db->ownerPrefix];
        $statuses = array_column($allOwners, 'status', 'prefix');
        $publicIds = array_column($allOwners, 'public_id', 'prefix');
        $selects = [];
        foreach ($owners as $i => $owner) {
            $o = $db->forOwner($owner);
            $sites = $db->dialect()->quote($o->table('sites'));
            $domains = $db->dialect()->quote($o->table('site_domains'));
            $selects[] = 'SELECT ' . $i . ' AS owner_idx, s.site_id, s.public_id, s.prefix, s.status, s.transfer_to, s.redirect_to_site_id, s.ready_at, s.template, d.host, d.is_primary, d.redirect_to_primary, d.verified_at, d.kind,
                (SELECT p.host FROM ' . $domains . ' p WHERE p.site_id = s.site_id AND p.is_primary = TRUE ORDER BY p.domain_id LIMIT 1) AS primary_host
             FROM ' . $domains . ' d JOIN ' . $sites . ' s ON s.site_id = d.site_id WHERE d.host = ?';
        }
        $rows = $db->all(implode(' UNION ALL ', $selects), array_fill(0, count($selects), $host));
        // a verified row beats an unverified one of another owner (a client may add a name it does not own yet); then the owner's order
        usort($rows, fn (array $a, array $b): int => [$a['verified_at'] === null, (int) $a['owner_idx']] <=> [$b['verified_at'] === null, (int) $b['owner_idx']]);
        $r = $rows[0] ?? null;

        return $r === null ? null : [
            'site_id' => (int) $r['site_id'], 'public_id' => (string) $r['public_id'], 'prefix' => (string) $r['prefix'], 'owner_prefix' => $owners[(int) $r['owner_idx']], 'owner_status' => (string) ($statuses[$owners[(int) $r['owner_idx']]] ?? 'live'), 'owner_public_id' => $owners[(int) $r['owner_idx']] === $db->installPrefix ? '' : (string) ($publicIds[$owners[(int) $r['owner_idx']]] ?? ''), 'status' => (string) $r['status'], 'transferring' => $r['transfer_to'] !== null,
            'redirect_to_site_id' => $r['redirect_to_site_id'] === null ? null : (int) $r['redirect_to_site_id'],
            'host' => (string) $r['host'], 'is_primary' => (bool) $r['is_primary'], 'redirect_to_primary' => (bool) $r['redirect_to_primary'], 'primary_host' => $r['primary_host'] === null ? null : (string) $r['primary_host'], 'ready' => $r['ready_at'] !== null,
            'verified' => $r['verified_at'] !== null || ($owners[(int) $r['owner_idx']] === $db->installPrefix && Domains::envVerified($host)), 'kind' => (string) $r['kind'], 'template' => $r['template'] === null ? null : (string) $r['template'], // the site template waiting for an administrator's first visit
        ];
    }

    /**
     * Why an archive (Core\SiteImport) cannot be imported INTO THIS SITE now, or null. That import empties the owner tables (media, components, facts),
     * which would delete the other sites' files and the rows they share: so it is allowed only while the install has one site. The way for
     * an archive with several sites is a NEW site (Core\SiteImports), which only adds to those tables.
     */
    public static function importRefusal(Db $db): ?string
    {
        if (self::enabled() && (int) $db->value("SELECT COUNT(*) FROM {sites} WHERE status <> 'trashed'") > 1) {
            return 'Importing an archive here would replace the media, components and facts every site uses. Import it as a new site instead: Sites, Import a Talea archive.';
        }

        return null;
    }

    /** Gives site 1 the host of a site address as its primary domain (multisite switched on for the first time); returns the host, null when the address has none. */
    public static function addFirstDomain(Db $db, string $siteUrl): ?string
    {
        $host = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));
        if ($host === '') {
            return null;
        }
        $db->insert('site_domains', ['site_id' => 1, 'host' => $host, 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s')]);

        return $host;
    }

    /** @var array<string, int> memo of currentId(): table prefix => site_id */
    private static array $current = [];

    /** Bumped whenever sites.status or a site's maintenance setting is written so in-process memos (e.g. site switcher) see the change immediately. */
    private static int $statusGeneration = 0;

    /** Monotonic counter incremented when any site's effective status may have changed in this process. */
    public static function statusGeneration(): int
    {
        return self::$statusGeneration;
    }

    /** Marks in-process effective-status memos stale (called on sites.status and maintenance writes). */
    public static function touchStatus(): void
    {
        self::$statusGeneration++;
    }

    /**
     * Effective visibility status of a site: live only when neither sites.status pauses/archives/trashes it
     * nor the site's own maintenance setting is active.
     */
    public static function effectiveStatus(string $siteStatus, bool $maintenance): string
    {
        return $siteStatus === 'live' && $maintenance ? 'paused' : $siteStatus;
    }

    /**
     * Effective visibility status (site_id => status) for a list of rows from {sites}, reading the maintenance
     * setting of every ready live site in one portable UNION ALL query (chunked for SQLite's compound-select limit).
     *
     * @param list<array<string, mixed>> $sites
     * @return array<int, string>
     */
    public static function effectiveStatuses(Db $db, array $sites): array
    {
        $selects = [];
        foreach ($sites as $s) {
            $ready = array_key_exists('ready', $s) ? (bool) $s['ready'] : ($s['ready_at'] ?? null) !== null;
            if (!$ready || (string) $s['status'] !== 'live') {
                continue;
            }
            $table = $db->dialect()->quote($db->forSite((string) $s['prefix'])->table('settings'));
            $selects[] = 'SELECT ' . (int) $s['site_id'] . " AS site_id, value FROM {$table} WHERE name = 'maintenance'";
        }
        $maintenance = [];
        foreach (array_chunk($selects, 100) as $chunk) {
            foreach ($db->all(implode(' UNION ALL ', $chunk)) as $row) {
                $maintenance[(int) $row['site_id']] = (string) $row['value'] === '1';
            }
        }
        $out = [];
        foreach ($sites as $s) {
            $id = (int) $s['site_id'];
            $out[$id] = self::effectiveStatus((string) $s['status'], $maintenance[$id] ?? false);
        }

        return $out;
    }

    /** The number of the site a connection works on (its prefix in {sites}); 1 for the owner's prefix and while the registry does not exist; an unregistered further prefix throws. */
    public static function currentId(Db $db): int
    {
        if (isset(self::$current[$db->prefix])) {
            return self::$current[$db->prefix];
        }
        if ($db->prefix === $db->ownerPrefix || !$db->tableExists('sites')) {
            return 1;
        }
        $id = $db->value('SELECT site_id FROM {sites} WHERE prefix = ?', [$db->prefix]);
        if ($id === null || $id === false) {
            // fail closed: a further prefix without a registry row must never see site 1's own rows
            throw new \RuntimeException('No site is registered for the table prefix ' . $db->prefix . '.');
        }

        return self::$current[$db->prefix] = (int) $id;
    }

    /** Forgets the memo of currentId() (tests that build and drop sites). */
    public static function forgetCurrent(): void
    {
        self::$current = [];
        self::touchStatus();
    }

    /**
     * SQL condition for a shared owner table (components, facts): the rows of the current site and those shared with every site
     * (site_id IS NULL). The number is an integer from currentId(), so it is written into the SQL.
     */
    public static function visible(Db $db, string $alias = ''): string
    {
        $column = ($alias !== '' ? $alias . '.' : '') . 'site_id';

        return '(' . $column . ' IS NULL OR ' . $column . ' = ' . self::currentId($db) . ')';
    }

    /**
     * The site numbers a person is limited to (roles per site: `users.sites_limited` and the rows of `user_sites`), or null = every site:
     * multisite off, nobody signed in, an administrator (the owner's administrators and the operators' rows always have every site) or a
     * person who is not limited. A limited person with no rows works on no site: "unlimited" is never derived from an empty list.
     *
     * @param array<string, mixed>|null $user a row of {users}
     * @return list<int>|null
     */
    public static function limitedTo(Db $db, ?array $user): ?array
    {
        if (!self::enabled() || $user === null || (int) ($user['admin'] ?? -1) === Auth::ADMIN || empty($user['sites_limited'])) {
            return null;
        }

        return array_map('intval', array_column($db->all('SELECT site_id FROM {user_sites} WHERE user_id = ?', [(int) $user['user_id']]), 'site_id'));
    }

    /**
     * Is the site being moved to another owner (Core\SiteTransfer)? Anything written to it now would be lost after the copy, so the one door every
     * way into a site by its number passes – MCP `site`, the sign-in handoff, cron – asks this. null = free; else the refusal.
     */
    public static function transferRefusal(Db $owner, int $siteId, bool $translate = false): ?string
    {
        // the old site (transfer_to) and the new one still being filled (transfer_by) are both off limits: a change now is lost or leaves the move stuck
        if ($owner->value('SELECT 1 FROM {sites} WHERE site_id = ? AND (transfer_to IS NOT NULL OR transfer_by IS NOT NULL)', [$siteId]) === null) {
            return null;
        }

        return $translate ? t('This site is being moved to another owner.') : 'This site is being moved to another owner.';
    }

    /** May this person work on that site? @param array<string, mixed>|null $user */
    public static function allows(Db $db, ?array $user, int $siteId): bool
    {
        $limit = self::limitedTo($db, $user);

        return $limit === null || in_array($siteId, $limit, true);
    }

    /** May this person work on the site $db is the connection of? A signed-in person who may not is treated as signed out (Auth::user, Mcp\Server). @param array<string, mixed>|null $user */
    public static function allowsHere(Db $db, ?array $user): bool
    {
        $limit = self::limitedTo($db, $user);

        return $limit === null || in_array(self::currentId($db), $limit, true);
    }

    /**
     * Sets whether a person is limited to some sites and which. The rows of a site in the trash are kept (the person has them again when the
     * site is restored; the list on screen does not show them); $keepTrashed false clears every row (an administrator needs none).
     *
     * @param list<int> $siteIds site numbers
     */
    public static function setUserSites(Db $db, int $userId, array $siteIds, bool $limited, bool $keepTrashed = true): void
    {
        $db->update('users', ['sites_limited' => $limited], ['user_id' => $userId]);
        $db->run('DELETE FROM {user_sites} WHERE user_id = ?' . ($keepTrashed ? " AND site_id IN (SELECT site_id FROM {sites} WHERE status <> 'trashed')" : ''), [$userId]);
        foreach (array_unique(array_map('intval', $siteIds)) as $id) {
            if ($db->value('SELECT 1 FROM {user_sites} WHERE user_id = ? AND site_id = ?', [$userId, $id]) === null) {
                $db->insert('user_sites', ['user_id' => $userId, 'site_id' => $id]);
            }
        }
    }

    /** The environment's whole number (TALEA_MAX_SITES, TALEA_MAX_OWNERS), 0 = no limit. */
    public static function limit(string $name): int
    {
        return max(0, (int) Config::env($name));
    }

    /**
     * Sites of the whole install that are not in the trash, over every owner (an owner that is not set up yet counts its first site).
     * The limit is the install's, so this counts across owners on purpose; it is only compared with a number, never listed.
     */
    public static function installCount(Db $db): int
    {
        $count = 0;
        foreach (Owners::enabled() ? Owners::all($db) : [['prefix' => $db->ownerPrefix, 'ready_at' => 'x']] as $o) {
            $count += $o['ready_at'] === null ? 1 : (int) $db->forOwner((string) $o['prefix'])->value("SELECT COUNT(*) FROM {sites} WHERE status <> 'trashed'");
        }

        return $count;
    }

    /** Why one more site may not be made (TALEA_MAX_SITES), or null. */
    public static function limitRefusal(Db $db): ?string
    {
        $max = self::limit('MAX_SITES');

        return $max > 0 && self::installCount($db) >= $max ? t('The limit of %d sites for this installation is reached. Delete a site or ask the operator to raise the limit.', $max) : null;
    }

    /** The host to send people to: the primary one, else the first that answers (a verified host, then the preview one); null while the site has none. */
    public static function primaryHost(Db $db, int $siteId): ?string
    {
        $host = $db->value('SELECT host FROM {site_domains} WHERE site_id = ? ORDER BY CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END, is_primary DESC, domain_id LIMIT 1', [$siteId]);

        return $host === null || $host === false ? null : (string) $host;
    }

    /** The primary domain host of $siteId (kind = 'domain' and is_primary = TRUE), or null when the site has none yet. */
    public static function primaryDomainHost(Db $db, int $siteId): ?string
    {
        if (!$db->tableExists('site_domains')) {
            return null;
        }
        $host = $db->value("SELECT host FROM {site_domains} WHERE site_id = ? AND kind = 'domain' AND is_primary = TRUE ORDER BY domain_id LIMIT 1", [$siteId]);

        return $host === null || $host === false ? null : (string) $host;
    }

    /** The host of the request without its port, lower-case. */
    public static function requestHost(Request $request): string
    {
        return strtolower((string) preg_replace('/:\d+$/', '', (string) ($request->serverValues()['HTTP_HOST'] ?? '')));
    }

    /** Scheme and host of the request's address with another host in it (the port of the request is kept): "https://www.example.com". */
    public static function originOn(Request $request, string $host): string
    {
        preg_match('/:\d+$/', (string) ($request->serverValues()['HTTP_HOST'] ?? ''), $port);

        return ($request->isHttps() ? 'https://' : 'http://') . $host . ($port[0] ?? '');
    }

    /**
     * Table prefix of the site numbered $n: "tl_" for site 1, "tl2_", "tl3_" … after it. It never starts with the owner prefix, so a
     * LIKE 'tl\_%' (backups, Db::tablesSize()) does not catch another site's tables.
     */
    public static function prefixFor(string $ownerPrefix, int $n): string
    {
        if ($n <= 1) {
            return $ownerPrefix;
        }
        if (!preg_match('/^[a-z][a-z0-9]*_$/', $ownerPrefix)) {
            throw new \RuntimeException('Further sites need a table prefix of letters and digits ending in "_" (now "' . $ownerPrefix . '").');
        }

        return substr($ownerPrefix, 0, -1) . $n . '_';
    }

    /**
     * Every site, site 1 first. Before the registry exists (an install that has not run the migration yet) only site 1.
     *
     * @return list<array{site_id: int, prefix: string, status: string}>
     */
    public static function all(Db $db): array
    {
        if (!$db->tableExists('sites')) {
            return [['site_id' => 1, 'prefix' => $db->ownerPrefix, 'status' => 'live']];
        }

        return array_map(
            fn (array $r): array => ['site_id' => (int) $r['site_id'], 'prefix' => (string) $r['prefix'], 'status' => (string) $r['status']],
            $db->all('SELECT site_id, prefix, status FROM {sites} ORDER BY site_id'),
        );
    }

    /** @return list<string> table prefixes, the owner's (site 1) first */
    public static function prefixes(Db $db): array
    {
        return array_column(self::all($db), 'prefix');
    }

    /**
     * Registers a further site (paused: not public yet) and returns its prefix. Its tables come from the next Migrator::migrate(), its
     * settings (and with $clone its content) from provision(); until then ready_at is NULL. Mail transport settings are copied only when
     * $mailSource explicitly names a ready site of this owner; sender address and name always stay empty.
     */
    public static function add(Db $db, string $name, string $slug, int $source = 1, bool $clone = false, string $sourceOwner = '', int $lookParent = 0, int $mailSource = 0): string
    {
        // the next number whose prefix has no tables yet: after restoring an older backup or on a database shared with something else
        // the tables of a site that is not registered may still exist, and a new site must not take them over
        $n = (int) $db->value('SELECT MAX(site_id) FROM {sites}') + 1;
        while ($db->dialect()->dumpTables($db->pdo(), $prefix = self::prefixFor($db->ownerPrefix, $n)) !== []) {
            $n++;
        }
        self::forgetCurrent(); // a dropped site's prefix may be handed out again with a new number
        $db->insert('sites', ['name' => $name, 'slug' => $slug, 'prefix' => $prefix, 'status' => 'paused', 'source_site_id' => $source, 'source_owner' => $sourceOwner, 'clone' => $clone,
            'look_parent_id' => $lookParent > 0 ? $lookParent : null, 'mail_source_site_id' => $mailSource > 0 ? $mailSource : null, 'created_at' => date('Y-m-d H:i:s')]);

        return $prefix;
    }

    /**
     * Whether $user may manage mail credentials on $siteId of this owner (and thus copy them into a new site).
     * Requires administrator rights, access to that site, and an active, ready, non-transferring site of this owner.
     *
     * @param array<string, mixed>|null $user a row of {users}
     */
    public static function canManageMail(Db $db, ?array $user, int $siteId): bool
    {
        if ($user === null || (int) ($user['admin'] ?? -1) !== Auth::ADMIN || !self::allows($db, $user, $siteId)) {
            return false;
        }
        $row = $db->one('SELECT site_id, status, ready_at, transfer_to, transfer_by FROM {sites} WHERE site_id = ?', [$siteId]);

        return $row !== null && $row['ready_at'] !== null && $row['status'] !== 'trashed' && $row['transfer_to'] === null && $row['transfer_by'] === null;
    }

    /** Whether a ready site of this owner has SMTP sending configured (mail_mode = smtp and non-empty smtp_host). */
    public static function hasSmtpSettings(Db $owner, string $prefix): bool
    {
        $site = $owner->forSite($prefix);
        if (!$site->tableExists('settings')) {
            return false;
        }
        $pair = $site->pairs("SELECT name, value FROM {settings} WHERE name IN ('mail_mode', 'smtp_host')");

        return ($pair['mail_mode'] ?? '') === 'smtp' && trim((string) ($pair['smtp_host'] ?? '')) !== '';
    }

    /**
     * Sites of this owner whose SMTP transport settings $user may copy into a new site: ready, not trashed, not being moved,
     * accessible to $user (administrator with rights on that site), and configured for SMTP sending.
     *
     * @param array<string, mixed>|null $user a row of {users}
     * @return list<array{site_id: int, public_id: string, name: string}>
     */
    public static function mailSources(Db $db, ?array $user): array
    {
        if ($user === null || (int) ($user['admin'] ?? -1) !== Auth::ADMIN) {
            return [];
        }
        $out = [];
        foreach (self::overview($db, false) as $s) {
            $siteId = (int) $s['site_id'];
            if (!$s['ready'] || $s['status'] === 'trashed' || ($s['transfer_to'] ?? null) !== null || ($s['transfer_by'] ?? null) !== null) {
                continue;
            }
            if (!self::allows($db, $user, $siteId) || !self::hasSmtpSettings($db, (string) $s['prefix'])) {
                continue;
            }
            $out[] = ['site_id' => $siteId, 'public_id' => (string) $s['public_id'], 'name' => $s['name'] !== '' ? (string) $s['name'] : (string) $s['slug']];
        }

        return $out;
    }

    /**
     * Validates a chosen mail-source site public id for $user in this owner.
     *
     * @param array<string, mixed>|null $user a row of {users}
     * @return array{0: array<string, mixed>|null, 1: string|null} [site row or null, untranslated error or null]
     */
    public static function checkMailSource(Db $db, ?array $user, string $publicId): array
    {
        $row = $publicId !== '' ? $db->byPublicId('sites', $publicId) : null;
        if ($row === null || !self::canManageMail($db, $user, (int) $row['site_id'])) {
            return [null, 'Choose a site whose e-mail settings you may manage.'];
        }
        if (!self::hasSmtpSettings($db, (string) $row['prefix'])) {
            return [null, 'The chosen site has no SMTP settings to copy.'];
        }

        return [$row, null];
    }

    /**
     * Copies only the SMTP transport settings (Settings::MAIL_TRANSPORT) from $mailSourceSiteId of the same owner into $new.
     * Sender address, sender name and reply-to are never copied and stay empty. Returns false when the source is no longer eligible.
     */
    public static function copyMailTransport(Db $owner, Db $new, int $mailSourceSiteId, int $newSiteId): bool
    {
        if ($mailSourceSiteId <= 0 || $mailSourceSiteId === $newSiteId) {
            return false;
        }
        $sourceRow = $owner->one('SELECT site_id, prefix, status, ready_at, transfer_to, transfer_by FROM {sites} WHERE site_id = ?', [$mailSourceSiteId]);
        if ($sourceRow === null || $sourceRow['ready_at'] === null || $sourceRow['status'] === 'trashed' || $sourceRow['transfer_to'] !== null || $sourceRow['transfer_by'] !== null) {
            return false;
        }
        $sourcePrefix = (string) $sourceRow['prefix'];
        if ($sourcePrefix === $new->prefix) {
            return false;
        }
        $source = $owner->forSite($sourcePrefix);
        $marks = implode(', ', array_fill(0, count(Settings::MAIL_TRANSPORT), '?'));
        $rows = $source->pairs('SELECT name, value FROM {settings} WHERE name IN (' . $marks . ')', Settings::MAIL_TRANSPORT);
        if (($rows['mail_mode'] ?? '') !== 'smtp' || trim((string) ($rows['smtp_host'] ?? '')) === '') {
            return false;
        }
        foreach ($rows as $name => $value) {
            $new->upsert('settings', ['name' => (string) $name, 'value' => (string) $value], ['name']);
        }
        foreach (['mail_from', 'mail_from_name', 'mail_reply_to', 'mail_reply_to_name'] as $identity) {
            $new->delete('settings', ['name' => $identity]);
        }

        return true;
    }

    /** Display name of the site this site adopted its SMTP settings from, or null when mail was set up separately. */
    public static function mailSourceName(Db $db): ?string
    {
        if (!self::enabled() || !$db->tableExists('sites') || !in_array('mail_source_site_id', $db->columns('sites'), true)) {
            return null;
        }
        $row = $db->one('SELECT m.name, m.slug FROM {sites} s JOIN {sites} m ON m.site_id = s.mail_source_site_id WHERE s.site_id = ?', [self::currentId($db)]);
        if ($row === null) {
            return null;
        }

        return (string) ($row['name'] !== '' ? $row['name'] : $row['slug']);
    }

    /** Clears the adopted-mail marker on the current site once its administrator changes SMTP transport settings. */
    public static function clearMailSource(Db $db): void
    {
        if (!self::enabled() || !$db->tableExists('sites') || !in_array('mail_source_site_id', $db->columns('sites'), true)) {
            return;
        }
        $db->update('sites', ['mail_source_site_id' => null], ['site_id' => self::currentId($db)]);
    }

    /** A free address slug for a site name ("main", "main-2" …). */
    public static function freeSlug(Db $db, string $name): string
    {
        $base = substr(slugify($name) ?: 'site', 0, 50);
        for ($slug = $base, $n = 2; $db->value('SELECT 1 FROM {sites} WHERE slug = ?', [$slug]) !== null; $n++) {
            $slug = $base . '-' . $n;
        }

        return $slug;
    }

    /**
     * The host as the domains table keeps it (lower-case, no port, scheme or path), or null when it is not a host name. With $publicName
     * (a name a client adds) an IP address and a one-word name ("localhost", "intranet") are refused too: they are no names to verify.
     */
    public static function normalizeHost(string $input, bool $publicName = false): ?string
    {
        $host = strtolower(trim($input));
        if (preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $host) !== 1) {
            return null;
        }
        if ($publicName && (!str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false || preg_match('/^[0-9.]+$/', $host) === 1)) {
            return null;
        }

        return $host;
    }

    /**
     * The sites for the Sites area, site 1 first: the row, its domains (primary first) and, with $sizes, the bytes its tables take.
     *
     * @return list<array<string, mixed>>
     */
    public static function overview(Db $db, bool $sizes = true): array
    {
        $sites = $db->all('SELECT * FROM {sites} WHERE transfer_by IS NULL ORDER BY site_id'); // the new site of a move is the operator's business until it is done
        $domains = [];
        foreach ($db->all('SELECT * FROM {site_domains} ORDER BY is_primary DESC, domain_id') as $d) {
            $domains[(int) $d['site_id']][] = $d;
        }
        foreach ($sites as &$site) {
            $site['domains'] = $domains[(int) $site['site_id']] ?? [];
            $site['ready'] = $site['ready_at'] !== null;
            $site['bytes'] = $sizes && $site['ready'] ? $db->forSite((string) $site['prefix'])->tablesSize() : 0;
        }

        return $sites;
    }

    /** Sites that cron has to set up: registered, not ready, not in the trash. @return list<array<string, mixed>> */
    public static function pending(Db $db): array
    {
        return $db->all("SELECT * FROM {sites} WHERE ready_at IS NULL AND status <> 'trashed' AND import_error = '' ORDER BY site_id"); // an import that failed waits for a person
    }

    /** Prefixes of the sites that are set up (the owner's first); what the cron loop runs. @return list<string> */
    public static function readyPrefixes(Db $db): array
    {
        return array_map('strval', array_column($db->all('SELECT prefix FROM {sites} WHERE ready_at IS NOT NULL ORDER BY site_id'), 'prefix'));
    }

    /**
     * The other sites that are set up and not in the trash, keyed by prefix (empty with one site or while multisite is off). The key is the
     * prefix because it is unique and a site name is not: two sites named alike must both be counted. For what lives once per owner but
     * is used per site (the media clean-up reads more sites than these: Core\MediaUsage).
     *
     * @return array<string, array{site_id: int, name: string, db: Db}>
     */
    public static function otherReady(Db $db): array
    {
        if (!self::enabled() || !$db->tableExists('sites')) {
            return [];
        }
        $others = [];
        foreach ($db->all("SELECT site_id, name, prefix FROM {sites} WHERE ready_at IS NOT NULL AND status <> 'trashed' AND prefix <> ? ORDER BY site_id", [$db->prefix]) as $r) {
            $others[(string) $r['prefix']] = ['site_id' => (int) $r['site_id'], 'name' => (string) $r['name'], 'db' => $db->forSite((string) $r['prefix'])];
        }

        return $others;
    }

    /**
     * Cron: migrates the database (the new sites get their tables) and sets each pending site up. One failing site is reported and
     * retried on the next run; the others go on.
     *
     * @param array<string, mixed> $config the db part of config.php
     * @return list<string> one line per site
     */
    public static function provisionPending(Db $db, array $config): array
    {
        $pending = self::pending($db);
        if ($pending === []) {
            return [];
        }
        Migrator::migrate($config);
        $lines = [];
        foreach ($pending as $site) {
            try {
                if (($site['import_file'] ?? '') !== '') {
                    $lines[] = 'site ' . $site['prefix'] . ': ' . SiteImports::work($db, $site); // an archive: batches over several runs, ready when it is done
                    continue;
                }
                self::provision($db, $site);
                $lines[] = 'site ' . $site['prefix'] . ': ready';
            } catch (\Throwable $e) {
                ErrorReport::capture($e, 'error', ['tags' => ['job' => 'sites_provision']]);
                $lines[] = 'site ' . $site['prefix'] . ': error: ' . $e->getMessage();
            }
        }

        return $lines;
    }

    /**
     * Sets a migrated site up: the account settings of its source site (mail, AI, time zone, languages) and, for a clone, every table
     * of the source except logs, queues and counters, with the auto-numbers moved past the copied keys. Plain DML, so a run that fails
     * half-way is simply redone (it empties what it copies first); ready_at is set last. Components, facts and the other owner
     * tables are shared rows and are not copied.
     *
     * @param array<string, mixed> $site the row of {sites}
     */
    public static function provision(Db $db, array $site): void
    {
        self::forgetCurrent();
        $new = $db->forSite((string) $site['prefix']);
        if ($new->prefix === $db->ownerPrefix || !$new->tableExists('settings')) {
            throw new \RuntimeException('The tables of site ' . $site['prefix'] . ' do not exist yet: migrate first.');
        }
        // a copy of a site of another owner (an operator's doing, OwnerClone): the source is read from THAT owner's registry
        $sourceOwner = (string) ($site['source_owner'] ?? '');
        $cross = $sourceOwner !== '' && $sourceOwner !== $db->ownerPrefix;
        if ($cross && !OwnerClone::isKnownOwner($db, $sourceOwner)) {
            throw new \RuntimeException('The owner of the site to copy does not exist or is not set up.');
        }
        $sourceOwnerDb = $cross ? $db->forOwner($sourceOwner) : $db;
        $sourcePrefix = (string) ($sourceOwnerDb->value('SELECT prefix FROM {sites} WHERE site_id = ?', [(int) ($site['source_site_id'] ?? 1)]) ?? $sourceOwnerDb->ownerPrefix);
        $source = $sourceOwnerDb->forSite($sourcePrefix);
        if ($source->prefix === $new->prefix) {
            throw new \RuntimeException('A site cannot be made from itself.');
        }
        if (($site['transfer_by'] ?? null) !== null) {
            SiteTransfer::provision($db, $site, $new, $source, $sourceOwnerDb); // the whole step, domains and the source's trash included

            return;
        }
        if (!empty($site['clone'])) {
            if ($cross) {
                OwnerClone::copy($db, $new, $source, $sourceOwnerDb, $site, (int) ($site['source_site_id'] ?? 1));
            } else {
                self::copyTables($source, $new);
                self::copyOwnRows($db, $new, (int) ($site['source_site_id'] ?? 1), (int) $site['site_id']);
            }
            // an allow-list: only the settings that may move to another site (SiteExport::SETTINGS, with their language variants) and, inside
            // one owner, the non-mail account settings stay; the rest (mail credentials, sender identity, secrets, tokens, keys) is not copied.
            // Across owners the account settings (AI key, etc.) belong to the source owner and are never copied.
            foreach ($new->all('SELECT name FROM {settings}') as $r) {
                $name = (string) $r['name'];
                $base = (string) preg_replace('/_' . Language::TAG . '$/D', '', $name);
                $keep = in_array($name, SiteExport::SETTINGS, true) || (!$cross && in_array($name, Settings::ACCOUNT, true)) || ($base !== $name && in_array($base, Settings::PER_LANGUAGE, true));
                if ($name === 'site_url' || !$keep) {
                    $new->delete('settings', ['name' => $name]);
                }
            }
        } elseif (!$cross) {
            $marks = implode(', ', array_fill(0, count(Settings::ACCOUNT), '?'));
            foreach ($source->all('SELECT name, value FROM {settings} WHERE name IN (' . $marks . ')', Settings::ACCOUNT) as $r) {
                $new->upsert('settings', ['name' => $r['name'], 'value' => $r['value']], ['name']);
            }
        }
        if (!$cross && ($site['mail_source_site_id'] ?? null) !== null) {
            if (!self::copyMailTransport($db, $new, (int) $site['mail_source_site_id'], (int) $site['site_id'])) {
                $db->update('sites', ['mail_source_site_id' => null], ['site_id' => (int) $site['site_id']]);
            }
        }
        $db->update('sites', ['ready_at' => date('Y-m-d H:i:s')], ['site_id' => (int) $site['site_id']]);
        $primary = self::primaryDomainHost($db, (int) $site['site_id']);
        if ($primary !== null) {
            SiteUrl::syncForSite($db, (int) $site['site_id'], $primary, onlyWhenEmpty: true);
        }
        Domains::addPreview($db, (int) $site['site_id'], (string) $site['slug']);
        LookFamily::pushTo($db, $site); // a child made with a look parent takes its look now that its tables exist
    }

    /**
     * INSERT … SELECT of every copied table of $source into $new (parents first on PostgreSQL, checks off on MySQL and SQLite).
     * $nulled names columns that are copied as NULL (table => columns): the users of another owner, which the target's foreign keys
     * to its own {users} would refuse.
     *
     * $skip replaces the clone's list of tables left out (NOT_CLONED and the statistics): a transfer passes TRANSFER_SKIP. $mapped turns the user
     * numbers of a column into those of the target owner's users (table => column => [source user => target user, else 'NULL' or '0' for
     * a person with no counterpart]).
     *
     * @param array<string, list<string>> $nulled
     * @param list<string>|null $skip
     * @param array<string, array<string, array{map: array<int, int>, else: string}>> $mapped
     */
    public static function copyTables(Db $source, Db $new, array $nulled = [], ?array $skip = null, array $mapped = []): void
    {
        $dialect = $new->dialect();
        $tables = [];
        foreach ($dialect->dumpTables($new->pdo(), $source->prefix) as $real) {
            $table = substr($real, strlen($source->prefix));
            $left = $skip !== null ? in_array($table, $skip, true) : in_array($table, self::NOT_CLONED, true) || str_starts_with($table, 'stats_');
            if (!in_array($table, Db::OWNER_TABLES, true) && !in_array($table, Db::INSTALL_TABLES, true) && !$left && $new->tableExists($table)) {
                $tables[] = $table;
            }
        }
        $new->emptyTables(array_reverse($tables)); // what the migrations seeded; brings its own checks off and on
        [$before, $after] = $dialect->foreignKeysOff();
        array_map($new->run(...), $before);
        try {
            foreach ($tables as $table) {
                $names = array_values(array_intersect($new->columns($table), $source->columns($table)));
                $list = implode(', ', array_map($dialect->quote(...), $names));
                $select = implode(', ', array_map(function (string $c) use ($table, $nulled, $mapped, $dialect): string {
                    if (isset($mapped[$table][$c])) {
                        $m = $mapped[$table][$c];
                        $when = '';
                        foreach ($m['map'] as $from => $to) {
                            $when .= ' WHEN ' . (int) $from . ' THEN ' . (int) $to;
                        }

                        $else = $m['else'] === '0' ? '0' : 'NULL';

                        return $when === '' ? $else : 'CASE ' . $dialect->quote($c) . $when . ' ELSE ' . $else . ' END';
                    }

                    return in_array($c, $nulled[$table] ?? [], true) ? 'NULL' : $dialect->quote($c);
                }, $names));
                $new->run('INSERT INTO ' . $dialect->quote($new->table($table)) . ' (' . $list . ') SELECT ' . $select . ' FROM ' . $dialect->quote($source->table($table)));
            }
        } finally {
            array_map($new->run(...), $after);
        }
        $new->syncSequences(...$tables);
    }

    /** Columns of the copied tables that store a build (or one element) with component elements; the experiments' variant is a component too. */
    private const array BUILD_COLUMNS = ['pages' => ['build', 'build_draft'], 'site_parts' => ['build', 'build_draft'], 'popups' => ['build', 'build_draft'],
        'collections' => ['build', 'build_draft'], 'collection_templates' => ['build', 'build_draft'], 'build_revisions' => ['build'], 'experiments' => ['previous_build'], 'page_templates' => ['build']];

    /**
     * A clone's own rows of the shared tables: the source site's local components and facts (shared ones are not copied – the clone
     * sees them anyway) get new rows for the new site, and the component elements of the copied builds, the saved sections, the
     * versions and the experiments' variants point at the new copies. A component the source did not own (a shared one) keeps its number.
     * Runs again after a half-done run: the rows of an earlier try are removed first.
     */
    public static function copyOwnRows(Db $db, Db $new, int $sourceId, int $siteId, ?Db $from = null): void
    {
        $db->delete('components', ['site_id' => $siteId]);
        $db->delete('facts', ['site_id' => $siteId]);
        $ids = [];
        $own = ['component_id' => 1, 'public_id' => 1, 'site_id' => 1, 'id' => 1];
        // another owner's site ($from): its shared rows come along too, as the new site's own – nothing is linked across owners
        $scope = $from === null ? 'site_id = ?' : '(site_id = ? OR site_id IS NULL)';
        foreach (($from ?? $db)->all('SELECT * FROM {components} WHERE ' . $scope . ' ORDER BY component_id', [$sourceId]) as $row) {
            $ids[(int) $row['component_id']] = $db->insert('components', array_diff_key($row, $own) + ['site_id' => $siteId]);
        }
        $local = [];
        foreach (($from ?? $db)->all('SELECT * FROM {facts} WHERE ' . $scope . ' ORDER BY site_id IS NULL, id', [$sourceId]) as $row) {
            $key = $row['fact_key'] . '|' . $row['language'];
            if ($from !== null && isset($local[$key])) {
                continue; // the site's own fact wins over the shared one with the same key and language
            }
            $local[$key] = true;
            $db->insert('facts', array_diff_key($row, $own) + ['site_id' => $siteId]);
        }
        if ($ids === []) {
            return;
        }
        // the versions of a component and the forms placed in one are keyed by the component's number ('component:<id>', 'component:<id>|<element>')
        // (the copies' numbers are new, above every number there is, so a part is never moved twice)
        foreach ($new->all("SELECT DISTINCT part FROM {build_revisions} WHERE part LIKE 'component:%'") as $r) {
            if (preg_match('/^component:(\d+)$/D', (string) $r['part'], $m) === 1 && isset($ids[(int) $m[1]])) {
                $new->update('build_revisions', ['part' => 'component:' . $ids[(int) $m[1]]], ['part' => $r['part']]);
            }
        }
        foreach ($new->all("SELECT form_id, origin FROM {forms} WHERE origin LIKE 'component:%'") as $r) {
            if (preg_match('/^component:(\d+)(\|.*)$/Ds', (string) $r['origin'], $m) === 1 && isset($ids[(int) $m[1]])) {
                $new->update('forms', ['origin' => 'component:' . $ids[(int) $m[1]] . $m[2]], ['form_id' => (int) $r['form_id']]);
            }
        }
        $map = fn (string $table, mixed $id): string|int => $table === 'components' && isset($ids[(int) $id]) ? $ids[(int) $id] : (is_scalar($id) ? $id : '');
        $rewrite = function (Db $d, string $table, array $columns, string $kind) use ($map): void {
            $key = $d->primaryKey($table);
            foreach ($columns as $column) {
                foreach ($d->all('SELECT ' . implode(', ', array_map($d->dialect()->quote(...), array_merge($key, [$column]))) . ' FROM {' . $table . '} WHERE ' . $d->dialect()->quote($column) . " LIKE '%component%'") as $r) {
                    $json = SiteExport::mapReferences($kind, (string) $r[$column], $map);
                    if ($json !== (string) $r[$column]) {
                        $d->update($table, [$column => $json], array_intersect_key($r, array_flip($key)));
                    }
                }
            }
        };
        foreach (self::BUILD_COLUMNS as $table => $columns) {
            $rewrite($new, $table, $columns, 'build');
        }
        $rewrite($new, 'sections', ['element'], 'element');
        foreach ($ids as $newId) { // the copies refer to each other, too (only the copies: the source's own components keep their numbers)
            $row = (array) $db->one('SELECT build, build_draft FROM {components} WHERE component_id = ?', [$newId]);
            $db->update('components', array_map(fn (mixed $b): mixed => is_string($b) ? SiteExport::mapReferences('build', $b, $map) : $b, $row), ['component_id' => $newId]);
        }
        foreach ($new->all('SELECT experiment_id, variant_component_id FROM {experiments} WHERE variant_component_id IS NOT NULL') as $x) {
            if (isset($ids[(int) $x['variant_component_id']])) {
                $new->update('experiments', ['variant_component_id' => $ids[(int) $x['variant_component_id']]], ['experiment_id' => (int) $x['experiment_id']]);
            }
        }
    }

    /** Drops every table of a site's prefix (never the owner's) and returns how many there were. */
    public static function dropTables(Db $db, string $prefix): int
    {
        if ($prefix === $db->ownerPrefix || preg_match('/^[a-z][a-z0-9]*_$/', $prefix) !== 1) {
            throw new \InvalidArgumentException('Not the table prefix of a further site: ' . $prefix);
        }
        $tables = array_values(array_filter($db->dialect()->dumpTables($db->pdo(), $prefix), fn (string $t): bool => str_starts_with($t, $prefix)));
        foreach ($db->dialect()->dropTablesSql($tables) as $sql) {
            $db->run($sql);
        }

        return count($tables);
    }

    /**
     * Empties the site this connection works on: every table of its prefix except the migration log, and the settings unless $settings. The owner's
     * shared tables (users, media, components, facts), the site's row and its host names are never touched. Returns how many tables were emptied.
     */
    public static function emptyContent(Db $db, bool $settings): int
    {
        if ($db->prefix === $db->ownerPrefix || preg_match('/^[a-z][a-z0-9]*_$/', $db->prefix) !== 1) {
            throw new \InvalidArgumentException('Only a further site can be emptied.');
        }
        $keep = ['migrations', ...Db::OWNER_TABLES, ...Db::INSTALL_TABLES, ...($settings ? [] : ['settings'])];
        $tables = [];
        foreach ($db->dialect()->dumpTables($db->pdo(), $db->prefix) as $table) {
            $name = substr($table, strlen($db->prefix));
            if (str_starts_with($table, $db->prefix) && !in_array($name, $keep, true)) {
                $tables[] = $name;
            }
        }
        $db->emptyTables($tables);
        self::forgetCurrent();
        \Talea\Front\Cache::clearAll();

        return count($tables);
    }

    /** The owner job sites_cleanup: a site that has been in the trash for TRASH_DAYS loses its tables and its row (the domains go with it). */
    public static function cleanup(Db $db): string
    {
        $gone = 0;
        self::forgetCurrent();
        foreach ($db->all("SELECT site_id, prefix, public_id FROM {sites} WHERE status = 'trashed' AND site_id <> 1 AND trashed_at < NOW() - INTERVAL " . self::TRASH_DAYS . ' DAY') as $site) {
            self::dropTables($db, (string) $site['prefix']);
            $db->delete('components', ['site_id' => (int) $site['site_id']]); // its own rows of the shared tables; the number may be given out again
            $db->delete('facts', ['site_id' => (int) $site['site_id']]);
            LookFamily::detachChildren($db, (int) $site['site_id'], 'The parent site was deleted.');
            $db->delete('sites', ['site_id' => (int) $site['site_id']]);
            SiteImports::forget((string) $site['public_id']);
            $gone++;
        }
        // a host name that is still not verified after 14 days is let go, so a claim nobody follows up does not hold the name
        $expired = $db->run('DELETE FROM {site_domains} WHERE verified_at IS NULL AND created_at < ?', [date('Y-m-d H:i:s', time() - self::UNVERIFIED_DAYS * 86400)])->rowCount();

        return 'dropped ' . $gone . ($expired > 0 ? ', ' . $expired . ' unverified host name(s) expired' : '');
    }

    /** Renames a site and sets its state; an archived site may point at another site (301 to its primary host). Returns an error text, null = saved. */
    public static function save(Db $db, int $siteId, string $name, string $status, ?int $redirectTo): ?string
    {
        $name = trim(mb_substr($name, 0, 120));
        if ($name === '') {
            return 'Fill in the site name.';
        }
        if (!in_array($status, ['live', 'paused', 'archived'], true)) {
            return 'Choose a state for the site.';
        }
        $site = $db->one('SELECT * FROM {sites} WHERE site_id = ?', [$siteId]);
        if ($site === null || $site['status'] === 'trashed') {
            return 'The site does not exist.';
        }
        if (self::transferRefusal($db, $siteId) !== null) {
            return 'This site is being moved to another owner.';
        }
        if ($status === 'archived' && $redirectTo !== null && ($redirectTo === $siteId || $db->value("SELECT 1 FROM {sites} WHERE site_id = ? AND status <> 'trashed' AND ready_at IS NOT NULL", [$redirectTo]) === null)) {
            return 'Choose another site that is set up as the target.';
        }
        $db->update('sites', ['name' => $name, 'status' => $status, 'redirect_to_site_id' => $status === 'archived' ? $redirectTo : null], ['site_id' => $siteId]);
        self::touchStatus();
        if ($status === 'archived') {
            LookFamily::detachChildren($db, $siteId, 'The parent site was archived.');
        }
        \Talea\Front\Cache::clearAll(); // the Projects cards of the other sites show state and host

        return null;
    }

    /**
     * The hub card of a site (what the Projects element shows on the owner's other sites): a short summary, a media path and whether the
     * site is listed. A change clears every site's page cache, since the card shows on all of them. Returns an error text, null = saved.
     */
    public static function saveCard(Db $db, int $siteId, string $summary, string $image, bool $show): ?string
    {
        $summary = trim(mb_substr(trim($summary), 0, 300));
        $image = trim($image);
        if ($image !== '' && (preg_match('#^media/[A-Za-z0-9._/-]{1,240}$#', $image) !== 1 || str_contains($image, '..'))) {
            return 'Choose an image from the media library.';
        }
        if ($db->value("SELECT 1 FROM {sites} WHERE site_id = ? AND status <> 'trashed'", [$siteId]) === null) {
            return 'The site does not exist.';
        }
        if (self::transferRefusal($db, $siteId) !== null) {
            return 'This site is being moved to another owner.';
        }
        $db->update('sites', ['card_summary' => $summary, 'card_image' => $image, 'show_in_hub' => $show], ['site_id' => $siteId]);
        \Talea\Front\Cache::clearAll();

        return null;
    }

    /**
     * The cards of the owner's other sites for the Projects element: set up, live, listed in the hub and with a host name.
     *
     * @return list<array{name: string, summary: string, image: string, host: string}>
     */
    public static function hubCards(Db $db, int $exceptSiteId): array
    {
        $rows = $db->all("SELECT site_id, name, slug, card_summary, card_image FROM {sites} WHERE ready_at IS NOT NULL AND status = 'live' AND show_in_hub = TRUE AND site_id <> ? ORDER BY site_id", [$exceptSiteId]);
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): int => (int) $r['site_id'], $rows);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $hosts = [];
        foreach ($db->all('SELECT site_id, host FROM {site_domains} WHERE site_id IN (' . $placeholders . ') ORDER BY CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END, is_primary DESC, domain_id', $ids) as $d) {
            $siteId = (int) $d['site_id'];
            if (!isset($hosts[$siteId])) {
                $hosts[$siteId] = (string) $d['host'];
            }
        }
        $cards = [];
        foreach ($rows as $r) {
            $siteId = (int) $r['site_id'];
            if (isset($hosts[$siteId])) {
                $cards[] = ['name' => $r['name'] !== '' ? (string) $r['name'] : (string) $r['slug'], 'summary' => (string) $r['card_summary'], 'image' => (string) $r['card_image'], 'host' => $hosts[$siteId]];
            }
        }

        return $cards;
    }

    /** Puts a site into the trash (kept 30 days, then dropped); site 1 never. Returns an error text, null = done. */
    public static function trash(Db $db, int $siteId): ?string
    {
        if ($siteId === 1) {
            return 'The first site cannot be deleted.';
        }
        if (self::transferRefusal($db, $siteId) !== null) {
            return 'This site is being moved to another owner.';
        }
        self::forgetCurrent();
        $db->run("UPDATE {sites} SET status = 'trashed', trashed_at = ?, redirect_to_site_id = NULL WHERE site_id = ? AND status <> 'trashed'", [date('Y-m-d H:i:s'), $siteId]);
        $db->run("UPDATE {sites} SET redirect_to_site_id = NULL WHERE redirect_to_site_id = ?", [$siteId]);
        LookFamily::detachChildren($db, $siteId, 'The parent site was moved to the trash.');
        \Talea\Front\Cache::clearAll(); // the Projects cards of the other sites show state and host

        return null;
    }

    /** Takes a site out of the trash; it comes back paused and counts against TALEA_MAX_SITES again. Returns an error text, null = restored. */
    public static function restore(Db $db, int $siteId): ?string
    {
        if ($db->value("SELECT 1 FROM {sites} WHERE site_id = ? AND status = 'trashed'", [$siteId]) === null) {
            return null;
        }
        if (($limit = self::limitRefusal($db)) !== null) {
            return $limit;
        }
        self::forgetCurrent();
        $db->run("UPDATE {sites} SET status = 'paused', trashed_at = NULL WHERE site_id = ? AND status = 'trashed'", [$siteId]);

        return null;
    }

    /**
     * Adds a host to a site (the first one becomes primary and derives site_url only when site_url is empty and the host is verified).
     * With $verify the host starts unverified and gets a token (Core\Domains: it routes once the owner has shown it points here);
     * without, it is verified at once. Returns an error text, null = added.
     */
    public static function addDomain(Db $db, int $siteId, string $input, bool $verify = false, ?App $app = null): ?string
    {
        if (self::transferRefusal($db, $siteId) !== null) {
            return 'This site is being moved to another owner.';
        }
        $host = self::normalizeHost($input, $verify);
        if ($host === null) {
            return 'Enter a host name such as www.example.com – no http://, no port, no path.';
        }
        if (Domains::inPreviewZone($host)) {
            return 'This host name belongs to the installation\'s preview addresses. Use your own domain.';
        }
        if (Owners::hostTaken($db, $host)) {
            return 'This host name is already used by a site.';
        }
        $first = $db->value("SELECT 1 FROM {site_domains} WHERE site_id = ? AND kind = 'domain'", [$siteId]) === null;
        if ($first && SiteUrl::lockedForSite($db, $siteId) && $host !== SiteUrl::hostOf(SiteUrl::fromEnvironment())) {
            return SiteUrl::LOCKED_MESSAGE;
        }
        $db->insert('site_domains', ['site_id' => $siteId, 'host' => $host, 'is_primary' => $first, 'redirect_to_primary' => false,
            'verified_at' => $verify ? null : date('Y-m-d H:i:s'), 'token' => $verify ? Domains::newToken() : null, 'created_at' => date('Y-m-d H:i:s')]);
        if (!$verify) {
            Domains::dropUnverified($db, $host); // the name is proven now: another owner's earlier, unproven claim goes
        }
        if ($first && (!$verify || (Owners::isFirst($db) && Domains::envVerified($host)))) {
            SiteUrl::syncForSite($db, $siteId, $host, $app, 'primary host', onlyWhenEmpty: true);
        }
        \Talea\Front\Cache::clearAll(); // the Projects cards of the other sites show state and host

        return null;
    }

    /**
     * Removes a host; when it was the primary one, the oldest remaining verified host (else oldest host) takes over.
     * Updates site_url only when the promoted host is verified and site_url was empty or matched the removed primary
     * (never overwrites a diverged site_url, never writes from an unverified host). Returns an error text, null = removed.
     */
    public static function removeDomain(Db $db, int $siteId, int $domainId, string $currentHost, ?App $app = null): ?string
    {
        if (self::transferRefusal($db, $siteId) !== null) {
            return 'This site is being moved to another owner.';
        }
        $domain = $db->one("SELECT * FROM {site_domains} WHERE domain_id = ? AND site_id = ? AND kind = 'domain'", [$domainId, $siteId]);
        if ($domain === null) {
            return 'The host name does not exist.';
        }
        if (!empty($domain['is_primary']) && SiteUrl::lockedForSite($db, $siteId)) {
            return SiteUrl::LOCKED_MESSAGE;
        }
        if ($domain['host'] === $currentHost) {
            return 'This is the host name you are using right now – remove it from another one.';
        }
        $db->delete('site_domains', ['domain_id' => $domainId]);
        \Talea\Front\Cache::clearAll(); // the Projects cards of the other sites show state and host
        if ($domain['is_primary']) {
            $next = $db->one("SELECT domain_id, host, verified_at FROM {site_domains} WHERE site_id = ? AND kind = 'domain' ORDER BY CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END, domain_id LIMIT 1", [$siteId]);
            if ($next !== null) {
                $db->update('site_domains', ['is_primary' => true, 'redirect_to_primary' => false], ['domain_id' => (int) $next['domain_id']]);
                if (Domains::isVerified($db, $next)) {
                    $prefix = $siteId === 1 ? $db->ownerPrefix : (string) ($db->value('SELECT prefix FROM {sites} WHERE site_id = ?', [$siteId]) ?? '');
                    $siteDb = $prefix !== '' ? $db->forSite($prefix) : null;
                    $urlHost = $siteDb !== null && $siteDb->tableExists('settings')
                        ? SiteUrl::hostOf((string) ($siteDb->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''))
                        : '';
                    if ($urlHost === '' || $urlHost === (string) $domain['host']) {
                        SiteUrl::syncForSite($db, $siteId, (string) $next['host'], $app, 'primary host');
                    }
                }
            }
        }

        return null;
    }

    /** Makes a verified host the primary one of its site and derives site_url from it. Returns false when refused (missing, unverified or server-locked). */
    public static function makePrimary(Db $db, int $siteId, int $domainId, ?App $app = null): bool
    {
        $domain = $db->one("SELECT domain_id, host, verified_at FROM {site_domains} WHERE domain_id = ? AND site_id = ? AND kind = 'domain'", [$domainId, $siteId]);
        if ($domain === null || SiteUrl::lockedForSite($db, $siteId) || !Domains::isVerified($db, $domain)) {
            return false;
        }
        $db->run('UPDATE {site_domains} SET is_primary = CASE WHEN domain_id = ? THEN TRUE ELSE FALSE END, redirect_to_primary = CASE WHEN domain_id = ? THEN FALSE ELSE redirect_to_primary END WHERE site_id = ?', [$domainId, $domainId, $siteId]);
        SiteUrl::syncForSite($db, $siteId, (string) $domain['host'], $app, 'primary host');
        \Talea\Front\Cache::clearAll(); // the Projects cards of the other sites show state and host

        return true;
    }

    /**
     * Single-site installation (TALEA_MULTISITE off): sets site 1's primary host name and derives site_url from it.
     * Returns an error text, null = updated.
     */
    public static function setSinglePrimaryHost(Db $db, string $input, ?App $app = null): ?string
    {
        if (SiteUrl::lockedForSite($db, 1)) {
            return SiteUrl::LOCKED_MESSAGE;
        }
        $host = self::normalizeHost($input);
        if ($host === null) {
            return 'Enter a host name such as www.example.com – no http://, no port, no path.';
        }
        if (Domains::inPreviewZone($host)) {
            return 'This host name belongs to the installation\'s preview addresses. Use your own domain.';
        }
        $existing = $db->one("SELECT domain_id, verified_at FROM {site_domains} WHERE site_id = 1 AND host = ? AND kind = 'domain'", [$host]);
        if ($existing === null || $existing['verified_at'] === null) {
            if (self::hostHeldElsewhere($db, $host)) {
                return 'This host name is already used by a site.';
            }
        }
        if ($existing !== null) {
            if ($existing['verified_at'] === null) {
                $db->update('site_domains', ['verified_at' => date('Y-m-d H:i:s'), 'token' => null], ['domain_id' => (int) $existing['domain_id']]);
                self::dropUnverifiedInOtherOwners($db, $host);
            }
            self::makePrimary($db, 1, (int) $existing['domain_id'], $app);

            return null;
        }
        $domains = $db->all("SELECT domain_id, is_primary FROM {site_domains} WHERE site_id = 1 AND kind = 'domain' ORDER BY is_primary DESC, domain_id");
        if (count($domains) === 1) {
            $db->update('site_domains', ['host' => $host, 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s'), 'token' => null], ['domain_id' => (int) $domains[0]['domain_id']]);
            self::dropUnverifiedInOtherOwners($db, $host);
            SiteUrl::syncForSite($db, 1, $host, $app, 'primary host');
        } elseif ($domains === []) {
            $db->insert('site_domains', ['site_id' => 1, 'host' => $host, 'is_primary' => true, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s'), 'token' => null, 'created_at' => date('Y-m-d H:i:s')]);
            self::dropUnverifiedInOtherOwners($db, $host);
            SiteUrl::syncForSite($db, 1, $host, $app, 'primary host');
        } else {
            $newId = $db->insert('site_domains', ['site_id' => 1, 'host' => $host, 'is_primary' => false, 'redirect_to_primary' => false, 'verified_at' => date('Y-m-d H:i:s'), 'token' => null, 'created_at' => date('Y-m-d H:i:s')]);
            self::dropUnverifiedInOtherOwners($db, $host);
            self::makePrimary($db, 1, $newId, $app);
        }
        \Talea\Front\Cache::clearAll();

        return null;
    }

    /** Whether $host is already held by another site of this owner or held verified by any other ready owner. */
    private static function hostHeldElsewhere(Db $db, string $host): bool
    {
        if ($db->value('SELECT 1 FROM {site_domains} WHERE host = ? AND site_id <> 1', [$host]) !== null) {
            return true;
        }
        foreach ($db->tableExists('owners') ? Owners::readyPrefixes($db) : [] as $prefix) {
            if ($prefix === $db->ownerPrefix) {
                continue;
            }
            $other = $db->forOwner($prefix);
            if ($other->tableExists('site_domains') && $other->value('SELECT 1 FROM {site_domains} WHERE host = ? AND verified_at IS NOT NULL', [$host]) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Removes unverified rows for $host in every other ready owner once site 1 holds $host verified. */
    private static function dropUnverifiedInOtherOwners(Db $db, string $host): void
    {
        foreach ($db->tableExists('owners') ? Owners::readyPrefixes($db) : [] as $prefix) {
            if ($prefix === $db->ownerPrefix) {
                continue;
            }
            $other = $db->forOwner($prefix);
            if ($other->tableExists('site_domains')) {
                $other->run('DELETE FROM {site_domains} WHERE host = ? AND verified_at IS NULL', [$host]);
            }
        }
    }

    /** Whether a secondary host answers with a 301 to the primary one (the primary host never does). */
    public static function setRedirect(Db $db, int $siteId, int $domainId, bool $redirect): void
    {
        $db->update('site_domains', ['redirect_to_primary' => $redirect], ['domain_id' => $domainId, 'site_id' => $siteId, 'is_primary' => false]);
    }
}
