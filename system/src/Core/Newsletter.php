<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Subscribers into the mailing service the site already uses: after the subscription is confirmed (double opt-in) the
 * address is added to the list in the service, after unsubscribing it is removed from it. Sending, deliverability and
 * unsubscribing from e-mails are handled by the service.
 *
 * Confirming and unsubscribing only write a task to the queue (tl_subscription_queue); the background cleanup sends it
 * (Notifications::runInBackground), so the visitor does not wait for the service. A failed attempt is retried later
 * (5 min, 30 min, 2 h, 12 h), then it gives up – the subscriber has the status "error" in the admin and can be retried.
 *
 * Two runs never send one task twice: a run claims it before the call (next_attempt_at ten minutes ahead, the error empty – a task that waits for
 * a retry always has one). The claim of a run that died runs out and the task is tried again.
 *
 * The API key is stored only on the site ("Settings → Features") and is neither shown nor changed over MCP.
 *
 * A "connection" is the service, key, list and webhook address; its target (target()) is what an address is transferred to. When a save changes the
 * target (connectionChanged()), the marks "transferred" go, waiting additions move to the new target, and waiting removals keep the connection they
 * were queued for: their action becomes `remove:N`, the connection is kept sealed under N in the setting newsletter_previous while such a task exists.
 * A new key for the same target is mostly a renewed key of the same account: the marks stay, waiting removals keep the old key, and one the
 * service refuses (401, 403) goes out with today's key instead. Kept removals that were all given up for good go KEPT_DAYS after the last of
 * them gave up (`given_up_at` of the kept connection), and the connection with them.
 */
final class Newsletter
{
    /** service => [name, needs a key and a list] */
    public const array SERVICES = [
        'brevo' => ['Brevo', true],
        'mailerlite' => ['MailerLite', true],
        'mailchimp' => ['Mailchimp', true],
        'ecomail' => ['Ecomail', true],
        'smartemailing' => ['SmartEmailing', true],
        'webhook' => ['Another service via a webhook (Make, Zapier, n8n)', false],
    ];

    /** After how many minutes the next attempt comes (by the number of failed ones). */
    private const array RETRY_DELAYS = [5, 30, 120, 720];

    private const int CLAIM_SECONDS = 600;

    /** How long removals kept for an earlier connection stay after every one of them was given up. */
    private const int KEPT_DAYS = 30;

    /** A task that a run is sending right now (for 'add' tasks; a removal held back behind such a one looks the same). */
    private const string CLAIMED = "error = '' AND next_attempt_at > NOW()";

    public static function isEnabled(Settings $s): bool
    {
        return !Demo::active() && self::usable(self::connection($s));
    }

    /** @return array{service: string, key: string, list: string, webhook: string} */
    public static function connection(Settings $s): array
    {
        return ['service' => $s->get('newsletter_service'), 'key' => $s->get('newsletter_key'), 'list' => $s->get('newsletter_list'), 'webhook' => $s->get('newsletter_webhook')];
    }

    /**
     * Where the connection transfers addresses to, as a hash: the service with its list, or the webhook address; '' when it cannot be used.
     * The key is not part of it.
     *
     * @param array{service: string, key: string, list: string, webhook: string} $c
     */
    public static function target(array $c): string
    {
        return self::usable($c) ? hash('sha256', $c['service'] . "\n" . ($c['service'] === 'webhook' ? $c['webhook'] : $c['list'])) : '';
    }

    /**
     * The same target with the same key (a service without a key: the same target).
     *
     * @param array{service: string, key: string, list: string, webhook: string} $a
     * @param array{service: string, key: string, list: string, webhook: string} $b
     */
    private static function sameAccount(array $a, array $b): bool
    {
        $target = self::target($a);

        return $target !== '' && $target === self::target($b) && (!self::SERVICES[$a['service']][1] || hash_equals((string) $a['key'], (string) $b['key']));
    }

    /** @param array{service: string, key: string, list: string, webhook: string} $c */
    private static function usable(array $c): bool
    {
        if (!isset(self::SERVICES[$c['service']])) {
            return false;
        }

        return self::SERVICES[$c['service']][1] ? $c['key'] !== '' && $c['list'] !== '' : preg_match('#^https://#i', $c['webhook']) === 1;
    }

