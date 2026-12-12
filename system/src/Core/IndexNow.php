<?php

declare(strict_types=1);

namespace Talea\Core;

use Talea\Front\Seo;

/**
 * Instant indexing (docs/specs/indexnow.md): tells search engines which public addresses are new, changed or gone. It hooks into nothing:
 * the job `indexnow` compares what the sitemap lists now (Front\Seo::sitemapEntries()) with what was reported last (table `indexnow_urls`)
 * and sends the difference in one request. Nothing is reported on the first run (what is online counts as known), the same address at most
 * every COOLDOWN seconds, at most BATCH addresses per request; the table is updated only after the receiver took the request.
 */
final class IndexNow
{
    public const string ENDPOINT = 'https://api.indexnow.org/indexnow';

    /** Addresses per request (the protocol allows 10,000). */
    public const int BATCH = 10000;

    /** The same address is not reported again within this many seconds. */
    public const int COOLDOWN = 600;

    /** Seconds the job waits after the 1st, 2nd, 3rd and every further failure in a row. */
    public const array WAITS = [900, 3600, 21600, 86400];

    /** The failure in a row that records the event indexnow.failed (once). */
    public const int FAILURES_TO_ALERT = 3;

    /** Rows per statement when the table is written. */
    private const int CHUNK = 500;

    /** Instant indexing needs a key the search engines can fetch back (/<key>.txt); made once, when the feature is on. */
    public static function ensureKey(Settings $settings): void
    {
        if ($settings->bool('indexnow') && $settings->get('indexnow_key') === '') {
            $settings->set('indexnow_key', bin2hex(random_bytes(16)));
        }
    }

    /**
     * The state for people: when and how much was last reported, the last answer, the failures in a row and until when the job waits.
     *
     * @return array{at: int, count: int, status: int, error: string, failures: int, wait: int}
     */
    public static function state(Settings $settings): array
    {
        $saved = json_decode($settings->get('indexnow_state'), true);
        $saved = is_array($saved) ? $saved : [];

        return [
            'at' => (int) ($saved['at'] ?? 0), 'count' => (int) ($saved['count'] ?? 0), 'status' => (int) ($saved['status'] ?? 0),
            'error' => (string) ($saved['error'] ?? ''), 'failures' => (int) ($saved['failures'] ?? 0), 'wait' => (int) ($saved['wait'] ?? 0),
        ];
    }

    /**
     * The state in one sentence for the overview card and System status; '' for the status = ok, 'warning' = something stops the reports.
     * The sentence is translated and escaped by the caller's view; the last error is the receiver's own short text.
     *
     * @return array{0: string, 1: string} 'ok' | 'warning' and the sentence
     */
    public static function summary(App $app): array
    {
        $state = self::state($app->settings());
        if (($refusal = self::refusal($app)) !== '') {
            return ['warning', t($refusal)];
        }
        if ($state['error'] !== '') {
            return ['warning', t('The last report failed: %s', $state['error'])];
        }
        if ($state['at'] > 0) {
            return ['ok', t('Last report: %s (addresses: %d).', format_date((new \DateTimeImmutable())->setTimestamp($state['at']), true), $state['count'])];
        }

        return ['ok', t('Nothing reported yet. What is already online counts as known; changes from now on are reported.')];
    }

    /** Why nothing is sent now ('' = the job may send). An English sentence; pass it through t() where it is shown. */
    public static function refusal(App $app): string
    {
        $s = $app->settings();
        return match (true) {
            Demo::active() => 'The public demo does not report to search engines.',
            !$s->bool('indexing') => 'Indexing of the site is turned off in Settings.',
            // the Host header of a visitor must never decide which addresses are reported: origin() falls back to it without a usable site_url
            rtrim($s->get('site_url'), '/') === '' || rtrim($s->get('site_url'), '/') !== $app->request->origin() => 'The site address is not set in Settings.',
            ($app->site['kind'] ?? '') === 'preview' => 'This is a preview address that is never indexed.',
            $s->bool('maintenance') => 'The site is in maintenance mode.',
            ($app->site['status'] ?? 'live') !== 'live' => 'The site is paused or archived.',
            ($registry = self::registryRefusal($app)) !== '' => $registry,
            self::testUrl($s) === '' && self::localHost(self::hostOf($app->request->origin())) => 'The site address is local, so search engines cannot reach it.',
            default => '',
        };
    }

    /**
     * Multisite from the registry (App::$site exists only for web requests, never for the command-line cron): the site's own state, its owner's
     * state and whether the host of site_url is a preview address. '' = nothing stops it, or multisite is off. A prefix the registry does not know refuses.
     */
    private static function registryRefusal(App $app): string
    {
        if (!Sites::enabled()) {
            return '';
        }
        $db = $app->db();
        $site = $db->one('SELECT status, transfer_to FROM {sites} WHERE prefix = ?', [$db->prefix]);
        $owner = Owners::enabled() ? array_column(Owners::all($db), 'status', 'prefix')[$db->ownerPrefix] ?? null : 'live';
        if ($site === null || $site['status'] !== 'live' || $site['transfer_to'] !== null || $owner !== 'live') {
            return 'The site is paused or archived.';
        }

        return $db->value("SELECT 1 FROM {site_domains} WHERE host = ? AND kind = 'preview' AND site_id = ?", [self::hostOf($app->request->origin()), Sites::currentId($db)]) !== null
            ? 'This is a preview address that is never indexed.' : '';
    }

