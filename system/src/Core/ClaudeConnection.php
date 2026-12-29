<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Whether Claude is connected to the site (#154). MCP is pull-only: Claude calls the site when a person uses it or a
 * scheduled run fires, so the site never knows whether Claude is "online". What it does know:
 *
 *  - state: off (the extension "claude" is switched off), none (no connection that can call now), idle (a connection that
 *    can call, but no call in ACTIVE_DAYS, or never), active (a call within ACTIVE_DAYS);
 *  - pickup: how requests (Core\Requests) reach Claude – automatic (an active schedule of the task "requests" that runs: its
 *    last run was not missed or failed and it is not overdue by more than AgentSchedules::MISSED_HOURS), stalled (such a
 *    schedule exists but does not run), manual (no such schedule: requests are read when someone asks Claude); null while
 *    the state is off or none;
 *  - expires: the earliest end of a connection that can call; expiring when it is within EXPIRY_DAYS.
 *
 * A connection can call when its personal token or OAuth refresh token is valid and its account is not blocked and meets
 * the two-factor sign-in the site requires (Mcp\Server refuses every call of the others). The last call is the newest
 * used_at of those connections: Mcp\Server stamps it only for a call it serves, also on the connection's refresh row
 * (stamp()), and a refresh carries it over to the new pair (Front\OAuth) – the access row of an OAuth connection goes an
 * hour after it expires, so without that the last call of a connection idle for an hour was lost.
 */
final class ClaudeConnection
{
    /** A call within this many days makes the connection active, an older one (or none) idle. */
    public const int ACTIVE_DAYS = 7;

    /** A connection that ends within this many days is expiring – connect Claude again before then. */
    public const int EXPIRY_DAYS = 14;

    /** A connection's refresh row is stamped at most this often (one write a minute, not one per call). */
    public const int STAMP_SECONDS = 60;

    /** A new request that waits longer than this while nothing picks it up is highlighted (Requests). */
    public const int WAIT_HOURS = 48;

    /** @var array<int, array{state: string, last_call: ?string, pickup: ?string, stalled_since: ?string, expires: ?string, expiring: bool, waiting: int, oldest_waiting: ?string}> per Db object: the header asks on every screen */
    private static array $cache = [];

    /**
     * The status of the site's Claude connection, read once per request ($fresh = read again).
     *
     * @return array{state: string, last_call: ?string, pickup: ?string, stalled_since: ?string, expires: ?string, expiring: bool, waiting: int, oldest_waiting: ?string}
     */
    public static function status(Db $db, Settings $settings, bool $fresh = false): array
    {
        $key = spl_object_id($db);
        if ($fresh || !isset(self::$cache[$key])) {
            self::$cache[$key] = self::evaluate(self::facts($db, $settings), time());
        }

        return self::$cache[$key];
    }

    /**
     * What the status is made of, read from the database (moments as DATETIME values in the site's time).
     *
     * @return array{enabled: bool, connections: int, last_call: ?string, expires: ?string, schedules: list<array{next_due: ?string, last_status: ?string, last_at: ?string}>, waiting: int, oldest_waiting: ?string}
     */
    public static function facts(Db $db, Settings $settings): array
    {
        if (!Extensions::isEnabled($settings, 'claude')) {
            return [
                'enabled' => false,
                'connections' => 0,
                'last_call' => null,
                'expires' => null,
                'schedules' => [],
                'waiting' => 0,
                'oldest_waiting' => null,
            ];
        }
        // live rows of accounts that can call: personal tokens and refresh tokens are the connections, access tokens count
        // for the last call only
        $live = $db->one("SELECT SUM(CASE WHEN t.kind <> 'access' THEN 1 ELSE 0 END) AS n, MIN(CASE WHEN t.kind <> 'access' THEN t.expires_at END) AS expires, MAX(t.used_at) AS last
            FROM {api_tokens} t JOIN {users} u ON u.user_id = t.user_id
            WHERE " . self::canCall($settings) . " AND ((t.kind = 'token' AND t.expires_at IS NULL) OR t.expires_at > ?)", [date('Y-m-d H:i:s')]) ?? [];
        $connections = (int) ($live['n'] ?? 0);
        // each active schedule of the task "requests" with its last finished run (ignored by evaluate() when no live connection exists)
        $schedules = $connections < 1 ? [] : array_map(static fn (array $s): array => ['next_due' => $s['next_due'] !== null ? (string) $s['next_due'] : null,
            'last_status' => $s['status'] !== null ? (string) $s['status'] : null, 'last_at' => $s['at'] !== null ? (string) $s['at'] : null],
            $db->all("SELECT s.next_due, r.status, COALESCE(r.finished_at, r.started_at, r.due_at) AS at FROM {agent_schedules} s
                LEFT JOIN {agent_runs} r ON r.id = (SELECT MAX(x.id) FROM {agent_runs} x WHERE x.schedule_id = s.id AND x.status <> 'running')
                WHERE s.active = TRUE AND s.task = 'requests' ORDER BY s.id LIMIT 20"));
        $waiting = $db->one("SELECT COUNT(*) AS n, MIN(created_at) AS oldest FROM {requests} WHERE status = 'new'") ?? [];

        return [
            'enabled' => true,
            'connections' => $connections,
            'last_call' => isset($live['last']) ? (string) $live['last'] : null,
            'expires' => isset($live['expires']) ? (string) $live['expires'] : null,
            'schedules' => $schedules,
            'waiting' => (int) ($waiting['n'] ?? 0),
            'oldest_waiting' => isset($waiting['oldest']) ? (string) $waiting['oldest'] : null,
        ];
    }

    /**
     * The SQL condition on the account (alias u) whose connections can call the site: not blocked, and with two-factor
     * sign-in (app or passkey) when the site requires it of everyone or of administrators (Auth::isMissingRequired2fa).
     */
    public static function canCall(Settings $settings): string
    {
        $twoStep = "(u.totp_secret <> '' OR EXISTS (SELECT 1 FROM {user_passkeys} k WHERE k.user_id = u.user_id))";

        return 'u.blocked = FALSE' . match ($settings->get('require_2fa')) {
            'everyone' => ' AND ' . $twoStep,
            'admins' => ' AND (u.admin <> ' . Auth::ADMIN . ' OR ' . $twoStep . ')',
            default => '',
        };
    }

    /**
     * The state machine (pure): facts() and the current Unix time give the status.
     *
     * @param array{enabled: bool, connections: int, last_call: ?string, expires: ?string, schedules: list<array{next_due: ?string, last_status: ?string, last_at: ?string}>, waiting: int, oldest_waiting: ?string} $facts
     * @return array{state: string, last_call: ?string, pickup: ?string, stalled_since: ?string, expires: ?string, expiring: bool, waiting: int, oldest_waiting: ?string}
     */
    public static function evaluate(array $facts, int $now): array
    {
        $time = static fn (?string $moment): ?int => $moment !== null && ($t = strtotime($moment)) !== false ? $t : null;
        $lastCall = $time($facts['last_call']);
        $state = match (true) {
            !$facts['enabled'] => 'off',
            $facts['connections'] < 1 => 'none',
            $lastCall !== null && $lastCall >= $now - self::ACTIVE_DAYS * 86400 => 'active',
            default => 'idle',
        };
        $reachable = $state === 'idle' || $state === 'active';
        $pickup = null;
        $stalledSince = null;
        if ($reachable) {
            $pickup = $facts['schedules'] === [] ? 'manual' : 'stalled';
            foreach ($facts['schedules'] as $s) {
                $due = $time($s['next_due']);
                $since = match (true) {
                    in_array($s['last_status'], ['missed', 'failed'], true) => $s['last_at'] ?? $s['next_due'],
                    $due !== null && $due < $now - AgentSchedules::MISSED_HOURS * 3600 => $s['next_due'],
                    default => null,
                };
                if ($since === null) {
                    $pickup = 'automatic'; // one schedule that runs is enough
                    $stalledSince = null;
                    break;
                }
                $stalledSince = $stalledSince === null ? $since : max($stalledSince, $since);
            }
        }
        $expires = $reachable ? $facts['expires'] : null;
        $expiresAt = $time($expires);

        return [
            'state' => $state,
            'last_call' => $facts['last_call'],
            'pickup' => $pickup,
            'stalled_since' => $stalledSince,
            'expires' => $expires,
            'expiring' => $expiresAt !== null && $expiresAt < $now + self::EXPIRY_DAYS * 86400,
            'waiting' => max(0, $facts['waiting']),
            'oldest_waiting' => $facts['waiting'] > 0 ? $facts['oldest_waiting'] : null,
        ];
    }

    /**
     * Whether a connection that can call exists now (state idle or active).
     *
     * @param array{state: string} $status
     */
    public static function reachable(array $status): bool
    {
        return $status['state'] === 'idle' || $status['state'] === 'active';
    }

    /**
     * Whether nothing picks new requests up: no connection, or the scheduled run that should does not run.
     *
     * @param array{state: string, pickup: ?string} $status
     */
    public static function blocked(array $status): bool
    {
        return !self::reachable($status) || $status['pickup'] === 'stalled';
    }

    /**
     * The status as get_health returns it: the state, the last call and the earliest end as ISO 8601 moments, the pickup.
     *
     * @param array{state: string, last_call: ?string, pickup: ?string, expires: ?string} $status
     * @return array{state: string, last_call: ?string, pickup: ?string, expires: ?string}
     */
    public static function summary(array $status): array
    {
        $iso = static fn (?string $moment): ?string => $moment !== null && ($t = strtotime($moment)) !== false ? date(DATE_ATOM, $t) : null;

        return ['state' => $status['state'], 'last_call' => $iso($status['last_call']), 'pickup' => $status['pickup'], 'expires' => $iso($status['expires'])];
    }

    /**
     * Stamps the refresh row of the OAuth connection a served call came through (Mcp\Server): the access row goes an hour
     * after it expires, the refresh row lives a year. At most once a STAMP_SECONDS. A personal token (no client) is its
     * own long-lived row, stamped by the caller.
     */
    public static function stamp(Db $db, int $userId, ?string $client): void
    {
        if ($client === null || $client === '') {
            return;
        }
        $db->run("UPDATE {api_tokens} SET used_at = ? WHERE user_id = ? AND client_id = ? AND kind = 'refresh' AND (used_at IS NULL OR used_at < ?)",
            [date('Y-m-d H:i:s'), $userId, $client, date('Y-m-d H:i:s', time() - self::STAMP_SECONDS)]);
    }

    /** The last served call of a user's OAuth connection (every row of the client), which a refresh carries over; null = never. */
    public static function lastUse(Db $db, int $userId, string $client): ?string
    {
        $last = $db->value('SELECT MAX(used_at) FROM {api_tokens} WHERE user_id = ? AND client_id = ?', [$userId, $client]);

        return $last === null ? null : (string) $last;
    }

    /**
     * Which connection a call comes through: user and the OAuth client (its access token changes every hour) or the personal
     * token. The identity of a confirmation code and of a scheduled run; connection names are not unique.
     *
     * @param array<string, mixed> $user the row Mcp\Server::user() found (token_id, connection_client, user_id)
     */
    public static function keyOf(array $user): string
    {
        $client = $user['connection_client'] ?? null;

        return (int) ($user['user_id'] ?? 0) . '|' . ($client !== null && $client !== '' ? 'client:' . $client : 'token:' . (int) ($user['token_id'] ?? 0));
    }

    /** The where clause and values of the rows that belong to a connection (api_tokens). @param array<string, mixed> $user @return array{0: string, 1: list<mixed>} */
    private static function rowsOf(array $user): array
    {
        $client = $user['connection_client'] ?? null;

        return $client !== null && $client !== '' ? ['user_id = ? AND client_id = ?', [(int) $user['user_id'], (string) $client]] : ['token_id = ?', [(int) ($user['token_id'] ?? 0)]];
    }

    /** A scheduled run was handed to this connection: until $hours from now it never confirms a two-step call (AgentSchedules::withhold). @param array<string, mixed> $user */
    public static function markRoutine(Db $db, array $user, int $hours): void
    {
        [$where, $values] = self::rowsOf($user);
        $db->run('UPDATE {api_tokens} SET routine_until = ? WHERE ' . $where, [date('Y-m-d H:i:s', time() + $hours * 3600), ...$values]);
    }

    /** Is this connection inside the window of a scheduled run? The owner table, so the answer is the same on every site. @param array<string, mixed> $user */
    public static function inRoutine(Db $db, array $user): bool
    {
        [$where, $values] = self::rowsOf($user);

        return $db->value('SELECT 1 FROM {api_tokens} WHERE ' . $where . ' AND routine_until > ? LIMIT 1', [...$values, date('Y-m-d H:i:s')]) !== null;
    }

    /** The end of the window of an OAuth connection (every row of the client), which a refresh carries over; null = none. */
    public static function routineUntil(Db $db, int $userId, string $client): ?string
    {
        $until = $db->value('SELECT MAX(routine_until) FROM {api_tokens} WHERE user_id = ? AND client_id = ?', [$userId, $client]);

        return $until === null ? null : (string) $until;
    }

    /* ---------- access level ranking & escalation (TALEA-214) ---------- */

    /** Access level strength: read (0) < drafts (1) < full (2). */
    public const array ACCESS_RANK = ['read' => 0, 'drafts' => 1, 'full' => 2];

    /** Numeric rank of a connection access level; unknown values fail closed to read (0). */
    public static function accessRank(string $access): int
    {
        return self::ACCESS_RANK[$access] ?? 0;
    }

    /**
     * Weakest access level across all active rows of a connection (fail closed to 'read' on empty input).
     *
     * @param list<string> $accessValues
     */
    public static function weakestAccess(array $accessValues): string
    {
        if ($accessValues === []) {
            return 'read';
        }
        $weakest = 'full';
        $minRank = self::ACCESS_RANK['full'];
        foreach ($accessValues as $value) {
            $rank = self::accessRank($value);
            if ($rank < $minRank) {
                $minRank = $rank;
                $weakest = isset(self::ACCESS_RANK[$value]) ? $value : 'read';
            }
        }

        return $weakest;
    }

    /**
     * Whether setting $newAccess on a connection whose active rows hold $currentAccessValues raises access for at least
     * one row (fail closed: empty input returns true).
     *
     * @param list<string> $currentAccessValues
     */
    public static function escalatesAccess(array $currentAccessValues, string $newAccess): bool
    {
        if ($currentAccessValues === []) {
            return true;
        }

        return self::accessRank($newAccess) > self::accessRank(self::weakestAccess($currentAccessValues));
    }

    /**
     * Whether an administrator managing $adminManagedSiteIds (null = all sites of this owner) may revoke a foreign
     * connection whose active rows have $connectionRawSites and whose user has $targetUserSiteIds (null = all sites
     * of this owner) within $ownerSiteIds (empty when multisite is off).
     *
     * Narrower variant: fails closed if the connection can reach any site outside the sites the administrator manages.
     *
     * @param list<int>|null $adminManagedSiteIds null = all sites of this owner (non-multisite or owner admin)
     * @param list<int>|null $targetUserSiteIds null = all sites of this owner
     * @param list<string|null> $connectionRawSites raw allowed_sites values across active rows of the connection
     * @param list<int> $ownerSiteIds all site_ids of this owner (empty when multisite is off)
     */
    public static function withinAdminScope(?array $adminManagedSiteIds, ?array $targetUserSiteIds, array $connectionRawSites, array $ownerSiteIds = []): bool
    {
        if ($connectionRawSites === []) {
            return false;
        }
        if ($ownerSiteIds === [] && $adminManagedSiteIds === null) {
            return true;
        }
        $ownerSet = array_flip($ownerSiteIds);
        $combined = self::combineAllowedSites($connectionRawSites);
        $union = self::parseAllowedSites($combined);
        if ($union !== null) {
            foreach ($union as $siteId) {
                if (!isset($ownerSet[$siteId])) {
                    return false;
                }
            }
        }
        if ($targetUserSiteIds === null && $union === null) {
            $effective = $ownerSiteIds;
        } elseif ($targetUserSiteIds === null) {
            $effective = $union;
        } elseif ($union === null) {
            $effective = $targetUserSiteIds;
        } else {
            $effective = array_values(array_intersect($targetUserSiteIds, $union));
        }
        $managed = $adminManagedSiteIds === null ? $ownerSiteIds : array_values(array_intersect($ownerSiteIds, $adminManagedSiteIds));

        return array_diff($effective, $managed) === [];
    }

    /* ---------- multisite site selection (TALEA-183) ---------- */

    /**
     * Decodes api_tokens.allowed_sites / oauth_codes.allowed_sites:
     *  - null => unrestricted (all sites the user may access; legacy tokens and non-multisite connections)
     *  - non-null => JSON list of positive integer site_ids; empty, malformed, non-list or non-int fails closed to [] (no site).
     *
     * @return list<int>|null
     */
    public static function parseAllowedSites(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode($raw, false);
        if (!is_array($decoded) || !array_is_list($decoded) || $decoded === []) {
            return [];
        }
        $ids = [];
        foreach ($decoded as $item) {
            if (!is_int($item) || $item <= 0) {
                return [];
            }
            $ids[$item] = $item;
        }

        return array_values($ids);
    }

    /**
     * Encodes a list of site_ids for storage in allowed_sites, or null for unrestricted.
     *
     * @param list<int>|null $siteIds
     */
    public static function encodeAllowedSites(?array $siteIds): ?string
    {
        if ($siteIds === null) {
            return null;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $siteIds), static fn (int $id): bool => $id > 0)));
        sort($ids);

        return (string) json_encode($ids);
    }

    /**
     * Effective site numbers a connection may reach: the intersection of the user's current site rights (Sites::limitedTo)
     * and the connection's site selection ($connectionSites). null = every site of the owner; [] = none (fail closed).
     *
     * @param array<string, mixed>|null $user a row of {users}
     * @param list<int>|null $connectionSites parsed from allowed_sites (null = unrestricted)
     * @return list<int>|null
     */
    public static function effectiveSiteIds(Db $db, ?array $user, ?array $connectionSites): ?array
    {
        $userLimit = Sites::limitedTo($db, $user);
        if ($userLimit === null) {
            return $connectionSites;
        }
        if ($connectionSites === null) {
            return $userLimit;
        }

        return array_values(array_intersect($userLimit, $connectionSites));
    }

    /**
     * May this connection + user work on $siteId?
     *
     * @param array<string, mixed>|null $user
     * @param list<int>|null $connectionSites
     */
    public static function allowsSite(Db $db, ?array $user, ?array $connectionSites, int $siteId): bool
    {
        $effective = self::effectiveSiteIds($db, $user, $connectionSites);

        return $effective === null || in_array($siteId, $effective, true);
    }

    /**
     * May this connection + user work on the site $db is connected to?
     *
     * @param array<string, mixed>|null $user
     * @param list<int>|null $connectionSites
     */
    public static function allowsHere(Db $db, ?array $user, ?array $connectionSites): bool
    {
        $effective = self::effectiveSiteIds($db, $user, $connectionSites);

        return $effective === null || in_array(Sites::currentId($db), $effective, true);
    }

    /**
     * The journal site_prefix values ('' for site 1 / owner prefix, prefix for further sites) that this connection may see or undo,
     * or null when unrestricted. An unknown prefix is never included (fail closed).
     *
     * @param array<string, mixed>|null $user
     * @param list<int>|null $connectionSites
     * @return list<string>|null
     */
    public static function allowedJournalPrefixes(Db $db, ?array $user, ?array $connectionSites): ?array
    {
        $effective = self::effectiveSiteIds($db, $user, $connectionSites);
        if ($effective === null) {
            return null;
        }
        if ($effective === []) {
            return [];
        }
        $allowed = array_flip($effective);
        $prefixes = [];
        foreach (Sites::all($db) as $site) {
            if (isset($allowed[$site['site_id']])) {
                $prefixes[] = $site['prefix'] === $db->ownerPrefix ? '' : $site['prefix'];
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * Sites the signed-in user may choose for a connection (multisite only): non-trashed sites of this owner the user may manage.
     *
     * @param array<string, mixed> $user a row of {users}
     * @return list<array{site_id: int, public_id: string, name: string, host: ?string, current: bool}>
     */
    public static function selectableSites(Db $db, array $user): array
    {
        if (!Sites::enabled()) {
            return [];
        }
        $currentId = Sites::currentId($db);
        $out = [];
        foreach (Sites::overview($db, false) as $site) {
            $siteId = (int) $site['site_id'];
            if ($site['status'] === 'trashed' || !Sites::allows($db, $user, $siteId)) {
                continue;
            }
            $host = null;
            foreach ((array) ($site['domains'] ?? []) as $d) {
                if ($d['verified_at'] !== null) {
                    $host = (string) $d['host'];
                    break;
                }
            }
            $host ??= isset($site['domains'][0]['host']) ? (string) $site['domains'][0]['host'] : null;
            $out[] = [
                'site_id' => $siteId,
                'public_id' => (string) $site['public_id'],
                'name' => $site['name'] !== '' ? (string) $site['name'] : (string) $site['slug'],
                'host' => $host,
                'current' => $siteId === $currentId,
            ];
        }

        return $out;
    }

    /**
     * Validates a posted list of site public IDs against the sites the user may manage.
     * Requires at least one site and refuses any unknown, trashed, foreign or disallowed site.
     *
     * @param array<string, mixed> $user a row of {users}
     * @param list<string> $submittedPublicIds
     * @return array{0: list<int>|null, 1: ?string} [resolved site_ids or null, untranslated error message or null]
     */
    public static function validateSiteSelection(Db $db, array $user, array $submittedPublicIds): array
    {
        $byPublicId = [];
        foreach (self::selectableSites($db, $user) as $site) {
            $byPublicId[$site['public_id']] = $site['site_id'];
        }
        $submitted = array_values(array_unique(array_filter(array_map('trim', $submittedPublicIds), static fn (string $v): bool => $v !== '')));
        if ($submitted === []) {
            return [null, 'Select at least one site.'];
        }
        $resolved = [];
        foreach ($submitted as $publicId) {
            if (!isset($byPublicId[$publicId])) {
                return [null, 'One or more selected sites are not available to your account.'];
            }
            $resolved[] = $byPublicId[$publicId];
        }
        sort($resolved);

        return [array_values(array_unique($resolved)), null];
    }

    /**
     * Summary of a stored allowed_sites value for display in My account, intersected with the user's selectable sites.
     *
     * @param list<array{site_id: int, public_id: string, name: string, host: ?string, current: bool}> $selectableSites
     * @return array{unrestricted: bool, selected_public_ids: list<string>, names: list<string>}
     */
    public static function siteSummary(?string $rawAllowedSites, array $selectableSites): array
    {
        $parsed = self::parseAllowedSites($rawAllowedSites);
        if ($parsed === null) {
            return [
                'unrestricted' => true,
                'selected_public_ids' => array_column($selectableSites, 'public_id'),
                'names' => array_column($selectableSites, 'name'),
            ];
        }
        $allowed = array_flip($parsed);
        $selectedPublicIds = [];
        $names = [];
        foreach ($selectableSites as $site) {
            if (isset($allowed[$site['site_id']])) {
                $selectedPublicIds[] = $site['public_id'];
                $names[] = $site['name'];
            }
        }

        return [
            'unrestricted' => false,
            'selected_public_ids' => $selectedPublicIds,
            'names' => $names,
        ];
    }

    /**
     * Combined site reach (union) across all active token rows of one OAuth application:
     * null when any active row is unrestricted, else the JSON-encoded union of all parsed site IDs ('[]' if empty).
     *
     * @param list<string|null> $rawValues raw allowed_sites values of active rows
     */
    public static function combineAllowedSites(array $rawValues): ?string
    {
        if ($rawValues === []) {
            return '[]';
        }
        $union = [];
        foreach ($rawValues as $raw) {
            $parsed = self::parseAllowedSites($raw);
            if ($parsed === null) {
                return null;
            }
            foreach ($parsed as $id) {
                $union[$id] = true;
            }
        }
        $ids = array_keys($union);
        sort($ids);

        return self::encodeAllowedSites($ids);
    }

    /**
     * Site IDs already allowed by every active row (intersection): null when every row is unrestricted, else sorted list<int>.
     * Empty input fails closed to [].
     *
     * @param list<string|null> $rawValues raw allowed_sites values of active rows
     * @return list<int>|null
     */
    public static function commonAllowedSiteIds(array $rawValues): ?array
    {
        if ($rawValues === []) {
            return [];
        }
        $common = null;
        foreach ($rawValues as $raw) {
            $parsed = self::parseAllowedSites($raw);
            if ($parsed === null) {
                continue;
            }
            $common = $common === null ? $parsed : array_values(array_intersect($common, $parsed));
        }
        if ($common === null) {
            return null;
        }
        sort($common);

        return array_values(array_unique($common));
    }

    /**
     * Whether setting $newSiteIds on a connection whose active rows currently hold $currentRawValues adds at least one
     * site to at least one row (fail closed: empty input returns true).
     *
     * @param list<string|null> $currentRawValues
     * @param list<int> $newSiteIds
     */
    public static function expandsSites(array $currentRawValues, array $newSiteIds): bool
    {
        if ($currentRawValues === []) {
            return true;
        }
        $common = self::commonAllowedSiteIds($currentRawValues);

        return $common !== null && array_diff($newSiteIds, $common) !== [];
    }

    /**
     * Runs $fn under a per-(owner, user, OAuth client) advisory lock so token refreshes, code exchanges and My account
     * site-selection updates never overwrite each other. Calls $onBusy when the lock cannot be acquired (fail closed).
     *
     * @template T
     * @param callable(): T $fn
     * @param callable(): T $onBusy
     * @return T
     */
    public static function withConnectionLock(Db $db, int $userId, string $clientId, callable $fn, callable $onBusy, int $timeout = 5): mixed
    {
        $lockName = $db->ownerPrefix . 'oauth-conn-' . $userId . '-' . $clientId;
        if (!$db->lock($lockName, $timeout)) {
            return $onBusy();
        }
        try {
            return $fn();
        } finally {
            $db->unlock($lockName);
        }
    }
}
