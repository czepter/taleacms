<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * Database backups to storage/backups/ (not accessible from the web). Without mysqldump or pg_dump - works on shared hosting too; an SQLite site gets the same kind of file.
 * One file holds every site of the database (multisite: the owner prefix and each further site's, and with several owners every owner's
 * prefixes, docs/specs/multisite.md). It is the install's file: only owner 1 makes, restores and sees those backups (Owners::sharedFilesRefusal()).
 * A further owner (a client) has backups of its OWN: the owner prefix and its sites' only, in a folder of its own (OwnerFiles::folder), made and
 * restored by createForOwner() / restoreForOwner() and never able to name another owner's file or table.
 */
final class Backup
{
    public const string FOLDER = TALEA_ROOT . '/storage/backups';
    private const int KEEP = 10;

    /** A backup older than this many days is deleted by the next rotation (the newest one is always kept): what an erasure promises about backups. */
    public const int MAX_AGE_DAYS = 30;

    /**
     * Tables a backup never holds and a restore never touches: the fingerprints of erased, unsubscribed and bounced addresses (Core\Suppression),
     * the record of the newsletters that went out (Core\NewsletterStarts) and the addresses reported to the search engines (Core\IndexNow): sent
     * state. A file that names one is refused.
     */
    public const array NEVER_RESTORED = ['suppressions', 'newsletter_starts', 'indexnow_urls'];

    /**
     * Owner tables a further owner's backup does not contain and its restore never touches: host names, the site registry, sign-in and
     * security state (accounts, passkeys, permissions, remembered sign-ins, devices, per-site limits, roles, tokens and connections). A restore
     * brings back CONTENT; it must not revive a removed operator row, an unblocked account, an old password, a revoked token, or a host name
     * another owner has verified since (docs/specs/multisite.md, "Bringing existing sites in").
     */
    public const array OWNER_KEPT = ['site_domains', 'sites', 'handoff_tokens', 'users', 'user_passkeys', 'user_permissions', 'user_remember_tokens', 'user_devices', 'user_sites',
        'role', 'api_tokens', 'oauth_clients', 'oauth_codes'];

    /**
     * The public demo (3.3.2, N24): a web request never makes, restores or hands out a backup – a dump holds the site's
     * secret key and password hashes. The demo's own snapshot and reset run from the command line and may.
     */
    public static function refusedInDemo(): bool
    {
        return Demo::active() && PHP_SAPI !== 'cli';
    }

    /**
     * @param string|null $keep the backup a restore is about to read: the rotation of this new file never deletes it
     * @param bool $seal false = leave the secrets as they are stored: the backup before an update runs on the OLD schema (a sealed seed
     *                   does not fit the column that a pending migration widens), and the new code seals them when it starts
     * @return string name of the created file
     */
    public static function create(Db $db, string $reason = 'manual', ?string $keep = null, bool $seal = true): string
    {
        if (self::refusedInDemo()) {
            throw new \RuntimeException(Demo::refusal());
        }
        if (($refusal = Owners::sharedFilesRefusal($db)) !== null) {
            throw new \RuntimeException($refusal); // the file holds every owner's data
        }

        return self::write(Owners::connections($db), self::FOLDER, $reason, [], $keep, $seal);
    }

    /**
     * A backup of ONE further owner: its owner prefix and its sites' tables, nothing of the install or of another owner. The folder is the owner's own.
     *
     * @param string|null $keep the backup a restore is about to read: the rotation of this new file never deletes it
     * @return string name of the created file
     */
    public static function createForOwner(Db $db, string $reason = 'manual', ?string $keep = null): string
    {
        if (self::refusedInDemo()) {
            throw new \RuntimeException(Demo::refusal());
        }
        $folder = OwnerFiles::folder($db);
        $owner = $db->forOwner($db->ownerPrefix);

        return self::write(array_map(fn (string $prefix): Db => $owner->forSite($prefix), Sites::prefixes($owner)), $folder, $reason, self::OWNER_KEPT, $keep);
    }