    /** A host name that no search engine can reach: empty, an IP address, a name without a dot, or one under .test, .local, .localhost. */
    public static function localHost(string $host): bool
    {
        $host = strtolower(trim($host, '.'));

        return $host === '' || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/\.(test|local|localhost)$/', $host) === 1;
    }

    /** Seconds to wait after a 429: the header (seconds or a date), at least 10 minutes and at most a day. */
    public static function retryAfter(string $header, int $now): int
    {
        $header = trim($header);
        $date = $header === '' ? false : strtotime($header);
        $seconds = ctype_digit($header) ? (int) $header : ($date === false ? 0 : $date - $now);

        return max(600, min(86400, $seconds));
    }

    /**
     * What one run does with the two lists. Pure.
     *
     * @param array<string, string> $listed address => change date, what the sitemap lists now
     * @param array<string, array{0: string, 1: ?int}> $known address => [change date, time it was sent (null = recorded, never sent)]
     * @param string $host the site's host (hostOf)
     * @return array{baseline: bool, send: list<string>, record: array<string, string>, forget: list<string>, moved: list<string>}
     *         baseline = the table was empty: everything listed is recorded as known and nothing is sent; send = addresses for the request (at most BATCH);
     *         record = of them, those still listed (stored once the request went through); forget = of them, those no longer listed (deleted then);
     *         moved = rows of another host (never sent; deleted with the successful report, so a failure leaves no empty table)
     */
    public static function plan(array $listed, array $known, string $host, int $now): array
    {
        if ($known === []) {
            return ['baseline' => true, 'send' => [], 'record' => $listed, 'forget' => [], 'moved' => []];
        }
        $send = [];
        foreach ($listed as $address => $changed) {
            $address = (string) $address;
            if (!isset($known[$address]) || ($known[$address][0] !== $changed && self::cooled($known[$address][1], $now))) {
                $send[] = $address;
            }
        }
        $forget = [];
        $moved = [];
        foreach ($known as $address => [, $sentAt]) {
            $address = (string) $address;
            if (isset($listed[$address])) {
                continue;
            }
            if (self::hostOf($address) !== $host) {
                $moved[] = $address;
            } elseif (self::cooled($sentAt, $now)) {
                $send[] = $address;
                $forget[] = $address;
            }
        }
        $send = array_slice($send, 0, self::BATCH);
        $kept = array_flip($send);

        return ['baseline' => false, 'send' => $send, 'record' => array_intersect_key($listed, $kept), 'forget' => array_values(array_intersect($forget, $send)), 'moved' => $moved];
    }

    /** Has the address rested long enough to be sent again? Never sent = yes. */
    private static function cooled(?int $sentAt, int $now): bool
    {
        return $sentAt === null || $now - $sentAt >= self::COOLDOWN;
    }

    /** The host of an address as it is sent (an internationalized name in punycode); '' = refused. */
    public static function hostOf(string $address): string
    {
        return Outbound::url($address)['host'] ?? '';
    }

