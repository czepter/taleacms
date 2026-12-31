<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Notifications about a published news item: the webhook (search engines are told by the job Core\IndexNow). Called right after publishing in the admin and also after
 * visits to the site (at most once per minute) - thanks to that, news items scheduled for the future and news items published
 * through Claude (MCP) are announced as soon as their time comes. In the background the mail queue is also sent and links are checked.
 */
final class Notifications
{
    /** True once a visit's response was handed to the visitor (the web server lets the script run on): only then a long job may run on that visit. */
    private static bool $detached = false;

    public static function detached(): bool
    {
        return self::$detached;
    }

    /** After the page is sent to the visitor (index.php). */
    public static function runInBackground(App $app): void
    {
        $s = $app->settings();
        if (time() - $s->int('notification_check') < 60) {
            return;
        }
        $s->set('notification_check', (string) time());
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            self::$detached = true;
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request(); // LiteSpeed's lsapi
            self::$detached = true;
        }
        ignore_user_abort(true);
        try {
            Scheduler::run($app, 'visit', 8.0); // 2.8: the same job list as cron, only the jobs that may run on a visit
        } catch (\Throwable) {
            // background work must not break the site; the next attempt happens on the next visit
        }
    }

    /** A run that started and neither finished nor failed (the server cut it off) is not started again within this many seconds. */
    private const int CLEANUP_RETRY_AFTER = 3000;

    /**
     * Once a day: retention prunes (events, search statistics, webhook and connector queues, IP checks), enquiries past the configured
     * retention period and unconfirmed subscription sign-ups older than 30 days (GDPR – without consent the address is not kept). Runs
     * regardless of whether an extension is enabled: data from the time when it was enabled is deleted too.
     *
     * Every step runs, also when one before it fails. The day counts as done (data_cleanup) only when all steps worked, so a run that failed is
     * tried again – after about an hour (CLEANUP_RETRY_AFTER), on a visit too when cron is not active. data_cleanup_started is written before the
     * work: a run the server cut off is not started again by every pass either, it waits for the same hour (cleanupWaiting(), the job then leaves its record alone).
     *
     * @return list<string> the steps that failed, named without what they held (empty: nothing failed or nothing was due)
     */
    public static function purgePersonalData(App $app): array
    {
        $s = $app->settings();
        if (!self::cleanupDue($s)) {
            return [];
        }
        $s->set('data_cleanup_started', (string) time());
        $db = $app->db();
        $failed = self::runEach([
            'events' => fn () => Events::prune($db),
            'change log' => fn () => $db->run('DELETE FROM {change_log} WHERE created_at < NOW() - INTERVAL 180 DAY'),
            'search statistics' => fn () => SearchStats::prune($db), // what visitors searched for, 400 days
            'webhooks' => fn () => Webhook::prune($db), // delivery payloads may carry enquiry data, 30 days
            'connectors' => fn () => Connectors::prune($db), // queued payloads may carry personal data, 30 days
            'rate limits' => fn () => Antispam::prune($db), // IP check records, 1 day
            'applications' => fn () => Jobs::purgeApplications($app), // applications to job openings first: they usually have a shorter retention (2.11)
            'enquiries' => fn () => \Talea\Admin\Modules\Enquiries::deleteExpired($app),
            'bookings' => fn () => Booking::purge($app), // bookings follow the same retention (3.0)
            'reservations' => fn () => Reservations::purge($app), // so do table reservations
            'reservation requests' => fn () => Reservations::closeExpired($db),
            // records of cookie consents should not be kept forever
            'cookie consents' => fn () => $s->int('cookies_log_months') > 0 ? $db->run('DELETE FROM {consents} WHERE created_at < NOW() - INTERVAL ? MONTH', [$s->int('cookies_log_months')]) : null,
            'sign-ups' => fn () => $db->run('DELETE FROM {subscribers} WHERE status = 0 AND created_at < NOW() - INTERVAL 30 DAY'),
        ]);
        if ($failed === []) {
            $s->set('data_cleanup', (string) time());
        }

        return $failed;
    }

    /** Whether the daily retention and personal-data clean-up is due (not run in the last 24 hours and not waiting for a retry). */
    public static function cleanupDue(Settings $s): bool
    {
        return !self::cleanupWaiting($s) && time() - $s->int('data_cleanup') >= 86400;
    }

    /** The last run started and has not completed (it failed, or the server cut it off) and is not due again yet: a pass of the job leaves it be. */
    public static function cleanupWaiting(Settings $s): bool
    {
        $started = $s->int('data_cleanup_started');

        return $started > $s->int('data_cleanup') && time() - $started < self::CLEANUP_RETRY_AFTER;
    }

    /**
     * Runs every step, whatever happens to the one before. A step that throws is reported to the error tracking with its exception and named in the
     * result by its label and the kind of error only: what the database says may quote the data the step was deleting.
     *
     * @param array<string, callable(): mixed> $steps
     * @return list<string> the steps that failed
     */
    public static function runEach(array $steps): array
    {
        $failed = [];
        foreach ($steps as $label => $step) {
            try {
                $step();
            } catch (\Throwable $e) {
                ErrorReport::capture($e, 'error', ['tags' => ['job' => 'cleanup', 'step' => $label], 'fingerprint' => ['cleanup', $label, $e::class]]);
                $failed[] = $label . ' (' . (new \ReflectionClass($e))->getShortName() . ($e instanceof \PDOException ? ' ' . $e->getCode() : '') . ')';
            }
        }

        return $failed;
    }

    /** Announces all published and not yet announced news items (at most 2 days old, so that the archive is not sent out after an outage). */
    public static function process(App $app): void
    {
        $db = $app->db();
        // scheduled pages: a hidden page publishes itself at the given time
        // scheduled collection items (1.9) likewise
        $items = $db->run('UPDATE {collection_items} SET visible = TRUE, publish_at = NULL WHERE publish_at IS NOT NULL AND publish_at <= NOW() AND deleted_at IS NULL')->rowCount();
        if ($db->run('UPDATE {pages} SET visible = TRUE, publish_at = NULL WHERE publish_at IS NOT NULL AND publish_at <= NOW() AND deleted_at IS NULL')->rowCount() + $items > 0) {
            \Talea\Front\Cache::clear();
        }
        $newsItems = $db->all('SELECT news_id, noindex FROM {news} WHERE visible = TRUE AND published_at <= NOW() AND announced_at IS NULL AND ' . \Talea\Core\Members::notGated('news', 'news_id') . ' ORDER BY published_at LIMIT 5');
        foreach ($newsItems as $c) {
            // mark first: if the notification fails, it must not repeat forever
            if ($db->run('UPDATE {news} SET announced_at = NOW() WHERE news_id = ? AND announced_at IS NULL', [$c['news_id']])->rowCount() === 0) {
                continue;
            }
            \Talea\Front\Cache::clear(); // a scheduled news item has just gone out - the cached listing does not know it yet
            SocialDrafts::prepare($app, (int) $c['news_id']); // post drafts for the chosen networks (2.13) – a person posts them
            if ($c['noindex'] || (int) $db->value('SELECT published_at < NOW() - INTERVAL 2 DAY FROM {news} WHERE news_id = ?', [$c['news_id']]) === 1) {
                continue;
            }
            Webhook::articlePublished($app, (int) $c['news_id']);
            GoogleBusiness::newsPublished($app, (int) $c['news_id']); // a post on the Business Profile when the administrator opted in (2.13)
        }
    }
}
