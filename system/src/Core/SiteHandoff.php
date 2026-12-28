<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Browser-bound one-time handoffs and centralized sign-in helpers (part of Sites, table handoff_tokens).
 *
 * Every handoff token – centralized sign-in via site 1, site switcher, cross-owner operator handoff, and remote passkey
 * proof – is single-use, short-lived (60 s UTC), stored only as sha256, bound to its confirmed target host, to the
 * initiating browser's first-party flow cookie (flow_hash, PKCE-style against login CSRF) and to the visitor network.
 * Tokens travel only in POST bodies and SameSite=Lax first-party cookies (never in URLs, access logs or Referer headers).
 */
trait SiteHandoff
{
    public const string FLOW_COOKIE = 'tl_auth_flow';
    public const string CLAIM_COOKIE = 'tl_handoff_claim';
    public const int FLOW_SECONDS = 600;
    public const array HANDOFF_PURPOSES = ['login', 'switch', 'proof'];
    public const array HANDOFF_PROOF_KINDS = ['password', 'code', 'backup', 'passkey'];

    /**
     * Where a handoff may land after sign-in: a strictly validated relative admin query (module=… or action=oauth or
     * action=account[&tab=…]), or null. Never a host, scheme, protocol-relative URL or path, preventing open redirects.
     */
    public static function landing(string $to): ?string
    {
        if (preg_match('/^module=[a-z_]{1,30}(&(action|status|id|tab)=[A-Za-z0-9_-]{1,40}){0,3}$/D', $to) === 1) {
            return $to;
        }
        if ($to === 'action=oauth' || preg_match('/^action=account(&tab=(details|password|sign-in|claude))?$/D', $to) === 1) {
            return $to;
        }

        return null;
    }

    /** Cookie name for the initiating browser's flow secret; uses the __Host- prefix whenever HTTPS at root path applies. */
    public static function flowCookieName(Request $request): string
    {
        return self::useHostCookiePrefix($request) ? '__Host-' . self::FLOW_COOKIE : self::FLOW_COOKIE;
    }

    /** Cookie name for the two-step POST->GET claim handoff; uses the __Host- prefix whenever HTTPS at root path applies. */
    public static function claimCookieName(Request $request): string
    {
        return self::useHostCookiePrefix($request) ? '__Host-' . self::CLAIM_COOKIE : self::CLAIM_COOKIE;
    }

    /** RFC 6265bis: __Host- cookies require Secure, Path=/ and no Domain attribute. */
    public static function useHostCookiePrefix(Request $request): bool
    {
        return $request->isHttps() && $request->basePath() === '';
    }

    /** Commitment hash sent through redirects while the raw secret stays in the target host's HttpOnly flow cookie. */
    public static function flowHash(string $secret): string
    {
        return hash('sha256', 'talea-flow|' . $secret);
    }

    /** Creates and sets a fresh browser-binding flow cookie on the current host and returns its raw 64-hex secret. */
    public static function issueFlowCookie(Session $session, Request $request): string
    {
        $secret = bin2hex(random_bytes(32));
        $name = self::flowCookieName($request);
        $session->cookie($name, $secret, time() + self::FLOW_SECONDS);
        $_COOKIE[$name] = $secret;

        return $secret;
    }

    /** Reads the 64-hex flow cookie of this request, or '' when absent or malformed. */
    public static function readFlowCookie(Request $request): string
    {
        $cookie = $_COOKIE[self::flowCookieName($request)] ?? '';

        return is_string($cookie) && preg_match('/^[a-f0-9]{64}$/', $cookie) === 1 ? $cookie : '';
    }

    public static function clearFlowCookie(Session $session, Request $request): void
    {
        $name = self::flowCookieName($request);
        $session->cookie($name, '', time() - 86400);
        unset($_COOKIE[$name]);
    }

