<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Background jobs (2.8): one list of what the site does by itself, when each job runs, and what happened last time.
 *
 * Two triggers run the same list:
 *  - cron calling /tasks (every 5 minutes, the reliable way): every due job, with a larger time budget;
 *  - a visit to the site (Notifications::runInBackground, at most once a minute, after the page is sent): only jobs marked
 *    "any", with a small budget, so a site without cron still publishes on time and sends its mail.
 * A job is due when INTERVAL seconds passed since it last ran. Its result goes to tl_jobs (last run, last success, the
 * error, failures in a row); after FAILURES_TO_ALERT failures in a row the event task.failed is recorded (Core\Events),
 * and task.recovered when it works again. One run at a time: a database lock, so cron and a visit never run jobs twice.
 */
final class Scheduler
{
    /**
     * name => [interval in seconds, 'any' (also on visits) | 'cron' (only from cron), label]. Interval 0 = on every trigger:
     * the queues decide themselves what is due, and the clean-up keeps its own pace.
     */
    public const array JOBS = [
        'notifications' => [0, 'any', 'Scheduled publishing and announcements'],
        'indexnow' => [300, 'any', 'Reporting new, changed and removed pages to search engines'],
        'mail' => [0, 'any', 'Sending e-mail'],
        'webhooks' => [0, 'any', 'Webhook deliveries'],
        'newsletter_sync' => [0, 'any', 'Subscribers to the mailing service'],
        'newsletter_mailing' => [0, 'cron', 'Sending newsletters'],
        'media_sync' => [0, 'any', 'Off-site copy of the media'],
        'backup' => [3600, 'any', 'Automatic backups'],
        'links' => [300, 'any', 'Checking links'],
        'redirects' => [86400, 'any', 'Redirects for addresses visitors could not find'],
        // #161: the previous month's report is stored once the month has turned – before the clean-up deletes its oldest sources,
        // and before the monthly e-mail, which is written from it
        'report_archive' => [3600, 'any', 'Monthly report archive: the previous month stored, 24 months kept'],
        'cleanup' => [900, 'any', 'Deleting old personal data and events'],
        'trash' => [86400, 'any', 'Emptying the trash: what was deleted more than 30 days ago'],
        'alerts' => [300, 'any', 'Alert e-mails'],
        'security' => [86400, 'any', 'Suspending unused accounts and connections, encrypting stored secrets'],
        'validity' => [3600, 'any', 'Content that expires or asks for review'],
        'experiments' => [3600, 'any', 'A/B tests: automatic promotion of a winner'],
        'events' => [3600, 'any', 'Repeating events move to their next date'],
        'triage' => [300, 'any', 'Sorting new enquiries with the writing assistant'],
        'connectors' => [0, 'any', 'Deliveries to connected services'],
        'agent_journal' => [86400, 'any', 'Undo journal of Claude sessions: older than 30 days removed'],
        'search_data' => [86400, 'any', 'Search Console and Bing data'],
        'gbp' => [86400, 'any', 'Google Business Profile: hours out, reviews in'],
        'notices' => [3600, 'any', 'Official notice board: postings and takedowns'],
        'heartbeat' => [3600, 'any', 'Report to the fleet console'],
        'fleet_uptime' => [300, 'any', 'Fleet console: are the sites up'],
        'fleet_expiry' => [3600, 'any', 'Fleet console: reminders of certificates and domains that expire'],
        'monthly_report' => [3600, 'any', 'Monthly report by e-mail'],
        'cookie_scan' => [86400, 'cron', 'What cookies the site sets'],
        'exposure' => [86400, 'cron', 'Checking that the web server does not hand out private files'],
        'agent_runs' => [3600, 'any', 'Scheduled Claude runs: noticing runs nobody picked up'],
        'booking_reminders' => [3600, 'any', 'Online booking: reminders before the appointment'],
        'registration_reminders' => [3600, 'any', 'Course registration: reminder of unanswered requests'],
        'reservation_requests' => [300, 'any', 'Table reservations: requests that ran out without an answer'],
        'import_recheck' => [0, 'any', 'Imported content checked again with today\'s sanitizers'],
        'media_staging' => [3600, 'any', 'Files waiting for approval: public with the content that uses them, deleted after 30 days'],
        'search_index' => [60, 'any', 'Site search: pages, items and news not indexed yet'],
        'page_cache' => [0, 'any', 'Page cache: emptied on a new day, warmed after changes'],
        'sites_cleanup' => [3600, 'any', 'Sites in the trash for 30 days: their tables are dropped'],
    ];

