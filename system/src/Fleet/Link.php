<?php

declare(strict_types=1);

namespace Talea\Fleet;

use Talea\Admin\ChangeLog;
use Talea\Core\App;
use Talea\Core\Events;
use Talea\Core\Scheduler;
use Talea\Core\Settings;

/**
 * The site's side of a fleet console (2.9). An administrator pastes the pairing key from the console in Settings →
 * Fleet console; the site sends its public key signed by its own key, and from then on a signed heartbeat every hour.
 * The console answers with a signed reply that may announce a design kit (Fleet\Kit, applied only when the site opted in).
 * The site always calls the console, never the other way round: a console
 * cannot reach into a site, and it gets no Claude token (Claude works on each site through that site's own connection).
 */
final class Link
{
    /** A request older or newer than this many seconds is refused (the clocks of two servers may differ a little). */
    public const int MAX_SKEW = 600;

    /** Consecutive 404/410 responses after which automatic retries pause until re-paired or sent manually. */
    public const int PAUSE_AFTER_UNKNOWN = Scheduler::FAILURES_TO_ALERT;

    /** Seconds to wait after the 1st and 2nd consecutive 404/410 response (attempt 1 uses the 1h job interval; attempt 2 waits 6h; attempt 3 pauses). */
    public const array UNKNOWN_WAITS = [0, 21600];

    /** Seconds to wait after consecutive transient failures (5xx, timeout, invalid signature): normal 1h retries until the 3rd failure alerts, then exponential up to 24h. */
    public const array TRANSIENT_WAITS = [0, 0, 7200, 14400, 21600, 43200, 86400];

    public static function isPaired(Settings $s): bool
    {
        return $s->get('fleet_console_url') !== '' && $s->get('fleet_site_id') !== '';
    }

    /**
     * Backoff and pause state for scheduled heartbeats: consecutive failures of any kind, consecutive 404/410 responses
     * ("site unknown"), the Unix timestamp until which scheduled sends wait, and whether automatic retries are paused.
     *
     * @return array{failures: int, unknown: int, wait: int, paused: bool}
     */
    public static function backoff(Settings $s): array
    {
        $saved = json_decode($s->get('fleet_backoff'), true);
        $saved = is_array($saved) ? $saved : [];

        return [
            'failures' => max(0, (int) ($saved['failures'] ?? 0)),
            'unknown' => max(0, (int) ($saved['unknown'] ?? 0)),
            'wait' => max(0, (int) ($saved['wait'] ?? 0)),
            'paused' => (bool) ($saved['paused'] ?? false),
        ];
    }

    /**
     * Whether a scheduled heartbeat should skip this tick without building the report or calling the console. Pure.
     *
     * @param array{failures: int, unknown: int, wait: int, paused: bool} $state
     */
    public static function shouldWait(array $state, int $now): bool
    {
        return $state['paused'] || $state['wait'] > $now;
    }

    /**
     * Next backoff state after a failed heartbeat attempt. Pure.
     *
     * @param array{failures: int, unknown: int, wait: int, paused: bool} $state
     * @return array{failures: int, unknown: int, wait: int, paused: bool}
     */
    public static function nextBackoff(array $state, int $status, int $now): array
    {
        $failures = $state['failures'] + 1;
        if ($status === 404 || $status === 410) {
            $unknown = $state['unknown'] + 1;
            if ($unknown >= self::PAUSE_AFTER_UNKNOWN) {
                return ['failures' => $failures, 'unknown' => $unknown, 'wait' => 0, 'paused' => true];
            }
            $wait = self::UNKNOWN_WAITS[min($unknown, count(self::UNKNOWN_WAITS)) - 1];

            return ['failures' => $failures, 'unknown' => $unknown, 'wait' => $wait > 0 ? $now + $wait : 0, 'paused' => false];
        }
        $wait = self::TRANSIENT_WAITS[min($failures, count(self::TRANSIENT_WAITS)) - 1];

        return ['failures' => $failures, 'unknown' => 0, 'wait' => $wait > 0 ? $now + $wait : 0, 'paused' => false];
    }

    /** @return array{failures: int, unknown: int, wait: int, paused: bool} */
    private static function emptyBackoff(): array
    {
        return ['failures' => 0, 'unknown' => 0, 'wait' => 0, 'paused' => false];
    }