    /**
     * @param list<Db> $connections the sites to dump, each on its own tables
     * @param list<string> $skip tables (without prefix) that stay out of the file
     * @param string|null $keep a file name the rotation must not delete (see prune())
     * @param bool $seal seal the secrets stored in plain text first (see create())
     * @return string name of the created file
     */
    private static function write(array $connections, string $folder, string $reason, array $skip = [], ?string $keep = null, bool $seal = true): string
    {
        foreach ($connections as $site) {
            if ($seal && $site->tableExists('settings')) {
                Vault::sealStored($site, null, Vault::SEAL_WAIT); // the file holds only sealed passwords and keys (with TALEA_SECRET_KEY)
            }
        }
        if (!is_dir($folder) && !mkdir($folder, 0775, true)) {
            throw new \RuntimeException('The folder storage/backups cannot be created - check the write permissions.');
        }
        @set_time_limit(300); // a background run on a visit has the web server's limit otherwise
        self::sweepParts($folder, $connections[0]);
        $gz = function_exists('gzopen');
        $file = 'talea-' . date('Ymd-His') . '-' . preg_replace('/[^a-z0-9]/', '', $reason) . '-' . bin2hex(random_bytes(4)) . '.sql' . ($gz ? '.gz' : '');
        $path = $folder . '/' . $file;
        // written under a hidden name and renamed when complete: a run that is killed never leaves a half file that counts as the newest backup
        $part = $folder . '/.' . $file . '.part';
        $f = $gz ? gzopen($part, 'wb6') : fopen($part, 'wb');
        // a fatal error (time or memory limit) skips the catch below: the same process removes its half file and leaves a trace
        $db = $connections[0];
        register_shutdown_function(static function () use ($part, $db): void {
            if (!is_file($part)) {
                return; // renamed (done) or already removed
            }
            @unlink($part);
            self::recordInterrupted($db, (string) (error_get_last()['message'] ?? ''));
        });
        $write = fn (string $s) => $gz ? gzwrite($f, $s) : fwrite($f, $s);

        $pdo = $connections[0]->pdo();
        $dialect = $connections[0]->dialect();
        $sites = []; // real table name => the Db of its site
        $prefixes = [];
        foreach ($connections as $site) {
            $prefixes[] = $site->prefix;
            foreach ($dialect->dumpTables($pdo, $site->prefix) as $table) {
                if (!in_array(substr($table, strlen($site->prefix)), [...$skip, ...self::NEVER_RESTORED], true)) {
                    $sites[$table] = $site;
                }
            }
        }
        if ($sites === []) {
            // no table found (a session that reads the table list differently): a file with a header and nothing else must never replace a good backup
            $gz ? gzclose($f) : fclose($f);
            @unlink($part);
            throw new \RuntimeException('The backup would be empty – no tables of this site were found in the database.');
        }
        try {
            $write('-- Talea ' . TALEA_VERSION . ' - database backup ' . date('c') . "\n-- engine: " . $dialect->name() . "\n-- prefixes: " . implode(',', $prefixes) . "\n-- install: " . InstallIdentity::id($db) . "\n" . $dialect->dumpPrologue(array_keys($sites)));
            foreach ($sites as $table => $site) {
                $name = substr($table, strlen($site->prefix));
                // temporary data is not backed up
                $structureOnly = in_array($name, ['stats_visitors', 'ip_checks'], true);
                $write($dialect->dumpStructure($pdo, $table));
                if ($structureOnly) {
                    continue;
                }
                $columns = $site->columns($name);
                $booleans = array_keys(array_intersect($columns, $dialect->dumpBooleanColumns($pdo, $table)));
                $head = $dialect->dumpInsert($table, $columns);
                $rows = $pdo->query('SELECT ' . implode(', ', array_map($dialect->quote(...), $columns)) . ' FROM ' . $dialect->quote($table), \PDO::FETCH_NUM);
                $batch = [];
                foreach ($rows as $row) {
                    foreach ($booleans as $i) {
                        $row[$i] = $row[$i] === null ? null : (bool) $row[$i];
                    }
                    $batch[] = '(' . implode(',', array_map(fn ($h): string => $h === null ? 'NULL' : (is_bool($h) ? ($h ? 'TRUE' : 'FALSE') : (is_int($h) || is_float($h) ? (string) $h : $dialect->dumpLiteral($pdo, (string) $h))), $row)) . ')';
                    if (count($batch) >= 200) {
                        $write($head . implode(",\n", $batch) . ";\n");
                        $batch = [];
                    }
                }
                if ($batch !== []) {
                    $write($head . implode(",\n", $batch) . ";\n");
                }
                $write("\n");
            }
            $write($dialect->dumpEpilogue());
        } catch (\Throwable $e) {
            $gz ? gzclose($f) : fclose($f);
            @unlink($part);
            throw $e;
        }
        $gz ? gzclose($f) : fclose($f);
        rename($part, $path);

        self::prune($folder, $keep);

        return $file;
    }

