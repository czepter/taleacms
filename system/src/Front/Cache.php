<?php

declare(strict_types=1);

namespace Talea\Front;

use Talea\Core\App;
use Talea\Core\ErrorReport;
use Talea\Core\Response;

/**
 * Full-page cache for visitors who are not signed in (files in storage/cache/pages).
 * A page from the cache costs one database query instead of dozens. Any change clears the cache, and so does a new day (texts that
 * depend on the date: the opening-hours notice, the year in the footer); five minutes after the last change the background jobs
 * build the most important pages again (maintain()), so the first visitor does not wait. Nothing personal is cached: signed-in
 * administration users, previews. Nothing is stored of a request that could not read all it shows (incomplete()).
 */
final class Cache
{
    private const string FOLDER = TALEA_ROOT . '/storage/cache/pages';

    /** Multisite: a further site's own folder (useSite()); null = site 1, the folder above. */
    private static ?string $siteFolder = null;
    private static ?string $sitePrefix = null;
    /** The install prefix (the first owner's site 1 and the folder above): clearAll() needs it to tell the owners' folders apart. */
    private static string $installPrefix = 'tl_';

    /** Set by App for every request/process, before it reads any setting: what it builds can be no newer than this. */
    public static function useInstall(string $prefix): void
    {
        self::$installPrefix = $prefix;
        self::$lifetime = null;
        self::$day = null;
        self::$noted[self::folder()] = self::generation();
    }

    /** Only a safety net: a change and a new day clear the cache anyway. */
    private const int LINK_LIFETIME = 86400;

    /** @var int|null how long what this request draws may be served from the cache (limitLifetime()); null = LINK_LIFETIME */
    private static ?int $lifetime = null;

    /** @var string|null local calendar day (YYYY-MM-DD) when limitUntilTomorrow() bound this request to today */
    private static ?string $day = null;

    /**
     * What this request draws may be served from the cache for at most $seconds (a signed form, Core\Antispam::fields): stored in the
     * file's header, so load() regenerates the page once it is older. The shortest of several calls wins.
     */
    public static function limitLifetime(int $seconds): void
    {
        self::$lifetime = min(self::$lifetime ?? self::LINK_LIFETIME, max(1, $seconds));
    }

    /**
     * What this request draws depends on today's date (date-bounded pop-ups, display conditions, notice boards): keep it in the
     * page cache only until local midnight and reject it immediately once the calendar day rolls over.
     */
    public static function limitUntilTomorrow(): void
    {
        $now = time();
        self::$day = date('Y-m-d', $now);
        self::limitLifetime(max(1, strtotime('tomorrow', $now) - $now));
    }

    /** How long after the last change the cache is warmed: a series of saves is warmed once, after the last one. */
    private const int WARM_DELAY = 300;

    /** At most this many addresses of the sitemap are warmed, the most important first (its priority). */
    private const int WARM_PAGES = 300;

    /** @var array<string, string> folder => its generation when the App was built: a page built across a clear() is not saved */
    private static array $noted = [];

    /** Ad and campaign tracking parameters: they do not change the page, so the cache should not be bypassed for them. */
    private const string TRACKING_PARAMS = '/^(utm_[a-z]+|fbclid|gclid|gbraid|wbraid|msclkid|dclid|tl_[a-z]+|_ga|_gl|yclid|igshid|ref)$/';

    /** @var resource|null lock of the page this request is regenerating right now */
    private static $lock = null;

    /** The file of that lock: the page that is then saved may go to another one. */
    private static string $lockFile = '';

    /** @var array<string, true> the errors of this request's failed reads; not empty = its output is not stored */
    private static array $incomplete = [];

    /**
     * Something this request shows could not be read: nothing it produces is stored, and each distinct error is logged once.
     *
     * @param array<string, mixed> $context for ErrorReport::capture
     */
    public static function incomplete(\Throwable $e, array $context = []): void
    {
        $key = $e::class . '|' . $e->getMessage() . '|' . $e->getFile() . ':' . $e->getLine();
        if (!isset(self::$incomplete[$key])) {
            self::$incomplete[$key] = true;
            ErrorReport::log($e, ErrorReport::capture($e, 'warning', $context));
        }
    }