    /**
     * After the connection was saved ($before = connection() of before the save): nothing happens unless the target or the key changed. A new
     * key for the same target only keeps the waiting removals with the old key. Nothing is sent from here; what is already queued goes out with
     * the next run of the queue.
     *
     * @param array{service: string, key: string, list: string, webhook: string} $before
     */
    public static function connectionChanged(App $app, array $before): void
    {
        $settings = $app->settings();
        $after = self::connection($settings);
        [$old, $new] = [self::target($before), self::target($after)];
        $renewed = $old !== '' && $old === $new && !self::sameAccount($before, $after);
        if (Demo::active() || ($old === $new && !$renewed)) {
            return;
        }
        $db = $app->db();
        $locked = $db->lock(self::lockName($db), 10);
        try {
            $previous = self::previous($settings);
            if ($old !== '') {
                self::keepRemovals($db, $previous, $before);
            }
            if ($renewed) {
                self::takeBackRemovals($db, $previous, $after);
                self::savePrevious($settings, $previous);

                return;
            }
            // waiting additions go to the new target, as new rows: a run that still works with the old settings cannot mark them as done
            foreach ($db->all("SELECT queue_id, email, created_at FROM {subscription_queue} WHERE action = 'add'") as $task) {
                $db->insert('subscription_queue', ['email' => $task['email'], 'action' => 'add', 'attempts' => 0, 'next_attempt_at' => date('Y-m-d H:i:s'), 'created_at' => $task['created_at']]);
                $db->delete('subscription_queue', ['queue_id' => $task['queue_id']]);
                $db->run("UPDATE {subscribers} SET sync = 'pending', sync_error = '' WHERE email = ?", [$task['email']]);
            }
            if ($new === '') {
                $settings->set('newsletter_last_target', $old); // switched off: the marks stay, and this says what they are about
            } else {
                if (($old !== '' ? $old : $settings->get('newsletter_last_target')) !== $new) {
                    $db->run("UPDATE {subscribers} SET sync = '', sync_error = '' WHERE sync = 'ok'");
                }
                self::takeBackRemovals($db, $previous, $after);
            }
            self::savePrevious($settings, $previous);
        } finally {
            if ($locked) {
                $db->unlock(self::lockName($db));
            }
        }
    }

    /**
     * The waiting removals (given-up ones too) belong to the connection that is left: they are renamed to `remove:N` and it is kept under N.
     *
     * @param array<int, array{service: string, key: string, list: string, webhook: string, given_up_at?: string}> $previous
     * @param array{service: string, key: string, list: string, webhook: string} $connection
     */
    private static function keepRemovals(Db $db, array &$previous, array $connection): void
    {
        if ((int) $db->value("SELECT COUNT(*) FROM {subscription_queue} WHERE action = 'remove'") === 0) {
            return;
        }
        $used = array_column($db->all("SELECT DISTINCT action FROM {subscription_queue} WHERE action LIKE 'remove:%'"), 'action');
        $n = 1;
        while (isset($previous[$n]) || in_array('remove:' . $n, $used, true)) {
            $n++;
        }
        $previous[$n] = $connection;
        $db->run("UPDATE {subscription_queue} SET action = ? WHERE action = 'remove'", ['remove:' . $n]);
    }

    /**
     * Back to a connection (target and key) whose removals still wait: they are ordinary removals again, except of those who are confirmed
     * subscribers once more. With another key they stay `remove:N`.
     *
     * @param array<int, array{service: string, key: string, list: string, webhook: string, given_up_at?: string}> $previous
     * @param array{service: string, key: string, list: string, webhook: string} $current
     */
    private static function takeBackRemovals(Db $db, array &$previous, array $current): void
    {
        foreach ($previous as $n => $connection) {
            if (!self::sameAccount($connection, $current)) {
                continue;
            }
            $db->run('DELETE FROM {subscription_queue} WHERE action = ? AND email IN (SELECT email FROM {subscribers} WHERE status = 1)', ['remove:' . $n]);
            $db->run("UPDATE {subscription_queue} SET action = 'remove' WHERE action = ?", ['remove:' . $n]);
            unset($previous[$n]);
        }
    }

