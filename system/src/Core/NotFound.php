<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Addresses visitors could not find (table tl_not_found): what the administrator should redirect.
 *
 * The log keeps itself useful (1.9): probes of bots looking for other systems are never recorded, an address that works
 * again (the page was published, a translation added) or has a redirect drops out, and an address the administrator
 * ignored stays out of the warning and the list for good.
 */
final class NotFound
{
    /** Paths bots probe on every site: other systems' files, APIs and admin screens. */
    public const string BOTS = '#\.(php|asp|aspx|env|git|sql|bak|ini|xml|txt|js|css|map|png|jpe?g|gif|ico|webp)$|^(wp-|wp/|wordpress|oembed/|xmlrpc|\.|cgi-bin|vendor/|admin/|_next(/|$)|_nuxt|app$|api$|actuator|phpmyadmin|owa/|autodiscover|remote/|boaform|hnap1|solr|telescope|debug)'
        // ad-network crawlers (sellers.json next to ads.txt) and app APIs probed on every site (the public API of 1.x ended in 2.0)
        . '|^sellers\.json$|^api/'
        // path traversal (@fs/../../proc/self/environ, the dev-server probe): never an address of the site
        . '|(^|/)\.\.(/|$)|^@fs/#i';

    /** At least this many visits in the period make an address worth a warning. */
    public const int HITS = 3;

    /** After this many requests of an address without a page an event is recorded once (2.8, notfound.spike). */
    public const int SPIKE = 20;

    public static function isBot(string $path): bool
    {
        return preg_match(self::BOTS, $path) === 1;
    }

    /**
     * An address under a prefix whose links carry a customer's key (also behind a language prefix). It is never kept among the
     * addresses not found: a mangled link still carries a working token.
     */
    public static function isPrivate(string $path): bool
    {
        return preg_match('#^/?(?:' . Language::TAG . '/)?(?:_booking|_reservation|_course|_f|download|mcp/upload|screen|member)/#i', $path) === 1;
    }

    /**
     * Addresses that still end in 404, were hit repeatedly in the last $days days and were not ignored. On the way, rows
     * that work again, have a redirect, or are bot probes or private addresses recorded by an older version are removed.
     *
     * @return list<array{path: string, count: int, last_seen_at: string, referrer: string, first_seen_at: ?string}>
     */
    public static function pending(App $app, int $days = 7, int $limit = 100): array
    {
        $db = $app->db();
        $audit = new Audit($app);
        $out = [];
        foreach ($db->all('SELECT path, count, last_seen_at, referrer, first_seen_at FROM {not_found} WHERE ignored_at IS NULL AND last_seen_at > NOW() - INTERVAL ? DAY AND count >= ? ORDER BY count DESC, last_seen_at DESC LIMIT 500', [$days, self::HITS]) as $r) {
            $path = (string) $r['path'];
            if (self::isBot($path) || self::isPrivate($path) || $audit->resolves('/' . $path)) {
                $db->delete('not_found', ['path' => $path]); // nothing to do about it any more

                continue;
            }
            if (count($out) < $limit) {
                $out[] = ['path' => $path, 'count' => (int) $r['count'], 'last_seen_at' => (string) $r['last_seen_at'], 'referrer' => (string) $r['referrer'], 'first_seen_at' => $r['first_seen_at'] !== null ? (string) $r['first_seen_at'] : null];
            }
        }

        return $out;
    }

    /** Addresses the administrator ignored, newest first. @return list<array{path: string, count: int, last_seen_at: string, referrer: string, first_seen_at: ?string}> */
    public static function ignored(App $app, int $limit = 100): array
    {
        return array_map(fn (array $r): array => ['path' => (string) $r['path'], 'count' => (int) $r['count'], 'last_seen_at' => (string) $r['last_seen_at'], 'referrer' => (string) $r['referrer'], 'first_seen_at' => $r['first_seen_at'] !== null ? (string) $r['first_seen_at'] : null],
            $app->db()->all('SELECT path, count, last_seen_at, referrer, first_seen_at FROM {not_found} WHERE ignored_at IS NOT NULL ORDER BY ignored_at DESC LIMIT ' . max(1, $limit)));
    }

    /**
     * What is kept of a Referer header: host and path without query or fragment ("other.example/list"), an address on this site as its path
     * ("/portraits"), '' for none. Nothing about the visitor is stored.
     */
    public static function referrer(string $referer, string $ownHost): string
    {
        if (!mb_check_encoding($referer, 'UTF-8')) {
            return ''; // a broken header must never make the 404 write fail
        }
        $parts = parse_url(trim($referer));
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            return '';
        }
        $port = (int) ($parts['port'] ?? 0); // a missing port is the scheme's default
        $host = strtolower($parts['host']) . ($port > 0 && $port !== (strtolower($parts['scheme']) === 'https' ? 443 : 80) ? ':' . $port : '');
        $path = (string) ($parts['path'] ?? '');
        $path = $path === '/' ? '' : $path;

        if ($host === strtolower($ownHost) && self::isPrivate($path)) {
            return '';
        }

        return mb_substr($host === strtolower($ownHost) ? ($path === '' ? '/' : $path) : $host . $path, 0, 255);
    }

    /** Batch size for IN (...) clauses so parameter counts stay well under SQLite 3.40's 999-parameter limit. */
    private const int IGNORE_CHUNK = 500;

    /** Hides addresses from the warning and the list; with no paths all addresses waiting now. Returns how many. */
    public static function ignore(App $app, ?array $paths = null): int
    {
        $db = $app->db();
        if ($paths === null) {
            $paths = array_column(self::pending($app, 60, 500), 'path');
        }
        $normalized = array_values(array_unique(array_map(static fn (mixed $path): string => trim((string) $path, '/'), $paths)));
        $count = 0;
        foreach (array_chunk($normalized, self::IGNORE_CHUNK) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $count += $db->run('UPDATE {not_found} SET ignored_at = NOW() WHERE path IN (' . $placeholders . ') AND ignored_at IS NULL', $chunk)->rowCount();
        }

        return $count;
    }
}
