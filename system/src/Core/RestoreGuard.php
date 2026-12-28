<?php

declare(strict_types=1);

namespace Talea\Core;

use PDO;
use Talea\Core\Dialect\Dialect;
use Talea\Admin\SensitiveSettings;

/**
 * What a restore of an older backup must not undo (#360). A restore plays the whole file back; Backup::apply asks this class to take a
 * picture of what protects the site and its people TODAY before it replaces the tables, and to put it back right after the file was played
 * (inside the same transaction where the engine has one), then to erase again whoever was erased since.
 *
 * Kept as today:
 *  - the accounts: the rows of users win over the backup's (role, e-mail, password, two-factor secret, session epoch …); an account that
 *    was removed since the backup comes back BLOCKED and without sections; accounts made since stay. Their passkeys, sections, remembered
 *    sign-ins, devices, site access, custom roles, Claude tokens and OAuth clients and codes are today's rows (ACCOUNT_ROWS).
 *  - the settings of SETTINGS: the signing key and the key of the fingerprints, the keys and targets of outside services, the webhook,
 *    the backup targets and the sign-in rules. A service that was disconnected stays disconnected.
 *  - the connections of services, the sign-ins and one-time links of members (SITE_ROWS).
 *  - the queues: mail, webhooks, deliveries to services and the sync to the mailing service are today's rows (SITE_ROWS), and a newsletter
 *    that went out (status sending or sent) keeps its status, counters and its list of recipients served.
 *  - news items keep the moment they were announced (a published item is not announced again), and the members of today are the members after
 *    the restore (a member removed since does not come back to ask for a sign-in link).
 * Which installation a file is of is told by Core\InstallIdentity, not by whose accounts are in it. A backup of ANOTHER installation (the old
 * site's file on a fresh installation: disaster recovery) brings its own accounts and settings as it always did; the queues are kept in
 * every case. A site that was dropped since the backup comes back with its file's rows, but without any queue and without a newsletter
 * that could start (quiet()). A newsletter that went out (Core\NewsletterStarts) is a draft again when a file brings it back as scheduled.
 *
 * Erased again: Core\Suppression holds one-way fingerprints of addresses that were erased on request or unsubscribed. After a restore every
 * stored address is fingerprinted and matched; a person who was erased is erased again (what was stored before the erasure only), one who
 * unsubscribed leaves the list again.
 */
final class RestoreGuard
{
    /** Owner tables of the accounts whose rows are today's after a restore (the users table is merged, see mergeUsers). */
    public const array ACCOUNT_ROWS = ['user_passkeys', 'user_permissions', 'user_remember_tokens', 'user_devices', 'user_sites', 'role', 'api_tokens', 'oauth_clients', 'oauth_codes'];

    /** Tables of every site whose rows are today's after a restore: connections, member sign-ins, the queues. */
    public const array SITE_ROWS = ['connectors', 'member_sessions', 'member_tokens', 'mail', 'webhook_deliveries', 'connector_queue', 'subscription_queue'];

    /** A kept row is dropped when its parent is gone after the restore: table => [column, parent table, parent column]. */
    private const array PARENTS = [
        'user_sites' => ['site_id', 'sites', 'site_id'],
        'member_sessions' => ['member_id', 'members', 'member_id'],
        'member_tokens' => ['member_id', 'members', 'member_id'],
    ];

    /** Rows of restored tables that name a kept row which may be gone: table => [column, parent table, parent column]. */
    private const array ORPHANS = ['mcp_uploads' => ['api_token_id', 'api_tokens', 'token_id']];

    /** Rows that wait to go out: a site brought back from a file has none of these. */
    private const array QUEUES = ['mail', 'webhook_deliveries', 'connector_queue', 'subscription_queue', 'newsletter_queue', 'member_sessions', 'member_tokens'];