    public const int FAILURES_TO_ALERT = 3;

    /**
     * What a job returns when it had nothing to do because an earlier try is still waiting for its retry: the job's record (last run, failures,
     * last error) stays as it was, so a visit between a failed run and its retry does not write the failure over with "ok".
     */
    public const string WAITING = 'waiting for the next try';

    /** Jobs over the owner's shared tables and files (multisite, docs/specs/multisite.md): they run with site 1 only. */
    public const array OWNER_JOBS = ['backup', 'media_sync', 'media_staging', 'agent_journal', 'security', 'sites_cleanup'];

    /** Of the OWNER_JOBS: those over files that belong to the whole install (backups, the media folder); they run for the first owner only (Owners::sharedFilesRefusal()). */
    public const array INSTALL_JOBS = ['backup', 'media_sync'];

    /** Lock name per table prefix (Db::lock adds the database): two sites must not wait for each other's jobs. */
    private static function lockName(Db $db): string
    {
        return 'sched-' . $db->prefix;
    }

    /**
     * Every job with its implementation: it gets the app and the trigger (cron | visit) and returns a short result.
     *
     * @return array<string, array{0: int, 1: string, 2: string, 3: callable(App, string): string}>
     */
    public static function jobs(): array
    {
        $jobs = [
            'notifications' => function (App $app): string {
                Notifications::process($app);

                return 'ok';
            },
            'indexnow' => fn (App $app): string => IndexNow::run($app),
            'mail' => fn (App $app, string $source): string => 'sent ' . Mail::processQueue($app->settings(), $source === 'cron' ? 30 : 10),
            'webhooks' => fn (App $app, string $source): string => 'delivered ' . Webhook::processQueue($app->settings(), $source === 'cron' ? 30 : 10),
            'newsletter_sync' => fn (App $app): string => 'synced ' . Newsletter::processQueue($app),
            'newsletter_mailing' => fn (App $app): string => 'sent ' . Mailing::processQueue($app),
            'media_sync' => function (App $app, string $source): string {
                RemoteBackup::syncMediaInBackground($app->settings(), $source === 'cron' ? 25 : 10);

                return 'ok';
            },
            'backup' => function (App $app, string $source): string {
                if (!self::backupMayRun($source)) {
                    return self::WAITING; // a visitor never waits for a dump; leave it due for cron
                }
                Backup::createAutomatic($app->db(), $app->settings());

                return 'ok';
            },
            'links' => function (App $app): string {
                Links::runInBackground($app);

                return 'ok';
            },
            'redirects' => fn (App $app): string => RedirectMatcher::run($app),
            'cleanup' => function (App $app): string {
                // a step that fails does not keep the others from running; counters run every 15 minutes, personal data and logs once a day
                $failed = Notifications::runEach([
                    'counters' => fn () => Antispam::cleanUpCounters(),
                ]);
                $s = $app->settings();
                $waiting = Notifications::cleanupWaiting($s);
                if (!$waiting && time() - $s->int('data_cleanup') >= 86400) {
                    $failed = [
                        ...Notifications::purgePersonalData($app, false),
                        ...Notifications::runEach([
                            'events' => fn () => Events::prune($app->db()),
                            'search statistics' => fn () => SearchStats::prune($app->db()), // what visitors searched for, 400 days
                            'webhooks' => fn () => Webhook::prune($app->db()), // delivery payloads may carry enquiry data, 30 days
                            'connectors' => fn () => Connectors::prune($app->db()), // queued payloads may carry personal data, 30 days
                        ]),
                        ...$failed,
                    ];
                }
                if ($failed !== []) {
                    throw new \RuntimeException('Clean-up failed: ' . implode(', ', $failed)); // recorded as a failure of the job; the personal data are tried again after about an hour
                }

                return $waiting ? self::WAITING : 'ok';
            },
            'trash' => fn (App $app): string => 'news ' . \Talea\Admin\Modules\News::emptyTrash($app->db()) . ', pages ' . \Talea\Admin\Modules\Pages::emptyTrash($app->db())
                . ', items ' . \Talea\Admin\Modules\Collections::emptyTrash($app->db()) . ', enquiries ' . \Talea\Admin\Modules\Enquiries::emptyTrash($app->db()),
            'alerts' => fn (App $app): string => Alerts::run($app),
            'security' => function (App $app): string {
                $done = SecurityHygiene::run($app);
                $sealed = Vault::sealAll($app->db()); // passwords and keys in plain text, in every site of the install (only with TALEA_SECRET_KEY)

                return 'suspended ' . count($done['blocked']) . ', revoked ' . count($done['revoked']) . ', sealed ' . $sealed;
            },
            'validity' => fn (App $app): string => Validity::run($app),
            'experiments' => fn (App $app): string => \Talea\Builder\Experiments::autoPromote($app),
            'events' => fn (App $app): string => Calendar::run($app),
            'triage' => fn (App $app): string => Triage::run($app),
            'connectors' => fn (App $app): string => Connectors::processQueue($app),
            'agent_journal' => fn (App $app): string => AgentJournal::purge($app->db()),
            'sites_cleanup' => fn (App $app): string => Sites::enabled() ? Sites::cleanup($app->db()) : 'off',
            'search_data' => fn (App $app): string => SearchData::run($app),
            'gbp' => fn (App $app): string => GoogleBusiness::run($app),
            'notices' => fn (App $app): string => Notices::run($app),
            'heartbeat' => fn (App $app): string => \Talea\Fleet\Link::send($app),
            'fleet_uptime' => fn (App $app): string => \Talea\Fleet\Console::checkUptime($app),
            'fleet_expiry' => fn (App $app): string => \Talea\Fleet\Expiry::remind($app),
            'report_archive' => fn (App $app): string => ReportArchive::runIfDue($app),
            'monthly_report' => fn (App $app): string => MonthlyReport::runIfDue($app),
            'cookie_scan' => function (App $app): string {
                $scan = Privacy::scan($app);

                return $scan['error'] !== '' ? $scan['error'] : 'pages ' . $scan['pages'] . ', cookies ' . count($scan['cookies']);
            },
            'exposure' => function (App $app): string {
                $result = Exposure::run($app);

                return $result['state'] . ($result['leaks'] !== [] ? ': ' . implode(', ', $result['leaks']) : '');
            },
            'agent_runs' => fn (App $app): string => 'missed ' . AgentSchedules::markMissed($app),
            'booking_reminders' => fn (App $app): string => Booking::remind($app),
            'registration_reminders' => fn (App $app): string => Registrations::remind($app),
            'reservation_requests' => fn (App $app): string => ReservationFlow::run($app),
            'media_staging' => fn (App $app): string => MediaStaging::cleanup($app->db()),
            'search_index' => fn (App $app, string $source): string => 'indexed ' . Search::complete($app->db(), $source === 'cron' ? 300 : 50), // a slice a minute, also without cron
            'page_cache' => fn (App $app, string $source): string => \Talea\Front\Cache::maintain($app, $source === 'cron' ? 20.0 : 0.0), // a visit only checks the day
            'import_recheck' => function (App $app, string $source): string {
                $state = ImportRecheck::run($app->db(), $app->settings(), $source === 'cron' ? 20.0 : 2.0); // nothing to do once done (3.3.3, N63)

                return $state === null ? 'not needed' : ($state['done'] ? 'done' : 'checked ' . $state['checked']) . ', changed ' . $state['changed'];
            },
        ];
        $all = [];
        foreach (self::JOBS as $name => [$interval, $where, $label]) {
            $all[$name] = [$interval, $where, $label, $jobs[$name]];
        }

        return $all + \Talea\Extension\Registry::get()->jobs(); // jobs of add-ons (3.0), ext_<slug>_<name>
    }

