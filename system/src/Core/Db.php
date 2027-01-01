<?php

declare(strict_types=1);

namespace Talea\Core;

use PDO;
use PDOStatement;
use Talea\Core\Dialect\Dialect;
use Talea\Core\Dialect\MySql;
use Talea\Core\Dialect\Sqlite;

/**
 * A thin layer over PDO.
 *
 * Table names are written in SQL in curly braces without a prefix:
 *   SELECT * FROM {news} WHERE id = ?
 * and on execution the prefix from the configuration is filled in (default "tl_").
 *
 * Multisite (docs/specs/multisite.md): a site's tables carry the site prefix ($prefix: "tl_" for site 1, "tl2_" …), the owner's
 * shared tables (OWNER_TABLES) always the owner prefix. Queries do not change; {pages} and {users} land on the right table.
 */
final class Db
{
    /** Tables whose rows are addressed from outside by a public UUID v4 (column public_id); insert() fills it. The integer key never leaves the database layer. */
    /** table => primary key column of the same tables (the integer key that never leaves the database layer). */
    public const array PRIMARY_KEYS = ['users' => 'user_id', 'categories' => 'category_id', 'news' => 'news_id', 'tags' => 'tag_id', 'media' => 'media_id', 'media_folders' => 'folder_id', 'pages' => 'page_id', 'collections' => 'collection_id', 'collection_items' => 'item_id', 'popups' => 'popup_id', 'components' => 'component_id', 'forms' => 'form_id', 'sections' => 'section_id', 'enquiries' => 'enquiry_id', 'subscribers' => 'subscriber_id', 'newsletters' => 'id', 'redirects' => 'redirect_id', 'short_links' => 'short_link_id', 'api_tokens' => 'token_id', 'user_passkeys' => 'passkey_id', 'bookings' => 'id', 'booking_services' => 'id', 'booking_staff' => 'id', 'reservations' => 'id', 'reservation_areas' => 'id', 'reservation_off' => 'id', 'requests' => 'id', 'fleet_sites' => 'id', 'experiments' => 'experiment_id', 'members' => 'member_id', 'member_groups' => 'group_id', 'monthly_reports' => 'report_id', 'sites' => 'site_id', 'owners' => 'owner_id', 'page_templates' => 'page_template_id', 'form_links' => 'id', 'saved_replies' => 'reply_id'];

    /** The auto-numbered key of a table without a public id that is written on many requests, so that insert() asks the schema for none. */
    private const array INTERNAL_KEYS = ['change_log' => 'log_id'];

    /** Tables whose search_text (Core\Search) goes stale when one of these columns is written: update() empties it. */
    private const array SEARCHED_COLUMNS = ['pages' => ['title', 'text', 'build'], 'collection_items' => ['name', 'data']];

    public const array PUBLIC_ID_TABLES = ['users', 'categories', 'news', 'tags', 'media', 'media_folders', 'pages', 'collections', 'collection_items', 'popups', 'components', 'forms', 'sections', 'enquiries', 'subscribers', 'newsletters', 'redirects', 'short_links', 'api_tokens', 'user_passkeys', 'bookings', 'booking_services', 'booking_staff', 'reservations', 'reservation_areas', 'reservation_off', 'requests', 'fleet_sites', 'experiments', 'members', 'member_groups', 'monthly_reports', 'sites', 'owners', 'page_templates', 'form_links', 'saved_replies'];

    /** Tables shared by every site of the owner: always under the owner prefix. Every other table exists once per site prefix. */
    public const array OWNER_TABLES = ['users', 'user_passkeys', 'user_permissions', 'user_remember_tokens', 'user_devices', 'role', 'media', 'media_folders', 'components', 'facts', 'fact_history', 'api_tokens', 'oauth_clients', 'oauth_codes', 'agent_sessions', 'agent_journal', 'sites', 'site_domains', 'handoff_tokens', 'user_sites'];

    /** Tables of the install, shared by every owner (several owners, docs/specs/multisite.md): always under the install prefix, the configured base prefix. */
    public const array INSTALL_TABLES = ['owners'];