    /** A half file older than this cannot belong to a running dump (the time limit is 300 seconds, the scheduler lock covers the automatic run). */
    private const int PART_MAX_AGE = 3600;

    /**
     * Removes the half files (.talea-*.part) a killed run left behind (the process died without a chance to clean up, e.g. SIGKILL or a
     * container restart) and records that a backup did not finish, so the failure is visible. Returns the number removed.
     */
    public static function sweepParts(string $folder, ?Db $db = null): int
    {
        $removed = 0;
        foreach (glob($folder . '/.talea-*.part') ?: [] as $part) {
            if (is_file($part) && time() - (int) filemtime($part) > self::PART_MAX_AGE && @unlink($part)) {
                $removed++;
            }
        }
        if ($removed > 0 && $db !== null) {
            self::recordInterrupted($db, '');
        }

        return $removed;
    }

    private static function recordInterrupted(Db $db, string $detail): void
    {
        Events::record($db, 'backup.failed', 'error', t('A backup did not finish: the run was interrupted.') . ($detail !== '' ? ' ' . $detail : '')); // never throws
    }

    /**
     * Rotation of a folder: the KEEP newest backups stay, and so does nothing older than MAX_AGE_DAYS – except the newest backup, which is
     * never deleted for its age (a site that no longer makes backups keeps its last one). $keep (a file name) is never deleted and does not
     * count – the file a restore is about to read.
     *
     * @param list<array{file:string, size:int, time:int}>|null $listed already listed (newest first) to avoid globbing twice
     */
    public static function prune(string $folder, ?string $keep = null, ?array $listed = null): void
    {
        $others = array_values(array_filter($listed ?? self::listIn($folder), fn (array $b): bool => $b['file'] !== $keep));
        $oldest = time() - self::MAX_AGE_DAYS * 86400;
        foreach ($others as $i => $old) {
            if ($i >= self::KEEP || ($i > 0 && $old['time'] < $oldest)) {
                @unlink($folder . '/' . $old['file']);
            }
        }
    }

    /**
     * The age limit for the folders of the further owners (OwnerFiles::folder): the install's own folder is pruned by its backups and by
     * createAutomatic(), a client's folder only when that client makes another backup – so the daily job walks them all, and what an
     * erasure promises about backups holds for every owner.
     */
    public static function pruneOwners(Db $db): void
    {
        foreach (Owners::prefixes($db) as $prefix) {
            if ($prefix === $db->installPrefix) {
                continue;
            }
            try {
                self::prune(OwnerFiles::folder($db->forOwner($prefix)));
            } catch (\LogicException) {
                // an owner that has no folder yet
            }
        }
    }

    /**
     * Restores the database from a backup created by this class. A statement in the backup always ends with a semicolon at
     * the end of a line (values are written by Dialect::dumpLiteral, line breaks in texts are encoded in them), so it can be read line
     * by line without loading the whole file into memory. What protects the site today is kept (Core\RestoreGuard).
     *
     * @param bool $keepToday false = play the file back as it is (the demo's reset)
     * @return int number of executed statements
     * @throws \RuntimeException
     */
    public static function restore(Db $db, string $file, bool $keepToday = true): int
    {
        return self::restoreWithReport($db, $file, $keepToday)['statements'];
    }

    /**
     * restore(), and what the guard did.
     *
     * @return array{statements: int, kept: list<string>, blocked: int, held: int, erased: int, unsubscribed: int}
     */
    public static function restoreWithReport(Db $db, string $file, bool $keepToday = true): array
    {
        if (self::refusedInDemo()) {
            throw new \RuntimeException(Demo::refusal());
        }
        if (($refusal = Owners::sharedFilesRefusal($db)) !== null) {
            throw new \RuntimeException($refusal);
        }
        $path = self::path($file);
        if ($path === null) {
            throw new \RuntimeException('Backup does not exist.');
        }

        return self::apply($db, $path, Owners::allPrefixes($db), null, $keepToday);
    }