    /** Stores the one-time handoff token briefly in a first-party SameSite=Lax cookie for the immediate same-origin GET claim. */
    public static function setClaimCookie(Session $session, Request $request, string $token): void
    {
        $name = self::claimCookieName($request);
        $session->cookie($name, $token, time() + self::HANDOFF_SECONDS);
        $_COOKIE[$name] = $token;
    }

    /** Reads the 64-hex claim cookie of this request, or '' when absent or malformed. */
    public static function readClaimCookie(Request $request): string
    {
        $cookie = $_COOKIE[self::claimCookieName($request)] ?? '';

        return is_string($cookie) && preg_match('/^[a-f0-9]{64}$/', $cookie) === 1 ? $cookie : '';
    }

    public static function clearClaimCookie(Session $session, Request $request): void
    {
        $name = self::claimCookieName($request);
        $session->cookie($name, '', time() - 86400);
        unset($_COOKIE[$name]);
    }

    /**
     * The confirmed primary host of site 1 for centralized sign-in (only in multisite mode): a verified host of site 1,
     * preferring real primary domains over preview addresses, or null if site 1 has no verified host yet.
     */
    public static function primaryLoginHost(Db $db): ?string
    {
        if (!self::enabled() || !$db->tableExists('site_domains')) {
            return null;
        }
        $rows = $db->all('SELECT host, is_primary, verified_at, kind FROM {site_domains} WHERE site_id = 1 ORDER BY is_primary DESC, CASE WHEN kind = \'domain\' THEN 0 ELSE 1 END, domain_id');
        foreach ($rows as $row) {
            $host = (string) $row['host'];
            if ($row['verified_at'] !== null || (Owners::isFirst($db) && Domains::envVerified($host))) {
                return $host;
            }
        }

        return null;
    }

    /** Whether this request is already running on the owner's primary login host (or multisite is off). */
    public static function isPrimaryLoginHost(App $app): bool
    {
        if (!self::enabled() || $app->site === null) {
            return true;
        }
        $primary = self::primaryLoginHost($app->db());
        if ($primary === null) {
            return true;
        }

        return (int) $app->site['site_id'] === 1 && (string) ($app->site['host'] ?? '') === $primary;
    }

    /**
     * Confirmed origin (scheme + confirmed host + optional port) built exclusively from database records (site_domains
     * and settings.site_url), never from untrusted Host or X-Forwarded-* request headers.
     */
    public static function confirmedOrigin(Db $db, int $siteId, string $confirmedHost): string
    {
        $prefix = (string) ($db->value('SELECT prefix FROM {sites} WHERE site_id = ?', [$siteId]) ?? '');
        if ($prefix !== '') {
            $siteUrl = SiteUrl::normalize((string) ($db->forSite($prefix)->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''));
            if ($siteUrl !== '' && strtolower((string) parse_url($siteUrl, PHP_URL_HOST)) === $confirmedHost) {
                return $siteUrl;
            }
        }
        // fall back to site 1's stored site_url for scheme and port (e.g. local dev / test ports); never raw request headers
        $site1Url = SiteUrl::normalize((string) ($db->forSite($db->ownerPrefix)->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''));
        $scheme = strtolower((string) parse_url($site1Url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            $scheme = 'https';
        }
        $port = parse_url($site1Url, PHP_URL_PORT);
        $portPart = $port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) ? ':' . $port : '';

        return $scheme . '://' . $confirmedHost . $portPart;
    }