    /**
     * Runs the due jobs within the time budget. Returns name => result for the jobs that ran.
     *
     * @param 'cron'|'visit' $source
     * @return array<string, string>
     */
    public static function run(App $app, string $source, float $budget): array
    {
        if (SiteImport::running() !== null) {
            return ['site_import' => SiteImport::work($app, $budget)]; // the import owns the site: no other job touches it until it is done
        }
        \Talea\Extension\Registry::boot($app);
        $db = $app->db();
        // a visit gives way at once; cron waits for a run started by a visit to finish, so its call is never skipped
        if (!$db->lock(self::lockName($db), $source === 'cron' ? 20 : 0)) {
            return []; // another run is in progress
        }
        $end = microtime(true) + $budget;
        $results = [];
        ErrorReport::retryOutbox(); // error reports the tracker did not take earlier (Core\ErrorReport)
        try {
            $state = [];
            foreach ($db->all('SELECT name, last_run, failures FROM {jobs}') as $r) {
                $state[(string) $r['name']] = $r;
            }
            foreach (self::jobs() as $name => [$interval, $where, , $job]) {
                if (microtime(true) > $end) {
                    break; // the rest stays due for the next run
                }
                if (($where === 'cron' && $source !== 'cron') || !self::applies($name, $app->settings()) || (in_array($name, self::OWNER_JOBS, true) && $db->prefix !== $db->ownerPrefix) || (in_array($name, self::INSTALL_JOBS, true) && !Owners::isFirst($db))) {
                    continue;
                }
                $last = isset($state[$name]['last_run']) ? strtotime((string) $state[$name]['last_run']) : false;
                if (!self::isDue($last === false ? null : $last, $interval, time())) {
                    continue;
                }
                $results[$name] = self::runOne($app, $name, $job, $source, (int) ($state[$name]['failures'] ?? 0));
            }
        } finally {
            $db->unlock(self::lockName($db));
        }

        return $results;
    }