    /**
     * Restores a further owner's backup: only that owner's tables and sites (the file's header must name prefixes of this owner and nothing
     * else, and a table of any other prefix stops the restore). Sites of the owner made after the backup are dropped, as in the install's restore.
     *
     * @return int number of executed statements
     * @throws \RuntimeException
     */
    public static function restoreForOwner(Db $db, string $file, bool $keepToday = true): int
    {
        return self::restoreForOwnerWithReport($db, $file, $keepToday)['statements'];
    }

    /** @return array{statements: int, kept: list<string>, blocked: int, held: int, erased: int, unsubscribed: int} */
    public static function restoreForOwnerWithReport(Db $db, string $file, bool $keepToday = true): array
    {
        if (self::refusedInDemo()) {
            throw new \RuntimeException(Demo::refusal());
        }
        $path = self::pathForOwner($db, $file) ?? throw new \RuntimeException('Backup does not exist.');

        return self::apply($db, $path, Sites::prefixes($db->forOwner($db->ownerPrefix)), $db->ownerPrefix, $keepToday);
    }

    /**
     * @param list<string> $registered the sites there are now (those of the install, or of the one owner)
     * @param string|null $owner the owner prefix a restore is limited to; null = the whole install
     * @param bool $keepToday keep what protects the site today (Core\RestoreGuard); false only for the demo's reset
     * @return array{statements: int, kept: list<string>, blocked: int, held: int, erased: int, unsubscribed: int}
     */
    private static function apply(Db $db, string $path, array $registered, ?string $owner, bool $keepToday): array
    {
        $gz = str_ends_with($path, '.gz');
        if ($gz && !function_exists('gzopen')) {
            throw new \RuntimeException('The server cannot read compressed backups (zlib is missing).');
        }
        // the first pass only checks (header, only tables of this installation, a complete last statement) – the database is
        // touched only when the whole file is OK; a damaged or foreign backup thus does not leave the database half restored
        $dialect = $db->dialect();
        // $registered was read before the restore replaces the registries
        // the sites the file holds (its header line); an older file has none and is taken for the sites there are now
        $prefixes = self::headerPrefixes($path, $gz, $db->installPrefix, $owner) ?? ($owner === null ? $registered : throw new \RuntimeException('The file is not a backup of this owner.'));
        $refuse = [];
        if ($owner !== null) {
            // the registry stays as it is now, so the file must be of exactly the sites there are: a site made or removed since is not guessed at
            if (array_diff($prefixes, $registered) !== [] || array_diff($registered, $prefixes) !== []) {
                throw new \RuntimeException('The sites changed since this backup was made, so it cannot be restored. Make a new backup first.');
            }
            $refuse = array_map(fn (string $t): string => $owner . $t, self::OWNER_KEPT);
        }
        foreach ($prefixes as $prefix) {
            foreach (self::NEVER_RESTORED as $table) {
                $refuse[] = $prefix . $table; // the fingerprints of erased people are not in any backup: a file that names them is not one of ours
            }
        }
        $count = self::walk($path, $gz, $prefixes, $dialect->name(), null, $refuse);
        @set_time_limit(300);
        $pdo = $db->pdo();
        foreach ($prefixes as $prefix) {
            if ($prefix !== $db->installPrefix && $dialect->dumpTables($pdo, $prefix) === []) {
                Migrator::migratePrefix($db, $prefix); // a site dropped since the backup: its tables first (a PostgreSQL or SQLite backup has no structure)
            }
        }
        $tables = [];
        $siteOf = fn (string $p): Db => $db->forOwner($owner ?? Owners::ownerOf($db->installPrefix, $p) ?? $db->installPrefix)->forSite($p);
        // the file is of this installation unless it names another one (a file from before the identity existed is taken for ours)
        $incoming = self::headerInstall($path, $gz);
        $sameInstall = $incoming === null || hash_equals(InstallIdentity::id($db), $incoming);
        $snapshot = $keepToday ? RestoreGuard::capture(array_map($siteOf, $registered), $owner === null, $sameInstall) : null;
        $report = ['statements' => $count, 'kept' => [], 'blocked' => 0, 'held' => 0, 'erased' => 0, 'unsubscribed' => 0];
        $dialect->restoreBegin($pdo);
        try {
            // sites made after the backup are not in the restored registry: their tables go, or they would be orphans (and on PostgreSQL
            // a TRUNCATE of the owner tables fails while they still refer to them)
            foreach (array_reverse(array_diff($registered, $prefixes)) as $gone) { // a site before its owner's tables
                Sites::dropTables($db, $gone);
            }
            self::walk($path, $gz, $prefixes, $dialect->name(), function (string $statement) use ($pdo, &$tables, $prefixes): mixed {
                if (preg_match('/^INSERT INTO [`"]([^`"]+)[`"]/', $statement, $m) === 1) {
                    $prefix = (string) self::prefixOf($prefixes, $m[1]);
                    $tables[$prefix][substr($m[1], strlen($prefix))] = true;
                }

                return $pdo->exec($statement);
            });
            if ($snapshot !== null) {
                $kept = RestoreGuard::apply($snapshot, $dialect, $pdo); // today's accounts, keys, connections and queues over the file's
                foreach ($kept['tables'] as $prefix => $names) {
                    $tables[$prefix] = ($tables[$prefix] ?? []) + $names;
                }
                $report['kept'] = $kept['kept'];
                $report['blocked'] = $kept['blocked'];
                $report['held'] = $kept['held'];
                foreach (array_diff($prefixes, $registered, [$db->installPrefix]) as $returned) { // a site dropped since the backup: nothing of today to keep, so nothing may go out from its file
                    $report['held'] += RestoreGuard::quiet($siteOf($returned));
                }
            }
        } catch (\Throwable $e) {
            $dialect->restoreEnd($pdo, true);
            if ($snapshot !== null) {
                RestoreGuard::lockDown($snapshot); // MySQL has no transaction to roll back: the accounts of the file must not be left able to sign in
            }
            throw $e;
        }
        $dialect->restoreEnd($pdo, false);
        Sites::forgetCurrent();
        $connections = [];
        foreach (Owners::connections($db) as $site) { // read again: the restored registries decide which owner a prefix belongs to
            $connections[$site->prefix] = $site;
        }
        foreach ($tables as $prefix => $names) {
            ($connections[$prefix] ?? $db->forSite($prefix))->syncSequences(...array_keys($names)); // rows came back with their own numbers
        }
        if ($keepToday) {
            // after the transaction: people who were erased or unsubscribed since the backup are gone again (removing their files cannot be undone)
            $people = RestoreGuard::forgetPeople(array_values(array_intersect_key($connections, array_flip($prefixes))));
            [$report['erased'], $report['unsubscribed']] = [$people['erased'], $people['unsubscribed']];
        }

        return $report;
    }