    /**
     * The settings that stay as they are today: secrets and keys, where data and mail go, where backups go and the sign-in rules.
     * `tests/Unit/RestoreGuardTest.php` guards the list against the sealed and the watched settings.
     */
    public const array SETTINGS = [
        ...SensitiveSettings::CONNECTIONS, ...SensitiveSettings::WEBHOOKS, ...SensitiveSettings::BACKUPS,
        'secret_key', 'suppression_key', 'site_key_secret', 'webhook_secret', 'tasks_token', 'health_token', 'screen_secret', 'indexnow_key', 'fleet_console_key', 'newsletter_previous',
        'install_id', 'require_2fa', 'passkey_only', 'auto_suspend', 'remote_backup_status', 'indexnow_state', 'google_hours_hash', 'fleet_backoff', 'remote_media_status', 'media_sync_check',
    ];

    /**
     * Today's state, taken before the tables are replaced.
     *
     * @param list<Db> $sites every site the restore touches, each on its own tables
     * @param bool $accounts the file holds the accounts too (an install's restore); a further owner's file does not
     * @param bool $sameInstall the file is a backup of this installation (Core\InstallIdentity); false = the old site's file on a fresh installation
     * @return array<string, mixed>
     */
    public static function capture(array $sites, bool $accounts, bool $sameInstall = true): array
    {
        $snapshot = ['tables' => [], 'users' => [], 'settings' => [], 'newsletters' => [], 'news' => [], 'members' => [], 'accounts' => $accounts, 'same' => $sameInstall];
        $seen = [];
        $in = implode(', ', array_fill(0, count(self::SETTINGS), '?'));
        foreach ($sites as $site) {
            foreach ([...($accounts ? self::ACCOUNT_ROWS : []), ...self::SITE_ROWS] as $name) {
                $real = $site->table($name);
                if (!isset($seen[$real]) && $site->tableExists($name)) {
                    $seen[$real] = true;
                    $snapshot['tables'][] = [$site, $name, $site->all('SELECT * FROM {' . $name . '}')];
                }
            }
            if ($accounts && !isset($seen[$site->table('users')]) && $site->tableExists('users')) {
                $seen[$site->table('users')] = true;
                $snapshot['users'][$site->ownerPrefix] = [$site, $site->all('SELECT * FROM {users}')];
            }
            if ($site->tableExists('settings')) {
                $snapshot['settings'][] = [$site, $site->pairs('SELECT name, value FROM {settings} WHERE name IN (' . $in . ')', self::SETTINGS)];
            }
            if ($site->tableExists('newsletters') && $site->tableExists('newsletter_queue')) {
                $done = $site->all("SELECT * FROM {newsletters} WHERE status IN ('sending', 'paused', 'sent')");
                foreach ($done as $newsletter) {
                    NewsletterStarts::record($site, (string) $newsletter['public_id']); // also those that started before the record existed
                }
                $ids = array_map('intval', array_column($done, 'id'));
                $queue = $ids === [] ? [] : $site->all('SELECT * FROM {newsletter_queue} WHERE newsletter_id IN (' . implode(',', $ids) . ')');
                $snapshot['newsletters'][] = [$site, $done, $queue];
            }
            if ($site->tableExists('news')) {
                $snapshot['news'][] = [$site, $site->pairs('SELECT public_id, announced_at FROM {news} WHERE announced_at IS NOT NULL')];
            }
            if ($site->tableExists('members')) {
                $snapshot['members'][] = [$site, array_map('strval', array_column($site->all('SELECT public_id FROM {members}'), 'public_id'))];
            }
        }

        return $snapshot;
    }

