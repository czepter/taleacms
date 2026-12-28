<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Auth;
use Talea\Core\Db;
use Talea\Core\PgStatement;
use Talea\Core\Sites;
use Talea\Tests\Support\DatabaseTestCase;

#[CoversClass(Sites::class)]
final class SitesAllowsHereTest extends DatabaseTestCase
{
    private string|false $previousMultisite = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousMultisite = getenv('TALEA_MULTISITE');
        Sites::forgetCurrent();
    }

    protected function tearDown(): void
    {
        Sites::forgetCurrent();
        if ($this->previousMultisite === false) {
            putenv('TALEA_MULTISITE');
        } else {
            putenv('TALEA_MULTISITE=' . $this->previousMultisite);
        }
        parent::tearDown();
    }

    /**
     * Records every SQL statement executed through $db's PDO during $fn.
     *
     * @template T
     * @param callable(): T $fn
     * @return array{0: T, 1: list<string>}
     */
    private function recordQueries(Db $db, callable $fn): array
    {
        $pdo = $db->pdo();
        $previous = $this->isPostgres() ? [PgStatement::class] : [PDOStatement::class];
        SitesAllowsHereQuerySpyStatement::$queries = [];
        SitesAllowsHereQuerySpyStatement::$normalizeBools = $this->isPostgres();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SitesAllowsHereQuerySpyStatement::class]);
        $db->queryCount = 0;
        try {
            $result = $fn();

            return [$result, SitesAllowsHereQuerySpyStatement::$queries];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, $previous);
        }
    }

    /**
     * Counts recorded queries referencing the quoted table name.
     *
     * @param list<string> $queries
     */
    private function countTableQueries(Db $db, array $queries, string $table): int
    {
        $quoted = $db->dialect()->quote($db->table($table));

        return count(array_filter($queries, static fn (string $sql): bool => str_contains($sql, $quoted)));
    }

    /**
     * @return array<string, mixed>
     */
    private function createUser(string $username, int $role, bool $sitesLimited): array
    {
        $db = $this->db();
        $id = $db->insert('users', [
            'username' => $username,
            'password' => 'x',
            'email' => $username . '@example.test',
            'admin' => $role,
            'sites_limited' => $sitesLimited,
        ]);

        return (array) $db->one('SELECT * FROM {users} WHERE user_id = ?', [$id]);
    }

    public function testUnrestrictedAndAdminUsersShortCircuitWithoutQueries(): void
    {
        $db = $this->db();
        putenv('TALEA_MULTISITE=1');
        $secondPrefix = Sites::add($db, 'Second', 'second');
        $site2 = $db->forSite($secondPrefix);

        $admin = $this->createUser('sites_admin', Auth::ADMIN, true);
        $unrestricted = $this->createUser('sites_editor_all', Auth::EDITOR, false);
        $limited = $this->createUser('sites_editor_off', Auth::EDITOR, true);

        foreach (['admin' => $admin, 'unrestricted editor' => $unrestricted, 'guest' => null] as $label => $user) {
            // Cold currentId() on site 2 proves self::currentId() is not called when limitedTo() returns null.
            Sites::forgetCurrent();
            [$allowed, $queries] = $this->recordQueries($site2, static fn (): bool => Sites::allowsHere($site2, $user));

            $this->assertTrue($allowed, $label . ' must be allowed');
            $this->assertSame(0, $site2->queryCount, $label . ' must run 0 total queries');
            $this->assertSame(0, $this->countTableQueries($site2, $queries, 'user_sites'), $label . ' must run 0 {user_sites} queries');
            $this->assertSame(0, $this->countTableQueries($site2, $queries, 'sites'), $label . ' must run 0 {sites} queries');
        }

        // With multisite disabled, even a site-limited user short-circuits with 0 queries.
        putenv('TALEA_MULTISITE=0');
        Sites::forgetCurrent();
        [$allowed, $queries] = $this->recordQueries($site2, static fn (): bool => Sites::allowsHere($site2, $limited));
        $this->assertTrue($allowed);
        $this->assertSame(0, $site2->queryCount);
        $this->assertSame(0, $this->countTableQueries($site2, $queries, 'user_sites'));
        $this->assertSame(0, $this->countTableQueries($site2, $queries, 'sites'));
    }

    public function testSiteLimitedUserAllowedOnCurrentSiteQueriesUserSitesOnce(): void
    {
        $db = $this->db();
        putenv('TALEA_MULTISITE=1');
        $secondPrefix = Sites::add($db, 'Second', 'second');
        $secondSiteId = (int) $db->value('SELECT site_id FROM {sites} WHERE prefix = ?', [$secondPrefix]);
        $site2 = $db->forSite($secondPrefix);

        $editor = $this->createUser('sites_limited_allowed', Auth::EDITOR, true);
        Sites::setUserSites($db, (int) $editor['user_id'], [1], true);

        // Site 1: owner prefix resolves currentId() without querying {sites}.
        Sites::forgetCurrent();
        [$allowedSite1, $queriesSite1] = $this->recordQueries($db, static fn (): bool => Sites::allowsHere($db, $editor));
        $this->assertTrue($allowedSite1);
        $this->assertSame(1, $db->queryCount);
        $this->assertSame(1, $this->countTableQueries($db, $queriesSite1, 'user_sites'));
        $this->assertSame(0, $this->countTableQueries($db, $queriesSite1, 'sites'));

        // Site 2 (cold currentId()): 1 {user_sites} query plus the one-time tableExists('sites') and {sites} lookup.
        Sites::setUserSites($db, (int) $editor['user_id'], [$secondSiteId], true);
        Sites::forgetCurrent();
        [$allowedSite2Cold, $queriesSite2Cold] = $this->recordQueries($site2, static fn (): bool => Sites::allowsHere($site2, $editor));
        $this->assertTrue($allowedSite2Cold);
        $this->assertSame(3, $site2->queryCount);
        $this->assertSame(1, $this->countTableQueries($site2, $queriesSite2Cold, 'user_sites'));
        $this->assertSame(1, $this->countTableQueries($site2, $queriesSite2Cold, 'sites'));

        // Site 2 (warm currentId()): 1 {user_sites} query and 0 {sites} queries.
        [$allowedSite2Warm, $queriesSite2Warm] = $this->recordQueries($site2, static fn (): bool => Sites::allowsHere($site2, $editor));
        $this->assertTrue($allowedSite2Warm);
        $this->assertSame(1, $site2->queryCount);
        $this->assertSame(1, $this->countTableQueries($site2, $queriesSite2Warm, 'user_sites'));
        $this->assertSame(0, $this->countTableQueries($site2, $queriesSite2Warm, 'sites'));
    }

    public function testSiteLimitedUserDisallowedOnCurrentSiteQueriesUserSitesOnce(): void
    {
        $db = $this->db();
        putenv('TALEA_MULTISITE=1');
        $secondPrefix = Sites::add($db, 'Second', 'second');
        $secondSiteId = (int) $db->value('SELECT site_id FROM {sites} WHERE prefix = ?', [$secondPrefix]);
        $site2 = $db->forSite($secondPrefix);

        $editor = $this->createUser('sites_limited_denied', Auth::EDITOR, true);

        // Allowed only on site 2, denied on site 1.
        Sites::setUserSites($db, (int) $editor['user_id'], [$secondSiteId], true);
        Sites::forgetCurrent();
        [$deniedSite1, $queriesSite1] = $this->recordQueries($db, static fn (): bool => Sites::allowsHere($db, $editor));
        $this->assertFalse($deniedSite1);
        $this->assertSame(1, $db->queryCount);
        $this->assertSame(1, $this->countTableQueries($db, $queriesSite1, 'user_sites'));
        $this->assertSame(0, $this->countTableQueries($db, $queriesSite1, 'sites'));

        // Allowed only on site 1, denied on site 2 (cold and warm currentId()).
        Sites::setUserSites($db, (int) $editor['user_id'], [1], true);
        Sites::forgetCurrent();
        [$deniedSite2Cold, $queriesSite2Cold] = $this->recordQueries($site2, static fn (): bool => Sites::allowsHere($site2, $editor));
        $this->assertFalse($deniedSite2Cold);
        $this->assertSame(3, $site2->queryCount);
        $this->assertSame(1, $this->countTableQueries($site2, $queriesSite2Cold, 'user_sites'));
        $this->assertSame(1, $this->countTableQueries($site2, $queriesSite2Cold, 'sites'));

        [$deniedSite2Warm, $queriesSite2Warm] = $this->recordQueries($site2, static fn (): bool => Sites::allowsHere($site2, $editor));
        $this->assertFalse($deniedSite2Warm);
        $this->assertSame(1, $site2->queryCount);
        $this->assertSame(1, $this->countTableQueries($site2, $queriesSite2Warm, 'user_sites'));
        $this->assertSame(0, $this->countTableQueries($site2, $queriesSite2Warm, 'sites'));

        // Site-limited user with no assigned sites is denied everywhere with 1 {user_sites} query.
        Sites::setUserSites($db, (int) $editor['user_id'], [], true);
        [$deniedEmpty, $queriesEmpty] = $this->recordQueries($db, static fn (): bool => Sites::allowsHere($db, $editor));
        $this->assertFalse($deniedEmpty);
        $this->assertSame(1, $db->queryCount);
        $this->assertSame(1, $this->countTableQueries($db, $queriesEmpty, 'user_sites'));
        $this->assertSame(0, $this->countTableQueries($db, $queriesEmpty, 'sites'));
    }

    public function testUnregisteredPrefixFailsClosedForSiteLimitedUsersAndShortCircuitsForUnrestrictedUsers(): void
    {
        $db = $this->db();
        putenv('TALEA_MULTISITE=1');
        $unregistered = $db->forSite('tl99_');

        $admin = $this->createUser('sites_unreg_admin', Auth::ADMIN, true);
        $unrestricted = $this->createUser('sites_unreg_editor_all', Auth::EDITOR, false);
        $limited = $this->createUser('sites_unreg_editor_limited', Auth::EDITOR, true);

        foreach (['admin' => $admin, 'unrestricted editor' => $unrestricted, 'guest' => null] as $label => $user) {
            Sites::forgetCurrent();
            [$allowed, $queries] = $this->recordQueries($unregistered, static fn (): bool => Sites::allowsHere($unregistered, $user));

            $this->assertTrue($allowed, $label . ' must short-circuit on unregistered prefix');
            $this->assertSame(0, $unregistered->queryCount, $label . ' must not call currentId()');
            $this->assertSame(0, $this->countTableQueries($unregistered, $queries, 'user_sites'));
            $this->assertSame(0, $this->countTableQueries($unregistered, $queries, 'sites'));
        }

        foreach (['assigned to site 1' => [1], 'with no assigned sites' => []] as $label => $assignedSites) {
            Sites::setUserSites($db, (int) $limited['user_id'], $assignedSites, true);
            Sites::forgetCurrent();
            try {
                $this->recordQueries($unregistered, static fn (): bool => Sites::allowsHere($unregistered, $limited));
                $this->fail('Site-limited editor ' . $label . ' must fail closed on unregistered prefix.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('tl99_', $e->getMessage());
                $this->assertSame(3, $unregistered->queryCount, 'Failed currentId() lookup must run 3 queries for editor ' . $label);
            }
        }
    }
}

/** @internal PDOStatement recorder for query assertions in SitesAllowsHereTest. */
final class SitesAllowsHereQuerySpyStatement extends PDOStatement
{
    /** @var list<string> */
    public static array $queries = [];

    public static bool $normalizeBools = false;

    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        self::$queries[] = $this->queryString;

        return parent::execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);

        return $row === false || !self::$normalizeBools ? $row : self::ints($row);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);

        return self::$normalizeBools ? array_map(self::ints(...), $rows) : $rows;
    }

    public function fetchColumn(int $column = 0): mixed
    {
        if (!self::$normalizeBools) {
            return parent::fetchColumn($column);
        }
        $row = parent::fetch(PDO::FETCH_NUM);

        return $row === false ? false : self::ints($row[$column] ?? null);
    }

    private static function ints(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        return is_array($value) ? array_map(self::ints(...), $value) : $value;
    }
}