    /**
     * The pairing key a console shows: "talea-console:" + base64url of {u: console address, c: one-time code, k: console
     * public key, n: console name}. Returns null when it is not one.
     *
     * @return array{url: string, code: string, key: string, name: string}|null
     */
    public static function parseKey(string $pairingKey): ?array
    {
        $pairingKey = preg_replace('/\s+/', '', $pairingKey) ?? '';
        if (!str_starts_with($pairingKey, 'talea-console:')) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr(substr($pairingKey, strlen('talea-console:')), '-_', '+/'), true), true);
        if (!is_array($data) || !is_string($data['u'] ?? null) || !is_string($data['c'] ?? null) || !is_string($data['k'] ?? null)
            || !preg_match('/^[a-f0-9]{32}$/', $data['c']) || !Keys::isPublicKey($data['k']) || !Http::allowedUrl($data['u'])) {
            return null;
        }

        return ['url' => rtrim($data['u'], '/'), 'code' => $data['c'], 'key' => $data['k'], 'name' => mb_substr((string) ($data['n'] ?? ''), 0, 150)];
    }

    public static function makeKey(string $consoleUrl, string $code, string $consoleKey, string $consoleName): string
    {
        return 'talea-console:' . rtrim(strtr(base64_encode((string) json_encode(['u' => $consoleUrl, 'c' => $code, 'k' => $consoleKey, 'n' => $consoleName], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    }

    /** Pairs the site with a console. */
    public static function pair(App $app, string $pairingKey): void
    {
        $s = $app->settings();
        $key = self::parseKey($pairingKey);
        if ($key === null) {
            throw new \RuntimeException(t('This is not a pairing key of a Talea console (it starts with talea-console:).'));
        }
        if (rtrim($s->get('site_url'), '/') === '') {
            throw new \RuntimeException(t('Fill in the site address in Settings → General first.'));
        }
        $answer = Http::post($key['url'] . '/fleet/pair', [
            'action' => 'pair', 'code' => $key['code'], 'url' => rtrim($s->get('site_url'), '/'), 'name' => $s->get('site_name'), 'version' => TALEA_VERSION,
            'public_key' => Keys::publicKey($s), 'ts' => time(),
        ], fn (string $body): string => Keys::sign($s, $body), 20);
        if ($answer['status'] !== 200 || !Keys::verify($answer['body'], $answer['signature'], $key['key']) || !\Talea\Core\Uuid::valid($answer['json']['site_id'] ?? null)) {
            $reason = (string) ($answer['json']['error'] ?? ($answer['error'] !== '' ? $answer['error'] : 'HTTP ' . $answer['status']));
            throw new \RuntimeException(t('The console refused the pairing: %s', mb_substr($reason, 0, 200)));
        }
        foreach (['fleet_console_url' => $key['url'], 'fleet_console_key' => $key['key'], 'fleet_console_name' => mb_substr((string) ($answer['json']['console_name'] ?? $key['name']), 0, 150),
            'fleet_site_id' => (string) $answer['json']['site_id'], 'fleet_last_error' => '', 'fleet_backoff' => ''] as $name => $value) {
            $s->set($name, $value);
        }
        ChangeLog::write($app, 'settings', 'fleet_pair', $key['url']);
        Events::record($app->db(), 'fleet.paired', 'info', t('The site was paired with the fleet console %s.', $key['url']));
        try {
            self::send($app, force: true);
        } catch (\RuntimeException) {
            // the first heartbeat is tried again by the background jobs; the error is shown in the tab
        }
    }

    /** Ends the pairing: the console's token is revoked and the console is told (it may be gone – then only this side). */
    public static function unpair(App $app): void
    {
        $s = $app->settings();
        if (self::isPaired($s)) {
            Http::post($s->get('fleet_console_url') . '/fleet/unpair', ['action' => 'unpair', 'site_id' => $s->get('fleet_site_id'), 'ts' => time()],
                fn (string $body): string => Keys::sign($s, $body), 10);
        }
        // the kit counter goes too, so another console's first kit is applied; the drafts that arrived stay for the person to decide
        foreach (['fleet_console_url', 'fleet_console_key', 'fleet_console_name', 'fleet_site_id', 'fleet_last_sent', 'fleet_last_error', 'fleet_backoff',
            'fleet_kit_version', 'fleet_kit_applied_at', 'fleet_kit_error'] as $name) {
            $s->set($name, '');
        }
        ChangeLog::write($app, 'settings', 'fleet_unpair');
    }

    /** Sends the heartbeat; returns a short result for the background jobs. */
    public static function send(App $app, bool $force = false, ?int $now = null): string
    {
        $s = $app->settings();
        if (!self::isPaired($s)) {
            return 'not paired';
        }
        $now ??= time();
        $state = $force ? self::emptyBackoff() : self::backoff($s);
        if (!$force && self::shouldWait($state, $now)) {
            return Scheduler::WAITING;
        }
        $payload = ['action' => 'heartbeat', 'site_id' => $s->get('fleet_site_id'), 'ts' => $now] + Heartbeat::build($app);
        $answer = Http::post($s->get('fleet_console_url') . '/fleet/heartbeat', $payload, fn (string $body): string => Keys::sign($s, $body), 20);
        if ($answer['status'] !== 200 || !Keys::verify($answer['body'], $answer['signature'], $s->get('fleet_console_key'))) {
            // stored as an English sentence and translated where it is shown; the detail goes to the job's error
            $error = $answer['status'] === 404 || $answer['status'] === 410 ? 'The console does not know this site any more – pair it again.' : 'The console did not confirm the report.';
            $s->set('fleet_last_error', $error);
            $s->set('fleet_backoff', (string) json_encode(self::nextBackoff($state, $answer['status'], $now)));
            $error .= ' (' . ($answer['error'] !== '' ? $answer['error'] : 'HTTP ' . $answer['status']) . ')';

            throw new \RuntimeException($error); // the scheduler counts the failure; three in a row become an event and an alert
        }
        $s->set('fleet_last_sent', (string) $now);
        $s->set('fleet_last_error', '');
        if ($s->get('fleet_backoff') !== '') {
            $s->set('fleet_backoff', '');
        }

        // 2.16: a newer shared design kit announced in the reply is fetched and applied as drafts (only when the site opted in)
        return 'sent' . Kit::afterHeartbeat($app, $answer['json']['kit'] ?? null);
    }
}