    /** Prefix of the owner tables; the same as $prefix for site 1. */
    public readonly string $ownerPrefix;

    /** Prefix of the install tables and of the first owner (and its site 1); the same as $ownerPrefix with one owner. */
    public readonly string $installPrefix;

    private ?PDO $pdo = null;
    private ?Dialect $dialect = null;
    /** What lock names are scoped by (the database; see lockName()), read on first use. */
    private ?string $lockScope = null;
    /** @var array<string, string> memo of identityColumn() ('' = none) */
    private array $identity = [];
    /** @var array<string, array<string, array{primary: bool, columns: list<string>}>> memo of keyRows(): table => key name => columns */
    private array $keyMemo = [];
    /** @var array<string, array<int, string>> memo of publicId() */
    private array $publicIds = [];
    /** @var array<string, array<string, int>> memo of internalId() */
    private array $internalIds = [];

    /** @var array<string, mixed> the configuration fromConfig() was built from (the Migrator needs it to bring a site's tables back) */
    private array $config = [];

    public int $queryCount = 0;

    /** While a Claude connection runs a tool that changes the site: every content write is journaled for undo (2.17). */
    public ?AgentJournal $journal = null;

    public function __construct(
        private readonly string $dsn,
        private readonly string $user,
        private readonly string $password,
        public readonly string $prefix = 'tl_',
        string $ownerPrefix = '',
        string $installPrefix = '',
    ) {
        $this->ownerPrefix = $ownerPrefix !== '' ? $ownerPrefix : $prefix;
        $this->installPrefix = $installPrefix !== '' ? $installPrefix : $this->ownerPrefix;
    }

    /** @param array{driver?:string,host?:string,port?:int,socket?:string,name:string,username?:string,password?:string,prefix?:string,owner_prefix?:string,site_prefix?:string} $c driver: mysql (default) | pgsql | sqlite (name = the file); prefix = the install's (owner 1, its site 1), owner_prefix = a further owner's, site_prefix = another site's */
    public static function fromConfig(array $c): self
    {
        $dialect = Dialect::forDriver($c['driver'] ?? 'mysql');
        $c['port'] ??= $dialect->defaultPort();

        $install = $c['prefix'] ?? 'tl_';
        $owner = $c['owner_prefix'] ?? $install;
        $db = new self($dialect->dsn($c), $c['username'] ?? '', $c['password'] ?? '', $c['site_prefix'] ?? $owner, $owner, $install);
        unset($c['site_prefix']);
        $db->config = $c;

        return $db;
    }

    /** The configuration this connection was made from (without a site prefix; a further owner's connection carries owner_prefix); empty when it was not made by fromConfig(). @return array<string, mixed> */
    public function config(): array
    {
        return $this->config;
    }

    /** The tables of the site with this prefix, on the same connection. */
    public function forSite(string $prefix): self
    {
        $db = new self($this->dsn, $this->user, $this->password, $prefix, $this->ownerPrefix, $this->installPrefix);
        $db->pdo = $this->pdo();
        $db->dialect = $this->dialect;
        $db->config = $this->config;
        $db->lockScope = $this->lockScope;

        return $db;
    }

    /** The tables of another owner (its owner prefix, which is also its site 1) on the same connection; the install tables stay the install's. */
    public function forOwner(string $ownerPrefix): self
    {
        $db = new self($this->dsn, $this->user, $this->password, $ownerPrefix, $ownerPrefix, $this->installPrefix);
        $db->pdo = $this->pdo();
        $db->dialect = $this->dialect;
        $db->config = ($ownerPrefix === $this->installPrefix ? [] : ['owner_prefix' => $ownerPrefix]) + array_diff_key($this->config, ['owner_prefix' => 1]);
        $db->lockScope = $this->lockScope;

        return $db;
    }

    /** Real name of a table (name without prefix): the install prefix for INSTALL_TABLES, the owner prefix for OWNER_TABLES, the site prefix for the rest. */
    public function table(string $table): string
    {
        return $this->tablePrefix($table) . $table;
    }

