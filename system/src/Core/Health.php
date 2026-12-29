<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * System health (health check): a set of quick checks of the server, database, security and operation.
 * The result is shown in Settings and is also available as JSON for monitoring (/status.json?token=...).
 */
final class Health
{
    /**
     * @param bool $details true = the administrator's own System status page: it may name a file and quote the mail server; what leaves the
     *        site (status.json, the heartbeat, the monthly report, get_health) gets counts only
     * @return list<array{group:string, name:string, status:string, info:string, links?: list<array{text:string, url:string}>}> status: ok | warning | error; links = where to fix it (a user, a connection)
     */
    public static function checks(App $app, bool $details = false): array
    {
        $k = [];
        $add = function (string $group, string $name, bool|string $state, string $info, array $links = []) use (&$k): void {
            $k[] = ['group' => $group, 'name' => $name, 'status' => is_bool($state) ? ($state ? 'ok' : 'error') : $state, 'info' => $info] + ($links !== [] ? ['links' => $links] : []);
        };
        $db = $app->db();
        $siteSettings = $app->settings();

        // --- server (names and texts go through t(); the "stav" values are not translated - monitoring reads them)
        $add(t('Server'), t('PHP version'), PHP_VERSION_ID >= 80500, PHP_VERSION_ID >= 80500 ? PHP_VERSION : t('%s - the system requires 8.5 or newer', PHP_VERSION));
        foreach (['pdo_' . $db->dialect()->name() => t('database'), 'mbstring' => t('text with diacritics'), 'gd' => t('image processing')] as $ext => $purpose) {
            $add(t('Server'), t('Extension %s', $ext), extension_loaded($ext), extension_loaded($ext) ? $purpose : t('%s - missing', $purpose));
        }
        $add(t('Server'), t('Extension %s', 'fileinfo'), Files::finfoAvailable() ? 'ok' : 'warning', Files::finfoAvailable() ? t('checking that an uploaded file is what it claims to be') : t('checking that an uploaded file is what it claims to be - missing: forms then accept only PDF, images, ZIP and Office files by their first bytes'));
        foreach (['exif' => t('correct rotation of photos from phones'), 'intl' => t('language-aware sorting'), 'curl' => t('notifying search engines about new content')] as $ext => $purpose) {
            $add(t('Server'), t('Extension %s', $ext), extension_loaded($ext) ? 'ok' : 'warning', extension_loaded($ext) ? $purpose : t('%s - installing it is recommended', $purpose));
        }
        $add(t('Server'), t('Upload size limit'), self::bytes((string) ini_get('upload_max_filesize')) >= 8 * 1024 * 1024 ? 'ok' : 'warning', 'upload_max_filesize = ' . ini_get('upload_max_filesize') . ', post_max_size = ' . ini_get('post_max_size'));
        $freeSpace = @disk_free_space(TALEA_ROOT);
        if ($freeSpace !== false) {
            $add(t('Server'), t('Free disk space'), $freeSpace > 200 * 1024 * 1024 ? 'ok' : 'warning', self::size((int) $freeSpace));
        }

        // --- database
        $add(t('Database'), t('Server'), 'ok', (string) $db->value('SELECT VERSION()'));
        $pending = count(Migrator::pending($db));
        $add(t('Database'), t('Database structure'), $pending === 0, $pending === 0 ? t('up to date') : t('%d migrations pending - run "php bin/migrate" on the server', $pending));
        [$clockState, $clockInfo] = self::clock($siteSettings->get('time_zone'), date_default_timezone_get(), intdiv((int) date('Z'), 60),
            (int) $db->value('SELECT ' . $db->dialect()->sessionOffsetMinutes()));
        $add(t('Database'), t('Time zone'), $clockState, $clockInfo);
        $size = $db->tablesSize();
        $add(t('Database'), t('Size'), 'ok', t('%s, news items: %d', self::size($size), (int) $db->value('SELECT COUNT(*) FROM {news}')));

        // --- files and security
        foreach (['media' => t('uploaded images'), 'storage/log' => t('error log'), 'storage/cache' => t('temporary data')] as $folder => $purpose) {
            $ok = is_dir(TALEA_ROOT . '/' . $folder) ? is_writable(TALEA_ROOT . '/' . $folder) : is_writable(TALEA_ROOT);
            $add(t('Files'), t('Write access to %s/', $folder), $ok, $ok ? $purpose : t('%s - set write permissions', $purpose));
        }
        if (!Config::fromEnv()) { // in a container install.php belongs to the image and refuses to run once installed
            $add(t('Security'), t('Installer'), !is_file(TALEA_ROOT . '/install.php') ? 'ok' : 'warning', is_file(TALEA_ROOT . '/install.php') ? t('install.php is still on the server - delete it') : t('install.php has been removed'));
        }
        if (!Config::fromEnv() && is_file(TALEA_ROOT . '/config.php')) {
            $open = Config::readableByEveryone(TALEA_ROOT . '/config.php');
            $add(t('Security'), t('Permissions of config.php'), $open ? 'warning' : 'ok', $open ? t('every user of the server can read config.php (database password, secret key) – restrict it below') : t('only the site\'s own user can read config.php'));
        }
        $add(t('Security'), 'HTTPS', $app->request->isHttps() ? 'ok' : 'warning', $app->request->isHttps() ? t('the site runs over an encrypted connection') : t('the site does not run over HTTPS - sign-in details travel unencrypted'));
        $add(t('Security'), t('Debug mode'), !$app->debug(), $app->debug() ? t('debug = true is set in config.php; turn it off on a live site') : t('off'));
        [$keyState, $keyInfo] = Vault::status($siteSettings);
        $add(t('Security'), t('Encryption key'), $keyState, $keyInfo);
        if (($captchaProblem = Captcha::secretProblem($siteSettings)) !== null) {
            $add(t('Security'), 'CAPTCHA', 'error', $captchaProblem);
        }
        if (Auth::passkeyOnlyOff()) {
            $add(t('Security'), t('Passkey-only sign-in'), 'warning', t('TALEA_PASSKEY_ONLY_OFF is set: passkey-only sign-in is off, and administrators without an app or backup codes sign in with the password alone. Remove it once you are back in.'));
        }
        $exposure = Exposure::last($siteSettings);
        $add(t('Security'), t('Private files'), match ($exposure['state'] ?? '') { 'leak' => 'error', 'unreachable' => 'warning', default => 'ok' }, match ($exposure['state'] ?? '') {
            'leak' => t('the web server hands out %s – block storage/ and config.php in its configuration (docs/DEPLOYMENT.md)', implode(', ', $exposure['leaks'] ?? [])),
            'unreachable' => t('not checked: the server could not reach its own address (%s)', Exposure::errorText((string) ($exposure['error'] ?? ''))),
            'ok' => t('checked %s: storage/ and config.php are not served', format_date(date('Y-m-d H:i:s', (int) ($exposure['time'] ?? 0)), true)),
            default => t('not checked yet – the daily background job (cron) does it'),
        });
        $add(t('Security'), t('Security headers'), 'ok', t('the system sends X-Content-Type-Options, Referrer-Policy and X-Frame-Options; the administration also sends a Content-Security-Policy and forbids caching'));

        // --- accounts and access (2.8, Core\SecurityHygiene): what the daily check looks at, each item with a link to fix it
        $hygiene = SecurityHygiene::findings($app);
        $blocked = $db->all('SELECT user_id, public_id, username, name, auto_blocked_at FROM {users} WHERE blocked = TRUE ORDER BY username');
        foreach ($blocked as $b) {
            $db->rememberPublicId('users', (int) $b['user_id'], (string) $b['public_id']);
        }
        $db->preloadPublicIds('users', array_map(intval(...), array_merge(
            array_column($hygiene['two_step'], 'user_id'),
            array_column($hygiene['unused_accounts'], 'user_id'),
            array_column($hygiene['unused_connections'], 'user_id'),
            array_column($hygiene['no_expiry'], 'user_id'),
            array_column($blocked, 'user_id'),
        )));
        $suspend = SecurityHygiene::autoSuspend($siteSettings);
        $userLink = static fn (array $a, string $text): array => ['text' => $text, 'url' => $app->url('admin.php?module=users&action=edit&id=' . $db->publicId('users', (int) $a['user_id']))];
        $accountLinks = static fn (array $accounts, string $suffix = ''): array => array_map(static fn (array $a): array => $userLink($a, SecurityHygiene::displayName($a) . $suffix), $accounts);
        $group = t('Accounts and access');
        $add($group, t('Two-step sign-in for administrators'), $hygiene['two_step'] === [] ? 'ok' : 'warning',
            $hygiene['two_step'] === [] ? t('all administrators have it') : t('%d administrator(s) sign in without two-step sign-in or a passkey – it is turned on under My account (avatar at the top right)', count($hygiene['two_step'])),
            $accountLinks($hygiene['two_step']));
        $unusedAccounts = $hygiene['unused_accounts'];
        $add($group, t('Unused accounts'), $unusedAccounts === [] ? 'ok' : 'warning', match (true) {
            $unusedAccounts === [] => t('every account has been used in the last %d days', SecurityHygiene::ACCOUNT_DAYS),
            in_array(SecurityHygiene::SUSPEND_ACCOUNTS, $suspend, true) => t('%d account(s) unused for %d days – the automatic suspension blocks them on its next daily run', count($unusedAccounts), SecurityHygiene::ACCOUNT_DAYS),
            default => t('%d account(s) unused for %d days – block them in Users, or switch on the automatic suspension in Settings → General', count($unusedAccounts), SecurityHygiene::ACCOUNT_DAYS),
        }, array_map(static fn (array $a): array => $userLink($a, SecurityHygiene::displayName($a) . ' (' . t('last activity %s', format_date((string) $a['last'])) . ')'), $unusedAccounts));
        $connectionLink = static fn (array $c): array => ['text' => $c['name'] . ' (' . $c['username'] . ')', 'url' => $app->url('admin.php?module=users&action=edit&id=' . $db->publicId('users', (int) $c['user_id']) . '#connections')];
        $unusedConnections = $hygiene['unused_connections'];
        $add($group, t('Unused Claude connections'), $unusedConnections === [] ? 'ok' : 'warning', match (true) {
            $unusedConnections === [] => t('every connection has been used in the last %d days', SecurityHygiene::CONNECTION_DAYS),
            in_array(SecurityHygiene::SUSPEND_CONNECTIONS, $suspend, true) => t('%d connection(s) unused for %d days – the automatic suspension revokes them on its next daily run', count($unusedConnections), SecurityHygiene::CONNECTION_DAYS),
            default => t('%d connection(s) unused for %d days – revoke them in the user’s account, or switch on the automatic suspension in Settings → General', count($unusedConnections), SecurityHygiene::CONNECTION_DAYS),
        }, array_map($connectionLink, $unusedConnections));
        $add($group, t('Connections without an expiry'), $hygiene['no_expiry'] === [] ? 'ok' : 'warning',
            $hygiene['no_expiry'] === [] ? t('every personal token has an expiry date') : t('%d personal token(s) never expire – a token works until it is revoked; revoke those that are not needed, or create them again with an expiry', count($hygiene['no_expiry'])),
            array_map($connectionLink, $hygiene['no_expiry']));
        $add($group, t('Blocked accounts'), $blocked === [] ? 'ok' : 'warning', $blocked === [] ? t('none') : t('%d – blocked by an administrator or by the automatic suspension; you can reactivate them in Users', count($blocked)),
            $accountLinks($blocked));
        $add($group, t('Automatic suspension'), 'ok', $suspend === [] ? t('off – unused accounts and connections are only reported (Settings → General)')
            : implode(', ', array_filter([in_array(SecurityHygiene::SUSPEND_ACCOUNTS, $suspend, true) ? t('accounts after %d days', SecurityHygiene::ACCOUNT_DAYS) : '', in_array(SecurityHygiene::SUSPEND_CONNECTIONS, $suspend, true) ? t('Claude connections after %d days', SecurityHygiene::CONNECTION_DAYS) : ''])));

        // #154: whether requests reach Claude – a warning when new requests wait and nothing picks them up, or when a
        // connection ends within ClaudeConnection::EXPIRY_DAYS
        $claude = ClaudeConnection::status($db, $siteSettings, true);
        $when = static fn (?string $moment): string => $moment !== null ? format_date($moment, true) : '–';
        $add($group, t('Claude connection'), ($claude['waiting'] > 0 && $claude['state'] !== 'off' && ClaudeConnection::blocked($claude)) || $claude['expiring'] ? 'warning' : 'ok', match (true) {
            $claude['state'] === 'off' => t('switched off (Features)'),
            $claude['state'] === 'none' => $claude['waiting'] > 0 ? t('%d request(s) wait, but Claude is not connected to the site', $claude['waiting']) : t('not connected'),
            $claude['pickup'] === 'stalled' && $claude['waiting'] > 0 => t('%d request(s) wait, but the scheduled run that picks them up has stopped (last missed or failed %s)', $claude['waiting'], $when($claude['stalled_since'])),
            default => ($claude['state'] === 'active' ? t('connected, last call %s', $when($claude['last_call']))
                : ($claude['last_call'] !== null ? t('connected, no call in the last %d days (last call %s)', ClaudeConnection::ACTIVE_DAYS, $when($claude['last_call'])) : t('connected, no call yet')))
                . '; ' . match ($claude['pickup']) {
                    'automatic' => t('requests are picked up by a scheduled run'),
                    'stalled' => t('the scheduled run that picks up requests has stopped'),
                    default => t('requests are picked up only when someone asks Claude'),
                },
        } . ($claude['expiring'] ? ' – ' . t('a connection ends %s, connect Claude again before then', $when($claude['expires'])) : ''),
            $claude['state'] !== 'off' ? [['text' => t('Claude connection'), 'url' => $app->url('admin.php?module=claude')]] : []);

        // --- operation
        $counts = ['errors' => 0, 'deprecations' => 0];
        if (Owners::isFirst($app->db())) { // the log and the backups are the install's: a further owner does not read them
            $counts = ErrorReport::counts(time() - 86400);
        }
        $errorCount = $counts['errors'];
        $add(t('Operation'), t('Errors in the last 24 hours'), $errorCount === 0 ? 'ok' : 'warning', ($errorCount === 0 ? t('none') : t('%d - details in storage/log/errors.log', $errorCount))
            . ($counts['deprecations'] > 0 ? '; ' . t('%d PHP deprecation notice(s) – the site keeps working; an update of Talea removes them', $counts['deprecations']) : '')); // a deprecation never changes the state
        // error tracking (Core\ErrorReport): set by the operator with TALEA_ERROR_DSN; a failed send since the last good one warns
        $tracking = ErrorReport::status();
        $add(t('Operation'), t('Error tracking'), !$tracking['enabled'] || $tracking['failed_at'] === 0 ? 'ok' : 'warning', !$tracking['enabled']
            ? t('off - set TALEA_ERROR_DSN to send errors to Sentry or GlitchTip')
            : t('to %s (%s)', $tracking['host'], $tracking['environment'])
                . ($tracking['sent_at'] > 0 ? ', ' . t('last report %s', $when(date('Y-m-d H:i:s', $tracking['sent_at']))) : '')
                . ($tracking['failed_at'] > 0 ? ', ' . t('the last report failed: %s', $tracking['error']) : '')
                . ($tracking['outbox'] > 0 ? ', ' . t('%d waiting to be sent', $tracking['outbox']) : '')
                . ($tracking['browser'] ? ', ' . t('browser errors of the public site too') : ''));
        if (Owners::isFirst($app->db())) {
            $last = Backup::listAll()[0]['time'] ?? 0;
            $age = $last > 0 ? days_ago($last) : null;
            $add(t('Operation'), t('Database backup'), $age !== null && $age <= 8 ? 'ok' : 'warning', $age === null ? t('none yet - create one on the Backups tab') : (match ($age) { 0 => t('today'), 1 => t('yesterday'), default => t('%d days ago', $age) }) . ', ' . ($siteSettings->bool('auto_backups') ? t('automatic backups on') : t('automatic backups off')));
        }
        $add(t('Operation'), t('Search engine indexing'), $siteSettings->bool('indexing') ? 'ok' : 'warning', $siteSettings->bool('indexing') ? t('allowed') : t('disabled on the SEO and GEO tab - the site will not appear in search results'));
        $add(t('Operation'), t('Media size'), 'ok', self::size(MediaFolder::bytes(MediaFolder::dir())));
        $remote = explode('|', RemoteBackup::cleanStatus($app->settings(), $app->settings()->get('remote_backup_status')), 2);
        if ($app->settings()->get('remote_backup') !== 'off') {
            $copy = RemoteBackup::mediaProblem($app->settings(), $details); // a failed media copy or files left out of it
            $add(t('Operation'), t('Off-site backups'), ($remote[1] ?? '') === 'ok' && $copy === null ? 'ok' : 'warning', (($remote[1] ?? '') === 'ok' ? t('last copy uploaded %s', $remote[0]) : (($remote[1] ?? '') !== '' ? t('last attempt %s failed: %s', $remote[0], $remote[1]) : t('no copy has been made yet')))
                . ($copy === null ? '' : '; ' . $copy . ' – ' . t('see Settings → Backups')));
        } else {
            $add(t('Operation'), t('Off-site backups'), 'warning', t('off – backups are stored only on the same server as the site (Settings → Backups)'));
        }
        $smtp = $app->settings()->get('mail_mode') === 'smtp' && $app->settings()->get('smtp_host') !== '';
        // background tasks (scheduled news items, mail queue, push, newsletter) are run by site visits or cron
        $lastRun = $siteSettings->int('notification_check');
        $before = $lastRun > 0 ? (int) floor((time() - $lastRun) / 60) : null;
        $add(t('Operation'), t('Background tasks'), $before !== null && $before <= 30 ? 'ok' : 'warning', $before === null
            ? t('have not run yet – the first visit to the site will start them')
            : ($before <= 30 ? t('last run %d min ago', $before) : ($before < 120 ? t('last run %d min ago', $before) : t('last run %d h ago', (int) round($before / 60)))
                . ' – ' . t('on a low-traffic site set up cron; you will find the address further down this page')));
        // themeless since 1.6: a custom PHP layout left in layout/ is no longer used
        $leftover = array_map('basename', array_map('dirname', glob(TALEA_ROOT . '/layout/*/base.php') ?: []));
        if ($leftover !== []) {
            $add(t('Operation'), t('Custom layout'), 'warning', t('%s in the layout/ folder is no longer used – since 1.6 the look comes only from Site appearance and the builder. Move what you need into shared classes and site parts, then delete the folder.', implode(', ', $leftover)));
        }
        // 3.3.3 (N63): content imported before 3.3.2 was checked again with today's sanitizers
        $recheck = ImportRecheck::state($siteSettings);
        if ($recheck !== null) {
            $add(t('Operation'), t('Imported content'), $recheck['done'] ? 'ok' : 'warning', ($recheck['done']
                ? t('checked again with the sanitizers of 3.3.3: %d records, %d changed', $recheck['checked'], $recheck['changed'])
                : t('being checked again with the sanitizers of 3.3.3 by the background tasks: %d records so far, %d changed', $recheck['checked'], $recheck['changed']))
                . ($recheck['changed'] > 0 ? ' – ' . t('only risky markup was removed; the version before is in the history of each news item, page or collection item') : ''));
        }
        // the site search: what is not in the stored search text yet is not found; the job "search_index" fills it in
        $unindexed = Search::pending($db);
        $add(t('Operation'), t('Site search index'), array_sum($unindexed) === 0 ? 'ok' : 'warning', array_sum($unindexed) === 0 ? t('every page, collection item and news item is in the search')
            : t('%d page(s), %d collection item(s) and %d news item(s) are not in the search yet – the background tasks fill them in', $unindexed['pages'], $unindexed['items'], $unindexed['news']));
        $given = (int) $db->value('SELECT COUNT(*) FROM {webhook_deliveries} WHERE delivered IS NULL AND next_attempt IS NULL AND created > NOW() - INTERVAL 7 DAY');
        if ($given > 0 || $siteSettings->get('webhook_url') !== '' || $siteSettings->get('webhook_enquiries') !== '') {
            $add(t('Operation'), t('Webhooks'), $given === 0 ? 'ok' : 'warning', $given === 0 ? t('all calls of the last 7 days delivered') : t('%d call(s) of the last 7 days not delivered – see Settings → Webhooks', $given));
        }
        if ($siteSettings->bool('indexnow')) {
            [$level, $line] = IndexNow::summary($app);
            $add(t('Operation'), t('Instant indexing'), $level, $line);
        }
        $cron = $siteSettings->int('tasks_last_run');
        $cronMinutes = $cron > 0 ? (int) floor((time() - $cron) / 60) : null;
        $add(t('Operation'), t('Cron'), $cronMinutes !== null && $cronMinutes <= Mailing::CRON_MINUTES ? 'ok' : 'warning', match (true) {
            $cronMinutes === null => t('not set up – scheduled work waits for visits, and newsletters cannot be sent; you will find the address further down this page'),
            $cronMinutes <= Mailing::CRON_MINUTES => t('last run %d min ago', $cronMinutes),
            default => t('last run %s – newsletters are not being sent until cron runs again', format_date((new \DateTimeImmutable())->setTimestamp($cron), true)),
        });
        // 2.8: background jobs (Core\Scheduler) and the problems of the last week (Core\Events)
        $failing = array_filter(Scheduler::overview($db, $app->settings()), fn (array $j): bool => $j['failures'] > 0);
        $add(t('Operation'), t('Background jobs'), $failing === [] ? 'ok' : (max(array_column($failing, 'failures')) >= Scheduler::FAILURES_TO_ALERT ? 'error' : 'warning'),
            $failing === [] ? t('every job worked the last time it ran') : implode('; ', array_map(fn (array $j): string => t('%s failed %d× in a row: %s', t($j['label']), $j['failures'], $j['last_error']), $failing)));
        // data_cleanup is the last run that completed with every step working; a run that failed is reported by the row above (failures of the job cleanup) and tried again after an hour
        $cleanup = $siteSettings->int('data_cleanup');
        $state = self::cleanupState($cleanup, time());
        $add(t('Operation'), t('Personal data clean-up'), $state === 'stale' ? 'warning' : 'ok', match ($state) {
            'new' => t('has not run yet – the background jobs start it'),
            'stale' => t('last run %s – enquiries and other personal data past their retention are not being deleted; check the background jobs and cron below', format_date(date('Y-m-d H:i:s', $cleanup), true)),
            default => t('last run %s', format_date(date('Y-m-d H:i:s', $cleanup), true)),
        });
        $problems = Events::problems($db, 168);
        if ($problems !== []) {
            $add(t('Operation'), t('Problems in the last 7 days'), 'warning', implode(', ', array_map(fn (string $type, int $n): string => $type . ' ×' . $n, array_keys($problems), $problems)));
        }
        $transport = $smtp ? t('via SMTP server %s', $app->settings()->get('smtp_host')) : (function_exists('mail') ? t('using the server\'s mail() function – SMTP is more reliable (Settings → Mail)') : t('the mail() function is disabled – set up SMTP (Settings → Mail)'));
        // set up is not delivered: what the queue gave up on in the last week
        $unsent = Mail::failedSince($db, date('Y-m-d H:i:s', time() - 7 * 86400));
        $answer = $details && $unsent['error'] !== '' ? RemoteBackup::failureText($unsent['error'], $app->settings()->get('smtp_password'), $app->settings()->get('smtp_user')) : '';
        $partial = Mail::partialSince($db, date('Y-m-d H:i:s', time() - 7 * 86400));
        $waiting = Mail::waiting($db); // failed twice, still retried: the queue only gives up after hours
        $waitingAnswer = $details && $waiting['error'] !== '' ? RemoteBackup::failureText($waiting['error'], $app->settings()->get('smtp_password'), $app->settings()->get('smtp_user')) : '';
        $problems = array_filter([
            match (true) {
                $unsent['count'] === 0 => '',
                $answer !== '' => t('%d message(s) of the last 7 days could not be sent, see Settings → Mail – last answer: %s', $unsent['count'], $answer),
                default => t('%d message(s) of the last 7 days could not be sent, see Settings → Mail', $unsent['count']),
            },
            $partial === 0 ? '' : t('%d message(s) of the last 7 days did not reach every recipient, see Settings → Mail', $partial),
            match (true) {
                $waiting['count'] === 0 => '',
                $waitingAnswer !== '' => t('%d message(s) failed to send and are still waiting to be retried, see Settings → Mail – last answer: %s', $waiting['count'], $waitingAnswer),
                default => t('%d message(s) failed to send and are still waiting to be retried, see Settings → Mail', $waiting['count']),
            },
        ]);
        $add(t('Operation'), t('Mail delivery'), ($smtp || function_exists('mail')) && $problems === [] ? 'ok' : 'warning', implode(' – ', [...$problems, $transport]));

        // --- rows of switched-on add-ons (API 2, Extension\Api::healthRows), e.g. the domain watch
        return [...$k, ...\Talea\Extension\Registry::healthRows($app)];
    }