    /**
     * The table prefixes a backup was made of (its "-- prefixes:" line), each owner's followed by its sites'; null for a file without the line.
     *
     * @return list<string>|null
     * @throws \RuntimeException a prefix that cannot be one of this installation's sites
     */
    private static function headerPrefixes(string $path, bool $gz, string $install, ?string $owner = null): ?array
    {
        $f = $gz ? gzopen($path, 'rb') : fopen($path, 'rb');
        $found = null;
        for ($i = 0; $i < 6 && ($row = $gz ? gzgets($f) : fgets($f)) !== false; $i++) {
            if (preg_match('/^-- prefixes: (\S+)/', $row, $m) === 1) {
                $found = explode(',', $m[1]);
                break;
            }
        }
        $gz ? gzclose($f) : fclose($f);
        if ($found === null) {
            return null;
        }
        foreach ($found as $prefix) {
            if (($prefix !== $install && Owners::ownerOf($install, $prefix) === null) || ($owner !== null && Owners::ownerOf($install, $prefix) !== $owner)) { // the shape of an owner's or a site's prefix of this install, and of the one owner
                throw new \RuntimeException('The backup was made with other table prefixes (' . $prefix . ') – the restore was stopped.');
            }
        }
        if (!in_array($owner ?? $install, $found, true)) {
            throw new \RuntimeException('The backup was made with other table prefixes (' . implode(', ', $found) . ') – the restore was stopped.');
        }

        return $found;
    }