    /** The job: returns a short result for the job list. */
    public static function run(App $app): string
    {
        $db = $app->db();
        $s = $app->settings();
        if (!$s->bool('indexnow')) {
            if ($db->value('SELECT 1 FROM {indexnow_urls} LIMIT 1') !== null) {
                $db->run('DELETE FROM {indexnow_urls}'); // switched on again later = a fresh start
            }
            if ($s->get('indexnow_state') !== '') {
                $s->set('indexnow_state', '');
            }

            return 'off';
        }
        self::ensureKey($s);
        if (($refusal = self::refusal($app)) !== '') {
            return 'waits: ' . $refusal;
        }
        $now = time();
        $state = self::state($s);
        if ($state['wait'] > $now) {
            return 'waits until ' . date('H:i', $state['wait']);
        }

        $listed = [];
        foreach ((new Seo($app))->sitemapEntries() as [$address, $changed]) {
            $listed[$address] = self::stamp($changed);
        }
        $known = [];
        foreach ($db->all('SELECT address, changed, sent_at FROM {indexnow_urls}') as $r) {
            $known[$r['address']] = [(string) $r['changed'], $r['sent_at'] === null ? null : (int) strtotime((string) $r['sent_at'])];
        }
        $root = $app->request->origin();
        $plan = self::plan($listed, $known, self::hostOf($root), $now);

        if ($plan['baseline']) {
            $db->transaction(fn (Db $db) => self::write($db, $plan['record'], null));

            return 'recorded ' . count($plan['record']) . ' known addresses';
        }
        if ($plan['send'] === []) {
            self::forget($db, $plan['moved']); // a domain move: the old host is never reported
            return 'nothing to report';
        }

        $key = $s->get('indexnow_key');
        $location = Outbound::url($root . $app->request->basePath() . '/' . $key . '.txt')['url'] ?? '';
        $payload = json_encode([
            'host' => self::hostOf($root), 'key' => $key, 'keyLocation' => $location,
            'urlList' => array_map(fn (string $address): string => Outbound::url($address)['url'] ?? $address, $plan['send']),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        [$status, $retryAfter, $text] = self::post($s, (string) $payload);

        if ($status === 200 || $status === 202) {
            $db->transaction(function (Db $db) use ($plan, $now): void {
                self::write($db, $plan['record'], $now);
                self::forget($db, [...$plan['forget'], ...$plan['moved']]); // the old host goes only with the report of the new one: a failure must not leave an empty table (= a baseline)
            });
            $s->set('indexnow_state', (string) json_encode(['at' => $now, 'count' => count($plan['send']), 'status' => $status, 'error' => '', 'failures' => 0, 'wait' => 0]));

            return 'reported ' . count($plan['send']);
        }

        $failures = $state['failures'] + 1;
        $error = $status === 0 ? 'The receiver did not respond.' : 'HTTP ' . $status . ($text !== '' ? ': ' . $text : '');
        $wait = $status === 429 ? self::retryAfter($retryAfter, $now) : self::WAITS[min($failures, count(self::WAITS)) - 1];
        $s->set('indexnow_state', (string) json_encode(['at' => $state['at'], 'count' => $state['count'], 'status' => $status, 'error' => $error, 'failures' => $failures, 'wait' => $now + $wait]));
        if ($failures === self::FAILURES_TO_ALERT) {
            Events::record($db, 'indexnow.failed', 'warning', t('Search engines did not take the report of changed pages %d times in a row: %s', $failures, $error), ['status' => $status]);
        }

        return 'failed: ' . $error;
    }

    /** The change date as one string on every engine (PostgreSQL and SQLite print fractions of a second); '' = none. */
    private static function stamp(?string $changed): string
    {
        $time = $changed === null || $changed === '' ? false : strtotime($changed);

        return $time === false ? '' : date('Y-m-d H:i:s', $time);
    }

    private static function testUrl(Settings $settings): string
    {
        $test = $settings->get('indexnow_test_url'); // tests: a local fake receiver (only through the database, it is not in the admin)

        return preg_match('#^http://127\.0\.0\.1:\d+$#', $test) === 1 ? $test : '';
    }

    /**
     * One POST to the receiver.
     *
     * @return array{0: int, 1: string, 2: string} HTTP status (0 = no response), the Retry-After header, a short plain text of the answer
     */
    private static function post(Settings $settings, string $body): array
    {
        $test = self::testUrl($settings);
        $answer = @file_get_contents($test !== '' ? $test . '/indexnow' : self::ENDPOINT, false, stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0, 'content' => $body,
            'header' => "Content-Type: application/json; charset=utf-8\r\nUser-Agent: Talea/" . TALEA_VERSION . "\r\n",
        ]]));
        $status = 0;
        $retry = '';
        foreach (http_get_last_response_headers() ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
                $retry = '';
            } elseif (stripos($line, 'Retry-After:') === 0) {
                $retry = trim(substr($line, 12));
            }
        }
        $text = is_string($answer) ? trim((string) preg_replace('/\s+/', ' ', strip_tags($answer))) : '';

        return [$status, $retry, mb_substr($text, 0, 180)];
    }

    /**
     * Stores addresses as known: $sentAt = when they were sent, null = recorded without sending. One multi-row INSERT per chunk after a DELETE of
     * the same keys, so it is the same on MySQL, PostgreSQL and SQLite.
     *
     * @param array<string, string> $addresses address => change date
     */
    private static function write(Db $db, array $addresses, ?int $sentAt): void
    {
        foreach (array_chunk($addresses, self::CHUNK, true) as $chunk) {
            self::forget($db, array_map('strval', array_keys($chunk)));
            $params = [];
            foreach ($chunk as $address => $changed) {
                array_push($params, hash('sha256', (string) $address), (string) $address, $changed, $sentAt === null ? null : date('Y-m-d H:i:s', $sentAt));
            }
            $db->run('INSERT INTO {indexnow_urls} (address_hash, address, changed, sent_at) VALUES ' . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?)')), $params);
        }
    }

    /** @param list<string> $addresses */
    private static function forget(Db $db, array $addresses): void
    {
        foreach (array_chunk($addresses, self::CHUNK) as $chunk) {
            $db->run('DELETE FROM {indexnow_urls} WHERE address_hash IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')', array_map(fn (string $a): string => hash('sha256', $a), $chunk));
        }
    }
}