    /**
     * Do the time_zone setting, PHP and the database session count time the same way? PHP writes dates on the site's clock and SQL
     * compares them with NOW(); when they disagree, scheduled publishing and time limits shift. Pure for the tests: the setting,
     * PHP's zone, and the UTC offsets of PHP and of the database session in minutes.
     *
     * @return array{0: string, 1: string} [ok | warning, what the administrator reads]
     */
    public static function clock(string $setting, string $phpZone, int $phpMinutes, int $dbMinutes): array
    {
        $offset = fn (int $minutes): string => sprintf('UTC%s%02d:%02d', $minutes < 0 ? '-' : '+', intdiv(abs($minutes), 60), abs($minutes) % 60);
        if ($setting !== '' && $setting !== $phpZone) {
            return ['warning', t('The time zone setting is %s, but PHP runs in %s – this server does not know the zone, so dates are written and shown on the %s clock. Choose the zone again in Settings → General.', $setting, $phpZone, $phpZone)];
        }
        if ($dbMinutes !== $phpMinutes) {
            return ['warning', t('PHP writes dates in %s (%s), but the database compares them in %s – scheduled publishing and time limits are off by %d minutes. Ask the hosting whether the database connection keeps its session time zone.',
                $phpZone, $offset($phpMinutes), $offset($dbMinutes), abs($phpMinutes - $dbMinutes))];
        }

        return ['ok', t('%s (%s) – PHP and the database count time the same way', $phpZone, $offset($phpMinutes))];
    }