    /** The installation a backup was made on (its "-- install:" line); null for a file made before the identity existed. */
    private static function headerInstall(string $path, bool $gz): ?string
    {
        $f = $gz ? gzopen($path, 'rb') : fopen($path, 'rb');
        $found = null;
        for ($i = 0; $i < 6 && ($row = $gz ? gzgets($f) : fgets($f)) !== false; $i++) {
            if (preg_match('/^-- install: (\S+)/', $row, $m) === 1) {
                $found = $m[1];
                break;
            }
        }
        $gz ? gzclose($f) : fclose($f);

        return $found;
    }

    /**
     * @param list<string> $prefixes table prefixes of this installation's sites
     * @param (callable(string): mixed)|null $apply null = check only
     */
    private static function walk(string $path, bool $gz, array $prefixes, string $engine, ?callable $apply, array $refuse = []): int
    {
        $f = $gz ? gzopen($path, 'rb') : fopen($path, 'rb');
        $first = (string) ($gz ? gzgets($f) : fgets($f));
        if (!str_starts_with($first, '-- Talea ')) {
            throw new \RuntimeException('The file is not a backup created by Talea.');
        }
        $fileEngine = 'mysql'; // a file without an engine line is an old MySQL backup
        $checked = false;
        $statement = '';
        $count = 0;
        $holdsData = false;
        while (($row = $gz ? gzgets($f) : fgets($f)) !== false) {
            if ($statement === '' && (trim($row) === '' || str_starts_with($row, '--'))) {
                $fileEngine = preg_match('/^-- engine: (\w+)/', $row, $m) === 1 ? $m[1] : $fileEngine;
                continue;
            }
            if (!$checked && $fileEngine !== $engine) {
                throw new \RuntimeException('The backup was made on another database engine (' . $fileEngine . ', this site uses ' . $engine . ') - move the content with an export instead.');
            }
            $checked = true;
            $statement .= $row;
            if (str_ends_with(rtrim($row), ';')) {
                $holdsData = $holdsData || preg_match('/^(CREATE TABLE|INSERT INTO) /', $statement) === 1;
                // a backup can contain only tables of this installation
                if (preg_match('/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO|TRUNCATE|DELETE FROM) ([^(;]+)/', $statement, $m) && preg_match_all('/[`"]([^`"]+)[`"]/', $m[2], $names) > 0) {
                    foreach ($names[1] as $name) {
                        if (self::prefixOf($prefixes, $name) === null || in_array($name, $refuse, true)) {
                            throw new \RuntimeException('The backup contains a foreign table ' . $name . ' – the restore was stopped.');
                        }
                    }
                }
                if ($apply !== null) {
                    $apply($statement);
                }
                $statement = '';
                $count++;
            }
        }
        $gz ? gzclose($f) : fclose($f);
        if (trim($statement) !== '' || $count === 0) {
            throw new \RuntimeException('The backup is incomplete or damaged (the end of the file is missing) – the restore was stopped.');
        }
        if (!$holdsData) {
            throw new \RuntimeException('The backup holds no tables – the restore was stopped.');
        }

        return $count;
    }

    /**
     * The prefix of a real table name among the sites in the registry, null for a foreign table – also for a tl7_ table of a site
     * that is not registered: it may belong to another installation in the same database.
     *
     * @param list<string> $prefixes
     */
    private static function prefixOf(array $prefixes, string $table): ?string
    {
        usort($prefixes, fn (string $a, string $b): int => strlen($b) <=> strlen($a)); // the longest first
        foreach ($prefixes as $prefix) {
            if (str_starts_with($table, $prefix)) {
                return $prefix;
            }
        }

        return null;
    }

    /** @return list<array{file:string, size:int, time:int}> newest first */
    public static function listAll(): array
    {
        return self::listIn(self::FOLDER);
    }

    /** The backups of a further owner, newest first (its own folder only). @return list<array{file:string, size:int, time:int}> */
    public static function listForOwner(Db $db): array
    {
        return Owners::isFirst($db) ? [] : self::listIn(OwnerFiles::folder($db));
    }

    /** Path to an existing backup of this further owner by the name from the URL; null = invalid name (a name never leaves the owner's folder). */
    public static function pathForOwner(Db $db, string $file): ?string
    {
        if (Owners::isFirst($db) || preg_match('/^talea-[0-9a-z-]+\.sql(\.gz)?$/', $file) !== 1) {
            return null;
        }
        $path = OwnerFiles::folder($db) . '/' . $file;

        return is_file($path) ? $path : null;
    }