    /** The connections of the waiting `remove:N` tasks. @return array<int, array{service: string, key: string, list: string, webhook: string, given_up_at?: string}> */
    private static function previous(Settings $s): array
    {
        $stored = json_decode($s->get('newsletter_previous'), true);

        return is_array($stored) ? $stored : [];
    }

    /** @param array<int, array{service: string, key: string, list: string, webhook: string, given_up_at?: string}> $previous */
    private static function savePrevious(Settings $s, array $previous): void
    {
        $value = $previous === [] ? '' : (string) json_encode($previous, JSON_FORCE_OBJECT);
        if ($value !== $s->get('newsletter_previous')) {
            $s->set('newsletter_previous', $value);
        }
    }

    /**
     * An old key is kept only while a removal waits for it. When every removal of a kept connection is given up, the time is noted with the
     * connection (`given_up_at`, gone again once one waits); KEPT_DAYS later the given-up ones are deleted.
     */
    private static function forgetUnused(App $app): void
    {
        $db = $app->db();
        $settings = $app->settings();
        if (self::previous($settings) === [] || !$db->lock(self::lockName($db))) {
            return;
        }
        try {
            $previous = self::previous($settings);
            foreach (array_keys($previous) as $n) {
                $action = 'remove:' . $n;
                $tasks = $db->one('SELECT COUNT(*) AS total, SUM(CASE WHEN next_attempt_at IS NULL THEN 0 ELSE 1 END) AS waiting FROM {subscription_queue} WHERE action = ?', [$action]);
                if ((int) ($tasks['total'] ?? 0) === 0) {
                    unset($previous[$n]);
                    continue;
                }
                if ((int) ($tasks['waiting'] ?? 0) > 0) {
                    unset($previous[$n]['given_up_at']);
                    continue;
                }
                $since = strtotime((string) ($previous[$n]['given_up_at'] ?? ''));
                if ($since === false) {
                    $previous[$n]['given_up_at'] = date('Y-m-d H:i:s');
                    continue;
                }
                if ($since > time() - self::KEPT_DAYS * 86400) {
                    continue;
                }
                // under the lock and in the statement itself: only what is still given up
                $dropped = $db->run('DELETE FROM {subscription_queue} WHERE action = ? AND next_attempt_at IS NULL', [$action])->rowCount();
                if ($dropped > 0) {
                    Events::record($db, 'newsletter.removals_dropped', 'warning', $dropped . ' removals for an earlier mailing service connection (' . $action . ') were given up ' . self::KEPT_DAYS . ' days ago and are deleted.',
                        ['count' => $dropped, 'connection' => $n]);
                }
                if ((int) $db->value('SELECT COUNT(*) FROM {subscription_queue} WHERE action = ?', [$action]) === 0) {
                    unset($previous[$n]);
                }
            }
            self::savePrevious($settings, $previous);
        } finally {
            $db->unlock(self::lockName($db));
        }
    }

    private static function lockName(Db $db): string
    {
        return 'newsletter-queue-' . $db->prefix;
    }

    /** Queues adding (after confirmation) or removing (after unsubscribing) an address; nothing without a configured service. */
    public static function enqueue(App $app, string $email, string $action): void
    {
        if (!self::isEnabled($app->settings()) || !in_array($action, ['add', 'remove'], true)) {
            return;
        }
        $db = $app->db();
        // a removal must reach the service after an addition that is on its way there: it waits a minute (also one that replaces such a removal)
        $delay = $action === 'remove' && $db->value("SELECT 1 FROM {subscription_queue} WHERE email = ? AND action IN ('add', 'remove') AND " . self::CLAIMED, [$email]) !== null ? 60 : 0;
        // an older pending task for the same address is redundant – the latest state applies (a removal for an earlier connection stays)
        $db->run("DELETE FROM {subscription_queue} WHERE email = ? AND action IN ('add', 'remove')", [$email]);
        $db->insert('subscription_queue', ['email' => $email, 'action' => $action, 'attempts' => 0, 'next_attempt_at' => date('Y-m-d H:i:s', time() + $delay), 'created_at' => date('Y-m-d H:i:s')]);
        $db->run("UPDATE {subscribers} SET sync = 'pending', sync_error = '' WHERE email = ?", [$email]);
    }