    /**
     * The checks as groups, the ones with a problem first (an error before a warning, those that are fine last); a group keeps the
     * place of its first check among the groups of the same state, and its checks keep their order.
     *
     * @param list<array<string, mixed>> $checks
     * @return list<array{group: string, status: string, checks: list<array<string, mixed>>}>
     */
    public static function grouped(array $checks): array
    {
        $groups = [];
        foreach ($checks as $check) {
            $name = (string) $check['group'];
            $groups[$name] ??= ['group' => $name, 'status' => 'ok', 'checks' => []];
            $groups[$name]['checks'][] = $check;
            $groups[$name]['status'] = self::summary($groups[$name]['checks']);
        }
        $rank = ['error' => 2, 'warning' => 1, 'ok' => 0];
        $groups = array_values($groups);
        usort($groups, fn (array $a, array $b): int => $rank[$b['status']] <=> $rank[$a['status']]); // usort is stable

        return $groups;
    }

    /** Days without a run of the personal-data clean-up after which System status warns. */
    public const int CLEANUP_DAYS = 2;

    /** 'new' = never run (a fresh install), 'stale' = not for more than CLEANUP_DAYS days, else 'ok'. */
    public static function cleanupState(int $lastRun, int $now): string
    {
        return match (true) {
            $lastRun === 0 => 'new',
            $now - $lastRun > self::CLEANUP_DAYS * 86400 => 'stale',
            default => 'ok',
        };
    }

    /** Summary for monitoring: the worst status found. */
    public static function summary(array $checks): string
    {
        $statuses = array_column($checks, 'status');

        return in_array('error', $statuses, true) ? 'error' : (in_array('warning', $statuses, true) ? 'warning' : 'ok');
    }

    private static function size(int $byteCount): string
    {
        foreach (['B', 'kB', 'MB', 'GB', 'TB'] as $unit) {
            if ($byteCount < 1024 || $unit === 'TB') {
                return format_number($byteCount, $unit === 'B' ? 0 : 1) . ' ' . $unit;
            }
            $byteCount /= 1024;
        }

        return '';
    }

    private static function bytes(string $ini): int
    {
        $number = (int) $ini;

        return match (strtoupper(substr(trim($ini), -1))) {
            'G' => $number * 1024 ** 3, 'M' => $number * 1024 ** 2, 'K' => $number * 1024, default => $number,
        };
    }
}