    /**
     * For a catch of \Throwable on the public site, which leaves out a part of the output: when a database error is behind it, the
     * part may be back at the next request, so the request is not stored (and the error is logged here: true). Anything else is
     * broken until somebody repairs it, so the page without it stays cacheable.
     *
     * @param array<string, mixed> $context for ErrorReport::capture
     */
    public static function lostRead(\Throwable $e, array $context = []): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException) {
                self::incomplete($e, $context);

                return true;
            }
        }

        return false;
    }

    /**
     * For what the public site reads: a database error gives $otherwise (which must claim nothing) and the request is not stored.
     * The administration and MCP read without it, so they get the error.
     *
     * @template T
     * @template F
     * @param callable(): T $read
     * @param F $otherwise
     * @return T|F
     */
    public static function readable(callable $read, mixed $otherwise = null): mixed
    {
        try {
            return $read();
        } catch (\PDOException $e) {
            self::incomplete($e);

            return $otherwise;
        }
    }

    /** A further site's pages go to their own folder (storage/cache/pages-tl2_), so clearing one site never empties another. */
    public static function useSite(?string $prefix): void
    {
        self::$sitePrefix = $prefix;
        self::$siteFolder = $prefix === null ? null : self::FOLDER . '-' . $prefix;
    }

    /** The prefix useSite() was given (null = site 1); an MCP call on a sibling site restores it afterwards. */
    public static function site(): ?string
    {
        return self::$sitePrefix;
    }

    public static function folder(): string
    {
        return self::$siteFolder ?? self::FOLDER;
    }

    public static function load(App $app): ?Response
    {
        $number = max(1, $app->request->getInt('page', 1));
        $file = self::file($app, $number);
        if ($file === null) {
            return null;
        }
        // only a list reads the number and has a file per number; any other page has the file of page 1, whose header says so
        if ($number > 1 && !is_file($file)) {
            $first = (string) self::file($app, 1);
            $header = json_decode(explode("\n", (string) @file_get_contents($first), 2)[0], true);
            if (($header['paged'] ?? null) === false) {
                $file = $first;
            }
        }
        if (!is_file($file)) {
            return null;
        }
        [$header, $html] = explode("\n", (string) file_get_contents($file), 2) + [1 => ''];
        $meta = json_decode($header, true);
        if (!is_array($meta) || $html === '') {
            return null;
        }
        $mtime = @filemtime($file);
        if ($mtime === false) {
            return null;
        }
        $now = time();
        // the page's own limit (a signed form: Core\Antispam::CACHED_AT_MOST, or midnight via limitUntilTomorrow()), never longer than the safety net
        $lifetime = min(self::LINK_LIFETIME, max(1, (int) ($meta['lifetime'] ?? self::LINK_LIFETIME)));
        $today = date('Y-m-d', $now);
        $dayChanged = is_string($meta['day'] ?? null) && ($meta['day'] !== $today || date('Y-m-d', $mtime) !== $today);
        if ($dayChanged || $mtime <= $now - $lifetime) {
            // An expired page is regenerated by whoever comes first; others arriving in the same second still get the old
            // one (for at most a minute longer), unless a day-bound page's calendar day has rolled over.
            $lock = @fopen($file . '.lock', 'c');
            if ($lock === false || flock($lock, LOCK_EX | LOCK_NB)) {
                self::$lock = $lock ?: null; // held until save() or the end of the request
                self::$lockFile = $file . '.lock';

                return null;
            }
            fclose($lock);
            if ($dayChanged || $mtime <= $now - $lifetime - 60) {
                return null;
            }
        }
        // the browser may keep the page and only ask whether it has changed (304 without a body); only reached within the page's
        // lifetime, so a 304 never confirms a copy whose form signature or date window has expired
        $etag = self::weakEtag(substr(md5($file . $mtime), 0, 16));
        $headers = ['Content-Type' => 'text/html; charset=utf-8', 'X-Cache' => 'talea', 'ETag' => $etag, 'Cache-Control' => 'no-cache'];
        if (self::etagMatches(self::ifNoneMatch($app), $etag)) {
            return new Response('', 304, $headers);
        }
        $server = $_SERVER + $app->request->serverValues();
        $ua = (string) ($server['HTTP_USER_AGENT'] ?? '');
        if (!empty($meta['news_id']) && $ua !== '' && !Stats::isBot($ua) && !Stats::isPrefetch($server)) { // the warm-up sends no user agent; crawlers and prefetches are not visits
            $app->db()->run('UPDATE {news} SET visit = visit + 1 WHERE news_id = ?', [(int) $meta['news_id']]);
        }

        return new Response($html, 200, $headers);
    }

    /** A weak entity tag (RFC 9110 §8.8.3): stays unchanged behind Caddy's encode zstd gzip. */
    public static function weakEtag(string $token): string
    {
        return 'W/"' . $token . '"';
    }

    /**
     * Whether an If-None-Match header matches $etag under weak comparison (RFC 9110 §13.1.2).
     * Accepts *, comma-separated entity tags, optional W/ prefixes on either side, and compression suffixes
     * (-gzip, -zstd, -br, -deflate) added by reverse proxies such as Apache mod_deflate.
     */
    public static function etagMatches(?string $header, string $etag): bool
    {
        if ($header === null) {
            return false;
        }
        $header = trim($header);
        if ($header === '') {
            return false;
        }
        $target = self::normalizeEtag($etag);
        if ($target === null) {
            return false;
        }
        if ($header === '*') {
            return true;
        }
        foreach (explode(',', $header) as $candidate) {
            if (self::normalizeEtag($candidate) === $target) {
                return true;
            }
        }

        return false;
    }

    /**
     * Builds a 200 or 304 Not Modified response for a feed or SEO endpoint with a content-hashed weak ETag
     * and Cache-Control: no-cache so setting and content changes take effect immediately on revalidation.
     */
    public static function conditionalResponse(string $body, string $contentType, ?string $ifNoneMatch = null): Response
    {
        $etag = self::weakEtag(substr(md5($body), 0, 16));
        $headers = ['Content-Type' => $contentType, 'ETag' => $etag, 'Cache-Control' => 'no-cache'];
        $header = $ifNoneMatch ?? (is_string($_SERVER['HTTP_IF_NONE_MATCH'] ?? null) ? $_SERVER['HTTP_IF_NONE_MATCH'] : null);
        if (self::etagMatches($header, $etag)) {
            return new Response('', 304, $headers);
        }

        return new Response($body, 200, $headers);
    }

    /** The request's If-None-Match header, checking $_SERVER first and falling back to the Request's server array. */
    public static function ifNoneMatch(App $app): ?string
    {
        $header = $_SERVER['HTTP_IF_NONE_MATCH'] ?? $app->request->serverValues()['HTTP_IF_NONE_MATCH'] ?? null;

        return is_string($header) ? $header : null;
    }

    private static function normalizeEtag(string $tag): ?string
    {
        if (preg_match('/^(?:W\/)?"([^"]+)"$/', trim($tag), $m) !== 1) {
            return null;
        }

        return (string) preg_replace('/(?<=.)-(?:gzip|zstd|br|deflate)$/i', '', $m[1]);
    }

    /** $paged: the page reads ?page=N (PageFrame::$paged); one that does not is stored once, as page 1. Returns the weak ETag when stored. */
    public static function save(App $app, string $html, ?int $idc, bool $paged = false): ?string
    {
        $file = self::file($app, $paged ? max(1, $app->request->getInt('page', 1)) : 1);
        if ($file === null) {
            return null;
        }
        if (!is_dir(self::folder())) {
            @mkdir(self::folder(), 0775, true);
        }
        $header = ['news_id' => $idc, 'paged' => $paged]
            + (self::$lifetime !== null ? ['lifetime' => self::$lifetime] : [])
            + (self::$day !== null ? ['day' => self::$day] : []);
        $stored = self::store($file, json_encode($header) . "\n" . $html, self::$noted[self::folder()] ?? null);
        if (self::$lock !== null) {
            flock(self::$lock, LOCK_UN);
            fclose(self::$lock);
            self::$lock = null;
            @unlink(self::$lockFile);
        }
        if (random_int(1, 100) === 1) {
            // occasional cleanup: otherwise expired files would disappear only on a change in the administration
            foreach (glob(self::folder() . '/*.html') ?: [] as $old) {
                if (filemtime($old) < time() - self::LINK_LIFETIME) {
                    @unlink($old);
                }
            }
        }
        if (!$stored) {
            return null;
        }
        clearstatcache(true, $file);
        $mtime = @filemtime($file);

        return $mtime === false ? null : self::weakEtag(substr(md5($file . $mtime), 0, 16));
    }

    /**
     * Short cache of text outputs that are the same for everyone (RSS, sitemap, feed.json, llms.txt): readers and bots
     * fetch them over and over, and without a cache they are built from the database every time. The key must include
     * everything the output depends on.
     *
     * @param callable(): string $produce
     */
    public static function text(App $app, string $key, callable $produce): string
    {
        if (!$app->settings()->bool('page_cache')) {
            return $produce();
        }
        // the .html extension only because of clear() - any change in the administration deletes these files too
        $file = self::folder() . '/source-' . sha1(TALEA_VERSION . '|' . $app->request->basePath() . '|' . $key) . '.html';
        if (is_file($file) && filemtime($file) >= time() - self::LINK_LIFETIME && ($content = file_get_contents($file)) !== false && $content !== '') {
            return $content;
        }
        $generation = self::$noted[self::folder()] ?? self::generation();
        $content = $produce();
        if (!is_dir(self::folder())) {
            @mkdir(self::folder(), 0775, true);
        }
        self::store($file, $content, $generation);

        return $content;
    }

    /**
     * A change saved while the content was being built: it may show the old state, and nothing would replace it for a day, so it is
     * not stored. Checked again after writing, for a clear() between the check and the write. $generation null = never noted.
     */
    private static function store(string $file, string $content, ?string $generation): bool
    {
        if (self::$incomplete !== [] || self::isCleared($generation)) {
            return false;
        }
        if (@file_put_contents($file, $content, LOCK_EX) === false) {
            return false;
        }
        if (self::isCleared($generation)) {
            @unlink($file);

            return false;
        }

        return true;
    }

    /**
     * Whether clear() ran since this generation was noted.
     *
     * @phpstan-impure another request may clear the cache at any moment
     */
    private static function isCleared(?string $generation): bool
    {
        return $generation !== null && $generation !== self::generation();
    }

    public static function clear(): void
    {
        self::clearFolder(self::folder());
    }

    /**
     * Clears the page cache of every site (storage/cache/pages and each pages-<prefix>): what a change to a row shared by all sites of
     * the owner (a component or a fact, docs/specs/multisite.md) shows on.
     */
    public static function clearAll(): void
    {
        // every site of the owner being served, never another owner's: the letters of a prefix name its owner ("tl", "tlb")
        $letters = fn (string $prefix): string => (string) preg_replace('/\d*_$/', '', $prefix);
        $owner = $letters(self::$sitePrefix ?? self::$installPrefix);
        $folders = $owner === $letters(self::$installPrefix) ? [self::FOLDER] : [];
        foreach (glob(self::FOLDER . '-*', GLOB_ONLYDIR) ?: [] as $folder) {
            if ($letters(substr(basename($folder), strlen('pages-'))) === $owner) {
                $folders[] = $folder;
            }
        }
        foreach ($folders as $folder) {
            self::clearFolder($folder);
        }
    }

    private static function clearFolder(string $folder): void
    {
        // a new generation: its day empties the cache at midnight, its time starts the warm-up delay (maintain()). Written before
        // the files go, so that a page being saved meanwhile sees it (store())
        if (!is_dir($folder)) {
            @mkdir($folder, 0775, true);
        }
        @file_put_contents($folder . '/generation', date('Y-m-d') . ' ' . bin2hex(random_bytes(8)), LOCK_EX);
        foreach (array_merge(glob($folder . '/*.html') ?: [], glob($folder . '/*.lock') ?: []) as $file) {
            @unlink($file);
        }
    }

    /**
     * Background job (Core\Scheduler): a new day empties the cache; from cron, five minutes after the last change, the addresses of the
     * sitemap are requested again over HTTP the way a visitor would, the most important first, within the time budget (the rest in the
     * next run). After an update (TALEA_VERSION is part of the key) the cache is warmed at the first run.
     */
    public static function maintain(App $app, float $budget): string
    {
        if (!$app->settings()->bool('page_cache')) {
            return 'off';
        }
        $generation = self::generation();
        if (!str_starts_with($generation, date('Y-m-d') . ' ')) {
            self::clear();

            return 'new day, cleared';
        }
        $since = time() - (int) @filemtime(self::folder() . '/generation');
        if ($budget <= 0 || $since < self::WARM_DELAY || $app->settings()->bool('maintenance') || !function_exists('curl_init')) {
            return 'nothing to warm';
        }
        $key = TALEA_VERSION . ' ' . $generation;
        $state = json_decode((string) @file_get_contents(self::folder() . '/warmed'), true);
        if (is_array($state) && ($state['key'] ?? '') === $key && !empty($state['done'])) {
            return 'warm';
        }
        $next = is_array($state) && ($state['key'] ?? '') === $key ? (int) $state['next'] : 0;
        $paths = self::warmPaths($app);
        if ($next >= count($paths)) {
            @file_put_contents(self::folder() . '/warmed', (string) json_encode(['key' => $key, 'next' => $next, 'done' => true]), LOCK_EX);

            return 'warm';
        }
        // TALEA_INTERNAL_URL (the container itself, set by docker/entrypoint.sh): the request reaches this container, not the proxy in
        // front, which during an update may still send it to the old one; without it the site's own address (web cron)
        $base = rtrim((string) (getenv('TALEA_INTERNAL_URL') ?: $app->request->origin()), '/') . '/';
        $host = (string) parse_url($app->request->origin(), PHP_URL_HOST);
        $headers = ['Host: ' . $host . (($port = parse_url($app->request->origin(), PHP_URL_PORT)) ? ':' . $port : '')];
        if (str_starts_with($app->request->origin(), 'https://')) {
            $headers[] = 'X-Forwarded-Proto: https';
        }
        $end = microtime(true) + $budget;
        $start = $next;
        while ($next < count($paths) && microtime(true) < $end) {
            $ch = curl_init($base . $paths[$next]);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => $headers]); // no user agent: not a visit (Stats)
            curl_exec($ch);
            if ((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 0) {
                break; // the site did not answer (still starting, cannot reach itself): the next run goes on from here
            }
            $next++;
        }
        @file_put_contents(self::folder() . '/warmed', (string) json_encode(['key' => $key, 'next' => $next, 'done' => $next >= count($paths)]), LOCK_EX);

        return 'warmed ' . ($next - $start) . ', ' . $next . ' of ' . count($paths);
    }

    /**
     * Addresses of the sitemap relative to the site root, by priority (home, pages, then news and items).
     * ponytail: priority only; the most read addresses (stats_pages) would be the better order for very large sites.
     *
     * @return list<string>
     */
    private static function warmPaths(App $app): array
    {
        preg_match_all('#<loc>([^<]*)</loc>.*?<priority>([\d.]+)</priority>#', (new Seo($app))->sitemapXml(), $m, PREG_SET_ORDER);
        usort($m, fn (array $a, array $b): int => (float) $b[2] <=> (float) $a[2]); // usort is stable: the sitemap order stays within a priority
        $root = $app->request->origin() . $app->request->basePath() . '/';

        return array_slice(array_map(fn (array $r): string => substr(html_entity_decode($r[1], ENT_QUOTES | ENT_XML1), strlen($root)), $m), 0, self::WARM_PAGES);
    }

    /** Day and random id of the last clear(), '' before the first one. */
    private static function generation(): string
    {
        return (string) @file_get_contents(self::folder() . '/generation');
    }

    /** Cache file for page $number of this request's address, or null when it should not be cached. */
    private static function file(App $app, int $number): ?string
    {
        $r = $app->request;
        $s = $app->settings();
        if (!$s->bool('page_cache') || $r->isPost() || ($app->site['kind'] ?? '') === 'preview') { // the pages of a preview address say noindex: they must not be handed to the site's own host
            return null;
        }
        $params = array_filter(array_keys($_GET), fn (int|string $k): bool => !preg_match(self::TRACKING_PARAMS, (string) $k));
        if (array_diff($params, ['page']) !== []) {
            return null;
        }
        foreach (array_keys($_COOKIE) as $cookie) {
            if ($cookie === \Talea\Core\Session::COOKIE || $cookie === \Talea\Core\Auth::REMEMBER_COOKIE || $cookie === \Talea\Core\Preview::COOKIE || $cookie === \Talea\Core\Members::COOKIE) { // signed-in administration user (session or "stay signed in"), preview of drafts, a signed-in member
                return null;
            }
        }

        return self::folder() . '/' . md5(TALEA_VERSION . '|' . $r->origin() . '|' . \Talea\Core\Language::code() . '|' . $r->path() . '|' . $number) . '.html';
    }
}