    /** @return list<array{file:string, size:int, time:int}> newest first */
    private static function listIn(string $folder): array
    {
        $backups = [];
        foreach (glob($folder . '/talea-*.sql*') ?: [] as $path) {
            $backups[] = ['file' => basename($path), 'size' => (int) filesize($path), 'time' => (int) filemtime($path)];
        }
        // the name starts with the second the file was made, so on a tie the later name is the later file
        usort($backups, fn (array $a, array $b): int => $b['time'] <=> $a['time'] ?: strcmp($b['file'], $a['file']));

        return $backups;
    }

    /** Path to an existing backup by the name from the URL; null = invalid name. */
    public static function path(string $file, ?Db $for = null): ?string
    {
        return ($for === null || Owners::sharedFilesRefusal($for) === null) && preg_match('/^talea-[0-9a-z-]+\.sql(\.gz)?$/', $file) && is_file(self::FOLDER . '/' . $file) ? self::FOLDER . '/' . $file : null;
    }

    /**
     * What visitors send leaves no row in the change log (the log records what people do in the administration), so the daily
     * backup also looks at these tables: table => the columns that carry the time of something a visitor did. An application and a
     * course registration are enquiries; a booking or a reservation is new at `created_at` and cancelled by the customer at
     * `cancelled_at`; a newsletter sign-up is new at `created_at` and confirmed at `confirmed_at`; a member signs up and confirms the
     * same way; a personal form link is answered at `used_at`. Left out on purpose: statistics, consents, sign-in times and reminder
     * marks (a visit, a login or a background job alone must not make a backup).
     */
    public const array FROM_VISITORS = [
        'enquiries' => ['created_at'],
        'bookings' => ['created_at', 'cancelled_at'],
        'reservations' => ['created_at', 'cancelled_at'],
        'subscribers' => ['created_at', 'confirmed_at'],
        'members' => ['created_at', 'confirmed_at'],
        'form_links' => ['used_at'],
    ];

    /**
     * Did something change since $since (a time stamp)? The change log and the tables of FROM_VISITORS are asked one row at a time
     * (LIMIT 1, never a count). A database error counts as a change: a failing question must not turn into "nothing happened", and a
     * backup that cannot be made records its own failure.
     *
     * @param array<string, list<string>> $sources table => time columns
     */
    public static function changedSince(Db $db, int $since, array $sources = self::FROM_VISITORS): bool
    {
        $time = date('Y-m-d H:i:s', $since);
        foreach (['change_log' => ['created_at']] + $sources as $table => $columns) {
            $where = implode(' OR ', array_map(static fn (string $column): string => $column . ' > ?', $columns));
            try {
                if ($db->value('SELECT 1 FROM {' . $table . '} WHERE ' . $where . ' LIMIT 1', array_fill(0, count($columns), $time)) !== null) {
                    return true;
                }
            } catch (\Throwable) {
                return true;
            }
        }

        return false;
    }

    /**
     * Automatic backup – called by the background job backup (cron, or a visit after the page was sent). Every day something
     * changed on the site (the change log, what visitors sent: FROM_VISITORS), otherwise once a week.
     */
    public static function createAutomatic(Db $db, Settings $settings): void
    {
        if (self::refusedInDemo() || Owners::sharedFilesRefusal($db) !== null) {
            return;
        }
        $backups = self::listAll();
        self::prune(self::FOLDER, null, $backups); // the age limit holds even when no backup is made any more
        self::pruneOwners($db);
        if (!$settings->bool('auto_backups')) {
            return;
        }
        $last = $backups[0]['time'] ?? 0;
        $age = time() - $last;
        if ($age > 7 * 86400 || ($age > 86400 && self::changedSince($db, $last))) {
            try {
                $file = self::create($db, 'auto');
                Events::record($db, 'backup.created', 'info', t('Automatic backup %s', $file), ['file' => $file]);
            } catch (\Throwable $e) {
                // a backup must not bring down the administration; the system health page warns about a missing backup
                Events::record($db, 'backup.failed', 'error', mb_substr(t('The automatic backup failed: %s', $e->getMessage()), 0, 255));

                return;
            }
            RemoteBackup::upload($settings, (string) self::path($file)); // records its own failure (backup.failed); the system health page and the Backups tab show it
        }
    }
}