    /**
     * All confirmed subscribers who are not in the service yet (after connecting the service). A task that is being sent is left as it is.
     *
     * @return int how many are waiting
     */
    public static function enqueueAll(App $app): int
    {
        if (!self::isEnabled($app->settings())) {
            return 0;
        }
        $db = $app->db();
        $withdrawn = self::withdrawn($db);
        $emails = array_values(array_filter(array_map('strval', array_column($db->all("SELECT email FROM {subscribers} WHERE status = 1 AND sync <> 'ok'"), 'email')),
            static fn (string $email): bool => !$withdrawn($email)));
        if (!$db->lock(self::lockName($db))) {
            return count($emails); // somebody else is queueing them
        }
        try {
            foreach (array_chunk($emails, 500) as $chunk) {
                $in = Db::placeholders(count($chunk));
                $db->run("DELETE FROM {subscription_queue} WHERE email IN ({$in}) AND action IN ('add', 'remove') AND NOT (action = 'add' AND " . self::CLAIMED . ')', $chunk);
                // in one statement: a run may have finished an address since the list was read
                $queued = $db->run("INSERT INTO {subscription_queue} (email, action, attempts, next_attempt_at, created_at)
                    SELECT s.email, 'add', 0, NOW(), NOW() FROM {subscribers} s WHERE s.email IN ({$in}) AND s.status = 1 AND s.sync <> 'ok'
                    AND NOT EXISTS (SELECT 1 FROM {subscription_queue} q WHERE q.email = s.email AND q.action IN ('add', 'remove'))", $chunk)->rowCount();
                if ($queued > 0) {
                    $db->run("UPDATE {subscribers} AS s SET sync = 'pending', sync_error = '' WHERE s.email IN ({$in}) AND s.status = 1 AND s.sync <> 'ok'
                        AND EXISTS (SELECT 1 FROM {subscription_queue} q WHERE q.email = s.email AND q.action = 'add')", $chunk);
                }
            }
        } finally {
            $db->unlock(self::lockName($db));
        }

        return count($emails);
    }

    /** Retry abandoned tasks right away. */
    public static function retry(App $app): int
    {
        return $app->db()->run('UPDATE {subscription_queue} SET next_attempt_at = NOW(), attempts = 0 WHERE next_attempt_at IS NULL')->rowCount();
    }

    /**
     * Sends the tasks whose turn has come (called by the background cleanup). Removals of an earlier connection (`remove:N`) go out also when
     * no service is connected now.
     *
     * @return int number processed
     */
    public static function processQueue(App $app, int $limit = 10): int
    {
        if (Demo::active()) {
            return 0;
        }
        $s = $app->settings();
        $db = $app->db();
        $done = 0;
        $tasks = $db->all('SELECT * FROM {subscription_queue} WHERE next_attempt_at IS NOT NULL AND next_attempt_at <= NOW()'
            . (self::isEnabled($s) ? '' : " AND action LIKE 'remove:%'") . ' ORDER BY queue_id LIMIT ' . max(1, $limit));
        if ($tasks === []) {
            if ($s->get('newsletter_previous') !== '') {
                self::forgetUnused($app);
            }

            return 0;
        }
        $s->reload(); // read after the rows: a row made by a change of the connection is sent with the connection of after it
        $current = self::connection($s);
        $enabled = self::isEnabled($s);
        $previous = self::previous($s);
        $withdrawn = self::withdrawn($db);
        foreach ($tasks as $u) {
            $email = (string) $u['email'];
            $action = (string) $u['action'];
            $earlier = str_starts_with($action, 'remove:');
            // claimed first: a second run that read the same rows leaves them alone
            if ((!$earlier && !$enabled) || $db->run('UPDATE {subscription_queue} SET next_attempt_at = ?, error = \'\' WHERE queue_id = ? AND action = ? AND next_attempt_at <= NOW()',
                [date('Y-m-d H:i:s', time() + self::CLAIM_SECONDS), $u['queue_id'], $action])->rowCount() === 0) {
                continue;
            }
            $subscriber = $db->one('SELECT status, source FROM {subscribers} WHERE email = ?', [$email]);
            $connection = $earlier ? ($previous[(int) substr($action, 7)] ?? null) : $current;
            // checked right before sending: who is not a confirmed subscriber, or has left or was erased since, is never transferred
            if ($action === 'add' && ((int) ($subscriber['status'] ?? 0) !== 1 || $withdrawn($email))) {
                $db->delete('subscription_queue', ['queue_id' => $u['queue_id']]);
                $db->run("UPDATE {subscribers} SET sync = '', sync_error = '' WHERE email = ?", [$email]);
                continue;
            }
            // an earlier key of today's target: who subscribed again since is not removed from it
            $sameTarget = $earlier && $connection !== null && $enabled && self::target($connection) === self::target($current);
            if ($sameTarget && (int) ($subscriber['status'] ?? 0) === 1) {
                $db->delete('subscription_queue', ['queue_id' => $u['queue_id']]);
                continue;
            }
            try {
                if ($connection === null) {
                    throw new \RuntimeException('The mailing service is not set up.');
                }
                try {
                    self::apply($s, $connection, $email, $action === 'add' ? 'add' : 'remove', (string) ($subscriber['source'] ?? ''));
                } catch (\RuntimeException $e) {
                    // the old key refused (renewed and revoked): the same removal with today's key of the same target
                    if (!$sameTarget || !in_array($e->getCode(), [401, 403], true) || self::sameAccount($connection, $current)) {
                        throw $e;
                    }
                    self::apply($s, $current, $email, 'remove');
                }
                // only while the task is still there (not replaced by a later one meanwhile), and before it goes: nobody sees "no task and not ok"
                if (!$earlier) {
                    $db->run("UPDATE {subscribers} SET sync = 'ok', sync_error = '' WHERE email = ? AND EXISTS (SELECT 1 FROM {subscription_queue} WHERE queue_id = ?)", [$email, $u['queue_id']]);
                }
                $db->delete('subscription_queue', ['queue_id' => $u['queue_id']]);
                $done++;
            } catch (\RuntimeException $e) {
                $attempts = (int) $u['attempts'] + 1;
                $delay = self::RETRY_DELAYS[$attempts - 1] ?? null;
                $error = mb_substr($e->getMessage(), 0, 250) ?: 'The service did not respond.'; // never empty: that is a claim
                $kept = $db->update('subscription_queue', ['attempts' => $attempts, 'error' => $error, 'next_attempt_at' => $delay === null ? null : date('Y-m-d H:i:s', time() + $delay * 60)], ['queue_id' => $u['queue_id']]);
                if ($delay === null && !$earlier && $kept > 0) {
                    $db->run("UPDATE {subscribers} SET sync = 'error', sync_error = ? WHERE email = ?", [$error, $email]);
                }
            }
        }
        self::forgetUnused($app);

        return $done;
    }

    /**
     * Has the address unsubscribed or was it erased (Core\Suppression)? The list is read once.
     *
     * @return \Closure(string): bool
     */
    private static function withdrawn(Db $db): \Closure
    {
        $listed = Suppression::listed($db, Suppression::UNSUBSCRIBED) + Suppression::listed($db, Suppression::ERASED);
        $print = $listed === [] ? null : Suppression::fingerprinter($db);

        return static fn (string $email): bool => $print !== null && isset($listed[(string) $print($email)]);
    }

    /**
     * One add or remove in the service. A service error = RuntimeException with the code and the start of the response (without the key); its
     * code is the HTTP status (0 = no response).
     *
     * @param array{service: string, key: string, list: string, webhook: string} $connection
     */
    public static function apply(Settings $s, array $connection, string $email, string $action, string $source = ''): void
    {
        $service = $connection['service'];
        $key = str_replace(["\r", "\n"], '', $connection['key']); // the key goes into a header – without line breaks
        $items = $connection['list'];
        $toAdd = $action === 'add';
        [$method, $url, $headers, $body, $missingOk] = match ($service) {
            'brevo' => $toAdd
                ? ['POST', 'https://api.brevo.com/v3/contacts', ['api-key: ' . $key], ['email' => $email, 'listIds' => [(int) $items], 'updateEnabled' => true], false]
                : ['POST', 'https://api.brevo.com/v3/contacts/lists/' . rawurlencode($items) . '/contacts/remove', ['api-key: ' . $key], ['emails' => [$email]], true],
            'mailerlite' => ['POST', 'https://connect.mailerlite.com/api/subscribers', ['Authorization: Bearer ' . $key],
                $toAdd ? ['email' => $email, 'groups' => [$items], 'status' => 'active'] : ['email' => $email, 'status' => 'unsubscribed'], !$toAdd],
            'mailchimp' => [$toAdd ? 'PUT' : 'PATCH', 'https://' . self::dataCenter($key) . '.api.mailchimp.com/3.0/lists/' . rawurlencode($items) . '/members/' . md5(mb_strtolower($email)),
                ['Authorization: Basic ' . base64_encode('talea:' . $key)], $toAdd ? ['email_address' => $email, 'status_if_new' => 'subscribed', 'status' => 'subscribed'] : ['status' => 'unsubscribed'], !$toAdd],
            'ecomail' => $toAdd
                ? ['POST', 'https://api2.ecomailapp.cz/lists/' . rawurlencode($items) . '/subscribe', ['key: ' . $key], ['subscriber_data' => ['email' => $email], 'update_existing' => true, 'resubscribe' => true, 'skip_confirmation' => true], false]
                : ['DELETE', 'https://api2.ecomailapp.cz/lists/' . rawurlencode($items) . '/unsubscribe', ['key: ' . $key], ['email' => $email], true],
            'smartemailing' => ['POST', 'https://app.smartemailing.cz/api/v3/import', ['Authorization: Basic ' . base64_encode($key)],
                ['settings' => ['update' => true, 'skip_invalid_emails' => true], 'data' => [['emailaddress' => $email, 'contactlists' => [['id' => (int) $items, 'status' => $toAdd ? 'confirmed' : 'unsubscribed']]]]], false],
            'webhook' => ['POST', $connection['webhook'], [], ['event' => $toAdd ? 'subscribed' : 'unsubscribed', 'site' => $s->get('site_name'), 'email' => $email,
                'source' => $source, 'time' => date('c')], false],
            default => throw new \RuntimeException('The mailing service is not set up.'),
        };
        // tests: the service URL can be redirected to a local fake server (only through the database, it is not in the admin)
        $test = $s->get('newsletter_test_url');
        if ($test !== '' && preg_match('#^http://127\.0\.0\.1:\d+$#', $test)) {
            $url = $test . '/' . $service . (string) parse_url($url, PHP_URL_PATH);
        }
        [$code, $response] = self::http($method, $url, $headers, $body);
        if (($code >= 200 && $code < 300) || ($missingOk && $code === 404)) {
            return; // removing an address the service does not know is fine
        }
        // the error text is stored with the subscriber; the admin translates 'The service did not respond.' when displaying it
        throw new \RuntimeException($code === 0 ? 'The service did not respond.' : 'HTTP ' . $code . ($response !== '' ? ': ' . mb_substr(trim(strip_tags($response)), 0, 180) : ''), $code);
    }

    /** Mailchimp: the data center is after the dash in the key (…-us21). */
    private static function dataCenter(string $key): string
    {
        return preg_match('/-([a-z]{2}\d{1,3})$/', $key, $m) ? $m[1] : 'us1';
    }

    /** @param list<string> $headers @return array{0: int, 1: string} response code (0 = no response) and body */
    private static function http(string $method, string $url, array $headers, ?array $body): array
    {
        $response = @file_get_contents($url, false, stream_context_create(['http' => [
            'method' => $method, 'timeout' => 6, 'ignore_errors' => true, 'follow_location' => 0, // the service does not redirect the request elsewhere
            'header' => implode("\r\n", array_merge(['Content-Type: application/json; charset=utf-8', 'Accept: application/json', 'User-Agent: Talea/' . TALEA_VERSION], $headers)) . "\r\n",
            'content' => $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]]));
        $code = isset($http_response_header[0]) && preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $m) ? (int) $m[1] : 0;

        return [$code, is_string($response) ? $response : ''];
    }
}