    /**
     * Puts today's state back over the restored tables. Called after the file was played, before the transaction ends.
     *
     * @param array<string, mixed> $snapshot from capture()
     * @return array{tables: array<string, array<string, true>>, kept: list<string>, blocked: int, held: int, accounts_kept: bool}
     */
    public static function apply(array $snapshot, Dialect $dialect, PDO $pdo): array
    {
        foreach ($dialect->foreignKeysOff()[0] as $sql) {
            $pdo->exec($sql); // MySQL: the file's last statement switched the checks on again
        }
        $touched = [];
        $kept = [];
        $shutOut = 0;
        $same = []; // owner prefix => today's accounts are kept (the file is of this installation and the owner has accounts)
        foreach ($snapshot['users'] as $owner => [$site, $rows]) {
            [$same[$owner], $n] = self::mergeUsers($site, $rows, (bool) ($snapshot['same'] ?? true));
            $shutOut += $n;
            if ($same[$owner]) {
                $touched[$site->ownerPrefix]['users'] = true;
                $kept[] = 'accounts';
            }
        }
        foreach ($snapshot['members'] as [$site, $ids]) {
            self::keepMembers($site, $ids); // before the sign-ins are put back: they follow the members that are left
        }
        foreach ($snapshot['tables'] as [$site, $name, $rows]) {
            if (in_array($name, self::ACCOUNT_ROWS, true) && !($same[$site->ownerPrefix] ?? false)) {
                continue; // another installation's accounts come with their tokens and passkeys
            }
            if ($site->tableExists($name)) {
                self::replace($site, $name, $rows);
                $touched[$site->tablePrefix($name)][$name] = true;
                $kept[] = $name;
            }
        }
        foreach ($snapshot['settings'] as [$site, $values]) {
            if (!$site->tableExists('settings')) {
                continue; // a site that the file does not have
            }
            if ($snapshot['accounts'] && !($same[$site->ownerPrefix] ?? false)) {
                continue;
            }
            foreach (self::SETTINGS as $key) {
                if (array_key_exists($key, $values)) {
                    $site->upsert('settings', ['name' => $key, 'value' => (string) $values[$key]], ['name']);
                } else {
                    $site->run('DELETE FROM {settings} WHERE name = ?', [$key]);
                }
            }
            $kept[] = 'settings';
        }
        $held = 0;
        foreach ($snapshot['newsletters'] as [$site, $done, $queue]) {
            self::keepNewsletters($site, $done, $queue, $touched);
            $held += self::draftStarted($site, array_map('strval', array_column($done, 'public_id')));
        }
        foreach ($snapshot['news'] as [$site, $announced]) {
            foreach ($announced as $publicId => $at) {
                $site->run('UPDATE {news} SET announced_at = ? WHERE public_id = ?', [$at, $publicId]); // announced once is announced
            }
        }
        foreach ($snapshot['tables'] as [$site]) {
            if ($site->tableExists('handoff_tokens') && $site->prefix === $site->ownerPrefix) {
                $site->run('DELETE FROM {handoff_tokens}'); // pending handoff tokens from a backup file never survive a restore
            }
            foreach (self::ORPHANS as $child => [$column, $parent, $key]) {
                if ($site->tableExists($child) && $site->tableExists($parent)) {
                    $site->run('DELETE FROM {' . $child . '} WHERE ' . $column . ' NOT IN (SELECT ' . $key . ' FROM {' . $parent . '})');
                }
            }
        }

        return ['tables' => $touched, 'kept' => array_values(array_unique($kept)), 'blocked' => $shutOut, 'held' => $held, 'accounts_kept' => in_array(true, $same, true)];
    }

