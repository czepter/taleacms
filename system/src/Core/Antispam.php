<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Spam protection for visitors' forms without cookies and without CAPTCHA:
 *  - a signed timestamp (a form cannot be sent sooner than a few seconds, nor after hours),
 *  - a hidden field that a human does not see and a bot fills in (honeypot),
 *  - a limit on the number of actions from one IP address.
 */
final class Antispam
{
    /** A form sent sooner is rejected (bot); image/forms.js delays sending by the remainder (attribute data-wait). */
    public const int MIN_SECONDS = 4;

    /** The minimum age; the automated tests shorten it (TALEA_ANTISPAM_MIN, like the other TALEA_* test switches) so they do not wait four seconds per form. */
    public static function minSeconds(): int
    {
        $test = getenv('TALEA_ANTISPAM_MIN');

        return $test !== false && ctype_digit($test) ? (int) $test : self::MIN_SECONDS;
    }

    /** A form older than this is refused ('expired'): the visitor gets the page again with a new signature. */
    public const int MAX_SECONDS = 4 * 3600;

    /**
     * The longest a page with a signed form is served from the page cache (Front\Cache::limitLifetime): a quarter of MAX_SECONDS, so a
     * visitor who gets the oldest copy still has three hours to fill it in. Derived, never set on its own: changing MAX_SECONDS moves it.
     */
    public const int CACHED_AT_MOST = self::MAX_SECONDS / 4;

    public function __construct(private readonly Db $db, private readonly Settings $settings)
    {
    }

    /**
     * Secret key of the installation (form signatures, signed links, the statistics salt): derived from TALEA_SECRET_KEY when it
     * is set, so the database holds none of it; otherwise secret_key in the database, created on first use.
     */
    public function key(): string
    {
        $secret = self::environmentSecret($this->settings);
        if ($secret !== null) {
            // a further site (multisite) and a further owner's site 1 sign with a key of their own from the shared secret (site prefixes are
            // unique in the whole install), so a link of one site is void on the others; the install's own site 1 keeps the plain key
            $site = $this->db->prefix === $this->db->installPrefix ? '' : '|' . $this->db->prefix;

            return bin2hex(sodium_crypto_generichash('talea-signing|' . $secret . $site, '', 32));
        }
        $key = $this->settings->get('secret_key');
        if ($key === '') {
            $key = bin2hex(random_bytes(32));
            $this->settings->set('secret_key', $key);
        }

        return $key;
    }