    /**
     * Resolves a target site of the current owner by public_id and optional host strictly against confirmed, verified
     * database rows (never untrusted headers or arbitrary host names). Returns null for unknown, trashed, not-ready,
     * transferring or unverified targets.
     *
     * @return array{site_id: int, public_id: string, name: string, prefix: string, host: string}|null
     */
    public static function resolveTargetSite(Db $db, string $sitePublicId, string $requestedHost = ''): ?array
    {
        if ($sitePublicId === '') {
            return null;
        }
        $site = $db->byPublicId('sites', $sitePublicId);
        if ($site === null || $site['ready_at'] === null || $site['status'] === 'trashed' || $site['transfer_to'] !== null || $site['transfer_by'] !== null) {
            return null;
        }
        $siteId = (int) $site['site_id'];
        $host = null;
        if ($requestedHost !== '') {
            $norm = self::normalizeHost($requestedHost);
            if ($norm === null) {
                return null;
            }
            $row = $db->one('SELECT host, verified_at FROM {site_domains} WHERE site_id = ? AND host = ?', [$siteId, $norm]);
            if ($row === null || ($row['verified_at'] === null && !(Owners::isFirst($db) && Domains::envVerified($norm)))) {
                return null;
            }
            $host = (string) $row['host'];
        } else {
            $rows = $db->all('SELECT host, verified_at, is_primary, kind FROM {site_domains} WHERE site_id = ? ORDER BY is_primary DESC, CASE WHEN kind = \'domain\' THEN 0 ELSE 1 END, domain_id', [$siteId]);
            foreach ($rows as $row) {
                $candidate = (string) $row['host'];
                if ($row['verified_at'] !== null || (Owners::isFirst($db) && Domains::envVerified($candidate))) {
                    $host = $candidate;
                    break;
                }
            }
        }
        if ($host === null) {
            return null;
        }

        return [
            'site_id' => $siteId,
            'public_id' => (string) $site['public_id'],
            'name' => (string) ($site['name'] !== '' ? $site['name'] : $site['slug']),
            'prefix' => (string) $site['prefix'],
            'host' => $host,
        ];
    }

    /** Signs a short-lived broker request (remote passkey proof or passkey setup) with the owner's site-1 key. @param array<string, scalar> $payload */
    public static function signBrokerRequest(Db $db, array $payload): string
    {
        ksort($payload);
        $site1 = $db->forSite($db->ownerPrefix);
        $key = (new Antispam($site1, new Settings($site1)))->key();

        return hash_hmac('sha256', 'talea-central-broker|' . json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $key);
    }

    /** Verifies a signed broker request from signBrokerRequest(). @param array<string, scalar> $payload */
    public static function verifyBrokerRequest(Db $db, array $payload, string $signature): bool
    {
        if (preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            return false;
        }
        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp < time() || $exp > time() + self::FLOW_SECONDS + 60) {
            return false;
        }