    /** The prefix a table (name without prefix) lives under. */
    public function tablePrefix(string $table): string
    {
        return match (true) {
            in_array($table, self::INSTALL_TABLES, true) => $this->installPrefix,
            in_array($table, self::OWNER_TABLES, true) => $this->ownerPrefix,
            default => $this->prefix,
        };
    }

    /** The SQL differences of the engine this connection talks to (upsert, JSON, intervals, locks, full-text …). */
    public function dialect(): Dialect
    {
        return $this->dialect ??= Dialect::forDriver((string) strstr($this->dsn, ':', true));
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $sqlite = $this->dialect() instanceof Sqlite;
            if ($sqlite && !is_dir($folder = dirname(substr($this->dsn, 7))) && !@mkdir($folder, 0775, true) && !is_dir($folder)) {
                throw new \RuntimeException('The folder of the database file cannot be created: ' . $folder);
            }
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ] + ($this->dialect()->name() === 'pgsql' ? [PDO::ATTR_STATEMENT_CLASS => [PgStatement::class]] : []);
            // SQLite: the driver's own class, which can register PHP functions (Dialect\Sqlite::connect)
            $this->pdo = $sqlite ? new \Pdo\Sqlite($this->dsn, null, null, $options) : new PDO($this->dsn, $this->user, $this->password, $options);
            $this->dialect()->connect($this->pdo);
            // The database must count time the same way as PHP: PHP writes article dates (date()), but queries compare them with NOW().
            // On a server with the database in a different zone (typically UTC) a just published article would show up hours later.
            // An offset instead of a zone name: named zones need loaded tables in MySQL, which are often missing on hosting.
            $this->dialect()->setTimeZone($this->pdo, date('P'));
            if ($this->dialect() instanceof MySql && str_contains((string) $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'MariaDB')) {
                $this->dialect = new MySql(mariaDb: true);
            }
        }

        return $this->pdo;
    }

    /** Fills in the table prefix: {news} -> `tl_news` (quoted the way the engine wants). */
    public function sql(string $sql): string
    {
        $dialect = $this->dialect();

        return $dialect->rewrite(preg_replace_callback(
            '/\{([a-z][a-z0-9_]*)\}/',
            fn (array $m): string => $dialect->quote($this->table($m[1])),
            $sql,
        ) ?? $sql);
    }

    /** @param array<int|string, scalar|null> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $journaled = $this->journal?->aroundRaw($sql, $params);
        $stmt = $this->pdo()->prepare($this->sql($sql));
        foreach ($params as $key => $value) {
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue(is_int($key) ? $key + 1 : $key, $value, $type);
        }
        $stmt->execute();
        $this->queryCount++;
        if ($this->internalIds !== [] && preg_match('/^\s*(?:DELETE|TRUNCATE)\b/i', $sql) === 1) {
            if (preg_match('/^\s*DELETE\s+FROM\s+\{([a-z][a-z0-9_]*)\}/i', $sql, $m) === 1) {
                unset($this->internalIds[$m[1]]);
            } else {
                $this->internalIds = [];
            }
        }
        if ($journaled !== null) {
            $journaled();
        }

        return $stmt;
    }

    /** @return list<array<string, mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /** First column as key, second as value - handy for <select>. */
    public function pairs(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @param array<string, scalar|null> $data */
    public function insert(string $table, array $data): int
    {
        if (in_array($table, self::PUBLIC_ID_TABLES, true) && !isset($data['public_id'])) {
            $data['public_id'] = Uuid::v4();
        }
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO {%s} (%s) VALUES (%s)',
            $table,
            implode(', ', array_map($this->quoteName(...), $columns)),
            implode(', ', array_fill(0, count($columns), '?')),
        );
        $pg = $this->dialect()->name() === 'pgsql'; // PostgreSQL has no LAST_INSERT_ID: the new key comes back with the INSERT
        $known = self::PRIMARY_KEYS[$table] ?? self::INTERNAL_KEYS[$table] ?? null;
        $key = $pg ? ($known ?? $this->identityColumn($table)) : null;
        $statement = $this->withoutJournal(fn (): PDOStatement => $this->run($sql . ($key !== null ? $this->dialect()->returning($key) : ''), array_values($data)));
        // SQLite numbers every row (rowid): a table without an auto-numbered key reports 0, as on MySQL
        $id = match (true) {
            $key !== null => (int) $statement->fetchColumn(),
            $pg, $this->dialect() instanceof Sqlite && $known === null && $this->identityColumn($table) === null => 0,
            default => (int) $this->pdo()->lastInsertId(),
        };
        if ($this->journal !== null && AgentJournal::journaled($table)) {
            $this->journal->inserted($table, $data, $id);
        }

        return $id;
    }

    /** Inserts a row, or updates $update (default: all other columns) of the row that has the same $keys (a unique key). $update: see Dialect::upsert() (`['count' => 'count + 1']`). */
    public function upsert(string $table, array $data, array $keys, ?array $update = null): void
    {
        $columns = array_keys($data);
        $this->pdo(); // connected first: the upsert differs on MariaDB
        $this->run($this->dialect()->upsert($table, $columns, $keys, $update ?? array_values(array_diff($columns, $keys))), array_values($data));
    }

    /** `INSERT ... SELECT` that skips rows violating a unique key; returns the number added. $select is a complete SELECT ({tables}, ? placeholders). @param list<string> $columns */
    public function insertIgnoreSelect(string $table, array $columns, string $select, array $params = []): int
    {
        return $this->run($this->dialect()->insertIgnoreSelect($table, $columns, $select), $params)->rowCount();
    }

    /** Inserts a row unless it violates a unique key (then nothing happens); returns whether a row was added. */
    public function insertIgnore(string $table, array $data): bool
    {
        return $this->run($this->dialect()->insertIgnore($table, array_keys($data)), array_values($data))->rowCount() > 0;
    }

    /**
     * Inserts rows in chunks, silently skipping any that violate a unique key; returns the total number of rows added.
     *
     * @param list<string> $columns
     * @param list<list<scalar|null>> $rows
     */
    public function insertIgnoreBatch(string $table, array $columns, array $rows, int $chunkSize = 300): int
    {
        if ($rows === [] || $columns === []) {
            return 0;
        }
        $colCount = count($columns);
        $limit = max(1, min($chunkSize, intdiv(900, $colCount)));
        $inserted = 0;
        foreach (array_chunk($rows, $limit) as $chunk) {
            $params = [];
            foreach ($chunk as $row) {
                if (count($row) !== $colCount) {
                    throw new \InvalidArgumentException(sprintf('Row has %d values, expected %d.', count($row), $colCount));
                }
                array_push($params, ...$row);
            }
            $inserted += $this->run($this->dialect()->insertIgnore($table, $columns, count($chunk)), $params)->rowCount();
        }

        return $inserted;
    }

    /**
     * The table or column is not there (a site before its migration): MySQL/MariaDB 42S02 / 42S22, PostgreSQL 42P01 / 42703,
     * SQLite "no such table / column". Anything else (a lost connection, a refused row, a syntax error) is a real error.
     */
    public static function isMissing(\PDOException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array($state, ['42S02', '42S22', '42P01', '42703'], true)
            || ($state === 'HY000' && preg_match('/no such (table|column)/i', $e->getMessage()) === 1);
    }

    /**
     * The table refused the row: a duplicate or a broken key (SQLSTATE class 23) or a value it cannot hold (class 22). MySQL / MariaDB
     * say some of those with the general state HY000 (1364 no default for the column, 1366 incorrect value for the column), and
     * SQLite says "datatype mismatch" (code 20) the same way.
     */
    public static function isRefusedRow(\PDOException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());
        if (in_array(substr($state, 0, 2), ['22', '23'], true)) {
            return true;
        }

        return $state === 'HY000' && in_array((int) ($e->errorInfo[1] ?? 0), [1364, 1366, 20], true);
    }

    /** A refused row (isRefusedRow) because another row has the same value of a unique key. */
    public static function isDuplicate(\PDOException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062 // MySQL / MariaDB
            || (string) ($e->errorInfo[0] ?? $e->getCode()) === '23505' // PostgreSQL
            || str_contains($e->getMessage(), 'UNIQUE constraint failed'); // SQLite
    }

    /**
     * Takes a named lock (between processes) for at most $timeout seconds; false = somebody else holds it. Released with unlock() or
     * when the connection ends. The name is scoped to this database here (two installs on one MySQL server never wait for each other);
     * a caller adds the table prefix when the lock is per site or per owner.
     */
    public function lock(string $name, int $timeout = 0): bool
    {
        return $this->dialect()->lock($this->pdo(), $this->lockName($name), $timeout);
    }

    public function unlock(string $name): void
    {
        $this->dialect()->unlock($this->pdo(), $this->lockName($name));
    }

    /** The name a lock really has: the caller's name scoped by the database (MySQL allows 64 characters, so it is a hash). */
    public function lockName(string $name): string
    {
        $this->lockScope ??= (string) $this->value($this->dialect()->lockScopeSql());

        return self::scopedLockName($this->lockScope, $name);
    }

    public static function scopedLockName(string $scope, string $name): string
    {
        return 'talea-' . substr(hash('sha256', $scope . "\0" . $name), 0, 40);
    }

    /** Does the table (name without prefix) exist in the current database? */
    public function tableExists(string $table): bool
    {
        return (int) $this->value($this->dialect()->tableExistsSql(), [$this->table($table)]) > 0;
    }

    /** Empties tables (names without prefix) whatever the foreign keys say; see Dialect::emptyTablesSql(). @param list<string> $tables */
    public function emptyTables(array $tables): void
    {
        foreach ($this->dialect()->emptyTablesSql($tables) as $sql) {
            $this->run($sql);
        }
        $this->internalIds = [];
        $this->publicIds = [];
    }

    /** After rows were inserted with explicit auto-numbers (import, restore): PostgreSQL's counter must move past them, MySQL's does it itself. */
    public function syncSequences(string ...$tables): void
    {
        if ($this->dialect()->name() !== 'pgsql') {
            return;
        }
        foreach ($tables as $table) {
            $key = self::PRIMARY_KEYS[$table] ?? $this->identityColumn($table);
            $sql = $key === null ? '' : $this->dialect()->syncSequenceSql($table, $key);
            if ($sql !== '') {
                $this->run($sql);
            }
        }
    }

    /** Column names of a table (name without prefix) in their order. @return list<string> */
    public function columns(string $table): array
    {
        return array_map('strval', array_column($this->all($this->dialect()->columnsSql(), [$this->table($table)]), 'name'));
    }

    /** Every unique key of a table (name without prefix), the primary key included: key name => columns in order. @return array<string, list<string>> */
    public function uniqueKeys(string $table): array
    {
        return $this->keyRows($table, false);
    }

    /** '' for the install's own tables (owner 1, site 1), else the prefix of the table. */
    private function keyPrefix(string $table): string
    {
        $prefix = $this->tablePrefix($table);

        return $prefix !== $this->installPrefix ? $prefix : '';
    }

    /** The primary key columns of a table (name without prefix). @return list<string> */
    public function primaryKey(string $table): array
    {
        $keys = $this->keyRows($table, true);

        return $keys === [] ? [] : array_values(reset($keys));
    }

    /** @return array<string, list<string>> */
    private function keyRows(string $table, bool $primaryOnly): array
    {
        if (!isset($this->keyMemo[$table])) {
            foreach ($this->all($this->dialect()->uniqueKeysSql(), [$this->table($table)]) as $r) {
                $name = (string) $r['key_name'];
                if (($keyPrefix = $this->keyPrefix($table)) !== '' && str_starts_with($name, $keyPrefix)) {
                    $name = substr($name, strlen($keyPrefix)); // the name the migration gave it
                }
                $this->keyMemo[$table][$name] = ['primary' => (int) $r['is_primary'] === 1, 'columns' => [...($this->keyMemo[$table][$name]['columns'] ?? []), (string) $r['column_name']]];
            }
            $this->keyMemo[$table] ??= [];
        }
        $keys = [];
        foreach ($this->keyMemo[$table] as $name => $k) {
            if (!$primaryOnly || $k['primary']) {
                $keys[$name] = $k['columns'];
            }
        }

        return $keys;
    }

    /** Bytes of data and indexes of this site's tables (the prefix), 0 when the engine cannot tell. */
    public function tablesSize(): int
    {
        return (int) $this->value($this->dialect()->sizeSql(), [addcslashes($this->prefix, '_%') . '%']);
    }

    public function databaseName(): string
    {
        return (string) $this->value($this->dialect()->currentDatabaseSql());
    }

    /** PostgreSQL and SQLite: the auto-numbered column of a table (PostgreSQL has no LAST_INSERT_ID, SQLite numbers every row), null when there is none. */
    private function identityColumn(string $table): ?string
    {
        if ($this->dialect() instanceof Sqlite) {
            // the one INTEGER column of the primary key is the rowid; '' remembers that there is none
            return ($this->identity[$table] ??= (string) $this->value(
                "SELECT MAX(name) FROM pragma_table_info(?) WHERE pk > 0 HAVING COUNT(*) = 1 AND MAX(upper(type)) = 'INTEGER'",
                [$this->table($table)],
            )) ?: null;
        }

        return ($this->identity[$table] ??= (string) $this->value(
            "SELECT a.attname FROM pg_attribute a WHERE a.attrelid = ?::regclass AND a.attidentity <> '' AND NOT a.attisdropped",
            ['"' . $this->table($table) . '"'],
        )) ?: null;
    }

    /**
     * The row with this public identifier (UUID v4), or null. The pattern is checked before any SQL, so a malformed value never reaches the database.
     *
     * @return array<string, mixed>|null
     */
    public function byPublicId(string $table, mixed $uuid): ?array
    {
        if (!in_array($table, self::PUBLIC_ID_TABLES, true) || !Uuid::valid($uuid)) {
            return null;
        }

        return $this->one('SELECT * FROM {' . $table . '} WHERE public_id = ?', [$uuid]);
    }

    /** The integer key of the row with this public id (UUID v4), or 0: unknown table, malformed or unknown id. Integer ids from outside are never accepted. */
    public function internalId(string $table, mixed $uuid): int
    {
        $pk = self::PRIMARY_KEYS[$table] ?? null;
        if ($pk === null || !is_string($uuid) || !Uuid::valid($uuid)) {
            return 0;
        }
        if (isset($this->internalIds[$table][$uuid])) {
            return $this->internalIds[$table][$uuid];
        }
        $id = (int) $this->value('SELECT ' . $this->dialect()->quote($pk) . ' FROM {' . $table . '} WHERE public_id = ?', [$uuid]);
        if ($id > 0) {
            $this->internalIds[$table][$uuid] = $id;
            $this->publicIds[$table][$id] = $uuid;
        }

        return $id;
    }

    /** The public id (UUID v4) of the row with this integer key, '' when there is none: what a link, a result or a payload carries instead of the number. */
    public function publicId(string $table, int $id): string
    {
        $pk = self::PRIMARY_KEYS[$table] ?? null;
        if ($pk === null || $id <= 0) {
            return '';
        }
        if (isset($this->publicIds[$table][$id])) {
            return $this->publicIds[$table][$id];
        }
        $uuid = (string) $this->value('SELECT public_id FROM {' . $table . '} WHERE ' . $this->dialect()->quote($pk) . ' = ?', [$id]);
        $this->publicIds[$table][$id] = $uuid;
        if ($uuid !== '') {
            $this->internalIds[$table][$uuid] = $id;
        }

        return $uuid;
    }

    /** Records an already-known (id, public_id) pair in both in-memory memos without hitting the database. */
    public function rememberPublicId(string $table, int $id, string $uuid): void
    {
        if (!isset(self::PRIMARY_KEYS[$table]) || $id <= 0 || !Uuid::valid($uuid)) {
            return;
        }
        $this->publicIds[$table][$id] = $uuid;
        $this->internalIds[$table][$uuid] = $id;
    }

    /**
     * Loads public ids for the given integer keys into the in-memory memo in chunks of at most 500, skipping any already cached.
     *
     * @param array<int> $ids
     */
    public function preloadPublicIds(string $table, array $ids): void
    {
        $pk = self::PRIMARY_KEYS[$table] ?? null;
        if ($pk === null) {
            return;
        }
        $missing = [];
        foreach ($ids as $id) {
            if ($id > 0 && !isset($this->publicIds[$table][$id])) {
                $missing[$id] = $id;
            }
        }
        if ($missing === []) {
            return;
        }
        $quotedPk = $this->dialect()->quote($pk);
        foreach (array_chunk(array_values($missing), 500) as $chunk) {
            $rows = $this->all('SELECT ' . $quotedPk . ' AS id, public_id FROM {' . $table . '} WHERE ' . $quotedPk . ' IN (' . self::placeholders(count($chunk)) . ')', $chunk);
            foreach ($rows as $row) {
                $rowId = (int) $row['id'];
                $uuid = (string) $row['public_id'];
                $this->publicIds[$table][$rowId] = $uuid;
                if ($uuid !== '') {
                    $this->internalIds[$table][$uuid] = $rowId;
                }
            }
            foreach ($chunk as $id) {
                $this->publicIds[$table][$id] ??= '';
            }
        }
    }

    /**
     * Loads internal integer keys for the given public ids (UUID v4) into the in-memory memo in chunks of at most 500, skipping any already cached.
     * Missing UUIDs are never cached so later inserts or lookups cannot hit a stale 0.
     *
     * @param array<mixed> $uuids
     */
    public function preloadInternalIds(string $table, array $uuids): void
    {
        $pk = self::PRIMARY_KEYS[$table] ?? null;
        if ($pk === null) {
            return;
        }
        $missing = [];
        foreach ($uuids as $uuid) {
            if (is_string($uuid) && Uuid::valid($uuid) && !isset($this->internalIds[$table][$uuid])) {
                $missing[$uuid] = $uuid;
            }
        }
        if ($missing === []) {
            return;
        }
        $quotedPk = $this->dialect()->quote($pk);
        foreach (array_chunk(array_values($missing), 500) as $chunk) {
            $rows = $this->all('SELECT ' . $quotedPk . ' AS id, public_id FROM {' . $table . '} WHERE public_id IN (' . self::placeholders(count($chunk)) . ')', $chunk);
            foreach ($rows as $row) {
                $rowId = (int) $row['id'];
                $uuid = (string) $row['public_id'];
                if ($rowId > 0 && $uuid !== '') {
                    $this->internalIds[$table][$uuid] = $rowId;
                    $this->publicIds[$table][$rowId] = $uuid;
                }
            }
        }
    }

    /** Comma-separated positional SQL placeholders (`?,?,?`) for an IN (...) list of $count bound values. */
    public static function placeholders(int $count): string
    {
        return implode(',', array_fill(0, max(0, $count), '?'));
    }

    /**
     * Runs a SELECT containing `(:in)` in chunks of at most $chunkSize bound values and returns all matching rows.
     *
     * @param list<scalar> $values
     * @param list<scalar|null> $tailParams parameters bound after the `(:in)` values
     * @return list<array<string, mixed>>
     */
    public function allIn(string $sql, array $values, array $tailParams = [], int $chunkSize = 500): array
    {
        if ($values === []) {
            return [];
        }
        $rows = [];
        foreach (array_chunk($values, max(1, $chunkSize)) as $chunk) {
            $chunkSql = str_replace('(:in)', '(' . self::placeholders(count($chunk)) . ')', $sql);
            array_push($rows, ...$this->all($chunkSql, [...$chunk, ...$tailParams]));
        }

        return $rows;
    }

    /**
     * @param array<string, scalar|null> $data
     * @param array<string, scalar|null> $where conditions joined with AND
     */
    public function update(string $table, array $data, array $where): int
    {
        // a page or an item whose text changed is not indexed any more: Core\Search::complete() (or the code that saved it) fills the index again
        if (isset(self::SEARCHED_COLUMNS[$table]) && !array_key_exists('search_text', $data) && array_intersect(self::SEARCHED_COLUMNS[$table], array_keys($data)) !== []) {
            $data['search_text'] = null;
        }
        $set = implode(', ', array_map(fn (string $c): string => $this->quoteName($c) . ' = ?', array_keys($data)));
        $cond = implode(' AND ', array_map(fn (string $c): string => $this->quoteName($c) . ' = ?', array_keys($where)));
        $sql = sprintf('UPDATE {%s} SET %s WHERE %s', $table, $set, $cond);
        $before = $this->journal !== null && AgentJournal::journaled($table) ? $this->journal->rowsWhere($table, $cond, array_values($where)) : null;
        // what depends on the row (the text of a component in the pages that use it, the fields of a collection in its items) is stale after the write
        $stale = SearchStale::watches($table, $data) ? SearchStale::before($this, $table, $data, $cond, array_values($where)) : [];
        $count = $this->withoutJournal(fn (): int => $this->run($sql, [...array_values($data), ...array_values($where)])->rowCount());
        if (array_key_exists('public_id', $data)) {
            unset($this->internalIds[$table], $this->publicIds[$table]);
        }
        if ($before !== null) {
            $this->journal?->record($table, $before);
        }
        $stale !== [] && SearchStale::after($this, $table, $stale);

        return $count;
    }

    /** @param array<string, scalar|null> $where */
    public function delete(string $table, array $where): int
    {
        if ($where === []) {
            throw new \LogicException('Deleting without a condition is not allowed.');
        }
        $cond = implode(' AND ', array_map(fn (string $c): string => $this->quoteName($c) . ' = ?', array_keys($where)));
        $before = $this->journal !== null && AgentJournal::journaled($table) ? $this->journal->rowsWhere($table, $cond, array_values($where)) : null;
        $stale = $table === 'components' ? SearchStale::beforeDelete($this, $table, $cond, array_values($where)) : []; // the pages that showed its text
        $count = $this->withoutJournal(fn (): int => $this->run(sprintf('DELETE FROM {%s} WHERE %s', $table, $cond), array_values($where))->rowCount());
        unset($this->internalIds[$table]);
        if ($before !== null) {
            $this->journal?->record($table, $before);
        }
        $stale !== [] && SearchStale::after($this, $table, $stale);

        return $count;
    }

    /** A helper's own statement: the helper journals it with the rows it knows, run() must not journal it again. */
    private function withoutJournal(\Closure $fn): mixed
    {
        $journal = $this->journal;
        $this->journal = null;
        try {
            return $fn();
        } finally {
            $this->journal = $journal;
        }
    }

    /**
     * @template T
     * @param callable(self): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        $this->pdo()->beginTransaction();
        try {
            $result = $fn($this);
            $this->pdo()->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo()->inTransaction()) {
                $this->pdo()->rollBack();
                $this->internalIds = [];
                $this->publicIds = [];
            }
            throw $e;
        }
    }

    /**
     * Inside transaction(): a refused row (isRefusedRow) takes back only what $fn wrote, and the transaction goes on (PostgreSQL
     * would refuse everything after it). Any other error is left to the outer transaction: after a deadlock the savepoint is gone.
     *
     * @template T
     * @param callable(self): T $fn
     * @return T
     */
    public function savepoint(callable $fn): mixed
    {
        $this->pdo()->exec('SAVEPOINT talea_row');
        try {
            $result = $fn($this);
        } catch (\PDOException $e) {
            if (self::isRefusedRow($e)) {
                $this->pdo()->exec('ROLLBACK TO SAVEPOINT talea_row');
                $this->pdo()->exec('RELEASE SAVEPOINT talea_row');
            }
            throw $e;
        }
        $this->pdo()->exec('RELEASE SAVEPOINT talea_row');

        return $result;
    }

    private function quoteName(string $name): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]*$/i', $name)) {
            throw new \InvalidArgumentException("Invalid column name: {$name}");
        }

        return $this->dialect()->quote($name);
    }
}
