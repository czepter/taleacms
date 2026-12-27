<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use Talea\Core\Migrator;
use Talea\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/** The real migrations against a real MySQL 8 (the class's database was built by Migrator::migrate in setUpBeforeClass). */
#[CoversClass(Migrator::class)]
final class MigratorTest extends DatabaseTestCase
{
    public function testEveryMigrationIsApplied(): void
    {
        $this->assertSame([], Migrator::pending($this->db()));
        $this->assertSame(count(Migrator::files()), (int) $this->db()->value('SELECT COUNT(*) FROM {migrations}'));
    }

    public function testMigratingAgainChangesNothing(): void
    {
        $this->assertSame([], Migrator::migrate($this->dbConfig()));
    }

    public function testAFreshDatabaseHasTheTablesOfTheSchema(): void
    {
        $schema = $this->isPostgres() ? 'current_schema()' : 'DATABASE()';
        $tables = (int) $this->db()->value($this->isSqlite()
            ? "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name LIKE ?"
            : "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = $schema AND table_name LIKE ?", [self::PREFIX . '%']);

        $this->assertGreaterThanOrEqual(90, $tables);
    }

    public function testEveryTableAndColumnInheritsTheDatabaseCollation(): void
    {
        if (!$this->isMySql()) {
            $this->markTestSkipped('MySQL: tables inherit utf8mb4_0900_ai_ci. PostgreSQL and SQLite: the lookup columns carry their own collation, see testLookupColumnsIgnoreCaseAndAccents.');
        }
        $this->assertSame([], array_column($this->db()->all(
            'SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_collation <> ?', ['utf8mb4_0900_ai_ci'],
        ), 't'));
        $this->assertSame([], array_column($this->db()->all(
            'SELECT CONCAT(table_name, ".", column_name) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND collation_name IS NOT NULL AND collation_name <> ?', ['utf8mb4_0900_ai_ci'],
        ), 'c'));
    }

    public function testForeignKeyNamesCarryThePrefix(): void
    {
        if ($this->isSqlite()) {
            // SQLite keeps a constraint's name only in the table's CREATE statement
            $names = [];
            foreach ($this->db()->all("SELECT sql FROM sqlite_master WHERE type = 'table' AND sql LIKE '%FOREIGN KEY%'") as $r) {
                preg_match_all('/CONSTRAINT [`"]([^`"]+)[`"] FOREIGN KEY/', (string) $r['sql'], $m);
                $names = [...$names, ...$m[1]];
            }
            $this->assertNotSame([], $names);
            $this->assertSame([], array_values(array_filter($names, fn (string $n): bool => !str_starts_with($n, self::PREFIX . 'fk_'))));

            return;
        }
        $schema = $this->isPostgres() ? 'current_schema()' : 'DATABASE()';
        $this->assertSame([], array_column($this->db()->all(
            "SELECT constraint_name AS n FROM information_schema.referential_constraints WHERE constraint_schema = $schema AND constraint_name NOT LIKE ?", [self::PREFIX . 'fk\_%'],
        ), 'n'));
    }

    public function testDeletingAParentCascadesWhereTheSchemaSaysSo(): void
    {
        $db = $this->db();
        $db->run('INSERT INTO {users} (username, password, email, admin) VALUES (?, ?, ?, 0)', ['phpunit', 'x', 'phpunit@example.test']);
        $userId = (int) $db->value('SELECT user_id FROM {users} WHERE username = ?', ['phpunit']);
        $db->run('INSERT INTO {user_permissions} (user_id, module) VALUES (?, ?)', [$userId, 'pages']);

        $db->run('DELETE FROM {users} WHERE user_id = ?', [$userId]);

        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {user_permissions} WHERE user_id = ?', [$userId]));
    }

    public function testLookupColumnsIgnoreCaseAndAccents(): void
    {
        $db = $this->db();
        $db->insert('users', ['username' => 'Zoë', 'password' => 'x', 'email' => 'Zoe@Example.test']);

        // SQLite's NOCASE folds the letters A to Z only: there an accent still counts in `=` (LIKE through likeInsensitive() ignores it)
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {users} WHERE username = ?', [$this->isSqlite() ? 'zoë' : 'zoe']), 'username: any case, any accents');
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {users} WHERE email = ?', ['zoe@example.TEST']));
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {users} WHERE ' . $db->dialect()->likeInsensitive('username'), ['ZO%']), 'LIKE too');
    }

    public function testOperationalIndexesExist(): void
    {
        $expected = [
            'enquiries' => ['ix_enquiries_deleted_at_created_at', 'ix_enquiries_status_deleted_at_category'],
            'change_log' => ['ix_change_log_module_action_created_at'],
            'subscribers' => ['ix_subscribers_status_created_at'],
            'mail' => ['ix_mail_created_at'],
            'webhook_deliveries' => ['ix_webhook_deliveries_created'],
            'events' => ['ix_events_type_created_at'],
            'ip_checks' => ['ix_ip_checks_type_ip_checked_at', 'ix_ip_checks_checked_at'],
        ];

        foreach ($expected as $table => $indexes) {
            $realTable = self::PREFIX . $table;
            $actual = match (true) {
                $this->isSqlite() => array_column($this->db()->all("SELECT name AS n FROM sqlite_master WHERE type = 'index' AND tbl_name = ?", [$realTable]), 'n'),
                $this->isPostgres() => array_column($this->db()->all('SELECT indexname AS n FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ?', [$realTable]), 'n'),
                default => array_column($this->db()->all('SELECT DISTINCT index_name AS n FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ?', [$realTable]), 'n'),
            };
            foreach ($indexes as $index) {
                $this->assertContains($index, $actual, "{$realTable} should have index {$index}");
            }
        }
    }

    public function testATestsChangesAreRolledBack(): void
    {
        $this->assertSame(0, (int) $this->db()->value('SELECT COUNT(*) FROM {users}'));
    }
}