    /**
     * Today's accounts over the restored users table. Returns [today's accounts are kept, accounts blocked]: they are when the file is of this
     * installation ($sameInstall, Core\InstallIdentity) – whoever is in the file – and the owner has accounts. A user of today is
     * updated where the restored table has the same row, replaced where it has a clashing one and added where it has none; a restored
     * account that is not among today's is blocked. Only the columns the restored table has are written (an older file lacks newer ones).
     *
     * @param list<array<string, mixed>> $today
     * @return array{0: bool, 1: int}
     */
    private static function mergeUsers(Db $site, array $today, bool $sameInstall): array
    {
        $ids = array_values(array_filter(array_map('strval', array_column($today, 'public_id'))));
        if ($ids === [] || !$sameInstall) {
            return [false, 0]; // an installation without accounts, or the old site's file on a fresh one: the file's accounts are the way in
        }
        $in = implode(', ', array_fill(0, count($ids), '?'));
        $columns = array_flip($site->columns('users'));
        $booleans = self::booleans($site, 'users');
        foreach ($today as $row) {
            $row = self::typed(array_intersect_key($row, $columns), $booleans);
            $match = $site->all('SELECT user_id, public_id FROM {users} WHERE user_id = ? OR public_id = ? OR username = ?', [$row['user_id'], $row['public_id'], $row['username']]);
            if (count($match) === 1 && (int) $match[0]['user_id'] === (int) $row['user_id'] && (string) $match[0]['public_id'] === (string) $row['public_id']) {
                $set = array_diff_key($row, ['user_id' => 1]);
                $site->run('UPDATE {users} SET ' . implode(', ', array_map(fn (string $c): string => $site->dialect()->quote($c) . ' = ?', array_keys($set))) . ' WHERE user_id = ?', [...array_values($set), $row['user_id']]);
                continue;
            }
            if ($match !== []) {
                $site->run('DELETE FROM {users} WHERE user_id = ? OR public_id = ? OR username = ?', [$row['user_id'], $row['public_id'], $row['username']]);
            }
            self::put($site, 'users', [$row]);
        }

        return [true, $site->run('UPDATE {users} SET blocked = TRUE, reset_token_hash = ? WHERE public_id NOT IN (' . $in . ') AND blocked = FALSE', ['', ...$ids])->rowCount()];
    }

    /**
     * The rows of today instead of the restored ones.
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function replace(Db $site, string $name, array $rows): void
    {
        $site->run('DELETE FROM {' . $name . '}');
        if (isset(self::PARENTS[$name])) {
            [$column, $parent, $key] = self::PARENTS[$name];
            $alive = array_fill_keys(array_map('strval', array_column($site->all('SELECT ' . $key . ' FROM {' . $parent . '}'), $key)), true);
            $rows = array_values(array_filter($rows, fn (array $r): bool => isset($alive[(string) $r[$column]])));
        }
        $columns = array_flip($site->columns($name));
        $booleans = self::booleans($site, $name);
        self::put($site, $name, array_map(fn (array $r): array => self::typed(array_intersect_key($r, $columns), $booleans), $rows));
    }

    /**
     * A newsletter that went out keeps its progress: the status and counters of today and the recipients already served. A newsletter
     * that was made after the backup is not in the file and stays gone.
     *
     * @param list<array<string, mixed>> $done today's newsletters with status sending or sent
     * @param list<array<string, mixed>> $queue their queue rows
     * @param array<string, array<string, true>> $touched
     */
    private static function keepNewsletters(Db $site, array $done, array $queue, array &$touched): void
    {
        if ($done === [] || !$site->tableExists('newsletters')) {
            return;
        }
        $columns = array_flip($site->columns('newsletters'));
        $subscribers = array_fill_keys(array_map('strval', array_column($site->all('SELECT subscriber_id FROM {subscribers}'), 'subscriber_id')), true);
        foreach ($done as $today) {
            $restored = $site->one('SELECT id FROM {newsletters} WHERE public_id = ?', [(string) $today['public_id']]);
            if ($restored === null) {
                continue;
            }
            $set = array_intersect_key($today, $columns, array_flip(['status', 'scheduled_at', 'recipients', 'sent_count', 'failed_count', 'started_at', 'finished_at', 'html', 'text']));
            $site->run('UPDATE {newsletters} SET ' . implode(', ', array_map(fn (string $c): string => $site->dialect()->quote($c) . ' = ?', array_keys($set))) . ' WHERE id = ?', [...array_values($set), (int) $restored['id']]);
            $site->run('DELETE FROM {newsletter_queue} WHERE newsletter_id = ?', [(int) $restored['id']]);
            $site->syncSequences('newsletter_queue'); // the rows below take the next numbers
            $rows = [];
            foreach ($queue as $q) {
                if ((int) $q['newsletter_id'] === (int) $today['id'] && isset($subscribers[(string) $q['subscriber_id']])) {
                    unset($q['id']);
                    $rows[] = ['newsletter_id' => (int) $restored['id']] + $q;
                }
            }
            self::put($site, 'newsletter_queue', $rows);
            $touched[$site->tablePrefix('newsletters')]['newsletter_queue'] = true;
        }
    }