    /**
     * A dump takes seconds to minutes: on a visit it runs only when the response is already with the visitor (PHP-FPM, LiteSpeed). Under
     * mod_php or the built-in server the visitor would wait for it, so there the backup stays with cron and the administration.
     */
    public static function backupMayRun(string $source): bool
    {
        return $source !== 'visit' || Notifications::detached();
    }

    /** Jobs of a role or feature the site does not have: disabled features stay off the schedule and out of System status. */
    public static function applies(string $name, Settings $s): bool
    {
        return match ($name) {
            'heartbeat' => \Talea\Fleet\Link::isPaired($s),
            'fleet_uptime', 'fleet_expiry' => Extensions::isEnabled($s, 'fleet'),
            'media_sync' => RemoteBackup::isOn($s) && $s->bool('backup_media'),
            'links' => $s->bool('link_check') && function_exists('curl_init'),
            'alerts' => $s->bool('alerts_enabled') && !Demo::active(),
            'triage' => Extensions::isEnabled($s, 'enquiries') && Extensions::isEnabled($s, 'assistant') && $s->bool('triage_assistant') && $s->get('ai_key') !== '',
            'monthly_report' => $s->bool('report_monthly') && !Demo::active(),
            'booking_reminders' => Booking::isOn($s),
            'registration_reminders' => Extensions::isEnabled($s, 'enquiries'),
            'agent_runs' => Extensions::isEnabled($s, 'claude'),
            'sites_cleanup' => Sites::enabled(),
            'page_cache' => $s->bool('page_cache'),
            'newsletter_sync' => Newsletter::isEnabled($s) || $s->get('newsletter_previous') !== '',
            'import_recheck' => ($state = ImportRecheck::state($s)) !== null && !$state['done'],
            default => true,
        };
    }