        return hash_equals(self::signBrokerRequest($db, $payload), $signature);
    }

    /**
     * Issues a one-time handoff token: only its sha256 is stored, bound to target site, confirmed target host,
     * initiating browser (flow_hash), visitor network, purpose and optional remember grant / fresh proof / landing query.
     */
    public static function handoffToken(
        Db $db,
        int $userId,
        int $siteId,
        string $targetHost,
        string $flowHash,
        string $network,
        string $purpose = 'login',
        ?string $remember = null,
        ?string $proofKind = null,
        ?string $landing = null,
    ): string {
        $db->run('DELETE FROM {handoff_tokens} WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 3600)]);
        if (preg_match('/^[a-f0-9]{64}$/', $flowHash) !== 1) {
            throw new \InvalidArgumentException('A browser flow binding is required for every handoff token.');
        }
        $normHost = self::normalizeHost($targetHost);
        $domainRow = $normHost === null ? null : $db->one('SELECT host, verified_at FROM {site_domains} WHERE site_id = ? AND host = ?', [$siteId, $normHost]);
        if ($domainRow === null || ($domainRow['verified_at'] === null && !(Owners::isFirst($db) && Domains::envVerified($normHost)))) {
            throw new \DomainException('The target host is not a confirmed host of this site.');
        }
        if (!in_array($purpose, self::HANDOFF_PURPOSES, true)) {
            throw new \InvalidArgumentException('Unknown handoff purpose.');
        }
        if ($proofKind !== null && !in_array($proofKind, self::HANDOFF_PROOF_KINDS, true)) {
            throw new \InvalidArgumentException('Unknown proof kind.');
        }
        $user = $db->one('SELECT user_id, admin, sites_limited, blocked FROM {users} WHERE user_id = ?', [$userId]);
        if ($user === null || !empty($user['blocked']) || !self::allows($db, $user, $siteId)) {
            throw new \DomainException('This person may not work on that site.');
        }
        if (($moving = self::transferRefusal($db, $siteId, true)) !== null) {
            throw new \DomainException($moving);
        }
        $safeLanding = $landing !== null && $landing !== '' ? self::landing($landing) : null;
        $token = bin2hex(random_bytes(32));
        // UTC: the token is written on one site and claimed on another, and the two may run in different time zones
        $db->insert('handoff_tokens', [
            'token_hash' => hash('sha256', $token),
            'user_id' => $userId,
            'site_id' => $siteId,
            'target_host' => (string) $domainRow['host'],
            'flow_hash' => $flowHash,
            'network_hash' => self::networkHash($network),
            'purpose' => $purpose,
            'proof_kind' => $proofKind,
            'landing' => $safeLanding,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::HANDOFF_SECONDS),
            'remember' => $remember,
        ]);

        return $token;
    }

    private static function networkHash(string $network): string
    {
        return hash('sha256', 'talea-handoff|' . $network);
    }

    /** Checks without consuming whether a token is currently pending for this site and confirmed host (used by POST /admin/handoff). */
    public static function handoffPending(Db $db, string $token, int $siteId, string $currentHost): bool
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1 || $currentHost === '') {
            return false;
        }

        return $db->value(
            'SELECT 1 FROM {handoff_tokens} WHERE token_hash = ? AND used_at IS NULL AND expires_at > ? AND site_id = ? AND target_host = ?',
            [hash('sha256', $token), gmdate('Y-m-d H:i:s'), $siteId, $currentHost],
        ) !== null;
    }

    /**
     * Atomically claims a one-time handoff token on its confirmed target site and host for the browser that started the
     * flow. A proof token is only claimed when $expectedUserId matches the token's user_id (otherwise untouched and refused).
     *
     * @return array{user_id: int, purpose: string, remember: ?string, proof_kind: ?string, landing: ?string}|null
     */
    public static function claimHandoff(
        Db $db,
        string $token,
        int $siteId,
        string $currentHost,
        string $flowSecret,
        string $network,
        ?int $expectedUserId = null,
    ): ?array {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1 || preg_match('/^[a-f0-9]{64}$/', $flowSecret) !== 1 || $currentHost === '') {
            return null;
        }
        if (self::transferRefusal($db, $siteId) !== null) {
            return null;
        }
        $hash = hash('sha256', $token);
        $now = gmdate('Y-m-d H:i:s');
        $claimed = $db->run(
            "UPDATE {handoff_tokens} SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ? AND site_id = ? AND target_host = ? AND flow_hash = ? AND network_hash = ? AND (purpose <> 'proof' OR user_id = ?)",
            [$now, $hash, $now, $siteId, $currentHost, self::flowHash($flowSecret), self::networkHash($network), $expectedUserId ?? 0],
        )->rowCount();

        if ($claimed !== 1) {
            return null;
        }
        $row = $db->one('SELECT user_id, purpose, remember, proof_kind, landing FROM {handoff_tokens} WHERE token_hash = ?', [$hash]);
        if ($row === null) {
            return null;
        }
        $userId = (int) $row['user_id'];
        $user = $db->one('SELECT user_id, admin, sites_limited, blocked FROM {users} WHERE user_id = ?', [$userId]);
        if ($user === null || !empty($user['blocked']) || !self::allows($db, $user, $siteId)) {
            return null;
        }

        return [
            'user_id' => $userId,
            'purpose' => (string) ($row['purpose'] ?: 'login'),
            'remember' => $row['remember'] === null ? null : (string) $row['remember'],
            'proof_kind' => $row['proof_kind'] === null ? null : (string) $row['proof_kind'],
            'landing' => $row['landing'] === null ? null : self::landing((string) $row['landing']),
        ];
    }
}