    /**
     * The members of today are the members after the restore: one that was removed since the backup does not come back (it could ask for a
     * sign-in link and read the pages of its groups), with its sign-in links, sessions and group memberships.
     *
     * @param list<string> $today public ids of today's members
     */
    private static function keepMembers(Db $site, array $today): void
    {
        if (!$site->tableExists('members')) {
            return;
        }
        $alive = array_fill_keys($today, true);
        $gone = [];
        foreach ($site->all('SELECT member_id, public_id FROM {members}') as $member) {
            if (!isset($alive[(string) $member['public_id']])) {
                $gone[] = (int) $member['member_id'];
            }
        }
        foreach (array_chunk($gone, 500) as $ids) {
            $in = implode(',', $ids);
            foreach (['member_group_links', 'member_tokens', 'member_sessions'] as $child) {
                if ($site->tableExists($child)) {
                    $site->run('DELETE FROM {' . $child . '} WHERE member_id IN (' . $in . ')');
                }
            }
            $site->run('DELETE FROM {members} WHERE member_id IN (' . $in . ')');
        }
    }

    /**
     * A newsletter that went out (Core\NewsletterStarts) and that the file brings back as scheduled, sending or paused is a draft again with
     * nobody in its queue: the restore must not mail the list a second time, also when the newsletter was deleted after it went out.
     *
     * @param list<string> $keep public ids of the newsletters of today that keep their state (keepNewsletters)
     * @return int newsletters put back to draft
     */
    private static function draftStarted(Db $site, array $keep): int
    {
        $started = NewsletterStarts::all($site);
        if ($started === [] || !$site->tableExists('newsletters')) {
            return 0;
        }
        $ids = [];
        foreach ($site->all("SELECT id, public_id FROM {newsletters} WHERE status IN ('scheduled', 'sending', 'paused')") as $newsletter) {
            if (isset($started[(string) $newsletter['public_id']]) && !in_array((string) $newsletter['public_id'], $keep, true)) {
                $ids[] = (int) $newsletter['id'];
            }
        }

        return self::draft($site, $ids);
    }