    /** Whether a job is due: never run, or its interval has passed (a little early is fine – cron is not exact). */
    public static function isDue(?int $lastRun, int $interval, int $now): bool
    {
        return $interval <= 0 || $lastRun === null || $now - $lastRun >= $interval - min(30, (int) ($interval / 10));
    }

    /** @param callable(App, string): string $job */
    private static function runOne(App $app, string $name, callable $job, string $source, int $failures): string
    {
        $db = $app->db();
        $start = microtime(true);
        $now = date('Y-m-d H:i:s');
        try {
            $result = mb_substr((string) $job($app, $source), 0, 120);
            if ($result === self::WAITING) {
                return $result;
            }
            $db->upsert('jobs', ['name' => $name, 'last_run' => $now, 'last_ok' => $now, 'last_error' => '', 'failures' => 0, 'runs' => 1, 'duration_ms' => (int) ((microtime(true) - $start) * 1000)], ['name'], ['last_run', 'last_ok', 'last_error', 'failures', 'runs' => '{old.runs} + 1', 'duration_ms']);
            if ($failures >= self::FAILURES_TO_ALERT) {
                Events::record($db, 'task.recovered', 'info', t('The background job “%s” works again.', $name), ['job' => $name]);
            }

            return $result;
        } catch (\Throwable $e) {
            // a job that fails every run is one issue in the error tracking, not one per run
            ErrorReport::capture($e, 'error', ['tags' => ['job' => $name], 'fingerprint' => ['job', $name, $e::class]]);
            $error = mb_substr($e->getMessage(), 0, 255);
            $db->upsert('jobs', ['name' => $name, 'last_run' => $now, 'last_error' => $error, 'failures' => 1, 'runs' => 1, 'duration_ms' => (int) ((microtime(true) - $start) * 1000)], ['name'], ['last_run', 'last_error', 'failures' => '{old.failures} + 1', 'runs' => '{old.runs} + 1', 'duration_ms']);
            if ($failures + 1 === self::FAILURES_TO_ALERT) {
                Events::record($db, 'task.failed', 'error', t('The background job “%s” failed %d times in a row: %s', $name, self::FAILURES_TO_ALERT, $error), ['job' => $name]);
            }

            return 'error: ' . $error;
        }
    }

    /**
     * The state of every job for System status and get_health.
     *
     * @return list<array{name: string, label: string, interval: int, where: string, last_run: ?string, last_ok: ?string, last_error: string, failures: int, runs: int}>
     */
    public static function overview(Db $db, ?Settings $s = null): array
    {
        $state = [];
        foreach ($db->all('SELECT * FROM {jobs}') as $r) {
            $state[(string) $r['name']] = $r;
        }
        $out = [];
        foreach (self::jobs() as $name => [$interval, $where, $label]) {
            if ($s !== null && !self::applies($name, $s)) {
                continue;
            }
            $r = $state[$name] ?? [];
            $out[] = ['name' => $name, 'label' => $label, 'interval' => $interval, 'where' => $where, 'last_run' => $r['last_run'] ?? null, 'last_ok' => $r['last_ok'] ?? null,
                'last_error' => (string) ($r['last_error'] ?? ''), 'failures' => (int) ($r['failures'] ?? 0), 'runs' => (int) ($r['runs'] ?? 0)];
        }

        return $out;
    }
}
