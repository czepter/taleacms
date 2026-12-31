<?php

declare(strict_types=1);

namespace Talea\Admin\Modules;

use Talea\Admin\Module;
use Talea\Core\Auth;
use Talea\Core\ClaudeConnection;
use Talea\Core\Response;
use Talea\Core\Sites;
use Talea\Front\OAuth;
use Talea\Mcp\Catalog;

/**
 * AI connections (3.2, TALEA-214): list, edit (access level, tool set, sites) and revoke own connections, plus the
 * collapsible guide for connecting AI tools. Open to every signed-in person; administrators also see the site-wide
 * status and other users' connections (read-only: each person edits and revokes only their own connections).
 */
final class Claude extends Module
{
    public const string IDENT = 'claude';
    public const string NAME = 'AI connections';
    public const string GROUP = 'AI';
    public const string ICON = 'connections';
    public const string HUB = 'claude';
    public const string EXTENSION = 'claude';
    public const bool FOR_ALL_USERS = true;

    protected function actionList(): Response
    {
        $user = $this->app->auth()->user();
        $userId = (int) ($user['user_id'] ?? 0);
        $isAdmin = $this->app->auth()->isAdmin();
        $isOperator = ($user['operator_user_id'] ?? null) !== null;
        $now = date('Y-m-d H:i:s');

        $where = "(t.kind = 'token' OR (t.client_id IS NOT NULL AND t.expires_at > ?))" . ($isAdmin ? '' : ' AND t.user_id = ?');
        $params = $isAdmin ? [$now] : [$now, $userId];
        $rows = $this->db->all(
            "SELECT t.user_id, t.client_id, MAX(t.token_id) AS latest_token_id, MAX(t.name) AS name, "
            . OAuth::strongestAccessSql('t.access') . " AS access, MIN(t.created_at) AS created_at, MAX(t.used_at) AS used_at, "
            . "MAX(t.expires_at) AS expires_at "
            . "FROM {api_tokens} t JOIN {users} u ON u.user_id = t.user_id WHERE {$where} "
            . "GROUP BY t.user_id, t.client_id, CASE WHEN t.client_id IS NULL THEN t.token_id ELSE 0 END "
            . "ORDER BY MAX(t.used_at) IS NULL, MAX(t.used_at) DESC, MAX(t.token_id) DESC LIMIT 200",
            $params,
        );

        // batch-load user metadata, tool_set (newest row) and allowed_sites (union across active rows of each OAuth app)
        $usersById = [];
        $tokenDetails = [];
        $appToolSet = [];
        $appSites = [];
        if ($rows !== []) {
            $userIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['user_id'], $rows)));
            $userPlaceholders = implode(', ', array_fill(0, count($userIds), '?'));
            foreach ($this->db->all("SELECT user_id, public_id, username, name, admin, sites_limited, operator_user_id FROM {users} WHERE user_id IN ({$userPlaceholders})", $userIds) as $u) {
                $usersById[(int) $u['user_id']] = $u;
            }
            $detailWhere = "(kind = 'token' OR (client_id IS NOT NULL AND expires_at > ?))" . ($isAdmin ? '' : ' AND user_id = ?');
            foreach ($this->db->all("SELECT token_id, user_id, client_id, public_id, kind, tool_set, allowed_sites FROM {api_tokens} WHERE {$detailWhere} ORDER BY token_id DESC", $params) as $d) {
                $rawSites = array_key_exists('allowed_sites', $d) && $d['allowed_sites'] !== null ? (string) $d['allowed_sites'] : null;
                if ($d['kind'] === 'token') {
                    $tokenDetails[(int) $d['token_id']] = [
                        'public_id' => (string) $d['public_id'],
                        'tool_set' => (string) $d['tool_set'],
                        'allowed_sites' => $rawSites,
                    ];
                } else {
                    $key = (int) $d['user_id'] . ':' . (string) $d['client_id'];
                    $appToolSet[$key] ??= (string) $d['tool_set'];
                    $appSites[$key][] = $rawSites;
                }
            }
        }

        [$ownerSiteIds, $adminManaged] = $isAdmin ? $this->adminSiteScope((array) $user) : [[], null];
        $connections = [];
        foreach ($rows as $row) {
            $rowUserId = (int) $row['user_id'];
            $ownerRow = $usersById[$rowUserId] ?? null;
            if ($ownerRow === null) {
                continue;
            }
            $isOwn = $rowUserId === $userId;
            $kind = $row['client_id'] === null ? 'token' : 'app';
            $tokenDetail = $kind === 'token' ? ($tokenDetails[(int) $row['latest_token_id']] ?? null) : null;
            $publicId = $tokenDetail !== null ? $tokenDetail['public_id'] : '';
            $clientId = $row['client_id'] !== null ? (string) $row['client_id'] : '';
            $appKey = $rowUserId . ':' . $clientId;
            $rawList = $kind === 'token' ? [$tokenDetail['allowed_sites'] ?? null] : ($appSites[$appKey] ?? []);
            $ownerIsOperator = ($ownerRow['operator_user_id'] ?? null) !== null;
            $canRevoke = ($isOwn && !$isOperator);
            if (!$isOwn && $isAdmin && !$ownerIsOperator) {
                $targetUser = ['user_id' => $rowUserId, 'admin' => (int) $ownerRow['admin'], 'sites_limited' => !empty($ownerRow['sites_limited'])];
                $canRevoke = ClaudeConnection::withinAdminScope($adminManaged, Sites::limitedTo($this->db, $targetUser), $rawList, $ownerSiteIds);
            }
            $ownerDisplayName = trim((string) ($ownerRow['name'] ?? ''));
            $connections[] = [
                'kind' => $kind,
                'id' => ($isOwn || $canRevoke) ? ($kind === 'token' ? $publicId : $clientId) : '',
                'owner_id' => (!$isOwn && $canRevoke) ? (string) $ownerRow['public_id'] : '',
                'name' => (string) $row['name'],
                'username' => $ownerDisplayName !== '' ? $ownerDisplayName : (string) $ownerRow['username'],
                'access' => (string) $row['access'],
                'tool_set' => $kind === 'token' ? ($tokenDetail !== null ? $tokenDetail['tool_set'] : 'all') : ($appToolSet[$appKey] ?? 'all'),
                'allowed_sites' => $kind === 'token' ? ($tokenDetail['allowed_sites'] ?? null) : ClaudeConnection::combineAllowedSites($rawList),
                'created_at' => (string) $row['created_at'],
                'used_at' => $row['used_at'] !== null ? (string) $row['used_at'] : null,
                'expires_at' => $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
                'is_own' => $isOwn,
                'can_revoke' => $canRevoke,
            ];
        }

        return $this->view('list', self::NAME, [
            'isAdmin' => $isAdmin,
            'isOperator' => $isOperator,
            'connections' => $connections,
            'selectableSites' => ClaudeConnection::selectableSites($this->db, (array) $user),
        ]);
    }

    protected function actionEdit(): Response
    {
        $user = $this->humanUser();
        if ($user === null) {
            return $this->back('This account cannot change AI connections here.', '', [], 'error');
        }
        $kind = $this->request->get('kind');
        $id = $this->request->get('id');
        $connection = $this->loadOwnConnection($user, $kind, $id);
        if ($connection === null) {
            return $this->back('Connection not found.', '', [], 'error');
        }

        return $this->renderEdit($user, $connection);
    }

    protected function actionSave(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        $user = $this->humanUser();
        if ($user === null) {
            return $this->back('This account cannot change AI connections here.', '', [], 'error');
        }
        $kind = $this->request->post('kind');
        $id = $this->request->post('id');
        $rawAccess = $this->request->post('access');
        if (!isset(ClaudeConnection::ACCESS_RANK[$rawAccess])) {
            return $this->back('Invalid access level.', '', [], 'error');
        }
        $access = $rawAccess;
        $toolSet = Catalog::toolSet($this->request->post('tool_set'));
        $toolSet = in_array($toolSet, Catalog::offered($this->app->settings()), true) ? $toolSet : 'all';

        $multisite = Sites::enabled();
        $allowedSiteIds = null;
        $submittedSites = $this->request->postList('sites');
        if ($multisite) {
            [$allowedSiteIds, $siteError] = ClaudeConnection::validateSiteSelection($this->db, $user, $submittedSites);
            if ($siteError !== null) {
                $connection = $this->loadOwnConnection($user, $kind, $id);
                if ($connection === null) {
                    return $this->back('Connection not found.', '', [], 'error');
                }
                $this->app->session->flash('error', $siteError);

                return $this->renderEdit($user, $connection, $access, $toolSet, $submittedSites);
            }
        }

        if ($kind === 'token') {
            $tokenId = $this->db->internalId('api_tokens', $id);
            $row = $tokenId > 0 ? $this->db->one("SELECT token_id, access, allowed_sites FROM {api_tokens} WHERE token_id = ? AND user_id = ? AND kind = 'token'", [$tokenId, $user['user_id']]) : null;
            if ($row === null) {
                return $this->back('Connection not found.', '', [], 'error');
            }
            $currentAccesses = [(string) $row['access']];
            $currentSites = [$row['allowed_sites'] !== null ? (string) $row['allowed_sites'] : null];
            $needsProof = ClaudeConnection::escalatesAccess($currentAccesses, $access)
                || ($multisite && ClaudeConnection::expandsSites($currentSites, (array) $allowedSiteIds));
            if ($needsProof && ($refusal = $this->app->auth()->confirmOwn($this->request)) !== null) {
                $connection = $this->loadOwnConnection($user, $kind, $id);

                return $connection !== null
                    ? $this->renderEdit($user, $connection, $access, $toolSet, $multisite ? $submittedSites : null, $refusal)
                    : $this->back($refusal, '', [], 'error');
            }
            if ($multisite) {
                $encoded = ClaudeConnection::encodeAllowedSites($allowedSiteIds);
                $this->db->run("UPDATE {api_tokens} SET access = ?, tool_set = ?, allowed_sites = ? WHERE token_id = ? AND user_id = ? AND kind = 'token'", [$access, $toolSet, $encoded, $tokenId, $user['user_id']]);
            } else {
                $this->db->run("UPDATE {api_tokens} SET access = ?, tool_set = ? WHERE token_id = ? AND user_id = ? AND kind = 'token'", [$access, $toolSet, $tokenId, $user['user_id']]);
            }

            return $this->back('Connection saved. Changes apply from the next call.');
        }

        if ($kind === 'app' && $id !== '') {
            $result = ClaudeConnection::withConnectionLock($this->db, (int) $user['user_id'], $id, function () use ($user, $id, $access, $toolSet, $multisite, $allowedSiteIds): array {
                $activeRows = $this->db->all("SELECT access, allowed_sites FROM {api_tokens} WHERE client_id = ? AND user_id = ? AND kind <> 'token' AND expires_at > ?", [$id, $user['user_id'], date('Y-m-d H:i:s')]);
                if ($activeRows === []) {
                    return ['error', 'Connection not found.'];
                }
                $currentAccesses = array_map(static fn (array $r): string => (string) $r['access'], $activeRows);
                $currentSites = array_map(static fn (array $r): ?string => $r['allowed_sites'] !== null ? (string) $r['allowed_sites'] : null, $activeRows);
                $needsProof = ClaudeConnection::escalatesAccess($currentAccesses, $access)
                    || ($multisite && ClaudeConnection::expandsSites($currentSites, (array) $allowedSiteIds));
                if ($needsProof && ($refusal = $this->app->auth()->confirmOwn($this->request)) !== null) {
                    return ['reauth', $refusal];
                }
                $apply = function () use ($user, $id, $access, $toolSet, $multisite, $allowedSiteIds): void {
                    if ($multisite) {
                        $encoded = ClaudeConnection::encodeAllowedSites($allowedSiteIds);
                        $this->db->run("UPDATE {api_tokens} SET access = ?, tool_set = ?, allowed_sites = ? WHERE client_id = ? AND user_id = ? AND kind <> 'token'", [$access, $toolSet, $encoded, $id, $user['user_id']]);
                        $this->db->run('UPDATE {oauth_codes} SET access = ?, tool_set = ?, allowed_sites = ? WHERE client_id = ? AND user_id = ?', [$access, $toolSet, $encoded, $id, $user['user_id']]);
                    } else {
                        $this->db->run("UPDATE {api_tokens} SET access = ?, tool_set = ? WHERE client_id = ? AND user_id = ? AND kind <> 'token'", [$access, $toolSet, $id, $user['user_id']]);
                        $this->db->run('UPDATE {oauth_codes} SET access = ?, tool_set = ? WHERE client_id = ? AND user_id = ?', [$access, $toolSet, $id, $user['user_id']]);
                    }
                };
                if ($this->db->pdo()->inTransaction()) {
                    $apply();
                } else {
                    $this->db->transaction($apply);
                }

                return ['ok', 'Connection saved. Changes apply from the next call.'];
            }, static fn (): array => ['error', 'The connection is currently being updated. Please try again.']);

            if ($result[0] === 'reauth') {
                $connection = $this->loadOwnConnection($user, $kind, $id);

                return $connection !== null
                    ? $this->renderEdit($user, $connection, $access, $toolSet, $multisite ? $submittedSites : null, $result[1])
                    : $this->back($result[1], '', [], 'error');
            }

            return $this->back($result[1], '', [], $result[0]);
        }

        return $this->back('Connection not found.', '', [], 'error');
    }

    protected function actionRevoke(): Response
    {
        if (!$this->request->isPost()) {
            return $this->back();
        }
        if ($this->app->auth()->connection() !== null) {
            return $this->back('This account cannot change AI connections here.', '', [], 'error');
        }
        $user = $this->app->auth()->user();
        if ($user === null) {
            return $this->back('This account cannot change AI connections here.', '', [], 'error');
        }
        $kind = $this->request->post('kind');
        $id = $this->request->post('id');
        $ownerPublicId = $this->request->post('owner');
        $isAdmin = $this->app->auth()->isAdmin();
        $targetUser = $user;
        $isForeign = false;

        if ($ownerPublicId !== '' && $ownerPublicId !== (string) ($user['public_id'] ?? '')) {
            if (!$isAdmin) {
                return $this->back('Connection not found.', '', [], 'error');
            }
            $foreign = $this->db->one('SELECT * FROM {users} WHERE public_id = ? AND operator_user_id IS NULL', [$ownerPublicId]);
            if ($foreign === null) {
                return $this->back('Connection not found.', '', [], 'error');
            }
            $targetUser = $foreign;
            $isForeign = (int) $foreign['user_id'] !== (int) $user['user_id'];
        }
        if (!$isForeign && ($user['operator_user_id'] ?? null) !== null) {
            return $this->back('This account cannot change AI connections here.', '', [], 'error');
        }

        if ($kind === 'token') {
            $tokenId = $this->db->internalId('api_tokens', $id);
            if ($tokenId <= 0) {
                return $this->back('Connection not found.', '', [], 'error');
            }
            $row = $this->db->one("SELECT token_id, user_id, allowed_sites FROM {api_tokens} WHERE token_id = ? AND user_id = ? AND kind = 'token'", [$tokenId, $targetUser['user_id']]);
            if ($row === null) {
                return $this->back('Connection not found.', '', [], 'error');
            }
            if ($isForeign && !$this->canAdminRevokeConnection($user, $targetUser, [$row['allowed_sites'] !== null ? (string) $row['allowed_sites'] : null])) {
                return $this->back('Connection not found.', '', [], 'error');
            }
            $removed = $this->db->delete('api_tokens', ['token_id' => $tokenId, 'user_id' => $targetUser['user_id'], 'kind' => 'token']);

            return $this->back($removed > 0 ? 'Connection revoked.' : 'Connection not found.', '', [], $removed > 0 ? 'ok' : 'error');
        }
        if ($kind === 'app' && $id !== '') {
            $targetUserId = (int) $targetUser['user_id'];
            $result = ClaudeConnection::withConnectionLock($this->db, $targetUserId, $id, function () use ($user, $targetUser, $targetUserId, $id, $isForeign): array {
                if ($isForeign) {
                    $activeRows = $this->db->all("SELECT allowed_sites FROM {api_tokens} WHERE client_id = ? AND user_id = ? AND kind <> 'token' AND expires_at > ?", [$id, $targetUserId, date('Y-m-d H:i:s')]);
                    $rawSites = array_map(static fn (array $r): ?string => $r['allowed_sites'] !== null ? (string) $r['allowed_sites'] : null, $activeRows);
                    if (!$this->canAdminRevokeConnection($user, $targetUser, $rawSites)) {
                        return ['error', 'Connection not found.'];
                    }
                }
                $removed = OAuth::revokeClient($this->db, $targetUserId, $id);

                return $removed > 0 ? ['ok', 'Connection revoked.'] : ['error', 'Connection not found.'];
            }, static fn (): array => ['error', 'The connection is currently being updated. Please try again.']);

            return $this->back($result[1], '', [], $result[0]);
        }

        return $this->back('Connection not found.', '', [], 'error');
    }

    /**
     * Sites owned by this owner and sites managed by $admin (multisite); empty/null on single-site installs.
     *
     * @param array<string, mixed> $admin
     * @return array{0: list<int>, 1: list<int>|null}
     */
    private function adminSiteScope(array $admin): array
    {
        if (!Sites::enabled()) {
            return [[], null];
        }
        $ownerSiteIds = array_map(static fn (array $s): int => (int) $s['site_id'], Sites::all($this->db));
        $limited = Sites::limitedTo($this->db, $admin);
        // sites currently being moved to/from another owner are off-limits (Sites::transferRefusal)
        $transferring = array_map('intval', array_column($this->db->all('SELECT site_id FROM {sites} WHERE transfer_to IS NOT NULL OR transfer_by IS NOT NULL'), 'site_id'));
        if ($transferring !== []) {
            $base = $limited ?? $ownerSiteIds;
            $limited = array_values(array_diff($base, $transferring));
        }

        return [$ownerSiteIds, $limited];
    }

    /**
     * @param array<string, mixed> $admin
     * @param array<string, mixed> $targetUser
     * @param list<string|null> $rawAllowedSites
     */
    private function canAdminRevokeConnection(array $admin, array $targetUser, array $rawAllowedSites): bool
    {
        if (($targetUser['operator_user_id'] ?? null) !== null) {
            return false;
        }
        [$ownerSiteIds, $adminManaged] = $this->adminSiteScope($admin);

        return ClaudeConnection::withinAdminScope($adminManaged, Sites::limitedTo($this->db, $targetUser), $rawAllowedSites, $ownerSiteIds);
    }

    /**
     * Only a signed-in human (never an AI connection / token, never an operator proxy row) may edit or revoke connections.
     *
     * @return array<string, mixed>|null
     */
    private function humanUser(): ?array
    {
        if ($this->app->auth()->connection() !== null) {
            return null;
        }
        $user = $this->app->auth()->user();
        if ($user === null || ($user['operator_user_id'] ?? null) !== null) {
            return null;
        }

        return $user;
    }

    /**
     * Loads a single connection owned by $user (never another user's connection, even for administrators).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    private function loadOwnConnection(array $user, string $kind, string $id): ?array
    {
        if ($id === '') {
            return null;
        }
        if ($kind === 'token') {
            $tokenId = $this->db->internalId('api_tokens', $id);
            $row = $tokenId > 0 ? $this->db->one("SELECT * FROM {api_tokens} WHERE token_id = ? AND user_id = ? AND kind = 'token'", [$tokenId, $user['user_id']]) : null;
            if ($row === null) {
                return null;
            }
            $allowedRaw = array_key_exists('allowed_sites', $row) && $row['allowed_sites'] !== null ? (string) $row['allowed_sites'] : null;

            return [
                'kind' => 'token',
                'id' => (string) $row['public_id'],
                'name' => (string) $row['name'],
                'access' => (string) $row['access'],
                'weakest_access' => (string) $row['access'],
                'tool_set' => (string) $row['tool_set'],
                'allowed_sites' => $allowedRaw,
                'common_allowed_sites' => ClaudeConnection::parseAllowedSites($allowedRaw),
                'created_at' => (string) $row['created_at'],
                'used_at' => $row['used_at'] !== null ? (string) $row['used_at'] : null,
                'expires_at' => $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
            ];
        }
        if ($kind === 'app') {
            $now = date('Y-m-d H:i:s');
            $rows = $this->db->all("SELECT name, access, tool_set, allowed_sites, created_at, used_at, expires_at FROM {api_tokens} WHERE client_id = ? AND user_id = ? AND kind <> 'token' AND expires_at > ? ORDER BY token_id DESC", [$id, $user['user_id'], $now]);
            if ($rows === []) {
                return null;
            }
            $accesses = array_map(static fn (array $r): string => (string) $r['access'], $rows);
            $rawSites = array_map(static fn (array $r): ?string => array_key_exists('allowed_sites', $r) && $r['allowed_sites'] !== null ? (string) $r['allowed_sites'] : null, $rows);
            $strongest = 'read';
            foreach ($accesses as $a) {
                if (ClaudeConnection::accessRank($a) > ClaudeConnection::accessRank($strongest)) {
                    $strongest = $a;
                }
            }
            $usedDates = array_values(array_filter(array_map(static fn (array $r): ?string => $r['used_at'] !== null ? (string) $r['used_at'] : null, $rows)));
            $expiresDates = array_values(array_filter(array_map(static fn (array $r): ?string => $r['expires_at'] !== null ? (string) $r['expires_at'] : null, $rows)));

            return [
                'kind' => 'app',
                'id' => $id,
                'name' => (string) $rows[0]['name'],
                'access' => $strongest,
                'weakest_access' => ClaudeConnection::weakestAccess($accesses),
                'tool_set' => (string) $rows[0]['tool_set'],
                'allowed_sites' => ClaudeConnection::combineAllowedSites($rawSites),
                'common_allowed_sites' => ClaudeConnection::commonAllowedSiteIds($rawSites),
                'created_at' => (string) min(array_column($rows, 'created_at')),
                'used_at' => $usedDates !== [] ? max($usedDates) : null,
                'expires_at' => $expiresDates !== [] ? max($expiresDates) : null,
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $connection
     * @param list<string>|null $selectedSites
     */
    private function renderEdit(array $user, array $connection, ?string $selectedAccess = null, ?string $selectedToolSet = null, ?array $selectedSites = null, ?string $reauthError = null): Response
    {
        $selectableSites = ClaudeConnection::selectableSites($this->db, $user);
        $siteSummary = ClaudeConnection::siteSummary($connection['allowed_sites'], $selectableSites);
        $commonAllowed = $connection['common_allowed_sites'];
        $commonAllowedPublicIds = $commonAllowed === null
            ? array_column($selectableSites, 'public_id')
            : array_values(array_map(static fn (array $s): string => $s['public_id'], array_filter($selectableSites, static fn (array $s): bool => in_array($s['site_id'], $commonAllowed, true))));

        return $this->view('edit', 'Edit AI connection', [
            'connection' => $connection,
            'role' => t(Auth::TYPES[(int) $user['admin']] ?? ''),
            'offered' => Catalog::offered($this->app->settings()),
            'selectedAccess' => $selectedAccess ?? (string) $connection['access'],
            'selectedToolSet' => $selectedToolSet ?? (string) $connection['tool_set'],
            'selectableSites' => $selectableSites,
            'selectedSites' => $selectedSites ?? $siteSummary['selected_public_ids'],
            'commonAllowedPublicIds' => $commonAllowedPublicIds,
            'weakestAccessRank' => ClaudeConnection::accessRank((string) $connection['weakest_access']),
            'ownFresh' => $this->app->auth()->ownFreshSeconds(),
            'reauthError' => $reauthError === null ? null : ($reauthError === 'The current password is not correct.' ? t('The password is not correct.') : t($reauthError)),
        ]);
    }
}