    /** @param list<int> $ids newsletters (row numbers) @return int how many */
    private static function draft(Db $site, array $ids): int
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            $site->run("UPDATE {newsletters} SET status = 'draft', scheduled_at = NULL WHERE id IN (" . $in . ')');
            $site->run('DELETE FROM {newsletter_queue} WHERE newsletter_id IN (' . $in . ')');
        }

        return count($ids);
    }

    /**
     * A site that was dropped since the backup comes back from the file: nothing of today is there to keep, so everything that waits to go
     * out is emptied – mail, webhooks, deliveries to services, the sync to the mailing service, members' sign-in links and sessions – and no
     * newsletter is left that could start (scheduled, sending and paused ones are drafts).
     *
     * @return int newsletters put back to draft
     */
    public static function quiet(Db $site): int
    {
        foreach (self::QUEUES as $table) {
            if ($site->tableExists($table)) {
                $site->run('DELETE FROM {' . $table . '}');
            }
        }
        if (!$site->tableExists('newsletters')) {
            return 0;
        }

        return self::draft($site, array_map('intval', array_column($site->all("SELECT id FROM {newsletters} WHERE status IN ('scheduled', 'sending', 'paused')"), 'id')));
    }

    /**
     * After a restore failed half way on an engine that has no transaction to roll back (MySQL): the accounts of the file must not stay able
     * to sign in with the old passwords, so everyone who is not among today's is blocked. Best effort, never throws; where the failure was
     * rolled back this finds nothing to do.
     *
     * @param array<string, mixed> $snapshot from capture()
     */
    public static function lockDown(array $snapshot): void
    {
        if (!($snapshot['same'] ?? true)) {
            return; // the old site's file on a fresh installation: its accounts are the ones meant to sign in
        }
        foreach ($snapshot['users'] as [$site, $rows]) {
            try {
                $ids = array_values(array_filter(array_map('strval', array_column($rows, 'public_id'))));
                if ($ids !== []) {
                    $site->run('UPDATE {users} SET blocked = TRUE WHERE public_id NOT IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')', $ids);
                }
            } catch (\Throwable) {
                // the table may be gone or half written; the revert from the safety backup is the next step
            }
        }
    }

    /**
     * Inserts rows in groups; the columns of the first row decide (every row of a table has the same).
     *
     * @param list<array<string, mixed>> $rows
     */
    private static function put(Db $site, string $name, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $columns = array_keys($rows[0]);
        $quoted = implode(', ', array_map($site->dialect()->quote(...), $columns));
        $one = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, max(1, intdiv(2000, count($columns)))) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $params[] = $row[$column] ?? null;
                }
            }
            $site->run('INSERT INTO {' . $name . '} (' . $quoted . ') VALUES ' . implode(', ', array_fill(0, count($chunk), $one)), $params);
        }
    }

    /** @return array<string, true> boolean columns of a table (PostgreSQL only; MySQL and SQLite hold 0 and 1) */
    private static function booleans(Db $site, string $name): array
    {
        return array_fill_keys($site->dialect()->dumpBooleanColumns($site->pdo(), $site->table($name)), true);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, true> $booleans
     * @return array<string, mixed>
     */
    private static function typed(array $row, array $booleans): array
    {
        foreach ($booleans as $column => $_) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (bool) $row[$column];
            }
        }

        return $row;
    }

    /**
     * After a restore: people who were erased stay erased, people who unsubscribed stay off the list. Every stored address is
     * fingerprinted and looked up in Core\Suppression; only what was stored before the erasure (or the unsubscription) is removed.
     * Nothing is sent and no waiting list moves up: the restored file is a past state, the people are told nothing new.
     *
     * @param list<Db> $sites the sites of the restore, each on its own tables
     * @return array{erased: int, unsubscribed: int} people
     */
    public static function forgetPeople(array $sites): array
    {
        $erased = $unsubscribed = 0;
        foreach ($sites as $site) {
            if (!$site->tableExists('suppressions')) {
                continue;
            }
            $gone = Suppression::listed($site, Suppression::ERASED);
            $left = Suppression::listed($site, Suppression::UNSUBSCRIBED);
            if ($gone === [] && $left === []) {
                continue;
            }
            $fingerprint = Suppression::fingerprinter($site);
            $handled = [];
            foreach (self::addresses($site) as $address) {
                $print = $fingerprint($address);
                if ($print === null || isset($handled[$print])) {
                    continue;
                }
                $handled[$print] = true;
                if (isset($gone[$print]) && PersonalData::eraseAgain($site, (string) PersonalData::normalise($address), $gone[$print]) > 0) {
                    $erased++;
                } elseif (isset($left[$print]) && PersonalData::unsubscribeAgain($site, (string) PersonalData::normalise($address), $left[$print]) > 0) {
                    $unsubscribed++;
                }
            }
            if ($erased + $unsubscribed > 0) {
                Events::record($site, 'personal_data.erased_again', 'info', t('A restore brought back data of people who were erased or had unsubscribed; it was removed again.'), ['erased' => $erased, 'unsubscribed' => $unsubscribed]);
            }
        }

        return ['erased' => $erased, 'unsubscribed' => $unsubscribed];
    }

    /**
     * Every e-mail address the site stores about people, one at a time: the columns that hold one and the values of the fields of enquiries.
     *
     * @return \Generator<int, string>
     */
    private static function addresses(Db $site): iterable
    {
        foreach ([['enquiries', 'email'], ['subscribers', 'email'], ['form_links', 'email'], ['bookings', 'email'], ['reservations', 'email'], ['members', 'email']] as [$table, $column]) {
            if ($site->tableExists($table)) {
                foreach ($site->run('SELECT DISTINCT ' . $column . ' FROM {' . $table . '}')->fetchAll(PDO::FETCH_COLUMN) as $address) {
                    yield (string) $address;
                }
            }
        }
        if ($site->tableExists('enquiries')) {
            foreach ($site->run("SELECT data FROM {enquiries} WHERE data LIKE '%@%'") as $row) {
                $values = [];
                $data = json_decode((string) $row['data'], true);
                if (is_array($data)) {
                    array_walk_recursive($data, static function (mixed $value) use (&$values): void {
                        if (is_string($value) && str_contains($value, '@') && mb_strlen($value) <= 190) {
                            $values[] = $value;
                        }
                    });
                }
                yield from $values;
            }
        }
    }

    /**
     * What a restore of this backup would lose: what came in or changed since it was made, for the Restore button.
     *
     * @return array{changes: int, enquiries: int, subscribers: int}
     */
    public static function lostSince(Db $db, int $time): array
    {
        $at = date('Y-m-d H:i:s', $time);
        $count = function (string $table, string $column) use ($db, $at): int {
            try {
                return (int) $db->value('SELECT COUNT(*) FROM {' . $table . '} WHERE ' . $column . ' > ?', [$at]);
            } catch (\Throwable) {
                return 0;
            }
        };

        return ['changes' => $count('change_log', 'created_at'), 'enquiries' => $count('enquiries', 'created_at'), 'subscribers' => $count('subscribers', 'created_at')];
    }

    /** What a restore keeps from today, in words (the confirmation of the Restore button and its result). */
    public static function keptText(): string
    {
        return t('Kept as they are today: user accounts with their passwords, two-factor codes and passkeys, Claude connections and tokens, connected services and the signing key, and the queues of mail, webhooks and newsletters (nothing is sent twice). People you erased or who unsubscribed stay erased or unsubscribed.');
    }

    /**
     * The text of the Restore button's confirmation: what is lost since the backup and what is kept.
     *
     * @param array{changes: int, enquiries: int, subscribers: int} $lost lostSince()
     */
    public static function confirmText(array $lost, int $time): string
    {
        return t('Restore the database from this backup? The current state is saved to a new backup first.') . ' '
            . t('Since this backup was made (%s): %d changes in the change log, %d new enquiries and %d new subscribers are lost, and so is everything else changed since (pages, news, settings).',
                format_date((new \DateTimeImmutable())->setTimestamp($time), true), $lost['changes'], $lost['enquiries'], $lost['subscribers'])
            . ' ' . self::keptText();
    }

    /**
     * The sentences that follow "restored": what was kept and what the guard did.
     *
     * @param array{kept?: list<string>, blocked?: int, held?: int, erased?: int, unsubscribed?: int} $report from Backup::restoreWithReport()
     */
    public static function summary(array $report): string
    {
        $parts = [];
        if (($report['kept'] ?? []) !== []) {
            $parts[] = self::keptText();
        }
        if (($report['blocked'] ?? 0) > 0) {
            $parts[] = t('%d accounts that had been removed since the backup came back blocked.', (int) $report['blocked']);
        }
        if (($report['held'] ?? 0) > 0) {
            $parts[] = t('%d newsletters that had already gone out were set back to drafts.', (int) $report['held']);
        }
        if (($report['erased'] ?? 0) + ($report['unsubscribed'] ?? 0) > 0) {
            $parts[] = t('%d people who were erased or had unsubscribed were removed again.', (int) $report['erased'] + (int) $report['unsubscribed']);
        }

        return $parts === [] ? '' : ' ' . implode(' ', $parts);
    }
}
