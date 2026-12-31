<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * The site address (setting site_url), derived from the primary host name, and the server's say over it. TALEA_SITE_URL, when set,
 * wins for owner 1's site 1: the container applies it on every start (`php system/docker.php site-url` in docker/entrypoint.sh,
 * never on a page request); while it is set the primary host name cannot be changed or removed in the admin or over MCP.
 */
final class SiteUrl
{
    public const string PATTERN = '#^https?://[a-z0-9.-]+(:\d+)?$#i';

    public const string LOCKED_MESSAGE = 'The primary host name and site address are set by the server (TALEA_SITE_URL). They are applied when the site starts: change TALEA_SITE_URL in the hosting and restart the site.';

    /** The address the server sets (TALEA_SITE_URL without a trailing slash); '' = none, the stored setting rules. */
    public static function fromEnvironment(): string
    {
        return self::normalize(Config::env('SITE_URL'));
    }

    /** Whether $url is a valid site address: http(s) scheme, host name and optional port, no path or query. */
    public static function isValid(string $url): bool
    {
        return preg_match(self::PATTERN, $url) === 1;
    }

    /** The host name of $url in lower case (no port), or '' when $url has none. */
    public static function hostOf(string $url): string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);

        return is_string($host) ? rtrim(strtolower($host), '.') : '';
    }

    /**
     * The address in one shape: scheme and host in lower case, no trailing slash, no trailing dot of the host, no port that is the
     * scheme's default. An address that is not just scheme, host and port (a path, a query, a user) is returned as it is, without a
     * trailing slash – the validator refuses it.
     */
    public static function normalize(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || !in_array($parts['path'] ?? '', ['', '/'], true) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user'])) {
            return rtrim($url, '/');
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;

        return $scheme . '://' . rtrim(strtolower($parts['host']), '.') . ($port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) ? ':' . $port : '');
    }

    /**
     * Derives the site address for $siteId and primary host $host using exclusively stored database records (never untrusted Host or
     * X-Forwarded-* headers): keeps the site's current scheme and non-default port, falling back to site 1's stored site_url and
     * finally to https with no port.
     */
    public static function forHost(Db $db, int $siteId, string $host): string
    {
        $host = Sites::normalizeHost($host) ?? rtrim(strtolower(trim($host)), '.');
        $sourceUrl = '';
        $prefix = $siteId === 1 ? $db->ownerPrefix : (string) ($db->value('SELECT prefix FROM {sites} WHERE site_id = ?', [$siteId]) ?? '');
        $candidates = array_values(array_unique(array_filter([$prefix, $db->ownerPrefix, $db->installPrefix])));
        foreach ($candidates as $candidatePrefix) {
            $candidateDb = $db->forSite($candidatePrefix);
            if (!$candidateDb->tableExists('settings')) {
                continue;
            }
            $value = self::normalize((string) ($candidateDb->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''));
            if ($value !== '' && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                $sourceUrl = $value;
                break;
            }
        }
        $scheme = strtolower((string) parse_url($sourceUrl, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            $scheme = 'https';
        }
        $port = parse_url($sourceUrl, PHP_URL_PORT);
        $portPart = $port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80)) ? ':' . $port : '';

        return self::normalize($scheme . '://' . $host . $portPart);
    }

    /**
     * How many accounts would lose every passkey that works on the site when its address changes from $old to $new: passkeys belong to
     * the host (user_passkeys.rp_id), so with another host they sign in no more and the account falls back to password plus second step.
     * 0 when the host stays the same (or there was none).
     */
    public static function passkeyFallbacks(Db $db, string $old, string $new): int
    {
        return self::passkeyFallbacksForHost($db, Passkey::rpId($old), Passkey::rpId($new));
    }

    /** How many accounts would lose their working passkeys if the host changes from $oldHost to $newHost ('' = removed). */
    public static function passkeyFallbacksForHost(Db $db, string $oldHost, string $newHost): int
    {
        return self::passkeyFallbacksForHosts($db, [$oldHost], $newHost);
    }

    /**
     * How many accounts have passkeys on any of $oldHosts (excluding $newHost) without a replacement passkey on $newHost.
     * Covers diverged installations where stored site_url and site_domains primary hold different host names.
     *
     * @param list<string> $oldHosts
     */
    public static function passkeyFallbacksForHosts(Db $db, array $oldHosts, string $newHost): int
    {
        $newHost = strtolower(trim($newHost));
        $hosts = array_values(array_unique(array_filter(
            array_map(static fn (string $h): string => strtolower(trim($h)), $oldHosts),
            static fn (string $h): bool => $h !== '' && $h !== $newHost,
        )));
        if ($hosts === []) {
            return 0;
        }
        $placeholders = implode(', ', array_fill(0, count($hosts), '?'));
        if ($newHost === '') {
            return (int) $db->value("SELECT COUNT(DISTINCT k.user_id) FROM {user_passkeys} k WHERE k.rp_id IN ($placeholders)", $hosts);
        }

        return (int) $db->value(
            "SELECT COUNT(DISTINCT k.user_id) FROM {user_passkeys} k WHERE k.rp_id IN ($placeholders) AND NOT EXISTS (SELECT 1 FROM {user_passkeys} n WHERE n.user_id = k.user_id AND n.rp_id = ?)",
            [...$hosts, $newHost],
        );
    }

    /**
     * Whether the server's address rules this site: TALEA_SITE_URL is the address of the install, that is of the first owner's site 1 (the install prefix).
     * A further site has its own address (its domains), which its administrator edits like any setting.
     */
    public static function locked(Db $db): bool
    {
        return self::fromEnvironment() !== '' && $db->prefix === $db->installPrefix;
    }

    /** Whether TALEA_SITE_URL locks $siteId of $db's owner (true only for owner 1's site 1, regardless of which site manages it). */
    public static function lockedForSite(Db $db, int $siteId): bool
    {
        return self::fromEnvironment() !== '' && $db->ownerPrefix === $db->installPrefix && $siteId === 1;
    }

    /**
     * Detects when an existing installation's stored site_url and primary host name in site_domains both exist and differ.
     * Pure read: never overwrites either value.
     *
     * @return array{site_url: string, site_url_host: string, primary_host: string, primary_verified: bool}|null
     */
    public static function divergence(Db $db, int $siteId): ?array
    {
        if (!$db->tableExists('site_domains')) {
            return null;
        }
        $primary = $db->one("SELECT host, verified_at FROM {site_domains} WHERE site_id = ? AND kind = 'domain' AND is_primary = TRUE ORDER BY domain_id LIMIT 1", [$siteId]);
        if ($primary === null) {
            return null;
        }
        $primaryHost = (string) $primary['host'];
        $prefix = $siteId === 1 ? $db->ownerPrefix : (string) ($db->value('SELECT prefix FROM {sites} WHERE site_id = ?', [$siteId]) ?? '');
        if ($prefix === '') {
            return null;
        }
        $siteDb = $db->forSite($prefix);
        if (!$siteDb->tableExists('settings')) {
            return null;
        }
        $storedUrl = self::normalize((string) ($siteDb->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''));
        $urlHost = self::hostOf($storedUrl);
        if ($urlHost === '' || $urlHost === $primaryHost) {
            return null;
        }

        return [
            'site_url' => $storedUrl,
            'site_url_host' => $urlHost,
            'primary_host' => $primaryHost,
            'primary_verified' => Domains::isVerified($db, $primary),
        ];
    }

    /**
     * Derives and writes site_url for $siteId from its verified primary host $host when the site's tables are ready.
     * With $onlyWhenEmpty, leaves any existing non-empty site_url untouched (used by automatic paths such as adding or
     * verifying a host, or provisioning a new site). Never writes from an unverified host. Returns true when site_url changed.
     */
    public static function syncForSite(Db $db, int $siteId, string $host, ?App $app = null, string $reason = 'primary host', bool $onlyWhenEmpty = false): bool
    {
        $host = Sites::normalizeHost($host) ?? rtrim(strtolower(trim($host)), '.');
        if ($host === '' || !$db->tableExists('site_domains')) {
            return false;
        }
        $domain = $db->one("SELECT host, verified_at FROM {site_domains} WHERE site_id = ? AND host = ? AND kind = 'domain' LIMIT 1", [$siteId, $host]);
        if ($domain === null || !Domains::isVerified($db, $domain)) {
            return false;
        }
        $site = $db->tableExists('sites') ? $db->one('SELECT prefix, ready_at FROM {sites} WHERE site_id = ?', [$siteId]) : null;
        $prefix = $site !== null ? (string) $site['prefix'] : ($siteId === 1 ? $db->ownerPrefix : '');
        if ($prefix === '' || ($site !== null && $site['ready_at'] === null)) {
            return false;
        }
        $siteDb = $db->forSite($prefix);
        if (!$siteDb->tableExists('settings')) {
            return false;
        }
        $oldUrl = trim((string) ($siteDb->value("SELECT value FROM {settings} WHERE name = 'site_url'") ?? ''));
        if ($onlyWhenEmpty && $oldUrl !== '') {
            return false;
        }
        $newUrl = self::forHost($db, $siteId, $host);
        if ($oldUrl === $newUrl) {
            return false;
        }
        if ($app !== null && $app->db()->prefix === $siteDb->prefix && $app->db()->ownerPrefix === $siteDb->ownerPrefix) {
            $changed = self::change($app, $newUrl, $reason);
            $app->request->setOrigin($newUrl);

            return $changed;
        }
        $siteDb->upsert('settings', ['name' => 'site_url', 'value' => $newUrl], ['name']);
        \Talea\Front\Cache::clearAll();

        return true;
    }

    /**
     * Stores a new address with a change log row (old → new) and empties the page cache, since cached pages carry the canonical
     * addresses. false = it already was the address.
     */
    public static function change(App $app, string $url, string $reason = ''): bool
    {
        $old = $app->settings()->get('site_url');
        if ($old === $url) {
            return false;
        }
        $app->settings()->set('site_url', $url);
        \Talea\Admin\ChangeLog::write($app, 'settings', 'site_url', ($old !== '' ? $old : '–') . ' → ' . $url, $reason);
        \Talea\Front\Cache::clear();

        return true;
    }
}