    /**
     * A new signing key (links, previews, form signatures). The stored connector credentials are sealed with it, so they are
     * sealed again in the same transaction. false = nothing changed: the key comes from TALEA_SECRET_KEY (change the variable
     * instead), or the change failed.
     */
    public function renew(): bool
    {
        if (self::environmentSecret($this->settings) !== null) {
            return false;
        }
        $old = $this->key();
        $fresh = bin2hex(random_bytes(32));
        try {
            $this->db->transaction(function (Db $db) use ($old, $fresh): void {
                if ($db->tableExists('connectors')) {
                    Connectors::rekey($db, $old, $fresh);
                }
                $this->settings->set('secret_key', $fresh);
            });
        } catch (\Throwable $e) {
            error_log('Talea: the signing key could not be renewed: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /** The shortest TALEA_SECRET_KEY that is used (`openssl rand -hex 32` gives 64 characters); a shorter one is ignored and System status says so. */
    public const int SECRET_MIN_LENGTH = 32;

    /**
     * TALEA_SECRET_KEY (or the file TALEA_SECRET_KEY_FILE names) once it has replaced secret_key in the database: its first use
     * moves the stored connector credentials to it (Connectors::moveKey). null = the database key is in use (the variable is not
     * set or too short, or the move has not happened yet and is tried again on the next request).
     */
    public static function environmentSecret(Settings $settings): ?string
    {
        $secret = Config::env('SECRET_KEY');
        if (strlen($secret) < self::SECRET_MIN_LENGTH) {
            return null;
        }

        return $settings->get('secret_key') === '' || Connectors::moveKey($settings, $secret) ? $secret : null;
    }

    /**
     * Hidden fields for a form: the signed time of issue and a bot trap. The page that prints them leaves the page cache after
     * CACHED_AT_MOST, whichever element or page draws the form, so no visitor gets a signature that has run out.
     */
    public function fields(string $purpose): string
    {
        \Talea\Front\Cache::limitLifetime(self::CACHED_AT_MOST);
        $time = (string) time();

        return '<input type="hidden" name="as_time" value="' . $time . '" data-wait="' . self::minSeconds() . '"><input type="hidden" name="as_signature" value="' . hash_hmac('sha256', $purpose . '|' . $time, $this->key()) . '">'
            . '<div style="position:absolute;inset-inline-start:-9999px" aria-hidden="true"><label>' . e(t('Leave this field empty')) . ' <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
    }

    /** @return string|null reason for rejection (already translated to the site language; 'robot' is a marker, not text), null = OK */
    public function verify(Request $request, string $purpose): ?string
    {
        return match ($this->reason($request, $purpose)) {
            null => null,
            'robot' => 'robot',
            'too_fast' => t('That was too fast. Please try again in a few seconds.'),
            'expired' => t('The form has expired. Reload the page and try again.'),
            default => t('The form could not be verified. Reload the page and try again.'),
        };
    }

    /** @return 'robot'|'signature'|'too_fast'|'expired'|null code of the rejection reason (builder forms choose their message by it), null = OK */
    public function reason(Request $request, string $purpose): ?string
    {
        if ($request->post('website') !== '') {
            return 'robot';
        }
        $time = $request->postInt('as_time');
        if (!hash_equals(hash_hmac('sha256', $purpose . '|' . $time, $this->key()), $request->post('as_signature'))) {
            return 'signature';
        }
        $age = time() - $time;
        if ($age < self::minSeconds()) {
            return 'too_fast';
        }

        return $age > self::MAX_SECONDS ? 'expired' : null;
    }

    /** How many times the IP address has already performed the given action in the last $minutes. */
    public function count(string $ip, string $type, int $target, int $minutes): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM {ip_checks} WHERE type = ? AND target = ? AND ip = ? AND checked_at > NOW() - INTERVAL ? MINUTE',
            [$type, $target, self::hash($ip), $minutes],
        );
    }

    public function write(string $ip, string $type, int $target): void
    {
        $this->db->insert('ip_checks', ['ip' => self::hash($ip), 'type' => $type, 'target' => $target, 'checked_at' => date('Y-m-d H:i:s')]);
        if (random_int(1, 50) === 1) {
            self::prune($this->db);
        }
    }

    /** Deletes IP check records older than 1 day (the longest queried window is 60 minutes); returns the number of rows removed. */
    public static function prune(Db $db): int
    {
        return $db->run('DELETE FROM {ip_checks} WHERE checked_at < NOW() - INTERVAL 1 DAY')->rowCount();
    }

    /** Keeps what a key led to (the enquiry a form submission was stored as), so the same submission is recognised for a while. */
    public function remember(string $key, string $type, int $target): void
    {
        $this->write($key, $type, $target);
    }

    /** What remember() kept for the key in the last $minutes (the newest), null when nothing. */
    public function recall(string $key, string $type, int $minutes): ?int
    {
        $target = $this->db->value(
            'SELECT target FROM {ip_checks} WHERE type = ? AND ip = ? AND checked_at > NOW() - INTERVAL ? MINUTE ORDER BY checked_at DESC, check_id DESC LIMIT 1',
            [$type, self::hash($key), $minutes],
        );

        return $target === null ? null : (int) $target;
    }

    public function forget(string $key, string $type): void
    {
        $this->db->run('DELETE FROM {ip_checks} WHERE type = ? AND ip = ?', [$type, self::hash($key)]);
    }

    /** Cloudflare's published address ranges (https://www.cloudflare.com/ips/): the only senders whose CF-Connecting-IP header is believed. */
    public const array CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20',
        '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /**
     * The visitor's address, decided in one place (issue #29): REMOTE_ADDR, or behind Cloudflare (setting trusted_proxy = cloudflare)
     * the address it passes on – but only when the request really comes from a Cloudflare address, otherwise anyone could choose theirs.
     *
     * @param array<string, mixed> $server
     */
    public static function visitorIp(array $server, string $proxy): string
    {
        $peer = (string) ($server['REMOTE_ADDR'] ?? '');

        // behind a reverse proxy of the operator (TALEA_TRUSTED_PROXIES): X-Forwarded-For is read from the right, past the proxies we trust
        $trusted = array_filter(array_map('trim', explode(',', Config::env('TRUSTED_PROXIES'))));
        if ($trusted !== [] && isset($server['HTTP_X_FORWARDED_FOR']) && self::inList($peer, $trusted)) {
            foreach (array_reverse(explode(',', (string) $server['HTTP_X_FORWARDED_FOR'])) as $entry) {
                $entry = trim($entry);
                if (filter_var($entry, FILTER_VALIDATE_IP) === false) {
                    break;
                }
                if (!self::inList($entry, $trusted)) {
                    $peer = $entry;
                    break;
                }
            }
        }

        // Cloudflare may sit behind the operator's own proxy: its header counts when the resolved peer is a Cloudflare address
        if ($proxy === 'cloudflare' && isset($server['HTTP_CF_CONNECTING_IP']) && self::inList($peer, self::CLOUDFLARE)) {
            $ip = trim((string) $server['HTTP_CF_CONNECTING_IP']);

            return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : $peer;
        }

        return $peer;
    }

    /**
     * What the sign-in, reset, MCP and page-lock limits count by: the visitor's address behind the configured proxy, an IPv6 address
     * by its /64 (network()) – so visitors behind Cloudflare do not share one counter, and one IPv6 network does not get a fresh one
     * for every address it owns.
     */
    public static function visitorKey(Request $request, Settings $settings): string
    {
        return self::network(self::visitorIp($request->serverValues(), $settings->get('trusted_proxy')));
    }

    /**
     * What the limits of the public site count by (forms, newsletter, bookings, search and the beacons): a visitor whose address
     * Cloudflare passed on counts by visitorKey() – an IPv6 visitor there owns a whole /64 –, everybody else by the address of the
     * connection (Request::ip()) exactly as before, so without Cloudflare nothing changes, also for running counters.
     */
    public static function limitKey(Request $request, Settings $settings): string
    {
        return self::visitorIp($request->serverValues(), $settings->get('trusted_proxy')) === $request->ip() ? $request->ip() : self::visitorKey($request, $settings);
    }

    /** @param list<string> $entries addresses and networks (CIDR) */
    public static function inList(string $ip, array $entries): bool
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }
        foreach ($entries as $entry) {
            [$address, $bits] = str_contains($entry, '/') ? explode('/', $entry, 2) : [$entry, null];
            $network = @inet_pton($address);
            if ($network === false || strlen($network) !== strlen($packed)) {
                continue;
            }
            $bits = $bits === null ? strlen($packed) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($packed[$bytes]) ^ ord($network[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }

        return false;
    }

    /** A single-site install keeps its keys; further owners (or sites, $perSite) get their prefix in front, as the keys are row numbers or addresses. */
    public static function scopedKey(Db $db, string $key, bool $perSite = false): string
    {
        $scope = $perSite ? $db->prefix : $db->ownerPrefix;

        return $scope === $db->installPrefix ? $key : $scope . '|' . $key;
    }

    /**
     * Where the counters of the owner being served live: owner 1 (and every single-site install) keeps `storage/cache/limits`, a further owner
     * has `storage/cache/limits/<its public id>`, so a visitor's address counts per owner (an address is a key of its own on each).
     * The owner is the one App::boot gives MediaFolder; the counters that run before routing (Domains::answerEarly: the certificate question,
     * the token file) see no owner yet and stay install-wide on purpose – they answer for any host, whose owner is not known.
     * A $owner that is not a UUID is refused (it becomes a path).
     */
    public static function limitsFolder(?string $owner = null): string
    {
        $owner ??= MediaFolder::owner();
        if ($owner !== '' && !MediaFolder::isOwnerDir($owner)) {
            throw new \InvalidArgumentException('Not an owner public id.');
        }

        return TALEA_ROOT . '/storage/cache/limits' . ($owner === '' ? '' : '/' . $owner);
    }

    /**
     * Counts a request of a key in the current sliding window and returns the count: one small file per key and fixed bucket,
     * a byte appended per request (no database write), weighted with the previous bucket so bursts crossing a boundary still hit
     * the limit. $add false only reads the count. Used by the page lock, visit beacon and the firewall add-on.
     */
    public static function tally(string $key, string $kind, int $window, bool $add = true, ?float $now = null): int
    {
        $folder = self::limitsFolder();
        if (!is_dir($folder) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
            error_log('Talea: ' . $folder . ' is not writable, rate limits are NOT enforced');

            return 0;
        }
        $now ??= microtime(true);
        $bucket = intdiv((int) floor($now), $window);
        $hash = substr(hash('sha256', $key), 0, 24);
        $file = $folder . '/' . $kind . '-' . $bucket . '-' . $hash;
        if ($add) {
            if (@file_put_contents($file, '.', FILE_APPEND | LOCK_EX) === false) {
                error_log('Talea: rate-limit counter could not be written, limits are NOT enforced');
            }
        }
        clearstatcache(true, $file);
        $count = (int) @filesize($file);
        $previousFile = $folder . '/' . $kind . '-' . ($bucket - 1) . '-' . $hash;
        clearstatcache(true, $previousFile);
        $previous = is_file($previousFile) ? (int) @filesize($previousFile) : 0;
        if ($previous > 0) {
            $elapsed = $now - ($bucket * $window);
            $weight = max(0.0, ($window - $elapsed) / $window);
            $count += (int) floor($previous * $weight);
        }

        return $count;
    }

    /** Takes back one request tally() counted in the current window (a try that turned out not to count). */
    public static function untally(string $key, string $kind, int $window, ?float $now = null): void
    {
        $bucket = intdiv((int) floor($now ?? microtime(true)), $window);
        $handle = @fopen(self::limitsFolder() . '/' . $kind . '-' . $bucket . '-' . substr(hash('sha256', $key), 0, 24), 'r+');
        if ($handle === false) {
            return;
        }
        if (flock($handle, LOCK_EX)) {
            $size = (int) fstat($handle)['size'];
            if ($size > 0) {
                ftruncate($handle, $size - 1);
            }
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }

    /**
     * Whole seconds (>= 1) until another request of $key under $kind / $window will be within $limit under tally()'s sliding window.
     */
    public static function retryAfter(string $key, string $kind, int $window, int $limit, ?float $now = null): int
    {
        if ($limit <= 0) {
            return max(1, $window);
        }
        $now ??= microtime(true);
        $bucket = intdiv((int) floor($now), $window);
        $folder = self::limitsFolder();
        $hash = substr(hash('sha256', $key), 0, 24);
        $file = $folder . '/' . $kind . '-' . $bucket . '-' . $hash;
        $previousFile = $folder . '/' . $kind . '-' . ($bucket - 1) . '-' . $hash;
        clearstatcache(true, $file);
        clearstatcache(true, $previousFile);
        $current = is_file($file) ? (int) @filesize($file) : 0;
        $previous = is_file($previousFile) ? (int) @filesize($previousFile) : 0;
        $bucketEnd = (float) (($bucket + 1) * $window);

        if ($current < $limit) {
            if ($previous <= 0) {
                return 1;
            }
            $threshold = $bucketEnd - ($window * ($limit - $current) / $previous);
        } else {
            $nextBucketEnd = (float) (($bucket + 2) * $window);
            $threshold = $nextBucketEnd - ($window * $limit / $current);
        }

        $wait = max(1, (int) floor($threshold - $now) + 1);
        while (self::projectedTally($current, $previous, $bucket, $window, $now + $wait) > $limit) {
            $wait++;
        }

        return $wait;
    }

    private static function projectedTally(int $current, int $previous, int $bucket, int $window, float $at): int
    {
        $targetBucket = intdiv((int) floor($at), $window);
        if ($targetBucket === $bucket) {
            $nextCurrent = $current + 1;
            $nextPrevious = $previous;
        } elseif ($targetBucket === $bucket + 1) {
            $nextCurrent = 1;
            $nextPrevious = $current;
        } else {
            return 1;
        }
        if ($nextPrevious <= 0) {
            return $nextCurrent;
        }
        $elapsed = $at - ($targetBucket * $window);
        $weight = max(0.0, ($window - $elapsed) / $window);

        return $nextCurrent + (int) floor($nextPrevious * $weight);
    }

    /** The clean-up job: counter files older than their retention (120 seconds for 10-second view-* counters, 48 hours for 24-hour search-term-* sliding buckets, two hours for the rest). */
    public static function cleanUpCounters(): void
    {
        $now = time();
        $root = TALEA_ROOT . '/storage/cache/limits';
        foreach (glob($root . '/*') ?: [] as $file) {
            if (is_dir($file)) {
                if (MediaFolder::isOwnerDir(basename($file))) { // a further owner's counters
                    foreach (glob($file . '/*') ?: [] as $inner) {
                        if (is_file($inner) && self::counterExpired($inner, $now)) {
                            @unlink($inner);
                        }
                    }
                }
            } elseif (self::counterExpired($file, $now)) {
                @unlink($file);
            }
        }
    }

    private static function counterExpired(string $file, int $now): bool
    {
        $name = basename($file);
        $ttl = match (true) {
            str_starts_with($name, 'view-') => 120,
            str_starts_with($name, 'search-term-') => 172800,
            default => 7200,
        };
        $mtime = @filemtime($file);

        return $mtime !== false && $mtime < $now - $ttl;
    }

    /**
     * The network an address stands for when counting tries (3.3.2): an IPv4 address as it is, an IPv6 address by its
     * /64 prefix – one connection usually gets a whole /64, so counting single IPv6 addresses would count nothing.
     */
    public static function network(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12)); // an IPv4 address written as IPv6 (::ffff:1.2.3.4)
        }

        return (string) inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /** The table does not store the IP address, only its hash. */
    public static function hash(string $ip): string
    {
        return substr(hash('sha256', 'talea|' . $ip), 0, 40);
    }
}
